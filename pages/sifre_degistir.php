<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mevcut = $_POST['mevcut_sifre'] ?? '';
    $yeni = $_POST['yeni_sifre'] ?? '';
    $tekrar = $_POST['yeni_sifre_tekrar'] ?? '';

    if (!$mevcut || !$yeni || !$tekrar) {
        $hata = 'Tüm alanları doldurun!';
    } elseif ($yeni !== $tekrar) {
        $hata = 'Yeni şifreler eşleşmiyor!';
    } elseif (strlen($yeni) < 6) {
        $hata = 'Yeni şifre en az 6 karakter olmalıdır!';
    } elseif (strlen($yeni) > 100) {
        $hata = 'Şifre çok uzun!';
    } elseif ($mevcut === $yeni) {
        $hata = 'Yeni şifre mevcut şifreyle aynı olamaz!';
    } else {
        $stmt = $db->prepare("SELECT `password` FROM `users` WHERE `id`=?");
        $stmt->execute([$_SESSION['user_id']]);
        $hash = $stmt->fetchColumn();

        if (!password_verify($mevcut, $hash)) {
            $hata = 'Mevcut şifreniz yanlış!';
            logActivity('sifre_degistir_basarisiz', 'Mevcut şifre yanlış girildi');
        } else {
            $yeniHash = password_hash($yeni, PASSWORD_DEFAULT);
            $db->prepare("UPDATE `users` SET `password`=? WHERE `id`=?")->execute([$yeniHash, $_SESSION['user_id']]);
            logActivity('sifre_degistir', 'Şifre değiştirildi');
            $mesaj = 'Şifreniz başarıyla değiştirildi!';
            setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
            redirectTo('profil');
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="row justify-content-center">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-white"><h5 class="mb-0"><i class="fas fa-key"></i> Şifre Değiştir</h5></div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Mevcut Şifre *</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-lock"></i></span>
                            <input type="password" name="mevcut_sifre" class="form-control" required maxlength="100">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Yeni Şifre *</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-key"></i></span>
                            <input type="password" name="yeni_sifre" id="yeniSifre" class="form-control" minlength="6" maxlength="100" required>
                        </div>
                        <small class="text-muted">En az 6 karakter</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Yeni Şifre (Tekrar) *</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-key"></i></span>
                            <input type="password" name="yeni_sifre_tekrar" id="yeniSifreTekrar" class="form-control" minlength="6" maxlength="100" required>
                        </div>
                        <div id="sifreUyum" class="small mt-1"></div>
                    </div>
                    <hr>
                    <button type="submit" class="btn btn-warning"><i class="fas fa-save"></i> Şifreyi Değiştir</button>
                    <a href="<?= url('profil') ?>" class="btn btn-secondary">İptal</a>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
document.getElementById('yeniSifreTekrar').addEventListener('input', function() {
    var y = document.getElementById('yeniSifre').value;
    var t = this.value;
    var u = document.getElementById('sifreUyum');
    if (!t.length) u.innerHTML = '';
    else if (y === t) u.innerHTML = '<span class="text-success"><i class="fas fa-check-circle"></i> Eşleşiyor</span>';
    else u.innerHTML = '<span class="text-danger"><i class="fas fa-times-circle"></i> Eşleşmiyor</span>';
});
</script>