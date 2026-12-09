<?php
/**
 * PLASİYER PRİM MODÜLÜ — YARDIMCI FONKSİYONLAR
 * ------------------------------------------------------------------
 * Tüm iş mantığı burada; sayfalar (plasiyerler.php, plasiyer_rapor.php,
 * plasiyer_odemeleri.php) yalnızca sunum yapar.
 *
 * TASARIM: Hak edişler `hareketler` tablosundan TÜRETİLİR (senkronize edilir),
 * işlem akışlarına hook konmaz. `hareketler` tek doğru kaynaktır.
 *   - Prim kazandıran olay = belge_tipi='Tahsilat', alacak>0
 *   - Cari koşulu = faturali=1 AND plasiyer_id atanmış
 *   - Milat = firma_ayarlar.plasiyer_baslangic (bu tarihten öncesi sayılmaz)
 * Prim oranı hak ediş satırına SNAPSHOT'lanır (sonra oran değişse geçmiş sabit).
 * ------------------------------------------------------------------
 */
if (!defined('APP_LOADED') && !defined('CONFIG_LOADED')) {
    http_response_code(403);
    die('Doğrudan erişim yasak.');
}

/** Plasiyer modülü milat tarihi (bu tarihten sonraki tahsilatlar prim üretir). */
function plasiyerBaslangicTarihi(PDO $db): string
{
    $t = getFirmaAyar('plasiyer_baslangic');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$t) ? $t : date('Y-m-d');
}

/**
 * `hareketler` → `plasiyer_hakedis` senkronizasyonu.
 *   1) Yeni prim-kazandıran tahsilatları ekler (snapshot: plasiyer_id + oran).
 *   2) Ödenmemiş hak edişlerde kaynak tutar/tarih değiştiyse günceller.
 *   3) Kaynağı silinen/bozulan ödenmemiş hak edişleri 'iptal' işaretler.
 * Ödenmiş (durum='odendi') satırlara ASLA dokunulmaz.
 *
 * @return array ['eklenen'=>int, 'guncellenen'=>int, 'iptal'=>int, 'yetim_odenmis'=>int]
 */
