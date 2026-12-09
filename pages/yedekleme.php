<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Bu sayfaya sadece yönetici erişebilir.</div>'; return; }

$db = getDB();
$backupDir = __DIR__ . '/../backups';
$mesaj = ''; $hata = '';

// Yedek indir
if (!empty($_GET['indir'])) {
    $dosyaAd = basename(clean($_GET['indir']));
    $tamYol = $backupDir . '/' . $dosyaAd;
    if (file_exists($tamYol) && strpos($dosyaAd, '..') === false) {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $dosyaAd . '"');
        header('Content-Length: ' . filesize($tamYol));
        readfile($tamYol);
        exit;
    } else {
        $hata = 'Dosya bulunamadı.';
    }
}

// Yedek sil
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sil') {
    checkCSRF();
    $dosyaAd = basename(clean($_POST['dosya'] ?? ''));
    $tamYol = $backupDir . '/' . $dosyaAd;
    if (file_exists($tamYol) && strpos($dosyaAd, '..') === false) {
        @unlink($tamYol);
        logActivity('yedek_sil', "Yedek silindi: $dosyaAd");
        setFlash('success', 'Yedek silindi: ' . htmlspecialchars($dosyaAd));
        redirectTo('yedekleme');
    }
}

// Manuel yedek tetikleme
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'manuel_yedek') {
    checkCSRF();
    // Yedek script'ini doğrudan çağır
    $scriptYolu = __DIR__ . '/../backup_db.php';
    if (file_exists($scriptYolu)) {
        // Output yakala
        ob_start();
        $oldSapi = PHP_SAPI;
        // Web'de çağrıldığında token isteyecek, ama biz CLI gibi yapamayız
        // Bunun yerine ana mantığı burada tekrar çalıştır
        try {
            $bDir = __DIR__ . '/../backups';
            if (!is_dir($bDir)) @mkdir($bDir, 0755, true);

            $dosyaAd = DB_NAME . '_' . date('Y-m-d_H-i') . '_manuel.sql';
            $dosyaYolu = $bDir . '/' . $dosyaAd;

            $sql = "-- Manuel Yedek\n-- Tarih: " . date('Y-m-d H:i:s') . "\n\n";
            $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

            $tablolar = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tablolar as $tablo) {
                $sql .= "DROP TABLE IF EXISTS `$tablo`;\n";
                $createRow = $db->query("SHOW CREATE TABLE `$tablo`")->fetch();
                $sql .= $createRow['Create Table'] . ";\n\n";

                $rows = $db->query("SELECT * FROM `$tablo`")->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($rows)) {
                    $cols = array_keys($rows[0]);
                    $colsList = '`' . implode('`,`', $cols) . '`';
                    $sql .= "INSERT INTO `$tablo` ($colsList) VALUES\n";
                    $valueRows = [];
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($row as $val) {
                            $values[] = is_null($val) ? 'NULL' : $db->quote($val);
                        }
                        $valueRows[] = '(' . implode(',', $values) . ')';
                    }
                    $sql .= implode(",\n", $valueRows) . ";\n";
                }
            }
            $sql .= "\nSET FOREIGN_KEY_CHECKS = 1;\n";

            file_put_contents($dosyaYolu, $sql);

            // GZ ile sıkıştır
            if (function_exists('gzopen')) {
                $gzYolu = $dosyaYolu . '.gz';
                $fp = fopen($dosyaYolu, 'rb');
                $gz = gzopen($gzYolu, 'wb9');
                while (!feof($fp)) gzwrite($gz, fread($fp, 8192));
                fclose($fp);
                gzclose($gz);
                unlink($dosyaYolu);
                $dosyaAd = basename($gzYolu);
            }

            logActivity('yedek_manuel', "Manuel yedek alındı: $dosyaAd");
            setFlash('success', '<i class="fas fa-check-circle"></i> Yedek başarıyla alındı: <strong>' . htmlspecialchars($dosyaAd) . '</strong>');
        } catch (Exception $e) {
            setFlash('error', 'Yedek alınamadı: ' . htmlspecialchars($e->getMessage()));
        }
        ob_end_clean();
        redirectTo('yedekleme');
    }
}

// Yedek listesi
// NOT: DB_NAME'e göre değil, tüm *.sql* dosyalarına göre filtrelenir —
// DB_NAME zaman içinde değiştiğinde (ör. veritabanı adı yeniden adlandırıldığında)
// eski yedekler listeden kaybolmasın diye.
$yedekler = [];
if (is_dir($backupDir)) {
    foreach (glob($backupDir . '/*.sql*') as $f) {
        $yedekler[] = [
            'ad'     => basename($f),
            'boyut'  => filesize($f),
            'tarih'  => filemtime($f),
        ];
    }
    usort($yedekler, function($a, $b) { return $b['tarih'] - $a['tarih']; });
}

// Toplam boyut
$toplamBoyut = array_sum(array_column($yedekler, 'boyut'));

