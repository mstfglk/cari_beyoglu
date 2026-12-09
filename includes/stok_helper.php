<?php
/**
 * STOK YARDIMCI FONKSİYONLARI
 * ------------------------------------------------------------------
 * Ağırlıklı ortalama maliyet hesabı ve (ileride) hızlı ürün oluşturma
 * gibi stok işlemlerinin TEK kaynağı. Birden fazla sayfadan çağrılır;
 * mantık burada tutulur ki kopyalanıp zamanla ayrışmasın.
 * ------------------------------------------------------------------
 */
if (!defined('APP_LOADED') && !defined('CONFIG_LOADED')) {
    // config.php üzerinden yüklenmeli; doğrudan erişime kapalı.
    http_response_code(403);
    die('Doğrudan erişim yasak.');
}

/**
 * Bir ürünün ağırlıklı ortalama alış maliyetini stok hareket geçmişinden
 * yeniden hesaplar ve `stok.alis_fiyat` alanına yazar.
 *
 * MODEL: Hareketli (moving) ağırlıklı ortalama.
 *   - Sadece GERÇEK ALIŞ girişleri ortalamayı etkiler:
 *       • Açılış stoğu (fatura_id NULL, hareket_tipi='giris')
 *       • Aktif "alis" tipi faturaların giriş satırları
 *   - Müşteri iadesi (iade_satis) girişi, sayım fazlası, çıkışlar:
 *     yalnızca eldeki miktarı etkiler, birim maliyeti DEĞİŞTİRMEZ.
 *   - birim_fiyat'ı 0 olan alış satırları harmanlanmaz (bozuk veri koruması).
 *
 * Hiç gerçek alış hareketi yoksa `alis_fiyat` DOKUNULMADAN bırakılır
 * (elle girilmiş maliyet korunur) ve null döner.
 *
 * @return float|null  Yeni ortalama maliyet, ya da hesaplanamadıysa null.
 */
