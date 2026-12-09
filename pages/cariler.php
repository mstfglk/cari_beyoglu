<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

// ============================================================
// GELİŞMİŞ SÜZGEÇ SİSTEMİ (Mağara Adamı Protokolü — Saf PHP)
// ============================================================

// GET parametrelerini temizleyerek al
$q          = trim(clean($_GET['q'] ?? ''));                    // Genel arama
$q_kod      = trim(clean($_GET['q_kod'] ?? ''));                // Sadece kod
$q_ad       = trim(clean($_GET['q_ad'] ?? ''));                 // Sadece isim
$q_telefon  = trim(clean($_GET['q_telefon'] ?? ''));            // Telefon
$q_vergi    = trim(clean($_GET['q_vergi'] ?? ''));              // Vergi no
$q_sehir    = trim(clean($_GET['q_sehir'] ?? ''));              // Şehir/adres
$bakiyeDurum = clean($_GET['bakiye'] ?? '');                    // hepsi/borclu/alacakli/sifir
$bakiyeMin  = $_GET['bakiye_min'] ?? '';                        // Bakiye alt
$bakiyeMax  = $_GET['bakiye_max'] ?? '';                        // Bakiye üst
$vadeDurum  = clean($_GET['vade'] ?? '');                       // hepsi/gecmis/yaklasan/normal
$aktifDurum = clean($_GET['aktif'] ?? 'aktif');                 // aktif/pasif/hepsi
$sirala     = clean($_GET['sirala'] ?? 'kod');                  // Sıralama alanı
$yon        = clean($_GET['yon'] ?? 'asc');                     // asc/desc
$sayfa      = max(1, safeInt($_GET['sayfa'] ?? 1));
$sayfaBoy   = 50;

// WHERE koşullarını dizide topla (SQL Injection'a karşı PDO ile birleştirilecek)
$kosullar = [];
$params = [];

// Aktif/pasif filtresi
if ($aktifDurum === 'aktif') {
    $kosullar[] = "c.is_active = 1";
} elseif ($aktifDurum === 'pasif') {
    $kosullar[] = "c.is_active = 0";
}
// 'hepsi' seçilirse filtre yok

// Genel arama (kod, ad, telefon, vergi_no, adres)
if ($q !== '') {
    $kosullar[] = "(c.kod LIKE ? OR c.ad LIKE ? OR c.telefon LIKE ? OR c.vergi_no LIKE ? OR c.adres LIKE ?)";
    $w = '%' . $q . '%';
    array_push($params, $w, $w, $w, $w, $w);
}
// Detay filtreleri (varsa)
if ($q_kod !== '')     { $kosullar[] = "c.kod LIKE ?";     $params[] = '%' . $q_kod . '%'; }
if ($q_ad !== '')      { $kosullar[] = "c.ad LIKE ?";      $params[] = '%' . $q_ad . '%'; }
if ($q_telefon !== '') { $kosullar[] = "c.telefon LIKE ?"; $params[] = '%' . $q_telefon . '%'; }
if ($q_vergi !== '')   { $kosullar[] = "c.vergi_no LIKE ?"; $params[] = '%' . $q_vergi . '%'; }
if ($q_sehir !== '')   { $kosullar[] = "c.adres LIKE ?";   $params[] = '%' . $q_sehir . '%'; }

// Bakiye durumu
if ($bakiyeDurum === 'borclu')    { $kosullar[] = "c.bakiye > 0"; }
elseif ($bakiyeDurum === 'alacakli') { $kosullar[] = "c.bakiye < 0"; }
elseif ($bakiyeDurum === 'sifir')    { $kosullar[] = "c.bakiye = 0"; }

// Bakiye aralığı
if ($bakiyeMin !== '' && is_numeric($bakiyeMin)) {
    $kosullar[] = "c.bakiye >= ?";
    $params[] = (float)$bakiyeMin;
}
if ($bakiyeMax !== '' && is_numeric($bakiyeMax)) {
    $kosullar[] = "c.bakiye <= ?";
    $params[] = (float)$bakiyeMax;
}

