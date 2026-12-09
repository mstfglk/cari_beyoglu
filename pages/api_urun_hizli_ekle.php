<?php
/**
 * API: Satış fişinden hızlı ürün ekleme
 * POST (JSON) → yeni stok kartı oluşturur, satır için gereken bilgiyi döner.
 *
 * Payload:
 * {
 *   csrf_token: string,
 *   kod?: string,            // boş → otomatik
 *   ad: string,              // zorunlu
 *   barkod?: string,         // boş → otomatik EAN-13
 *   raf_kodu?: string,
 *   kategori_id?: int,
 *   birim?: string,
 *   alis_fiyat?: number,
 *   satis_fiyat?: number,
 *   kdv_orani?: number,
 *   miktar?: number,         // eldeki açılış stoğu (varsayılan 0)
 *   min_miktar?: number,
 *   aciklama?: string
 * }
 * Response: {ok:true, urun:{id,kod,ad,barkod,birim,alis_fiyat,satis_fiyat,kdv_orani,miktar}}
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

if (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'hata' => 'PHP hatası: ' . $err['message']]);
    }
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'hata' => 'POST gerekli']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    echo json_encode(['ok' => false, 'hata' => 'Geçersiz JSON']);
    exit;
}

$csrfToken = $body['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$csrfToken)) {
    echo json_encode(['ok' => false, 'hata' => 'Güvenlik doğrulaması başarısız']);
    exit;
}

$db = getDB();

try {
    $db->beginTransaction();
    $urun = urunOlustur($db, [
        'kod'         => clean(trim($body['kod'] ?? '')),
        'ad'          => clean(trim($body['ad'] ?? '')),
        'barkod'      => clean(trim($body['barkod'] ?? '')),
        'raf_kodu'    => clean(trim($body['raf_kodu'] ?? '')),
        'kategori_id' => !empty($body['kategori_id']) ? (int)$body['kategori_id'] : null,
        'marka_id'    => !empty($body['marka_id']) ? (int)$body['marka_id'] : null,
        'birim'       => clean(trim($body['birim'] ?? 'Adet')),
        'alis_fiyat'  => (float)($body['alis_fiyat'] ?? 0),
        'satis_fiyat' => (float)($body['satis_fiyat'] ?? 0),
        'kdv_orani'   => (float)($body['kdv_orani'] ?? 0),
        'miktar'      => (float)($body['miktar'] ?? 0),
        'min_miktar'  => (float)($body['min_miktar'] ?? 0),
        'aciklama'    => clean(trim($body['aciklama'] ?? '')),
    ], (int)($_SESSION['user_id'] ?? 1));
    $db->commit();
    logActivity('stok_ekle', "Hızlı ürün ekleme: {$urun['kod']} - {$urun['ad']}");

    echo json_encode(['ok' => true, 'urun' => $urun]);
} catch (InvalidArgumentException $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['ok' => false, 'hata' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    echo json_encode(['ok' => false, 'hata' => 'Kayıt hatası: ' . $e->getMessage()]);
}
