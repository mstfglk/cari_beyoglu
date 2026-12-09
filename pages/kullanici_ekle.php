<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

requireAdmin();
checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = clean(trim($_POST['username'] ?? ''));
    $full_name = clean(trim($_POST['full_name'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $telefon = clean(trim($_POST['telefon'] ?? ''));
    $role = clean($_POST['role'] ?? 'user');
    $password = trim($_POST['password'] ?? '');
    $auto_password = isset($_POST['auto_password']);
    $send_mail = isset($_POST['send_mail']);

    if (!$username || !$full_name) {
        $hata = 'Kullanıcı adı ve Ad Soyad zorunludur!';
    } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        $hata = 'Kullanıcı adı sadece harf, rakam ve alt çizgi içerebilir!';
    } elseif (strlen($username) < 3 || strlen($username) > 50) {
        $hata = 'Kullanıcı adı 3-50 karakter arasında olmalıdır!';
    } elseif ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta adresi girin!';
    } elseif (!in_array($role, ['user', 'admin'])) {
        $hata = 'Geçersiz yetki seçimi!';
    } elseif (!$auto_password && $password && strlen($password) < 6) {
        $hata = 'Şifre en az 6 karakter olmalıdır!';
    } else {
        $check = $db->prepare("SELECT COUNT(*) FROM `users` WHERE `username`=?");
        $check->execute([$username]);
        if ($check->fetchColumn() > 0) {
            $hata = 'Bu kullanıcı adı zaten kullanılıyor!';
        } else {
            if ($auto_password || !$password) {
                $password = generatePassword(12);
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $db->prepare("INSERT INTO `users` (`username`,`password`,`full_name`,`email`,`telefon`,`role`) VALUES (?,?,?,?,?,?)");
            $stmt->execute([$username, $hash, $full_name, $email, $telefon, $role]);

            if ($send_mail && $email) {
                $roleName = $role === 'admin' ? 'Yönetici' : 'Kullanıcı';
                $mailBody = "
                    <h3>Hesabınız Oluşturuldu</h3>
                    <p>Merhaba <strong>" . htmlspecialchars($full_name) . "</strong>,</p>
                    <div style='background:#f8f9fa; padding:15px; border-radius:8px;'>
                        <p><strong>Kullanıcı Adı:</strong> " . htmlspecialchars($username) . "</p>
                        <p><strong>Şifre:</strong> <code>{$password}</code></p>
                        <p><strong>Yetki:</strong> {$roleName}</p>
                    </div>
                ";
                sendMail($email, SITE_NAME . ' - Hesabınız Oluşturuldu', $mailBody);
            }

            logActivity('kullanici_ekle', "Kullanıcı eklendi: $username ($role)");
            $mesaj = "Kullanıcı oluşturuldu!<br><strong>Kullanıcı Adı:</strong> " . htmlspecialchars($username) . "<br><strong>Şifre:</strong> <code>$password</code>";
            setFlash('success', $mesaj);
            redirectTo('kullanicilar');
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Kullanıcı Adı *</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fas fa-user"></i></span>
                        <input type="text" name="username" class="form-control" required pattern="[a-zA-Z0-9_]+" minlength="3" maxlength="50" title="Sadece harf, rakam ve alt çizgi">
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Ad Soyad *</label>
                    <input type="text" name="full_name" class="form-control" required maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Yetki</label>
                    <select name="role" class="form-select">
                        <option value="user">👤 Kullanıcı</option>
                        <option value="admin">👑 Yönetici</option>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">E-posta</label>
                    <input type="email" name="email" class="form-control" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Telefon</label>
                    <input type="text" name="telefon" class="form-control" maxlength="30">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Şifre</label>
                    <input type="text" name="password" id="passwordField" class="form-control" minlength="6" maxlength="50">
                    <div class="form-check mt-1">
                        <input type="checkbox" name="auto_password" id="autoPass" class="form-check-input" checked onchange="togglePasswordField()">
                        <label class="form-check-label small" for="autoPass">Otomatik şifre oluştur</label>
                    </div>
                </div>
            </div>
            <div class="mb-3">
                <div class="form-check">
                    <input type="checkbox" name="send_mail" id="sendMail" class="form-check-input" checked>
                    <label class="form-check-label" for="sendMail"><i class="fas fa-envelope"></i> Bilgileri e-posta ile gönder</label>
                </div>
            </div>
            <hr>
            <button type="submit" class="btn btn-success"><i class="fas fa-user-plus"></i> Kullanıcı Oluştur</button>
            <a href="<?= url('kullanicilar') ?>" class="btn btn-secondary">İptal</a>
        </form>
    </div>
</div>

<script>
function togglePasswordField() {
    var f = document.getElementById('passwordField');
    f.disabled = document.getElementById('autoPass').checked;
    if (f.disabled) f.value = '';
}
togglePasswordField();
</script>