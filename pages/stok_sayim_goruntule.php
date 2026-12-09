<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!function_exists('sayimDurumAd')) { function sayimDurumAd($d) { return ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'][$d] ?? $d; } }
if (!function_exists('sayimDurumRenk')) { function sayimDurumRenk($d) { return ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'][$d] ?? 'secondary'; } }
if (!function_exists('kasaIslemAd')) { function kasaIslemAd($i) { return ['tahsilat'=>'Tahsilat','tediye'=>'Tediye','virman'=>'Virman','gelir'=>'Gelir','gider'=>'Gider','acilis'=>'Açılış'][$i] ?? $i; } }
if (!function_exists('kasaTipiAd')) { function kasaTipiAd($t) { return ['nakit'=>'Nakit Kasa','banka'=>'Banka Hesabı','pos'=>'POS / Kredi Kartı'][$t] ?? $t; } }
if (!function_exists('safeRedirect')) {
    function safeRedirect($u) {
        if (!headers_sent()) { header('Location: '.$u); exit; }
        echo '<meta http-equiv="refresh" content="0;url='.htmlspecialchars($u).'"><script>location.replace('.json_encode($u).');</script>';
        exit;
    }
}

$db = getDB();
try {
    $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>stok_sayim</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}


$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Sayım ID gerekli.</div>'; return; }

$st = $db->prepare("SELECT ss.*, k.ad AS kategori_ad, u.full_name AS olusturan, u2.full_name AS onaylayan_ad
    FROM `stok_sayim` ss
    LEFT JOIN `stok_kategoriler` k ON ss.kategori_id=k.id
    LEFT JOIN `users` u ON ss.created_by = u.id
    LEFT JOIN `users` u2 ON ss.onaylayan = u2.id
    WHERE ss.id=?");
$st->execute([$id]);
$sayim = $st->fetch();
if (!$sayim) { echo '<div class="alert alert-danger">Sayım bulunamadı.</div>'; return; }

$kStmt = $db->prepare("SELECT sd.*, s.kod, s.ad, s.birim, s.raf_kodu
    FROM `stok_sayim_detay` sd
    LEFT JOIN `stok` s ON sd.stok_id = s.id
    WHERE sd.sayim_id=?
    ORDER BY s.kod");
$kStmt->execute([$id]);
$kalemler = $kStmt->fetchAll();

$yazdir = isset($_GET['yazdir']);
?>

<?php if (!empty($_GET['onaylandi'])): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle"></i> Sayım fişi onaylandı, stok güncellendi.</div>
<?php endif; ?>

<?php if ($yazdir): ?>
<style>@media print { .sidebar, .main-content > .row:first-child, .no-print, button, a.btn { display: none !important; } .main-content { margin-left: 0 !important; } }</style>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
        <strong>
            <i class="fas fa-clipboard-check"></i> Sayım Fişi: <?= htmlspecialchars($sayim['fis_no']) ?>
            <span class="badge bg-<?= sayimDurumRenk($sayim['durum']) ?>"><?= sayimDurumAd($sayim['durum']) ?></span>
        </strong>
        <div class="no-print">
            <a href="<?= url('stok_sayim') ?>" class="btn btn-sm btn-secondary"><i class="fas fa-arrow-left"></i> Liste</a>
            <?php if ($sayim['durum']==='taslak'): ?>
                <a href="<?= url('stok_sayim_duzenle', ['id'=>$id]) ?>" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i> Düzenle</a>
            <?php endif; ?>
            <a href="<?= url('stok_sayim_goruntule', ['id'=>$id, 'yazdir'=>1]) ?>" class="btn btn-sm btn-info"><i class="fas fa-print"></i> Yazdır</a>
        </div>
    </div>
    <div class="card-body">
        <table class="table table-sm table-bordered mb-0">
            <tr>
                <th width="150">Tarih</th>
                <td><?= date('d.m.Y', strtotime($sayim['tarih'])) ?></td>
                <th width="150">Kategori</th>
                <td><?= htmlspecialchars($sayim['kategori_ad'] ?? 'Tüm Kategoriler') ?></td>
            </tr>
            <tr>
                <th>Açıklama</th>
                <td colspan="3"><?= htmlspecialchars($sayim['aciklama'] ?? '-') ?></td>
            </tr>
            <tr>
                <th>Oluşturan</th>
                <td><?= htmlspecialchars($sayim['olusturan'] ?? '-') ?><br><small class="text-muted"><?= date('d.m.Y H:i', strtotime($sayim['created_at'])) ?></small></td>
                <th>Onaylayan</th>
                <td>
                    <?php if ($sayim['onaylayan_ad']): ?>
                        <?= htmlspecialchars($sayim['onaylayan_ad']) ?><br><small class="text-muted"><?= date('d.m.Y H:i', strtotime($sayim['onay_tarih'])) ?></small>
                    <?php else: ?>-<?php endif; ?>
                </td>
            </tr>
        </table>
    </div>
</div>

<div class="row mb-3">
    <div class="col-md-4"><div class="card text-bg-info"><div class="card-body py-2">
        <div class="small">Toplam Kalem</div>
        <div class="h4 mb-0"><?= count($kalemler) ?></div>
    </div></div></div>
    <div class="col-md-4"><div class="card <?= $sayim['toplam_fark_adet']<0?'text-bg-danger':'text-bg-success' ?>"><div class="card-body py-2">
        <div class="small">Toplam Fark Adet</div>
        <div class="h4 mb-0"><?= number_format($sayim['toplam_fark_adet'],3) ?></div>
    </div></div></div>
    <div class="col-md-4"><div class="card <?= $sayim['toplam_fark_tutar']<0?'text-bg-danger':'text-bg-success' ?>"><div class="card-body py-2">
        <div class="small">Toplam Fark Tutar</div>
        <div class="h4 mb-0"><?= formatMoney($sayim['toplam_fark_tutar']) ?> ₺</div>
    </div></div></div>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Kod</th>
                        <th>Ürün</th>
                        <th>Raf</th>
                        <th class="text-end">Sistem</th>
                        <th class="text-end">Sayılan</th>
                        <th class="text-end">Fark</th>
                        <th class="text-end">Birim Fiyat</th>
                        <th class="text-end">Fark Tutarı</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($kalemler as $k): ?>
                    <tr>
                        <td><small><?= htmlspecialchars($k['kod']) ?></small></td>
                        <td><small><?= htmlspecialchars($k['ad']) ?></small></td>
                        <td><small class="text-muted"><?= htmlspecialchars($k['raf_kodu'] ?? '-') ?></small></td>
                        <td class="text-end"><?= number_format($k['sistem_miktar'],3) ?> <small><?= htmlspecialchars($k['birim']) ?></small></td>
                        <td class="text-end"><?= number_format($k['sayilan_miktar'],3) ?></td>
                        <td class="text-end <?= $k['fark']<0?'text-danger':($k['fark']>0?'text-success':'text-muted') ?>">
                            <strong><?= number_format($k['fark'],3) ?></strong>
                        </td>
                        <td class="text-end"><?= formatMoney($k['birim_fiyat']) ?> ₺</td>
                        <td class="text-end <?= $k['fark_tutar']<0?'text-danger':($k['fark_tutar']>0?'text-success':'text-muted') ?>">
                            <strong><?= formatMoney($k['fark_tutar']) ?> ₺</strong>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                    <tr>
                        <th colspan="5" class="text-end">Toplam:</th>
                        <th class="text-end"><?= number_format($sayim['toplam_fark_adet'],3) ?></th>
                        <th></th>
                        <th class="text-end"><?= formatMoney($sayim['toplam_fark_tutar']) ?> ₺</th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>

<?php if ($yazdir): ?>
<script>window.onload = function(){ setTimeout(window.print, 300); }</script>
<?php endif; ?>
