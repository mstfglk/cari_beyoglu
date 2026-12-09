<?php
/**
 * YÜKSELTME PAKETİ — v3.2
 * ==================================================================
 * Manuel kalem kontrolü + Araç markası zorunluluğu + Maliyet/Kâr altyapısı.
 *
 * NE YAPAR
 *   A) Şema (yoksa ekler):
 *      - `arac_markalari` tablosu + varsayılan ~30 marka
 *      - `firma_ayarlar.manuel_kalem_aktif` = '1'
 *      - `satis_fis_kalemler.alis_fiyat` sütunu
 *   B) Geçmiş satış satırlarının maliyetini ürünün mevcut kart maliyetiyle
 *      doldurur (sadece boş/0 + stoklu satırlar).
 *   C) Tüm ürünlerin `stok.alis_fiyat` değerini stok hareket geçmişinden
 *      AĞIRLIKLI ORTALAMA ile yeniden hesaplar.
 *
 *   NOT: Kod içindeki initDB() (A) ve (B)'yi ilk sayfa açılışında zaten
 *   otomatik yapar. Bu paket, canlıya alırken hepsini TEK komutta,
 *   kontrollü ve raporlu çalıştırmak + (C) toplu yeniden-hesabı yapmak için.
 *
 * GÜVENLİK
 *   - Sadece CLI (web'den erişilemez).
 *   - Varsayılan DRY-RUN — hiçbir şey yazılmaz, sadece rapor.
 *   - Gerçek yazım için `--apply` şart.
 *   - Değişiklikler `maliyet_migration_log` tablosuna işlenir.
 *   - Tek transaction; hata → rollback.
 *
 * KULLANIM
 *   php migrations/2026_08_30_v3_2_yukseltme.php            # rapor
 *   php migrations/2026_08_30_v3_2_yukseltme.php --apply     # uygula
 *
 * ÖNCE YEDEK ALIN (backup_db.php veya pages/yedekleme.php).
 * İşiniz bitince bu dosyayı sunucudan silebilirsiniz.
 * ==================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Bu paket sadece komut satırından (CLI) çalıştırılabilir.\n");
}

require_once __DIR__ . '/../includes/config.php';

$db = getDB();
$apply = in_array('--apply', $argv, true);
$MIG = '2026_08_30_v3_2_yukseltme';

echo "==================================================================\n";
echo " YÜKSELTME PAKETİ v3.2 — $MIG\n";
echo " Mod: " . ($apply ? "UYGULA (--apply)" : "DRY-RUN (sadece rapor)") . "\n";
echo "==================================================================\n\n";

$db->exec("CREATE TABLE IF NOT EXISTS `maliyet_migration_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `migration` VARCHAR(100) NOT NULL,
    `tablo` VARCHAR(50) NOT NULL,
    `kayit_id` INT NOT NULL,
    `alan` VARCHAR(50) NOT NULL,
    `eski_deger` DECIMAL(15,2) DEFAULT NULL,
    `yeni_deger` DECIMAL(15,2) DEFAULT NULL,
    `not` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/** Bir tabloda sütun var mı? */
function _kolonVar(PDO $db, string $tablo, string $kolon): bool {
    $c = $db->query("SHOW COLUMNS FROM `$tablo`")->fetchAll(PDO::FETCH_COLUMN);
    return in_array($kolon, $c, true);
}

