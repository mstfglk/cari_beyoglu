<?php
/**
 * ============================================================
 * MASTER GÜVENLİK KATMANI — Global Koruma
 * ============================================================
 *
 * Bu dosya, mevcut dosyalara DOKUNMADAN tüm POST formlarına
 * koruma uygular. config.php'nin sonunda otomatik çağrılır.
 *
 * Korumalar:
 *   1) Çift Submit Engelleme (Idempotency)
 *   2) Rate Limiting (saniye başına POST sınırı)
 *   3) Form Token Expiration
 *   4) Auto Logout (idle timeout)
 *   5) IP/User-Agent fingerprint kontrolü (session hijack koruması)
 *   6) Suspicious activity logging
 *
 * KULLANIM:
 *   - Hiçbir şey değiştirmene gerek yok
 *   - config.php sonunda otomatik aktif olur
 *   - Form sayfalarında: <?= csrfField() ?> yanında <?= idempotencyField() ?>
 *   - JS guard otomatik enjekte edilir (footer'da)
 * ============================================================
 */

if (!defined('APP_LOADED') && !defined('CONFIG_LOADED')) {
    http_response_code(403);
    die('Doğrudan erişim yasak.');
}

// ============================================================
// 1) IDEMPOTENCY — ÇİFT SUBMIT KORUMASI
// ============================================================

/**
 * Form'a eklenecek gizli alan — sayfa yüklendiğinde benzersiz token üretir
 */
function idempotencyField() {
    if (session_status() === PHP_SESSION_NONE) session_start();

    $token = bin2hex(random_bytes(16));

    if (!isset($_SESSION['_idem_tokens'])) {
        $_SESSION['_idem_tokens'] = [];
    }

    // Eski token'ları temizle (1 saatten eski)
    $kesim = time() - 3600;
    $_SESSION['_idem_tokens'] = array_filter($_SESSION['_idem_tokens'], function($t) use ($kesim) {
        return ($t['olusma'] ?? 0) > $kesim;
    });

    // Maksimum 50 token tut (DOS koruması)
    if (count($_SESSION['_idem_tokens']) > 50) {
        $_SESSION['_idem_tokens'] = array_slice($_SESSION['_idem_tokens'], -25, null, true);
    }

    $_SESSION['_idem_tokens'][$token] = [
        'olusma'      => time(),
        'kullanildi'  => false,
    ];

    return '<input type="hidden" name="_idem_token" value="' . htmlspecialchars($token) . '">';
}

/**
 * Token geçerli ve kullanılmamış mı? (POST işlerken çağrılır)
 * False dönerse: bu form daha önce gönderilmiş — yeni kayıt YAPMA
 */
function checkIdempotency() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    $token = $_POST['_idem_token'] ?? '';

    if (!$token) return false;
    if (!isset($_SESSION['_idem_tokens'][$token])) return false;
    if ($_SESSION['_idem_tokens'][$token]['kullanildi']) return false;

    $_SESSION['_idem_tokens'][$token]['kullanildi'] = true;
    $_SESSION['_idem_tokens'][$token]['kullanim_zamani'] = time();
    return true;
}

/**
 * Global idempotency kontrolü — config.php'nin sonunda otomatik çalışır.
 *
 * Bu fonksiyon, tüm POST formlarına eklenmiş idempotency token'ı kontrol eder.
 * Eğer form mükerrer gönderilmişse session'a flag koyar; form sayfası bu flag'i
 * kontrol ederek INSERT yapmadan flash mesaj+redirect yapabilir.
 *
 * Ancak en güvenli yol: form sayfasında checkIdempotency() çağrısı.
 * Bu nedenle global olarak FLAG koyuyoruz, sayfa kontrol etsin.
 */
function globalIdempotencyGuard() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    if (empty($_POST['_idem_token'])) {
        // Token yoksa eski/legacy form — geçmesine izin ver, ama logla
        $_SESSION['_idem_status'] = 'no_token';
        return;
    }
    // Token varsa, kullanılmış mı kontrol et (ama tüketme — sayfanın işi)
    $token = $_POST['_idem_token'];
    if (isset($_SESSION['_idem_tokens'][$token]) && $_SESSION['_idem_tokens'][$token]['kullanildi']) {
        $_SESSION['_idem_status'] = 'duplicate';
    } else {
        $_SESSION['_idem_status'] = 'fresh';
    }
}

// ============================================================
// 2) RATE LIMITING — DAKİKADA POST SAYISI SINIRI
// ============================================================

/**
 * Bir kullanıcının dakikada kaç POST gönderebileceğini sınırla.
 * Brute force, scraping, otomatik istek saldırılarına karşı koruma.
 *
 * Limit: dakikada 30 POST (normal kullanıcı için bol bol yeter)
 */
