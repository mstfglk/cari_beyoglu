<?php
/**
 * API: Barkod veya kod ile ürün arama (mobil POS için)
 * GET ?barkod=xxx
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

if (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// FATAL ERROR HANDLER: PHP fatal olsa bile HTML değil JSON dön
register_shutdown_function(function() {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'hata' => 'PHP hatası: ' . $err['message'],
            'fatal' => true,
        ]);
    }
});

$debug = [];

/**
 * Stok tablosunda hangi opsiyonel sütunlar mevcut?
 * (Bu, migration eksik olsa bile hata vermeden çalışmayı sağlar)
 */
function stokSutunlariniAl(PDO $db) {
    static $sutunlar = null;
    if ($sutunlar !== null) return $sutunlar;
    try {
        $stmt = $db->query("SHOW COLUMNS FROM stok");
        $sutunlar = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
    } catch (Exception $e) {
        $sutunlar = [];
    }
    return $sutunlar;
}

try {
    $db = getDB();

    // İsimle çoklu sonuç araması (Fiyat Sorgula ekranındaki canlı arama için)
    $adAranan = trim((string)($_GET['ad'] ?? ''));
    if ($adAranan !== '' && mb_strlen($adAranan) >= 2) {
        $mevcutSutunlar = stokSutunlariniAl($db);
        $secilecek = ['id', 'kod', 'ad', 'satis_fiyat', 'alis_fiyat', 'kdv_orani', 'miktar', 'birim'];
        if (in_array('barkod', $mevcutSutunlar, true)) $secilecek[] = 'barkod';
        $secImi = implode(', ', $secilecek);
        $barkodVar = in_array('barkod', $mevcutSutunlar, true);
        $terim = '%' . $adAranan . '%';
        $baslarken = $adAranan . '%';

        if ($barkodVar) {
            $sql = "SELECT $secImi FROM stok
                    WHERE is_active = 1 AND (ad LIKE ? OR kod LIKE ? OR barkod LIKE ?)
                    ORDER BY (ad LIKE ?) DESC, ad ASC LIMIT 15";
            $stmt = $db->prepare($sql);
            $stmt->execute([$terim, $terim, $terim, $baslarken]);
        } else {
            $sql = "SELECT $secImi FROM stok
                    WHERE is_active = 1 AND (ad LIKE ? OR kod LIKE ?)
                    ORDER BY (ad LIKE ?) DESC, ad ASC LIMIT 15";
            $stmt = $db->prepare($sql);
            $stmt->execute([$terim, $terim, $baslarken]);
        }
        $liste = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'liste' => array_map(function ($u) {
                return [
                    'id'          => (int)$u['id'],
                    'kod'         => (string)($u['kod'] ?? ''),
                    'ad'          => (string)($u['ad'] ?? ''),
                    'barkod'      => (string)($u['barkod'] ?? ''),
                    'satis_fiyat' => (float)($u['satis_fiyat'] ?? 0),
                    'alis_fiyat'  => (float)($u['alis_fiyat'] ?? 0),
                    'kdv_orani'   => (float)($u['kdv_orani'] ?? 0),
                    'miktar'      => (float)($u['miktar'] ?? 0),
                    'birim'       => (string)($u['birim'] ?? 'Adet'),
                ];
            }, $liste),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Ham girdiyi al
    $ham = $_GET['barkod'] ?? '';
    $debug['ham_girdi'] = $ham;
    $debug['ham_uzunluk'] = strlen($ham);
    $debug['ham_hex'] = bin2hex($ham); // Görünmez karakterleri yakala

    // TEMİZLEME: whitespace, tab, newline, invisible chars
    $barkod = trim($ham);
    // Zero-width chars ve BOM temizle
    $barkod = preg_replace('/[\x00-\x1F\x7F\xA0]|\xE2\x80[\x8B-\x8F\xA8-\xAF]|\xEF\xBB\xBF/u', '', $barkod);
    $barkod = trim($barkod);

    $debug['temiz_barkod'] = $barkod;
    $debug['temiz_uzunluk'] = mb_strlen($barkod);

    if (mb_strlen($barkod) < 1) {
        echo json_encode(['ok' => false, 'hata' => 'Barkod boş', 'debug' => $debug]);
        exit;
    }

    // Sütun listesini al (opsiyonel sütunlar için)
    $mevcutSutunlar = stokSutunlariniAl($db);

    // Zorunlu sütunlar (her sistemde vardır)
    $secilecek = ['id', 'kod', 'ad', 'satis_fiyat', 'alis_fiyat', 'kdv_orani', 'miktar', 'birim', 'is_active'];
    // Opsiyonel sütunlar (varsa ekle)
    foreach (['barkod', 'resim'] as $opsiyonel) {
        if (in_array($opsiyonel, $mevcutSutunlar, true)) {
            $secilecek[] = $opsiyonel;
        }
    }
    $secImi = implode(', ', $secilecek);

    // Barkod sütunu yoksa sadece kod'a bak
    $barkodVar = in_array('barkod', $mevcutSutunlar, true);
    $debug['barkod_sutunu'] = $barkodVar ? 'var' : 'YOK';
    $debug['resim_sutunu'] = in_array('resim', $mevcutSutunlar, true) ? 'var' : 'yok';

    // 1. Tam eşleşme (case-sensitive öncelik)
    if ($barkodVar) {
        $sql = "SELECT $secImi FROM stok
                WHERE (barkod = ? OR kod = ?)
                ORDER BY is_active DESC, (barkod = ?) DESC, id ASC
                LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([$barkod, $barkod, $barkod]);
    } else {
        $sql = "SELECT $secImi FROM stok
                WHERE kod = ?
                ORDER BY is_active DESC, id ASC
                LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([$barkod]);
    }
    $urun = $stmt->fetch();
    $debug['1_tam_eslesme'] = $urun ? 'BULUNDU (id: '.$urun['id'].')' : 'yok';

    // 2. Case-insensitive tam eşleşme
    if (!$urun) {
        if ($barkodVar) {
            $sql = "SELECT $secImi FROM stok
                    WHERE (UPPER(barkod) = UPPER(?) OR UPPER(kod) = UPPER(?))
                    ORDER BY is_active DESC, id ASC LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->execute([$barkod, $barkod]);
        } else {
            $sql = "SELECT $secImi FROM stok
                    WHERE UPPER(kod) = UPPER(?)
                    ORDER BY is_active DESC, id ASC LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->execute([$barkod]);
        }
        $urun = $stmt->fetch();
        $debug['2_case_insensitive'] = $urun ? 'BULUNDU (id: '.$urun['id'].')' : 'yok';
    }

    // 3. LIKE ile kısmi eşleşme
    if (!$urun) {
        if ($barkodVar) {
            $sql = "SELECT $secImi FROM stok
                    WHERE (barkod LIKE ? OR kod LIKE ?)
                    ORDER BY is_active DESC, LENGTH(kod) ASC LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->execute(['%' . $barkod . '%', '%' . $barkod . '%']);
        } else {
            $sql = "SELECT $secImi FROM stok
                    WHERE kod LIKE ?
                    ORDER BY is_active DESC, LENGTH(kod) ASC LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->execute(['%' . $barkod . '%']);
        }
        $urun = $stmt->fetch();
        $debug['3_kismi_eslesme'] = $urun ? 'BULUNDU (id: '.$urun['id'].')' : 'yok';
    }

    if (!$urun) {
        // Bulunamadıysa: benzer ürünler
        $ip = mb_substr($barkod, 0, 3) . '%';
        if ($barkodVar) {
            $benzer = $db->prepare("SELECT kod, barkod FROM stok WHERE kod LIKE ? OR barkod LIKE ? LIMIT 5");
            $benzer->execute([$ip, $ip]);
        } else {
            $benzer = $db->prepare("SELECT kod FROM stok WHERE kod LIKE ? LIMIT 5");
            $benzer->execute([$ip]);
        }
        $debug['benzer_urunler'] = $benzer->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => false,
            'hata' => 'Ürün bulunamadı: ' . $barkod,
            'debug' => $debug
        ]);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'urun' => [
            'id' => (int)$urun['id'],
            'kod' => (string)($urun['kod'] ?? ''),
            'ad' => (string)($urun['ad'] ?? ''),
            'barkod' => (string)($urun['barkod'] ?? ''),
            'satis_fiyat' => (float)($urun['satis_fiyat'] ?? 0),
            'alis_fiyat' => (float)($urun['alis_fiyat'] ?? 0),
            'kdv_orani' => (float)($urun['kdv_orani'] ?? 0),
            'miktar' => (float)($urun['miktar'] ?? 0),
            'birim' => (string)($urun['birim'] ?? 'Adet'),
            'resim' => (string)($urun['resim'] ?? ''),
            'is_active' => (int)($urun['is_active'] ?? 1),
        ],
        'debug' => $debug,
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['ok' => false, 'hata' => 'Sorgu hatası: ' . $e->getMessage(), 'debug' => $debug]);
}
exit;