function plasiyerHakedisSenkronize(PDO $db): array
{
    $baslangic = plasiyerBaslangicTarihi($db);

    // 1) Yeni satırlar
    $q = $db->prepare("
        SELECT h.id AS hareket_id, h.cari_id, h.tarih, h.alacak,
               c.plasiyer_id, p.prim_orani
        FROM `hareketler` h
        JOIN `cariler` c    ON h.cari_id = c.id
        JOIN `plasiyerler` p ON c.plasiyer_id = p.id
        LEFT JOIN `plasiyer_hakedis` ph ON ph.hareket_id = h.id
        WHERE h.belge_tipi = 'Tahsilat'
          AND h.alacak > 0
          AND h.tarih >= ?
          AND c.faturali = 1
          AND ph.id IS NULL
    ");
    $q->execute([$baslangic]);
    $yeni = $q->fetchAll(PDO::FETCH_ASSOC);

    $ins = $db->prepare("INSERT INTO `plasiyer_hakedis`
        (`plasiyer_id`,`cari_id`,`hareket_id`,`tahsilat_tarih`,`tahsilat_tutar`,`prim_orani`,`prim_tutar`,`durum`)
        VALUES (?,?,?,?,?,?,?,'bekliyor')");
    $eklenen = 0;
    foreach ($yeni as $r) {
        $primTutar = round((float)$r['alacak'] * (float)$r['prim_orani'] / 100, 2);
        try {
            $ins->execute([
                (int)$r['plasiyer_id'], (int)$r['cari_id'], (int)$r['hareket_id'],
                $r['tarih'], $r['alacak'], $r['prim_orani'], $primTutar,
            ]);
            $eklenen++;
        } catch (PDOException $e) {
            // UNIQUE(hareket_id) yarışı — yok say
        }
    }

    // 2) Ödenmemiş satırlarda kaynak tutar/tarih değişikliği
    $guncellenen = $db->exec("
        UPDATE `plasiyer_hakedis` ph
        JOIN `hareketler` h ON ph.hareket_id = h.id
        SET ph.tahsilat_tutar = h.alacak,
            ph.tahsilat_tarih  = h.tarih,
            ph.prim_tutar      = ROUND(h.alacak * ph.prim_orani / 100, 2)
        WHERE ph.durum = 'bekliyor'
          AND h.belge_tipi = 'Tahsilat' AND h.alacak > 0
          AND (ph.tahsilat_tutar <> h.alacak OR ph.tahsilat_tarih <> h.tarih)
    ");

    // 3) Kaynağı bozulan ödenmemiş satırlar → iptal
    $iptal = $db->exec("
        UPDATE `plasiyer_hakedis` ph
        LEFT JOIN `hareketler` h ON ph.hareket_id = h.id
        SET ph.durum = 'iptal'
        WHERE ph.durum = 'bekliyor'
          AND (h.id IS NULL OR h.belge_tipi <> 'Tahsilat' OR h.alacak <= 0)
    ");

    // Bilgi: kaynağı bozulmuş ama zaten ÖDENMİŞ satırlar (admin müdahalesi gerekir)
    $yetimOdenmis = (int)$db->query("
        SELECT COUNT(*)
        FROM `plasiyer_hakedis` ph
        LEFT JOIN `hareketler` h ON ph.hareket_id = h.id
        WHERE ph.durum = 'odendi'
          AND (h.id IS NULL OR h.belge_tipi <> 'Tahsilat' OR h.alacak <= 0)
    ")->fetchColumn();

    return [
        'eklenen'      => $eklenen,
        'guncellenen'  => (int)$guncellenen,
        'iptal'        => (int)$iptal,
        'yetim_odenmis' => $yetimOdenmis,
    ];
}

/** Plasiyer listesi + her biri için özet (plasiyerler.php için). */
function plasiyerListesiOzet(PDO $db): array
{
    $plasiyerler = $db->query("SELECT * FROM `plasiyerler` ORDER BY `is_active` DESC, `ad`")->fetchAll(PDO::FETCH_ASSOC);
    if (!$plasiyerler) return [];

    // Atanmış faturalı müşteri sayısı
    $musteri = $db->query("
        SELECT `plasiyer_id`, COUNT(*) AS n
        FROM `cariler`
        WHERE `plasiyer_id` IS NOT NULL AND `faturali` = 1 AND `is_active` = 1
        GROUP BY `plasiyer_id`
    ")->fetchAll(PDO::FETCH_KEY_PAIR);

    // Hak ediş toplamları
    $hak = $db->query("
        SELECT `plasiyer_id`,
               SUM(CASE WHEN `durum` <> 'iptal' THEN `prim_tutar` ELSE 0 END) AS toplam,
               SUM(CASE WHEN `durum` = 'odendi'  THEN `prim_tutar` ELSE 0 END) AS odenen,
               SUM(CASE WHEN `durum` = 'bekliyor' THEN `prim_tutar` ELSE 0 END) AS bekleyen
        FROM `plasiyer_hakedis`
        GROUP BY `plasiyer_id`
    ")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    foreach ($plasiyerler as &$p) {
        $pid = $p['id'];
        $p['musteri_sayisi'] = (int)($musteri[$pid] ?? 0);
        $p['toplam_hakedis'] = (float)($hak[$pid]['toplam'] ?? 0);
        $p['odenen']         = (float)($hak[$pid]['odenen'] ?? 0);
        $p['bekleyen']       = (float)($hak[$pid]['bekleyen'] ?? 0);
    }
    unset($p);
    return $plasiyerler;
}

/** Bir plasiyerin dönem özeti (rapor üst kartları). */
function plasiyerOzet(PDO $db, int $plasiyerId, string $bas, string $bit): array
{
    // Cari hareketlerinden satış (borç) + tahsilat (alacak, belge_tipi='Tahsilat')
    $ch = $db->prepare("
        SELECT
          COALESCE(SUM(CASE WHEN h.tarih BETWEEN ? AND ? THEN h.borc ELSE 0 END), 0) AS satis,
          COALESCE(SUM(CASE WHEN h.tarih BETWEEN ? AND ? AND h.belge_tipi = 'Tahsilat' THEN h.alacak ELSE 0 END), 0) AS tahsilat
        FROM `hareketler` h
        JOIN `cariler` c ON h.cari_id = c.id
        WHERE c.plasiyer_id = ? AND c.faturali = 1
    ");
    $ch->execute([$bas, $bit, $bas, $bit, $plasiyerId]);
    $row = $ch->fetch(PDO::FETCH_ASSOC) ?: ['satis' => 0, 'tahsilat' => 0];

    // Hak ediş — dönem (tahsilat tarihine göre)
    $hd = $db->prepare("
        SELECT
          COALESCE(SUM(CASE WHEN `durum` <> 'iptal' THEN `prim_tutar` ELSE 0 END), 0) AS hakedis,
          COALESCE(SUM(CASE WHEN `durum` = 'odendi'  THEN `prim_tutar` ELSE 0 END), 0) AS odenen,
          COALESCE(SUM(CASE WHEN `durum` = 'bekliyor' THEN `prim_tutar` ELSE 0 END), 0) AS bekleyen
        FROM `plasiyer_hakedis`
        WHERE `plasiyer_id` = ? AND `tahsilat_tarih` BETWEEN ? AND ?
    ");
    $hd->execute([$plasiyerId, $bas, $bit]);
    $h = $hd->fetch(PDO::FETCH_ASSOC) ?: ['hakedis' => 0, 'odenen' => 0, 'bekleyen' => 0];

    // Tüm zamanların bekleyen (ödeme ekranı için)
    $toplamBekleyen = (float)$db->query("
        SELECT COALESCE(SUM(`prim_tutar`), 0) FROM `plasiyer_hakedis`
        WHERE `plasiyer_id` = " . (int)$plasiyerId . " AND `durum` = 'bekliyor'
    ")->fetchColumn();

    $musteriSayisi = (int)$db->query("
        SELECT COUNT(*) FROM `cariler`
        WHERE `plasiyer_id` = " . (int)$plasiyerId . " AND `faturali` = 1 AND `is_active` = 1
    ")->fetchColumn();

    return [
        'satis'           => (float)$row['satis'],
        'tahsilat'        => (float)$row['tahsilat'],
        'hakedis'         => (float)$h['hakedis'],
        'odenen'          => (float)$h['odenen'],
        'donem_bekleyen'  => (float)$h['bekleyen'],
        'toplam_bekleyen' => $toplamBekleyen,
        'musteri_sayisi'  => $musteriSayisi,
    ];
}

/**
 * Plasiyerin müşteri bazlı raporu — hangi müşteriden ne kazanıyor.
 * `ihmal` alanı: son alıştan bu yana >45 gün ya da hiç alış yok → true.
 * Sıralama: ihmal edilenler + primi düşükler üstte.
 */
function plasiyerMusteriRapor(PDO $db, int $plasiyerId, string $bas, string $bit): array
{
    $q = $db->prepare("
        SELECT c.id, c.kod, c.ad,
          COALESCE(SUM(CASE WHEN h.tarih BETWEEN ? AND ? THEN h.borc ELSE 0 END), 0) AS satis,
          COALESCE(SUM(CASE WHEN h.tarih BETWEEN ? AND ? AND h.belge_tipi = 'Tahsilat' THEN h.alacak ELSE 0 END), 0) AS tahsilat,
          MAX(CASE WHEN h.borc > 0 THEN h.tarih END) AS son_alis
        FROM `cariler` c
        LEFT JOIN `hareketler` h ON h.cari_id = c.id
        WHERE c.plasiyer_id = ? AND c.faturali = 1 AND c.is_active = 1
        GROUP BY c.id, c.kod, c.ad
    ");
    $q->execute([$bas, $bit, $bas, $bit, $plasiyerId]);
    $musteriler = $q->fetchAll(PDO::FETCH_ASSOC);

    // Müşteri bazlı kazanılan prim (dönem, tahsilat tarihine göre)
    $pr = $db->prepare("
        SELECT `cari_id`, COALESCE(SUM(CASE WHEN `durum` <> 'iptal' THEN `prim_tutar` ELSE 0 END), 0) AS prim
        FROM `plasiyer_hakedis`
        WHERE `plasiyer_id` = ? AND `tahsilat_tarih` BETWEEN ? AND ?
        GROUP BY `cari_id`
    ");
    $pr->execute([$plasiyerId, $bas, $bit]);
    $primMap = $pr->fetchAll(PDO::FETCH_KEY_PAIR);

    $bugun = new DateTime('today');
    foreach ($musteriler as &$m) {
        $m['prim'] = (float)($primMap[$m['id']] ?? 0);
        if ($m['son_alis']) {
            $m['gun_gecti'] = (int)$bugun->diff(new DateTime($m['son_alis']))->days;
        } else {
            $m['gun_gecti'] = null;
        }
        $m['ihmal'] = ($m['son_alis'] === null) || ($m['gun_gecti'] > 45);
    }
    unset($m);

    usort($musteriler, function ($a, $b) {
        // İhmal edilenler önce
        if ($a['ihmal'] !== $b['ihmal']) return $a['ihmal'] ? -1 : 1;
        // Sonra primi düşük olan önce
        return $a['prim'] <=> $b['prim'];
    });

    return $musteriler;
}

/** Hak ediş satır dökümü. $durum: null|'bekliyor'|'odendi'|'iptal' */
function plasiyerHakedisDokum(PDO $db, int $plasiyerId, string $bas, string $bit, ?string $durum = null): array
{
    $sql = "
        SELECT ph.*, c.kod AS cari_kod, c.ad AS cari_ad, o.odeme_tarihi
        FROM `plasiyer_hakedis` ph
        JOIN `cariler` c ON ph.cari_id = c.id
        LEFT JOIN `plasiyer_odeme` o ON ph.odeme_id = o.id
        WHERE ph.plasiyer_id = ? AND ph.tahsilat_tarih BETWEEN ? AND ?
    ";
    $params = [$plasiyerId, $bas, $bit];
    if (in_array($durum, ['bekliyor', 'odendi', 'iptal'], true)) {
        $sql .= " AND ph.durum = ?";
        $params[] = $durum;
    }
    $sql .= " ORDER BY ph.tahsilat_tarih DESC, ph.id DESC";
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Prim ödemesinde kullanılabilecek kasalar (nakit + banka; POS hariç). */
function primOdemeKasalari(PDO $db): array
{
    return $db->query("
        SELECT `id`,`kod`,`ad`,`tip`,`bakiye`
        FROM `kasalar`
        WHERE `is_active` = 1 AND `tip` IN ('nakit','banka')
        ORDER BY `tip`, `kod`
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Prim ödemesi kaydeder ("transfer edildi").
 * $bitisTarih'e kadar (dahil) BEKLEYEN tüm hak edişleri kapsar, 'odendi' işaretler
 * ve seçilen kasadan GİDER çıkışı yazar (kasa bakiyesi düşer).
 *
 * NOT: Çağırmadan önce `plasiyerHakedisSenkronize()` çalıştırılmalı (bu fonksiyon
 * kendi başına senkronize etmez — nested transaction sorununu önlemek için).
 *
 * @param array $veri ['odeme_tarihi', 'kasa_id', 'aciklama']
 * @return array ['odeme_id'=>int, 'tutar'=>float, 'adet'=>int]
 * @throws RuntimeException  Ödenecek hak ediş yoksa / kasa geçersizse
 */
function primOde(PDO $db, int $plasiyerId, string $bitisTarih, array $veri, int $userId): array
{
    $kasaId = (int)($veri['kasa_id'] ?? 0);
    $kasa = null;
    if ($kasaId) {
        $ks = $db->prepare("SELECT `id`,`ad`,`tip` FROM `kasalar` WHERE `id` = ? AND `is_active` = 1 AND `tip` IN ('nakit','banka')");
        $ks->execute([$kasaId]);
        $kasa = $ks->fetch(PDO::FETCH_ASSOC);
    }
    if (!$kasa) {
        throw new RuntimeException('Geçerli bir kasa seçin (Nakit veya Banka).');
    }

    $plAd = (string)$db->query("SELECT `ad` FROM `plasiyerler` WHERE `id` = " . (int)$plasiyerId)->fetchColumn();
    $odemeTarihi = preg_match('/^\d{4}-\d{2}-\d{2}$/', $veri['odeme_tarihi'] ?? '') ? $veri['odeme_tarihi'] : date('Y-m-d');

    $db->beginTransaction();
    try {
        $sel = $db->prepare("
            SELECT `id`, `prim_tutar`, `tahsilat_tarih`
            FROM `plasiyer_hakedis`
            WHERE `plasiyer_id` = ? AND `durum` = 'bekliyor' AND `tahsilat_tarih` <= ?
            FOR UPDATE
        ");
        $sel->execute([$plasiyerId, $bitisTarih]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            $db->rollBack();
            throw new RuntimeException('Bu tarihe kadar ödenecek bekleyen hak ediş yok.');
        }

        $toplam = round(array_sum(array_map(fn($r) => (float)$r['prim_tutar'], $rows)), 2);
        $donemBas = min(array_map(fn($r) => $r['tahsilat_tarih'], $rows));
        $donemBit = max(array_map(fn($r) => $r['tahsilat_tarih'], $rows));

        // Kasa çıkışı (gider) — şirket kazancından plasiyere prim
        $kasaFisNo = generateKasaFisNo($db, 'gider');
        $kasaHareketId = kasaHareketYaz($db, [
            'kasa_id'    => $kasaId,
            'tarih'      => $odemeTarihi,
            'tip'        => 'cikis',
            'islem_tipi' => 'gider',
            'tutar'      => $toplam,
            'fis_no'     => $kasaFisNo,
            'belge_no'   => 'PRIM',
            'aciklama'   => 'PRİM ÖDEMESİ: ' . $plAd . ' (' . $donemBas . ' – ' . $donemBit . ', ' . count($rows) . ' hak ediş)',
        ]);

        $yontem = $kasa['tip'] === 'banka' ? 'havale' : 'nakit';
        $db->prepare("INSERT INTO `plasiyer_odeme`
            (`plasiyer_id`,`tutar`,`hakedis_adet`,`donem_baslangic`,`donem_bitis`,`odeme_tarihi`,`yontem`,`kasa_id`,`kasa_hareket_id`,`aciklama`,`created_by`)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([
               $plasiyerId, $toplam, count($rows), $donemBas, $donemBit,
               $odemeTarihi, $yontem, $kasaId, $kasaHareketId,
               $veri['aciklama'] ?? null, $userId,
           ]);
        $odemeId = (int)$db->lastInsertId();

        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE `plasiyer_hakedis` SET `durum` = 'odendi', `odeme_id` = ? WHERE `id` IN ($ph)")
           ->execute(array_merge([$odemeId], $ids));

        $db->commit();
        logActivity('prim_odeme', "Plasiyer #$plasiyerId ({$plAd}) — " . number_format($toplam, 2) . " ₺, " . count($rows) . " hak ediş, kasa: {$kasa['ad']}");
        return ['odeme_id' => $odemeId, 'tutar' => $toplam, 'adet' => count($rows)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Prim ödemesini geri alır — kapsadığı hak edişler tekrar 'bekliyor' olur, kasa çıkışı silinir. */
function primOdemeIptal(PDO $db, int $odemeId, int $userId): void
{
    $od = $db->prepare("SELECT `kasa_id`,`kasa_hareket_id` FROM `plasiyer_odeme` WHERE `id` = ?");
    $od->execute([$odemeId]);
    $odeme = $od->fetch(PDO::FETCH_ASSOC);
    if (!$odeme) throw new RuntimeException('Ödeme kaydı bulunamadı.');

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE `plasiyer_hakedis` SET `durum` = 'bekliyor', `odeme_id` = NULL WHERE `odeme_id` = ?")
           ->execute([$odemeId]);
        $db->prepare("DELETE FROM `plasiyer_odeme` WHERE `id` = ?")->execute([$odemeId]);

        // Bağlı kasa çıkışını geri al
        if (!empty($odeme['kasa_hareket_id'])) {
            $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id` = ?")->execute([(int)$odeme['kasa_hareket_id']]);
            if (!empty($odeme['kasa_id']) && function_exists('updateKasaBakiye')) {
                updateKasaBakiye((int)$odeme['kasa_id']);
            }
        }

        $db->commit();
        logActivity('prim_odeme_iptal', "Prim ödemesi #$odemeId iptal edildi (kasa çıkışı geri alındı)");
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Aktif plasiyer listesi (cari formu / filtre selectleri için). */
function plasiyerSecenekleri(PDO $db): array
{
    return $db->query("SELECT `id`,`ad`,`prim_orani` FROM `plasiyerler` WHERE `is_active` = 1 ORDER BY `ad`")->fetchAll(PDO::FETCH_ASSOC);
}