function rateLimitCheck() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;
    if (session_status() === PHP_SESSION_NONE) session_start();

    if (!isset($_SESSION['_rate_log'])) $_SESSION['_rate_log'] = [];

    $now = time();
    // 60 saniye geri at
    $_SESSION['_rate_log'] = array_filter($_SESSION['_rate_log'], function($t) use ($now) {
        return ($now - $t) < 60;
    });

    if (count($_SESSION['_rate_log']) >= 30) {
        // Çok hızlı — engelle
        http_response_code(429); // Too Many Requests
        die('<div style="font-family:Arial;max-width:600px;margin:50px auto;padding:30px;background:#fff3cd;border:1px solid #ffc107;border-radius:8px;">
            <h3 style="color:#856404;">⏱️ Çok Hızlı İstek</h3>
            <p>Çok kısa süre içinde çok fazla işlem yaptınız. Sistem güvenliği için bir dakika bekleyin.</p>
            <p><a href="javascript:history.back()" style="background:#007bff;color:white;padding:8px 16px;border-radius:4px;text-decoration:none;">← Geri Dön</a></p>
        </div>');
    }

    $_SESSION['_rate_log'][] = $now;
    return true;
}

// ============================================================
// 3) SESSION HIJACK KORUMASI — IP/UA FINGERPRINT
// ============================================================

/**
 * Session'ın IP ve User-Agent fingerprint'ini kaydet/kontrol et.
 * Eğer kullanıcı login olduktan sonra IP/UA değişirse → potansiyel session hijack.
 * Bu durumda otomatik logout.
 */
function sessionFingerprint() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) return; // Henüz login değil

    $currentFingerprint = hash('sha256',
        ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' .
        ($_SERVER['REMOTE_ADDR'] ?? '')
    );

    if (empty($_SESSION['_fingerprint'])) {
        $_SESSION['_fingerprint'] = $currentFingerprint;
        return;
    }

    if (!hash_equals($_SESSION['_fingerprint'], $currentFingerprint)) {
        // Fingerprint değişti — şüpheli
        logSecurityEvent('fingerprint_mismatch', 'Session fingerprint değişti, otomatik logout');
        session_unset();
        session_destroy();
        // Login sayfasına yönlendir
        if (!headers_sent()) {
            header('Location: ' . appUrl('login.php?reason=security'));
            exit;
        }
    }
}

// ============================================================
// 4) AUTO LOGOUT — IDLE TIMEOUT
// ============================================================

/**
 * Belirli süre işlem yapılmazsa otomatik logout.
 * Varsayılan: 7 gün (604800 sn) — PWA modunda çıkış yapmasın diye.
 * Mobil POS ve API sayfalarında check tamamen atlanır (kesintisiz çalışsın).
 */
function autoLogoutCheck($maxIdleSeconds = 604800) {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) return;

    // Mobil POS ve API'lerde idle check atla — PWA'da telefon uykuya girince çıkış olmasın
    $sayfa = $_GET['page'] ?? '';
    if ($sayfa === 'mobil_pos' || strpos($sayfa, 'api_') === 0) {
        $_SESSION['_last_activity'] = time();
        return;
    }

    $now = time();
    if (!isset($_SESSION['_last_activity'])) {
        $_SESSION['_last_activity'] = $now;
        return;
    }

    $idle = $now - $_SESSION['_last_activity'];
    if ($idle > $maxIdleSeconds) {
        logSecurityEvent('auto_logout', "Idle $idle sn — otomatik logout");
        session_unset();
        session_destroy();
        if (!headers_sent()) {
            header('Location: ' . appUrl('login.php?reason=timeout'));
            exit;
        }
    }

    $_SESSION['_last_activity'] = $now;
}

// ============================================================
// 5) FORM SUBMIT YAVAŞLIĞINI YAKALA (CAPTCHA-LITE)
// ============================================================

/**
 * Forma yüklenme zamanı atar (gizli). POST geldiğinde:
 *   - Form 2 saniyeden hızlı submit edildiyse → BOT şüphesi
 *   - 4 saatten yavaş → eskimiş form (yeniden yükle)
 */
function formTimestampField() {
    return '<input type="hidden" name="_ts" value="' . time() . '">';
}

function checkFormTimestamp() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;
    $ts = (int)($_POST['_ts'] ?? 0);
    $now = time();

    // Eğer _ts yoksa eski form, geçmesine izin ver (legacy uyumluluk)
    if ($ts === 0) return true;

    $diff = $now - $ts;
    if ($diff < 1) {
        // 1 saniyeden kısa = bot
        logSecurityEvent('bot_suspicious', "Form $diff sn'de submit edildi");
        return false;
    }
    if ($diff > 14400) {
        // 4 saatten yaşlı form
        return false;
    }
    return true;
}

// ============================================================
// 6) GÜVENLİK OLAYI LOGLAMA
// ============================================================

/**
 * Güvenlikle ilgili şüpheli olayları ayrı bir log dosyasına yazar
 */
function logSecurityEvent($event, $detail = '') {
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) @mkdir($logDir, 0755, true);

    $line = sprintf(
        "[%s] [%s] User:%s IP:%s UA:%s URL:%s | %s\n",
        date('Y-m-d H:i:s'),
        $event,
        $_SESSION['username'] ?? 'guest',
        $_SERVER['REMOTE_ADDR'] ?? '-',
        substr($_SERVER['HTTP_USER_AGENT'] ?? '-', 0, 100),
        $_SERVER['REQUEST_URI'] ?? '-',
        $detail
    );
    @file_put_contents($logDir . '/security_' . date('Y-m-d') . '.log', $line, FILE_APPEND);

    // activity_log tablosuna da yaz (varsa)
    if (function_exists('logActivity')) {
        try { logActivity('SEC_' . $event, $detail); } catch (Exception $e) {}
    }
}

