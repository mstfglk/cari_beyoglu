<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();

$stok_id = $_GET['stok_id'] ?? '';
$tip = $_GET['tip'] ?? '';
$baslangic = $_GET['baslangic'] ?? '';
$bitis = $_GET['bitis'] ?? '';

$urunler = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`miktar` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

// Seçili ürün bilgisi
$seciliUrun = null;
if ($stok_id) {
    $stmt = $db->prepare("SELECT s.*, sk.ad as kategori_ad FROM `stok` s LEFT JOIN `stok_kategoriler` sk ON s.kategori_id = sk.id WHERE s.id=?");
    $stmt->execute([$stok_id]);
    $seciliUrun = $stmt->fetch();
}

// Hareketleri getir
// Cari adı hem faturadan hem satış fişinden gelebilir (COALESCE).
$sql = "SELECT sh.*, s.kod as stok_kod, s.ad as stok_ad, s.birim,
        f.fatura_no, f.fatura_tipi,
        sf.fis_no as satis_fis_no,
        COALESCE(c.ad, csf.ad)   as cari_ad,
        COALESCE(f.cari_id, sf.cari_id) as cari_id_link
        FROM `stok_hareketler` sh
        JOIN `stok` s ON sh.stok_id = s.id
        LEFT JOIN `faturalar` f ON sh.fatura_id = f.id
        LEFT JOIN `cariler` c ON f.cari_id = c.id
        LEFT JOIN `satis_fisleri` sf ON sh.satis_fis_id = sf.id
        LEFT JOIN `cariler` csf ON sf.cari_id = csf.id
        WHERE 1=1";
$params = [];

if ($stok_id) { $sql .= " AND sh.stok_id=?"; $params[] = $stok_id; }
if ($tip) { $sql .= " AND sh.hareket_tipi=?"; $params[] = $tip; }
if ($baslangic) { $sql .= " AND sh.tarih>=?"; $params[] = $baslangic; }
if ($bitis) { $sql .= " AND sh.tarih<=?"; $params[] = $bitis; }
$sql .= " ORDER BY sh.tarih DESC, sh.id DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$hareketler = $stmt->fetchAll();

// İstatistikler
$topGiris = 0; $topCikis = 0; $topGirisTutar = 0; $topCikisTutar = 0;
foreach ($hareketler as $h) {
    if ($h['hareket_tipi'] === 'giris') {
        $topGiris += $h['miktar'];
        $topGirisTutar += $h['miktar'] * $h['birim_fiyat'];
    } else {
        $topCikis += $h['miktar'];
        $topCikisTutar += $h['miktar'] * $h['birim_fiyat'];
    }
}
?>

