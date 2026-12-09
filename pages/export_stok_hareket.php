<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

$stok_id = safeInt($_GET['stok_id'] ?? 0);
$bas = clean($_GET['bas'] ?? '');
$bit = clean($_GET['bit'] ?? '');
$tip = clean($_GET['tip'] ?? '');

$where = ['1=1'];
$params = [];
if ($stok_id) { $where[] = 'sh.stok_id = ?'; $params[] = $stok_id; }
if ($bas) { $where[] = 'sh.tarih >= ?'; $params[] = $bas; }
if ($bit) { $where[] = 'sh.tarih <= ?'; $params[] = $bit; }
if ($tip) { $where[] = 'sh.hareket_tipi = ?'; $params[] = $tip; }

$sql = "SELECT sh.*, s.kod, s.ad AS urun_ad, s.birim
    FROM `stok_hareketler` sh
    LEFT JOIN `stok` s ON sh.stok_id = s.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY sh.tarih, sh.id";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = [];
foreach ($stmt->fetchAll() as $r) {
    $rows[] = [
        date('d.m.Y', strtotime($r['tarih'])),
        $r['kod'], $r['urun_ad'], $r['birim'],
        $r['hareket_tipi'],
        number_format($r['miktar'],3,',','.'),
        number_format($r['birim_fiyat'],2,',','.'),
        $r['aciklama'] ?? '',
    ];
}
exportCSV("stok_hareketleri_" . date('Ymd_Hi') . ".csv",
    ['Tarih','Kod','Ürün','Birim','Hareket Tipi','Miktar','Birim Fiyat','Açıklama'],
    $rows);
