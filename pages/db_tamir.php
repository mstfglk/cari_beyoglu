<?php
/**
 * Veritabanı Tamir Sayfası
 * Eksik sütunları güvenli şekilde ekler (mevcut kayıtları etkilemez)
 * URL: /db_tamir
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Sadece yönetici.</div>'; return; }

$db = getDB();

// İşlem varsa çalıştır
$sonuclar = [];
$hatalar = [];

if (($_POST['islem'] ?? '') === 'tamir' && checkCSRF($_POST['csrf_token'] ?? '')) {
    // stok tablosuna eklenmesi gereken sütunlar
    $eklenecekler = [
        'stok' => [
            'barkod' => "ALTER TABLE stok ADD COLUMN barkod VARCHAR(50) DEFAULT NULL",
            'resim' => "ALTER TABLE stok ADD COLUMN resim VARCHAR(200) DEFAULT NULL",
        ],
    ];

    foreach ($eklenecekler as $tablo => $sutunlar) {
        // Mevcut sütunları al
        try {
            $mevcut = array_column($db->query("SHOW COLUMNS FROM $tablo")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } catch (Exception $e) {
            $hatalar[] = "$tablo tablosuna erişilemiyor: " . $e->getMessage();
            continue;
        }

        foreach ($sutunlar as $sutun => $sql) {
            if (in_array($sutun, $mevcut, true)) {
                $sonuclar[] = "ℹ️ $tablo.$sutun zaten var (atlandı)";
            } else {
                try {
                    $db->exec($sql);
                    $sonuclar[] = "✅ $tablo.$sutun EKLENDİ";
                } catch (Exception $e) {
                    $hatalar[] = "❌ $tablo.$sutun eklenemedi: " . $e->getMessage();
                }
            }
        }
    }

    // Barkod indeksi ekle (arama hızlansın)
    try {
        $indexler = $db->query("SHOW INDEX FROM stok WHERE Column_name = 'barkod'")->fetchAll();
        if (empty($indexler)) {
            $db->exec("CREATE INDEX idx_barkod ON stok(barkod)");
            $sonuclar[] = "✅ stok.barkod index EKLENDİ";
        } else {
            $sonuclar[] = "ℹ️ stok.barkod index zaten var";
        }
    } catch (Exception $e) {
        // İndex hataya sebep olmasın
        $sonuclar[] = "⚠️ index kontrolü atlandı: " . $e->getMessage();
    }
}

// Mevcut durum kontrol
$durum = [];
try {
    $sutunlar = array_column($db->query("SHOW COLUMNS FROM stok")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $durum['stok_sutunlari'] = $sutunlar;
    $durum['barkod_var'] = in_array('barkod', $sutunlar);
    $durum['resim_var'] = in_array('resim', $sutunlar);
} catch (Exception $e) {
    $durum['hata'] = $e->getMessage();
}
?>

<h3 class="mb-3"><i class="fas fa-wrench text-warning"></i> Veritabanı Tamir</h3>

<?php if ($sonuclar): ?>
<div class="alert alert-success">
    <h6>İşlem Sonuçları:</h6>
    <?php foreach ($sonuclar as $s): ?>
        <div><?= htmlspecialchars($s) ?></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($hatalar): ?>
<div class="alert alert-danger">
    <h6>Hatalar:</h6>
    <?php foreach ($hatalar as $h): ?>
        <div><?= htmlspecialchars($h) ?></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header bg-info text-white">
        <i class="fas fa-database"></i> Stok Tablosu Durumu
    </div>
    <div class="card-body">
        <p><strong>Mevcut sütunlar:</strong> <?= isset($durum['stok_sutunlari']) ? implode(', ', $durum['stok_sutunlari']) : 'Hata!' ?></p>
        <p class="mb-0">
            <?php if ($durum['barkod_var'] ?? false): ?>
                <span class="badge bg-success">✅ barkod sütunu VAR</span>
            <?php else: ?>
                <span class="badge bg-danger">❌ barkod sütunu YOK — tamir gerekli!</span>
            <?php endif; ?>
            <?php if ($durum['resim_var'] ?? false): ?>
                <span class="badge bg-success">✅ resim sütunu VAR</span>
            <?php else: ?>
                <span class="badge bg-danger">❌ resim sütunu YOK — tamir gerekli!</span>
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if (!($durum['barkod_var'] ?? true) || !($durum['resim_var'] ?? true)): ?>
<div class="card mb-3">
    <div class="card-header bg-warning">
        <i class="fas fa-tools"></i> Otomatik Tamir
    </div>
    <div class="card-body">
        <p>Aşağıdaki butona bas — eksik sütunları güvenli şekilde ekler.</p>
        <ul>
            <li><strong>Mevcut ürünler:</strong> Etkilenmez, kaybolmaz</li>
            <li><strong>Yeni sütunlar:</strong> Varsayılan olarak NULL (boş)</li>
            <li><strong>Yedek:</strong> İşlem öncesi yedekleme önerilir</li>
        </ul>
        <form method="POST" onsubmit="return confirm('Emin misiniz? Veritabanında değişiklik yapılacak.');">
            <?= csrfField() ?>
            <input type="hidden" name="islem" value="tamir">
            <button type="submit" class="btn btn-warning btn-lg">
                <i class="fas fa-wrench"></i> Eksik Sütunları Ekle
            </button>
        </form>
    </div>
</div>
<?php else: ?>
<div class="alert alert-success">
    <i class="fas fa-check-circle"></i>
    <strong>Sistemin veritabanı yapısı tamam.</strong> Herhangi bir tamir gerekmiyor.
</div>
<?php endif; ?>

<a href="<?= url('mpos_diag') ?>" class="btn btn-outline-info">
    <i class="fas fa-arrow-left"></i> Teşhis Sayfasına Dön
</a>
