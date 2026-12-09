<?php
/**
 * API: Mobil POS satış fişi kaydetme
 * POST (JSON) → satış fişi oluşturur
 *
 * Payload:
 * {
 *   cari_id: int|null,           // null = peşin satış
 *   odeme_tipi: 'nakit'|'kart'|'havale'|'acik_hesap',
 *   kalemler: [{stok_id, urun_ad, miktar, birim, birim_fiyat, kdv_orani}],
 *   csrf_token: string,
 *   idempotency_key: string      // aynı istek çift kayıt olmasın diye
 * }
 * Response: {ok:true, fis_no, fis_id, tutar, cari_ad}
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

if (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'hata' => 'POST gerekli']);
    exit;
}

// JSON body
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    echo json_encode(['ok' => false, 'hata' => 'Geçersiz JSON']);
    exit;
}

// CSRF kontrolü
$csrfToken = $body['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
    echo json_encode(['ok' => false, 'hata' => 'Güvenlik doğrulaması başarısız']);
    exit;
}

// Idempotency: aynı key ile 2. kez gelirse önceki sonucu döndür
$idKey = trim($body['idempotency_key'] ?? '');
if ($idKey === '') {
    echo json_encode(['ok' => false, 'hata' => 'Idempotency key gerekli']);
    exit;
}
if (!isset($_SESSION['mpos_idempotency'])) $_SESSION['mpos_idempotency'] = [];
if (isset($_SESSION['mpos_idempotency'][$idKey])) {
    echo json_encode($_SESSION['mpos_idempotency'][$idKey]);
    exit;
}
// Eski key'leri temizle (10 dakikadan eski)
foreach ($_SESSION['mpos_idempotency'] as $k => $r) {
    if (($r['_ts'] ?? 0) < time() - 600) unset($_SESSION['mpos_idempotency'][$k]);
}

// Giriş
$cari_id     = isset($body['cari_id']) && $body['cari_id'] ? (int)$body['cari_id'] : null;
$odeme_tipi  = clean($body['odeme_tipi'] ?? 'acik_hesap');
$kalemler    = $body['kalemler'] ?? [];

if (!in_array($odeme_tipi, ['nakit', 'kart', 'havale', 'acik_hesap'], true)) {
    echo json_encode(['ok' => false, 'hata' => 'Geçersiz ödeme tipi']);
    exit;
}

if (!is_array($kalemler) || count($kalemler) === 0) {
    echo json_encode(['ok' => false, 'hata' => 'Sepet boş']);
    exit;
}

if ($odeme_tipi === 'acik_hesap' && !$cari_id) {
    echo json_encode(['ok' => false, 'hata' => 'Açık hesap için cari gerekli']);
    exit;
}

$db = getDB();

// Peşin satış için "Peşin Müşteri" carisi bul/oluştur
if (!$cari_id) {
    $pesin = $db->query("SELECT id FROM cariler WHERE kod = 'PESIN' AND is_active = 1 LIMIT 1")->fetchColumn();
    if (!$pesin) {
        $db->prepare("INSERT INTO cariler (kod, ad, is_active, bakiye, created_by) VALUES ('PESIN', 'PEŞİN MÜŞTERİ', 1, 0, ?)")
            ->execute([$_SESSION['user_id'] ?? 1]);
        $pesin = $db->lastInsertId();
    }
    $cari_id = (int)$pesin;
}

// Cari mevcut mu?
$cariStmt = $db->prepare("SELECT id, kod, ad FROM cariler WHERE id = ? AND is_active = 1");
$cariStmt->execute([$cari_id]);
$cari = $cariStmt->fetch();
if (!$cari) {
    echo json_encode(['ok' => false, 'hata' => 'Cari bulunamadı']);
    exit;
}

$tarih  = date('Y-m-d');
$user_id = $_SESSION['user_id'] ?? 1;

try {
    $db->beginTransaction();

    // ============ FIŞ NUMARASI ÜRET ============
    if (function_exists('generateSatisFisNo')) {
        $fis_no = generateSatisFisNo($db);
    } else {
        // Fallback
        $prefix = 'MP' . date('ymd');
        $last = $db->query("SELECT MAX(fis_no) FROM satis_fisleri WHERE fis_no LIKE '{$prefix}%'")->fetchColumn();
        $seq = $last ? (int)substr($last, -4) + 1 : 1;
        $fis_no = $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);
    }

    // ============ ARA HESAPLAMALAR ============
    $ara_toplam    = 0;
    $kdv_toplam    = 0;
    $indirim_toplam = 0;
    $genel_toplam  = 0;
    $kalem_verileri = [];

    foreach ($kalemler as $k) {
        $stok_id = isset($k['stok_id']) ? (int)$k['stok_id'] : null;
        $urun_ad = clean($k['urun_ad'] ?? '');
        $miktar  = (float)($k['miktar'] ?? 0);
        $birim   = clean($k['birim'] ?? 'Adet');
        $bfiyat  = (float)($k['birim_fiyat'] ?? 0);
        $kdvOran = (float)($k['kdv_orani'] ?? 0);

        if ($miktar <= 0 || $bfiyat <= 0 || $urun_ad === '') continue;

        $tutar     = $miktar * $bfiyat;
        $kdvTutar  = $tutar * ($kdvOran / 100);
        $kalemTop  = $tutar + $kdvTutar;

        $ara_toplam    += $tutar;
        $kdv_toplam    += $kdvTutar;
        $genel_toplam  += $kalemTop;

        // Satır maliyeti — satış anındaki kart maliyetinin fotoğrafı (kâr analizi için)
        $alisFiyat = 0.0;
        if ($stok_id) {
            $mq = $db->prepare("SELECT alis_fiyat FROM stok WHERE id = ?");
            $mq->execute([$stok_id]);
            $alisFiyat = (float)$mq->fetchColumn();
        }

        $kalem_verileri[] = [
            'stok_id' => $stok_id,
            'urun_ad' => $urun_ad,
            'miktar'  => $miktar,
            'birim'   => $birim,
            'birim_fiyat' => $bfiyat,
            'alis_fiyat' => $alisFiyat,
            'kdv_orani' => $kdvOran,
            'kdv_tutar' => $kdvTutar,
            'toplam'  => $kalemTop,
        ];
    }

    // Mükerrer ürün koruması — aynı stok_id birden fazla kalemde geldiyse tek satırda birleştir
    // (miktar toplanır, birim_fiyat ağırlıklı ortalama → satır tutarı korunur; toplamlar zaten yukarıda tutuldu)
    $birlesik = [];
    foreach ($kalem_verileri as $kv) {
        $anahtar = $kv['stok_id'] ? ('s' . $kv['stok_id']) : ('x' . count($birlesik));
        if (isset($birlesik[$anahtar])) {
            $b =& $birlesik[$anahtar];
            $topMik = $b['miktar'] + $kv['miktar'];
            if ($topMik > 0) {
                $b['birim_fiyat'] = ($b['miktar'] * $b['birim_fiyat'] + $kv['miktar'] * $kv['birim_fiyat']) / $topMik;
            }
            $b['miktar']    = $topMik;
            $b['kdv_tutar'] += $kv['kdv_tutar'];
            $b['toplam']    += $kv['toplam'];
            unset($b);
        } else {
            $birlesik[$anahtar] = $kv;
        }
    }
    $kalem_verileri = array_values($birlesik);

    if (count($kalem_verileri) === 0) {
        $db->rollBack();
        echo json_encode(['ok' => false, 'hata' => 'Geçerli kalem yok']);
        exit;
    }

    // ============ FIŞ KAYDI ============
    $aciklama = 'Mobil POS Satışı';
    $stmt = $db->prepare("
        INSERT INTO satis_fisleri
            (fis_no, cari_id, tarih, odeme_tipi, ara_toplam, kdv_toplam, indirim_toplam, genel_toplam, aciklama, durum, created_by)
        VALUES
            (?, ?, ?, ?, ?, ?, 0, ?, ?, 'aktif', ?)
    ");
    $stmt->execute([$fis_no, $cari_id, $tarih, $odeme_tipi, $ara_toplam, $kdv_toplam, $genel_toplam, $aciklama, $user_id]);
    $fis_id = (int)$db->lastInsertId();

    // ============ KALEMLER + STOK DÜŞÜMÜ ============
    foreach ($kalem_verileri as $k) {
        $db->prepare("
            INSERT INTO satis_fis_kalemler
                (fis_id, stok_id, urun_ad, miktar, birim, birim_fiyat, alis_fiyat, kdv_orani, kdv_tutar, indirim_orani, indirim_tutar, toplam)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?)
        ")->execute([
            $fis_id, $k['stok_id'], $k['urun_ad'], $k['miktar'], $k['birim'],
            $k['birim_fiyat'], $k['alis_fiyat'], $k['kdv_orani'], $k['kdv_tutar'], $k['toplam']
        ]);

        // Stok düş
        if ($k['stok_id']) {
            $db->prepare("UPDATE stok SET miktar = miktar - ? WHERE id = ?")
                ->execute([$k['miktar'], $k['stok_id']]);

            // Stok hareket kaydı  (kolon: satis_fis_id — 'fis_id' değil!)
            $db->prepare("
                INSERT INTO stok_hareketler
                    (stok_id, satis_fis_id, hareket_tipi, miktar, birim_fiyat, tarih, aciklama, created_by)
                VALUES (?, ?, 'cikis', ?, ?, ?, ?, ?)
            ")->execute([$k['stok_id'], $fis_id, $k['miktar'], $k['birim_fiyat'], $tarih, 'Mobil POS: '.$fis_no, $user_id]);
        }
    }

    // ============ CARİ HAREKETİ (BORÇ) ============
    $db->prepare("
        INSERT INTO hareketler
            (cari_id, satis_fis_id, tarih, belge_no, belge_tipi, aciklama, borc, alacak, created_by)
        VALUES (?, ?, ?, ?, 'Satış Fişi', ?, ?, 0, ?)
    ")->execute([
        $cari_id, $fis_id, $tarih, $fis_no,
        'Mobil POS Satışı ('.$odeme_tipi.')',
        $genel_toplam, $user_id
    ]);
    $satisHareketId = (int)$db->lastInsertId();

    // Cari bakiye güncelle
    $db->prepare("UPDATE cariler SET bakiye = bakiye + ? WHERE id = ?")
        ->execute([$genel_toplam, $cari_id]);

    // ============ NAKİT/KART/HAVALE ise otomatik tahsilat ============
    if (in_array($odeme_tipi, ['nakit', 'kart', 'havale'], true)) {
        // Kasa bul (mevcut sistemdeki mantık: 'kart' → 'pos')
        $kasaTipMap = ['nakit' => 'nakit', 'kart' => 'pos', 'havale' => 'banka'];
        $aranan_tip = $kasaTipMap[$odeme_tipi];
        $kf = $db->prepare("SELECT id FROM kasalar WHERE tip = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
        $kf->execute([$aranan_tip]);
        $kasa_id = $kf->fetchColumn();

        if ($kasa_id) {
            // Tahsilat cari hareketi (alacak)
            $tahsilatAciklama = 'Satış Tahsilatı ('.$odeme_tipi.') - Fiş: '.$fis_no;
            $db->prepare("
                INSERT INTO hareketler
                    (cari_id, satis_fis_id, tarih, belge_no, belge_tipi, aciklama, borc, alacak, created_by)
                VALUES (?, ?, ?, ?, 'Tahsilat', ?, 0, ?, ?)
            ")->execute([$cari_id, $fis_id, $tarih, $fis_no, $tahsilatAciklama, $genel_toplam, $user_id]);
            $tahsilatHareketId = (int)$db->lastInsertId();

            // Cari bakiye geri düş (tahsilat = borç kapama)
            $db->prepare("UPDATE cariler SET bakiye = bakiye - ? WHERE id = ?")
                ->execute([$genel_toplam, $cari_id]);

            // Kasa hareketi
            if (function_exists('kasaHareketYaz')) {
                kasaHareketYaz($db, [
                    'kasa_id'    => (int)$kasa_id,
                    'tarih'      => $tarih,
                    'tip'        => 'giris',
                    'islem_tipi' => 'tahsilat',
                    'tutar'      => $genel_toplam,
                    'cari_id'    => $cari_id,
                    'hareket_id' => $tahsilatHareketId,
                    'fis_no'     => $fis_no,
                    'belge_no'   => $fis_no,
                    'aciklama'   => $tahsilatAciklama,
                ]);
            }
        }
    }

    $db->commit();

    if (function_exists('logActivity')) {
        try { logActivity('mpos_satis', 'Mobil POS satış: '.$fis_no.' ('.formatMoney($genel_toplam).' ₺)'); } catch (Exception $e) {}
    }

    $sonuc = [
        'ok' => true,
        'fis_no' => $fis_no,
        'fis_id' => $fis_id,
        'tutar' => $genel_toplam,
        'cari_ad' => $cari['ad'],
        'odeme_tipi' => $odeme_tipi,
        '_ts' => time(),
    ];
    $_SESSION['mpos_idempotency'][$idKey] = $sonuc;

    echo json_encode($sonuc, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['ok' => false, 'hata' => 'Kayıt hatası: ' . $e->getMessage()]);
}
exit;