// Vade durumu (satış fişlerinden çekilir)
// ÖNEMLİ: Cari bakiyesi 0 veya eksi ise borç ödenmiş demek — listede yok!
if ($vadeDurum === 'gecmis') {
    $kosullar[] = "c.bakiye > 0 AND EXISTS (
        SELECT 1 FROM satis_fisleri sf
        WHERE sf.cari_id = c.id AND sf.durum='aktif'
          AND sf.odeme_tipi='acik_hesap' AND sf.vade_tarihi < CURDATE()
    )";
} elseif ($vadeDurum === 'yaklasan') {
    $kosullar[] = "c.bakiye > 0 AND EXISTS (
        SELECT 1 FROM satis_fisleri sf
        WHERE sf.cari_id = c.id AND sf.durum='aktif'
          AND sf.odeme_tipi='acik_hesap'
          AND sf.vade_tarihi >= CURDATE()
          AND sf.vade_tarihi <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    )";
}

// SQL birleştirme
$whereSQL = $kosullar ? 'WHERE ' . implode(' AND ', $kosullar) : '';

// Sıralama beyaz listesi
$siralaAlanlari = ['kod'=>'c.kod', 'ad'=>'c.ad', 'bakiye'=>'c.bakiye', 'created_at'=>'c.created_at'];
$siralaSQL = $siralaAlanlari[$sirala] ?? 'c.kod';
$yonSQL = ($yon === 'desc') ? 'DESC' : 'ASC';

// TOPLAM sayısını al
$countSQL = "SELECT COUNT(*) FROM cariler c $whereSQL";
$stmt = $db->prepare($countSQL);
$stmt->execute($params);
$toplamSayi = (int)$stmt->fetchColumn();
$toplamSayfa = max(1, ceil($toplamSayi / $sayfaBoy));
if ($sayfa > $toplamSayfa) $sayfa = $toplamSayfa;
$offset = ($sayfa - 1) * $sayfaBoy;

// TOPLU İSTATİSTİK (filtreli grubun toplam bakiye durumu)
$statSQL = "SELECT
    COALESCE(SUM(CASE WHEN c.bakiye > 0 THEN c.bakiye ELSE 0 END), 0) as top_alacak,
    COALESCE(SUM(CASE WHEN c.bakiye < 0 THEN ABS(c.bakiye) ELSE 0 END), 0) as top_borc,
    COUNT(*) as top_cari
    FROM cariler c $whereSQL";
$stmt = $db->prepare($statSQL);
$stmt->execute($params);
$stat = $stmt->fetch();

// ANA SORGU
$sql = "SELECT c.*
        FROM cariler c
        $whereSQL
        ORDER BY $siralaSQL $yonSQL
        LIMIT $sayfaBoy OFFSET $offset";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$cariler = $stmt->fetchAll();

// Filtre linki üretici (mevcut parametreleri korur, birini değiştirir)
function filtreLink($degisenler = []) {
    $q = array_merge($_GET, $degisenler);
    // Boş olanları temizle
    foreach ($q as $k => $v) if ($v === '' || $v === null) unset($q[$k]);
    return '?' . http_build_query($q);
}

// Sıralama başlığı üretici
function siralaBaslik($etiket, $alan) {
    global $sirala, $yon;
    $aktif = ($sirala === $alan);
    $yeniYon = ($aktif && $yon === 'asc') ? 'desc' : 'asc';
    $ok = $aktif ? ($yon === 'asc' ? '▲' : '▼') : '';
    return '<a href="' . htmlspecialchars(filtreLink(['sirala' => $alan, 'yon' => $yeniYon])) . '" class="text-decoration-none text-dark">' . htmlspecialchars($etiket) . ' ' . $ok . '</a>';
}

// Detay panel açık mı?
$detayAcik = ($q_kod || $q_ad || $q_telefon || $q_vergi || $q_sehir || $bakiyeMin || $bakiyeMax || $vadeDurum);
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0"><i class="fas fa-users"></i> Cari Listesi <small class="text-muted">(<?= $toplamSayi ?>)</small></h4>
    <div>
        <?php
        // Excel export URL — mevcut filtreleri koru, sayfa parametresini kaldır
        $exportParams = $_GET;
        unset($exportParams['sayfa']);
        $exportParams['page'] = 'export_cariler';
        $exportUrl = 'index.php?' . http_build_query($exportParams);
        ?>
        <a href="<?= htmlspecialchars($exportUrl) ?>" class="btn btn-outline-success" title="Excel'e Aktar (mevcut filtreli)">
            <i class="fas fa-file-excel"></i> Excel'e Aktar
        </a>
        <a href="<?= url('cari_ekle') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Cari</a>
    </div>
</div>

