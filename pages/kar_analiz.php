<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

// Filtreler
$baslangic = $_GET['baslangic'] ?? date('Y-m-01'); // Ayın başı
$bitis     = $_GET['bitis']     ?? date('Y-m-d');
$limit     = safeInt($_GET['limit'] ?? 20);
if ($limit < 5) $limit = 5;
if ($limit > 100) $limit = 100;

// === ÜRÜN BAZLI KAR ANALIZI ===
$urunKar = $db->prepare("
    SELECT
        s.id, s.kod, s.ad, s.raf_kodu, s.resim, s.miktar as stok_kalan,
        s.alis_fiyat, s.satis_fiyat,
        SUM(sk.miktar) as satilan_miktar,
        SUM(sk.toplam) as satis_tutari,
        SUM(sk.miktar * sk.alis_fiyat) as maliyet_tutari,
        SUM(sk.toplam) - SUM(sk.miktar * sk.alis_fiyat) as net_kar,
        COUNT(DISTINCT sf.id) as fis_sayisi
    FROM `satis_fis_kalemler` sk
    JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
    JOIN `stok` s ON sk.stok_id = s.id
    WHERE sf.durum='aktif'
      AND sf.tarih BETWEEN ? AND ?
      AND s.is_active=1
    GROUP BY s.id, s.kod, s.ad, s.raf_kodu, s.resim, s.miktar, s.alis_fiyat, s.satis_fiyat
    HAVING satis_tutari > 0
    ORDER BY net_kar DESC
    LIMIT ?
");
$urunKar->bindValue(1, $baslangic);
$urunKar->bindValue(2, $bitis);
$urunKar->bindValue(3, $limit, PDO::PARAM_INT);
try { $urunKar->execute(); $enKarli = $urunKar->fetchAll(); }
catch (Exception $e) { $enKarli = []; }

// === EN DÜŞÜK MARJLI (TEHLIKELI) ÜRÜNLER ===
$dusukMarj = $db->prepare("
    SELECT
        s.id, s.kod, s.ad, s.resim, s.miktar as stok_kalan,
        s.alis_fiyat, s.satis_fiyat,
        SUM(sk.miktar) as satilan_miktar,
        SUM(sk.toplam) as satis_tutari,
        SUM(sk.miktar * sk.alis_fiyat) as maliyet_tutari,
        SUM(sk.toplam) - SUM(sk.miktar * sk.alis_fiyat) as net_kar,
        CASE WHEN SUM(sk.toplam) > 0
             THEN ((SUM(sk.toplam) - SUM(sk.miktar * sk.alis_fiyat)) / SUM(sk.toplam)) * 100
             ELSE 0 END as marj_yuzde
    FROM `satis_fis_kalemler` sk
    JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
    JOIN `stok` s ON sk.stok_id = s.id
    WHERE sf.durum='aktif'
      AND sf.tarih BETWEEN ? AND ?
      AND s.is_active=1
    GROUP BY s.id, s.kod, s.ad, s.resim, s.miktar, s.alis_fiyat, s.satis_fiyat
    HAVING satis_tutari > 100
    ORDER BY marj_yuzde ASC
    LIMIT ?
");
$dusukMarj->bindValue(1, $baslangic);
$dusukMarj->bindValue(2, $bitis);
$dusukMarj->bindValue(3, $limit, PDO::PARAM_INT);
try { $dusukMarj->execute(); $tehlikeli = $dusukMarj->fetchAll(); }
catch (Exception $e) { $tehlikeli = []; }

// === ÖZET İSTATİSTİKLER ===
$genelOzet = $db->prepare("
    SELECT
        COALESCE(SUM(sk.toplam), 0) as toplam_satis,
        COALESCE(SUM(sk.miktar * sk.alis_fiyat), 0) as toplam_maliyet,
        COUNT(DISTINCT sk.stok_id) as urun_sayisi,
        COUNT(DISTINCT sf.id) as fis_sayisi
    FROM `satis_fis_kalemler` sk
    JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
    JOIN `stok` s ON sk.stok_id = s.id
    WHERE sf.durum='aktif'
      AND sf.tarih BETWEEN ? AND ?
");
$genelOzet->execute([$baslangic, $bitis]);
$ozet = $genelOzet->fetch();
$topKar = (float)$ozet['toplam_satis'] - (float)$ozet['toplam_maliyet'];
$topMarj = $ozet['toplam_satis'] > 0 ? ($topKar / $ozet['toplam_satis']) * 100 : 0;

// === HIÇ SATILMAYAN ÜRÜNLER (STOK VAR AMA HAREKET YOK) ===
$hareketsizUrun = $db->prepare("
    SELECT s.id, s.kod, s.ad, s.miktar, s.alis_fiyat, s.satis_fiyat, s.raf_kodu,
           (s.miktar * s.alis_fiyat) as depo_maliyet
    FROM `stok` s
    WHERE s.is_active=1
      AND s.miktar > 0
      AND NOT EXISTS (
          SELECT 1 FROM `satis_fis_kalemler` sk
          JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
          WHERE sk.stok_id = s.id
            AND sf.durum = 'aktif'
            AND sf.tarih BETWEEN ? AND ?
      )
    ORDER BY depo_maliyet DESC
    LIMIT 20
");
try { $hareketsizUrun->execute([$baslangic, $bitis]); $olu = $hareketsizUrun->fetchAll(); }
catch (Exception $e) { $olu = []; }
$oluToplamMaliyet = array_sum(array_column($olu, 'depo_maliyet'));
?>

<h2 class="mb-3"><i class="fas fa-chart-line text-success"></i> Kâr Analiz Dashboardu</h2>

<!-- Filtre Barı -->
<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="page" value="kar_analiz">
            <div class="col-md-3">
                <label class="form-label small">Başlangıç Tarihi</label>
                <input type="date" name="baslangic" class="form-control" value="<?= htmlspecialchars($baslangic) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Bitiş Tarihi</label>
                <input type="date" name="bitis" class="form-control" value="<?= htmlspecialchars($bitis) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Limit</label>
                <select name="limit" class="form-select">
                    <?php foreach ([10, 20, 50, 100] as $l): ?>
                        <option value="<?= $l ?>" <?= $limit == $l ? 'selected' : '' ?>><?= $l ?> ürün</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrele</button>
                <a href="<?= url('kar_analiz') ?>" class="btn btn-secondary">Bu Ay</a>
                <a href="<?= url('kar_analiz', ['baslangic'=>date('Y-01-01'), 'bitis'=>date('Y-m-d')]) ?>" class="btn btn-outline-primary">Bu Yıl</a>
            </div>
        </form>
    </div>
</div>

<!-- ÖZET KARTLAR -->
<div class="row mb-3">
    <div class="col-md-3">
        <div class="card border-primary">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-shopping-cart"></i> Toplam Satış</h6>
                <h3 class="text-primary"><?= formatMoney($ozet['toplam_satis']) ?> ₺</h3>
                <small class="text-muted"><?= (int)$ozet['fis_sayisi'] ?> fişte <?= (int)$ozet['urun_sayisi'] ?> farklı ürün</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-warning">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-coins"></i> Toplam Maliyet</h6>
                <h3 class="text-warning"><?= formatMoney($ozet['toplam_maliyet']) ?> ₺</h3>
                <small class="text-muted">Satılan ürünlerin alış tutarı</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-success">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-hand-holding-usd"></i> Net Kâr</h6>
                <h3 class="<?= $topKar >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($topKar) ?> ₺</h3>
                <small class="text-muted">Bu dönemin gerçekleşen kârı</small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card border-info">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-percent"></i> Ortalama Marj</h6>
                <h3 class="text-<?= $topMarj >= 20 ? 'success' : ($topMarj >= 10 ? 'warning' : 'danger') ?>">
                    %<?= number_format($topMarj, 1, ',', '.') ?>
                </h3>
                <small class="text-muted">
                    <?php if ($topMarj >= 20): ?><span class="text-success">🟢 Sağlıklı</span>
                    <?php elseif ($topMarj >= 10): ?><span class="text-warning">🟡 Orta</span>
                    <?php else: ?><span class="text-danger">🔴 Kritik</span><?php endif; ?>
                </small>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- EN KARLI ÜRÜNLER -->
    <div class="col-md-12 mb-3">
        <div class="card border-success">
            <div class="card-header bg-success text-white">
                <h6 class="mb-0"><i class="fas fa-trophy"></i> EN KARLI ÜRÜNLER (Top <?= $limit ?>)</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th width="50">Resim</th>
                                <th>Kod / Ürün</th>
                                <th class="text-end">Satılan</th>
                                <th class="text-end">Satış</th>
                                <th class="text-end text-warning">Maliyet</th>
                                <th class="text-end text-success">Net Kâr</th>
                                <th class="text-end">Marj</th>
                                <th class="text-end">Stok</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($enKarli as $i => $u):
                                $marj = $u['satis_tutari'] > 0 ? ($u['net_kar'] / $u['satis_tutari']) * 100 : 0;
                            ?>
                            <tr>
                                <td><strong><?= $i+1 ?></strong></td>
                                <td>
                                    <?php if (!empty($u['resim'])): ?>
                                        <img src="uploads/urunler/thumb_<?= htmlspecialchars($u['resim']) ?>"
                                             style="width:36px;height:36px;object-fit:cover;border-radius:4px;cursor:pointer;"
                                             onclick="karResimPopup('uploads/urunler/<?= htmlspecialchars($u['resim']) ?>', '<?= htmlspecialchars(addslashes($u['kod'].' - '.$u['ad'])) ?>')">
                                    <?php else: ?>
                                        <i class="fas fa-image text-muted"></i>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= url('stok_duzenle', ['id'=>$u['id']]) ?>" class="fw-bold text-decoration-none">
                                        <?= htmlspecialchars($u['ad']) ?>
                                    </a>
                                    <small class="d-block text-muted"><?= htmlspecialchars($u['kod']) ?><?= $u['raf_kodu'] ? ' • '.htmlspecialchars($u['raf_kodu']) : '' ?></small>
                                </td>
                                <td class="text-end"><?= rtrim(rtrim(number_format($u['satilan_miktar'], 2, ',', '.'), '0'), ',') ?></td>
                                <td class="text-end fw-bold text-success"><?= formatMoney($u['satis_tutari']) ?> ₺</td>
                                <td class="text-end text-warning"><?= formatMoney($u['maliyet_tutari']) ?> ₺</td>
                                <td class="text-end fw-bold text-success"><?= formatMoney($u['net_kar']) ?> ₺</td>
                                <td class="text-end">
                                    <span class="badge bg-<?= $marj >= 20 ? 'success' : ($marj >= 10 ? 'warning' : 'danger') ?>">
                                        %<?= number_format($marj, 1, ',', '.') ?>
                                    </span>
                                </td>
                                <td class="text-end small text-muted"><?= rtrim(rtrim(number_format($u['stok_kalan'], 2, ',', '.'), '0'), ',') ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($enKarli)): ?>
                                <tr><td colspan="9" class="text-center text-muted py-4">Bu dönemde satış yok</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- DÜŞÜK MARJLI (TEHLİKELİ) ÜRÜNLER -->
    <?php if (!empty($tehlikeli)): ?>
    <div class="col-md-6 mb-3">
        <div class="card border-danger">
            <div class="card-header bg-danger text-white">
                <h6 class="mb-0"><i class="fas fa-exclamation-triangle"></i> DÜŞÜK MARJLI ÜRÜNLER (Tehlikeli)</h6>
            </div>
            <div class="card-body p-0">
                <div class="alert alert-warning m-2 mb-0 py-2" style="font-size:12px;">
                    <i class="fas fa-info-circle"></i> Bu ürünlerin fiyatlarını gözden geçir. Zarara veya düşük kâra çalışıyorsun.
                </div>
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Ürün</th>
                            <th class="text-end">Marj</th>
                            <th class="text-end">Net Kâr</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tehlikeli as $u): ?>
                        <tr>
                            <td>
                                <a href="<?= url('stok_duzenle', ['id'=>$u['id']]) ?>" class="fw-bold text-decoration-none">
                                    <?= htmlspecialchars($u['ad']) ?>
                                </a>
                                <small class="d-block text-muted">
                                    <?= htmlspecialchars($u['kod']) ?> •
                                    Alış: <?= formatMoney($u['alis_fiyat']) ?>₺ • Satış: <?= formatMoney($u['satis_fiyat']) ?>₺
                                </small>
                            </td>
                            <td class="text-end">
                                <span class="badge bg-<?= $u['marj_yuzde'] < 0 ? 'dark' : ($u['marj_yuzde'] < 10 ? 'danger' : 'warning') ?>">
                                    %<?= number_format($u['marj_yuzde'], 1, ',', '.') ?>
                                </span>
                            </td>
                            <td class="text-end fw-bold <?= $u['net_kar'] >= 0 ? 'text-warning' : 'text-danger' ?>">
                                <?= formatMoney($u['net_kar']) ?> ₺
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- HAREKETSIZ (ÖLÜ) STOK -->
    <?php if (!empty($olu)): ?>
    <div class="col-md-6 mb-3">
        <div class="card border-secondary">
            <div class="card-header bg-secondary text-white d-flex justify-content-between">
                <h6 class="mb-0"><i class="fas fa-skull"></i> HAREKETSİZ STOK</h6>
                <span class="badge bg-warning text-dark">Ölü Sermaye: <?= formatMoney($oluToplamMaliyet) ?> ₺</span>
            </div>
            <div class="card-body p-0">
                <div class="alert alert-info m-2 mb-0 py-2" style="font-size:12px;">
                    <i class="fas fa-info-circle"></i> Bu dönemde hiç satılmayan ama stokta duran ürünler. Kampanya/indirim düşünebilirsin.
                </div>
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Ürün</th>
                            <th class="text-end">Stok</th>
                            <th class="text-end">Bağlı Sermaye</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($olu as $u): ?>
                        <tr>
                            <td>
                                <a href="<?= url('stok_duzenle', ['id'=>$u['id']]) ?>" class="fw-bold text-decoration-none">
                                    <?= htmlspecialchars($u['ad']) ?>
                                </a>
                                <small class="d-block text-muted"><?= htmlspecialchars($u['kod']) ?><?= $u['raf_kodu'] ? ' • '.htmlspecialchars($u['raf_kodu']) : '' ?></small>
                            </td>
                            <td class="text-end"><?= rtrim(rtrim(number_format($u['miktar'], 2, ',', '.'), '0'), ',') ?></td>
                            <td class="text-end fw-bold text-warning"><?= formatMoney($u['depo_maliyet']) ?> ₺</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- RESİM POPUP -->
<div class="modal fade" id="karResimModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="background:rgba(0,0,0,0.95); border:none;">
            <div class="modal-header border-0">
                <h6 class="modal-title text-white" id="karResimBaslik"></h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center p-2">
                <img id="karResimImg" src="" style="max-width:100%; max-height:75vh; object-fit:contain; border-radius:8px;">
            </div>
        </div>
    </div>
</div>

<script>
function karResimPopup(url, baslik) {
    document.getElementById('karResimImg').src = url;
    document.getElementById('karResimBaslik').textContent = baslik;
    new bootstrap.Modal(document.getElementById('karResimModal')).show();
}
</script>
