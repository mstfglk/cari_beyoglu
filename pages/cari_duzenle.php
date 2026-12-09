<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';
$id = safeInt($_GET['id'] ?? 0);

if (!$id) {
    echo '<div class="alert alert-danger">Geçersiz cari ID!</div>';
    return;
}

$stmt = $db->prepare("SELECT * FROM `cariler` WHERE `id`=?");
$stmt->execute([$id]);
$cari = $stmt->fetch();

if (!$cari) {
    echo '<div class="alert alert-danger">Cari bulunamadı!</div>';
    return;
}

$plasiyerSecenek = isAdmin() ? plasiyerSecenekleri($db) : [];
// Atanmış plasiyer pasifse bile listede kalsın (kayıtta silinmesin)
if (isAdmin() && !empty($cari['plasiyer_id']) && !array_filter($plasiyerSecenek, fn($x) => (int)$x['id'] === (int)$cari['plasiyer_id'])) {
    $ps = $db->prepare("SELECT `id`,`ad`,`prim_orani` FROM `plasiyerler` WHERE `id` = ?");
    $ps->execute([(int)$cari['plasiyer_id']]);
    if ($row = $ps->fetch(PDO::FETCH_ASSOC)) { $row['ad'] .= ' (pasif)'; $plasiyerSecenek[] = $row; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ad = clean(trim($_POST['ad'] ?? ''));
    $tip = clean($_POST['tip'] ?? 'musteri');
    $vergi_no = clean(trim($_POST['vergi_no'] ?? ''));
    $vergi_dairesi = clean(trim($_POST['vergi_dairesi'] ?? ''));
    $telefon = clean(trim($_POST['telefon'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $adres = clean(trim($_POST['adres'] ?? ''));
    $sehir = clean(trim($_POST['sehir'] ?? ''));
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));
    $borc_limiti = (float)str_replace(',', '.', $_POST['borc_limiti'] ?? '0');
    $vade_gun = max(0, (int)($_POST['vade_gun'] ?? 0));

    if (!$ad) {
        $hata = 'Ad alanı zorunludur!';
    } elseif ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta adresi girin!';
    } else {
        // Yeni sütunlar mevcut mu? (migration koşmamış olabilir)
        $hasYeniSutunlar = false;
        try {
            $cols = $db->query("SHOW COLUMNS FROM `cariler`")->fetchAll(PDO::FETCH_COLUMN);
            $hasYeniSutunlar = in_array('borc_limiti', $cols) && in_array('vade_gun', $cols);
        } catch (Exception $e) {}

        if ($hasYeniSutunlar) {
            $stmt = $db->prepare("UPDATE `cariler` SET `ad`=?,`tip`=?,`vergi_no`=?,`vergi_dairesi`=?,`telefon`=?,`email`=?,`adres`=?,`sehir`=?,`aciklama`=?,`borc_limiti`=?,`vade_gun`=? WHERE `id`=?");
            $stmt->execute([$ad, $tip, $vergi_no, $vergi_dairesi, $telefon, $email, $adres, $sehir, $aciklama, $borc_limiti, $vade_gun, $id]);
        } else {
            $stmt = $db->prepare("UPDATE `cariler` SET `ad`=?,`tip`=?,`vergi_no`=?,`vergi_dairesi`=?,`telefon`=?,`email`=?,`adres`=?,`sehir`=?,`aciklama`=? WHERE `id`=?");
            $stmt->execute([$ad, $tip, $vergi_no, $vergi_dairesi, $telefon, $email, $adres, $sehir, $aciklama, $id]);
        }
        // Plasiyer ataması + faturalı işareti — yalnızca admin değiştirir
        if (isAdmin() && in_array('plasiyer_id', $cols ?? [], true)) {
            $plasiyerId = safeInt($_POST['plasiyer_id'] ?? 0) ?: null;
            $faturali   = !empty($_POST['faturali']) ? 1 : 0;
            $db->prepare("UPDATE `cariler` SET `plasiyer_id` = ?, `faturali` = ? WHERE `id` = ?")
               ->execute([$plasiyerId, $faturali, $id]);
        }

        logActivity('cari_duzenle', "Cari düzenlendi: {$cari['kod']} - $ad");
        setFlash('success', '<i class="fas fa-check-circle"></i> Cari güncellendi!');
        redirectTo('cariler');
    }
}
?>

<?php if ($mesaj): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div>
<?php endif; ?>
<?php if ($hata): ?>
    <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header bg-white">
        <h5><i class="fas fa-edit"></i> <?= htmlspecialchars($cari['kod']) ?> - <?= htmlspecialchars($cari['ad']) ?></h5>
    </div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Cari Kodu</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($cari['kod']) ?>" disabled>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Cari Adı *</label>
                    <input type="text" name="ad" class="form-control" value="<?= htmlspecialchars($cari['ad']) ?>" required maxlength="200">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Tip</label>
                    <select name="tip" class="form-select">
                        <option value="musteri" <?= $cari['tip'] === 'musteri' ? 'selected' : '' ?>>Müşteri</option>
                        <option value="tedarikci" <?= $cari['tip'] === 'tedarikci' ? 'selected' : '' ?>>Tedarikçi</option>
                        <option value="musteri_tedarikci" <?= $cari['tip'] === 'musteri_tedarikci' ? 'selected' : '' ?>>Müşteri/Tedarikçi</option>
                    </select>
                </div>
            </div>
            <?php if (isAdmin()): ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label"><i class="fas fa-user-tie"></i> Plasiyer <small class="text-muted">(yönetici)</small></label>
                    <select name="plasiyer_id" class="form-select">
                        <option value="">— Atanmadı —</option>
                        <?php foreach ($plasiyerSecenek as $pl): ?>
                            <option value="<?= $pl['id'] ?>" <?= ((int)($cari['plasiyer_id'] ?? 0) === (int)$pl['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pl['ad']) ?> (%<?= number_format($pl['prim_orani'], 2, ',', '.') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Fatura Durumu</label>
                    <div class="form-check form-switch mt-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="faturali" name="faturali" value="1" <?= !empty($cari['faturali']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="faturali"><strong>Faturalı müşteri</strong> — plasiyer primi bu müşteriden hesaplanır</label>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vergi No</label>
                    <input type="text" name="vergi_no" class="form-control" value="<?= htmlspecialchars($cari['vergi_no'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vergi Dairesi</label>
                    <input type="text" name="vergi_dairesi" class="form-control" value="<?= htmlspecialchars($cari['vergi_dairesi'] ?? '') ?>" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Telefon</label>
                    <input type="text" name="telefon" class="form-control" value="<?= htmlspecialchars($cari['telefon'] ?? '') ?>" maxlength="30">
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">E-posta</label>
                    <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($cari['email'] ?? '') ?>" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Şehir</label>
                    <input type="text" name="sehir" class="form-control" value="<?= htmlspecialchars($cari['sehir'] ?? '') ?>" maxlength="50">
                </div>
            </div>

            <hr>
            <h6 class="text-muted mb-3"><i class="fas fa-credit-card"></i> Kredi Ayarları</h6>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Borç Limiti (₺)</label>
                    <input type="number" name="borc_limiti" class="form-control" min="0" step="0.01" value="<?= number_format((float)($cari['borc_limiti'] ?? 0), 2, '.', '') ?>">
                    <small class="text-muted">0 = limit yok. Aşıldığında satış fişinde uyarı.</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vade (gün)</label>
                    <input type="number" name="vade_gun" class="form-control" min="0" max="365" value="<?= (int)($cari['vade_gun'] ?? 0) ?>">
                    <small class="text-muted">0 = peşin. Açık hesap satışta otomatik vade hesaplanır.</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Güncel Bakiye</label>
                    <input type="text" class="form-control" value="<?= formatMoney($cari['bakiye'] ?? 0) ?> ₺" readonly>
                    <small class="text-muted">Otomatik hesaplanır, manuel değiştirilemez.</small>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Adres</label>
                <textarea name="adres" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($cari['adres'] ?? '') ?></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($cari['aciklama'] ?? '') ?></textarea>
            </div>
            <button type="submit" class="btn btn-warning"><i class="fas fa-save"></i> Güncelle</button>
            <a href="<?= url('cariler') ?>" class="btn btn-secondary">Geri Dön</a>
        </form>
    </div>
</div>