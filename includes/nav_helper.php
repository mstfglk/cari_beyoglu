<?php
/**
 * ============================================================
 * NAVIGATION HELPER — Akıllı Geri Dön Sistemi
 * ============================================================
 * MAĞARA ADAMI PROTOKOLÜ: Saf PHP, sıfır bağımlılık, session stack.
 *
 * KURULUM: config.php'nin SONUNA şu satırı ekle:
 *     require_once __DIR__ . '/nav_helper.php';
 *
 * KULLANIM:
 *   - Sayfa açılınca navPush() otomatik çağrılır (bu dosyanın sonunda)
 *   - Geri butonu için: <?= navBackButton() ?>
 *   - Manuel geri URL için: navBackUrl()
 * ============================================================
 */

if (!defined('APP_LOADED') && !defined('CONFIG_LOADED')) {
    return; // Direkt çağırma engelli
}

if (session_status() === PHP_SESSION_NONE) session_start();

/**
 * Mevcut URL'i navigasyon stack'ine ekle
 * Aynı sayfa tekrar geliyorsa (F5) eklenmez
 * POST istekleri stack'e yazılmaz (redirect sonrası GET yakalanır)
 */
function navPush() {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (!empty($_GET['fragment']) || !empty($_GET['indir']) || !empty($_GET['export'])) return;

    $currentUrl = $_SERVER['REQUEST_URI'] ?? '';
    if (!$currentUrl) return;

    // AJAX ve export sayfalarını atla
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (in_array($script, ['login.php', 'logout.php', 'sifremi_unuttum.php'], true)) return;

    if (!isset($_SESSION['_nav_stack'])) $_SESSION['_nav_stack'] = [];

    $stack = &$_SESSION['_nav_stack'];

    // Aynı URL üst üste gelirse ekleme (F5, hash değişimi)
    $sonUrl = end($stack);
    if ($sonUrl === $currentUrl) return;

    $stack[] = $currentUrl;

    // Stack'i 20 ile sınırla (bellek koruma)
    if (count($stack) > 20) {
        $stack = array_slice($stack, -20);
    }
}

/**
 * Bir önceki URL'i döndür (stack'te 2. sıradan sondan)
 * Yoksa varsayılan dashboard
 */
function navBackUrl($varsayilan = null) {
    $stack = $_SESSION['_nav_stack'] ?? [];
    // Son eleman şu anki sayfa, ondan öncekini istiyoruz
    if (count($stack) >= 2) {
        return $stack[count($stack) - 2];
    }
    return $varsayilan ?? url('dashboard');
}

/**
 * Geri butonunu render et
 * @param string|null $ozelUrl İstenirse belirli bir URL zorla
 * @param string $etiket Buton üzeri metin
 * @param string $sinif Ek CSS sınıfları
 */
function navBackButton($ozelUrl = null, $etiket = 'Geri', $sinif = 'btn-outline-secondary') {
    $url = $ozelUrl ?? navBackUrl();
    return '<a href="' . htmlspecialchars($url) . '" class="btn ' . htmlspecialchars($sinif) . '">
        <i class="fas fa-arrow-left"></i> ' . htmlspecialchars($etiket) . '
    </a>';
}

/**
 * Belirli bir sayfaya döndükten sonra ordan geri gelmek için işaretle
 * Örn: satis_fisleri sayfasından fis_goruntule'ye giderken çağır
 *      → görüntüleme sayfasında navBackButton() = satis_fisleri
 */
function navMarkOrigin($url = null) {
    $_SESSION['_nav_origin'] = $url ?? ($_SERVER['REQUEST_URI'] ?? '');
}

/**
 * navMarkOrigin ile işaretlenmiş kaynağa dönüş linki
 */
function navOriginBackButton($etiket = 'Geri', $sinif = 'btn-outline-secondary') {
    $url = $_SESSION['_nav_origin'] ?? navBackUrl();
    return '<a href="' . htmlspecialchars($url) . '" class="btn ' . htmlspecialchars($sinif) . '">
        <i class="fas fa-arrow-left"></i> ' . htmlspecialchars($etiket) . '
    </a>';
}

/**
 * Stack'i temizle (login/logout sonrası çağrılabilir)
 */
function navClear() {
    unset($_SESSION['_nav_stack']);
    unset($_SESSION['_nav_origin']);
}

// ============================================================
// OTOMATİK: Her sayfa yüklendiğinde stack'e ekle
// ============================================================
navPush();
