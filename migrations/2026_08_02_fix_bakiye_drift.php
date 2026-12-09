<?php
/**
 * MIGRATION: 2026_08_02_fix_bakiye_drift
 * ------------------------------------------------------------------
 * AMAÇ
 *   `cariler.bakiye` ve `kasalar.bakiye` (+ `kasa_hareketler.kasa_bakiye`
 *   satır bazlı kronolojik anlık bakiye fotoğrafları), gerçek kaynak
 *   veriden (`hareketler`, `kasa_hareketler`) zamanla sapmıştı. Kök neden
 *   ayrıca koda da düzeltildi (bkz. includes/config.php ve ilgili
 *   pages/kasa_hareket_*.php dosyaları) — bu migration sadece MEVCUT
 *   VERİDEKİ sapmayı tek seferlik olarak onarır.
 *
 * GÜVENLİK
 *   - Sadece komut satırından (CLI) çalıştırılabilir; web üzerinden
 *     erişilemez (bir önceki bug'ın aynısını — yetkisiz/otomatik tetikleme
 *     riskini — tekrar yaratmamak için).
 *   - Varsayılan mod DRY-RUN'dır: hiçbir şey yazılmaz, sadece ne
 *     değişeceği raporlanır.
 *   - Gerçek yazım için `--apply` bayrağı zorunludur.
 *   - Her değişiklik `bakiye_migration_log` tablosuna (varsa) yazılır;
 *     böylece "öncesi/sonrası" her zaman denetlenebilir / referans alınabilir.
 *   - Tek bir DB transaction içinde çalışır: ortasında hata olursa hiçbir
 *     şey commit edilmez.
 *
 * KULLANIM
 *   php migrations/2026_08_02_fix_bakiye_drift.php            # dry-run (rapor)
 *   php migrations/2026_08_02_fix_bakiye_drift.php --apply     # gerçekten uygular
 *
 * ÖNERİ: Önce mutlaka güncel bir yedek alın (backup_db.php veya
 * pages/yedekleme.php ile), sonra dry-run raporunu gözden geçirin,
 * sonra --apply ile uygulayın.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Bu migration sadece komut satırından (CLI) çalıştırılabilir.\n");
}

require_once __DIR__ . '/../includes/config.php';

$db = getDB();
$apply = in_array('--apply', $argv, true);

echo "==================================================================\n";
echo " BAKİYE DRIFT ONARIM MIGRATION — 2026_08_02_fix_bakiye_drift\n";
echo " Mod: " . ($apply ? "UYGULA (--apply)" : "DRY-RUN (sadece rapor, hiçbir şey yazılmayacak)") . "\n";
echo "==================================================================\n\n";

// ------------------------------------------------------------------
// 0) Denetim (audit) tablosu — yoksa oluştur
// ------------------------------------------------------------------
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

$MIGRATION_NAME = '2026_08_02_fix_bakiye_drift';

try {
    if ($apply) {
        $db->beginTransaction();
    }

    $logStmt = $db->prepare("INSERT INTO `bakiye_migration_log`
        (`migration`,`tablo`,`kayit_id`,`alan`,`eski_deger`,`yeni_deger`,`fark`)
        VALUES (?,?,?,?,?,?,?)");

    // --------------------------------------------------------------
    // 1) CARİLER — cariler.bakiye'yi hareketler tablosundan yeniden hesapla
    // --------------------------------------------------------------
    echo "--- CARİLER ---\n";
    $cariler = $db->query("SELECT `id`,`kod`,`ad`,`bakiye` FROM `cariler` ORDER BY `kod`")->fetchAll();

    $cariDegisenSayisi = 0;
    $cariToplamFark = 0.0;

    foreach ($cariler as $c) {
        $eski = (float)$c['bakiye'];

        $sum = $db->prepare("SELECT COALESCE(SUM(borc),0) - COALESCE(SUM(alacak),0) AS bakiye FROM `hareketler` WHERE `cari_id`=?");
        $sum->execute([$c['id']]);
        $yeni = (float)$sum->fetchColumn();

        $fark = round($yeni - $eski, 2);

        if (abs($fark) >= 0.01) {
            $cariDegisenSayisi++;
            $cariToplamFark += $fark;
            printf("  [%s] %-40s %12.2f  ->  %12.2f   (fark: %+.2f TL)\n",
                $c['kod'], mb_substr($c['ad'], 0, 40), $eski, $yeni, $fark);

            if ($apply) {
                $db->prepare("UPDATE `cariler` SET `bakiye`=? WHERE `id`=?")->execute([$yeni, $c['id']]);
                $logStmt->execute([$MIGRATION_NAME, 'cariler', $c['id'], 'bakiye', $eski, $yeni, $fark]);
            }
        }
    }
    echo "  Toplam etkilenen cari: $cariDegisenSayisi / " . count($cariler) . "\n";
    printf("  Toplam net fark: %+.2f TL\n\n", $cariToplamFark);

    // --------------------------------------------------------------
    // 2) KASALAR — hem kasalar.bakiye hem de her kasa_hareketler
    //    satırının kronolojik kasa_bakiye fotoğrafı yeniden kurulur.
    // --------------------------------------------------------------
    echo "--- KASALAR ---\n";
    $kasalar = $db->query("SELECT `id`,`kod`,`ad`,`bakiye` FROM `kasalar` ORDER BY `kod`")->fetchAll();

    $kasaDegisenSayisi = 0;
    $satirDegisenSayisi = 0;

    foreach ($kasalar as $k) {
        $eskiKasaBakiye = (float)$k['bakiye'];

        // Kronolojik olarak tüm hareketleri çek ve doğru running-balance'ı hesapla
        $hareketler = $db->prepare("SELECT `id`,`tip`,`tutar`,`kasa_bakiye` FROM `kasa_hareketler` WHERE `kasa_id`=? ORDER BY `tarih` ASC, `id` ASC");
        $hareketler->execute([$k['id']]);
        $rows = $hareketler->fetchAll();

        $running = 0.0;
        $satirFarkVar = false;
        $satirGuncellemeleri = [];

        foreach ($rows as $r) {
            $delta = ($r['tip'] === 'giris') ? (float)$r['tutar'] : -(float)$r['tutar'];
            $running += $delta;
            $eskiSatir = (float)$r['kasa_bakiye'];
            if (abs($running - $eskiSatir) >= 0.01) {
                $satirFarkVar = true;
                $satirDegisenSayisi++;
                $satirGuncellemeleri[] = [$r['id'], $eskiSatir, $running];
            }
        }

        $yeniKasaBakiye = $running;
        $fark = round($yeniKasaBakiye - $eskiKasaBakiye, 2);

        if ($satirFarkVar || abs($fark) >= 0.01) {
            $kasaDegisenSayisi++;
            printf("  [%s] %-30s kasalar.bakiye: %12.2f  ->  %12.2f   (fark: %+.2f TL)   | %d satırın anlık bakiyesi düzeltildi\n",
                $k['kod'], mb_substr($k['ad'], 0, 30), $eskiKasaBakiye, $yeniKasaBakiye, $fark, count($satirGuncellemeleri));

            if ($apply) {
                foreach ($satirGuncellemeleri as [$rid, $eskiSatir, $yeniSatir]) {
                    $db->prepare("UPDATE `kasa_hareketler` SET `kasa_bakiye`=? WHERE `id`=?")->execute([$yeniSatir, $rid]);
                    $logStmt->execute([$MIGRATION_NAME, 'kasa_hareketler', $rid, 'kasa_bakiye', $eskiSatir, $yeniSatir, round($yeniSatir - $eskiSatir, 2)]);
                }
                $db->prepare("UPDATE `kasalar` SET `bakiye`=? WHERE `id`=?")->execute([$yeniKasaBakiye, $k['id']]);
                $logStmt->execute([$MIGRATION_NAME, 'kasalar', $k['id'], 'bakiye', $eskiKasaBakiye, $yeniKasaBakiye, $fark]);
            }
        }
    }
    echo "  Toplam etkilenen kasa: $kasaDegisenSayisi / " . count($kasalar) . "\n";
    echo "  Toplam düzeltilen hareket satırı (kasa_bakiye fotoğrafı): $satirDegisenSayisi\n\n";

    if ($apply) {
        $db->commit();
        echo "==================================================================\n";
        echo " TAMAMLANDI — değişiklikler veritabanına yazıldı.\n";
        echo " Ayrıntılı öncesi/sonrası kayıtları: bakiye_migration_log tablosu\n";
        echo " (migration = '$MIGRATION_NAME')\n";
        echo "==================================================================\n";
    } else {
        echo "==================================================================\n";
        echo " DRY-RUN TAMAMLANDI — hiçbir şey yazılmadı.\n";
        echo " Uygulamak için: php " . basename(__FILE__) . " --apply\n";
        echo "==================================================================\n";
    }
} catch (Throwable $e) {
    if ($apply && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "HATA: " . $e->getMessage() . "\n");
    exit(1);
}
