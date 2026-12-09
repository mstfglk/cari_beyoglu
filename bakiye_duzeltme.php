<?php
/**
 * ============================================================
 * BAKİYE DRIFT ONARIM ARACI — 2026_08_02 (web sürümü)
 * ============================================================
 * CLI gerektirmez. Bu dosyayı public_html'in KÖK dizinine
 * (backup_db.php ile aynı yere) yükleyip tarayıcıdan açmanız
 * yeterli, örn:
 *   https://SIZIN-SITENIZ/bakiye_duzeltme_2026_08_02.php
 *
 * Sadece giriş yapmış ADMIN kullanıcılar kullanabilir.
 * Önce her zaman DRY-RUN raporu gösterilir (hiçbir şey yazılmaz).
 * "Uygula" butonuna basmadan hiçbir değişiklik kaydedilmez.
 *
 * İşiniz bitince bu dosyayı sunucudan SİLMENİZİ öneririz
 * (tek seferlik bir onarım aracıdır, kalıcı olarak sitede
 * durmasına gerek yok).
 * ============================================================
 */

require_once __DIR__ . '/includes/config.php';
requireLogin();
if (!isAdmin()) { http_response_code(403); die('Sadece yöneticiler erişebilir.'); }

$db = getDB();
$MIGRATION_NAME = '2026_08_02_fix_bakiye_drift';

// Denetim (audit) tablosu — yoksa oluştur
$db->exec("CREATE TABLE IF NOT EXISTS `bakiye_migration_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `migration` VARCHAR(100) NOT NULL,
    `tablo` VARCHAR(50) NOT NULL,
    `kayit_id` INT NOT NULL,
    `alan` VARCHAR(50) NOT NULL,
    `eski_deger` DECIMAL(15,2) NOT NULL,
    `yeni_deger` DECIMAL(15,2) NOT NULL,
    `fark` DECIMAL(15,2) NOT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/**
 * Hesaplama/raporlama çekirdeği. $apply=false ise SADECE rapor döner,
 * hiçbir UPDATE çalıştırmaz. $apply=true ise transaction içinde uygular
 * ve her değişikliği bakiye_migration_log'a yazar.
 */
function bakiyeleriOnar(PDO $db, string $migrationName, bool $apply): array {
    $rapor = ['cariler' => [], 'kasalar' => [], 'cariToplamFark' => 0.0, 'satirDuzeltilen' => 0];

    $logStmt = $db->prepare("INSERT INTO `bakiye_migration_log`
        (`migration`,`tablo`,`kayit_id`,`alan`,`eski_deger`,`yeni_deger`,`fark`)
        VALUES (?,?,?,?,?,?,?)");

    // --- CARİLER ---
    $cariler = $db->query("SELECT `id`,`kod`,`ad`,`bakiye` FROM `cariler` ORDER BY `kod`")->fetchAll();
    foreach ($cariler as $c) {
        $eski = (float)$c['bakiye'];
        $sum = $db->prepare("SELECT COALESCE(SUM(borc),0) - COALESCE(SUM(alacak),0) AS bakiye FROM `hareketler` WHERE `cari_id`=?");
        $sum->execute([$c['id']]);
        $yeni = (float)$sum->fetchColumn();
        $fark = round($yeni - $eski, 2);

        if (abs($fark) >= 0.01) {
            $rapor['cariler'][] = ['kod' => $c['kod'], 'ad' => $c['ad'], 'eski' => $eski, 'yeni' => $yeni, 'fark' => $fark];
            $rapor['cariToplamFark'] += $fark;
            if ($apply) {
                $db->prepare("UPDATE `cariler` SET `bakiye`=? WHERE `id`=?")->execute([$yeni, $c['id']]);
                $logStmt->execute([$migrationName, 'cariler', $c['id'], 'bakiye', $eski, $yeni, $fark]);
            }
        }
    }

    // --- KASALAR ---
    $kasalar = $db->query("SELECT `id`,`kod`,`ad`,`bakiye` FROM `kasalar` ORDER BY `kod`")->fetchAll();
    foreach ($kasalar as $k) {
        $eskiKasaBakiye = (float)$k['bakiye'];
        $hareketler = $db->prepare("SELECT `id`,`tip`,`tutar`,`kasa_bakiye` FROM `kasa_hareketler` WHERE `kasa_id`=? ORDER BY `tarih` ASC, `id` ASC");
        $hareketler->execute([$k['id']]);
        $rows = $hareketler->fetchAll();

        $running = 0.0;
        $satirGuncellemeleri = [];
        foreach ($rows as $r) {
            $delta = ($r['tip'] === 'giris') ? (float)$r['tutar'] : -(float)$r['tutar'];
            $running += $delta;
            $eskiSatir = (float)$r['kasa_bakiye'];
            if (abs($running - $eskiSatir) >= 0.01) {
                $satirGuncellemeleri[] = ['id' => $r['id'], 'eski' => $eskiSatir, 'yeni' => $running];
            }
        }
        $yeniKasaBakiye = $running;
        $fark = round($yeniKasaBakiye - $eskiKasaBakiye, 2);

        if (!empty($satirGuncellemeleri) || abs($fark) >= 0.01) {
            $rapor['kasalar'][] = [
                'kod' => $k['kod'], 'ad' => $k['ad'],
                'eski' => $eskiKasaBakiye, 'yeni' => $yeniKasaBakiye, 'fark' => $fark,
                'satirSayisi' => count($satirGuncellemeleri),
            ];
            $rapor['satirDuzeltilen'] += count($satirGuncellemeleri);

            if ($apply) {
                foreach ($satirGuncellemeleri as $sg) {
                    $db->prepare("UPDATE `kasa_hareketler` SET `kasa_bakiye`=? WHERE `id`=?")->execute([$sg['yeni'], $sg['id']]);
                    $logStmt->execute([$migrationName, 'kasa_hareketler', $sg['id'], 'kasa_bakiye', $sg['eski'], $sg['yeni'], round($sg['yeni'] - $sg['eski'], 2)]);
                }
                $db->prepare("UPDATE `kasalar` SET `bakiye`=? WHERE `id`=?")->execute([$yeniKasaBakiye, $k['id']]);
                $logStmt->execute([$migrationName, 'kasalar', $k['id'], 'bakiye', $eskiKasaBakiye, $yeniKasaBakiye, $fark]);
            }
        }
    }

    return $rapor;
}

$sonuc = null;
$hata = '';
$uygulandi = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['islem'] ?? '') === 'uygula') {
    checkCSRF();
    try {
        $db->beginTransaction();
        $sonuc = bakiyeleriOnar($db, $MIGRATION_NAME, true);
        $db->commit();
        $uygulandi = true;
        logActivity('bakiye_drift_migration', 'Migration uygulandı: ' . $MIGRATION_NAME);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $hata = 'Hata: ' . $e->getMessage();
    }
} else {
    // Her sayfa açılışında (GET) sadece rapor — hiçbir şey yazılmaz
    $sonuc = bakiyeleriOnar($db, $MIGRATION_NAME, false);
}

