<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

$tab = clean($_GET['tab'] ?? 'tumu');
$kategori_id = safeInt($_GET['kategori_id'] ?? 0);
$bas = clean($_GET['bas'] ?? date('Y-m-01'));
$bit = clean($_GET['bit'] ?? date('Y-m-d'));

$katWhere = $kategori_id ? "AND s.kategori_id = " . (int)$kategori_id : '';
$dosyaTarih = date('Ymd_Hi');

if ($tab === 'hareket') {
    $sql = "SELECT s.kod, s.ad, s.birim, s.miktar, k.ad AS kategori,
        COALESCE(SUM(CASE WHEN sh.hareket_tipi IN ('giris','iade_satis') THEN sh.miktar ELSE 0 END),0) AS giris,
        COALESCE(SUM(CASE WHEN sh.hareket_tipi IN ('cikis','iade_alis') THEN sh.miktar ELSE 0 END),0) AS cikis,
        COUNT(sh.id) AS hareket_sayi
        FROM `stok` s
        LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
        LEFT JOIN `stok_hareketler` sh ON sh.stok_id=s.id AND sh.tarih BETWEEN ? AND ?
        WHERE s.is_active=1 $katWhere
        GROUP BY s.id
        HAVING hareket_sayi > 0
        ORDER BY hareket_sayi DESC, s.ad";
    $stmt = $db->prepare($sql);
    $stmt->execute([$bas, $bit]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [$r['kod'], $r['ad'], $r['kategori'] ?? '-', $r['birim'],
                   number_format($r['giris'],3,',','.'),
                   number_format($r['cikis'],3,',','.'),
                   number_format($r['giris']-$r['cikis'],3,',','.'),
                   number_format($r['miktar'],3,',','.'),
                   $r['hareket_sayi']];
    }
    exportCSV("stok_hareket_raporu_{$bas}_{$bit}.csv",
        ['Kod','Ürün','Kategori','Birim','Giriş','Çıkış','Net','Güncel Stok','Hareket Sayı'],
        $rows);
}

// Diğer tab'lar — envanter
$filtreSql = "WHERE s.is_active=1 $katWhere";
if ($tab === 'kritik') $filtreSql .= " AND s.miktar > 0 AND s.miktar <= s.min_miktar";
elseif ($tab === 'biten') $filtreSql .= " AND s.miktar <= 0";

$sql = "SELECT s.kod, s.barkod, s.raf_kodu, s.ad, k.ad AS kategori, s.birim,
    s.miktar, s.min_miktar, s.alis_fiyat, s.satis_fiyat, s.kdv_orani,
    (s.miktar * s.alis_fiyat) AS stok_degeri,
    (CASE WHEN s.miktar <= 0 THEN 'BİTTİ'
          WHEN s.miktar <= s.min_miktar THEN 'KRİTİK'
          ELSE 'NORMAL' END) AS durum
    FROM `stok` s
    LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
    $filtreSql
    ORDER BY s.kod";
$rows = [];
foreach ($db->query($sql)->fetchAll() as $r) {
    $rows[] = [
        $r['kod'], $r['barkod'] ?? '', $r['raf_kodu'] ?? '', $r['ad'],
        $r['kategori'] ?? '-', $r['birim'],
        number_format($r['miktar'],3,',','.'),
        number_format($r['min_miktar'],3,',','.'),
        number_format($r['alis_fiyat'],2,',','.'),
        number_format($r['satis_fiyat'],2,',','.'),
        number_format($r['kdv_orani'],2,',','.'),
        number_format($r['stok_degeri'],2,',','.'),
        $r['durum'],
    ];
}
$ekTab = $tab !== 'tumu' ? "_{$tab}" : '';
exportCSV("envanter{$ekTab}_{$dosyaTarih}.csv",
    ['Kod','Barkod','Raf','Ürün','Kategori','Birim','Stok','Min','Alış','Satış','KDV %','Stok Değeri','Durum'],
    $rows);
