<?php
/**
 * API: Stok sayım fişinde tek satırın sayılan miktarını kaydet
 * POST csrf_token, sayim_id, detay_id, sayilan → JSON
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

while (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$cevap = function(array $d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };

if ($_SERVER['REQUEST_METHOD'] !== 'POST') $cevap(['ok' => false, 'hata' => 'POST gerekli.']);
if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) $cevap(['ok' => false, 'hata' => 'Güvenlik tokeni geçersiz, sayfayı yenileyin.']);

try {
    $db = getDB();
    // sayildi_at sütunu yoksa ekle (initDB çalışmamış kurulumlar için)
    $cols = $db->query("SHOW COLUMNS FROM `stok_sayim_detay`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('sayildi_at', $cols)) {
        $db->exec("ALTER TABLE `stok_sayim_detay` ADD COLUMN `sayildi_at` DATETIME DEFAULT NULL AFTER `aciklama`");
    }
    $sayim_id = safeInt($_POST['sayim_id'] ?? 0);
    $detay_id = safeInt($_POST['detay_id'] ?? 0);
    $say = max(0, (float)safeFloat($_POST['sayilan'] ?? 0));

    $st = $db->prepare("SELECT `durum` FROM `stok_sayim` WHERE `id`=?");
    $st->execute([$sayim_id]);
    $durum = $st->fetchColumn();
    if ($durum === false) throw new Exception('Sayım fişi bulunamadı.');
    if ($durum !== 'taslak') throw new Exception('Sayım fişi kapalı, düzenlenemez.');

    $r = $db->prepare("SELECT `sistem_miktar`,`birim_fiyat` FROM `stok_sayim_detay` WHERE `id`=? AND `sayim_id`=?");
    $r->execute([$detay_id, $sayim_id]);
    $row = $r->fetch();
    if (!$row) throw new Exception('Kalem bulunamadı.');

    $fark = $say - $row['sistem_miktar'];
    $fark_tutar = $fark * $row['birim_fiyat'];
    $db->prepare("UPDATE `stok_sayim_detay` SET `sayilan_miktar`=?, `fark`=?, `fark_tutar`=?, `sayildi_at`=NOW() WHERE `id`=?")
       ->execute([$say, $fark, $fark_tutar, $detay_id]);

    $t = $db->prepare("SELECT COALESCE(SUM(fark),0) AS f, COALESCE(SUM(fark_tutar),0) AS t FROM `stok_sayim_detay` WHERE sayim_id=?");
    $t->execute([$sayim_id]);
    $top = $t->fetch();
    $db->prepare("UPDATE `stok_sayim` SET `toplam_fark_adet`=?, `toplam_fark_tutar`=? WHERE `id`=?")
       ->execute([$top['f'], $top['t'], $sayim_id]);

    // Saat veritabanından (sayfa yenilenince gösterilen değerle aynı olsun)
    $z = $db->prepare("SELECT DATE_FORMAT(`sayildi_at`,'%H:%i') FROM `stok_sayim_detay` WHERE `id`=?");
    $z->execute([$detay_id]);
    $cevap(['ok' => true, 'saat' => $z->fetchColumn(), 'sayilan' => $say, 'fark' => $fark, 'fark_tutar' => $fark_tutar,
            'toplam_fark_tutar' => (float)$top['t']]);
} catch (Throwable $e) {
    $cevap(['ok' => false, 'hata' => $e->getMessage()]);
}