try {
    if ($apply) $db->beginTransaction();

    $log = $db->prepare("INSERT INTO `maliyet_migration_log`
        (`migration`,`tablo`,`kayit_id`,`alan`,`eski_deger`,`yeni_deger`,`not`) VALUES (?,?,?,?,?,?,?)");

    // ==============================================================
    // A) ŞEMA
    // ==============================================================
    echo "--- A) Şema ---\n";

    // A1) arac_markalari
    $db->exec("CREATE TABLE IF NOT EXISTS `arac_markalari` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ad` VARCHAR(60) NOT NULL UNIQUE,
        `siralama` INT DEFAULT 0,
        `is_active` TINYINT(1) DEFAULT 1,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $mCount = (int)$db->query("SELECT COUNT(*) FROM `arac_markalari`")->fetchColumn();
    echo "  arac_markalari: tablo hazır, mevcut kayıt: $mCount\n";
    if ($mCount === 0) {
        $markalar = ['GENEL / MARKASIZ','AUDI','BMW','CHEVROLET','CITROEN','DACIA','FIAT','FORD','HONDA','HYUNDAI',
            'ISUZU','IVECO','JEEP','KIA','MAN','MAZDA','MERCEDES-BENZ','MINI','MITSUBISHI','NISSAN','OPEL','PEUGEOT',
            'RENAULT','SEAT','SKODA','SSANGYONG','SUBARU','SUZUKI','TOYOTA','VOLKSWAGEN','VOLVO'];
        echo "    → " . count($markalar) . " varsayılan marka eklenecek.\n";
        if ($apply) {
            $st = $db->prepare("INSERT INTO `arac_markalari` (`ad`,`siralama`) VALUES (?,?)");
            foreach ($markalar as $i => $ad) $st->execute([$ad, $i === 0 ? 0 : 10]);
        }
    }

    // A2) firma_ayarlar.manuel_kalem_aktif
    $mk = $db->query("SELECT COUNT(*) FROM `firma_ayarlar` WHERE `anahtar`='manuel_kalem_aktif'")->fetchColumn();
    if ($mk == 0) {
        echo "  firma_ayarlar.manuel_kalem_aktif: yok → '1' (açık) eklenecek\n";
        if ($apply) $db->prepare("INSERT INTO `firma_ayarlar` (`anahtar`,`deger`) VALUES ('manuel_kalem_aktif','1')")->execute();
    } else {
        echo "  firma_ayarlar.manuel_kalem_aktif: zaten var\n";
    }

    // A3) satis_fis_kalemler.alis_fiyat
    if (_kolonVar($db, 'satis_fis_kalemler', 'alis_fiyat')) {
        echo "  satis_fis_kalemler.alis_fiyat: zaten var\n";
    } else {
        echo "  satis_fis_kalemler.alis_fiyat: yok → ALTER TABLE ADD COLUMN\n";
        if ($apply) $db->exec("ALTER TABLE `satis_fis_kalemler` ADD COLUMN `alis_fiyat` DECIMAL(15,2) DEFAULT 0.00 AFTER `birim_fiyat`");
    }
    echo "\n";

    // ==============================================================
    // B) Geçmiş satış satırları — maliyet backfill
    // ==============================================================
    echo "--- B) Geçmiş satış satırları (kart maliyetiyle doldur) ---\n";
    if (!_kolonVar($db, 'satis_fis_kalemler', 'alis_fiyat') && !$apply) {
        echo "  (DRY-RUN: sütun henüz yok; --apply ile birlikte doldurulacak)\n\n";
    } else {
        $aday = (int)$db->query("
            SELECT COUNT(*) FROM `satis_fis_kalemler` sk
            JOIN `stok` s ON sk.stok_id = s.id
            WHERE sk.stok_id IS NOT NULL AND (sk.alis_fiyat IS NULL OR sk.alis_fiyat = 0) AND s.alis_fiyat > 0
        ")->fetchColumn();
        echo "  Doldurulacak satır: $aday\n\n";
        if ($apply && $aday > 0) {
            $db->exec("
                UPDATE `satis_fis_kalemler` sk
                JOIN `stok` s ON sk.stok_id = s.id
                SET sk.alis_fiyat = s.alis_fiyat
                WHERE sk.stok_id IS NOT NULL AND (sk.alis_fiyat IS NULL OR sk.alis_fiyat = 0) AND s.alis_fiyat > 0
            ");
            $log->execute([$MIG, 'satis_fis_kalemler', 0, 'alis_fiyat', null, null, "toplu backfill: $aday satır"]);
        }
    }

    // ==============================================================
    // C) stok.alis_fiyat — ağırlıklı ortalama (geçmişten)
    // ==============================================================
    echo "--- C) Ürün maliyetleri (ağırlıklı ortalama, hareket geçmişinden) ---\n";
    $urunler = $db->query("SELECT `id`,`kod`,`ad`,`alis_fiyat` FROM `stok` ORDER BY `kod`")->fetchAll();
    $degisen = 0; $dokunulmayan = 0;

    foreach ($urunler as $u) {
        $eski = (float)$u['alis_fiyat'];
        $yeni = $apply ? stokMaliyetYenidenHesapla($db, (int)$u['id']) : _dryHesapla($db, (int)$u['id']);

        if ($yeni === null) { $dokunulmayan++; continue; }
        if (abs($yeni - $eski) >= 0.01) {
            $degisen++;
            printf("  [%s] %-38s %10.2f -> %10.2f  (%+.2f)\n",
                $u['kod'], mb_substr($u['ad'], 0, 38), $eski, $yeni, $yeni - $eski);
            if ($apply) $log->execute([$MIG, 'stok', $u['id'], 'alis_fiyat', $eski, $yeni, 'agirlikli ortalama']);
        }
    }
    echo "\n  Maliyeti değişen ürün: $degisen / " . count($urunler) . "\n";
    echo "  Alış hareketi olmadığı için dokunulmayan: $dokunulmayan\n\n";

    if ($apply) {
        $db->commit();
        echo "==================================================================\n";
        echo " TAMAMLANDI — yazıldı. Denetim: maliyet_migration_log ($MIG)\n";
        echo " Bu dosyayı artık silebilirsiniz.\n";
        echo "==================================================================\n";
    } else {
        echo "==================================================================\n";
        echo " DRY-RUN bitti — hiçbir şey yazılmadı.\n";
        echo " Uygulamak için: php " . basename(__FILE__) . " --apply\n";
        echo "==================================================================\n";
    }
} catch (Throwable $e) {
    if ($apply && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "HATA: " . $e->getMessage() . "\n@ " . $e->getFile() . ":" . $e->getLine() . "\n");
    exit(1);
}

/**
 * stokMaliyetYenidenHesapla ile AYNI mantık, DB'ye yazmadan (dry-run raporu için).
 * Gerçek uygulama (--apply) her zaman includes/stok_helper.php'deki fonksiyonu kullanır.
 */
function _dryHesapla(PDO $db, int $stok_id): ?float
{
    $st = $db->prepare("
        SELECT sh.hareket_tipi, sh.miktar, sh.birim_fiyat, sh.fatura_id,
               f.fatura_tipi, f.durum AS fatura_durum
        FROM `stok_hareketler` sh
        LEFT JOIN `faturalar` f ON sh.fatura_id = f.id
        WHERE sh.stok_id = ?
        ORDER BY sh.tarih ASC, sh.id ASC
    ");
    $st->execute([$stok_id]);
    $qty = 0.0; $avg = 0.0; $gordu = false;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tip = $r['hareket_tipi']; $m = (float)$r['miktar']; $bf = (float)$r['birim_fiyat'];
        $gercekAlis = ($tip === 'giris' && (
            $r['fatura_id'] === null ||
            ($r['fatura_tipi'] === 'alis' && $r['fatura_durum'] === 'aktif')
        ));
        if ($gercekAlis && $bf > 0 && $m > 0) {
            $avg = ($qty <= 0) ? $bf : (($qty * $avg + $m * $bf) / ($qty + $m));
            $gordu = true;
        }
        if ($tip === 'giris' || $tip === 'sayim_fazla') $qty += $m;
        elseif ($tip === 'cikis' || $tip === 'sayim_eksik') $qty -= $m;
    }
    return $gordu ? round($avg, 2) : null;
}
