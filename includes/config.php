<?php
// Oturum çerez ayarları session_start'tan ÖNCE
if (session_status() === PHP_SESSION_NONE) {
    // 7 gün = 604800 saniye — PWA "ana ekrana ekle" modunda çıkış yapmaması için
    $sessionLifetime = 604800;

    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.gc_maxlifetime', $sessionLifetime);
    ini_set('session.cookie_lifetime', $sessionLifetime);
    if (!empty($_SERVER['HTTPS'])) {
        ini_set('session.cookie_secure', 1);
    }

    // Cookie parametrelerini uygun şekilde ayarla
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);

    session_start();

    // Session yenileme: her istek session cookie süresini uzat
    if (isset($_SESSION['user_id'])) {
        // Cookie'yi tekrar set et ki her istekle yenilenmiş 7 günlük ömür alsın
        if (isset($_COOKIE[session_name()])) {
            setcookie(session_name(), $_COOKIE[session_name()], [
                'expires'  => time() + $sessionLifetime,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => !empty($_SERVER['HTTPS']),
            ]);
        }
    }
}

// HATA AYIKLAMA — geliştirme ortamında 1 yap, üretimde 0
define('DEBUG_MODE', false);
error_reporting(E_ALL);
ini_set('display_errors', DEBUG_MODE ? 1 : 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../error.log');

// FATAL ERROR HANDLER — production'da boş sayfa yerine kullanıcıya açıklayıcı hata,
// admin'lere stack trace, herkese log dosyasında detay
register_shutdown_function(function() {
    $err = error_get_last();
    if (!$err) return;
    // Sadece fatal/parse/compile hatalarını yakala
    if (!in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;

    // Log dosyasına yaz
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
    $logFile = $logDir . '/fatal_' . date('Y-m-d') . '.log';
    $logLine = '[' . date('Y-m-d H:i:s') . '] ' .
               'URL: ' . ($_SERVER['REQUEST_URI'] ?? '-') . ' | ' .
               'User: ' . ($_SESSION['username'] ?? 'guest') . "\n" .
               'Type: ' . $err['type'] . ' | File: ' . $err['file'] . ':' . $err['line'] . "\n" .
               'Msg: ' . $err['message'] . "\n" .
               str_repeat('-', 80) . "\n";
    @file_put_contents($logFile, $logLine, FILE_APPEND);

    // Buffer'da bir şey varsa temizle (yarım kalmış sayfa karışmasın)
    while (ob_get_level() > 0) ob_end_clean();

    // Kullanıcıya gösterilecek açıklayıcı mesaj
    $isAdmin = !empty($_SESSION['role']) && $_SESSION['role'] === 'admin';
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Sistem Hatası</title>';
    echo '<style>body{font-family:Arial,sans-serif;max-width:800px;margin:40px auto;padding:20px;background:#f4f6f9;color:#333}';
    echo '.box{background:#fff;border-radius:8px;padding:24px;box-shadow:0 2px 8px rgba(0,0,0,0.1);border-left:5px solid #dc3545}';
    echo 'h2{color:#dc3545;margin-top:0}.btn{display:inline-block;padding:8px 16px;background:#007bff;color:#fff;text-decoration:none;border-radius:4px;margin:4px}';
    echo 'pre{background:#f8f9fa;padding:12px;border-radius:4px;font-size:12px;overflow-x:auto}</style></head><body>';
    echo '<div class="box"><h2>⚠️ Sistem Hatası</h2>';
    echo '<p>Bu işlem sırasında beklenmedik bir hata oluştu. Hata kayda alındı, kısa süre içinde düzeltilecek.</p>';
    if ($isAdmin) {
        echo '<details open><summary><strong>🔧 Yönetici Detayları</strong></summary>';
        echo '<pre>' . htmlspecialchars($err['message']) . "\n\n";
        echo 'Dosya: ' . htmlspecialchars($err['file']) . ':' . $err['line'] . "\n";
        echo 'URL: ' . htmlspecialchars($_SERVER['REQUEST_URI'] ?? '-') . "\n";
        echo 'Log: ' . htmlspecialchars($logFile) . '</pre></details>';
    }
    echo '<p><a href="javascript:history.back()" class="btn">← Geri</a> ';
    echo '<a href="/" class="btn" style="background:#28a745">🏠 Ana Sayfa</a></p>';
    echo '</div></body></html>';
});

// Ortama özel ayarlar (veritabanı parolası vb.) includes/config.local.php'de durur.
// Bu dosya git deposuna GİRMEZ; her sunucuda ayrı oluşturulur.
// Örnek: includes/config.local.example.php
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}
defined('DB_HOST') || define('DB_HOST', 'localhost');
defined('DB_NAME') || define('DB_NAME', 'cari_beyoglu');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');

// Site ayarları
define('SITE_NAME', 'Cari & Stok Sistemi');
define('SITE_URL', 'http://localhost/cari');
define('ADMIN_EMAIL', 'admin@sirket.com');

// URL: .htaccess + mod_rewrite aktifse true bırak (temiz URL'ler).
// Apache/rewrite yoksa veya alt klasör sorunu olursa false yap.
define('USE_PRETTY_URL', true);

// İsteğe bağlı: uygulamanın çalıştığı base path. Otomatik tespite güvenmek istemezsen elle yaz.
// Örnek: alt klasörde ise → define('APP_BASE_URL', '/stok_cari');
// define('APP_BASE_URL', '');

// =========================================
// GÜVENLİK FONKSİYONLARI
// =========================================

// CSRF Token oluştur
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// CSRF Token doğrula
function verifyCSRFToken($token) {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

// CSRF Token HTML input
function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . generateCSRFToken() . '">';
}

// POST isteklerinde CSRF kontrolü
function checkCSRF() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!verifyCSRFToken($token)) {
            die('<div class="alert alert-danger" style="margin:50px;">
                <h4>⚠️ Güvenlik Hatası</h4>
                <p>Geçersiz güvenlik tokeni. Lütfen sayfayı yenileyip tekrar deneyin.</p>
                <a href="javascript:history.back()" class="btn btn-primary">Geri Dön</a>
            </div>');
        }
    }
}

// XSS temizleme
function clean($data) {
    if (is_array($data)) {
        return array_map('clean', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

// Güvenli integer
function safeInt($value) {
    return intval($value);
}

// Güvenli float
function safeFloat($value) {
    return floatval(str_replace(',', '.', $value));
}

// Rate limiting (brute force koruması)
function checkLoginAttempts($username) {
    if (!isset($_SESSION['login_attempts'])) {
        $_SESSION['login_attempts'] = [];
    }
    
    $now = time();
    $key = md5($username . $_SERVER['REMOTE_ADDR']);
    
    // Eski denemeleri temizle (15 dakika)
    $_SESSION['login_attempts'] = array_filter(
        $_SESSION['login_attempts'],
        function($time) use ($now) { return ($now - $time) < 900; }
    );
    
    // Son 15 dakikadaki deneme sayısı
    $attempts = 0;
    foreach ($_SESSION['login_attempts'] as $k => $time) {
        if (strpos($k, $key) === 0) $attempts++;
    }
    
    return $attempts;
}

function recordLoginAttempt($username) {
    $key = md5($username . $_SERVER['REMOTE_ADDR']);
    $_SESSION['login_attempts'][$key . '_' . time()] = time();
}

// Güvenli session yönetimi
function secureSession() {
    // Session cookie ayarları
   if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_strict_mode', 1);
    session_start();
    }
    error_reporting(E_ALL);
    ini_set('display_errors', 0); // Üretimde hataları gösterme
    ini_set('log_errors', 1);
    ini_set('error_log', __DIR__ . '/../error.log');

setSecurityHeaders();
    
    // Session fixation koruması - her 30 dakikada yenile
    if (!isset($_SESSION['last_regeneration'])) {
        $_SESSION['last_regeneration'] = time();
    } elseif (time() - $_SESSION['last_regeneration'] > 1800) {
        session_regenerate_id(true);
        $_SESSION['last_regeneration'] = time();
    }
}

// Güvenlik başlıkları
function setSecurityHeaders() {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com;");
}

// Log kaydet
function logActivity($action, $detail = '') {
    $db = getDB();
    try {
        // NOT: `activity_log` tablosu initDB()'de oluşturulur — burada DDL YOK.
        // (CREATE TABLE her çağrıda MySQL'de implicit commit yapıp açık
        //  transaction'ları erken kapatıyordu.)
        $stmt = $db->prepare("INSERT INTO `activity_log` (`user_id`,`username`,`action`,`detail`,`ip_address`,`user_agent`) VALUES (?,?,?,?,?,?)");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $_SESSION['username'] ?? 'misafir',
            $action,
            $detail,
            $_SERVER['REMOTE_ADDR'] ?? '',
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)
        ]);
    } catch (Exception $e) {
        // Log hatası sessizce geç
    }
}
function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $temp = new PDO("mysql:host=" . DB_HOST . ";charset=utf8mb4", DB_USER, DB_PASS);
            $temp->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $temp->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
            $temp = null;

            $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

            initDB($pdo);
        } catch (PDOException $e) {
            die("Veritabanı hatası: " . $e->getMessage());
        }
    }
    return $pdo;
}

