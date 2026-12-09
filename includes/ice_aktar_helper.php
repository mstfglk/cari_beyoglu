<?php
/**
 * ============================================================
 * ALIŞ FATURASI XML İÇE AKTARMA MODÜLÜ — YARDIMCI FONKSİYONLAR
 * ------------------------------------------------------------
 * Tedarikçiden gelen e-Fatura/e-Arşiv (UBL-TR) XML'lerini okuyup
 * "taslak" olarak sisteme alır; kullanıcı stok kartı eşleştirmesini
 * gözden geçirip onaylayınca GERÇEK alış faturasına (faturalar +
 * fatura_kalemler + stok_hareketler + cari hareket) dönüştürür.
 *
 * Tasarım ilkeleri:
 *  - XPath sorguları local-name() ile yazılır → entegratörler arası
 *    namespace URI/prefix farklarına karşı dayanıklı.
 *  - Satır tutarı HER ZAMAN XML'in LineExtensionAmount alanından (KDV
 *    hariç, iskonto sonrası net tutar) türetilir; birim_fiyat = net/miktar,
 *    indirim_orani = 0. Böylece entegratörün iskontoyu nasıl temsil
 *    ettiğinden bağımsız olarak fatura toplamı XML ile bire bir tutar.
 *  - Onay adımına kadar hiçbir şey `faturalar`/`stok` tablosuna yazılmaz.
 *
 * "KDV DAHİL + KDV=0" KURALI (Firma Ayarları → ice_aktar_kdv_dahil, vars. AÇIK):
 *  İşletmenin kendi çalışma biçimi — stok kartlarına maliyet/satış fiyatı
 *  KDV dahil tek rakam olarak girilir, KDV oranı 0 bırakılır (bir daha KDV
 *  eklenmesin diye). XML'in kendisi HER ZAMAN doğru net+KDV taşır (resmi
 *  belge, dokunulmaz) — dönüşüm yalnızca `iceAktarDosyaIsle()`'nin taslak
 *  satırı yazarken uyguladığı bir adımdır: `birim_fiyat = net*(1+kdv/100)`,
 *  `kdv_orani = 0`, gerçek oran `orijinal_kdv_orani`da saklanır (denetim
 *  izi + onay ekranında bilgi notu için). Toplam tutar bu dönüşümden
 *  ETKİLENMEZ — sadece KDV'nin nerede göründüğü değişir.
 * ============================================================
 */

const ICE_AKTAR_FATURA_TIPLERI = [
    'alis'       => 'Alış Faturası',
    'iade_alis'  => 'Alış İade Faturası',
];

/** XML içe aktarımda "KDV dahil tek fiyat + KDV oranı 0" kuralı aktif mi? (Firma Ayarları) */
function iceAktarKdvDahilAktifMi(): bool {
    if (!function_exists('getFirmaAyar')) return true;
    $v = getFirmaAyar('ice_aktar_kdv_dahil');
    return $v === null || $v === '1'; // ayar hiç yoksa da varsayılan olarak açık
}

/** UN/ECE birim kodunu okunur Türkçe birime çevirir. Bilinmeyen kod ise olduğu gibi döner. */
function iceAktarBirimCevir(?string $unitCode): string {
    $map = [
        'C62' => 'Adet', 'NIU' => 'Adet', 'H87' => 'Adet', 'EA' => 'Adet',
        'KGM' => 'Kg', 'GRM' => 'Kg',
        'LTR' => 'Lt', 'MLT' => 'Lt',
        'MTR' => 'Mt', 'CMT' => 'Mt',
        'MTK' => 'm²', 'MTQ' => 'm³',
        'PA'  => 'Paket', 'PK'  => 'Paket',
        'BX'  => 'Kutu',
        'SET' => 'Takım',
    ];
    $u = strtoupper(trim((string)$unitCode));
    return $map[$u] ?? ($u !== '' ? $u : 'Adet');
}

/**
 * XPath yardımcı — ilk eşleşen düğümün metnini döner, yoksa null.
 */
function iceAktarXp1(DOMXPath $xp, string $expr, ?DOMNode $ctx = null): ?string {
    $nodes = $ctx ? $xp->query($expr, $ctx) : $xp->query($expr);
    if ($nodes === false || $nodes->length === 0) return null;
    $v = trim($nodes->item(0)->textContent);
    return $v === '' ? null : $v;
}