<!-- SÜZGEÇ FORMU -->
<div class="card mb-3">
    <div class="card-body p-3">
        <form method="GET" id="filtreForm">
            <input type="hidden" name="page" value="cariler">

            <!-- SATIR 1: Genel arama + durum + sıralama -->
            <div class="row g-2 align-items-end mb-2">
                <div class="col-md-4">
                    <label class="form-label small mb-1">🔍 Genel Arama</label>
                    <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($q) ?>" placeholder="Kod, ad, telefon, vergi no, adres..." autofocus>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-1">Bakiye Durumu</label>
                    <select name="bakiye" class="form-select">
                        <option value="">Hepsi</option>
                        <option value="borclu" <?= $bakiyeDurum==='borclu'?'selected':'' ?>>🔴 Borçlu</option>
                        <option value="alacakli" <?= $bakiyeDurum==='alacakli'?'selected':'' ?>>🟢 Alacaklı</option>
                        <option value="sifir" <?= $bakiyeDurum==='sifir'?'selected':'' ?>>⚪ Sıfır</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-1">Vade Durumu</label>
                    <select name="vade" class="form-select">
                        <option value="">Hepsi</option>
                        <option value="gecmis" <?= $vadeDurum==='gecmis'?'selected':'' ?>>⚠️ Vadesi Geçmiş</option>
                        <option value="yaklasan" <?= $vadeDurum==='yaklasan'?'selected':'' ?>>⏰ Bu Hafta</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-1">Aktiflik</label>
                    <select name="aktif" class="form-select">
                        <option value="aktif" <?= $aktifDurum==='aktif'?'selected':'' ?>>✅ Aktif</option>
                        <option value="pasif" <?= $aktifDurum==='pasif'?'selected':'' ?>>❌ Pasif</option>
                        <option value="hepsi" <?= $aktifDurum==='hepsi'?'selected':'' ?>>Hepsi</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100"><i class="fas fa-filter"></i> Filtrele</button>
                </div>
            </div>

            <!-- DETAY PANELİ (Toggle) -->
            <div class="text-center">
                <a href="#" onclick="document.getElementById('detayPanel').classList.toggle('d-none'); return false;" class="text-decoration-none small">
                    <?php if ($detayAcik): ?>
                        <i class="fas fa-chevron-up"></i> Detaylı Süzgeç (Açık)
                    <?php else: ?>
                        <i class="fas fa-chevron-down"></i> Detaylı Süzgeç
                    <?php endif; ?>
                </a>
            </div>

            <div id="detayPanel" class="<?= $detayAcik ? '' : 'd-none' ?> mt-2 pt-2 border-top">
                <div class="row g-2">
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Sadece Kod</label>
                        <input type="text" name="q_kod" class="form-control form-control-sm" value="<?= htmlspecialchars($q_kod) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1">Sadece İsim</label>
                        <input type="text" name="q_ad" class="form-control form-control-sm" value="<?= htmlspecialchars($q_ad) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Telefon</label>
                        <input type="text" name="q_telefon" class="form-control form-control-sm" value="<?= htmlspecialchars($q_telefon) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Vergi No</label>
                        <input type="text" name="q_vergi" class="form-control form-control-sm" value="<?= htmlspecialchars($q_vergi) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1">Şehir / Adres</label>
                        <input type="text" name="q_sehir" class="form-control form-control-sm" value="<?= htmlspecialchars($q_sehir) ?>">
                    </div>
                </div>
                <div class="row g-2 mt-1">
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Bakiye ≥ (₺)</label>
                        <input type="number" step="0.01" name="bakiye_min" class="form-control form-control-sm" value="<?= htmlspecialchars($bakiyeMin) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Bakiye ≤ (₺)</label>
                        <input type="number" step="0.01" name="bakiye_max" class="form-control form-control-sm" value="<?= htmlspecialchars($bakiyeMax) ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <a href="<?= url('cariler') ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-times"></i> Filtreleri Sıfırla</a>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- FİLTRELİ İSTATİSTİK -->
