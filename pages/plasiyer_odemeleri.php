<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } elseif (($_POST['action'] ?? '') === 'iptal') {
        $oid = safeInt($_POST['id'] ?? 0);
        try {
            primOdemeIptal($db, $oid, (int)$_SESSION['user_id']);
            setFlash('success', '<i class="fas fa-check-circle"></i> Ödeme iptal edildi. Kapsadığı hak edişler tekrar "bekliyor" durumuna alındı.');
            redirectTo('plasiyer_odemeleri');
        } catch (Throwable $e) {
            $hata = $e->getMessage();
        }
    }
}

$plasiyerId = safeInt($_GET['plasiyer_id'] ?? 0);

$sql = "
    SELECT o.*, p.ad AS plasiyer_ad, u.full_name AS olusturan,
           k.kod AS kasa_kod, k.ad AS kasa_ad, k.tip AS kasa_tip
    FROM `plasiyer_odeme` o
    JOIN `plasiyerler` p ON o.plasiyer_id = p.id
    LEFT JOIN `users` u ON o.created_by = u.id
    LEFT JOIN `kasalar` k ON o.kasa_id = k.id
";
$params = [];
if ($plasiyerId) { $sql .= " WHERE o.plasiyer_id = ?"; $params[] = $plasiyerId; }
$sql .= " ORDER BY o.odeme_tarihi DESC, o.id DESC";
$st = $db->prepare($sql);
$st->execute($params);
$odemeler = $st->fetchAll(PDO::FETCH_ASSOC);

$plasiyerler = $db->query("SELECT `id`,`ad` FROM `plasiyerler` ORDER BY `ad`")->fetchAll();
$toplam = array_sum(array_column($odemeler, 'tutar'));

$yontemAd = ['nakit' => 'Nakit', 'havale' => 'Havale/EFT', 'mahsup' => 'Mahsup', 'diger' => 'Diğer'];
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<h4 class="mb-3"><i class="fas fa-receipt text-primary"></i> Prim Ödemeleri (Hak Ediş Transferleri)</h4>

<div class="card mb-3"><div class="card-body py-2">
    <form method="GET" class="row g-2 align-items-end">
        <input type="hidden" name="page" value="plasiyer_odemeleri">
        <div class="col-md-4">
            <label class="form-label small">Plasiyer</label>
            <select name="plasiyer_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="0">Tüm Plasiyerler</option>
                <?php foreach ($plasiyerler as $p): ?>
                    <option value="<?= $p['id'] ?>" <?= $plasiyerId == $p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['ad']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <a href="<?= url('plasiyer_rapor') ?>" class="btn btn-outline-primary btn-sm"><i class="fas fa-chart-line"></i> Prim Raporuna Dön</a>
        </div>
    </form>
</div></div>

<div class="card">
    <div class="card-header bg-white py-2 d-flex justify-content-between">
        <h6 class="mb-0"><i class="fas fa-list"></i> Ödemeler <span class="badge bg-secondary"><?= count($odemeler) ?></span></h6>
        <span class="fw-bold">Toplam: <?= formatMoney($toplam) ?> ₺</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-dark"><tr>
                <th>Ödeme Tarihi</th><th>Plasiyer</th>
                <th>Kapsanan Dönem</th><th class="text-center">Hak Ediş</th>
                <th class="text-end">Tutar</th><th>Kasa</th><th>Açıklama</th>
                <th class="text-center">İşlem</th>
            </tr></thead>
            <tbody>
            <?php if (!$odemeler): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">Henüz prim ödemesi yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($odemeler as $o): ?>
                <tr>
                    <td><strong><?= date('d.m.Y', strtotime($o['odeme_tarihi'])) ?></strong></td>
                    <td><?= htmlspecialchars($o['plasiyer_ad']) ?></td>
                    <td><small>
                        <?= $o['donem_baslangic'] ? date('d.m.Y', strtotime($o['donem_baslangic'])) : '?' ?>
                        &ndash;
                        <?= $o['donem_bitis'] ? date('d.m.Y', strtotime($o['donem_bitis'])) : '?' ?>
                    </small></td>
                    <td class="text-center"><span class="badge bg-info"><?= (int)$o['hakedis_adet'] ?></span></td>
                    <td class="text-end fw-bold"><?= formatMoney($o['tutar']) ?> ₺</td>
                    <td><small>
                        <?php if ($o['kasa_ad']): ?>
                            <?php if (!empty($o['kasa_hareket_id'])): ?>
                                <a href="<?= url('kasa_hareket_goruntule', ['id' => $o['kasa_hareket_id']]) ?>"><?= htmlspecialchars($o['kasa_kod']) ?></a>
                            <?php else: ?>
                                <?= htmlspecialchars($o['kasa_kod']) ?>
                            <?php endif; ?>
                            <span class="badge bg-<?= $o['kasa_tip'] === 'banka' ? 'primary' : 'success' ?>"><?= $o['kasa_tip'] === 'banka' ? 'Banka' : 'Nakit' ?></span>
                        <?php else: ?>
                            <span class="text-muted"><?= $yontemAd[$o['yontem']] ?? htmlspecialchars($o['yontem'] ?? '-') ?></span>
                        <?php endif; ?>
                    </small></td>
                    <td><small class="text-muted"><?= htmlspecialchars($o['aciklama'] ?? '-') ?></small></td>
                    <td class="text-center">
                        <button type="button" class="btn btn-sm btn-outline-danger" title="Ödemeyi iptal et"
                            onclick="odemeIptal(<?= $o['id'] ?>, '<?= htmlspecialchars($o['plasiyer_ad'], ENT_QUOTES) ?>', '<?= formatMoney($o['tutar']) ?>')">
                            <i class="fas fa-rotate-left"></i>
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-light small text-muted py-1">
        <i class="fas fa-info-circle"></i> Her prim ödemesi seçilen kasadan <strong>gider çıkışı</strong> olarak da işlenir. Ödeme iptal edilince kapsadığı hak edişler tekrar ödenebilir hale gelir ve <strong>kasa çıkışı geri alınır</strong>.
    </div>
</div>

<form method="POST" id="odemeIptalForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="iptal"><input type="hidden" name="id" id="odemeIptalId"></form>

<script>
function odemeIptal(id, ad, tutar) {
    if (confirm(ad + ' için ' + tutar + ' ₺ tutarındaki prim ödemesi İPTAL edilecek.\nKapsadığı hak edişler tekrar "bekliyor" olacak. Emin misiniz?')) {
        document.getElementById('odemeIptalId').value = id;
        document.getElementById('odemeIptalForm').submit();
    }
}
</script>
