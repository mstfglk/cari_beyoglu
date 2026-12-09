<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();
$plakaAra = strtoupper(trim($_GET['plaka'] ?? ''));

// Plakaları (DISTINCT) liste kutusu için topla
$tumPlakalar = [];
try {
    $tumPlakalar = $db->query("
        SELECT DISTINCT plaka, COUNT(*) AS fis_sayisi, MAX(marka) AS son_marka
        FROM `satis_fisleri`
        WHERE plaka IS NOT NULL AND plaka != ''
          AND durum = 'aktif'
        GROUP BY plaka
        ORDER BY MAX(tarih) DESC
        LIMIT 100
    ")->fetchAll();
} catch (Exception $e) {
    $tumPlakalar = [];
}

// Aranan plakanın geçmişi
$fisler = [];
$toplamHarcama = 0;
$ilkServis = null;
$sonServis = null;
$cariler = [];
if ($plakaAra) {
    $st = $db->prepare("
        SELECT f.*, c.id AS cari_id, c.kod AS cari_kod, c.ad AS cari_ad, c.telefon AS cari_tel
        FROM `satis_fisleri` f
        JOIN `cariler` c ON f.cari_id = c.id
        WHERE f.plaka = ?
          AND f.durum = 'aktif'
        ORDER BY f.tarih DESC, f.created_at DESC
    ");
    $st->execute([$plakaAra]);
    $fisler = $st->fetchAll();

    foreach ($fisler as $f) {
        $toplamHarcama += (float)$f['genel_toplam'];
        if (!isset($cariler[$f['cari_id']])) {
            $cariler[$f['cari_id']] = ['ad' => $f['cari_ad'], 'kod' => $f['cari_kod'], 'sayi' => 0, 'toplam' => 0];
        }
        $cariler[$f['cari_id']]['sayi']++;
        $cariler[$f['cari_id']]['toplam'] += (float)$f['genel_toplam'];
    }
    if ($fisler) {
        $sonServis = $fisler[0]['tarih'];
        $ilkServis = end($fisler)['tarih'];
        reset($fisler);
    }
}
?>

<h2 class="mb-3"><i class="fas fa-car"></i> Araç / Plaka Servis Geçmişi</h2>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="page" value="arac_gecmisi">
            <div class="col-md-6">
                <label class="form-label fw-bold">Plaka</label>
                <input type="text" name="plaka" class="form-control text-uppercase"
                       value="<?= htmlspecialchars($plakaAra) ?>"
                       placeholder="34 ABC 123" list="plakaListesi"
                       style="font-family:'Courier New',monospace; font-weight:bold; font-size:18px;">
                <datalist id="plakaListesi">
                    <?php foreach ($tumPlakalar as $p): ?>
                        <option value="<?= htmlspecialchars($p['plaka']) ?>">
                            <?= htmlspecialchars($p['son_marka'] ?? '') ?> — <?= $p['fis_sayisi'] ?> fiş
                        </option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100"><i class="fas fa-search"></i> Geçmişi Göster</button>
            </div>
            <div class="col-md-3">
                <a href="<?= url('arac_gecmisi') ?>" class="btn btn-outline-secondary w-100"><i class="fas fa-times"></i> Temizle</a>
            </div>
        </form>
    </div>
</div>

<?php if (!$plakaAra): ?>
    <?php if (!empty($tumPlakalar)): ?>
    <div class="card">
        <div class="card-header bg-light"><h6 class="mb-0"><i class="fas fa-list"></i> Sistemde Kayıtlı Plakalar (Son işlem tarihine göre)</h6></div>
        <div class="card-body">
            <div class="row">
                <?php foreach ($tumPlakalar as $p): ?>
                <div class="col-md-3 mb-2">
                    <a href="<?= url('arac_gecmisi', ['plaka' => $p['plaka']]) ?>" class="text-decoration-none">
                        <div class="border rounded p-2 hover-shadow">
                            <span class="badge bg-dark" style="font-family:'Courier New',monospace;letter-spacing:1px;font-size:14px;"><?= htmlspecialchars($p['plaka']) ?></span>
                            <small class="d-block text-muted mt-1"><?= htmlspecialchars($p['son_marka'] ?? '-') ?></small>
                            <small class="text-primary"><?= $p['fis_sayisi'] ?> servis kaydı</small>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="alert alert-info">
        <i class="fas fa-info-circle"></i> Henüz plaka kaydı yok. Satış fişi oluştururken "Plaka" alanını doldurun, araçlar burada gözükmeye başlayacak.
    </div>
    <?php endif; ?>

<?php elseif (empty($fisler)): ?>
    <div class="alert alert-warning"><i class="fas fa-exclamation-circle"></i> <strong><?= htmlspecialchars($plakaAra) ?></strong> plakasına ait servis kaydı bulunamadı.</div>

<?php else: ?>
    <!-- Özet Kartlar -->
    <div class="row mb-3">
        <div class="col-md-3">
            <div class="card text-center border-primary">
                <div class="card-body">
                    <h6 class="text-muted mb-2">Plaka</h6>
                    <h4 class="mb-0"><span class="badge bg-dark" style="font-family:'Courier New',monospace;letter-spacing:1px;font-size:18px;"><?= htmlspecialchars($plakaAra) ?></span></h4>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center border-info">
                <div class="card-body">
                    <h6 class="text-muted mb-2">Toplam Servis</h6>
                    <h3 class="text-info mb-0"><?= count($fisler) ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center border-success">
                <div class="card-body">
                    <h6 class="text-muted mb-2">Toplam Harcama</h6>
                    <h4 class="text-success mb-0"><?= formatMoney($toplamHarcama) ?> ₺</h4>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center border-warning">
                <div class="card-body">
                    <h6 class="text-muted mb-2">Son Servis</h6>
                    <h5 class="mb-0"><?= date('d.m.Y', strtotime($sonServis)) ?></h5>
                    <small class="text-muted">
                        <?php
                        $gun = (int)((time() - strtotime($sonServis)) / 86400);
                        echo $gun . ' gün önce';
                        ?>
                    </small>
                </div>
            </div>
        </div>
    </div>

    <?php if (count($cariler) > 1): ?>
    <div class="alert alert-info">
        <i class="fas fa-info-circle"></i>
        Bu araç <strong><?= count($cariler) ?> farklı cari</strong> üzerinden işlem görmüş:
        <?php foreach ($cariler as $cid => $ci): ?>
            <a href="<?= url('ekstre', ['cari_id' => $cid]) ?>" class="badge bg-secondary text-decoration-none ms-1">
                <?= htmlspecialchars($ci['ad']) ?> (<?= $ci['sayi'] ?>)
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Servis Listesi -->
    <div class="card">
        <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-history"></i> Servis Geçmişi (Yeniden eskiye)</h6></div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Tarih</th>
                            <th>Fiş No</th>
                            <th>Cari</th>
                            <th>Marka</th>
                            <th>Açıklama</th>
                            <th class="text-end">Tutar</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($fisler as $i => $f): ?>
                        <tr>
                            <td>
                                <strong><?= date('d.m.Y', strtotime($f['tarih'])) ?></strong>
                                <?php if ($i === 0): ?><span class="badge bg-success ms-1">SON</span><?php endif; ?>
                            </td>
                            <td><strong><?= htmlspecialchars($f['fis_no']) ?></strong></td>
                            <td>
                                <a href="<?= url('ekstre', ['cari_id' => $f['cari_id']]) ?>" class="text-decoration-none">
                                    <?= htmlspecialchars($f['cari_ad']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($f['marka'] ?? '-') ?></td>
                            <td><small><?= htmlspecialchars($f['aciklama'] ?? '-') ?></small></td>
                            <td class="text-end fw-bold"><?= formatMoney($f['genel_toplam']) ?> ₺</td>
                            <td class="text-center">
                                <a href="<?= url('satis_fis_goruntule', ['id' => $f['id']]) ?>" class="btn btn-sm btn-info" title="Fişi görüntüle">
                                    <i class="fas fa-eye"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <td colspan="5" class="text-end fw-bold">TOPLAM (<?= count($fisler) ?> servis):</td>
                            <td class="text-end fw-bold text-success"><?= formatMoney($toplamHarcama) ?> ₺</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="mt-3">
        <a href="<?= url('arac_gecmisi') ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Tüm Plakalar</a>
        <button type="button" class="btn btn-info" onclick="window.print()"><i class="fas fa-print"></i> Yazdır</button>
    </div>
<?php endif; ?>

<style>
.hover-shadow { transition: all 0.2s; }
.hover-shadow:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.15); transform: translateY(-2px); border-color: var(--bs-primary) !important; }
</style>
