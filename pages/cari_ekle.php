<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kod = clean(trim($_POST['kod'] ?? ''));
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

    // E-posta doğrulama
    if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta adresi girin!';
    } elseif (!$kod || !$ad) {
        $hata = 'Kod ve Ad alanları zorunludur!';
    } elseif (!preg_match('/^[A-Za-z0-9\-]+$/', $kod)) {
        $hata = 'Cari kodu sadece harf, rakam ve tire içerebilir!';
    } else {
        $check = $db->prepare("SELECT COUNT(*) FROM `cariler` WHERE `kod`=?");
        $check->execute([$kod]);
        if ($check->fetchColumn() > 0) {
            $hata = 'Bu kod zaten kullanılıyor!';
        } else {
            // Yeni sütunlar mevcut mu? (migration koşmamış olabilir)
            $hasYeniSutunlar = false;
            try {
                $cols = $db->query("SHOW COLUMNS FROM `cariler`")->fetchAll(PDO::FETCH_COLUMN);
                $hasYeniSutunlar = in_array('borc_limiti', $cols) && in_array('vade_gun', $cols);
            } catch (Exception $e) {}

            if ($hasYeniSutunlar) {
                $stmt = $db->prepare("INSERT INTO `cariler` (`kod`,`ad`,`tip`,`vergi_no`,`vergi_dairesi`,`telefon`,`email`,`adres`,`sehir`,`aciklama`,`borc_limiti`,`vade_gun`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$kod, $ad, $tip, $vergi_no, $vergi_dairesi, $telefon, $email, $adres, $sehir, $aciklama, $borc_limiti, $vade_gun, $_SESSION['user_id']]);
            } else {
                $stmt = $db->prepare("INSERT INTO `cariler` (`kod`,`ad`,`tip`,`vergi_no`,`vergi_dairesi`,`telefon`,`email`,`adres`,`sehir`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$kod, $ad, $tip, $vergi_no, $vergi_dairesi, $telefon, $email, $adres, $sehir, $aciklama, $_SESSION['user_id']]);
            }
            $yeniCariId = (int)$db->lastInsertId();

            // Plasiyer ataması + faturalı işareti — yalnızca admin belirler
            if (isAdmin() && in_array('plasiyer_id', $cols ?? [], true)) {
                $plasiyerId = safeInt($_POST['plasiyer_id'] ?? 0) ?: null;
                $faturali   = !empty($_POST['faturali']) ? 1 : 0;
                $db->prepare("UPDATE `cariler` SET `plasiyer_id` = ?, `faturali` = ? WHERE `id` = ?")
                   ->execute([$plasiyerId, $faturali, $yeniCariId]);
            }

            logActivity('cari_ekle', "Cari eklendi: $kod - $ad");

            // PRG Pattern: redirect → cariler listesine git
            setFlash('success', '<i class="fas fa-check-circle"></i> Cari <strong>' . htmlspecialchars($ad) . '</strong> başarıyla eklendi!');
            redirectTo('cariler');
        }
    }
}

$plasiyerSecenek = isAdmin() ? plasiyerSecenekleri($db) : [];

$sonKod = $db->query("SELECT `kod` FROM `cariler` ORDER BY `id` DESC LIMIT 1")->fetchColumn();
$yeniKod = 'C001';
if ($sonKod) {
    $num = intval(substr($sonKod, 1)) + 1;
    $yeniKod = 'C' . str_pad($num, 3, '0', STR_PAD_LEFT);
}
?>

<?php if ($mesaj): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div>
<?php endif; ?>
<?php if ($hata): ?>
    <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Cari Kodu *</label>
                    <input type="text" name="kod" class="form-control" value="<?= htmlspecialchars($yeniKod) ?>" required pattern="[A-Za-z0-9\-]+">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Cari Adı *</label>
                    <input type="text" name="ad" class="form-control" required maxlength="200">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Tip</label>
                    <select name="tip" class="form-select">
                        <option value="musteri">Müşteri</option>
                        <option value="tedarikci">Tedarikçi</option>
                        <option value="musteri_tedarikci">Müşteri/Tedarikçi</option>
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
                            <option value="<?= $pl['id'] ?>" <?= (safeInt($_POST['plasiyer_id'] ?? 0) === (int)$pl['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pl['ad']) ?> (%<?= number_format($pl['prim_orani'], 2, ',', '.') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Fatura Durumu</label>
                    <div class="form-check form-switch mt-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="faturali" name="faturali" value="1" <?= !empty($_POST['faturali']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="faturali"><strong>Faturalı müşteri</strong> — plasiyer primi bu müşteriden hesaplanır</label>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vergi No</label>
                    <input type="text" name="vergi_no" class="form-control" maxlength="20">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vergi Dairesi</label>
                    <input type="text" name="vergi_dairesi" class="form-control" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Telefon</label>
                    <input type="text" name="telefon" class="form-control" maxlength="30">
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">E-posta</label>
                    <input type="email" name="email" class="form-control" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Şehir</label>
                    <input type="text" name="sehir" class="form-control" maxlength="50">
                </div>
            </div>

            <hr>
            <h6 class="text-muted mb-3"><i class="fas fa-credit-card"></i> Kredi Ayarları (opsiyonel)</h6>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Borç Limiti (₺)</label>
                    <input type="number" name="borc_limiti" class="form-control" min="0" step="0.01" value="0" placeholder="0.00">
                    <small class="text-muted">0 = limit yok. Aşıldığında satış fişinde uyarı verilir.</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Vade (gün)</label>
                    <input type="number" name="vade_gun" class="form-control" min="0" max="365" value="0" placeholder="0">
                    <small class="text-muted">0 = peşin. 30 = 30 gün vade. Açık hesap satışta otomatik vade tarihi hesaplanır.</small>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Adres</label>
                <textarea name="adres" class="form-control" rows="2" maxlength="500"></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="2" maxlength="500"></textarea>
            </div>
            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= url('cariler') ?>" class="btn btn-secondary">İptal</a>
        </form>
    </div>
</div>