// Cron çalıştı mı? son yedek tarihine bak
$sonYedek = !empty($yedekler) ? $yedekler[0]['tarih'] : 0;
$sonYedekSaat = $sonYedek ? round((time() - $sonYedek) / 3600, 1) : 999;
?>

<h2 class="mb-3"><i class="fas fa-database"></i> Veritabanı Yedekleme</h2>

<!-- DURUM KARTI -->
<div class="row mb-3">
    <div class="col-md-4">
        <div class="card border-primary">
            <div class="card-body text-center">
                <h6 class="text-muted">Toplam Yedek</h6>
                <h3 class="text-primary"><?= count($yedekler) ?></h3>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-info">
            <div class="card-body text-center">
                <h6 class="text-muted">Disk Kullanımı</h6>
                <h3 class="text-info"><?= number_format($toplamBoyut/1024, 1) ?> KB</h3>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-<?= $sonYedekSaat < 24 ? 'success' : 'warning' ?>">
            <div class="card-body text-center">
                <h6 class="text-muted">Son Yedek</h6>
                <h3 class="text-<?= $sonYedekSaat < 24 ? 'success' : 'warning' ?>">
                    <?= $sonYedek ? round($sonYedekSaat, 1) . ' sa önce' : 'Yok' ?>
                </h3>
            </div>
        </div>
    </div>
</div>

<!-- BİLGİLENDİRME -->
<div class="alert alert-info">
    <h6><i class="fas fa-info-circle"></i> Otomatik Yedekleme Nasıl Çalışır?</h6>
    <ul class="mb-2">
        <li>Cron job ile <strong>her gün öğlen 12:00 ve akşam 18:00'da</strong> otomatik yedek alınır</li>
        <li>Yedekler <code>.gz</code> formatında sıkıştırılır (yer kazanımı ~%80)</li>
        <li><strong>30 günden eski</strong> yedekler otomatik silinir</li>
        <li>Yedek klasörü web'e kapalıdır (sadece bu sayfadan indirilebilir)</li>
    </ul>
    <strong>Cron kurulumu:</strong> <code>/backup_db.php</code> dosyasının başındaki yorum satırlarını oku.
</div>

<!-- MANUEL YEDEK -->
<div class="card mb-3">
    <div class="card-body">
        <form method="POST" onsubmit="return confirm('Şu anda manuel bir yedek oluşturulacak. Devam edilsin mi?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="manuel_yedek">
            <button type="submit" class="btn btn-success btn-lg">
                <i class="fas fa-download"></i> Şimdi Yedek Al
            </button>
            <span class="ms-2 text-muted">Manuel olarak şu anki veritabanı durumunun yedeğini al</span>
        </form>
    </div>
</div>

<!-- YEDEK LİSTESİ -->
<div class="card">
    <div class="card-header bg-dark text-white"><h6 class="mb-0"><i class="fas fa-history"></i> Yedek Geçmişi</h6></div>
    <div class="card-body p-0">
        <?php if (empty($yedekler)): ?>
            <div class="alert alert-warning m-3 mb-0">
                <i class="fas fa-exclamation-triangle"></i> Henüz yedek alınmamış. Yukarıdaki "Şimdi Yedek Al" butonuna basabilir veya cron job'u yapılandırabilirsiniz.
            </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Dosya Adı</th>
                        <th>Tarih</th>
                        <th class="text-end">Boyut</th>
                        <th class="text-center">İşlemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($yedekler as $y): ?>
                    <?php
                    $manuel = strpos($y['ad'], '_manuel') !== false;
                    $gun = (time() - $y['tarih']) / 86400;
                    ?>
                    <tr>
                        <td>
                            <i class="fas fa-file-archive text-secondary"></i>
                            <code><?= htmlspecialchars($y['ad']) ?></code>
                            <?php if ($manuel): ?>
                                <span class="badge bg-info ms-1">Manuel</span>
                            <?php else: ?>
                                <span class="badge bg-success ms-1">Otomatik</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= date('d.m.Y H:i', $y['tarih']) ?>
                            <small class="d-block text-muted"><?= round($gun, 1) ?> gün önce</small>
                        </td>
                        <td class="text-end">
                            <?php
                            $kb = $y['boyut'] / 1024;
                            echo $kb < 1024 ? number_format($kb, 1) . ' KB' : number_format($kb/1024, 2) . ' MB';
                            ?>
                        </td>
                        <td class="text-center">
                            <a href="?page=yedekleme&indir=<?= urlencode($y['ad']) ?>" class="btn btn-sm btn-primary">
                                <i class="fas fa-download"></i> İndir
                            </a>
                            <button type="button" class="btn btn-sm btn-danger" onclick="yedekSil('<?= htmlspecialchars($y['ad'], ENT_QUOTES) ?>')">
                                <i class="fas fa-trash"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="dosya" id="silDosya">
</form>

<script>
function yedekSil(ad) {
    if (confirm('"' + ad + '" yedeği silinecek. Bu işlem geri alınamaz. Emin misin?')) {
        document.getElementById('silDosya').value = ad;
        document.getElementById('silForm').submit();
    }
}
</script>
