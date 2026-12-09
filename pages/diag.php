<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Sadece admin.</div>'; return; }

$db = getDB();
?>

<div class="alert alert-info">
    <i class="fas fa-stethoscope"></i> <strong>Sistem Tanı Sayfası</strong> — sorun varsa burası kontrol noktası.
</div>

<div class="card mb-3">
    <div class="card-header"><strong>PHP & Sunucu</strong></div>
    <div class="card-body">
        <table class="table table-sm">
            <tr><th width="250">PHP Sürümü</th><td><?= PHP_VERSION ?></td></tr>
            <tr><th>display_errors</th><td><?= ini_get('display_errors') ?: '0 (kapalı — production)' ?></td></tr>
            <tr><th>error_reporting</th><td><?= ini_get('error_reporting') ?></td></tr>
            <tr><th>output_buffering</th><td><?= ini_get('output_buffering') ?: '0 (KAPALI)' ?>
                <?php if (!ini_get('output_buffering')): ?>
                    <span class="badge bg-danger">DİKKAT</span>
                    <small class="text-danger d-block">Kapalıysa redirect'ler bozulabilir.</small>
                <?php endif; ?>
            </td></tr>
            <tr><th>memory_limit</th><td><?= ini_get('memory_limit') ?></td></tr>
            <tr><th>max_execution_time</th><td><?= ini_get('max_execution_time') ?> sn</td></tr>
            <tr><th>Sunucu Saati</th><td><?= date('Y-m-d H:i:s') ?></td></tr>
            <tr><th>Session ID</th><td><?= session_id() ?: 'yok' ?></td></tr>
            <tr><th>Mevcut Kullanıcı</th><td><?= htmlspecialchars($_SESSION['full_name'] ?? '?') ?> (<?= htmlspecialchars($_SESSION['role'] ?? '?') ?>)</td></tr>
        </table>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><strong>Veritabanı Tabloları</strong></div>
    <div class="card-body">
        <?php
        $beklenenTablolar = ['users','cariler','hareketler','stok','stok_kategoriler','stok_hareketler',
            'faturalar','fatura_kalemler','satis_fisleri','satis_fis_kalemler','teklifler','teklif_kalemler',
            'sevkler','sevk_kalemler','firma_ayarlar','activity_log',
            'kasalar','kasa_hareketler','stok_sayim','stok_sayim_detay'];
        $mevcut = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        ?>
        <div class="row">
        <?php foreach ($beklenenTablolar as $t):
            $var = in_array($t, $mevcut);
            $sayi = $var ? $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() : '-'; ?>
            <div class="col-md-4 col-sm-6">
                <span class="badge bg-<?= $var?'success':'danger' ?>">
                    <?= $var?'✓':'✗' ?> <?= $t ?>
                </span>
                <small class="text-muted">(<?= $sayi ?> satır)</small>
            </div>
        <?php endforeach; ?>
        </div>
        <?php
        $eksik = array_diff($beklenenTablolar, $mevcut);
        if ($eksik): ?>
            <div class="alert alert-danger mt-3">
                <strong>Eksik tablolar:</strong> <?= implode(', ', $eksik) ?>
                <p class="mb-0 mt-2"><strong>Çözüm:</strong> Ana sayfaya gidip yenileyin (initDB tetiklenecek).</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><strong>Dosya Varlık Kontrolü</strong></div>
    <div class="card-body">
        <?php
        $beklenenDosyalar = [
            'pages/kasa_hareket_duzenle.php', 'pages/kasa_hareket_sil.php', 'pages/kasa_hareket_goruntule.php',
            'pages/stok_rapor.php', 'pages/stok_sayim.php', 'pages/stok_sayim_olustur.php',
            'pages/stok_sayim_duzenle.php', 'pages/stok_sayim_goruntule.php',
            'pages/export_envanter.php', 'pages/export_stok_hareket.php',
            'pages/export_cari_ekstre.php', 'pages/export_kasa_ekstre.php',
            // Yeni eklenen sayfalar (Tur 2 ve Tur 3)
            'pages/arac_gecmisi.php', 'pages/cari_karti.php', 'pages/toplu_whatsapp.php',
        ];
        ?>
        <div class="row">
        <?php foreach ($beklenenDosyalar as $d):
            $p = __DIR__ . '/../' . $d;
            $var = file_exists($p);
            $boyut = $var ? filesize($p) : 0;
        ?>
            <div class="col-md-6 mb-1">
                <span class="badge bg-<?= $var?'success':'danger' ?>"><?= $var?'✓':'✗' ?></span>
                <code><?= htmlspecialchars($d) ?></code>
                <small class="text-muted">(<?= $var?number_format($boyut).' byte':'YOK' ?>)</small>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><strong>PHP Eklentileri</strong></div>
    <div class="card-body">
        <?php $gerekli = ['pdo','pdo_mysql','mbstring','json','session','openssl','iconv']; ?>
        <?php foreach ($gerekli as $e):
            $var = extension_loaded($e); ?>
            <span class="badge bg-<?= $var?'success':'danger' ?> me-2"><?= $var?'✓':'✗' ?> <?= $e ?></span>
        <?php endforeach; ?>
    </div>
