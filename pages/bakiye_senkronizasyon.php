<?php
/**
 * Bakiye Senkronizasyon Scripti
 * Tüm kasa ve cari bakiyelerini gerçek hareket kayıtlarına göre yeniden hesaplar.
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Bu sayfaya erişim yetkiniz yok.</div>'; return; }

$db = getDB();
$mesaj = '';
$hata  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['islem'] ?? '') === 'senkronize') {
    checkCSRF();

    try {
        $db->beginTransaction();
        $kasaCount = 0;
        $cariCount = 0;

        // Hesaplama mantığını burada tekrar yazmak yerine tek güvenilir kaynağı (config.php'deki
        // updateKasaBakiye()/updateCariBakiye()) çağırıyoruz — ikisi arasında sessizce sapma riski
        // olmasın diye. Tüm işlem tek transaction içinde: yarıda bir hata olursa hiçbiri kalıcı olmaz.
        $kasalar = $db->query("SELECT id FROM kasalar")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($kasalar as $k_id) {
            updateKasaBakiye((int)$k_id);
            $kasaCount++;
        }

        $cariler = $db->query("SELECT id FROM cariler")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($cariler as $c_id) {
            updateCariBakiye((int)$c_id);
            $cariCount++;
        }

        $db->commit();
        $mesaj = "✅ Tamamlandı! $kasaCount kasa ve $cariCount carinin bakiyeleri yeniden hesaplandı.";

    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $hata = "Hata: " . $e->getMessage() . " (hiçbir bakiye değiştirilmedi, işlem tamamen geri alındı)";
    }
}
?>

<?php if ($mesaj): ?>
<div class="alert alert-success">
    <i class="fas fa-check-circle"></i> <?= htmlspecialchars($mesaj) ?>
</div>
<?php endif; ?>

<?php if ($hata): ?>
<div class="alert alert-danger">
    <i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($hata) ?>
</div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-header bg-primary text-white">
        <h4 class="mb-0"><i class="fas fa-sync-alt"></i> Veritabanı Bakiye Senkronizasyonu</h4>
    </div>
    <div class="card-body">
        <div class="alert alert-warning mb-4">
            <h5><i class="fas fa-info-circle"></i> Bu araç ne işe yarar?</h5>
            <p class="mb-1">Geçmişe dönük işlem yapıldıysa ya da bakiyeler tutarsız görünüyorsa, bu araç:</p>
            <ul class="mb-0">
                <li>Tüm <strong>Kasa</strong> bakiyelerini ve ekstre satır bakiyelerini kronolojik olarak yeniden hesaplar.</li>
                <li>Tüm <strong>Cari</strong> bakiyelerini, o cariye ait borç/alacak toplamından hesaplar.</li>
            </ul>
        </div>

        <form method="POST" class="text-center">
            <?= csrfField() ?>
            <input type="hidden" name="islem" value="senkronize">
            <button type="submit" class="btn btn-danger btn-lg px-5"
                onclick="return confirm('Tüm bakiyeler yeniden hesaplanacak. Devam edilsin mi?');">
                <i class="fas fa-tools"></i> Bakiyeleri Senkronize Et
            </button>
        </form>

        <div class="mt-3 text-center">
            <a href="<?= url('dashboard') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="fas fa-home"></i> Ana Sayfaya Dön
            </a>
        </div>
    </div>
</div>
