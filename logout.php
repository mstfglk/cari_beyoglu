<?php
session_start();
require_once 'includes/config.php';

if (isLoggedIn()) {
    logActivity('logout', 'Kullanıcı çıkış yaptı');
}

// Session'ı tamamen temizle
$_SESSION = [];

// Session cookie'sini sil
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

session_destroy();

header('Location: login.php?logout=1');
exit;
?>