function initDB($pdo) {
    // Aktivite log — logActivity() burada oluşturulmasın diye (her çağrıda DDL =
    // MySQL'de implicit commit riski). Bootstrap'ta bir kez oluşturulur.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `activity_log` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT DEFAULT NULL,
        `username` VARCHAR(50) DEFAULT NULL,
        `action` VARCHAR(100) NOT NULL,
        `detail` TEXT DEFAULT NULL,
        `ip_address` VARCHAR(45) DEFAULT NULL,
        `user_agent` VARCHAR(255) DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Kullanıcılar
    $pdo->exec("CREATE TABLE IF NOT EXISTS `users` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `username` VARCHAR(50) NOT NULL UNIQUE,
        `password` VARCHAR(255) NOT NULL,
        `full_name` VARCHAR(100) NOT NULL,
        `email` VARCHAR(100) DEFAULT NULL,
        `telefon` VARCHAR(30) DEFAULT NULL,
        `role` VARCHAR(20) DEFAULT 'user',
        `last_login` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `is_active` TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Şifre sıfırlama token tablosu
    $pdo->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `token` VARCHAR(100) NOT NULL,
        `new_password` VARCHAR(255) NOT NULL,
        `is_used` TINYINT(1) DEFAULT 0,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Cariler
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cariler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kod` VARCHAR(20) NOT NULL UNIQUE,
        `ad` VARCHAR(200) NOT NULL,
        `tip` VARCHAR(30) DEFAULT 'musteri',
        `vergi_no` VARCHAR(20) DEFAULT NULL,
        `vergi_dairesi` VARCHAR(100) DEFAULT NULL,
        `telefon` VARCHAR(30) DEFAULT NULL,
        `email` VARCHAR(100) DEFAULT NULL,
        `adres` TEXT DEFAULT NULL,
        `sehir` VARCHAR(50) DEFAULT NULL,
        `ulke` VARCHAR(50) DEFAULT 'Türkiye',
        `aciklama` TEXT DEFAULT NULL,
        `bakiye` DECIMAL(15,2) DEFAULT 0.00,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `is_active` TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Hareketler
    $pdo->exec("CREATE TABLE IF NOT EXISTS `hareketler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `cari_id` INT NOT NULL,
        `fatura_id` INT DEFAULT NULL,
        `tarih` DATE NOT NULL,
        `belge_no` VARCHAR(50) DEFAULT NULL,
        `belge_tipi` VARCHAR(30) NOT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `borc` DECIMAL(15,2) DEFAULT 0.00,
        `alacak` DECIMAL(15,2) DEFAULT 0.00,
        `bakiye` DECIMAL(15,2) DEFAULT 0.00,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`cari_id`) REFERENCES `cariler`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ===== PLASİYER (SAHA SATIŞ TEMSİLCİSİ) PRİM MODÜLÜ =====
    $pdo->exec("CREATE TABLE IF NOT EXISTS `plasiyerler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ad` VARCHAR(150) NOT NULL,
        `telefon` VARCHAR(30) DEFAULT NULL,
        `email` VARCHAR(100) DEFAULT NULL,
        `prim_orani` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        `odeme_periyodu` VARCHAR(15) NOT NULL DEFAULT 'aylik',
        `aciklama` TEXT DEFAULT NULL,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Hak edişler — prim kazandıran her tahsilat için 1 satır (hareketler'den senkronize edilir)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `plasiyer_hakedis` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `plasiyer_id` INT NOT NULL,
        `cari_id` INT NOT NULL,
        `hareket_id` INT NOT NULL,
        `tahsilat_tarih` DATE NOT NULL,
        `tahsilat_tutar` DECIMAL(15,2) NOT NULL,
        `prim_orani` DECIMAL(5,2) NOT NULL,
        `prim_tutar` DECIMAL(15,2) NOT NULL,
        `durum` VARCHAR(15) NOT NULL DEFAULT 'bekliyor',
        `odeme_id` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_hareket` (`hareket_id`),
        INDEX `idx_plasiyer_durum` (`plasiyer_id`,`durum`),
        INDEX `idx_hakedis_cari` (`cari_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Plasiyere yapılan prim ödemeleri ("transfer edildi") — kasadan çıkış olarak da işlenir
    $pdo->exec("CREATE TABLE IF NOT EXISTS `plasiyer_odeme` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `plasiyer_id` INT NOT NULL,
        `tutar` DECIMAL(15,2) NOT NULL,
        `hakedis_adet` INT DEFAULT 0,
        `donem_baslangic` DATE DEFAULT NULL,
        `donem_bitis` DATE DEFAULT NULL,
        `odeme_tarihi` DATE NOT NULL,
        `yontem` VARCHAR(20) DEFAULT 'nakit',
        `kasa_id` INT DEFAULT NULL,
        `kasa_hareket_id` INT DEFAULT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_odeme_plasiyer` (`plasiyer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Stok Kategorileri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `stok_kategoriler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ad` VARCHAR(100) NOT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Araç Markaları (satış fişinde zorunlu marka seçimi için)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `arac_markalari` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ad` VARCHAR(60) NOT NULL UNIQUE,
        `siralama` INT DEFAULT 0,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ürün Markaları (tedarikçi/üretici markası — örn. mga; araç markasından bağımsız)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `urun_markalari` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ad` VARCHAR(60) NOT NULL UNIQUE,
        `siralama` INT DEFAULT 0,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Fiyat Kademeleri — maliyet aralığına göre kâr marjı skalası.
    // Versiyonlanmaz: kural sonradan değişse de geçmiş fatura/stok kayıtları
    // etkilenmez, çünkü hesaplama yalnızca taslak onay anında yapılıp kaydedilir.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `fiyat_kademeleri` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `min_maliyet` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `max_maliyet` DECIMAL(15,2) DEFAULT NULL,
        `kar_yuzdesi` DECIMAL(6,2) NOT NULL,
        `siralama` INT DEFAULT 0,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Stok
    $pdo->exec("CREATE TABLE IF NOT EXISTS `stok` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kod` VARCHAR(30) NOT NULL UNIQUE,
        `barkod` VARCHAR(50) DEFAULT NULL,
        `raf_kodu` VARCHAR(50) DEFAULT NULL,
        `ad` VARCHAR(200) NOT NULL,
        `kategori_id` INT DEFAULT NULL,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        `alis_fiyat` DECIMAL(15,2) DEFAULT 0.00,
        `satis_fiyat` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_orani` DECIMAL(5,2) DEFAULT 0.00,
        `miktar` DECIMAL(15,3) DEFAULT 0.000,
        `min_miktar` DECIMAL(15,3) DEFAULT 0.000,
        `aciklama` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `is_active` TINYINT(1) DEFAULT 1,
        FOREIGN KEY (`kategori_id`) REFERENCES `stok_kategoriler`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Stok Hareketleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `stok_hareketler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `stok_id` INT NOT NULL,
        `fatura_id` INT DEFAULT NULL,
        `hareket_tipi` VARCHAR(20) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL,
        `birim_fiyat` DECIMAL(15,2) DEFAULT 0.00,
        `tarih` DATE NOT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Faturalar
    $pdo->exec("CREATE TABLE IF NOT EXISTS `faturalar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fatura_no` VARCHAR(30) NOT NULL UNIQUE,
        `fatura_tipi` VARCHAR(20) NOT NULL,
        `cari_id` INT NOT NULL,
        `tarih` DATE NOT NULL,
        `vade_tarih` DATE DEFAULT NULL,
        `ara_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `genel_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `aciklama` TEXT DEFAULT NULL,
        `durum` VARCHAR(20) DEFAULT 'aktif',
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`cari_id`) REFERENCES `cariler`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Fatura Kalemleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `fatura_kalemler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fatura_id` INT NOT NULL,
        `stok_id` INT DEFAULT NULL,
        `urun_ad` VARCHAR(200) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        `birim_fiyat` DECIMAL(15,2) NOT NULL,
        `kdv_orani` DECIMAL(5,2) DEFAULT 18.00,
        `kdv_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_orani` DECIMAL(5,2) DEFAULT 0.00,
        `indirim_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `toplam` DECIMAL(15,2) DEFAULT 0.00,
        FOREIGN KEY (`fatura_id`) REFERENCES `faturalar`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Teklifler
    $pdo->exec("CREATE TABLE IF NOT EXISTS `teklifler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `teklif_no` VARCHAR(30) NOT NULL UNIQUE,
        `cari_id` INT NOT NULL,
        `tarih` DATE NOT NULL,
        `gecerlilik_tarih` DATE DEFAULT NULL,
        `ara_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `genel_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `aciklama` TEXT DEFAULT NULL,
        `durum` VARCHAR(20) DEFAULT 'beklemede',
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`cari_id`) REFERENCES `cariler`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Teklif Kalemleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `teklif_kalemler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `teklif_id` INT NOT NULL,
        `stok_id` INT DEFAULT NULL,
        `urun_ad` VARCHAR(200) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        `birim_fiyat` DECIMAL(15,2) NOT NULL,
        `kdv_orani` DECIMAL(5,2) DEFAULT 18.00,
        `kdv_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_orani` DECIMAL(5,2) DEFAULT 0.00,
        `indirim_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `toplam` DECIMAL(15,2) DEFAULT 0.00,
        FOREIGN KEY (`teklif_id`) REFERENCES `teklifler`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Sevk Fişleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `sevkler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `sevk_no` VARCHAR(30) NOT NULL UNIQUE,
        `fatura_id` INT DEFAULT NULL,
        `cari_id` INT NOT NULL,
        `alici_ad` VARCHAR(200) DEFAULT NULL,
        `alici_adres` TEXT DEFAULT NULL,
        `alici_tel` VARCHAR(50) DEFAULT NULL,
        `duzenleme_tarih` DATE NOT NULL,
        `sevk_tarih` DATE DEFAULT NULL,
        `kargo_firma` VARCHAR(100) DEFAULT NULL,
        `takip_no` VARCHAR(100) DEFAULT NULL,
        `paket_sayisi` INT DEFAULT 1,
        `toplam_agirlik` DECIMAL(10,2) DEFAULT 0.00,
        `notlar` TEXT DEFAULT NULL,
        `durum` VARCHAR(20) DEFAULT 'hazirlaniyor',
        `teslim_eden` VARCHAR(100) DEFAULT NULL,
        `teslim_alan` VARCHAR(100) DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`cari_id`) REFERENCES `cariler`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`fatura_id`) REFERENCES `faturalar`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Sevk Kalemleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `sevk_kalemler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `sevk_id` INT NOT NULL,
        `stok_id` INT DEFAULT NULL,
        `urun_ad` VARCHAR(200) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        FOREIGN KEY (`sevk_id`) REFERENCES `sevkler`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Satış Fişleri (faturasız satış — stok + cari etkili)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `satis_fisleri` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fis_no` VARCHAR(30) NOT NULL UNIQUE,
        `cari_id` INT NOT NULL,
        `tarih` DATE NOT NULL,
        `ara_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `genel_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `odeme_tipi` VARCHAR(20) DEFAULT 'acik_hesap',
        `aciklama` TEXT DEFAULT NULL,
        `plaka` VARCHAR(20) DEFAULT NULL,
        `marka` VARCHAR(50) DEFAULT NULL,
        `durum` VARCHAR(20) DEFAULT 'aktif',
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_satis_fis_plaka` (`plaka`),
        FOREIGN KEY (`cari_id`) REFERENCES `cariler`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `satis_fis_kalemler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fis_id` INT NOT NULL,
        `stok_id` INT DEFAULT NULL,
        `urun_ad` VARCHAR(200) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        `birim_fiyat` DECIMAL(15,2) NOT NULL,
        `alis_fiyat` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_orani` DECIMAL(5,2) DEFAULT 0.00,
        `kdv_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `indirim_orani` DECIMAL(5,2) DEFAULT 0.00,
        `indirim_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `toplam` DECIMAL(15,2) DEFAULT 0.00,
        FOREIGN KEY (`fis_id`) REFERENCES `satis_fisleri`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Firma Ayarları (sevk fişi, fatura başlığı vs)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `firma_ayarlar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `anahtar` VARCHAR(50) NOT NULL UNIQUE,
        `deger` TEXT DEFAULT NULL,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ===== KASA & BANKA =====
    // Kasalar — nakit, banka, pos hesapları
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kasalar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kod` VARCHAR(20) NOT NULL UNIQUE,
        `ad` VARCHAR(150) NOT NULL,
        `tip` VARCHAR(20) NOT NULL DEFAULT 'nakit',
        `banka_ad` VARCHAR(100) DEFAULT NULL,
        `sube` VARCHAR(100) DEFAULT NULL,
        `hesap_no` VARCHAR(50) DEFAULT NULL,
        `iban` VARCHAR(40) DEFAULT NULL,
        `para_birimi` VARCHAR(5) DEFAULT 'TRY',
        `acilis_bakiye` DECIMAL(15,2) DEFAULT 0.00,
        `bakiye` DECIMAL(15,2) DEFAULT 0.00,
        `aciklama` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `is_active` TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Kasa hareketleri
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kasa_hareketler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kasa_id` INT NOT NULL,
        `tarih` DATE NOT NULL,
        `tip` VARCHAR(10) NOT NULL,
        `islem_tipi` VARCHAR(20) NOT NULL,
        `tutar` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `kasa_bakiye` DECIMAL(15,2) DEFAULT 0.00,
        `cari_id` INT DEFAULT NULL,
        `hareket_id` INT DEFAULT NULL,
        `karsi_kasa_id` INT DEFAULT NULL,
        `karsi_hareket_id` INT DEFAULT NULL,
        `fis_no` VARCHAR(50) DEFAULT NULL,
        `belge_no` VARCHAR(50) DEFAULT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_kasa` (`kasa_id`),
        INDEX `idx_tarih` (`tarih`),
        INDEX `idx_cari` (`cari_id`),
        FOREIGN KEY (`kasa_id`) REFERENCES `kasalar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ===== STOK SAYIM =====
    // Stok sayım fişi (başlık)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `stok_sayim` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fis_no` VARCHAR(30) NOT NULL UNIQUE,
        `tarih` DATE NOT NULL,
        `aciklama` TEXT DEFAULT NULL,
        `durum` VARCHAR(20) DEFAULT 'taslak',
        `kategori_id` INT DEFAULT NULL,
        `toplam_fark_adet` DECIMAL(15,3) DEFAULT 0.000,
        `toplam_fark_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `onaylayan` INT DEFAULT NULL,
        `onay_tarih` DATETIME DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_tarih` (`tarih`),
        INDEX `idx_durum` (`durum`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Stok sayım detay (kalemler)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `stok_sayim_detay` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `sayim_id` INT NOT NULL,
        `stok_id` INT NOT NULL,
        `sistem_miktar` DECIMAL(15,3) DEFAULT 0.000,
        `sayilan_miktar` DECIMAL(15,3) DEFAULT 0.000,
        `fark` DECIMAL(15,3) DEFAULT 0.000,
        `birim_fiyat` DECIMAL(15,2) DEFAULT 0.00,
        `fark_tutar` DECIMAL(15,2) DEFAULT 0.00,
        `aciklama` VARCHAR(255) DEFAULT NULL,
        `sayildi_at` DATETIME DEFAULT NULL,
        INDEX `idx_sayim` (`sayim_id`),
        INDEX `idx_stok` (`stok_id`),
        FOREIGN KEY (`sayim_id`) REFERENCES `stok_sayim`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`stok_id`) REFERENCES `stok`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ===== KREDİ KARTI TAKİP MODÜLÜ =====
    // Kredi kartları — her fiziki/sanal kart bir satır
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kk_kartlar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kod` VARCHAR(20) NOT NULL UNIQUE,
        `banka_ad` VARCHAR(100) NOT NULL,
        `kart_adi` VARCHAR(100) NOT NULL,
        `son_dort` CHAR(4) DEFAULT NULL,
        `kart_limiti` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `kesim_gunu` TINYINT NOT NULL DEFAULT 1,
        `son_odeme_gun_farki` TINYINT NOT NULL DEFAULT 10,
        `asgari_oran` DECIMAL(5,2) NOT NULL DEFAULT 20.00,
        `taksit_ilk_ekstre` VARCHAR(10) NOT NULL DEFAULT 'sonraki',
        `odeme_kasa_id` INT DEFAULT NULL,
        `devir_bakiye` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `devir_son_odeme` DATE DEFAULT NULL,
        `kart_sahibi` VARCHAR(100) DEFAULT NULL,
        `renk` CHAR(7) DEFAULT '#1e3a5f',
        `aciklama` TEXT DEFAULT NULL,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_aktif` (`is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Harcamalar (işlemler)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kk_harcamalar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kart_id` INT NOT NULL,
        `tarih` DATE NOT NULL,
        `tutar` DECIMAL(15,2) NOT NULL,
        `aciklama` VARCHAR(255) NOT NULL,
        `isyeri` VARCHAR(150) DEFAULT NULL,
        `kategori` VARCHAR(50) DEFAULT NULL,
        `taksit_sayisi` TINYINT NOT NULL DEFAULT 1,
        `tip` VARCHAR(15) NOT NULL DEFAULT 'harcama',
        `cari_id` INT DEFAULT NULL,
        `durum` VARCHAR(10) NOT NULL DEFAULT 'aktif',
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_kart` (`kart_id`),
        INDEX `idx_tarih` (`tarih`),
        INDEX `idx_durum` (`durum`),
        FOREIGN KEY (`kart_id`) REFERENCES `kk_kartlar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Taksit planı — her harcama için N satır (tek çekim = 1 satır). Ekstre görünümünün tek kaynağı.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kk_taksitler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `harcama_id` INT NOT NULL,
        `kart_id` INT NOT NULL,
        `taksit_no` TINYINT NOT NULL DEFAULT 1,
        `ekstre_donem` DATE NOT NULL,
        `son_odeme_tarihi` DATE NOT NULL,
        `tutar` DECIMAL(15,2) NOT NULL,
        INDEX `idx_kart_donem` (`kart_id`, `ekstre_donem`),
        INDEX `idx_harcama` (`harcama_id`),
        FOREIGN KEY (`harcama_id`) REFERENCES `kk_harcamalar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ekstreler — kesim tarihi geçince lazy oluşturulan snapshot + ödeme durumu
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kk_ekstreler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kart_id` INT NOT NULL,
        `donem_baslangic` DATE NOT NULL,
        `kesim_tarihi` DATE NOT NULL,
        `son_odeme_tarihi` DATE NOT NULL,
        `onceki_devir` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `donem_tekcekim` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `donem_taksit` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `toplam_borc` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `asgari_odeme` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `odenen` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `durum` VARCHAR(10) NOT NULL DEFAULT 'acik',
        `guncellendi_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_kart_kesim` (`kart_id`, `kesim_tarihi`),
        INDEX `idx_son_odeme` (`son_odeme_tarihi`),
        FOREIGN KEY (`kart_id`) REFERENCES `kk_kartlar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ödemeler
    $pdo->exec("CREATE TABLE IF NOT EXISTS `kk_odemeler` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kart_id` INT NOT NULL,
        `ekstre_id` INT DEFAULT NULL,
        `tarih` DATE NOT NULL,
        `tutar` DECIMAL(15,2) NOT NULL,
        `kasa_id` INT DEFAULT NULL,
        `kasa_hareket_id` INT DEFAULT NULL,
        `tip` VARCHAR(10) NOT NULL DEFAULT 'manuel',
        `aciklama` VARCHAR(255) DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_kart` (`kart_id`),
        INDEX `idx_ekstre` (`ekstre_id`),
        FOREIGN KEY (`kart_id`) REFERENCES `kk_kartlar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // ===== ALIŞ FATURASI XML İÇE AKTARMA MODÜLÜ =====
    // e-Fatura/e-Arşiv (UBL-TR) XML'den ayrıştırılan taslak fatura başlığı
    $pdo->exec("CREATE TABLE IF NOT EXISTS `xml_ice_aktar` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `kaynak_dosya` VARCHAR(255) DEFAULT NULL,
        `ettn` VARCHAR(64) DEFAULT NULL,
        `fatura_no` VARCHAR(50) DEFAULT NULL,
        `fatura_tarih` DATE DEFAULT NULL,
        `fatura_tipi_xml` VARCHAR(30) DEFAULT NULL,
        `fatura_tipi` VARCHAR(15) NOT NULL DEFAULT 'alis',
        `tedarikci_vkn` VARCHAR(11) DEFAULT NULL,
        `tedarikci_unvan` VARCHAR(255) DEFAULT NULL,
        `cari_id` INT DEFAULT NULL,
        `ara_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `kdv_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `genel_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `xml_genel_toplam` DECIMAL(15,2) DEFAULT 0.00,
        `durum` VARCHAR(15) NOT NULL DEFAULT 'bekliyor',
        `fatura_id` INT DEFAULT NULL,
        `hata_notu` TEXT DEFAULT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_ettn` (`ettn`),
        INDEX `idx_durum` (`durum`),
        INDEX `idx_cari` (`cari_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Taslak fatura kalemleri (XML satırları — bire bir korunur, denetim izi için)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `xml_ice_aktar_kalem` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `xml_ice_aktar_id` INT NOT NULL,
        `satir_no` INT DEFAULT 0,
        `tedarikci_kod` VARCHAR(100) DEFAULT NULL,
        `tedarikci_ad` VARCHAR(255) NOT NULL,
        `miktar` DECIMAL(15,3) NOT NULL DEFAULT 0.000,
        `birim` VARCHAR(20) DEFAULT 'Adet',
        `birim_fiyat` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
        `kdv_orani` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        `orijinal_kdv_orani` DECIMAL(5,2) DEFAULT NULL,
        `xml_satir_toplam` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `stok_id` INT DEFAULT NULL,
        `eslesme_kaynagi` VARCHAR(20) DEFAULT NULL,
        `dikkat` TINYINT(1) DEFAULT 0,
        FOREIGN KEY (`xml_ice_aktar_id`) REFERENCES `xml_ice_aktar`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Tedarikçi ürün kodu/adı → stok kartı hafızası (öğrenilen eşleştirmeler)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `tedarikci_urun_eslesme` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `cari_id` INT NOT NULL,
        `tedarikci_kod` VARCHAR(100) DEFAULT NULL,
        `tedarikci_ad` VARCHAR(255) DEFAULT NULL,
        `stok_id` INT NOT NULL,
        `created_by` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_cari_kod` (`cari_id`,`tedarikci_kod`),
        INDEX `idx_cari` (`cari_id`),
        INDEX `idx_stok` (`stok_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Eksik sütunları ekle
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `hareketler`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('fatura_id', $cols)) {
            $pdo->exec("ALTER TABLE `hareketler` ADD COLUMN `fatura_id` INT DEFAULT NULL AFTER `cari_id`");
        }
        if (!in_array('satis_fis_id', $cols)) {
            $pdo->exec("ALTER TABLE `hareketler` ADD COLUMN `satis_fis_id` INT DEFAULT NULL AFTER `fatura_id`");
        }
        if (!in_array('kasa_hareket_id', $cols)) {
            $pdo->exec("ALTER TABLE `hareketler` ADD COLUMN `kasa_hareket_id` INT DEFAULT NULL AFTER `satis_fis_id`");
        }
        if (!in_array('kk_harcama_id', $cols)) {
            $pdo->exec("ALTER TABLE `hareketler` ADD COLUMN `kk_harcama_id` INT DEFAULT NULL AFTER `kasa_hareket_id`");
        }
    } catch (Exception $e) {}

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `stok_hareketler`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('sayim_id', $cols)) {
            $pdo->exec("ALTER TABLE `stok_hareketler` ADD COLUMN `sayim_id` INT DEFAULT NULL AFTER `fatura_id`");
        }
    } catch (Exception $e) {}

    // Sayım satırı işaretleme: satır sayılıp kaydedildiği an
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `stok_sayim_detay`")->fetchAll(PDO::FETCH_COLUMN);
        if ($cols && !in_array('sayildi_at', $cols)) {
            $pdo->exec("ALTER TABLE `stok_sayim_detay` ADD COLUMN `sayildi_at` DATETIME DEFAULT NULL AFTER `aciklama`");
        }
    } catch (Exception $e) {}

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `stok`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('raf_kodu', $cols)) {
            $pdo->exec("ALTER TABLE `stok` ADD COLUMN `raf_kodu` VARCHAR(50) DEFAULT NULL AFTER `barkod`");
        }
    } catch (Exception $e) {}

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `stok_hareketler`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('satis_fis_id', $cols)) {
            $pdo->exec("ALTER TABLE `stok_hareketler` ADD COLUMN `satis_fis_id` INT DEFAULT NULL AFTER `fatura_id`");
        }
    } catch (Exception $e) {}

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('telefon', $cols)) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `telefon` VARCHAR(30) DEFAULT NULL AFTER `email`");
        }
        if (!in_array('last_login', $cols)) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `last_login` DATETIME DEFAULT NULL AFTER `role`");
        }
    } catch (Exception $e) {}

    // satis_fisleri tablosuna plaka ve marka sütunları (araç takibi için)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `satis_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('plaka', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD COLUMN `plaka` VARCHAR(20) DEFAULT NULL AFTER `aciklama`");
            $pdo->exec("CREATE INDEX `idx_satis_fis_plaka` ON `satis_fisleri`(`plaka`)");
        }
        if (!in_array('marka', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD COLUMN `marka` VARCHAR(60) DEFAULT NULL AFTER `plaka`");
        }
    } catch (Exception $e) {}

    // stok tablosuna ürün markası sütunu (marka bazlı toplu fiyat güncelleme için)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `stok`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('marka_id', $cols)) {
            $pdo->exec("ALTER TABLE `stok` ADD COLUMN `marka_id` INT DEFAULT NULL AFTER `kategori_id`");
            $pdo->exec("CREATE INDEX `idx_stok_marka` ON `stok`(`marka_id`)");
            $pdo->exec("ALTER TABLE `stok` ADD CONSTRAINT `fk_stok_marka` FOREIGN KEY (`marka_id`) REFERENCES `urun_markalari`(`id`) ON DELETE SET NULL");
        }
        if (!in_array('resim', $cols)) {
            $pdo->exec("ALTER TABLE `stok` ADD COLUMN `resim` VARCHAR(150) DEFAULT NULL AFTER `aciklama`");
        }
    } catch (Exception $e) {}

    // Araç markaları — ilk kurulumda varsayılan liste
    try {
        $mCount = $pdo->query("SELECT COUNT(*) FROM `arac_markalari`")->fetchColumn();
        if ($mCount == 0) {
            $markalar = [
                'GENEL / MARKASIZ',
                'AUDI','BMW','CHEVROLET','CITROEN','DACIA','FIAT','FORD','HONDA','HYUNDAI',
                'ISUZU','IVECO','JEEP','KIA','MAN','MAZDA','MERCEDES-BENZ','MINI','MITSUBISHI',
                'NISSAN','OPEL','PEUGEOT','RENAULT','SEAT','SKODA','SSANGYONG','SUBARU','SUZUKI',
                'TOYOTA','VOLKSWAGEN','VOLVO',
            ];
            $st = $pdo->prepare("INSERT INTO `arac_markalari` (`ad`,`siralama`) VALUES (?,?)");
            foreach ($markalar as $i => $ad) $st->execute([$ad, $i === 0 ? 0 : 10]);
        }
    } catch (Exception $e) {}

    // satis_fis_kalemler tablosuna satır bazlı maliyet (alis_fiyat) — satış anındaki
    // birim maliyetin fotoğrafı. Kâr analizi geçmişe dönük sabit kalsın diye.
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `satis_fis_kalemler`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('alis_fiyat', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fis_kalemler` ADD COLUMN `alis_fiyat` DECIMAL(15,2) DEFAULT 0.00 AFTER `birim_fiyat`");
            // Geçmiş satırları o ürünün mevcut kart maliyetiyle doldur (en iyi tahmin).
            $pdo->exec("
                UPDATE `satis_fis_kalemler` sk
                JOIN `stok` s ON sk.stok_id = s.id
                SET sk.alis_fiyat = s.alis_fiyat
                WHERE sk.stok_id IS NOT NULL AND (sk.alis_fiyat IS NULL OR sk.alis_fiyat = 0)
            ");
        }
    } catch (Exception $e) {}

    // cariler tablosuna borç limiti sütunu (kredi kontrolü için)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `cariler`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('borc_limiti', $cols)) {
            $pdo->exec("ALTER TABLE `cariler` ADD COLUMN `borc_limiti` DECIMAL(15,2) DEFAULT 0.00 AFTER `bakiye`");
        }
        if (!in_array('vade_gun', $cols)) {
            // Vade gün: 0 = peşin, 30 = 30 gün vade vb.
            $pdo->exec("ALTER TABLE `cariler` ADD COLUMN `vade_gun` INT DEFAULT 0 AFTER `borc_limiti`");
        }
        // Plasiyer prim modülü — cari bazlı atama + faturalı işareti
        if (!in_array('plasiyer_id', $cols)) {
            $pdo->exec("ALTER TABLE `cariler` ADD COLUMN `plasiyer_id` INT DEFAULT NULL AFTER `vade_gun`");
            $pdo->exec("CREATE INDEX `idx_cari_plasiyer` ON `cariler`(`plasiyer_id`)");
        }
        if (!in_array('faturali', $cols)) {
            $pdo->exec("ALTER TABLE `cariler` ADD COLUMN `faturali` TINYINT(1) DEFAULT 0 AFTER `plasiyer_id`");
        }
    } catch (Exception $e) {}

    // hareketler tablosuna (belge_tipi,tarih) index — plasiyer hak ediş senkronizasyonu için
    try {
        $idx = $pdo->query("SHOW INDEX FROM `hareketler`")->fetchAll(PDO::FETCH_COLUMN, 2); // Key_name sütunu
        if (!in_array('idx_hareket_belge_tarih', $idx)) {
            $pdo->exec("CREATE INDEX `idx_hareket_belge_tarih` ON `hareketler`(`belge_tipi`,`tarih`)");
        }
    } catch (Exception $e) {}

    // Plasiyer modülü milat tarihi — bu tarihten SONRAKİ tahsilatlar prim üretir.
    // İlk kurulumda bugüne sabitlenir (geriye dönük hesap yok).
    try {
        $var = $pdo->query("SELECT COUNT(*) FROM `firma_ayarlar` WHERE `anahtar`='plasiyer_baslangic'")->fetchColumn();
        if ($var == 0) {
            $st = $pdo->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES ('plasiyer_baslangic', ?)");
            $st->execute([date('Y-m-d')]);
        }
    } catch (Exception $e) {}

    // Kredi kartı — sonradan eklenen sütunlar
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `kk_kartlar`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('devir_son_odeme', $cols)) {
            $pdo->exec("ALTER TABLE `kk_kartlar` ADD COLUMN `devir_son_odeme` DATE DEFAULT NULL AFTER `devir_bakiye`");
        }
    } catch (Exception $e) {}

    // XML içe aktarım — sonradan eklenen sütun (KDV dahil dönüşümünde orijinal oranı sakla)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `xml_ice_aktar_kalem`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('orijinal_kdv_orani', $cols)) {
            $pdo->exec("ALTER TABLE `xml_ice_aktar_kalem` ADD COLUMN `orijinal_kdv_orani` DECIMAL(5,2) DEFAULT NULL AFTER `kdv_orani`");
        }
    } catch (Exception $e) {}

    // XML içe aktarım — "KDV dahil tek fiyat + KDV oranı 0" kuralı (Firma Ayarları'ndan kapatılabilir)
    try {
        $var = $pdo->query("SELECT COUNT(*) FROM `firma_ayarlar` WHERE `anahtar`='ice_aktar_kdv_dahil'")->fetchColumn();
        if ($var == 0) {
            $pdo->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES ('ice_aktar_kdv_dahil', '1')")->execute();
        }
    } catch (Exception $e) {}

    // Kredi kartı harcama kategorileri — düzenlenebilir JSON liste (Firma Ayarları'ndan)
    try {
        $var = $pdo->query("SELECT COUNT(*) FROM `firma_ayarlar` WHERE `anahtar`='kk_kategoriler'")->fetchColumn();
        if ($var == 0) {
            $kkKat = json_encode([
                'Akaryakıt', 'Yedek Parça', 'Market / Gıda', 'Yemek', 'Ofis / Kırtasiye',
                'Kargo / Nakliye', 'Sigorta', 'Abonelik', 'Vergi / Resmi', 'Bakım / Onarım',
                'Seyahat / Konaklama', 'Diğer',
            ], JSON_UNESCAPED_UNICODE);
            $pdo->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES ('kk_kategoriler', ?)")->execute([$kkKat]);
        }
    } catch (Exception $e) {}

    // plasiyer_odeme — kasa entegrasyonu sütunları (prim ödemesi kasadan çıkış)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `plasiyer_odeme`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('kasa_id', $cols)) {
            $pdo->exec("ALTER TABLE `plasiyer_odeme` ADD COLUMN `kasa_id` INT DEFAULT NULL AFTER `yontem`");
        }
        if (!in_array('kasa_hareket_id', $cols)) {
            $pdo->exec("ALTER TABLE `plasiyer_odeme` ADD COLUMN `kasa_hareket_id` INT DEFAULT NULL AFTER `kasa_id`");
        }
    } catch (Exception $e) {}

    // faturalar tablosuna vade tarihi sütunu (vadesi geçmiş alacaklar takibi)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `faturalar`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('vade_tarihi', $cols)) {
            $pdo->exec("ALTER TABLE `faturalar` ADD COLUMN `vade_tarihi` DATE DEFAULT NULL AFTER `tarih`");
            $pdo->exec("CREATE INDEX `idx_fatura_vade` ON `faturalar`(`vade_tarihi`)");
        }
    } catch (Exception $e) {}

    // satis_fisleri tablosuna vade tarihi (açık hesap satışlar için)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `satis_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('vade_tarihi', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD COLUMN `vade_tarihi` DATE DEFAULT NULL AFTER `tarih`");
            $pdo->exec("CREATE INDEX `idx_satis_fis_vade` ON `satis_fisleri`(`vade_tarihi`)");
        }
    } catch (Exception $e) {}

    // satis_fisleri tablosuna fatura eşleştirme sütunları (fiş faturalandı mı takibi)
    // fatura_id: sistemde kesilen faturaya bağlantı (sevkler.fatura_id ile aynı desen)
    // fatura_no_manuel: sistem dışında (e-fatura programında) kesilen faturanın numarası
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `satis_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('fatura_id', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD COLUMN `fatura_id` INT DEFAULT NULL AFTER `durum`");
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD CONSTRAINT `fk_satis_fis_fatura` FOREIGN KEY (`fatura_id`) REFERENCES `faturalar`(`id`) ON DELETE SET NULL");
            $pdo->exec("CREATE INDEX `idx_satis_fis_fatura` ON `satis_fisleri`(`fatura_id`)");
        }
        if (!in_array('fatura_no_manuel', $cols)) {
            $pdo->exec("ALTER TABLE `satis_fisleri` ADD COLUMN `fatura_no_manuel` VARCHAR(50) DEFAULT NULL AFTER `fatura_id`");
        }
    } catch (Exception $e) {}

    // Varsayılan firma ayarları
    $cFirma = $pdo->query("SELECT COUNT(*) FROM `firma_ayarlar`")->fetchColumn();
    if ($cFirma == 0) {
        $defaults = [
            'firma_ad'      => 'YEDEK PARÇA OTOMOTİV',
            'firma_baslik'  => 'Ceppar',
            'firma_adres'   => 'Kaptanpaşa Mah. Uzunca Sokak No:19/A Beyoğlu/İstanbul',
            'firma_tel'     => '0542 558 44 43',
            'firma_web1'    => 'www.parcaustasi.com',
            'firma_web2'    => 'www.ceppar.net',
            'firma_vergi_no'=> '',
            'firma_vergi_dairesi' => '',
            'sevk_uyari'    => 'Kargolarınızı teslim alırken kontrol ediniz. Hasarlı ürünlere hasar tazmin raporu tutulmalıdır.',
            'sevk_default_format' => 'a4', // a4 veya 80mm
            'satis_fis_default_format' => 'a4', // satış fişi görüntüle varsayılan format (a4 / 80mm)
            'manuel_kalem_aktif' => '1', // satış fişinde stoksuz manuel kalem girişi (1=açık, 0=kapalı)
            'fatura_manuel_kalem_aktif' => '1', // fatura oluştur/düzenle ekranında stoksuz manuel kalem (1=açık, 0=kapalı)
        ];
        $st = $pdo->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES (?,?)");
        foreach ($defaults as $k=>$v) $st->execute([$k, $v]);
    }

    // Varsayılan veriler
    $check = $pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
    if ($check == 0) {
        $pass = password_hash('admin123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO `users` (`username`,`password`,`full_name`,`email`,`role`) VALUES (?,?,?,?,?)");
        $stmt->execute(['admin', $pass, 'Sistem Yöneticisi', 'admin@sirket.com', 'admin']);

        $pdo->exec("INSERT INTO `cariler` (`kod`,`ad`,`tip`,`vergi_no`,`telefon`,`email`,`adres`,`sehir`) VALUES
            ('C001','Ahmet Yılmaz A.Ş.','musteri','1234567890','0212 555 1234','ahmet@firma.com','Bağcılar Mah. No:5','İstanbul'),
            ('C002','Mehmet Demir Ltd.','musteri','9876543210','0216 444 5678','mehmet@demir.com','Kadıköy Cad. No:12','İstanbul'),
            ('C003','Fatma Kaya Ticaret','tedarikci','5555555555','0312 333 9012','fatma@kaya.com','Çankaya Sok. No:3','Ankara'),
            ('C004','Ali Öz İnşaat','musteri_tedarikci','1111111111','0232 222 3456','ali@oz.com','Konak Blv. No:8','İzmir')
        ");

        $pdo->exec("INSERT INTO `stok_kategoriler` (`ad`) VALUES ('Genel'),('Elektronik'),('Gıda'),('İnşaat Malzemesi'),('Kırtasiye'),('Tekstil')");

        $pdo->exec("INSERT INTO `stok` (`kod`,`ad`,`kategori_id`,`birim`,`alis_fiyat`,`satis_fiyat`,`kdv_orani`,`miktar`,`min_miktar`) VALUES
            ('U001','Laptop Bilgisayar',2,'Adet',15000.00,18500.00,0.00,25,5),
            ('U002','Yazıcı Toneri',2,'Adet',350.00,500.00,0.00,100,20),
            ('U003','A4 Fotokopi Kağıdı',5,'Paket',85.00,120.00,0.00,500,50),
            ('U004','Çimento 50kg',4,'Torba',120.00,155.00,0.00,200,30),
            ('U005','Masa Üstü Telefon',2,'Adet',800.00,1200.00,0.00,40,10)
        ");
    }

    // Hiç kasa yoksa varsayılan iki tane ekle (yeni kurulumda)
    $kasaCount = $pdo->query("SELECT COUNT(*) FROM `kasalar`")->fetchColumn();
    if ($kasaCount == 0) {
        $pdo->exec("INSERT INTO `kasalar` (`kod`,`ad`,`tip`,`para_birimi`,`acilis_bakiye`,`bakiye`,`aciklama`) VALUES
            ('K001','Merkez Nakit Kasa','nakit','TRY',0.00,0.00,'Varsayılan nakit kasa'),
            ('K002','Banka Hesabı','banka','TRY',0.00,0.00,'Varsayılan banka hesabı')
        ");
    }
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: ' . appUrl('login.php'));
        exit;
    }
}

function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function requireAdmin() {
    requireLogin();
    if (!isAdmin()) {
        echo '<div class="alert alert-danger"><i class="fas fa-lock"></i> Bu sayfaya erişim yetkiniz yok!</div>';
        exit;
    }
}

function formatMoney($amount) {
    return number_format($amount, 2, ',', '.');
}

/**
 * Temiz URL üretir. .htaccess rewrite varsa /sayfa/id veya /sayfa?param=...
 * yoksa index.php?page=sayfa&... fallback.
 *
 * Kullanım:
 *   url('stok')                              → /stok
 *   url('fatura_goruntule', ['id' => 5])     → /fatura_goruntule/5
 *   url('stok', ['kategori' => 3, 'ara' => 'matkap']) → /stok?kategori=3&ara=matkap
 */
/**
 * Uygulamanın kök yolu ("" canlıda, "/cari_beyoglu" yerelde).
 * Göreli adresler (login.php gibi) /kredi_karti_detay/8 gibi alt yollu sayfalarda bozulduğu için
 * kökteki dosyalara her zaman bununla gidilir.
 */
function appBase(): string {
    static $base = null;
    if ($base !== null) return $base;
    if (defined('APP_BASE_URL') && rtrim(APP_BASE_URL, '/') !== '') return $base = rtrim(APP_BASE_URL, '/');
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return $base = rtrim($dir, '/.');
}

/** Kök klasördeki bir dosyanın mutlak yolu: appUrl('login.php') → /login.php veya /cari_beyoglu/login.php */
function appUrl(string $dosya): string {
    return appBase() . '/' . ltrim($dosya, '/');
}

function url($page, $params = []) {
    static $useRewrite = null;
    if ($useRewrite === null) {
        // .htaccess kullanılabilir mi tahmini: APP_BASE_URL sabitiyle override edilebilir
        $useRewrite = defined('USE_PRETTY_URL') ? USE_PRETTY_URL : true;
    }

    // Base path: index.php'nin bulunduğu yere göre (alt dizinde olabilir)
    $base = defined('APP_BASE_URL') ? rtrim(APP_BASE_URL, '/') : '';
    if (!$base) {
        // Otomatik tespit: script_name'den /index.php'yi çıkar
        $sn = $_SERVER['SCRIPT_NAME'] ?? '';
        $base = rtrim(str_replace('/index.php', '', $sn), '/');
    }

    if (!$useRewrite) {
        // Klasik fallback
        $qs = ['page' => $page] + $params;
        return $base . '/index.php?' . http_build_query($qs);
    }

    // Pretty URL
    $path = '/' . $page;

    // Tek-parametre kısaltmaları (yalnızca id veya duzenle ise URL'ye göm)
    if (count($params) === 1) {
        if (isset($params['id']) && ctype_digit((string)$params['id'])) {
            return $base . $path . '/' . $params['id'];
        }
        if (isset($params['duzenle']) && ctype_digit((string)$params['duzenle'])) {
            return $base . $path . '/duzenle/' . $params['duzenle'];
        }
    }

    if (!empty($params)) {
        return $base . $path . '?' . http_build_query($params);
    }
    return $base . $path;
}

function generateFaturaNo($pdo, $tip) {
    $prefixMap = [
        'satis'      => 'SF',
        'alis'       => 'AF',
        'iade_satis' => 'SIF', // Satıştan iade
        'iade_alis'  => 'AIF', // Alıştan iade
    ];
    $prefix = $prefixMap[$tip] ?? 'FT';
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `fatura_no` FROM `faturalar` WHERE `fatura_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$prefix . $yil . '%']);
    $son = $stmt->fetchColumn();
    if ($son) {
        $num = intval(substr($son, strlen($prefix) + 4)) + 1;
    } else {
        $num = 1;
    }
    return $prefix . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function generateSatisFisNo($pdo) {
    $prefix = 'SAT';
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `fis_no` FROM `satis_fisleri` WHERE `fis_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$prefix . $yil . '%']);
    $son = $stmt->fetchColumn();
    $num = $son ? intval(substr($son, 7)) + 1 : 1;
    return $prefix . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function getFirmaAyar($anahtar = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $rows = getDB()->query("SELECT `anahtar`,`deger` FROM `firma_ayarlar`")->fetchAll();
            foreach ($rows as $r) $cache[$r['anahtar']] = $r['deger'];
        } catch (Exception $e) {}
    }
    if ($anahtar === null) return $cache;
    return $cache[$anahtar] ?? '';
}

function setFirmaAyar($anahtar, $deger) {
    $db = getDB();
    $st = $db->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES (?,?) ON DUPLICATE KEY UPDATE `deger`=VALUES(`deger`)");
    return $st->execute([$anahtar, $deger]);
}

/**
 * Satış fişinde "Manuel Kalem (Stoksuz)" girişi açık mı?
 * Yönetim > Firma Ayarları üzerinden admin tarafından kapatılabilir.
 * Ayar hiç kaydedilmemişse (eski kurulum) varsayılan: AÇIK — mevcut davranış korunur.
 */
function manuelKalemAktifMi() {
    $v = getFirmaAyar('manuel_kalem_aktif');
    return $v !== '0';
}

/**
 * Fatura oluştur/düzenle ekranında "Manuel Kalem (Stokta olmayan)" girişi açık mı?
 * Tüm fatura tiplerinde (satış, alış, iadeler) geçerlidir. Satış fişi ayarından bağımsızdır.
 * Ayar hiç kaydedilmemişse varsayılan: AÇIK.
 */
function faturaManuelKalemAktifMi() {
    $v = getFirmaAyar('fatura_manuel_kalem_aktif');
    return $v !== '0';
}

/**
 * Güvenli redirect — header zaten gönderildiyse JavaScript ile yönlendirir.
 * Her durumda exit eder.
 */
function safeRedirect($url) {
    if (!headers_sent()) {
        header('Location: ' . $url);
        exit;
    }
    // Buffer kapalı veya zaten output yapılmış — JavaScript + meta refresh + link fallback
    echo '<!DOCTYPE html><meta charset="utf-8">';
    echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url) . '">';
    echo '<script>window.location.replace(' . json_encode($url) . ');</script>';
    echo '<p style="font-family:sans-serif;padding:20px">Yönlendiriliyorsunuz... <a href="' . htmlspecialchars($url) . '">Tıklayın</a></p>';
    exit;
}

// ===== KASA YARDIMCI FONKSIYONLARI =====

function generateKasaFisNo($pdo, $islem) {
    $prefixMap = [
        'tahsilat' => 'TH',
        'tediye'   => 'TD',
        'virman'   => 'VR',
        'gelir'    => 'GL',
        'gider'    => 'GD',
        'acilis'   => 'AC',
    ];
    $prefix = $prefixMap[$islem] ?? 'KS';
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `fis_no` FROM `kasa_hareketler` WHERE `fis_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$prefix . $yil . '%']);
    $son = $stmt->fetchColumn();
    $num = $son ? intval(substr($son, strlen($prefix) + 4)) + 1 : 1;
    return $prefix . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function kasaTipiAd($tip) {
    $m = ['nakit'=>'Nakit Kasa','banka'=>'Banka Hesabı','pos'=>'POS / Kredi Kartı'];
    return $m[$tip] ?? $tip;
}

function kasaIslemAd($islem) {
    $m = [
        'tahsilat' => 'Tahsilat',
        'tediye'   => 'Tediye (Ödeme)',
        'virman'   => 'Virman',
        'gelir'    => 'Gelir',
        'gider'    => 'Gider',
        'acilis'   => 'Açılış',
    ];
    return $m[$islem] ?? $islem;
}

/**
 * Kasa hareketi ekler, kasa bakiyesini günceller ve son bakiyeyi döner.
 * Çağıran zaten transaction açmış olmalı.
 *
 * @param PDO $db
 * @param array $h ['kasa_id','tarih','tip'(giris|cikis),'islem_tipi','tutar','cari_id'?,'hareket_id'?,'karsi_kasa_id'?,'karsi_hareket_id'?,'fis_no'?,'belge_no'?,'aciklama'?]
 * @return int kasa_hareket_id
 */
function kasaHareketYaz(PDO $db, array $h) {
    $kasa_id    = (int)$h['kasa_id'];
    $tarih      = $h['tarih'];
    $tip        = $h['tip']; // giris | cikis
    $islem_tipi = $h['islem_tipi'];
    $tutar      = (float)$h['tutar'];

    if ($tutar <= 0) throw new Exception('Kasa tutarı sıfırdan büyük olmalı.');
    if (!in_array($tip, ['giris','cikis'], true)) throw new Exception('Geçersiz kasa hareket tipi.');

    // Kasayı kilitle ve bakiye güncelle
    $st = $db->prepare("SELECT `bakiye` FROM `kasalar` WHERE `id`=? AND `is_active`=1 FOR UPDATE");
    $st->execute([$kasa_id]);
    $row = $st->fetch();
    if (!$row) throw new Exception('Kasa bulunamadı veya pasif.');

    $eski = (float)$row['bakiye'];
    // Not: Bu $yeni değeri sadece INSERT'teki `kasa_bakiye` fotoğraf sütunu için geçici bir tahmindir
    // (geçmişe dönük/backdated kayıtlarda yanlış olabilir). `kasalar`.bakiye'ye burada YAZILMIYOR —
    // aşağıdaki updateKasaBakiye() çağrısı tüm hareketleri kronolojik sırayla yeniden hesaplayıp
    // hem bu satırı hem `kasalar`.bakiye'yi tek ve tutarlı kaynaktan (SUM) doğru şekilde yazıyor.
    // İki farklı güncelleme stratejisinin (artımlı + yeniden hesaplama) aynı fonksiyonda çelişerek
    // bakım hatasına açık kalmaması için artımlı UPDATE kaldırıldı.
    $yeni = $tip === 'giris' ? $eski + $tutar : $eski - $tutar;

    $ins = $db->prepare("INSERT INTO `kasa_hareketler`
        (`kasa_id`,`tarih`,`tip`,`islem_tipi`,`tutar`,`kasa_bakiye`,`cari_id`,`hareket_id`,`karsi_kasa_id`,`karsi_hareket_id`,`fis_no`,`belge_no`,`aciklama`,`created_by`)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $ins->execute([
        $kasa_id, $tarih, $tip, $islem_tipi, $tutar, $yeni,
        $h['cari_id']        ?? null,
        $h['hareket_id']     ?? null,
        $h['karsi_kasa_id']  ?? null,
        $h['karsi_hareket_id'] ?? null,
        $h['fis_no']         ?? null,
        $h['belge_no']       ?? null,
        $h['aciklama']       ?? null,
        $_SESSION['user_id'] ?? null,
    ]);

    $lastId = $db->lastInsertId();
    
    // Geçmişe dönük işlem ihtimaline karşı kronolojik bakiye fotoğraflarını onar
    if (function_exists('updateKasaBakiye')) {
        updateKasaBakiye($kasa_id);
    }
    
    return (int)$lastId;
}

// ============================================================
// BAKİYE YENİDEN HESAPLAMA — TEK GÜVENİLİR KAYNAK (SOURCE OF TRUTH)
// ------------------------------------------------------------
// ÖNEMLİ: Bu iki fonksiyon daha önce SADECE includes/functions.php
// içinde tanımlıydı ve o dosya index.php → config.php bootstrap
// zincirinde HİÇBİR YERDE require edilmiyordu (yalnızca doğrudan
// erişimi .htaccess tarafından zaten engellenmiş olan
// pages/hareket_sil.php kendi başına çağırıyordu). Sonuç olarak:
//   - kasaHareketYaz() içindeki "self-heal" çağrısı sessizce no-op
//     kalıyordu (function_exists('updateKasaBakiye') === false),
//   - pages/bakiye_senkronizasyon.php ve pages/satis_fis_duzenle.php
//     bu fonksiyonları KOŞULSUZ çağırdığı için "Call to undefined
//     function" fatal hatası veriyordu (bkz. logs/fatal_2026-08-01.log).
// Bu, cari ve kasa bakiyelerinin gerçek hareket kayıtlarından
// zamanla sapmasının (drift) doğrudan sebebiydi. Çözüm: bu iki
// fonksiyonu gerçekten yüklenen dosyaya (config.php) taşımak.
// function_exists guard'ı sayesinde functions.php ayrıca yüklenirse
// (örn. eski pages/hareket_sil.php) çakışma/redeclare hatası olmaz.
// ============================================================
if (!function_exists('updateCariBakiye')) {
    function updateCariBakiye($cari_id) {
        $db = getDB();
        // Aynı cariye eşzamanlı yazmaları serileştir (transaction içindeyse satırı kilitler;
        // autocommit modundaysa kilit anında serbest kalır, zarar vermez).
        $db->prepare("SELECT `id` FROM `cariler` WHERE `id`=? FOR UPDATE")->execute([$cari_id]);
        $stmt = $db->prepare("SELECT COALESCE(SUM(borc),0) - COALESCE(SUM(alacak),0) as bakiye FROM `hareketler` WHERE `cari_id` = ?");
        $stmt->execute([$cari_id]);
        $row = $stmt->fetch();
        $bakiye = $row['bakiye'] ?? 0;

        $db->prepare("UPDATE `cariler` SET `bakiye` = ? WHERE `id` = ?")->execute([$bakiye, $cari_id]);
        return (float)$bakiye;
    }
}

if (!function_exists('updateKasaBakiye')) {
    function updateKasaBakiye($kasa_id) {
        $db = getDB();
        // Aynı kasaya eşzamanlı yazmaları serileştir (bkz. updateCariBakiye() notu)
        $db->prepare("SELECT `id` FROM `kasalar` WHERE `id`=? FOR UPDATE")->execute([$kasa_id]);

        // Tüm hareketleri kronolojik sırayla çek ve bakiye fotoğraflarını (kasa_bakiye) baştan onar
        $stmt = $db->prepare("SELECT `id`, `tip`, `tutar` FROM `kasa_hareketler` WHERE `kasa_id` = ? ORDER BY `tarih` ASC, `id` ASC");
        $stmt->execute([$kasa_id]);

        $running_bakiye = 0;
        $upd = $db->prepare("UPDATE `kasa_hareketler` SET `kasa_bakiye` = ? WHERE `id` = ?");
        foreach ($stmt->fetchAll() as $row) {
            $delta = ($row['tip'] === 'giris') ? (float)$row['tutar'] : -(float)$row['tutar'];
            $running_bakiye += $delta;
            $upd->execute([$running_bakiye, $row['id']]);
        }

        // Güncel kasalar.bakiye değerini de eşitle
        $db->prepare("UPDATE `kasalar` SET `bakiye` = ? WHERE `id` = ?")->execute([$running_bakiye, $kasa_id]);
        return $running_bakiye;
    }
}

// Fatura tipi etiketleri

// ===== SAYIM & EXPORT YARDIMCILARI =====

function generateSayimFisNo($pdo) {
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `fis_no` FROM `stok_sayim` WHERE `fis_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute(['SYM' . $yil . '%']);
    $son = $stmt->fetchColumn();
    $num = $son ? intval(substr($son, 7)) + 1 : 1;
    return 'SYM' . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function sayimDurumAd($d) {
    $m = ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'];
    return $m[$d] ?? $d;
}

function sayimDurumRenk($d) {
    $m = ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'];
    return $m[$d] ?? 'secondary';
}

/**
 * UTF-8 BOM'lu CSV indirimi başlatır ve verileri yazar.
 * Excel CSV'yi noktalı virgül ayraç + UTF-8 BOM ile direkt açar.
 *
 * @param string $filename İndirilecek dosya adı (.csv)
 * @param array  $headers  Başlık satırı
 * @param array  $rows     Veri satırları (her satır array)
 */
function exportCSV($filename, array $headers, array $rows) {
    // Önceki çıktıyı temizle
    if (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM — Excel Türkçe karakter sorunu çözümü
    fwrite($out, "\xEF\xBB\xBF");
    // Excel TR için noktalı virgül
    fputcsv($out, $headers, ';');
    foreach ($rows as $row) {
        fputcsv($out, $row, ';');
    }
    fclose($out);
    exit;
}

// Fatura tipi etiketleri (devamı)
function faturaTipiAd($tip) {
    $m = [
        'satis'      => 'Satış Faturası',
        'alis'       => 'Alış Faturası',
        'iade_satis' => 'Satış İade Faturası',
        'iade_alis'  => 'Alış İade Faturası',
    ];
    return $m[$tip] ?? $tip;
}

// İade mi?
function faturaIadeMi($tip) {
    return in_array($tip, ['iade_satis','iade_alis'], true);
}

/**
 * Mükerrer ürün koruması — sunucu tarafı güvenlik ağı.
 *
 * POST'tan gelen paralel kalem dizilerinde aynı stok kartı (urun_id) birden
 * fazla satırda geldiyse bunları TEK kaleme birleştirir:
 *   - miktarlar toplanır
 *   - birim_fiyat = ağırlıklı ortalama  (Σ miktar*fiyat / Σ miktar) → satır tutarı korunur
 *   - indirim_orani = tutara göre ağırlıklı ortalama → indirim tutarı korunur
 *   - birim / kdv_orani / urun_ad = ürünün İLK göründüğü satırdan alınır
 * Böylece toplam (ara_toplam, kdv, indirim) birleştirmeden ETKİLENMEZ.
 *
 * urun_id boş olan satırlar (stoksuz manuel kalem) hiç dokunulmadan korunur.
 * Miktarı <= 0 olan satırlar olduğu gibi bırakılır (çağıran zaten atlıyor).
 *
 * @param array $cols  Anahtar => paralel dizi. 'urun_id' ve 'miktar' beklenir.
 *                      Opsiyonel: 'urun_ad','birim','birim_fiyat','maliyet','kdv_orani','indirim_orani' vb.
 * @return array        Aynı anahtarlarla, 0'dan yeniden indekslenmiş diziler.
 */
function mergeMukerrerKalemler(array $cols): array {
    $ids = array_values($cols['urun_id'] ?? []);
    $n = count($ids);
    if ($n < 2) return $cols;

    $num = static function ($v) {
        return (float) str_replace(',', '.', (string) ($v ?? 0));
    };

    // Hangi urun_id birden fazla geçerli (miktar>0) satırda görünüyor?
    $sayac = [];
    for ($i = 0; $i < $n; $i++) {
        $uid = trim((string) ($ids[$i] ?? ''));
        if ($uid === '' || $uid === '0') continue;
        if ($num($cols['miktar'][$i] ?? 0) > 0) {
            $sayac[$uid] = ($sayac[$uid] ?? 0) + 1;
        }
    }
    $tekrar = array_filter($sayac, static function ($c) { return $c > 1; });
    if (!$tekrar) return $cols; // birleştirilecek bir şey yok

    $keys = array_keys($cols);
    $out = array_fill_keys($keys, []);
    $posByUrun = [];   // urun_id => çıktı dizisindeki pozisyon
    $acc = [];         // urun_id => ['mik'=>, 'fiyatTut'=>, 'indTut'=>, 'brutTut'=>]

    for ($i = 0; $i < $n; $i++) {
        $uid = trim((string) ($ids[$i] ?? ''));
        $mik = $num($cols['miktar'][$i] ?? 0);

        if ($uid !== '' && $uid !== '0' && $mik > 0 && isset($tekrar[$uid])) {
            $fiyat = $num($cols['birim_fiyat'][$i] ?? 0);
            $ind   = $num($cols['indirim_orani'][$i] ?? 0);
            $brut  = $mik * $fiyat;

            if (!isset($posByUrun[$uid])) {
                $pos = count($out['urun_id']);
                foreach ($keys as $k) $out[$k][$pos] = $cols[$k][$i] ?? null;
                $posByUrun[$uid] = $pos;
                $acc[$uid] = ['mik' => 0.0, 'fiyatTut' => 0.0, 'indTut' => 0.0, 'brutTut' => 0.0];
            }
            $acc[$uid]['mik']     += $mik;
            $acc[$uid]['fiyatTut'] += $brut;
            $acc[$uid]['brutTut'] += $brut;
            $acc[$uid]['indTut']  += $brut * $ind / 100;
            continue;
        }

        // Normal satır (manuel kalem, tekrar etmeyen ürün, miktarsız satır) — olduğu gibi taşı
        $pos = count($out['urun_id']);
        foreach ($keys as $k) $out[$k][$pos] = $cols[$k][$i] ?? null;
    }

    // Biriktirilen değerleri birleşik satırlara yaz
    foreach ($posByUrun as $uid => $pos) {
        $a = $acc[$uid];
        $out['miktar'][$pos] = $a['mik'];
        if (array_key_exists('birim_fiyat', $cols) && $a['mik'] > 0) {
            $out['birim_fiyat'][$pos] = round($a['fiyatTut'] / $a['mik'], 4);
        }
        if (array_key_exists('indirim_orani', $cols)) {
            $out['indirim_orani'][$pos] = $a['brutTut'] > 0
                ? round($a['indTut'] / $a['brutTut'] * 100, 4)
                : 0;
        }
    }

    return $out;
}

function generateTeklifNo($pdo) {
    $prefix = 'TK';
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `teklif_no` FROM `teklifler` WHERE `teklif_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$prefix . $yil . '%']);
    $son = $stmt->fetchColumn();
    $num = $son ? intval(substr($son, 6)) + 1 : 1;
    return $prefix . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function generateSevkNo($pdo) {
    $prefix = 'SV';
    $yil = date('Y');
    $stmt = $pdo->prepare("SELECT `sevk_no` FROM `sevkler` WHERE `sevk_no` LIKE ? ORDER BY `id` DESC LIMIT 1");
    $stmt->execute([$prefix . $yil . '%']);
    $son = $stmt->fetchColumn();
    $num = $son ? intval(substr($son, 6)) + 1 : 1;
    return $prefix . $yil . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function generatePassword($length = 8) {
    $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $password;
}

function sendMail($to, $subject, $body) {
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . SITE_NAME . " <noreply@localhost>\r\n";

    $htmlBody = "
    <html>
    <head><meta charset='UTF-8'></head>
    <body style='font-family:Arial,sans-serif; background:#f4f6f9; padding:20px;'>
        <div style='max-width:500px; margin:0 auto; background:white; border-radius:10px; padding:30px; box-shadow:0 2px 10px rgba(0,0,0,0.1);'>
            <div style='text-align:center; margin-bottom:20px;'>
                <h2 style='color:#1e3a5f;'>📊 " . SITE_NAME . "</h2>
            </div>
            $body
            <hr style='border:none; border-top:1px solid #eee; margin:20px 0;'>
            <p style='font-size:12px; color:#999; text-align:center;'>Bu e-posta otomatik olarak gönderilmiştir.</p>
        </div>
    </body>
    </html>";

    // XAMPP'ta mail çalışmayabilir, log'a yazalım
    $logDir = __DIR__ . '/../mail_logs';
    if (!is_dir($logDir)) mkdir($logDir, 0777, true);

    $logFile = $logDir . '/mail_' . date('Y-m-d_H-i-s') . '_' . rand(1000,9999) . '.html';
    file_put_contents($logFile, "TO: $to\nSUBJECT: $subject\n\n$htmlBody");

    // Gerçek mail göndermeyi dene
    $sent = @mail($to, $subject, $htmlBody, $headers);

    return true; // Log dosyasına her durumda yazıldı
}

// ============================================================
// FLASH MESAJ SİSTEMİ (PRG Pattern — Geri Tuşu Hatası Çözümü)
// ============================================================
// POST işleminden sonra session'a mesaj yazıp redirect ederiz.
// Hedef sayfa flash mesajı okur ve session'dan temizler.
// Böylece tarayıcıda geri tuşu basılınca POST tekrar gönderilmez
// ve "Yeniden Form Gönderme İşlemini Onayla" hatası oluşmaz.

/**
 * Flash mesaj ayarla (success/error/warning/info)
 */
function setFlash($type, $message) {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!isset($_SESSION['_flash'])) $_SESSION['_flash'] = [];
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Flash mesajları al ve session'dan temizle
 */
function getFlashes() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    $flashes = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $flashes;
}

/**
 * Flash mesajları HTML olarak yazdır (header.php veya sayfada çağırılır)
 */
function renderFlashes() {
    $flashes = getFlashes();
    if (empty($flashes)) return '';

    $typeMap = [
        'success' => 'success',
        'error'   => 'danger',
        'danger'  => 'danger',
        'warning' => 'warning',
        'info'    => 'info',
    ];

    $html = '';
    foreach ($flashes as $f) {
        $cls = $typeMap[$f['type']] ?? 'info';
        $msg = $f['message']; // HTML içerebilir (örn. linkli mesaj)
        $html .= '<div class="alert alert-' . $cls . ' alert-dismissible fade show" role="alert">';
        $html .= $msg;
        $html .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Kapat"></button>';
        $html .= '</div>';
    }
    return $html;
}

/**
 * Belirtilen sayfaya redirect et (PRG pattern)
 * Form işlendikten sonra çağrılmalı. Daha önce gönderilmiş output varsa
 * buffer'ı temizler (index.php'de ob_start() var).
 */
function redirectTo($page, $params = []) {
    // Buffered output'u at — Location header'ı engellememeli
    while (ob_get_level() > 0) ob_end_clean();
    $url = url($page, $params);

    // Headers henüz gönderilmediyse normal HTTP redirect
    if (!headers_sent()) {
        header('Location: ' . $url);
        exit;
    }

    // Headers gönderildiyse (output buffer kapalı olabilir) JS + meta fallback
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
    echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url) . '">';
    echo '<title>Yönlendiriliyor...</title></head><body>';
    echo '<script>location.replace(' . json_encode($url) . ');</script>';
    echo '<p>Yönlendiriliyor... <a href="' . htmlspecialchars($url) . '">Tıklayın</a></p>';
    echo '</body></html>';
    exit;
}

getDB();

// =============================================
// MASTER GÜVENLİK KATMANI ENTEGRASYONU
// =============================================
define('CONFIG_LOADED', true);
require_once __DIR__ . '/security.php';
bootSecurityLayer();

// =============================================
// NAVIGATION HELPER (Akıllı Geri Dön)
// =============================================
require_once __DIR__ . '/nav_helper.php';

// =============================================
// STOK YARDIMCILARI (ağırlıklı ortalama maliyet vb.)
// =============================================
require_once __DIR__ . '/stok_helper.php';

// =============================================
// PLASİYER PRİM MODÜLÜ
// =============================================
require_once __DIR__ . '/plasiyer_helper.php';

// =============================================
// KREDİ KARTI TAKİP MODÜLÜ
// =============================================
require_once __DIR__ . '/kredi_karti_helper.php';

// =============================================
// ALIŞ FATURASI XML İÇE AKTARMA MODÜLÜ
// =============================================
require_once __DIR__ . '/ice_aktar_helper.php';
?>
