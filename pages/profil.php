<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

$stmt = $db->prepare("SELECT * FROM `users` WHERE `id`=?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = clean(trim($_POST['full_name'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $telefon = clean(trim($_POST['telefon'] ?? ''));

    if (!$full_name) {
        $hata = 'Ad Soyad zorunludur!';
    } elseif ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta girin!';
    } else {
        $db->prepare("UPDATE `users` SET `full_name`=?, `email`=?, `telefon`=? WHERE `id`=?")
            ->execute([$full_name, $email, $telefon, $_SESSION['user_id']]);

        $_SESSION['full_name'] = $full_name;
        $_SESSION['email'] = $email;

        logActivity('profil_guncelle', 'Profil güncellendi');
        $mesaj = 'Profiliniz güncellendi!';
        setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
        redirectTo('profil');

        $stmt = $db->prepare("SELECT * FROM `users` WHERE `id`=?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="row">
    <div class="col-md-4 mb-4">
        <div class="card text-center">
            <div class="card-body">
                <div style="width:100px;height:100px;border-radius:50%;background:linear-gradient(135deg,#1e3a5f,#2c5f8a);color:white;display:inline-flex;align-items:center;justify-content:center;font-size:40px;font-weight:bold;margin-bottom:15px;">
                    <?= strtoupper(substr($user['full_name'], 0, 1)) ?>
                </div>
                <h4><?= htmlspecialchars($user['full_name']) ?></h4>
                <p class="text-muted">@<?= htmlspecialchars($user['username']) ?></p>
                <span class="badge bg-<?= $user['role'] === 'admin' ? 'danger' : 'info' ?>">
                    <?= $user['role'] === 'admin' ? '👑 Yönetici' : '👤 Kullanıcı' ?>
                </span>
                <hr>
                <div class="text-start small">
                    <p><i class="fas fa-calendar me-2"></i> Kayıt: <?= date('d.m.Y', strtotime($user['created_at'])) ?></p>
                    <p><i class="fas fa-clock me-2"></i> Son Giriş: <?= $user['last_login'] ? date('d.m.Y H:i', strtotime($user['last_login'])) : '-' ?></p>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-white"><h5 class="mb-0"><i class="fas fa-user-edit"></i> Profil Bilgilerim</h5></div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Kullanıcı Adı</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($user['username']) ?>" disabled>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Ad Soyad *</label>
                            <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($user['full_name']) ?>" required maxlength="100">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">E-posta</label>
                            <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($user['email'] ?? '') ?>" maxlength="100">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Telefon</label>
                            <input type="text" name="telefon" class="form-control" value="<?= htmlspecialchars($user['telefon'] ?? '') ?>" maxlength="30">
                        </div>
                    </div>
                    <hr>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Kaydet</button>
                    <a href="<?= url('sifre_degistir') ?>" class="btn btn-outline-warning"><i class="fas fa-key"></i> Şifre Değiştir</a>
                </form>
            </div>
        </div>
    </div>
</div>