function iceAktarXpAttr(DOMXPath $xp, string $expr, string $attr, ?DOMNode $ctx = null): ?string {
    $nodes = $ctx ? $xp->query($expr, $ctx) : $xp->query($expr);
    if ($nodes === false || $nodes->length === 0) return null;
    $node = $nodes->item(0);
    if (!$node->attributes) return null;
    $a = $node->attributes->getNamedItem($attr);
    return $a ? trim($a->nodeValue) : null;
}

function iceAktarNum(?string $s): float {
    if ($s === null) return 0.0;
    $s = trim($s);
    if ($s === '') return 0.0;
    // UBL sayıları nokta ondalık ayraçlı standart XML sayılarıdır (virgül değil)
    return (float)$s;
}

/**
 * UBL-TR e-Fatura/e-Arşiv XML metnini ayrıştırır.
 *
 * @param string $xmlIcerik Ham XML dosya içeriği
 * @param string $dosyaAdi  Sadece hata mesajlarında göstermek için
 * @return array{basari:bool,hata:?string,ettn:?string,fatura_no:?string,fatura_tarih:?string,
 *               fatura_tipi_xml:?string,tedarikci_vkn:?string,tedarikci_unvan:?string,
 *               xml_genel_toplam:float,kalemler:array}
 */
function iceAktarUblOku(string $xmlIcerik, string $dosyaAdi = ''): array {
    $hata = function (string $msg) use ($dosyaAdi) {
        return ['basari' => false, 'hata' => trim(($dosyaAdi ? "[$dosyaAdi] " : '') . $msg), 'kalemler' => []];
    };

    if (trim($xmlIcerik) === '') return $hata('Dosya boş.');

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->substituteEntities = false;
    $dom->resolveExternals = false;
    // XXE koruması: PHP 8+ DOMDocument varsayılan olarak harici varlık yüklemeyi
    // reddeder; LIBXML_NONET ağ üzerinden varlık çözümlemesini de ayrıca kapatır.
    $loadOk = @$dom->loadXML($xmlIcerik, LIBXML_NONET);
    if (!$loadOk) {
        $err = libxml_get_errors();
        libxml_clear_errors();
        $msg = $err ? trim($err[0]->message) : 'bilinmeyen ayrıştırma hatası';
        return $hata('Geçerli bir XML dosyası değil: ' . $msg);
    }

    $xp = new DOMXPath($dom);
    $root = $dom->documentElement;
    if (!$root || strtolower($root->localName) !== 'invoice') {
        return $hata('Bu dosya tanınan bir e-Fatura/e-Arşiv (UBL Invoice) XML\'i değil (kök eleman: ' . ($root ? $root->localName : '?') . ').');
    }

    // ---- Başlık bilgileri ----
    $ettn = iceAktarXp1($xp, '/*[local-name()="Invoice"]/*[local-name()="UUID"]');
    $faturaNo = iceAktarXp1($xp, '/*[local-name()="Invoice"]/*[local-name()="ID"]');
    $tarihRaw = iceAktarXp1($xp, '/*[local-name()="Invoice"]/*[local-name()="IssueDate"]');
    $faturaTarih = null;
    if ($tarihRaw && preg_match('/^(\d{4}-\d{2}-\d{2})/', $tarihRaw, $m)) $faturaTarih = $m[1];
    $tipXml = iceAktarXp1($xp, '/*[local-name()="Invoice"]/*[local-name()="InvoiceTypeCode"]');

    // Tedarikçi (AccountingSupplierParty) — VKN/TCKN + unvan
    $supplierNode = $xp->query('//*[local-name()="AccountingSupplierParty"]//*[local-name()="Party"]')->item(0);
    $vkn = null; $unvan = null;
    if ($supplierNode) {
        // Birden fazla PartyIdentification olabilir (VKN, TICARETSICILNO, MERSISNO...) — VKN/TCKN şemalıyı ya da 10-11 haneli sayısalı seç
        $idNodes = $xp->query('.//*[local-name()="PartyIdentification"]/*[local-name()="ID"]', $supplierNode);
        foreach ($idNodes as $idNode) {
            $scheme = $idNode->attributes && $idNode->attributes->getNamedItem('schemeID')
                ? strtoupper(trim($idNode->attributes->getNamedItem('schemeID')->nodeValue)) : '';
            $val = trim($idNode->textContent);
            if ($scheme === 'VKN' || $scheme === 'TCKN') { $vkn = $val; break; }
            if ($vkn === null && preg_match('/^\d{10,11}$/', $val)) $vkn = $val;
        }
        $unvan = iceAktarXp1($xp, './/*[local-name()="PartyLegalEntity"]/*[local-name()="RegistrationName"]', $supplierNode)
              ?? iceAktarXp1($xp, './/*[local-name()="PartyName"]/*[local-name()="Name"]', $supplierNode);
        if (!$unvan) {
            // Bireysel (TCKN'li) tedarikçi — unvan yerine Person/FirstName+FamilyName
            $ad = iceAktarXp1($xp, './/*[local-name()="Person"]/*[local-name()="FirstName"]', $supplierNode);
            $soyad = iceAktarXp1($xp, './/*[local-name()="Person"]/*[local-name()="FamilyName"]', $supplierNode);
            if ($ad || $soyad) $unvan = trim(($ad ?? '') . ' ' . ($soyad ?? ''));
        }
    }

    // Genel toplam (doğrulama amaçlı — kalem toplamlarıyla karşılaştırılır)
    $xmlGenelToplam = iceAktarNum(
        iceAktarXp1($xp, '//*[local-name()="LegalMonetaryTotal"]/*[local-name()="PayableAmount"]')
        ?? iceAktarXp1($xp, '//*[local-name()="LegalMonetaryTotal"]/*[local-name()="TaxInclusiveAmount"]')
    );

    // ---- Kalemler ----
    $lineNodes = $xp->query('//*[local-name()="InvoiceLine"]');
    if ($lineNodes->length === 0) {
        return $hata('Faturada hiç kalem (InvoiceLine) bulunamadı.');
    }

    $kalemler = [];
    foreach ($lineNodes as $i => $line) {
        $satirNo = iceAktarXp1($xp, './*[local-name()="ID"]', $line) ?? (string)($i + 1);

        $qtyNode = $xp->query('.//*[local-name()="InvoicedQuantity"]', $line)->item(0)
                ?? $xp->query('.//*[local-name()="CreditedQuantity"]', $line)->item(0);
        $miktar = $qtyNode ? iceAktarNum(trim($qtyNode->textContent)) : 0.0;
        $unitCode = null;
        if ($qtyNode && $qtyNode->attributes && $qtyNode->attributes->getNamedItem('unitCode')) {
            $unitCode = $qtyNode->attributes->getNamedItem('unitCode')->nodeValue;
        }
        $birim = iceAktarBirimCevir($unitCode);

        $satirToplam = iceAktarNum(iceAktarXp1($xp, './*[local-name()="LineExtensionAmount"]', $line));

        $urunAd = iceAktarXp1($xp, './/*[local-name()="Item"]/*[local-name()="Name"]', $line) ?? ('Kalem ' . $satirNo);
        // Model adı varsa ve ürün adında zaten geçmiyorsa ekle (aynı isimli farklı model kalemleri
        // ayırt etmek için — örn. iki satır da "MESNET" ama biri PEUGEOT biri FIAT olabilir)
        $modelAdi = iceAktarXp1($xp, './/*[local-name()="Item"]/*[local-name()="ModelName"]', $line);
        if ($modelAdi && stripos($urunAd, $modelAdi) === false) {
            $urunAd .= ' (' . $modelAdi . ')';
        }
        $tedarikciKod = iceAktarXp1($xp, './/*[local-name()="Item"]/*[local-name()="SellersItemIdentification"]/*[local-name()="ID"]', $line);
        $bizimKod = iceAktarXp1($xp, './/*[local-name()="Item"]/*[local-name()="BuyersItemIdentification"]/*[local-name()="ID"]', $line);

        // KDV oranı — iki muhtemel konumdan dene
        $kdvOran = iceAktarXp1($xp, './/*[local-name()="ClassifiedTaxCategory"]/*[local-name()="Percent"]', $line)
                ?? iceAktarXp1($xp, './/*[local-name()="TaxTotal"]//*[local-name()="TaxSubtotal"]/*[local-name()="TaxCategory"]/*[local-name()="Percent"]', $line)
                ?? iceAktarXp1($xp, './/*[local-name()="TaxTotal"]//*[local-name()="Percent"]', $line);
        $dikkat = false;
        if ($kdvOran === null) { $kdvOran = '0'; $dikkat = true; }

        if ($miktar <= 0) $dikkat = true;

        // Birim fiyat: net satır tutarından türetilir (iskonto temsili ne olursa olsun toplam korunur)
        $birimFiyat = $miktar > 0 ? round($satirToplam / $miktar, 4) : 0.0;

        $kalemler[] = [
            'satir_no'         => (int)$satirNo,
            'tedarikci_kod'    => $bizimKod ?: $tedarikciKod, // bizim kodumuz varsa önce onu dene (eşleştirmede öncelik)
            'tedarikci_kod_ham'=> $tedarikciKod,
            'tedarikci_ad'     => $urunAd,
            'miktar'           => round($miktar, 3),
            'birim'            => $birim,
            'birim_fiyat'      => $birimFiyat,
            'kdv_orani'        => round(iceAktarNum($kdvOran), 2),
            'xml_satir_toplam' => round($satirToplam, 2),
            'dikkat'           => $dikkat,
        ];
    }

    return [
        'basari'           => true,
        'hata'             => null,
        'ettn'             => $ettn,
        'fatura_no'        => $faturaNo,
        'fatura_tarih'     => $faturaTarih,
        'fatura_tipi_xml'  => $tipXml,
        'tedarikci_vkn'    => $vkn,
        'tedarikci_unvan'  => $unvan,
        'xml_genel_toplam' => $xmlGenelToplam,
        'kalemler'         => $kalemler,
    ];
}

