<?php
/**
 * API: Cari arama (mobil POS için)
 * GET ?q=arama
 * Response: {ok:true, cariler:[{id,kod,ad,telefon,bakiye}], debug:{sorgu, sayi}}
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

try {
    $db = getDB();
    $q = trim($_GET['q'] ?? '');  // clean() olmadan - Türkçe karakter kaybını önle
    $debug['sorgu'] = $q;
    $debug['sorgu_len'] = mb_strlen($q);

    if (mb_strlen($q) < 2) {
        echo json_encode(['ok' => true, 'cariler' => [], 'debug' => $debug + ['sebep' => 'çok kısa']]);
        exit;
    }

    $w = '%' . $q . '%';
    // is_active filtresi kaldırıldı - pasif cariler de aransın istersen
    // Ama sadece aktifler önce gelsin
    $stmt = $db->prepare("
        SELECT id, kod, ad, telefon, bakiye, is_active
        FROM cariler
        WHERE (kod LIKE ? OR ad LIKE ? OR telefon LIKE ? OR vergi_no LIKE ?)
        ORDER BY
            is_active DESC,
            CASE WHEN kod LIKE ? THEN 0 WHEN ad LIKE ? THEN 1 ELSE 2 END,
            ad ASC
        LIMIT 30
    ");
    $stmt->execute([$w, $w, $w, $w, $q.'%', $q.'%']);
    $cariler = $stmt->fetchAll();
    $debug['bulunan_sayi'] = count($cariler);

    echo json_encode([
        'ok' => true,
        'cariler' => array_map(function($c) {
            return [
                'id' => (int)$c['id'],
                'kod' => (string)($c['kod'] ?? ''),
                'ad' => (string)($c['ad'] ?? ''),
                'telefon' => (string)($c['telefon'] ?? ''),
                'bakiye' => (float)($c['bakiye'] ?? 0),
                'is_active' => (int)($c['is_active'] ?? 1),
            ];
        }, $cariler),
        'debug' => $debug,
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode([
        'ok' => false,
        'hata' => 'Sorgu hatası: ' . $e->getMessage(),
        'debug' => $debug,
    ]);
}
exit;
