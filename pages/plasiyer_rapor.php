<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

$plasiyerler = $db->query("SELECT `id`,`ad`,`prim_orani`,`odeme_periyodu`,`is_active` FROM `plasiyerler` ORDER BY `is_active` DESC, `ad`")->fetchAll();

// Hak edişleri güncel tut (yeni tahsilatları çek) — POST'tan da önce
$senkron = plasiyerHakedisSenkronize($db);

// POST — prim ödemesi
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } elseif (($_POST['action'] ?? '') === 'prim_ode') {
        $pid = safeInt($_POST['plasiyer_id'] ?? 0);
        $bitis = clean($_POST['bitis_tarih'] ?? date('Y-m-d'));
        try {
            $sonuc = primOde($db, $pid, $bitis, [
                'odeme_tarihi' => clean($_POST['odeme_tarihi'] ?? date('Y-m-d')),
                'kasa_id'      => safeInt($_POST['kasa_id'] ?? 0),
                'aciklama'     => clean(trim($_POST['aciklama'] ?? '')),
            ], (int)$_SESSION['user_id']);
            setFlash('success', '<i class="fas fa-check-circle"></i> Prim ödemesi kaydedildi: <strong>' . formatMoney($sonuc['tutar']) . ' ₺</strong> (' . $sonuc['adet'] . ' hak ediş). Kasadan çıkış yapıldı, transfer edildi olarak işaretlendi.');
            redirectTo('plasiyer_rapor', ['plasiyer_id' => $pid]);
        } catch (Throwable $e) {
            $hata = $e->getMessage();
        }
    }
}

$plasiyerId = safeInt($_GET['plasiyer_id'] ?? 0);
$bas = clean($_GET['bas'] ?? date('Y-m-01'));
$bit = clean($_GET['bit'] ?? date('Y-m-d'));
$dokumDurum = clean($_GET['durum'] ?? '');

$secili = null;
foreach ($plasiyerler as $p) { if ($p['id'] == $plasiyerId) $secili = $p; }

$primKasalari = primOdemeKasalari($db);

$ozet = $musteriler = $dokum = [];
if ($secili) {
    $ozet       = plasiyerOzet($db, $plasiyerId, $bas, $bit);
    $musteriler = plasiyerMusteriRapor($db, $plasiyerId, $bas, $bit);
    $dokum      = plasiyerHakedisDokum($db, $plasiyerId, $bas, $bit, $dokumDurum ?: null);
}

$hakedisDurumRozet = [
    'bekliyor' => ['bg-warning text-dark', 'Bekliyor'],
    'odendi'   => ['bg-success', 'Ödendi'],
    'iptal'    => ['bg-secondary', 'İptal'],
];
if (!function_exists('so_sayi')) {
    function so_sayi($n) { return rtrim(rtrim(number_format((float)$n, 2, ',', '.'), '0'), ','); }
}
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>
<?php if ($senkron['eklenen'] > 0 || $senkron['iptal'] > 0): ?>
    <div class="alert alert-info py-2 small"><i class="fas fa-sync"></i> Senkronizasyon: <?= $senkron['eklenen'] ?> yeni hak ediş, <?= $senkron['iptal'] ?> iptal.</div>
<?php endif; ?>
<?php if ($senkron['yetim_odenmis'] > 0): ?>
    <div class="alert alert-warning py-2 small"><i class="fas fa-triangle-exclamation"></i> <strong><?= $senkron['yetim_odenmis'] ?></strong> ödenmiş hak edişin kaynak tahsilatı sonradan değişti/silindi — manuel kontrol gerekebilir.</div>
<?php endif; ?>

<h4 class="mb-3"><i class="fas fa-chart-line text-primary"></i> Plasiyer Prim Raporu</h4>

