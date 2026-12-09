<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

$cari_id = safeInt($_GET['cari_id'] ?? 0);
$bas = clean($_GET['bas'] ?? '');
$bit = clean($_GET['bit'] ?? '');
$detay = !empty($_GET['detay']) ? 1 : 0;

if (!$cari_id) {
    // Tüm cariler özet
    $rows = [];
    foreach ($db->query("SELECT c.kod, c.ad, c.tip, c.telefon, c.email, c.bakiye
                         FROM `cariler` c WHERE c.is_active=1 ORDER BY c.kod")->fetchAll() as $r) {
        $rows[] = [$r['kod'], $r['ad'], $r['tip'], $r['telefon'] ?? '', $r['email'] ?? '',
                   number_format($r['bakiye'],2,',','.'),
                   $r['bakiye']>0?'BORÇLU':($r['bakiye']<0?'ALACAKLI':'SIFIR')];
    }
    exportCSV("cariler_" . date('Ymd_Hi') . ".csv",
        ['Kod','Ad','Tip','Telefon','E-posta','Bakiye','Durum'], $rows);
}

// Tek cari ekstre
$cSt = $db->prepare("SELECT * FROM `cariler` WHERE `id`=?");
$cSt->execute([$cari_id]);
$cari = $cSt->fetch();
if (!$cari) { http_response_code(404); die('Cari bulunamadı'); }

$where = ['cari_id = ?'];
$params = [$cari_id];
if ($bas) { $where[] = 'tarih >= ?'; $params[] = $bas; }
if ($bit) { $where[] = 'tarih <= ?'; $params[] = $bit; }

$stmt = $db->prepare("SELECT * FROM `hareketler` WHERE " . implode(' AND ', $where) . " ORDER BY tarih, id");
$stmt->execute($params);
$hareketler = $stmt->fetchAll();

$kalemlerMap = [];
if ($detay && $hareketler) {
    $fisIdler = array_values(array_unique(array_filter(array_column($hareketler, 'satis_fis_id'))));
    if ($fisIdler) {
        $ph = implode(',', array_fill(0, count($fisIdler), '?'));
        $kSt = $db->prepare("SELECT * FROM `satis_fis_kalemler` WHERE `fis_id` IN ($ph) ORDER BY `fis_id`, `id`");
        $kSt->execute($fisIdler);
        foreach ($kSt->fetchAll() as $k) {
            $kalemlerMap[$k['fis_id']][] = $k;
        }
    }
}

$rows = [];
$bakiye = 0;
foreach ($hareketler as $h) {
    $bakiye += (float)$h['borc'] - (float)$h['alacak'];
    $rows[] = [
        date('d.m.Y', strtotime($h['tarih'])),
        $h['belge_no'] ?? '', $h['belge_tipi'] ?? '',
        $h['aciklama'] ?? '',
        number_format($h['borc'],2,',','.'),
        number_format($h['alacak'],2,',','.'),
        number_format($bakiye,2,',','.'),
    ];

    if ($detay && !empty($h['satis_fis_id']) && !empty($kalemlerMap[$h['satis_fis_id']])) {
        foreach ($kalemlerMap[$h['satis_fis_id']] as $k) {
            $miktarStr = rtrim(rtrim(number_format((float)$k['miktar'],3,',','.'), '0'), ',');
            $rows[] = [
                '', '', '  › Kalem',
                '  ' . $k['urun_ad'] . ' — ' . ($miktarStr ?: '0') . ' ' . $k['birim'] . ' x ' . number_format($k['birim_fiyat'],2,',','.') . ' = ' . number_format($k['toplam'],2,',','.'),
                '', '', '',
            ];
        }
    }
}
$cariKod = preg_replace('/[^a-zA-Z0-9_]/','_',$cari['kod']);
exportCSV("ekstre_{$cariKod}_" . date('Ymd_Hi') . ".csv",
    ['Tarih','Belge No','Belge Tipi','Açıklama','Borç','Alacak','Bakiye'], $rows);