function tl($v) { return number_format((float)$v, 2, ',', '.') . ' ₺'; }
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<title>Bakiye Drift Onarımı — 2026-08-02</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width:1000px">
    <div class="card shadow mb-4">
        <div class="card-header bg-primary text-white">
            <h4 class="mb-0"><i class="fas fa-wrench"></i> Bakiye Drift Onarımı (2026-08-02)</h4>
        </div>
        <div class="card-body">

            <?php if ($hata): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div>
            <?php endif; ?>

            <?php if ($uygulandi): ?>
                <div class="alert alert-success fs-5">
                    <i class="fas fa-check-circle"></i> Uygulandı! Aşağıdaki değerler veritabanına yazıldı.
                    Her değişikliğin öncesi/sonrası <code>bakiye_migration_log</code> tablosuna kaydedildi.
                </div>
            <?php else: ?>
                <div class="alert alert-warning">
                    <i class="fas fa-info-circle"></i> Bu, <strong>sadece önizleme (dry-run)</strong> raporudur — hiçbir şey henüz kaydedilmedi.
                    Aşağıyı gözden geçirin, doğru görünüyorsa en alttaki <strong>"Uygula"</strong> butonuna basın.
                </div>
            <?php endif; ?>

            <h5 class="mt-4"><i class="fas fa-users"></i> Cariler
                <?php if (empty($sonuc['cariler'])): ?>
                    <span class="badge bg-success">Fark yok ✅</span>
                <?php else: ?>
                    <span class="badge bg-danger"><?= count($sonuc['cariler']) ?> cari etkileniyor</span>
                <?php endif; ?>
            </h5>
            <?php if (!empty($sonuc['cariler'])): ?>
            <div class="table-responsive">
                <table class="table table-sm table-bordered">
                    <thead class="table-light"><tr><th>Kod</th><th>Ad</th><th class="text-end">Eski Bakiye</th><th class="text-end">Doğru Bakiye</th><th class="text-end">Fark</th></tr></thead>
                    <tbody>
                    <?php foreach ($sonuc['cariler'] as $c): ?>
                        <tr>
                            <td><?= htmlspecialchars($c['kod']) ?></td>
                            <td><?= htmlspecialchars($c['ad']) ?></td>
                            <td class="text-end"><?= tl($c['eski']) ?></td>
                            <td class="text-end fw-bold"><?= tl($c['yeni']) ?></td>
                            <td class="text-end <?= $c['fark']>=0?'text-success':'text-danger' ?>"><?= ($c['fark']>=0?'+':'') . tl($c['fark']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-warning">
                        <tr><th colspan="4" class="text-end">Toplam net fark:</th><th class="text-end"><?= ($sonuc['cariToplamFark']>=0?'+':'') . tl($sonuc['cariToplamFark']) ?></th></tr>
                    </tfoot>
                </table>
            </div>
            <?php endif; ?>

            <h5 class="mt-4"><i class="fas fa-cash-register"></i> Kasalar
                <?php if (empty($sonuc['kasalar'])): ?>
                    <span class="badge bg-success">Fark yok ✅</span>
                <?php else: ?>
                    <span class="badge bg-danger"><?= count($sonuc['kasalar']) ?> kasa etkileniyor</span>
                <?php endif; ?>
            </h5>
            <?php if (!empty($sonuc['kasalar'])): ?>
            <div class="table-responsive">
                <table class="table table-sm table-bordered">
                    <thead class="table-light"><tr><th>Kod</th><th>Ad</th><th class="text-end">Eski Bakiye</th><th class="text-end">Doğru Bakiye</th><th class="text-end">Fark</th><th class="text-end">Düzeltilen Satır</th></tr></thead>
                    <tbody>
                    <?php foreach ($sonuc['kasalar'] as $k): ?>
                        <tr>
                            <td><?= htmlspecialchars($k['kod']) ?></td>
                            <td><?= htmlspecialchars($k['ad']) ?></td>
                            <td class="text-end"><?= tl($k['eski']) ?></td>
                            <td class="text-end fw-bold"><?= tl($k['yeni']) ?></td>
                            <td class="text-end <?= $k['fark']>=0?'text-success':'text-danger' ?>"><?= ($k['fark']>=0?'+':'') . tl($k['fark']) ?></td>
                            <td class="text-end"><?= $k['satirSayisi'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="text-muted small">Toplam düzeltilen hareket satırı (kasa_bakiye fotoğrafı): <strong><?= $sonuc['satirDuzeltilen'] ?></strong></p>
            </div>
            <?php endif; ?>

            <?php if (!$uygulandi && (!empty($sonuc['cariler']) || !empty($sonuc['kasalar']))): ?>
                <hr>
                <form method="POST" onsubmit="return confirm('Bu işlem geri alınamaz (ama her değişiklik loglanır). Devam edilsin mi?');">
                    <?= csrfField() ?>
                    <input type="hidden" name="islem" value="uygula">
                    <button type="submit" class="btn btn-danger btn-lg">
                        <i class="fas fa-tools"></i> Yukarıdaki Değerleri Uygula
                    </button>
                    <a href="<?= url('dashboard') ?>" class="btn btn-outline-secondary btn-lg">İptal / Ana Sayfa</a>
                </form>
            <?php elseif (empty($sonuc['cariler']) && empty($sonuc['kasalar'])): ?>
                <div class="alert alert-success mt-3"><i class="fas fa-check-circle"></i> Harika, hiçbir fark bulunamadı — bakiyeler zaten tutarlı.</div>
                <a href="<?= url('dashboard') ?>" class="btn btn-outline-secondary">Ana Sayfa</a>
            <?php elseif ($uygulandi): ?>
                <a href="<?= url('dashboard') ?>" class="btn btn-success btn-lg mt-2">Ana Sayfaya Dön</a>
            <?php endif; ?>

        </div>
    </div>
</div>
</body>
</html>