</div>

<div class="card">
    <div class="card-header"><strong>Hızlı İşlem Testleri</strong></div>
    <div class="card-body">
        <p>Sorun yaşanan sayfaları direkt linklerle dene:</p>
        <?php
        $ilkKasa = $db->query("SELECT id FROM `kasalar` WHERE is_active=1 LIMIT 1")->fetchColumn();
        $ilkSayim = $db->query("SELECT id FROM `stok_sayim` ORDER BY id DESC LIMIT 1")->fetchColumn();
        $ilkHareket = $db->query("SELECT id FROM `kasa_hareketler` ORDER BY id DESC LIMIT 1")->fetchColumn();
        ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($ilkKasa): ?>
                <a href="<?= url('kasa_ekstre', ['id'=>$ilkKasa]) ?>" class="btn btn-sm btn-outline-primary">Kasa Ekstre (id=<?= $ilkKasa ?>)</a>
                <a href="<?= url('kasa_duzenle', ['id'=>$ilkKasa]) ?>" class="btn btn-sm btn-outline-primary">Kasa Düzenle (id=<?= $ilkKasa ?>)</a>
            <?php endif; ?>
            <?php if ($ilkHareket): ?>
                <a href="<?= url('kasa_hareket_duzenle', ['id'=>$ilkHareket]) ?>" class="btn btn-sm btn-outline-warning">Hareket Düzenle (id=<?= $ilkHareket ?>)</a>
            <?php endif; ?>
            <?php if ($ilkSayim): ?>
                <a href="<?= url('stok_sayim_duzenle', ['id'=>$ilkSayim]) ?>" class="btn btn-sm btn-outline-warning">Sayım Düzenle (id=<?= $ilkSayim ?>)</a>
                <a href="<?= url('stok_sayim_goruntule', ['id'=>$ilkSayim]) ?>" class="btn btn-sm btn-outline-info">Sayım Görüntüle (id=<?= $ilkSayim ?>)</a>
            <?php endif; ?>
            <a href="<?= url('stok_rapor') ?>" class="btn btn-sm btn-outline-success">Stok Rapor</a>
        </div>

        <hr>
        <p class="mb-2"><strong>Eğer bir sayfa boş geliyorsa:</strong></p>
        <ol>
            <li>Tarayıcıda <kbd>Ctrl+U</kbd> ile kaynak görüntüle</li>
            <li>HTML'in sonunda PHP hata mesajı veya <code>&lt;br /&gt;&lt;b&gt;Warning&lt;/b&gt;</code> var mı bak</li>
            <li>Yoksa hosting cPanel'de error_log'a bak</li>
            <li>Geri bildirim olarak hata mesajını gönder</li>
        </ol>
    </div>
</div>