function stokMaliyetYenidenHesapla(PDO $db, int $stok_id): ?float
{
    if ($stok_id <= 0) return null;

    $st = $db->prepare("
        SELECT sh.hareket_tipi, sh.miktar, sh.birim_fiyat, sh.fatura_id,
               f.fatura_tipi, f.durum AS fatura_durum
        FROM `stok_hareketler` sh
        LEFT JOIN `faturalar` f ON sh.fatura_id = f.id
        WHERE sh.stok_id = ?
        ORDER BY sh.tarih ASC, sh.id ASC
    ");
    $st->execute([$stok_id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $qty = 0.0;          // eldeki miktar (kronolojik)
    $avg = 0.0;          // ağırlıklı ortalama birim maliyet
    $alisGoruldu = false;

    foreach ($rows as $r) {
        $tip = $r['hareket_tipi'];
        $m   = (float)$r['miktar'];
        $bf  = (float)$r['birim_fiyat'];

        $gercekAlis = (
            $tip === 'giris' && (
                $r['fatura_id'] === null
                || ($r['fatura_tipi'] === 'alis' && $r['fatura_durum'] === 'aktif')
            )
        );

        if ($gercekAlis && $bf > 0 && $m > 0) {
            if ($qty <= 0) {
                $avg = $bf;
            } else {
                $avg = ($qty * $avg + $m * $bf) / ($qty + $m);
            }
            $alisGoruldu = true;
        }

        // Eldeki miktarı güncelle (ortalamayı etkilemez)
        if ($tip === 'giris' || $tip === 'sayim_fazla') {
            $qty += $m;
        } elseif ($tip === 'cikis' || $tip === 'sayim_eksik') {
            $qty -= $m;
        }
    }

    if (!$alisGoruldu) {
        return null;
    }

    $yeni = round($avg, 2);
    $db->prepare("UPDATE `stok` SET `alis_fiyat` = ? WHERE `id` = ?")->execute([$yeni, $stok_id]);
    return $yeni;
}

/**
 * Birden fazla ürün için maliyeti yeniden hesaplar.
 * @param int[] $stokIds
 * @return int  Güncellenen (maliyeti değişebilen) ürün sayısı
 */
function stokMaliyetYenidenHesaplaCoklu(PDO $db, array $stokIds): int
{
    $benzersiz = array_values(array_unique(array_filter(array_map('intval', $stokIds), fn($v) => $v > 0)));
    $sayac = 0;
    foreach ($benzersiz as $sid) {
        if (stokMaliyetYenidenHesapla($db, $sid) !== null) $sayac++;
    }
    return $sayac;
}

/**
 * Sıradaki otomatik stok kodunu üretir (son ürünün kodundan +1).
 * Örn. son "U014" → "U015". Hiç ürün yoksa "U001".
 */
function yeniStokKodu(PDO $db): string
{
    $son = $db->query("SELECT `kod` FROM `stok` ORDER BY `id` DESC LIMIT 1")->fetchColumn();
    if ($son && preg_match('/^([A-Za-z]+)(\d+)$/', $son, $m)) {
        return $m[1] . str_pad((string)(intval($m[2]) + 1), max(3, strlen($m[2])), '0', STR_PAD_LEFT);
    }
    return 'U001';
}

/**
 * Yeni ürün oluşturur — hem `stok_ekle.php` hem satış fişindeki "hızlı ürün
 * ekleme" bunun üzerinden çalışır ki mantık tek yerde kalsın.
 *
 * Transaction'ı ÇAĞIRAN yönetir (bu fonksiyon açıp kapatmaz).
 * Barkod alanı boşsa otomatik EAN-13 üretir. `miktar > 0` ise açılış stoğu
 * hareketi yazar. Doğrulama hatasında InvalidArgumentException fırlatır.
 *
 * NOT: logActivity() burada ÇAĞRILMAZ — `activity_log` CREATE TABLE'ı MySQL'de
 * implicit commit yapıp transaction'ı erken kapatır. Çağıran, commit'ten SONRA
 * loglamalı (dönen 'kod'/'ad' ile).
 *
 * @param array $v [kod?, ad, barkod?, raf_kodu?, kategori_id?, birim?, alis_fiyat?,
 *                   satis_fiyat?, kdv_orani?, miktar?, min_miktar?, aciklama?]
 * @return array ['id'=>int, 'kod'=>string, 'barkod'=>string, 'ad'=>string, 'birim'=>string,
 *                'alis_fiyat'=>float, 'satis_fiyat'=>float, 'kdv_orani'=>float, 'miktar'=>float]
 */
function urunOlustur(PDO $db, array $v, int $userId): array
{
    if (!function_exists('autoUretBarkod')) {
        require_once __DIR__ . '/barkod_helper.php';
    }

    $ad = trim((string)($v['ad'] ?? ''));
    if ($ad === '') {
        throw new InvalidArgumentException('Ürün adı zorunludur.');
    }

    $kod = trim((string)($v['kod'] ?? ''));
    if ($kod === '') {
        $kod = yeniStokKodu($db);
    }
    if (!preg_match('/^[A-Za-z0-9\-_]+$/', $kod)) {
        throw new InvalidArgumentException('Ürün kodu sadece harf, rakam, tire ve alt çizgi içerebilir.');
    }

    // Kod çakışması: kullanıcı verdiyse hata, otomatikse sıradakini dene
    $kullaniciKodVerdi = trim((string)($v['kod'] ?? '')) !== '';
    $kontrol = $db->prepare("SELECT COUNT(*) FROM `stok` WHERE `kod` = ?");
    $kontrol->execute([$kod]);
    if ($kontrol->fetchColumn() > 0) {
        if ($kullaniciKodVerdi) {
            throw new InvalidArgumentException('Bu ürün kodu zaten kayıtlı: ' . $kod);
        }
        // Otomatik kod çakıştı — boşta bir kod bulana kadar artır
        if (preg_match('/^([A-Za-z]+)(\d+)$/', $kod, $mm)) {
            $prefix = $mm[1]; $n = (int)$mm[2]; $genislik = max(3, strlen($mm[2]));
            do {
                $n++;
                $kod = $prefix . str_pad((string)$n, $genislik, '0', STR_PAD_LEFT);
                $kontrol->execute([$kod]);
            } while ($kontrol->fetchColumn() > 0 && $n < 999999);
        } else {
            $kod .= '-' . substr(uniqid(), -4);
        }
    }

    $barkod      = trim((string)($v['barkod'] ?? ''));
    $raf_kodu    = trim((string)($v['raf_kodu'] ?? ''));
    $kategori_id = !empty($v['kategori_id']) ? (int)$v['kategori_id'] : null;
    $marka_id    = !empty($v['marka_id']) ? (int)$v['marka_id'] : null;
    $birim       = trim((string)($v['birim'] ?? 'Adet')) ?: 'Adet';
    $alis_fiyat  = round((float)($v['alis_fiyat'] ?? 0), 2);
    $satis_fiyat = round((float)($v['satis_fiyat'] ?? 0), 2);
    $kdv_orani   = (float)($v['kdv_orani'] ?? 0);
    $miktar      = round((float)($v['miktar'] ?? 0), 3);
    $min_miktar  = round((float)($v['min_miktar'] ?? 0), 3);
    $aciklama    = trim((string)($v['aciklama'] ?? ''));

    if ($alis_fiyat < 0 || $satis_fiyat < 0 || $miktar < 0 || $min_miktar < 0) {
        throw new InvalidArgumentException('Fiyat ve miktar negatif olamaz.');
    }
    if ($alis_fiyat <= 0) {
        throw new InvalidArgumentException('Maliyet (alış fiyatı) girilmesi zorunludur, 0 olamaz.');
    }

    $db->prepare("INSERT INTO `stok`
        (`kod`,`barkod`,`raf_kodu`,`ad`,`kategori_id`,`marka_id`,`birim`,`alis_fiyat`,`satis_fiyat`,`kdv_orani`,`miktar`,`min_miktar`,`aciklama`,`created_by`)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$kod, $barkod, $raf_kodu, $ad, $kategori_id, $marka_id, $birim, $alis_fiyat, $satis_fiyat, $kdv_orani, $miktar, $min_miktar, $aciklama, $userId]);
    $id = (int)$db->lastInsertId();

    if ($barkod === '') {
        $barkod = autoUretBarkod($db, $id);
        $db->prepare("UPDATE `stok` SET `barkod` = ? WHERE `id` = ?")->execute([$barkod, $id]);
    }

    if ($miktar > 0) {
        $db->prepare("INSERT INTO `stok_hareketler`
            (`stok_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`)
            VALUES (?,?,?,?,?,?,?)")
            ->execute([$id, 'giris', $miktar, $alis_fiyat, date('Y-m-d'), 'Açılış stoğu', $userId]);
    }

    return [
        'id' => $id, 'kod' => $kod, 'barkod' => $barkod, 'ad' => $ad, 'birim' => $birim,
        'alis_fiyat' => $alis_fiyat, 'satis_fiyat' => $satis_fiyat, 'kdv_orani' => $kdv_orani,
        'miktar' => $miktar,
    ];
}

/**
 * Verilen maliyete uyan aktif fiyat kademesini bulup önerilen satış fiyatını
 * hesaplar. Kural tablosu (`fiyat_kademeleri`) sonradan değişse de bu fonksiyon
 * her çağrıda anlık hesap yapar; sonucu kim kalıcı kılarsa (stok.satis_fiyat'a
 * yazarsa) o an için geçerli olur — geçmiş kayıtlara otomatik dokunulmaz.
 *
 * @return array{kademe_id:int,kar_yuzdesi:float,onerilen_fiyat:float}|null  Uyan kademe yoksa null.
 */
function kademeliSatisFiyatiHesapla(PDO $db, float $maliyet): ?array
{
    if ($maliyet <= 0) return null;

    $st = $db->prepare("
        SELECT `id`, `kar_yuzdesi`
        FROM `fiyat_kademeleri`
        WHERE `is_active`=1 AND `min_maliyet` <= ? AND (`max_maliyet` IS NULL OR `max_maliyet` >= ?)
        ORDER BY `min_maliyet` DESC
        LIMIT 1
    ");
    $st->execute([$maliyet, $maliyet]);
    $row = $st->fetch();
    if (!$row) return null;

    $yuzde = (float)$row['kar_yuzdesi'];
    return [
        'kademe_id'      => (int)$row['id'],
        'kar_yuzdesi'    => $yuzde,
        'onerilen_fiyat' => round($maliyet * (1 + $yuzde / 100), 2),
    ];
}

/**
 * SİPARİŞ ÖNERİSİ + ENVANTER / ÖLÜ STOK ANALİZİ
 * ------------------------------------------------------------------
 * Tek giriş noktası — sayfa (pages/siparis_onerisi.php) sadece sunum yapar,
 * tüm hesap burada. Böylece dashboard widget'ı vb. de aynı fonksiyonu kullanır.
 *
 * Satış hızı kaynağı: `stok_hareketler` çıkış hareketleri (satış fişi + mobil POS
 * + satış faturası). Tedarikçi iadesi (iade_alis) ve sayım eksiği HARİÇ.
 *
 * @param int      $satisGun    Kaç günlük satış geçmişine bakılacak (hız hesabı)
 * @param int      $kapsamaGun  Kaç günlük stok tutmak istiyoruz (hedef stok)
 * @param int      $oluGun      Bu kadar gündür hiç çıkışı olmayan = ölü stok
 * @param int|null $kategoriId  Filtre
 * @return array {
 *   ozet:    [envanter_deger, olu_sermaye, negatif_adet, siparis_adet, urun_sayisi],
 *   siparis: [ {id,kod,ad,birim,raf_kodu,mevcut,min,satilan,gunluk_ort,kalan_gun,onerilen,maliyet,aciliyet}, ... ] (aciliyet sıralı),
 *   negatif: [ {id,kod,ad,birim,raf_kodu,mevcut,deger}, ... ],
 *   olu:     [ {id,kod,ad,birim,raf_kodu,mevcut,deger,son_cikis,gun_once}, ... ] (bağlı sermaye sıralı)
 * }
 */
function stokSiparisAnaliz(PDO $db, int $satisGun = 30, int $kapsamaGun = 30, int $oluGun = 90, ?int $kategoriId = null): array
{
    $satisGun   = max(1, min(365, $satisGun));
    $kapsamaGun = max(1, min(365, $kapsamaGun));
    $oluGun     = max(1, min(730, $oluGun));

    $satisBaslangic = date('Y-m-d', strtotime("-{$satisGun} days"));

    // 1) Ürün başına satış çıkışı (son $satisGun gün) + tüm zamanların son çıkış tarihi
    //    iade_alis (tedarikçiye iade) hariç, iptal fatura hariç.
    $cikisDonem = [];   // stok_id => toplam çıkış miktarı (dönem)
    $sonCikis   = [];   // stok_id => en son çıkış tarihi (tüm zaman)
    $st = $db->prepare("
        SELECT sh.stok_id,
               SUM(CASE WHEN sh.tarih >= ? THEN sh.miktar ELSE 0 END) AS donem_cikis,
               MAX(sh.tarih) AS son_cikis
        FROM `stok_hareketler` sh
        LEFT JOIN `faturalar` f ON sh.fatura_id = f.id
        WHERE sh.hareket_tipi = 'cikis'
          AND (sh.fatura_id IS NULL OR (f.fatura_tipi = 'satis' AND f.durum = 'aktif'))
        GROUP BY sh.stok_id
    ");
    $st->execute([$satisBaslangic]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cikisDonem[(int)$r['stok_id']] = (float)$r['donem_cikis'];
        $sonCikis[(int)$r['stok_id']]   = $r['son_cikis'];
    }

    // 2) Aktif ürünler
    $sql = "SELECT `id`,`kod`,`ad`,`birim`,`raf_kodu`,`miktar`,`min_miktar`,`alis_fiyat`
            FROM `stok` WHERE `is_active` = 1";
    $params = [];
    if ($kategoriId) { $sql .= " AND `kategori_id` = ?"; $params[] = $kategoriId; }
    $sql .= " ORDER BY `kod`";
    $ust = $db->prepare($sql);
    $ust->execute($params);
    $urunler = $ust->fetchAll(PDO::FETCH_ASSOC);

    $bugun = new DateTime('today');
    $siparis = []; $negatif = []; $olu = [];
    $envanterDeger = 0.0; $oluSermaye = 0.0;

    foreach ($urunler as $u) {
        $id      = (int)$u['id'];
        $mevcut  = (float)$u['miktar'];
        $min     = (float)$u['min_miktar'];
        $alis    = (float)$u['alis_fiyat'];
        $satilan = $cikisDonem[$id] ?? 0.0;
        $sonC    = $sonCikis[$id] ?? null;

        $deger = $mevcut > 0 ? $mevcut * $alis : 0.0;
        $envanterDeger += $deger;

        $ortak = [
            'id' => $id, 'kod' => $u['kod'], 'ad' => $u['ad'],
            'birim' => $u['birim'], 'raf_kodu' => $u['raf_kodu'],
            'mevcut' => $mevcut,
        ];

        // --- Negatif stok ---
        if ($mevcut < 0) {
            $negatif[] = $ortak + ['deger' => $deger];
        }

        // --- Sipariş önerisi ---
        $gunlukOrt = $satilan / $satisGun;
        $kalanGun  = $gunlukOrt > 0 ? ($mevcut > 0 ? $mevcut / $gunlukOrt : 0) : null;
        $hedefStok = $gunlukOrt * $kapsamaGun + $min;
        $onerilen  = $hedefStok - $mevcut;
        if ($onerilen > 0 && ($satilan > 0 || $mevcut <= $min)) {
            // Adetli birimlerde yukarı yuvarla
            $onerilenYuvarli = ($u['birim'] === 'Adet') ? ceil($onerilen) : round($onerilen, 2);
            if ($mevcut < 0)                       $aciliyet = 'kritik';
            elseif ($mevcut <= 0)                  $aciliyet = 'kritik';
            elseif ($kalanGun !== null && $kalanGun <= 7)  $aciliyet = 'yuksek';
            elseif ($kalanGun !== null && $kalanGun <= $kapsamaGun) $aciliyet = 'orta';
            else                                   $aciliyet = 'dusuk';

            $siparis[] = $ortak + [
                'min' => $min,
                'satilan' => $satilan,
                'gunluk_ort' => $gunlukOrt,
                'kalan_gun' => $kalanGun,
                'onerilen' => $onerilenYuvarli,
                'maliyet' => $onerilenYuvarli * $alis,
                'aciliyet' => $aciliyet,
            ];
        }

        // --- Ölü stok ---
        if ($mevcut > 0) {
            $olcut = $sonC ? (new DateTime($sonC)) : null;
            $gunOnce = $olcut ? (int)$bugun->diff($olcut)->days : null;
            if ($sonC === null || $gunOnce >= $oluGun) {
                $oluSermaye += $deger;
                $olu[] = $ortak + [
                    'deger' => $deger,
                    'son_cikis' => $sonC,
                    'gun_once' => $gunOnce, // null = hiç satılmamış
                ];
            }
        }
    }

    // Sıralama
    $aciSira = ['kritik' => 0, 'yuksek' => 1, 'orta' => 2, 'dusuk' => 3];
    usort($siparis, function ($a, $b) use ($aciSira) {
        $c = $aciSira[$a['aciliyet']] <=> $aciSira[$b['aciliyet']];
        if ($c !== 0) return $c;
        $ak = $a['kalan_gun'] ?? PHP_INT_MAX;
        $bk = $b['kalan_gun'] ?? PHP_INT_MAX;
        return $ak <=> $bk;
    });
    usort($olu, fn($a, $b) => $b['deger'] <=> $a['deger']);
    usort($negatif, fn($a, $b) => $a['mevcut'] <=> $b['mevcut']);

    return [
        'ozet' => [
            'envanter_deger' => $envanterDeger,
            'olu_sermaye'    => $oluSermaye,
            'negatif_adet'   => count($negatif),
            'siparis_adet'   => count($siparis),
            'urun_sayisi'    => count($urunler),
        ],
        'siparis' => $siparis,
        'negatif' => $negatif,
        'olu'     => $olu,
    ];
}