<!-- Select2 CSS -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<!-- Filtre -->
<div class="card mb-3 no-print">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="stok_hareketleri">
            <div class="col-md-3">
                <label class="form-label small mb-1">Ürün Seçin</label>
                <select name="stok_id" id="stokArama" class="form-select">
                    <option value="">Tüm Ürünler</option>
                    <?php foreach ($urunler as $u): ?>
                        <option value="<?= $u['id'] ?>" <?= $stok_id == $u['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($u['kod'].' - '.$u['ad'].' (Stok: '.$u['miktar'].' '.$u['birim'].')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Hareket Tipi</label>
                <select name="tip" class="form-select">
                    <option value="">Tümü</option>
                    <option value="giris" <?= $tip === 'giris' ? 'selected' : '' ?>>Giriş</option>
                    <option value="cikis" <?= $tip === 'cikis' ? 'selected' : '' ?>>Çıkış</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Başlangıç</label>
                <input type="date" name="baslangic" class="form-control" value="<?= $baslangic ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Bitiş</label>
                <input type="date" name="bitis" class="form-control" value="<?= $bitis ?>">
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <button type="submit" class="btn btn-primary me-1"><i class="fas fa-filter"></i> Filtrele</button>
                <a href="<?= url('stok_hareketleri') ?>" class="btn btn-secondary me-1">Temizle</a>
                <button type="button" onclick="window.print()" class="btn btn-outline-info"><i class="fas fa-print"></i></button>
                <a href="<?= url('export_stok_hareket', ['stok_id'=>$stok_id,'tip'=>$tip,'bas'=>$baslangic,'bit'=>$bitis]) ?>" class="btn btn-outline-success"><i class="fas fa-file-excel"></i></a>
            </div>
        </form>
    </div>
</div>

<?php if ($seciliUrun): ?>
<!-- Seçili Ürün Bilgi Kartı -->
<div class="card mb-3 border-primary">
    <div class="card-body">
        <div class="row align-items-center">
            <div class="col-md-3">
                <h5 class="mb-1"><?= htmlspecialchars($seciliUrun['kod']) ?></h5>
                <h6 class="text-primary"><?= htmlspecialchars($seciliUrun['ad']) ?></h6>
                <span class="badge bg-secondary"><?= htmlspecialchars($seciliUrun['kategori_ad'] ?? 'Kategorisiz') ?></span>
            </div>
            <div class="col-md-9">
                <div class="row text-center">
                    <div class="col-md-2">
                        <div class="border rounded p-2">
                            <small class="text-muted d-block">Mevcut Stok</small>
                            <strong class="fs-5 <?= $seciliUrun['miktar'] <= $seciliUrun['min_miktar'] ? 'text-danger' : 'text-success' ?>">
                                <?= $seciliUrun['miktar'] ?> <?= $seciliUrun['birim'] ?>
                            </strong>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="border rounded p-2">
                            <small class="text-muted d-block">Min. Stok</small>
                            <strong><?= $seciliUrun['min_miktar'] ?> <?= $seciliUrun['birim'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="border rounded p-2 bg-success bg-opacity-10">
                            <small class="text-muted d-block">Toplam Giriş</small>
                            <strong class="text-success"><?= $topGiris ?> <?= $seciliUrun['birim'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="border rounded p-2 bg-danger bg-opacity-10">
                            <small class="text-muted d-block">Toplam Çıkış</small>
                            <strong class="text-danger"><?= $topCikis ?> <?= $seciliUrun['birim'] ?></strong>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="border rounded p-2">
                            <small class="text-muted d-block">Giriş Tutarı</small>
                            <strong class="text-success"><?= formatMoney($topGirisTutar) ?>₺</strong>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="border rounded p-2">
                            <small class="text-muted d-block">Çıkış Tutarı</small>
                            <strong class="text-danger"><?= formatMoney($topCikisTutar) ?>₺</strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php elseif (!$stok_id && $hareketler): ?>
<!-- Genel İstatistik -->
<div class="row mb-3">
    <div class="col-md-3">
        <div class="card bg-success bg-opacity-10 border-success">
            <div class="card-body text-center py-2">
                <small class="text-muted">Toplam Giriş</small>
                <h5 class="text-success mb-0"><?= $topGiris ?></h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-danger bg-opacity-10 border-danger">
            <div class="card-body text-center py-2">
                <small class="text-muted">Toplam Çıkış</small>
                <h5 class="text-danger mb-0"><?= $topCikis ?></h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success bg-opacity-10 border-success">
            <div class="card-body text-center py-2">
                <small class="text-muted">Giriş Tutarı</small>
                <h5 class="text-success mb-0"><?= formatMoney($topGirisTutar) ?>₺</h5>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-danger bg-opacity-10 border-danger">
            <div class="card-body text-center py-2">
                <small class="text-muted">Çıkış Tutarı</small>
                <h5 class="text-danger mb-0"><?= formatMoney($topCikisTutar) ?>₺</h5>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Hareket Tablosu -->
<div class="card">
    <div class="card-header bg-white d-flex justify-content-between">
        <h6 class="mb-0">
            <i class="fas fa-dolly"></i> 
            <?php if ($seciliUrun): ?>
                <?= htmlspecialchars($seciliUrun['kod'].' - '.$seciliUrun['ad']) ?> - Hareket Geçmişi
            <?php else: ?>
                Tüm Stok Hareketleri
            <?php endif; ?>
        </h6>
        <span class="badge bg-primary"><?= count($hareketler) ?> kayıt</span>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped table-sm">
                <thead class="table-dark">
                    <tr>
                        <th>Tarih</th>
                        <?php if (!$stok_id): ?><th>Ürün</th><?php endif; ?>
                        <th>Tip</th>
                        <th class="text-end">Miktar</th>
                        <th class="text-end">Birim Fiyat</th>
                        <th class="text-end">Toplam Tutar</th>
                        <th>Belge</th>
                        <th>Cari</th>
                        <th>Açıklama</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($hareketler): ?>
                        <?php $kalanMiktar = 0; ?>
                        <?php foreach (array_reverse($hareketler) as $h): ?>
                        <?php 
                            if ($h['hareket_tipi'] === 'giris') $kalanMiktar += $h['miktar'];
                            else $kalanMiktar -= $h['miktar'];
                        ?>
                        <?php endforeach; ?>
                        
                        <?php foreach ($hareketler as $h): ?>
                        <tr>
                            <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                            <?php if (!$stok_id): ?>
                                <td><strong><?= htmlspecialchars($h['stok_kod']) ?></strong> - <?= htmlspecialchars($h['stok_ad']) ?></td>
                            <?php endif; ?>
                            <td>
                                <?php if ($h['hareket_tipi'] === 'giris'): ?>
                                    <span class="badge bg-success"><i class="fas fa-arrow-down"></i> Giriş</span>
                                <?php else: ?>
                                    <span class="badge bg-danger"><i class="fas fa-arrow-up"></i> Çıkış</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <strong class="<?= $h['hareket_tipi'] === 'giris' ? 'text-success' : 'text-danger' ?>">
                                    <?= $h['hareket_tipi'] === 'giris' ? '+' : '-' ?><?= $h['miktar'] ?> <?= $h['birim'] ?>
                                </strong>
                            </td>
                            <td class="text-end"><?= formatMoney($h['birim_fiyat']) ?> ₺</td>
                            <td class="text-end"><?= formatMoney($h['miktar'] * $h['birim_fiyat']) ?> ₺</td>
                            <td>
                                <?php if ($h['fatura_no']): ?>
                                    <a href="<?= url('fatura_goruntule', ['id' => $h['fatura_id']]) ?>" class="text-decoration-none">
                                        <span class="badge bg-<?= $h['fatura_tipi'] === 'alis' ? 'info' : 'primary' ?>">
                                            <i class="fas fa-file-invoice"></i> <?= htmlspecialchars($h['fatura_no']) ?>
                                        </span>
                                    </a>
                                <?php elseif (!empty($h['satis_fis_no'])): ?>
                                    <a href="<?= url('satis_fis_goruntule', ['id' => $h['satis_fis_id']]) ?>" class="text-decoration-none">
                                        <span class="badge bg-warning text-dark">
                                            <i class="fas fa-receipt"></i> <?= htmlspecialchars($h['satis_fis_no']) ?>
                                        </span>
                                    </a>
                                <?php elseif (!empty($h['sayim_id'])): ?>
                                    <span class="badge bg-secondary"><i class="fas fa-clipboard-check"></i> Sayım</span>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($h['cari_ad']) && !empty($h['cari_id_link'])): ?>
                                    <a href="<?= url('cari_karti', ['id' => $h['cari_id_link']]) ?>"><?= htmlspecialchars($h['cari_ad']) ?></a>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td><small><?= htmlspecialchars($h['aciklama'] ?? '-') ?></small></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="<?= $stok_id ? 8 : 9 ?>" class="text-center text-muted py-4">
                            <i class="fas fa-inbox fa-3x mb-2 d-block"></i>
                            <?php if ($stok_id): ?>
                                Bu ürüne ait hareket bulunamadı
                            <?php else: ?>
                                Henüz stok hareketi yok. Fatura oluşturarak veya manuel stok girişi yaparak başlayın.
                            <?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(document).ready(function() {
    $('#stokArama').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Ürün adı veya kodu ile arayın...',
        allowClear: true,
        language: {
            noResults: function() { return "Ürün bulunamadı"; }
        }
    });
    
    // Ürün seçilince otomatik form gönder
    $('#stokArama').on('change', function() {
        $(this).closest('form').submit();
    });
});
</script>