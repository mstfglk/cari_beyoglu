<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    session_start();
}
require_once 'includes/config.php';

// Zaten giriş yapmışsa yönlendir
if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error = '';
$maxAttempts = 5;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF kontrolü
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!verifyCSRFToken($csrfToken)) {
        $error = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (!$username || !$password) {
            $error = 'Tüm alanları doldurun!';
        } else {
            // Rate limiting kontrolü
            $attempts = checkLoginAttempts($username);
            
            if ($attempts >= $maxAttempts) {
                $error = 'Çok fazla hatalı deneme! 15 dakika sonra tekrar deneyin.';
                logActivity('login_blocked', "Kullanıcı: $username, IP: " . ($_SERVER['REMOTE_ADDR'] ?? ''));
            } else {
                $db = getDB();
                $stmt = $db->prepare("SELECT * FROM `users` WHERE `username` = ? AND `is_active` = 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch();

                if ($user && password_verify($password, $user['password'])) {
                    // Başarılı giriş
                    session_regenerate_id(true); // Session fixation koruması
                    
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['email'] = $user['email'];
                    $_SESSION['login_time'] = time();
                    $_SESSION['last_regeneration'] = time();
                    
                    // Login denemelerini sıfırla
                    $_SESSION['login_attempts'] = [];

                    // Son giriş güncelle
                    $db->prepare("UPDATE `users` SET `last_login` = NOW() WHERE `id` = ?")->execute([$user['id']]);
                    
                    logActivity('login_success', "Kullanıcı: {$user['username']}");

                    header('Location: index.php');
                    exit;
                } else {
                    recordLoginAttempt($username);
                    $kalan = $maxAttempts - $attempts - 1;
                    $error = 'Kullanıcı adı veya şifre hatalı!';
                    if ($kalan > 0 && $kalan <= 3) {
                        $error .= " (Kalan deneme: $kalan)";
                    }
                    logActivity('login_failed', "Kullanıcı: $username, IP: " . ($_SERVER['REMOTE_ADDR'] ?? ''));
                }
            }
        }
    }
}

// Yeni CSRF token
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Giriş - <?= SITE_NAME ?></title>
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
        .login-card {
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
    <div class="login-card">
        <div class="text-center mb-4">
            <i class="fas fa-calculator fa-3x text-primary"></i>
            <h3 class="mt-3"><?= SITE_NAME ?></h3>
            <p class="text-muted">Giriş yapın</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if (isset($_GET['reset']) && $_GET['reset'] === 'ok'): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> Şifreniz e-posta adresinize gönderildi!</div>
        <?php endif; ?>

        <?php if (isset($_GET['sifre']) && $_GET['sifre'] === 'degisti'): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> Şifreniz değiştirildi. Yeni şifrenizle giriş yapın.</div>
        <?php endif; ?>

        <?php if (isset($_GET['logout'])): ?>
            <div class="alert alert-info"><i class="fas fa-info-circle"></i> Güvenli çıkış yapıldı.</div>
        <?php endif; ?>

        <form method="POST" autocomplete="off">
            <?= csrfField() ?>
            <div class="mb-3">
                <label class="form-label">Kullanıcı Adı</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-user"></i></span>
                    <input type="text" name="username" class="form-control" placeholder="Kullanıcı adınız" required autofocus>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Şifre</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-lock"></i></span>
                    <input type="password" name="password" class="form-control" placeholder="Şifreniz" required>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2">
                <i class="fas fa-sign-in-alt"></i> Giriş Yap
            </button>
        </form>

        <div class="text-center mt-3">
            <a href="sifremi_unuttum.php" class="text-decoration-none">
                <i class="fas fa-key"></i> Şifremi Unuttum
            </a>
        </div>
    </div>
</body>
</html>