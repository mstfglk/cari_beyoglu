<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'includes/config.php';

$mesaj = '';
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF kontrolü
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!verifyCSRFToken($csrfToken)) {
        $hata = 'Güvenlik doğrulaması başarısız.';
    } else {
        $email = trim($_POST['email'] ?? '');

        // Rate limiting
        $attempts = checkLoginAttempts('reset_' . $email);
        if ($attempts >= 3) {
            $hata = 'Çok fazla deneme! 15 dakika sonra tekrar deneyin.';
        } elseif (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $hata = 'Geçerli bir e-posta adresi girin!';
        } else {
            recordLoginAttempt('reset_' . $email);
            
            $db = getDB();
            $stmt = $db->prepare("SELECT * FROM `users` WHERE `email` = ? AND `is_active` = 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user) {
                $yeniSifre = generatePassword(12);
                $yeniSifreHash = password_hash($yeniSifre, PASSWORD_DEFAULT);

                $db->prepare("UPDATE `users` SET `password` = ? WHERE `id` = ?")->execute([$yeniSifreHash, $user['id']]);

                $token = bin2hex(random_bytes(32));
                $db->prepare("INSERT INTO `password_resets` (`user_id`,`token`,`new_password`) VALUES (?,?,?)")
                    ->execute([$user['id'], $token, '***gizli***']);

                $mailBody = "
                    <h3>Şifre Sıfırlama</h3>
                    <p>Merhaba <strong>" . htmlspecialchars($user['full_name']) . "</strong>,</p>
                    <p>Şifreniz sıfırlanmıştır. Yeni giriş bilgileriniz:</p>
                    <div style='background:#f8f9fa; padding:15px; border-radius:8px; margin:15px 0;'>
                        <p><strong>Kullanıcı Adı:</strong> " . htmlspecialchars($user['username']) . "</p>
                        <p><strong>Yeni Şifre:</strong> <code style='font-size:18px;'>{$yeniSifre}</code></p>
                    </div>
                    <p>Giriş yaptıktan sonra şifrenizi değiştirmenizi öneririz.</p>
                ";

                sendMail($user['email'], SITE_NAME . ' - Şifre Sıfırlama', $mailBody);
                logActivity('password_reset', "E-posta: $email, Kullanıcı: {$user['username']}");

                header('Location: login.php?reset=ok');
                exit;
            } else {
                // Güvenlik: Kullanıcı var/yok bilgisi verme
                // Aynı mesajı göster
                header('Location: login.php?reset=ok');
                exit;
            }
        }
    }
}

$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Şifremi Unuttum - <?= SITE_NAME ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #1e3a5f, #2c5f8a);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .reset-card {
            background: white;
            border-radius: 15px;
            padding: 40px;
            width: 100%;
            max-width: 420px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
        }
    </style>
</head>
<body>
    <div class="reset-card">
        <div class="text-center mb-4">
            <i class="fas fa-key fa-3x text-warning"></i>
            <h3 class="mt-3">Şifremi Unuttum</h3>
            <p class="text-muted">Kayıtlı e-posta adresinizi girin</p>
        </div>

        <?php if ($hata): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <div class="mb-3">
                <label class="form-label">E-posta Adresiniz</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-envelope"></i></span>
                    <input type="email" name="email" class="form-control" placeholder="ornek@sirket.com" required autofocus>
                </div>
            </div>
            <button type="submit" class="btn btn-warning w-100 py-2">
                <i class="fas fa-paper-plane"></i> Şifremi Gönder
            </button>
        </form>

        <div class="text-center mt-3">
            <a href="login.php" class="text-decoration-none"><i class="fas fa-arrow-left"></i> Giriş sayfasına dön</a>
        </div>

        <div class="alert alert-info mt-3 small">
            <i class="fas fa-info-circle"></i> 
            XAMPP'ta mail çalışmayabilir. Şifre <code>cari/mail_logs/</code> klasöründe görülebilir.
        </div>
    </div>
</body>
</html>