<div class="card mb-3"><div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
        <input type="hidden" name="page" value="plasiyer_rapor">
        <div class="col-md-3">
            <label class="form-label small fw-bold">Plasiyer</label>
            <select name="plasiyer_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="0">— Seçin —</option>
                <?php foreach ($plasiyerler as $p): ?>
                    <option value="<?= $p['id'] ?>" <?= $plasiyerId == $p['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['ad']) ?> (%<?= number_format($p['prim_orani'], 2, ',', '.') ?>)<?= $p['is_active'] ? '' : ' — pasif' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Başlangıç</label>
            <input type="date" name="bas" class="form-control form-control-sm" value="<?= htmlspecialchars($bas) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small">Bitiş</label>
            <input type="date" name="bit" class="form-control form-control-sm" value="<?= htmlspecialchars($bit) ?>">
        </div>
        <div class="col-md-3">
            <button class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Uygula</button>
            <?php if ($secili): ?>
                <a href="<?= url('plasiyer_rapor', ['plasiyer_id'=>$plasiyerId, 'bas'=>date('Y-m-01'), 'bit'=>date('Y-m-d')]) ?>" class="btn btn-outline-secondary btn-sm">Bu Ay</a>
            <?php endif; ?>
        </div>
    </form>
</div></div>

<?php if (!$secili): ?>
    <div class="alert alert-secondary"><i class="fas fa-arrow-up"></i> Rapor için bir plasiyer seçin.</div>
<?php else: ?>

<!-- Özet kartlar -->
<div class="row g-2 mb-3">
    <div class="col-md-2 col-6"><div class="card text-bg-primary"><div class="card-body py-2">
        <div class="small">Dönem Satışı</div><div class="h6 mb-0"><?= formatMoney($ozet['satis']) ?> ₺</div>
    </div></div></div>
    <div class="col-md-2 col-6"><div class="card text-bg-info"><div class="card-body py-2">
        <div class="small">Tahsilat</div><div class="h6 mb-0"><?= formatMoney($ozet['tahsilat']) ?> ₺</div>
    </div></div></div>
    <div class="col-md-2 col-6"><div class="card text-bg-dark"><div class="card-body py-2">
        <div class="small">Hak Ediş (dönem)</div><div class="h6 mb-0"><?= formatMoney($ozet['hakedis']) ?> ₺</div>
    </div></div></div>
    <div class="col-md-2 col-6"><div class="card text-bg-success"><div class="card-body py-2">
        <div class="small">Ödenen (dönem)</div><div class="h6 mb-0"><?= formatMoney($ozet['odenen']) ?> ₺</div>
    </div></div></div>
    <div class="col-md-2 col-6"><div class="card <?= $ozet['toplam_bekleyen'] > 0 ? 'text-bg-warning' : 'text-bg-secondary' ?>"><div class="card-body py-2">
        <div class="small <?= $ozet['toplam_bekleyen'] > 0 ? 'text-dark' : '' ?>">Ödenmemiş (toplam)</div>
        <div class="h6 mb-0 <?= $ozet['toplam_bekleyen'] > 0 ? 'text-dark' : '' ?>"><?= formatMoney($ozet['toplam_bekleyen']) ?> ₺</div>
    </div></div></div>
    <div class="col-md-2 col-6"><div class="card text-bg-light border"><div class="card-body py-2">
        <div class="small text-muted">Faturalı Müşteri</div><div class="h6 mb-0"><?= (int)$ozet['musteri_sayisi'] ?></div>
    </div></div></div>
</div>

<div class="mb-3">
    <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#primOdeModal" <?= ($ozet['toplam_bekleyen'] <= 0 || !$primKasalari) ? 'disabled' : '' ?>>
        <i class="fas fa-money-bill-transfer"></i> Prim Öde / Transfer Et
    </button>
    <a href="<?= url('plasiyer_odemeleri', ['plasiyer_id' => $plasiyerId]) ?>" class="btn btn-outline-secondary"><i class="fas fa-receipt"></i> Ödeme Geçmişi</a>
</div>

<!-- Müşteri bazlı -->
<div class="card mb-3">
    <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-users"></i> Müşteri Bazlı — hangi müşteriden ne kazanıyor</h6></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-dark"><tr>
                <th>Kod</th><th>Müşteri</th>
                <th class="text-end">Dönem Satışı</th><th class="text-end">Dönem Tahsilat</th>
                <th class="text-end">Kazanılan Prim</th><th class="text-end">Son Alış</th>
            </tr></thead>
            <tbody>
            <?php if (!$musteriler): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">Bu plasiyere atanmış faturalı müşteri yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($musteriler as $m): ?>
                <tr class="<?= $m['ihmal'] ? 'table-warning' : '' ?>">
                    <td><strong><?= htmlspecialchars($m['kod']) ?></strong></td>
                    <td>
                        <a href="<?= url('cari_karti', ['id' => $m['id']]) ?>"><?= htmlspecialchars($m['ad']) ?></a>
                        <?php if ($m['ihmal']): ?><span class="badge bg-danger ms-1" title="Uzun süredir alışveriş yok — ilgi göster">İLGİ BEKLİYOR</span><?php endif; ?>
                    </td>
                    <td class="text-end"><?= formatMoney($m['satis']) ?> ₺</td>
                    <td class="text-end"><?= formatMoney($m['tahsilat']) ?> ₺</td>
                    <td class="text-end fw-bold <?= $m['prim'] > 0 ? 'text-success' : 'text-muted' ?>"><?= formatMoney($m['prim']) ?> ₺</td>
                    <td class="text-end">
                        <?php if ($m['son_alis']): ?>
                            <small><?= date('d.m.Y', strtotime($m['son_alis'])) ?> <span class="<?= $m['gun_gecti'] > 45 ? 'text-danger fw-bold' : 'text-muted' ?>">(<?= $m['gun_gecti'] ?> gün)</span></small>
                        <?php else: ?>
                            <span class="badge bg-dark">Hiç</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-light small text-muted py-1"><i class="fas fa-lightbulb"></i> Sarı satırlar = 45 günden uzun süredir alış yapmamış veya hiç alışı olmayan müşteriler.</div>
</div>

<!-- Hak ediş dökümü -->
<div class="card mb-3">
    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
        <h6 class="mb-0"><i class="fas fa-list-ol"></i> Hak Ediş Dökümü</h6>
        <div class="btn-group btn-group-sm">
            <?php foreach (['' => 'Tümü', 'bekliyor' => 'Bekleyen', 'odendi' => 'Ödenen', 'iptal' => 'İptal'] as $dk => $dl): ?>
                <a href="<?= url('plasiyer_rapor', ['plasiyer_id'=>$plasiyerId,'bas'=>$bas,'bit'=>$bit,'durum'=>$dk ?: null]) ?>"
                   class="btn <?= $dokumDurum === $dk ? 'btn-dark' : 'btn-outline-dark' ?>"><?= $dl ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="table-dark"><tr>
                <th>Tahsilat Tarihi</th><th>Müşteri</th>
                <th class="text-end">Tahsilat Tutarı</th><th class="text-end">Oran</th><th class="text-end">Prim</th>
                <th class="text-center">Durum</th><th>Ödeme Tarihi</th>
            </tr></thead>
            <tbody>
            <?php if (!$dokum): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php $topPrim = 0; foreach ($dokum as $d): if ($d['durum'] !== 'iptal') $topPrim += $d['prim_tutar']; ?>
                <tr class="<?= $d['durum'] === 'iptal' ? 'text-muted' : '' ?>">
                    <td><?= date('d.m.Y', strtotime($d['tahsilat_tarih'])) ?></td>
                    <td><small><?= htmlspecialchars($d['cari_kod'] . ' - ' . $d['cari_ad']) ?></small></td>
                    <td class="text-end"><?= formatMoney($d['tahsilat_tutar']) ?> ₺</td>
                    <td class="text-end">%<?= number_format($d['prim_orani'], 2, ',', '.') ?></td>
                    <td class="text-end fw-bold"><?= formatMoney($d['prim_tutar']) ?> ₺</td>
                    <td class="text-center"><?php [$c, $t] = $hakedisDurumRozet[$d['durum']] ?? ['bg-light', $d['durum']]; ?><span class="badge <?= $c ?>"><?= $t ?></span></td>
                    <td><small><?= $d['odeme_tarihi'] ? date('d.m.Y', strtotime($d['odeme_tarihi'])) : '-' ?></small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($dokum): ?>
            <tfoot class="table-light"><tr><th colspan="4" class="text-end">Toplam (iptal hariç):</th><th class="text-end"><?= formatMoney($topPrim) ?> ₺</th><th colspan="2"></th></tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<!-- Prim Öde Modal -->
<div class="modal fade" id="primOdeModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="prim_ode">
      <input type="hidden" name="plasiyer_id" value="<?= $plasiyerId ?>">
      <div class="modal-header bg-success text-white">
        <h5 class="modal-title"><i class="fas fa-money-bill-transfer"></i> Prim Öde — <?= htmlspecialchars($secili['ad']) ?></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted">Seçilen tarihe kadar (<strong>dahil</strong>) olan tüm <strong>bekleyen</strong> hak edişler ödendi olarak işaretlenir; seçilen kasadan <strong>gider çıkışı</strong> yazılır (kasa bakiyesi düşer).</p>
        <div class="row g-2">
          <div class="col-6">
            <label class="form-label small fw-bold">Dönem Sonu (bu tarihe kadar)</label>
            <input type="date" name="bitis_tarih" class="form-control" value="<?= htmlspecialchars(date('Y-m-d')) ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label small">Ödeme Tarihi</label>
            <input type="date" name="odeme_tarihi" class="form-control" value="<?= htmlspecialchars(date('Y-m-d')) ?>" required>
          </div>
          <div class="col-12">
            <label class="form-label small fw-bold">Kasa * <small class="text-muted">(Nakit veya Banka)</small></label>
            <select name="kasa_id" class="form-select" required>
              <option value="">— Kasa seçin —</option>
              <?php foreach ($primKasalari as $k): ?>
                <option value="<?= $k['id'] ?>"><?= htmlspecialchars($k['kod'] . ' - ' . $k['ad']) ?> (<?= $k['tip'] === 'banka' ? 'Banka' : 'Nakit' ?> — <?= formatMoney($k['bakiye']) ?> ₺)</option>
              <?php endforeach; ?>
            </select>
            <?php if (!$primKasalari): ?><small class="text-danger">Aktif nakit/banka kasa yok. Önce <a href="<?= url('kasalar') ?>">kasa tanımlayın</a>.</small><?php endif; ?>
          </div>
          <div class="col-12">
            <label class="form-label small">Açıklama</label>
            <input type="text" name="aciklama" class="form-control" maxlength="500" placeholder="Örn: Ağustos 2. yarı primi">
          </div>
        </div>
        <div class="alert alert-warning small mt-2 mb-0">Şu an toplam bekleyen: <strong><?= formatMoney($ozet['toplam_bekleyen']) ?> ₺</strong>. Bu tutar seçilen kasadan düşülür.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
        <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Öde ve Transfer Et</button>
      </div>
    </form>
  </div>
</div>

<?php endif; ?>
