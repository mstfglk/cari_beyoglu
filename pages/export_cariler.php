<?php
/**
 * ============================================================
 * CARİLER EXCEL/CSV EXPORT
 * ============================================================
 * Mağara Adamı Protokolü: Saf PHP, cariler.php ile 1:1 filtre uyumu.
 * URL: index.php?page=export_cariler&<filtreler>
 * Not: header'dan önce çalışır (index.php export_* prefix'ini yakalar).
 * ============================================================
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

// ============ SÜZGEÇ PARAMETRELERİ (cariler.php ile aynı) ============
$q          = trim(clean($_GET['q'] ?? ''));
$q_kod      = trim(clean($_GET['q_kod'] ?? ''));
$q_ad       = trim(clean($_GET['q_ad'] ?? ''));
$q_telefon  = trim(clean($_GET['q_telefon'] ?? ''));
$q_vergi    = trim(clean($_GET['q_vergi'] ?? ''));
$q_sehir    = trim(clean($_GET['q_sehir'] ?? ''));
$bakiyeDurum = clean($_GET['bakiye'] ?? '');
$bakiyeMin  = $_GET['bakiye_min'] ?? '';
$bakiyeMax  = $_GET['bakiye_max'] ?? '';
$vadeDurum  = clean($_GET['vade'] ?? '');
$aktifDurum = clean($_GET['aktif'] ?? 'aktif');
$sirala     = clean($_GET['sirala'] ?? 'kod');
$yon        = clean($_GET['yon'] ?? 'asc');

$kosullar = [];
$params = [];

if ($aktifDurum === 'aktif')      $kosullar[] = "c.is_active = 1";
elseif ($aktifDurum === 'pasif')  $kosullar[] = "c.is_active = 0";

if ($q !== '') {
    $kosullar[] = "(c.kod LIKE ? OR c.ad LIKE ? OR c.telefon LIKE ? OR c.vergi_no LIKE ? OR c.adres LIKE ?)";
    $w = '%' . $q . '%';
    array_push($params, $w, $w, $w, $w, $w);
}
if ($q_kod !== '')     { $kosullar[] = "c.kod LIKE ?";      $params[] = '%' . $q_kod . '%'; }
if ($q_ad !== '')      { $kosullar[] = "c.ad LIKE ?";       $params[] = '%' . $q_ad . '%'; }
if ($q_telefon !== '') { $kosullar[] = "c.telefon LIKE ?";  $params[] = '%' . $q_telefon . '%'; }
if ($q_vergi !== '')   { $kosullar[] = "c.vergi_no LIKE ?"; $params[] = '%' . $q_vergi . '%'; }
if ($q_sehir !== '')   { $kosullar[] = "c.adres LIKE ?";    $params[] = '%' . $q_sehir . '%'; }

if ($bakiyeDurum === 'borclu')       $kosullar[] = "c.bakiye > 0";
elseif ($bakiyeDurum === 'alacakli') $kosullar[] = "c.bakiye < 0";
elseif ($bakiyeDurum === 'sifir')    $kosullar[] = "c.bakiye = 0";

if ($bakiyeMin !== '' && is_numeric($bakiyeMin)) { $kosullar[] = "c.bakiye >= ?"; $params[] = (float)$bakiyeMin; }
if ($bakiyeMax !== '' && is_numeric($bakiyeMax)) { $kosullar[] = "c.bakiye <= ?"; $params[] = (float)$bakiyeMax; }

if ($vadeDurum === 'gecmis') {
    $kosullar[] = "EXISTS (
        SELECT 1 FROM satis_fisleri sf
        WHERE sf.cari_id = c.id AND sf.durum='aktif'
          AND sf.odeme_tipi='acik_hesap' AND sf.vade_tarihi < CURDATE()
    )";
} elseif ($vadeDurum === 'yaklasan') {
    $kosullar[] = "EXISTS (
        SELECT 1 FROM satis_fisleri sf
        WHERE sf.cari_id = c.id AND sf.durum='aktif'
          AND sf.odeme_tipi='acik_hesap'
          AND sf.vade_tarihi >= CURDATE()
          AND sf.vade_tarihi <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    )";
}

$whereSQL = $kosullar ? 'WHERE ' . implode(' AND ', $kosullar) : '';

// Sıralama beyaz listesi
$siralaAlanlari = ['kod'=>'c.kod', 'ad'=>'c.ad', 'bakiye'=>'c.bakiye', 'created_at'=>'c.created_at'];
$siralaSQL = $siralaAlanlari[$sirala] ?? 'c.kod';
$yonSQL = ($yon === 'desc') ? 'DESC' : 'ASC';

// SORGU — sayfalama YOK, tüm sonuçlar
$sql = "SELECT c.*
        FROM cariler c
        $whereSQL
        ORDER BY $siralaSQL $yonSQL";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$cariler = $stmt->fetchAll();

// ============ CSV ÇIKTISI ============
$dosyaAd = 'cariler_' . date('Ymd_Hi') . '.csv';

$basliklar = [
    'Kod', 'Ad', 'Vergi No', 'Vergi Dairesi', 'Telefon', 'E-Posta',
    'Adres', 'Bakiye', 'Bakiye Durumu', 'Borç Limiti', 'Vade Gün',
    'Notlar', 'Durum', 'Kayıt Tarihi'
];

$satirlar = [];
foreach ($cariler as $c) {
    $bakiye = (float)$c['bakiye'];
    if ($bakiye > 0)      $bakDurum = 'BORÇLU';
    elseif ($bakiye < 0)  $bakDurum = 'ALACAKLI';
    else                  $bakDurum = 'SIFIR';

    $satirlar[] = [
        $c['kod'] ?? '',
        $c['ad'] ?? '',
        $c['vergi_no'] ?? '',
        $c['vergi_dairesi'] ?? '',
        $c['telefon'] ?? '',
        $c['email'] ?? '',
        $c['adres'] ?? '',
        number_format($bakiye, 2, ',', '.'),
        $bakDurum,
        number_format((float)($c['borc_limiti'] ?? 0), 2, ',', '.'),
        (int)($c['vade_gun'] ?? 0),
        $c['notlar'] ?? '',
        ($c['is_active'] ?? 1) ? 'Aktif' : 'Pasif',
        $c['created_at'] ?? '',
    ];
}

// Aktivite logu (varsa)
if (function_exists('logActivity')) {
    try { logActivity('export_cariler', count($cariler) . ' cari CSV olarak indirildi'); } catch (Exception $e) {}
}

exportCSV($dosyaAd, $basliklar, $satirlar);
