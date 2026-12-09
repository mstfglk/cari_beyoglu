<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

$kasa_id = safeInt($_GET['id'] ?? 0);
$bas = clean($_GET['bas'] ?? '');
$bit = clean($_GET['bit'] ?? '');

if (!$kasa_id) { http_response_code(400); die('Kasa ID gerekli'); }

$kSt = $db->prepare("SELECT * FROM `kasalar` WHERE `id`=?");
$kSt->execute([$kasa_id]);
$kasa = $kSt->fetch();
if (!$kasa) { http_response_code(404); die('Kasa bulunamadı'); }

$where = ['kh.kasa_id = ?'];
$params = [$kasa_id];
if ($bas) { $where[] = 'kh.tarih >= ?'; $params[] = $bas; }
if ($bit) { $where[] = 'kh.tarih <= ?'; $params[] = $bit; }

$stmt = $db->prepare("SELECT kh.*, c.kod AS cari_kod, c.ad AS cari_ad, ks.ad AS karsi_kasa_ad
    FROM `kasa_hareketler` kh
    LEFT JOIN `cariler` c ON kh.cari_id = c.id
    LEFT JOIN `kasalar` ks ON kh.karsi_kasa_id = ks.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY kh.tarih, kh.id");
$stmt->execute($params);

$rows = [];
foreach ($stmt->fetchAll() as $h) {
    $rows[] = [
        date('d.m.Y', strtotime($h['tarih'])),
        $h['fis_no'] ?? '',
        kasaIslemAd($h['islem_tipi']),
        $h['tip']==='giris' ? 'GİRİŞ' : 'ÇIKIŞ',
        $h['cari_ad'] ? "{$h['cari_kod']} - {$h['cari_ad']}" : ($h['karsi_kasa_ad'] ?? ''),
        $h['aciklama'] ?? '',
        $h['tip']==='giris' ? number_format($h['tutar'],2,',','.') : '',
        $h['tip']==='cikis' ? number_format($h['tutar'],2,',','.') : '',
        number_format($h['kasa_bakiye'],2,',','.'),
    ];
}
$kKod = preg_replace('/[^a-zA-Z0-9_]/','_',$kasa['kod']);
exportCSV("kasa_ekstre_{$kKod}_" . date('Ymd_Hi') . ".csv",
    ['Tarih','Fiş No','İşlem','Yön','İlgili','Açıklama','Giriş','Çıkış','Bakiye'], $rows);
