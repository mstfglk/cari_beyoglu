<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'ekle' || $action === 'duzenle') {
            $kid = safeInt($_POST['id'] ?? 0);
            $min = safeFloat($_POST['min_maliyet'] ?? 0);
            $maxRaw = trim((string)($_POST['max_maliyet'] ?? ''));
            $max = $maxRaw === '' ? null : safeFloat($maxRaw);
            $yuzde = safeFloat($_POST['kar_yuzdesi'] ?? 0);
            $siralama = safeInt($_POST['siralama'] ?? 0);

            if ($min < 0) {
                $hata = 'Minimum maliyet negatif olamaz!';
            } elseif ($max !== null && $max <= $min) {
                $hata = 'Maksimum maliyet, minimumdan büyük olmalı (sınırsız için boş bırakın)!';
            } elseif ($yuzde <= 0) {
                $hata = 'Kâr yüzdesi sıfırdan büyük olmalı!';
            } elseif ($action === 'duzenle' && !$kid) {
                $hata = 'Geçersiz kayıt!';
            } else {
                // Aynı aralıkla çakışan başka aktif kademe var mı? (min <= diğerinin max VE max >= diğerinin min)
                $q = "SELECT `id`,`min_maliyet`,`max_maliyet` FROM `fiyat_kademeleri` WHERE `is_active`=1 AND `id`<>?";
                $chk = $db->prepare($q);
                $chk->execute([$action === 'duzenle' ? $kid : 0]);
                $cakisan = null;
                foreach ($chk->fetchAll() as $r) {
                    $rMin = (float)$r['min_maliyet'];
                    $rMax = $r['max_maliyet'] !== null ? (float)$r['max_maliyet'] : null;
                    $altSinirCakisiyor = ($max === null || $max >= $rMin);
                    $ustSinirCakisiyor = ($rMax === null || $min <= $rMax);
                    if ($altSinirCakisiyor && $ustSinirCakisiyor) { $cakisan = $r; break; }
                }
                if ($cakisan) {
                    $hata = 'Bu aralık, mevcut bir kademeyle çakışıyor (ID #' . $cakisan['id'] . '). Önce onu düzenleyin/pasifleştirin.';
                } elseif ($action === 'ekle') {
                    $db->prepare("INSERT INTO `fiyat_kademeleri` (`min_maliyet`,`max_maliyet`,`kar_yuzdesi`,`siralama`) VALUES (?,?,?,?)")
                       ->execute([$min, $max, $yuzde, $siralama]);
                    logActivity('fiyat_kademe_ekle', "$min - " . ($max ?? '∞') . " → %$yuzde");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Fiyat kademesi eklendi!');
                    redirectTo('fiyat_kademeleri');
                } else {
                    $db->prepare("UPDATE `fiyat_kademeleri` SET `min_maliyet`=?,`max_maliyet`=?,`kar_yuzdesi`=?,`siralama`=? WHERE `id`=?")
                       ->execute([$min, $max, $yuzde, $siralama, $kid]);
                    logActivity('fiyat_kademe_duzenle', "ID=$kid: $min - " . ($max ?? '∞') . " → %$yuzde");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Fiyat kademesi güncellendi!');
                    redirectTo('fiyat_kademeleri');
                }
            }
        } elseif ($action === 'durum') {
            $kid = safeInt($_POST['id'] ?? 0);
            $k = $db->prepare("SELECT `is_active` FROM `fiyat_kademeleri` WHERE `id`=?");
            $k->execute([$kid]);
            $row = $k->fetch();
            if (!$row) {
                $hata = 'Kayıt bulunamadı!';
            } else {
                $yeni = $row['is_active'] ? 0 : 1;
                $db->prepare("UPDATE `fiyat_kademeleri` SET `is_active`=? WHERE `id`=?")->execute([$yeni, $kid]);
                logActivity('fiyat_kademe_durum', "ID=$kid → " . ($yeni ? 'aktif' : 'pasif'));
                setFlash('success', '<i class="fas fa-check-circle"></i> Durum güncellendi!');
                redirectTo('fiyat_kademeleri');
            }
        } elseif ($action === 'sil') {
            $kid = safeInt($_POST['id'] ?? 0);
            $db->prepare("DELETE FROM `fiyat_kademeleri` WHERE `id`=?")->execute([$kid]);
            logActivity('fiyat_kademe_sil', "ID=$kid silindi");
            setFlash('success', '<i class="fas fa-check-circle"></i> Fiyat kademesi silindi.');
            redirectTo('fiyat_kademeleri');
        }
    }
}

$kademeler = $db->query("SELECT * FROM `fiyat_kademeleri` ORDER BY `min_maliyet` ASC")->fetchAll();

