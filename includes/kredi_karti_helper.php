<?php
/**
 * ============================================================
 * KREDİ KARTI TAKİP MODÜLÜ — Yardımcı Fonksiyonlar
 * ------------------------------------------------------------
 * Tasarım: veriyi olabildiğince TÜRET. Kalıcı state yalnızca:
 *   - kk_kartlar          (kart tanımları)
 *   - kk_harcamalar       (işlemler)
 *   - kk_taksitler        (harcama girilince üretilen taksit planı — snapshot)
 *   - kk_ekstreler        (kesimi geçmiş dönemlerin lazy snapshot'ı + ödeme durumu)
 *   - kk_odemeler         (ödemeler)
 *
 * Ekstre görünümü kk_taksitler'den türetilir (tek çekim = 1 taksit satırı).
 * ============================================================
 */

const KK_HARCAMA_TIPLERI = [
    'harcama'     => 'Harcama',
    'iade'        => 'İade / İptal',
    'faiz'        => 'Faiz / Gecikme',
    'aidat'       => 'Kart Aidatı',
    'nakit_avans' => 'Nakit Avans',
];

const KK_TAKSIT_ILK_EKSTRE = [
    'ayni'    => 'Aynı ekstre',
    'sonraki' => 'Sonraki ekstre',
];

/**
 * Harcama kategorileri — Firma Ayarları'ndan JSON, yoksa varsayılan.
 */
function kkKategoriler(): array {
    $raw = function_exists('getFirmaAyar') ? getFirmaAyar('kk_kategoriler') : null;
    if ($raw) {
        $arr = json_decode($raw, true);
        if (is_array($arr) && $arr) {
            return array_values(array_filter(array_map('strval', $arr)));
        }
    }
    return ['Akaryakıt', 'Yedek Parça', 'Market / Gıda', 'Yemek', 'Ofis / Kırtasiye',
            'Kargo / Nakliye', 'Sigorta', 'Abonelik', 'Vergi / Resmi', 'Bakım / Onarım',
            'Seyahat / Konaklama', 'Diğer'];
}

/**
 * Bir (yıl, ay) ve istenen gün için geçerli tarihi döndürür.
 * İstenen gün o ayın gün sayısını aşıyorsa ayın SON gününe sıkıştırılır.
 * (Kesim günü 31 → Şubat'ta 28/29)
 */