<?php if ($toplamSayi > 0): ?>
<div class="row mb-3">
    <div class="col-md-4">
        <div class="card border-success">
            <div class="card-body p-2 text-center">
                <small class="text-muted d-block">🟢 Alacaklı Toplam</small>
                <h5 class="text-success mb-0"><?= formatMoney($stat['top_alacak']) ?> ₺</h5>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-danger">
            <div class="card-body p-2 text-center">
                <small class="text-muted d-block">🔴 Borçlu Olduğun (senin borç)</small>
                <h5 class="text-danger mb-0"><?= formatMoney($stat['top_borc']) ?> ₺</h5>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-info">
            <div class="card-body p-2 text-center">
                <small class="text-muted d-block">Net Bakiye (Filtreli)</small>
                <h5 class="<?= ($stat['top_alacak']-$stat['top_borc']) >= 0 ? 'text-success' : 'text-danger' ?> mb-0">
                    <?= formatMoney($stat['top_alacak'] - $stat['top_borc']) ?> ₺
                </h5>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- SONUÇ TABLOSU -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-dark">
                    <tr>
                        <th><?= siralaBaslik('Kod', 'kod') ?></th>
                        <th><?= siralaBaslik('Ad', 'ad') ?></th>
                        <th>Telefon</th>
                        <th>Vergi No</th>
                        <th class="text-end"><?= siralaBaslik('Bakiye', 'bakiye') ?></th>
                        <th>Vade</th>
                        <th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cariler as $c):
                        $bakRenk = $c['bakiye'] > 0 ? 'text-success' : ($c['bakiye'] < 0 ? 'text-danger' : 'text-muted');
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($c['kod']) ?></strong></td>
                        <td>
                            <a href="<?= url('cari_karti', ['id' => $c['id']]) ?>" class="text-decoration-none fw-bold text-dark">
                                <?= htmlspecialchars($c['ad']) ?>
                            </a>
                            <?php if (!empty($c['adres'])): ?>
                                <br><small class="text-muted"><?= htmlspecialchars(mb_substr($c['adres'], 0, 60)) ?></small>
                            <?php endif; ?>
                        </td>
                        <td><small><?= htmlspecialchars($c['telefon'] ?? '-') ?></small></td>
                        <td><small><?= htmlspecialchars($c['vergi_no'] ?? '-') ?></small></td>
                        <td class="text-end"><strong class="<?= $bakRenk ?>"><?= formatMoney($c['bakiye']) ?> ₺</strong></td>
                        <td><small><?= !empty($c['vade_gun']) ? (int)$c['vade_gun'] . ' gün' : '-' ?></small></td>
                        <td class="text-center">
                            <a href="<?= url('cari_karti', ['id' => $c['id']]) ?>" class="btn btn-sm btn-info" title="Kart"><i class="fas fa-id-card"></i></a>
                            <a href="<?= url('ekstre', ['cari_id' => $c['id']]) ?>" class="btn btn-sm btn-primary" title="Ekstre"><i class="fas fa-file-alt"></i></a>
                            <a href="<?= url('cari_duzenle', ['id' => $c['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($cariler)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">
                            <i class="fas fa-search fa-2x mb-2"></i><br>
                            Filtreye uygun cari bulunamadı
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- SAYFALAMA -->
    <?php if ($toplamSayfa > 1): ?>
    <div class="card-footer text-center">
        <nav>
            <ul class="pagination justify-content-center mb-0">
                <?php
                $onceki = max(1, $sayfa - 1);
                $sonraki = min($toplamSayfa, $sayfa + 1);
                ?>
                <li class="page-item <?= $sayfa==1?'disabled':'' ?>">
                    <a class="page-link" href="<?= htmlspecialchars(filtreLink(['sayfa' => $onceki])) ?>">‹</a>
                </li>
                <?php
                // Sayfa numaraları: ±3 civar
                $bas = max(1, $sayfa - 3);
                $son = min($toplamSayfa, $sayfa + 3);
                if ($bas > 1) echo '<li class="page-item"><a class="page-link" href="'.htmlspecialchars(filtreLink(['sayfa'=>1])).'">1</a></li>';
                if ($bas > 2) echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                for ($i = $bas; $i <= $son; $i++):
                ?>
                    <li class="page-item <?= $i==$sayfa?'active':'' ?>">
                        <a class="page-link" href="<?= htmlspecialchars(filtreLink(['sayfa'=>$i])) ?>"><?= $i ?></a>
                    </li>
                <?php endfor;
                if ($son < $toplamSayfa - 1) echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                if ($son < $toplamSayfa) echo '<li class="page-item"><a class="page-link" href="'.htmlspecialchars(filtreLink(['sayfa'=>$toplamSayfa])).'">'.$toplamSayfa.'</a></li>';
                ?>
                <li class="page-item <?= $sayfa==$toplamSayfa?'disabled':'' ?>">
                    <a class="page-link" href="<?= htmlspecialchars(filtreLink(['sayfa' => $sonraki])) ?>">›</a>
                </li>
            </ul>
        </nav>
        <small class="text-muted d-block mt-1">Sayfa <?= $sayfa ?> / <?= $toplamSayfa ?> · Toplam <?= $toplamSayi ?> cari</small>
    </div>
    <?php endif; ?>
</div>