$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenleKademe = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `fiyat_kademeleri` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenleKademe = $s->fetch();
}
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="row">
    <div class="col-md-4">
        <div class="card">
            <div class="card-header bg-<?= $duzenleKademe ? 'warning' : 'success' ?> text-<?= $duzenleKademe ? 'dark' : 'white' ?>">
                <h6 class="mb-0">
                    <i class="fas fa-<?= $duzenleKademe ? 'edit' : 'plus' ?>"></i>
                    <?= $duzenleKademe ? 'Kademe Düzenle' : 'Yeni Fiyat Kademesi' ?>
                </h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $duzenleKademe ? 'duzenle' : 'ekle' ?>">
                    <?php if ($duzenleKademe): ?>
                        <input type="hidden" name="id" value="<?= $duzenleKademe['id'] ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Min. Maliyet (₺) *</label>
                        <input type="number" name="min_maliyet" class="form-control" step="0.01" min="0" value="<?= htmlspecialchars((string)($duzenleKademe['min_maliyet'] ?? '0')) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Maks. Maliyet (₺)</label>
                        <input type="number" name="max_maliyet" class="form-control" step="0.01" min="0" value="<?= htmlspecialchars($duzenleKademe && $duzenleKademe['max_maliyet'] !== null ? (string)$duzenleKademe['max_maliyet'] : '') ?>" placeholder="Boş = sınırsız">
                        <small class="text-muted">Üst sınır yoksa boş bırakın (örn. son kademe).</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Kâr Yüzdesi (%) *</label>
                        <input type="number" name="kar_yuzdesi" class="form-control" step="0.01" min="0.01" value="<?= htmlspecialchars((string)($duzenleKademe['kar_yuzdesi'] ?? '')) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Sıralama</label>
                        <input type="number" name="siralama" class="form-control" value="<?= (int)($duzenleKademe['siralama'] ?? 10) ?>" min="0" max="9999">
                    </div>

                    <button type="submit" class="btn btn-<?= $duzenleKademe ? 'warning' : 'success' ?> w-100">
                        <i class="fas fa-save"></i>
                        <?= $duzenleKademe ? 'Güncelle' : 'Kademe Ekle' ?>
                    </button>
                    <?php if ($duzenleKademe): ?>
                        <a href="<?= url('fiyat_kademeleri') ?>" class="btn btn-secondary w-100 mt-2">İptal</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <div class="alert alert-info mt-3 small mb-0">
            <i class="fas fa-info-circle"></i>
            Örnek: 0–100₺ → %40, 100–500₺ → %30, 500₺+ → %20. Bu kademeler alış faturası onay ekranında
            <strong>sadece öneri</strong> olarak gösterilir — var olan ürünlerin satış fiyatını otomatik değiştirmez.
            Kuralı sonradan değiştirmek geçmiş kayıtları etkilemez, yalnızca bundan sonraki önerileri değiştirir.
        </div>
    </div>

    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-white">
                <h6 class="mb-0">
                    <i class="fas fa-layer-group"></i>
                    Fiyat Kademeleri <span class="badge bg-secondary"><?= count($kademeler) ?></span>
                </h6>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th>Maliyet Aralığı</th>
                                <th class="text-center">Kâr %</th>
                                <th class="text-center">Durum</th>
                                <th class="text-center">İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($kademeler as $k): ?>
                            <tr class="<?= $duzenleId == $k['id'] ? 'table-warning' : '' ?>">
                                <td>
                                    <?= formatMoney($k['min_maliyet']) ?> ₺ — <?= $k['max_maliyet'] !== null ? formatMoney($k['max_maliyet']) . ' ₺' : 'sınırsız' ?>
                                </td>
                                <td class="text-center"><span class="badge bg-primary">%<?= rtrim(rtrim(number_format($k['kar_yuzdesi'], 2, ',', '.'), '0'), ',') ?></span></td>
                                <td class="text-center">
                                    <?php if ($k['is_active']): ?>
                                        <span class="badge bg-success">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Pasif</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center text-nowrap">
                                    <a href="<?= url('fiyat_kademeleri', ['duzenle' => $k['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <button type="button" class="btn btn-sm btn-<?= $k['is_active'] ? 'outline-secondary' : 'outline-success' ?>"
                                        title="<?= $k['is_active'] ? 'Pasife al' : 'Aktifleştir' ?>"
                                        onclick="kademeDurum(<?= $k['id'] ?>)">
                                        <i class="fas fa-<?= $k['is_active'] ? 'eye-slash' : 'eye' ?>"></i>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-danger" title="Sil" onclick="kademeSil(<?= $k['id'] ?>)">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$kademeler): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">Henüz fiyat kademesi yok</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<form method="POST" id="durumForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="durum">
    <input type="hidden" name="id" id="durumId">
</form>
<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="id" id="silId">
</form>

<script>
function kademeDurum(id) {
    document.getElementById('durumId').value = id;
    document.getElementById('durumForm').submit();
}
function kademeSil(id) {
    if (confirm('Bu fiyat kademesi silinecek. Emin misiniz?')) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}
</script>