function kkClampDay(int $y, int $m, int $day): string {
    // ay 1..12 dışındaysa normalize et (savunmacı)
    while ($m > 12) { $m -= 12; $y++; }
    while ($m < 1)  { $m += 12; $y--; }
    $sonGun = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
    $d = max(1, min($day, $sonGun));
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

/** (yıl, ay)'a n ay ekle/çıkar → [y, m] */
function kkAddMonthsYM(int $y, int $m, int $add): array {
    $total = ($y * 12 + ($m - 1)) + $add;
    return [intdiv($total, 12), ($total % 12) + 1];
}

/**
 * Verilen işlem tarihinin düştüğü EKSTRENİN KESİM TARİHİ (Y-m-d).
 * Kural: işlem günü, o ayın kesim gününe (dahil) eşit/küçükse → bu ayın kesimi;
 *        büyükse → gelecek ayın kesimi.
 */
function kkEkstreDonem(string $islemTarihi, int $kesimGunu): string {
    $t = new DateTime($islemTarihi);
    $y = (int)$t->format('Y');
    $m = (int)$t->format('n');
    $gun = (int)$t->format('j');

    $kesimBuAy = kkClampDay($y, $m, $kesimGunu);
    $kesimBuAyGun = (int)(new DateTime($kesimBuAy))->format('j');

    if ($gun <= $kesimBuAyGun) {
        return $kesimBuAy;
    }
    [$ny, $nm] = kkAddMonthsYM($y, $m, 1);
    return kkClampDay($ny, $nm, $kesimGunu);
}

/** Kesim tarihinden N gün sonrası = son ödeme tarihi (Y-m-d). */
function kkSonOdemeTarihi(string $kesimTarihi, int $gunFarki): string {
    $t = new DateTime($kesimTarihi);
    $t->modify('+' . max(0, $gunFarki) . ' days');
    return $t->format('Y-m-d');
}

/**
 * Bugün için AÇIK (henüz kesilmemiş) dönemin kesim tarihi.
 * Projeksiyon ve "güncel dönem" bu noktadan başlar.
 */
function kkAcikDonem(int $kesimGunu, ?string $bugun = null): string {
    return kkEkstreDonem($bugun ?: date('Y-m-d'), $kesimGunu);
}

/**
 * Taksit planı üret. Tek çekim (N<=1) veya faiz/aidat/nakit_avans → 1 satır.
 * İade → 1 satır, tutar EKSİ.
 * Kuruş yuvarlama farkı 1. taksite biner.
 *
 * @return array<int,array{taksit_no:int,ekstre_donem:string,son_odeme_tarihi:string,tutar:float}>
 */
function kkTaksitPlaniUret(array $kart, string $tarih, float $tutar, int $taksitSayisi, string $tip = 'harcama'): array {
    $kesimGunu = (int)$kart['kesim_gunu'];
    $gunFarki  = (int)$kart['son_odeme_gun_farki'];

    $isaret = ($tip === 'iade') ? -1 : 1;
    $tutar  = abs($tutar);

    // Taksit yalnızca normal harcamada anlamlı
    $N = ($tip === 'harcama') ? max(1, $taksitSayisi) : 1;

    $ilkDonemKesim = kkEkstreDonem($tarih, $kesimGunu);
    if ($N > 1 && ($kart['taksit_ilk_ekstre'] ?? 'sonraki') === 'sonraki') {
        $d = new DateTime($ilkDonemKesim);
        [$ny, $nm] = kkAddMonthsYM((int)$d->format('Y'), (int)$d->format('n'), 1);
        $ilkDonemKesim = kkClampDay($ny, $nm, $kesimGunu);
    }

    $taksitTutar = floor(($tutar / $N) * 100) / 100;
    $ilkTutar    = round($tutar - $taksitTutar * ($N - 1), 2);

    $d0 = new DateTime($ilkDonemKesim);
    $y0 = (int)$d0->format('Y');
    $m0 = (int)$d0->format('n');

    $plan = [];
    for ($i = 1; $i <= $N; $i++) {
        [$yy, $mm] = kkAddMonthsYM($y0, $m0, $i - 1);
        $kesim = kkClampDay($yy, $mm, $kesimGunu);
        $plan[] = [
            'taksit_no'        => $i,
            'ekstre_donem'     => $kesim,
            'son_odeme_tarihi' => kkSonOdemeTarihi($kesim, $gunFarki),
            'tutar'            => round($isaret * ($i === 1 ? $ilkTutar : $taksitTutar), 2),
        ];
    }
    return $plan;
}

/**
 * Bir harcamanın taksit satırlarını (yeniden) yaz.
 * Harcama ekle/düzenle içinde, AÇIK transaction'da çağrılır.
 */
function kkHarcamaTaksitleriYaz(PDO $db, int $harcamaId): void {
    $h = $db->prepare("SELECT * FROM `kk_harcamalar` WHERE `id`=?");
    $h->execute([$harcamaId]);
    $harcama = $h->fetch();
    if (!$harcama) throw new Exception('Harcama bulunamadı: ' . $harcamaId);

    $k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
    $k->execute([$harcama['kart_id']]);
    $kart = $k->fetch();
    if (!$kart) throw new Exception('Kart bulunamadı: ' . $harcama['kart_id']);

    $db->prepare("DELETE FROM `kk_taksitler` WHERE `harcama_id`=?")->execute([$harcamaId]);

    if ($harcama['durum'] !== 'aktif') return; // iptal harcama → taksit yok

    $plan = kkTaksitPlaniUret($kart, $harcama['tarih'], (float)$harcama['tutar'], (int)$harcama['taksit_sayisi'], $harcama['tip']);
    $ins = $db->prepare("INSERT INTO `kk_taksitler`
        (`harcama_id`,`kart_id`,`taksit_no`,`ekstre_donem`,`son_odeme_tarihi`,`tutar`)
        VALUES (?,?,?,?,?,?)");
    foreach ($plan as $t) {
        $ins->execute([$harcamaId, $harcama['kart_id'], $t['taksit_no'], $t['ekstre_donem'], $t['son_odeme_tarihi'], $t['tutar']]);
    }
}

/**
 * KK harcamasının bağlı olduğu cari (genelde tedarikçi) üzerindeki bakiye etkisini
 * senkronize eder. "Sil + gerekiyorsa yeniden oluştur" deseni — kkHarcamaTaksitleriYaz
 * ile aynı mantık: her çağrıda önce eski etki tamamen geri alınır, sonra (harcama aktifse
 * ve koşullar uygunsa) yeniden hesaplanıp uygulanır. Böylece düzenleme/iptal/silme gibi
 * hangi yoldan çağrılırsa çağrılsın bakiye hep doğru kalır.
 *
 * Yön: 'harcama' tipi = kredi kartıyla o cariye (tedarikçiye) ödeme yapıldı → cariye
 * olan borcumuz azalır → bakiye ARTAR (tediye ile aynı yön). 'iade' tipi bunun tersidir.
 * faiz/aidat/nakit_avans kartın kendi masrafıdır, bir cariye ödeme değildir — etkilemez.
 *
 * Çağıran transaction açmaz; bu fonksiyon çağıranın transaction'ı içinde çalışır.
 */
function kkHarcamaCariSenkronize(PDO $db, int $harcamaId): void {
    // 1) Eski etkiyi geri al (varsa)
    $eski = $db->prepare("SELECT `id`,`cari_id`,`borc`,`alacak` FROM `hareketler` WHERE `kk_harcama_id`=?");
    $eski->execute([$harcamaId]);
    $eskiHareket = $eski->fetch();
    if ($eskiHareket) {
        $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` - ? + ? WHERE `id`=?")
           ->execute([$eskiHareket['borc'], $eskiHareket['alacak'], $eskiHareket['cari_id']]);
        $db->prepare("DELETE FROM `hareketler` WHERE `id`=?")->execute([$eskiHareket['id']]);
    }

    // 2) Harcama hâlâ var mı, aktif mi, koşullar uygun mu?
    $h = $db->prepare("SELECT * FROM `kk_harcamalar` WHERE `id`=?");
    $h->execute([$harcamaId]);
    $harcama = $h->fetch();
    if (!$harcama) return;
    if ($harcama['durum'] !== 'aktif') return;
    if (!$harcama['cari_id']) return;
    if (!in_array($harcama['tip'], ['harcama', 'iade'], true)) return;

    $tutar = (float)$harcama['tutar'];
    if ($tutar <= 0) return;

    if ($harcama['tip'] === 'harcama') {
        $borc = $tutar; $alacak = 0.0;
    } else { // iade — önceki ödemenin ters kaydı
        $borc = 0.0; $alacak = $tutar;
    }

    $kartAdi = $db->prepare("SELECT `kart_adi` FROM `kk_kartlar` WHERE `id`=?");
    $kartAdi->execute([$harcama['kart_id']]);
    $kAd = $kartAdi->fetchColumn();

    $aciklama = ($harcama['aciklama'] ? $harcama['aciklama'] . ' — ' : '') . 'Kredi kartı ile ödeme' . ($kAd ? " ($kAd)" : '');

    $db->prepare("INSERT INTO `hareketler` (`cari_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`kk_harcama_id`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
       ->execute([$harcama['cari_id'], $harcama['tarih'], 'KK-' . $harcamaId, 'Kredi Kartı Ödemesi', $aciklama, $borc, $alacak, $harcamaId, $harcama['created_by']]);

    $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? - ? WHERE `id`=?")
       ->execute([$borc, $alacak, $harcama['cari_id']]);
}

/**
 * Tek bir kart için özet finansal tablo.
 *  - toplam_yukumluluk : devir + tüm aktif taksitler − ödemeler  (limitin ne kadarı bloke)
 *  - guncel_borc        : devir + kesilmiş/açık döneme kadar taksitler − ödemeler
 *  - donem_ici          : açık dönemde biriken tutar
 *  - vadesi_gecmis      : son ödeme tarihi geçmiş ve kapatılmamış tutar (FIFO)
 *  - kullanilabilir_limit, doluluk_yuzde
 *  - sonraki_kesim, sonraki_son_odeme
 */
function kkKartOzet(PDO $db, array $kart, ?string $bugun = null): array {
    $bugun = $bugun ?: date('Y-m-d');
    $kartId = (int)$kart['id'];
    $kesimGunu = (int)$kart['kesim_gunu'];
    $acikDonem = kkAcikDonem($kesimGunu, $bugun);

    $devir = (float)$kart['devir_bakiye'];

    $tumTaksit = (float)$db->query("SELECT COALESCE(SUM(tutar),0) FROM `kk_taksitler` WHERE `kart_id`=$kartId")->fetchColumn();

    $st = $db->prepare("SELECT COALESCE(SUM(tutar),0) FROM `kk_taksitler` WHERE `kart_id`=? AND `ekstre_donem` <= ?");
    $st->execute([$kartId, $acikDonem]);
    $kesilmisTaksit = (float)$st->fetchColumn();

    $st = $db->prepare("SELECT COALESCE(SUM(tutar),0) FROM `kk_taksitler` WHERE `kart_id`=? AND `ekstre_donem` = ?");
    $st->execute([$kartId, $acikDonem]);
    $donemIci = (float)$st->fetchColumn();

    $st = $db->prepare("SELECT COALESCE(SUM(tutar),0) FROM `kk_taksitler` WHERE `kart_id`=? AND `son_odeme_tarihi` < ?");
    $st->execute([$kartId, $bugun]);
    $vadesiGelmis = (float)$st->fetchColumn();

    $odenen = (float)$db->query("SELECT COALESCE(SUM(tutar),0) FROM `kk_odemeler` WHERE `kart_id`=$kartId")->fetchColumn();

    // Devir borcu, ilk ekstre dönemine dahil edilir. O dönemin son ödemesi geçmişse (ya da
    // devir_son_odeme elle geçmişe girildiyse) devir de "vadesi geçmiş" sayılır.
    $ilkDonem = $db->query("SELECT MIN(ekstre_donem) FROM `kk_taksitler` WHERE `kart_id`=$kartId")->fetchColumn();
    $devirVadeGecti = false;
    if (!empty($kart['devir_son_odeme']) && $kart['devir_son_odeme'] < $bugun) {
        $devirVadeGecti = true;
    } elseif ($ilkDonem && kkSonOdemeTarihi($ilkDonem, (int)$kart['son_odeme_gun_farki']) < $bugun) {
        $devirVadeGecti = true;
    }

    $toplamYukumluluk = round($devir + $tumTaksit - $odenen, 2);
    $guncelBorc       = round($devir + $kesilmisTaksit - $odenen, 2);
    $vadesiGecmis     = round(max(0, ($devirVadeGecti ? $devir : 0) + $vadesiGelmis - $odenen), 2);

    $limit = (float)$kart['kart_limiti'];
    $kullanilabilir = round($limit - max(0, $toplamYukumluluk), 2);
    $doluluk = $limit > 0 ? round(max(0, $toplamYukumluluk) / $limit * 100, 1) : 0;

    $sonrakiSonOdeme = kkSonOdemeTarihi($acikDonem, (int)$kart['son_odeme_gun_farki']);

    return [
        'toplam_yukumluluk'   => $toplamYukumluluk,
        'guncel_borc'         => $guncelBorc,
        'donem_ici'           => round($donemIci, 2),
        'vadesi_gecmis'       => $vadesiGecmis,
        'odenen_toplam'       => round($odenen, 2),
        'kullanilabilir_limit'=> $kullanilabilir,
        'doluluk_yuzde'       => $doluluk,
        'sonraki_kesim'       => $acikDonem,
        'sonraki_son_odeme'   => $sonrakiSonOdeme,
        'gecikmis'            => $vadesiGecmis > 0.01,
        'yaklasan'            => ($guncelBorc > 0.01)
                                 && ($sonrakiSonOdeme >= $bugun)
                                 && ((new DateTime($bugun))->diff(new DateTime($sonrakiSonOdeme))->days <= 3),
    ];
}

/**
 * Kart listesi + özet (liste sayfası için).
 */
function kkKartlarOzet(PDO $db, bool $sadeceAktif = true): array {
    $sql = "SELECT k.*, ka.ad AS kasa_ad FROM `kk_kartlar` k
            LEFT JOIN `kasalar` ka ON k.odeme_kasa_id = ka.id";
    if ($sadeceAktif) $sql .= " WHERE k.is_active = 1";
    $sql .= " ORDER BY k.is_active DESC, k.banka_ad, k.kart_adi";
    $kartlar = $db->query($sql)->fetchAll();

    foreach ($kartlar as &$k) {
        try { kkEkstreleriGuncelle($db, (int)$k['id']); } catch (Throwable $e) {}
        $k['ozet'] = kkKartOzet($db, $k);
    }
    unset($k);
    return $kartlar;
}

/**
 * Gelecek ekstre projeksiyonu — önümüzdeki $ay dönem.
 * @return array<int,array{ekstre_donem:string,son_odeme_tarihi:string,taksit_toplam:float,kalem:int,tekcekim:float,taksitli:float}>
 */
function kkProjeksiyon(PDO $db, array $kart, int $ay = 12, ?string $bugun = null): array {
    $kartId = (int)$kart['id'];
    $kesimGunu = (int)$kart['kesim_gunu'];
    $gunFarki = (int)$kart['son_odeme_gun_farki'];
    $bas = kkAcikDonem($kesimGunu, $bugun ?: date('Y-m-d'));

    $rows = $db->prepare("
        SELECT t.ekstre_donem,
               SUM(t.tutar) AS taksit_toplam,
               COUNT(*) AS kalem,
               SUM(CASE WHEN h.taksit_sayisi <= 1 THEN t.tutar ELSE 0 END) AS tekcekim,
               SUM(CASE WHEN h.taksit_sayisi > 1  THEN t.tutar ELSE 0 END) AS taksitli
        FROM `kk_taksitler` t
        JOIN `kk_harcamalar` h ON h.id = t.harcama_id AND h.durum = 'aktif'
        WHERE t.kart_id = ? AND t.ekstre_donem >= ?
        GROUP BY t.ekstre_donem
        ORDER BY t.ekstre_donem
        LIMIT $ay
    ");
    $rows->execute([$kartId, $bas]);
    $veri = [];
    foreach ($rows->fetchAll() as $r) {
        $veri[$r['ekstre_donem']] = [
            'ekstre_donem'     => $r['ekstre_donem'],
            'son_odeme_tarihi' => kkSonOdemeTarihi($r['ekstre_donem'], $gunFarki),
            'taksit_toplam'    => round((float)$r['taksit_toplam'], 2),
            'kalem'            => (int)$r['kalem'],
            'tekcekim'         => round((float)$r['tekcekim'], 2),
            'taksitli'         => round((float)$r['taksitli'], 2),
        ];
    }

    // Boş dönemleri de doldur (kesintisiz 12 ay çizelgesi)
    $d = new DateTime($bas);
    $sonuc = [];
    for ($i = 0; $i < $ay; $i++) {
        [$yy, $mm] = kkAddMonthsYM((int)$d->format('Y'), (int)$d->format('n'), $i);
        $kesim = kkClampDay($yy, $mm, $kesimGunu);
        $sonuc[] = $veri[$kesim] ?? [
            'ekstre_donem'     => $kesim,
            'son_odeme_tarihi' => kkSonOdemeTarihi($kesim, $gunFarki),
            'taksit_toplam'    => 0.0,
            'kalem'            => 0,
            'tekcekim'         => 0.0,
            'taksitli'         => 0.0,
        ];
    }
    return $sonuc;
}

/**
 * Kesimi geçmiş dönemlerin ekstre snapshot'larını (yeniden) oluşturur.
 * İdempotent — her çağrıda geçmiş tüm dönemleri baştan hesaplar.
 * Ödeme mahsubu:
 *   - ekstre_id işaretli ödemeler → doğrudan o ekstreye
 *   - işaretsiz ("genel") ödemeler → FIFO, en eski kapanmamış ekstreden başlayarak
 */
function kkEkstreleriGuncelle(PDO $db, int $kartId): void {
    $k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
    $k->execute([$kartId]);
    $kart = $k->fetch();
    if (!$kart) return;

    $kesimGunu = (int)$kart['kesim_gunu'];
    $gunFarki  = (int)$kart['son_odeme_gun_farki'];
    $asgariOran = (float)$kart['asgari_oran'];
    $bugun = date('Y-m-d');
    $acikDonem = kkAcikDonem($kesimGunu, $bugun);

    // İlk hareket dönemi
    $ilk = $db->prepare("SELECT MIN(ekstre_donem) FROM `kk_taksitler` WHERE `kart_id`=?");
    $ilk->execute([$kartId]);
    $ilkDonem = $ilk->fetchColumn();
    if (!$ilkDonem) {
        // Hiç taksit yok — devir varsa tek bir açılış ekstresi anlamsız; snapshot'ları temizle
        $db->prepare("DELETE FROM `kk_ekstreler` WHERE `kart_id`=?")->execute([$kartId]);
        return;
    }

    // Dönem dizisi: ilk dönem → açık dönemden bir önceki (kapanmış son dönem)
    $d = new DateTime($ilkDonem);
    $y0 = (int)$d->format('Y'); $m0 = (int)$d->format('n');

    // taksit toplamları (tek çekim / taksitli ayrımı) — dönem bazında
    $tS = $db->prepare("
        SELECT t.ekstre_donem,
               SUM(CASE WHEN h.taksit_sayisi <= 1 THEN t.tutar ELSE 0 END) AS tekcekim,
               SUM(CASE WHEN h.taksit_sayisi > 1  THEN t.tutar ELSE 0 END) AS taksitli
        FROM `kk_taksitler` t
        JOIN `kk_harcamalar` h ON h.id = t.harcama_id AND h.durum='aktif'
        WHERE t.kart_id = ?
        GROUP BY t.ekstre_donem
    ");
    $tS->execute([$kartId]);
    $donemHareket = [];
    foreach ($tS->fetchAll() as $r) {
        $donemHareket[$r['ekstre_donem']] = ['tekcekim' => (float)$r['tekcekim'], 'taksitli' => (float)$r['taksitli']];
    }

    // İşaretli ödemeler (ekstre_id) — snapshot id yerine kesim_tarihi ile eşleştireceğiz
    $oTag = $db->prepare("
        SELECT e.kesim_tarihi, COALESCE(SUM(o.tutar),0) AS toplam
        FROM `kk_odemeler` o JOIN `kk_ekstreler` e ON e.id = o.ekstre_id
        WHERE o.kart_id = ? AND o.ekstre_id IS NOT NULL
        GROUP BY e.kesim_tarihi
    ");
    $oTag->execute([$kartId]);
    $isaretliOdeme = [];
    foreach ($oTag->fetchAll() as $r) $isaretliOdeme[$r['kesim_tarihi']] = (float)$r['toplam'];

    // İşaretsiz genel ödeme havuzu + geçersiz ekstre_id'li ödemeler (silinmiş snapshot'a bağlı) de havuza girer
    $gecerliEkstreIdler = $db->query("SELECT id FROM `kk_ekstreler` WHERE `kart_id`=$kartId")->fetchAll(PDO::FETCH_COLUMN);
    if ($gecerliEkstreIdler) {
        $ph = implode(',', array_fill(0, count($gecerliEkstreIdler), '?'));
        $gq = $db->prepare("SELECT COALESCE(SUM(tutar),0) FROM `kk_odemeler` WHERE `kart_id`=? AND (`ekstre_id` IS NULL OR `ekstre_id` NOT IN ($ph))");
        $gq->execute(array_merge([$kartId], $gecerliEkstreIdler));
        $genelOdeme = (float)$gq->fetchColumn();
    } else {
        $genelOdeme = (float)$db->query("SELECT COALESCE(SUM(tutar),0) FROM `kk_odemeler` WHERE `kart_id`=$kartId")->fetchColumn();
    }

    // Snapshot'ları UPSERT ile üret (id'ler korunur → kk_odemeler.ekstre_id kırılmaz)
    $ins = $db->prepare("INSERT INTO `kk_ekstreler`
        (`kart_id`,`donem_baslangic`,`kesim_tarihi`,`son_odeme_tarihi`,`onceki_devir`,`donem_tekcekim`,`donem_taksit`,`toplam_borc`,`asgari_odeme`,`odenen`,`durum`)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
        `donem_baslangic`=VALUES(`donem_baslangic`), `son_odeme_tarihi`=VALUES(`son_odeme_tarihi`),
        `onceki_devir`=VALUES(`onceki_devir`), `donem_tekcekim`=VALUES(`donem_tekcekim`),
        `donem_taksit`=VALUES(`donem_taksit`), `toplam_borc`=VALUES(`toplam_borc`),
        `asgari_odeme`=VALUES(`asgari_odeme`), `odenen`=VALUES(`odenen`), `durum`=VALUES(`durum`)");
    $islenenKesimler = [];

    $devir = (float)$kart['devir_bakiye'];
    $i = 0;
    $guard = 0;
    while ($guard++ < 600) {
        [$yy, $mm] = kkAddMonthsYM($y0, $m0, $i);
        $kesim = kkClampDay($yy, $mm, $kesimGunu);
        if ($kesim >= $acikDonem) break; // açık ve gelecek dönemlerin snapshot'ı olmaz

        $hareket = $donemHareket[$kesim] ?? ['tekcekim' => 0.0, 'taksitli' => 0.0];
        $tekcekim = round($hareket['tekcekim'], 2);
        $taksitli = round($hareket['taksitli'], 2);
        $toplamBorc = round($devir + $tekcekim + $taksitli, 2);

        // ödeme mahsubu: önce işaretli, sonra genel havuzdan FIFO
        $odenen = $isaretliOdeme[$kesim] ?? 0.0;
        $kalan = $toplamBorc - $odenen;
        if ($kalan > 0.01 && $genelOdeme > 0.01) {
            $uygula = min($kalan, $genelOdeme);
            $odenen += $uygula;
            $genelOdeme -= $uygula;
        }
        $odenen = round($odenen, 2);

        $asgari = round(max(0, $toplamBorc) * $asgariOran / 100, 2);
        $sonOdeme = kkSonOdemeTarihi($kesim, $gunFarki);

        if ($toplamBorc <= 0.01 || $odenen >= $toplamBorc - 0.01) {
            $durum = 'odendi';
        } elseif ($sonOdeme < $bugun) {
            $durum = 'gecikmis';
        } elseif ($odenen > 0.01) {
            $durum = 'kismi';
        } else {
            $durum = 'acik';
        }

        [$py, $pm] = kkAddMonthsYM($y0, $m0, $i - 1);
        $oncekiKesim = kkClampDay($py, $pm, $kesimGunu);
        $donemBas = (new DateTime($oncekiKesim))->modify('+1 day')->format('Y-m-d');

        $ins->execute([
            $kartId, $donemBas, $kesim, $sonOdeme,
            round($devir, 2), $tekcekim, $taksitli, $toplamBorc, $asgari, $odenen, $durum,
        ]);
        $islenenKesimler[] = $kesim;

        // sonraki döneme devreden bakiye
        $devir = round($toplamBorc - $odenen, 2);
        $i++;
    }

    // Artık geçerli olmayan snapshot'ları temizle (harcaması silinen dönemler, açık/gelecek dönemler)
    if ($islenenKesimler) {
        $ph = implode(',', array_fill(0, count($islenenKesimler), '?'));
        $del = $db->prepare("DELETE FROM `kk_ekstreler` WHERE `kart_id`=? AND `kesim_tarihi` NOT IN ($ph)");
        $del->execute(array_merge([$kartId], $islenenKesimler));
    } else {
        $db->prepare("DELETE FROM `kk_ekstreler` WHERE `kart_id`=?")->execute([$kartId]);
    }
}

/** Sıradaki kart kodu (KK001, KK002…) */
function kkKartKodUret(PDO $db): string {
    $son = $db->query("SELECT `kod` FROM `kk_kartlar` WHERE `kod` LIKE 'KK%' ORDER BY `id` DESC LIMIT 1")->fetchColumn();
    $num = $son ? ((int)substr($son, 2)) + 1 : 1;
    return 'KK' . str_pad((string)$num, 3, '0', STR_PAD_LEFT);
}

/** Kart adının kısa etiketi: "Garanti · Bonus ****1234" */
function kkKartEtiket(array $kart): string {
    $s = trim(($kart['banka_ad'] ?? '') . ' · ' . ($kart['kart_adi'] ?? ''));
    if (!empty($kart['son_dort'])) $s .= ' ****' . $kart['son_dort'];
    return $s;
}

/**
 * Yaklaşan / geciken kart ödemeleri — dashboard bildirimi ve rapor için.
 * Aktif kartlar üzerinde çalışır; her kart için güncel özet + sonraki son ödeme.
 *
 * @return array<int,array{kart:array,ozet:array,gun_kaldi:int,durum:string}>
 */
function kkYaklasanOdemeler(PDO $db, int $ufukGun = 7): array {
    try { $kartlar = $db->query("SELECT * FROM `kk_kartlar` WHERE `is_active`=1")->fetchAll(); }
    catch (Throwable $e) { return []; }

    $bugun = new DateTime(date('Y-m-d'));
    $out = [];
    foreach ($kartlar as $k) {
        try { kkEkstreleriGuncelle($db, (int)$k['id']); } catch (Throwable $e) {}
        $o = kkKartOzet($db, $k);

        if ($o['vadesi_gecmis'] > 0.01) {
            $out[] = ['kart' => $k, 'ozet' => $o, 'gun_kaldi' => -1, 'durum' => 'gecikmis'];
            continue;
        }
        if ($o['guncel_borc'] > 0.01) {
            $sonOd = new DateTime($o['sonraki_son_odeme']);
            $gun = (int)$bugun->diff($sonOd)->format('%r%a');
            if ($gun >= 0 && $gun <= $ufukGun) {
                $out[] = ['kart' => $k, 'ozet' => $o, 'gun_kaldi' => $gun, 'durum' => 'yaklasan'];
            }
        }
    }
    usort($out, fn($a, $b) => $a['gun_kaldi'] <=> $b['gun_kaldi']);
    return $out;
}

// ============================================================
// ÖDEMELER — tek kaynak (kart detayı, Ödeme Yap ve Ödemeler sayfaları kullanır)
// ============================================================

const KK_ODEME_TIPLERI = [
    'tam'    => 'Tam ödeme',
    'asgari' => 'Asgari',
    'kismi'  => 'Kısmi',
    'manuel' => 'Diğer',
];

/**
 * Ödeme ekranı için borç özeti ve hazır tutar önerileri.
 * son_ekstre_kalan: kesilmiş tüm dönemlerden ödenmemiş borç (son ekstre devirleri içerir)
 */
function kkOdemeOneri(PDO $db, array $kart): array {
    try { kkEkstreleriGuncelle($db, (int)$kart['id']); } catch (Throwable $e) {}
    $ozet = kkKartOzet($db, $kart);
    $st = $db->prepare("SELECT * FROM `kk_ekstreler` WHERE `kart_id`=? ORDER BY `kesim_tarihi` DESC LIMIT 1");
    $st->execute([(int)$kart['id']]);
    $son = $st->fetch() ?: null;
    return [
        'ozet'             => $ozet,
        'son_ekstre'       => $son,
        'son_ekstre_kalan' => $son ? max(0, round($son['toplam_borc'] - $son['odenen'], 2)) : 0.0,
        'asgari_kalan'     => $son ? max(0, round($son['asgari_odeme'] - $son['odenen'], 2)) : 0.0,
        'toplam_borc'      => max(0, $ozet['toplam_yukumluluk']),
    ];
}

/**
 * Ödeme ekle / güncelle. Transaction'ı ÇAĞIRAN açar.
 * $v: tarih, tutar, ekstre_id, kasa_id, tip, aciklama
 * Güncellemede eski kasa hareketi silinip yenisi yazılır (kasa bakiyesi tutarlı kalır).
 * @return int ödeme id
 */
function kkOdemeKaydet(PDO $db, array $kart, array $v, ?int $odemeId = null): int {
    $kartId = (int)$kart['id'];
    $tarih  = (string)($v['tarih'] ?? '');
    $tutar  = round((float)($v['tutar'] ?? 0), 2);
    $ekstreId = (int)($v['ekstre_id'] ?? 0) ?: null;
    $kasaId = (int)($v['kasa_id'] ?? 0) ?: null;
    $tip    = array_key_exists($v['tip'] ?? '', KK_ODEME_TIPLERI) ? $v['tip'] : 'manuel';
    $not    = mb_substr(trim((string)($v['aciklama'] ?? '')), 0, 255);

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tarih, $tm) || !checkdate((int)$tm[2], (int)$tm[3], (int)$tm[1])) throw new Exception('Geçerli bir ödeme tarihi girin.');
    if ($tutar <= 0) throw new Exception('Ödeme tutarı sıfırdan büyük olmalı.');
    if ($ekstreId) {
        $e = $db->prepare("SELECT COUNT(*) FROM `kk_ekstreler` WHERE `id`=? AND `kart_id`=?");
        $e->execute([$ekstreId, $kartId]);
        if (!$e->fetchColumn()) throw new Exception('Seçilen ekstre bu karta ait değil.');
    }

    $eski = null;
    if ($odemeId) {
        $o = $db->prepare("SELECT * FROM `kk_odemeler` WHERE `id`=? AND `kart_id`=?");
        $o->execute([$odemeId, $kartId]);
        $eski = $o->fetch();
        if (!$eski) throw new Exception('Ödeme bulunamadı.');
        if (!empty($eski['kasa_hareket_id'])) kkOdemeKasaHareketiSil($db, (int)$eski['kasa_hareket_id']);
    }

    $khId = null;
    if ($kasaId) {
        $kc = $db->prepare("SELECT COUNT(*) FROM `kasalar` WHERE `id`=? AND `is_active`=1");
        $kc->execute([$kasaId]);
        if (!$kc->fetchColumn()) throw new Exception('Seçilen kasa geçersiz veya pasif.');
        $khId = kasaHareketYaz($db, [
            'kasa_id'    => $kasaId,
            'tarih'      => $tarih,
            'tip'        => 'cikis',
            'islem_tipi' => 'gider',
            'tutar'      => $tutar,
            'belge_no'   => $kart['kod'],
            'aciklama'   => 'Kredi kartı ödemesi — ' . kkKartEtiket($kart) . ($not !== '' ? ' · ' . $not : ''),
        ]);
    }

    if ($eski) {
        $db->prepare("UPDATE `kk_odemeler` SET `ekstre_id`=?,`tarih`=?,`tutar`=?,`kasa_id`=?,`kasa_hareket_id`=?,`tip`=?,`aciklama`=? WHERE `id`=?")
           ->execute([$ekstreId, $tarih, $tutar, $kasaId, $khId, $tip, $not, $odemeId]);
        $id = $odemeId;
    } else {
        $db->prepare("INSERT INTO `kk_odemeler` (`kart_id`,`ekstre_id`,`tarih`,`tutar`,`kasa_id`,`kasa_hareket_id`,`tip`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$kartId, $ekstreId, $tarih, $tutar, $kasaId, $khId, $tip, $not, $_SESSION['user_id'] ?? null]);
        $id = (int)$db->lastInsertId();
    }
    kkEkstreleriGuncelle($db, $kartId);
    return $id;
}

/** Ödemeyi ve bağlı kasa hareketini sil. Transaction'ı ÇAĞIRAN açar. @return int|null kart id */
function kkOdemeSil(PDO $db, int $odemeId, ?int $kartId = null): ?int {
    $sql = "SELECT * FROM `kk_odemeler` WHERE `id`=?" . ($kartId ? " AND `kart_id`=?" : "");
    $o = $db->prepare($sql);
    $o->execute($kartId ? [$odemeId, $kartId] : [$odemeId]);
    $od = $o->fetch();
    if (!$od) return null;
    if (!empty($od['kasa_hareket_id'])) kkOdemeKasaHareketiSil($db, (int)$od['kasa_hareket_id']);
    $db->prepare("DELETE FROM `kk_odemeler` WHERE `id`=?")->execute([$odemeId]);
    kkEkstreleriGuncelle($db, (int)$od['kart_id']);
    return (int)$od['kart_id'];
}

function kkOdemeKasaHareketiSil(PDO $db, int $khId): void {
    $kh = $db->prepare("SELECT `kasa_id` FROM `kasa_hareketler` WHERE `id`=?");
    $kh->execute([$khId]);
    $kasa = $kh->fetchColumn();
    $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$khId]);
    if ($kasa && function_exists('updateKasaBakiye')) updateKasaBakiye((int)$kasa);
}

/** Bu kasa hareketi bir kredi kartı ödemesine bağlı mı? (kasa modülünde düzenleme/silme koruması) */
function kkKasaHareketOdemesi(PDO $db, int $khId): ?array {
    try {
        $st = $db->prepare("SELECT o.*, k.banka_ad, k.kart_adi, k.son_dort FROM `kk_odemeler` o JOIN `kk_kartlar` k ON k.id=o.kart_id WHERE o.`kasa_hareket_id`=? LIMIT 1");
        $st->execute([$khId]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}