/** XML InvoiceTypeCode'dan sistemin fatura_tipi'ni tahmin eder (kullanıcı sonradan değiştirebilir). */
function iceAktarFaturaTipiTahmin(?string $xmlTip): string {
    $t = strtoupper(trim((string)$xmlTip));
    if (strpos($t, 'IADE') !== false || strpos($t, 'RETURN') !== false || strpos($t, 'CREDIT') !== false) {
        return 'iade_alis';
    }
    return 'alis';
}

/** VKN/TCKN'ye göre `cariler` tablosunda eşleşen kartı bulur (tam eşleşme). */
function iceAktarVknIleCariBul(PDO $db, ?string $vkn): ?array {
    $vkn = trim((string)$vkn);
    if ($vkn === '') return null;
    $st = $db->prepare("SELECT * FROM `cariler` WHERE `vergi_no` = ? AND `is_active`=1 LIMIT 1");
    $st->execute([$vkn]);
    $r = $st->fetch();
    return $r ?: null;
}

/**
 * İki metin arasında 0-100 arası kaba bir benzerlik skoru üretir.
 * Tam eşleşme=100, biri diğerini içeriyorsa yüksek skor, aksi halde
 * similar_text() + ortak kelime oranı birleşimi.
 */
function iceAktarBenzerlikSkoru(string $a, string $b): float {
    $norm = function (string $s): string {
        $s = mb_strtoupper(trim($s), 'UTF-8');
        $s = strtr($s, ['İ' => 'I', 'Ğ' => 'G', 'Ü' => 'U', 'Ş' => 'S', 'Ö' => 'O', 'Ç' => 'C']);
        $s = preg_replace('/[^A-Z0-9 ]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    };
    $na = $norm($a); $nb = $norm($b);
    if ($na === '' || $nb === '') return 0.0;
    if ($na === $nb) return 100.0;

    $contains = (strpos($na, $nb) !== false || strpos($nb, $na) !== false) ? 15.0 : 0.0;

    similar_text($na, $nb, $pct);

    $ta = array_filter(explode(' ', $na), fn($w) => strlen($w) >= 2);
    $tb = array_filter(explode(' ', $nb), fn($w) => strlen($w) >= 2);
    $ortak = count(array_intersect($ta, $tb));
    $birlesim = count(array_unique(array_merge($ta, $tb))) ?: 1;
    $jaccard = ($ortak / $birlesim) * 100;

    return min(100.0, round(($pct * 0.6) + ($jaccard * 0.4) + $contains, 1));
}

/**
 * Tedarikçi kalemini stok kartıyla eşleştirmeye çalışır.
 * Öncelik: 1) hafıza (kod)  2) hafıza (ad)  3) stok kodu tam eşleşme
 *          4) en yüksek benzerlik skorlu stok kartı (>= eşik ise otomatik öner)
 *
 * @return array{stok_id:?int,kaynak:?string,skor:float,oneriler:array}
 */
function iceAktarUrunEslestir(PDO $db, int $cariId, ?string $tedarikciKod, string $tedarikciAd): array {
    $tedarikciKod = trim((string)$tedarikciKod);

    if ($tedarikciKod !== '') {
        $st = $db->prepare("SELECT `stok_id` FROM `tedarikci_urun_eslesme` WHERE `cari_id`=? AND `tedarikci_kod`=? LIMIT 1");
        $st->execute([$cariId, $tedarikciKod]);
        $sid = $st->fetchColumn();
        if ($sid) {
            $chk = $db->prepare("SELECT COUNT(*) FROM `stok` WHERE `id`=?"); $chk->execute([$sid]);
            if ($chk->fetchColumn() > 0) return ['stok_id' => (int)$sid, 'kaynak' => 'hafiza_kod', 'skor' => 100, 'oneriler' => []];
        }
    }

    $st2 = $db->prepare("SELECT `stok_id` FROM `tedarikci_urun_eslesme` WHERE `cari_id`=? AND `tedarikci_ad`=? LIMIT 1");
    $st2->execute([$cariId, $tedarikciAd]);
    $sid2 = $st2->fetchColumn();
    if ($sid2) {
        $chk = $db->prepare("SELECT COUNT(*) FROM `stok` WHERE `id`=?"); $chk->execute([$sid2]);
        if ($chk->fetchColumn() > 0) return ['stok_id' => (int)$sid2, 'kaynak' => 'hafiza_ad', 'skor' => 95, 'oneriler' => []];
    }

    if ($tedarikciKod !== '') {
        $st3 = $db->prepare("SELECT `id` FROM `stok` WHERE `kod`=? AND `is_active`=1 LIMIT 1");
        $st3->execute([$tedarikciKod]);
        $sid3 = $st3->fetchColumn();
        if ($sid3) return ['stok_id' => (int)$sid3, 'kaynak' => 'stok_kod', 'skor' => 90, 'oneriler' => []];
    }

    // Ad benzerliği — aktif stok listesi üzerinde puanla
    static $stokCache = null;
    if ($stokCache === null) {
        $stokCache = $db->query("SELECT `id`,`kod`,`ad` FROM `stok` WHERE `is_active`=1")->fetchAll();
    }
    $skorlu = [];
    foreach ($stokCache as $s) {
        $skor = iceAktarBenzerlikSkoru($tedarikciAd, $s['ad']);
        if ($skor >= 40) $skorlu[] = ['stok_id' => (int)$s['id'], 'kod' => $s['kod'], 'ad' => $s['ad'], 'skor' => $skor];
    }
    usort($skorlu, fn($a, $b) => $b['skor'] <=> $a['skor']);
    $top = array_slice($skorlu, 0, 5);

    if ($top && $top[0]['skor'] >= 75) {
        return ['stok_id' => $top[0]['stok_id'], 'kaynak' => 'ad_benzerlik', 'skor' => $top[0]['skor'], 'oneriler' => $top];
    }
    return ['stok_id' => null, 'kaynak' => null, 'skor' => 0, 'oneriler' => $top];
}

/**
 * ZIP veya tek XML dosyasını işleyip `xml_ice_aktar` + `xml_ice_aktar_kalem`
 * taslak satırlarını oluşturur. Mükerrer ETTN varsa o dosyayı atlar.
 *
 * @param string $dosyaYolu Sunucudaki geçici/gerçek dosya yolu
 * @param string $orijinalAd Görüntülenecek dosya adı
 * @return array{eklenen:int[],atlanan:array,hatali:array} id listeleri + mesajlar
 */
function iceAktarDosyaIsle(PDO $db, string $dosyaYolu, string $orijinalAd, int $userId): array {
    $sonuc = ['eklenen' => [], 'atlanan' => [], 'hatali' => []];

    $xmlIcerikler = []; // ['dosyaAdi' => icerik]

    $ext = strtolower(pathinfo($orijinalAd, PATHINFO_EXTENSION));
    if ($ext === 'zip') {
        if (!class_exists('ZipArchive')) {
            $sonuc['hatali'][] = "$orijinalAd: Sunucuda ZIP desteği yok, lütfen .xml dosyalarını tek tek yükleyin.";
            return $sonuc;
        }
        $zip = new ZipArchive();
        if ($zip->open($dosyaYolu) !== true) {
            $sonuc['hatali'][] = "$orijinalAd: ZIP dosyası açılamadı.";
            return $sonuc;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xml') continue;
            $icerik = $zip->getFromIndex($i);
            if ($icerik !== false) $xmlIcerikler[basename($name)] = $icerik;
        }
        $zip->close();
        if (!$xmlIcerikler) $sonuc['hatali'][] = "$orijinalAd: ZIP içinde .xml dosyası bulunamadı.";
    } elseif ($ext === 'xml') {
        $icerik = file_get_contents($dosyaYolu);
        $xmlIcerikler[$orijinalAd] = $icerik === false ? '' : $icerik;
    } else {
        $sonuc['hatali'][] = "$orijinalAd: Desteklenmeyen dosya türü (.xml veya .zip olmalı).";
        return $sonuc;
    }

    foreach ($xmlIcerikler as $ad => $icerik) {
        $r = iceAktarUblOku($icerik, $ad);
        if (!$r['basari']) {
            $sonuc['hatali'][] = $r['hata'];
            continue;
        }
        if ($r['ettn']) {
            $chk = $db->prepare("SELECT `id`,`durum` FROM `xml_ice_aktar` WHERE `ettn`=?");
            $chk->execute([$r['ettn']]);
            $mevcut = $chk->fetch();
            if ($mevcut) {
                $sonuc['atlanan'][] = "$ad: Bu fatura zaten içe aktarılmış (durum: {$mevcut['durum']}).";
                continue;
            }
        }

        $eslesenCari = iceAktarVknIleCariBul($db, $r['tedarikci_vkn']);
        $faturaTipi = iceAktarFaturaTipiTahmin($r['fatura_tipi_xml']);

        $ins = $db->prepare("INSERT INTO `xml_ice_aktar`
            (`kaynak_dosya`,`ettn`,`fatura_no`,`fatura_tarih`,`fatura_tipi_xml`,`fatura_tipi`,`tedarikci_vkn`,`tedarikci_unvan`,`cari_id`,`xml_genel_toplam`,`durum`,`created_by`)
            VALUES (?,?,?,?,?,?,?,?,?,?, 'bekliyor', ?)");
        $ins->execute([
            $ad, $r['ettn'], $r['fatura_no'], $r['fatura_tarih'], $r['fatura_tipi_xml'], $faturaTipi,
            $r['tedarikci_vkn'], $r['tedarikci_unvan'], $eslesenCari['id'] ?? null, $r['xml_genel_toplam'], $userId,
        ]);
        $draftId = (int)$db->lastInsertId();

        $insKalem = $db->prepare("INSERT INTO `xml_ice_aktar_kalem`
            (`xml_ice_aktar_id`,`satir_no`,`tedarikci_kod`,`tedarikci_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`orijinal_kdv_orani`,`xml_satir_toplam`,`stok_id`,`eslesme_kaynagi`,`dikkat`)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $kdvDahil = iceAktarKdvDahilAktifMi();
        foreach ($r['kalemler'] as $k) {
            $eslesme = $eslesenCari
                ? iceAktarUrunEslestir($db, (int)$eslesenCari['id'], $k['tedarikci_kod'], $k['tedarikci_ad'])
                : ['stok_id' => null, 'kaynak' => null];

            // "KDV dahil + KDV=0" kuralı açıksa: net fiyata KDV'yi göm, oranı sıfırla.
            // Toplam tutar korunur — yalnızca KDV'nin göründüğü yer değişir. Gerçek oran
            // orijinal_kdv_orani'da denetim için saklanır.
            $birimFiyat = $k['birim_fiyat'];
            $kdvOrani = $k['kdv_orani'];
            $orijinalKdv = null;
            $satirToplam = $k['xml_satir_toplam'];
            if ($kdvDahil && (float)$kdvOrani > 0) {
                $orijinalKdv = $kdvOrani;
                $birimFiyat = round($birimFiyat * (1 + $kdvOrani / 100), 4);
                $satirToplam = round($birimFiyat * $k['miktar'], 2);
                $kdvOrani = 0;
            }

            $insKalem->execute([
                $draftId, $k['satir_no'], $k['tedarikci_kod'], $k['tedarikci_ad'],
                $k['miktar'], $k['birim'], $birimFiyat, $kdvOrani, $orijinalKdv, $satirToplam,
                $eslesme['stok_id'], $eslesme['kaynak'], $k['dikkat'] ? 1 : 0,
            ]);
        }

        $sonuc['eklenen'][] = $draftId;
    }

    return $sonuc;
}

/**
 * Taslağı gerçek alış faturasına dönüştürür (fatura_olustur.php'nin 'alis'/'iade_alis'
 * dallarıyla BİREBİR aynı mantık — stok yönü, cari borç/alacak yönü, ağırlıklı
 * ortalama maliyet). Çağıran transaction açmaz; bu fonksiyon kendi transaction'ını yönetir.
 *
 * @param array $kalemler Onay ekranından gelen (olası düzenlenmiş) satırlar:
 *              [['tedarikci_kod'=>,'tedarikci_ad'=>,'stok_id'=>,'miktar'=>,'birim'=>,'birim_fiyat'=>,'kdv_orani'=>], ...]
 * @param array $satisFiyatGuncelle Admin'in onay ekranında "satış fiyatını güncelle" işaretlediği
 *              satırlar için [stok_id => yeni_satis_fiyat, ...]. Boş bırakılırsa hiçbir satış fiyatına
 *              dokunulmaz — sadece bu maple işaretlenen ürünlerin satış fiyatı güncellenir.
 * @return int Oluşan `faturalar`.id
 */
function iceAktarFaturayaDonustur(PDO $db, int $draftId, int $cariId, string $faturaTipi, string $tarih, string $aciklama, array $kalemler, int $userId, array $satisFiyatGuncelle = []): int {
    if (!in_array($faturaTipi, ['alis', 'iade_alis'], true)) {
        throw new InvalidArgumentException('Geçersiz fatura tipi (yalnızca alis/iade_alis desteklenir).');
    }
    if (!$cariId) throw new InvalidArgumentException('Tedarikçi (cari) seçilmedi.');
    if (!$kalemler) throw new InvalidArgumentException('Faturada kalem yok.');

    // Güvenlik: TÜM satırlar geçerli olmalı. Tek bir eşleşmemiş/miktarsız satır bile
    // varsa işlemi baştan reddet — sessizce satır atlayıp eksik/boş fatura oluşturmak
    // stok ve cari bakiyesini XML'deki gerçek belgeyle tutarsız bırakır.
    foreach ($kalemler as $i => $k) {
        $satirNo = $i + 1;
        $ad = trim((string)($k['tedarikci_ad'] ?? ''));
        if (empty($k['stok_id'])) {
            throw new InvalidArgumentException("Satır $satirNo (\"$ad\") için stok kartı eşleştirilmedi.");
        }
        if ((float)($k['miktar'] ?? 0) <= 0) {
            throw new InvalidArgumentException("Satır $satirNo (\"$ad\") için miktar sıfırdan büyük olmalı.");
        }
        if ($ad === '') {
            throw new InvalidArgumentException("Satır $satirNo: ürün adı boş olamaz.");
        }
    }

    $d = $db->prepare("SELECT * FROM `xml_ice_aktar` WHERE `id`=? AND `durum`='bekliyor'");
    $d->execute([$draftId]);
    $draft = $d->fetch();
    if (!$draft) throw new RuntimeException('Taslak bulunamadı veya zaten işlenmiş.');

    $db->beginTransaction();
    try {
        $fatura_no = generateFaturaNo($db, $faturaTipi);
        $ara_toplam = 0.0; $kdv_toplam = 0.0; $indirim_toplam = 0.0;
        $maliyetEtkilenen = [];

        $db->prepare("INSERT INTO `faturalar` (`fatura_no`,`fatura_tipi`,`cari_id`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?)")
           ->execute([$fatura_no, $faturaTipi, $cariId, $tarih, $aciklama, $userId]);
        $fatura_id = (int)$db->lastInsertId();

        foreach ($kalemler as $k) {
            $uId     = (int)($k['stok_id'] ?? 0);
            $uMiktar = (float)($k['miktar'] ?? 0);
            $uBirim  = (string)($k['birim'] ?? 'Adet');
            $uFiyat  = (float)($k['birim_fiyat'] ?? 0);
            $uKdv    = (float)($k['kdv_orani'] ?? 0);
            $uAd     = (string)($k['tedarikci_ad'] ?? '');
            if (!$uId || $uMiktar <= 0 || $uAd === '') continue;

            $satir_toplam = $uMiktar * $uFiyat;
            $net_tutar = $satir_toplam; // indirim_orani her zaman 0 (bkz. dosya başı açıklama)
            $kdv_tutar = $net_tutar * $uKdv / 100;
            $kalem_toplam = $net_tutar + $kdv_tutar;

            $ara_toplam += $net_tutar;
            $kdv_toplam += $kdv_tutar;

            $db->prepare("INSERT INTO `fatura_kalemler` (`fatura_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,0,0,?)")
               ->execute([$fatura_id, $uId, $uAd, $uMiktar, $uBirim, $uFiyat, $uKdv, $kdv_tutar, $kalem_toplam]);

            // Stok yönü: alis -> giriş (miktar artar); iade_alis -> çıkış (miktar azalır) — fatura_olustur.php ile aynı
            if ($faturaTipi === 'alis') {
                $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                $hTip = 'giris';
                $hBirimFiyat = $uMiktar > 0 ? round($net_tutar / $uMiktar, 2) : $uFiyat;
                $maliyetEtkilenen[] = $uId;
            } else {
                $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                $hTip = 'cikis';
                $hBirimFiyat = $uFiyat;
            }
            $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`fatura_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
               ->execute([$uId, $fatura_id, $hTip, $uMiktar, $hBirimFiyat, $tarih, 'Fatura: '.$fatura_no.' (XML içe aktarım)', $userId]);

            // Tedarikçi ürün eşleştirme hafızasını güncelle/oluştur (bir sonraki faturada otomatik tanınsın)
            $tKod = trim((string)($k['tedarikci_kod'] ?? ''));
            $db->prepare("INSERT INTO `tedarikci_urun_eslesme` (`cari_id`,`tedarikci_kod`,`tedarikci_ad`,`stok_id`,`created_by`) VALUES (?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE `stok_id`=VALUES(`stok_id`), `tedarikci_ad`=VALUES(`tedarikci_ad`), `updated_at`=CURRENT_TIMESTAMP")
               ->execute([$cariId, $tKod !== '' ? $tKod : null, $uAd, $uId, $userId]);
        }

        if ($maliyetEtkilenen) {
            stokMaliyetYenidenHesaplaCoklu($db, $maliyetEtkilenen);
        }

        // Admin'in onay ekranında bilinçli olarak işaretlediği satırlar için satış fiyatı güncellemesi.
        // İşaretlenmeyen (var olan) ürünlerin satış fiyatına dokunulmaz.
        if ($satisFiyatGuncelle) {
            $sfStmt = $db->prepare("UPDATE `stok` SET `satis_fiyat`=? WHERE `id`=?");
            foreach ($satisFiyatGuncelle as $sfStokId => $sfYeniFiyat) {
                $sfStokId = (int)$sfStokId;
                $sfYeniFiyat = round((float)$sfYeniFiyat, 2);
                if ($sfStokId > 0 && $sfYeniFiyat >= 0) {
                    $sfStmt->execute([$sfYeniFiyat, $sfStokId]);
                }
            }
        }

        $genel_toplam = $ara_toplam + $kdv_toplam;
        $db->prepare("UPDATE `faturalar` SET `ara_toplam`=?, `kdv_toplam`=?, `indirim_toplam`=?, `genel_toplam`=? WHERE `id`=?")
           ->execute([$ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam, $fatura_id]);

        // Cari borç/alacak yönü: alis -> alacak (biz borçlanırız); iade_alis -> borç (bakiye_alan azalır) — fatura_olustur.php ile aynı
        if ($faturaTipi === 'alis') { $borc = 0; $alacak = $genel_toplam; $blTipi = 'Alış Faturası'; }
        else { $borc = $genel_toplam; $alacak = 0; $blTipi = 'Alış İade Faturası'; }

        $db->prepare("INSERT INTO `hareketler` (`cari_id`,`fatura_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$cariId, $fatura_id, $tarih, $fatura_no, $blTipi, $aciklama ?: $blTipi, $borc, $alacak, $userId]);
        $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? - ? WHERE `id`=?")->execute([$borc, $alacak, $cariId]);

        $db->prepare("UPDATE `xml_ice_aktar` SET `durum`='onaylandi', `fatura_id`=?, `cari_id`=?, `ara_toplam`=?, `kdv_toplam`=?, `genel_toplam`=? WHERE `id`=?")
           ->execute([$fatura_id, $cariId, $ara_toplam, $kdv_toplam, $genel_toplam, $draftId]);

        $db->commit();
        return $fatura_id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
