<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();

try { $db->query("SELECT 1 FROM `kk_harcamalar` LIMIT 1"); }
catch (PDOException $e) { if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} } }

$bas = clean($_GET['bas'] ?? date('Y-01-01'));
$bit = clean($_GET['bit'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bas)) $bas = date('Y-01-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bit)) $bit = date('Y-m-d');

// Kart bazında
$kartRapor = $db->prepare("
    SELECT k.id, k.banka_ad, k.kart_adi, k.son_dort,
           SUM(CASE WHEN h.tip='iade' THEN 0 ELSE h.tutar END) AS harcama,
           SUM(CASE WHEN h.tip='iade' THEN h.tutar ELSE 0 END) AS iade,
           COUNT(*) AS adet
    FROM kk_harcamalar h JOIN kk_kartlar k ON k.id = h.kart_id
    WHERE h.durum='aktif' AND h.tarih BETWEEN ? AND ?
    GROUP BY k.id, k.banka_ad, k.kart_adi, k.son_dort
    ORDER BY harcama DESC
");
$kartRapor->execute([$bas, $bit]);
$kartRapor = $kartRapor->fetchAll();

// Kategori dağılımı
$katRapor = $db->prepare("
    SELECT COALESCE(NULLIF(h.kategori,''),'(kategorisiz)') AS kategori,
           SUM(CASE WHEN h.tip='iade' THEN -h.tutar ELSE h.tutar END) AS net,
           COUNT(*) AS adet
    FROM kk_harcamalar h
    WHERE h.durum='aktif' AND h.tarih BETWEEN ? AND ?
    GROUP BY kategori ORDER BY net DESC
");
$katRapor->execute([$bas, $bit]);
$katRapor = $katRapor->fetchAll();
$katMax = max(1, max(array_map(fn($r) => abs($r['net']), $katRapor ?: [['net' => 1]])));

// Aylık trend (son 12 ay, filtre bağımsız)
$aylik = $db->query("
    SELECT DATE_FORMAT(h.tarih, '%Y-%m') AS ay,
           SUM(CASE WHEN h.tip='iade' THEN -h.tutar ELSE h.tutar END) AS net
    FROM kk_harcamalar h
    WHERE h.durum='aktif' AND h.tarih >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
    GROUP BY ay ORDER BY ay
")->fetchAll();
$aylikMap = [];
foreach ($aylik as $r) $aylikMap[$r['ay']] = (float)$r['net'];
$aylikSeri = [];
for ($i = 11; $i >= 0; $i--) {
    $ay = date('Y-m', strtotime("-$i months"));
    $aylikSeri[$ay] = $aylikMap[$ay] ?? 0;
}
$aylikMax = max(1, max(array_map('abs', $aylikSeri)));

$topH = array_sum(array_column($kartRapor, 'harcama'));
$topI = array_sum(array_column($kartRapor, 'iade'));

$yaklasan = kkYaklasanOdemeler($db, 30);
?>

<h4 class="mb-3"><i class="fas fa-chart-pie text-primary"></i> Kredi Kartı Raporu</h4>

<form method="GET" class="card card-body py-2 mb-3 no-print row g-2 flex-row align-items-end">
    <input type="hidden" name="page" value="kk_rapor">
    <div class="col-auto"><label class="form-label small mb-0">Başlangıç</label><input type="date" name="bas" class="form-control form-control-sm" value="<?= htmlspecialchars($bas) ?>"></div>
    <div class="col-auto"><label class="form-label small mb-0">Bitiş</label><input type="date" name="bit" class="form-control form-control-sm" value="<?= htmlspecialchars($bit) ?>"></div>
    <div class="col-auto"><button class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Uygula</button></div>
    <div class="col-auto"><button onclick="window.print()" type="button" class="btn btn-outline-secondary btn-sm"><i class="fas fa-print"></i> Yazdır</button></div>
</form>

<?php if ($yaklasan): ?>
<div class="card border-warning mb-3">
    <div class="card-header bg-warning-subtle py-2"><h6 class="mb-0"><i class="fas fa-bell text-warning"></i> Yaklaşan / Geciken Ödemeler (30 gün)</h6></div>
    <div class="table-responsive"><table class="table table-sm mb-0">
        <thead class="table-light"><tr><th>Kart</th><th>Son Ödeme</th><th class="text-center">Durum</th><th class="text-end">Güncel Borç</th><th class="text-end">Vadesi Geçmiş</th></tr></thead>
        <tbody>
        <?php foreach ($yaklasan as $y): ?>
            <tr class="<?= $y['durum'] === 'gecikmis' ? 'table-danger' : '' ?>">
                <td><a href="<?= url('kredi_karti_detay', ['id' => $y['kart']['id']]) ?>"><?= htmlspecialchars(kkKartEtiket($y['kart'])) ?></a></td>
                <td><?= date('d.m.Y', strtotime($y['ozet']['sonraki_son_odeme'])) ?></td>
                <td class="text-center"><?= $y['durum'] === 'gecikmis' ? '<span class="badge bg-danger">Gecikmiş</span>' : '<span class="badge bg-warning text-dark">'.$y['gun_kaldi'].' gün</span>' ?></td>
                <td class="text-end"><?= formatMoney($y['ozet']['guncel_borc']) ?> ₺</td>
                <td class="text-end text-danger"><?= $y['ozet']['vadesi_gecmis'] > 0 ? formatMoney($y['ozet']['vadesi_gecmis']).' ₺' : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-credit-card"></i> Kart Bazında (<?= date('d.m.Y', strtotime($bas)) ?> – <?= date('d.m.Y', strtotime($bit)) ?>)</h6></div>
            <div class="table-responsive"><table class="table table-sm mb-0">
                <thead class="table-light"><tr><th>Kart</th><th class="text-center">Adet</th><th class="text-end">Harcama</th><th class="text-end">İade</th><th class="text-end">Net</th></tr></thead>
                <tbody>
                <?php if (!$kartRapor): ?><tr><td colspan="5" class="text-center text-muted py-3">Kayıt yok</td></tr><?php endif; ?>
                <?php foreach ($kartRapor as $r): ?>
                    <tr>
                        <td><small><?= htmlspecialchars($r['banka_ad'].' '.$r['kart_adi']) ?> <?= $r['son_dort'] ? '****'.$r['son_dort'] : '' ?></small></td>
                        <td class="text-center"><?= $r['adet'] ?></td>
                        <td class="text-end"><?= formatMoney($r['harcama']) ?></td>
                        <td class="text-end text-success"><?= formatMoney($r['iade']) ?></td>
                        <td class="text-end fw-bold"><?= formatMoney($r['harcama'] - $r['iade']) ?> ₺</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($kartRapor): ?>
                <tfoot class="table-dark"><tr><th>Toplam</th><th></th><th class="text-end"><?= formatMoney($topH) ?></th><th class="text-end"><?= formatMoney($topI) ?></th><th class="text-end"><?= formatMoney($topH - $topI) ?> ₺</th></tr></tfoot>
                <?php endif; ?>
            </table></div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-tags"></i> Kategori Dağılımı</h6></div>
            <div class="card-body">
                <?php if (!$katRapor): ?><p class="text-muted mb-0">Kayıt yok</p><?php endif; ?>
                <?php foreach ($katRapor as $r): ?>
                    <div class="mb-2">
                        <div class="d-flex justify-content-between small"><span><?= htmlspecialchars($r['kategori']) ?> <span class="text-muted">(<?= $r['adet'] ?>)</span></span><span class="fw-bold"><?= formatMoney($r['net']) ?> ₺</span></div>
                        <div class="progress" style="height:8px;"><div class="progress-bar bg-primary" style="width:<?= round(abs($r['net']) / $katMax * 100) ?>%"></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-chart-bar"></i> Aylık Net Harcama (son 12 ay)</h6></div>
    <div class="card-body">
        <div class="d-flex gap-1 align-items-end" style="overflow-x:auto; min-height:140px;">
            <?php foreach ($aylikSeri as $ay => $net): ?>
                <div class="text-center" style="min-width:56px;">
                    <div class="small fw-bold" style="font-size:10px;"><?= $net != 0 ? formatMoney($net) : '' ?></div>
                    <div style="display:flex; flex-direction:column; justify-content:flex-end; height:100px;">
                        <div style="height:<?= round(abs($net) / $aylikMax * 100) ?>%; min-height:2px; background:linear-gradient(180deg,#4a90d9,#1e3a5f); border-radius:3px 3px 0 0;"></div>
                    </div>
                    <div class="small text-muted" style="font-size:10px;"><?= date('m.y', strtotime($ay.'-01')) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