// ============================================================
// 7) DB DUPLICATE DETECTOR (Aynı cari+tutar+1dk içinde)
// ============================================================

function detectDuplicateRecord(PDO $db, $tablo, $cari_id, $tutar, $sn = 60) {
    $tablo = preg_replace('/[^a-z_]/i', '', $tablo);
    try {
        $st = $db->prepare("
            SELECT id, created_at, genel_toplam
            FROM `$tablo`
            WHERE cari_id = ?
              AND ABS(genel_toplam - ?) < 0.01
              AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)
              AND durum = 'aktif'
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $st->execute([$cari_id, $tutar, $sn]);
        $row = $st->fetch();
        return $row ? (int)$row['id'] : false;
    } catch (Exception $e) {
        return false;
    }
}

// ============================================================
// 8) JS GUARD — ÇİFT TIKLAMA + AUTO SAVE-DISABLE
// ============================================================

/**
 * Footer'a otomatik enjekte edilen JS.
 * - Tüm POST formlarında butonu submit'te kilitler
 * - Çift tıklama engeller
 * - Idle timer warning gösterir
 */
function injectGlobalJSGuard() {
    return <<<'HTML'
<script>
(function() {
    'use strict';

    // ============ FORM ÇİFT SUBMIT KORUMASI ============
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('form').forEach(function(form) {
            if ((form.method || '').toLowerCase() !== 'post') return;

            form.addEventListener('submit', function(e) {
                if (form.dataset.submitting === '1') {
                    e.preventDefault();
                    e.stopPropagation();
                    return false;
                }
                // Gönderim başka bir dinleyici tarafından iptal edildiyse (ör. "Emin misiniz?" → İptal)
                // formu KİLİTLEME; aksi halde kullanıcı 60 sn boyunca tekrar gönderemez.
                if (e.defaultPrevented) return;
                if (form.checkValidity && !form.checkValidity()) return true;

                form.dataset.submitting = '1';

                form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach(function(btn) {
                    btn.disabled = true;
                    btn.dataset.origText = btn.tagName === 'BUTTON' ? btn.innerHTML : btn.value;
                    if (btn.tagName === 'BUTTON') {
                        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Kaydediliyor...';
                    } else {
                        btn.value = 'Kaydediliyor...';
                    }
                });

                document.querySelectorAll('a.btn').forEach(function(a) {
                    a.style.pointerEvents = 'none';
                    a.style.opacity = '0.5';
                });

                // 60 sn sonra geri aç (kullanıcı hata durumunda tekrar denemek isteyebilir)
                setTimeout(function() {
                    form.dataset.submitting = '';
                    form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]').forEach(function(btn) {
                        btn.disabled = false;
                        if (btn.dataset.origText) {
                            if (btn.tagName === 'BUTTON') btn.innerHTML = btn.dataset.origText;
                            else btn.value = btn.dataset.origText;
                        }
                    });
                    document.querySelectorAll('a.btn').forEach(function(a) {
                        a.style.pointerEvents = '';
                        a.style.opacity = '';
                    });
                }, 60000);
            });

            // 1.5 saniye içinde çift tıklama engelleme
            form.querySelectorAll('button[type="submit"]').forEach(function(btn) {
                var lastClick = 0;
                btn.addEventListener('click', function(e) {
                    var now = Date.now();
                    if (now - lastClick < 1500) {
                        e.preventDefault(); e.stopPropagation();
                        return false;
                    }
                    lastClick = now;
                });
            });
        });

        // BFCache (back/forward cache) — sayfa geri alınırsa form'u sıfırla
        window.addEventListener('pageshow', function(event) {
            if (event.persisted) {
                document.querySelectorAll('form').forEach(function(form) {
                    form.dataset.submitting = '';
                    form.querySelectorAll('button[type="submit"]').forEach(function(btn) {
                        btn.disabled = false;
                        if (btn.dataset.origText) btn.innerHTML = btn.dataset.origText;
                    });
                });
            }
        });
    });
})();
</script>
HTML;
}

// ============================================================
// 9) BOOTSTRAP — config.php'nin sonundan çağrılır
// ============================================================

/**
 * Tüm güvenlik katmanlarını sırayla çalıştırır.
 * Sadece login olmuş kullanıcılar için çalışır.
 */
function bootSecurityLayer() {
    // Login sayfaları için atla
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (in_array($script, ['login.php', 'logout.php', 'sifremi_unuttum.php', 'backup_db.php'], true)) {
        return;
    }

    // Sıraya dikkat — bazıları logout yapabilir
    sessionFingerprint();        // 1. Önce hijack kontrolü
    autoLogoutCheck();            // 2. Sonra idle timeout
    rateLimitCheck();             // 3. Rate limit
    globalIdempotencyGuard();     // 4. Idempotency status set
}
