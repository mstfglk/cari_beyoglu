<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!function_exists('sayimDurumAd')) { function sayimDurumAd($d) { return ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'][$d] ?? $d; } }
if (!function_exists('sayimDurumRenk')) { function sayimDurumRenk($d) { return ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'][$d] ?? 'secondary'; } }
if (!function_exists('kasaIslemAd')) { function kasaIslemAd($i) { return ['tahsilat'=>'Tahsilat','tediye'=>'Tediye','virman'=>'Virman','gelir'=>'Gelir','gider'=>'Gider','acilis'=>'Açılış'][$i] ?? $i; } }
if (!function_exists('kasaTipiAd')) { function kasaTipiAd($t) { return ['nakit'=>'Nakit Kasa','banka'=>'Banka Hesabı','pos'=>'POS / Kredi Kartı'][$t] ?? $t; } }
if (!function_exists('safeRedirect')) {
    function safeRedirect($u) {
        if (!headers_sent()) { header('Location: '.$u); exit; }
        echo '<meta http-equiv="refresh" content="0;url='.htmlspecialchars($u).'"><script>location.replace('.json_encode($u).');</script>';
        exit;
    }
}

checkCSRF();
$db = getDB();
try {
    $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>kasa_hareketler</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}

$mesaj = $hata = '';

$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Hareket ID gerekli.</div>'; return; }

$st = $db->prepare("SELECT kh.*,
        k.kod AS kasa_kod, k.ad AS kasa_ad, k.tip AS kasa_tip,
        c.kod AS cari_kod, c.ad AS cari_ad,
        ks.ad AS karsi_kasa_ad
    FROM `kasa_hareketler` kh
    LEFT JOIN `kasalar` k ON kh.kasa_id = k.id
    LEFT JOIN `cariler` c ON kh.cari_id = c.id
    LEFT JOIN `kasalar` ks ON kh.karsi_kasa_id = ks.id
    WHERE kh.id=?");
$st->execute([$id]);
$h = $st->fetch();
if (!$h) { echo '<div class="alert alert-danger">Hareket bulunamadı.</div>'; return; }

if ($h['islem_tipi'] === 'acilis') {
    echo '<div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> Açılış hareketi buradan düzenlenemez. <strong>Kasa Düzenle</strong> sayfasından açılış bakiyesini değiştirin.</div>';
    echo '<a href="'.url('kasa_duzenle', ['id'=>$h['kasa_id']]).'" class="btn btn-warning"><i class="fas fa-edit"></i> Kasayı Düzenle</a> ';
    echo '<a href="'.url('kasa_hareket_goruntule', ['id'=>$h['id']]).'" class="btn btn-secondary">Geri</a>';
    return;
}

// Kredi kartı ödemesine bağlı hareket: kart ödemesi tarafından yönetilir
if (function_exists('kkKasaHareketOdemesi') && ($kkOd = kkKasaHareketOdemesi($db, (int)$h['id']))) {
    echo '<div class="alert alert-warning"><i class="fas fa-credit-card"></i> Bu kasa hareketi bir <strong>kredi kartı ödemesine</strong> bağlı ('
        . htmlspecialchars($kkOd['banka_ad'] . ' ****' . $kkOd['son_dort']) . ', ' . formatMoney($kkOd['tutar']) . ' ₺).<br>'
        . 'Kart borcu ile kasanın tutarlı kalması için ödemeyi <strong>Kredi Kartı Ödemeleri</strong> ekranından düzenleyin.</div>';
    echo '<a href="' . url('kk_odeme_ekle', ['duzenle' => $kkOd['id'], 'donus' => 'liste']) . '" class="btn btn-warning"><i class="fas fa-edit"></i> Ödemeyi Düzenle</a> ';
    echo '<a href="' . url('kk_odemeler', ['kart' => $kkOd['kart_id']]) . '" class="btn btn-outline-primary">Ödemeler</a> ';
    echo '<a href="' . url('kasa_hareket_goruntule', ['id' => $h['id']]) . '" class="btn btn-secondary">Geri</a>';
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $yeni_tarih    = clean($_POST['tarih'] ?? $h['tarih']);
    $yeni_tutar    = safeFloat($_POST['tutar'] ?? 0);
    $yeni_belge_no = clean(trim($_POST['belge_no'] ?? ''));
    $yeni_aciklama = clean(trim($_POST['aciklama'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $yeni_tarih)) {
        $hata = 'Geçersiz tarih.';
    } elseif ($yeni_tutar <= 0) {
        $hata = 'Tutar sıfırdan büyük olmalı.';
    } else {
        try {
            $db->beginTransaction();

            $eski_tutar = (float)$h['tutar'];
            $delta = $yeni_tutar - $eski_tutar;

            // ====== 1) KENDİ KASA HAREKETİNİ GÜNCELLE ======
            // NOT: kasa_bakiye (satır bazlı kronolojik anlık bakiye fotoğrafı) burada
            // artık ELLE delta ile yamanmıyor — çünkü bu satırdan SONRA gelen tüm
            // satırların fotoğrafı bayatlar ve gerçek toplamdan sapar (bu, canlıda
            // tespit edilen "857 vs 500" / "POS kasa 0 görünüyor" hatasının asıl
            // kaynağıydı). Bunun yerine tutar/tarih güncellenir, ardından adım 4'te
            // updateKasaBakiye() ile TÜM kasa kronolojik olarak yeniden hesaplanır.
            $db->prepare("UPDATE `kasa_hareketler`
                SET `tarih`=?, `tutar`=?, `belge_no`=?, `aciklama`=?
                WHERE `id`=?")
               ->execute([$yeni_tarih, $yeni_tutar, $yeni_belge_no, $yeni_aciklama, $id]);

            // ====== 2) BAĞLI CARİ HAREKETİ (tahsilat/tediye) ======
            $etkilenen_cari_id = null;
            if ($h['hareket_id']) {
                $chSt = $db->prepare("SELECT * FROM `hareketler` WHERE `id`=?");
                $chSt->execute([$h['hareket_id']]);
                $ch = $chSt->fetch();
                if ($ch) {
                    $etkilenen_cari_id = $ch['cari_id'];
                    if ($h['islem_tipi'] === 'tahsilat') {
                        $db->prepare("UPDATE `hareketler`
                            SET `tarih`=?, `belge_no`=?, `aciklama`=?, `alacak`=?
                            WHERE `id`=?")
                           ->execute([$yeni_tarih,
                                      ($yeni_belge_no ?: $ch['belge_no']),
                                      $yeni_aciklama ?: $ch['aciklama'],
                                      $yeni_tutar, $ch['id']]);
                    } elseif ($h['islem_tipi'] === 'tediye') {
                        $db->prepare("UPDATE `hareketler`
                            SET `tarih`=?, `belge_no`=?, `aciklama`=?, `borc`=?
                            WHERE `id`=?")
                           ->execute([$yeni_tarih,
                                      ($yeni_belge_no ?: $ch['belge_no']),
                                      $yeni_aciklama ?: $ch['aciklama'],
                                      $yeni_tutar, $ch['id']]);
                    }
                }
            }

            // ====== 3) VIRMAN KARŞI HAREKETİ ======
            $karsi_kasa_id = null;
            if ($h['karsi_hareket_id']) {
                $kSt = $db->prepare("SELECT * FROM `kasa_hareketler` WHERE `id`=?");
                $kSt->execute([$h['karsi_hareket_id']]);
                $kh = $kSt->fetch();
                if ($kh) {
                    $karsi_kasa_id = $kh['kasa_id'];
                    $db->prepare("UPDATE `kasa_hareketler`
                        SET `tarih`=?, `tutar`=?, `aciklama`=?
                        WHERE `id`=?")
                       ->execute([$yeni_tarih, $yeni_tutar,
                                  $yeni_aciklama ?: $kh['aciklama'],
                                  $kh['id']]);
                }
            }

            // ====== 4) BAKİYELERİ GERÇEK HAREKET KAYITLARINDAN YENİDEN HESAPLA ======
            // Her iki kasa (kaynak + varsa virman karşı kasası) ve bağlı cari,
            // artık delta değil, updateKasaBakiye()/updateCariBakiye() ile
            // hareket tablolarından baştan sona kronolojik olarak yeniden kurulur.
            updateKasaBakiye($h['kasa_id']);
            if ($karsi_kasa_id) {
                updateKasaBakiye($karsi_kasa_id);
            }
            if ($etkilenen_cari_id) {
                updateCariBakiye($etkilenen_cari_id);
            }

            $db->commit();
            logActivity('kasa_hareket_duzenle', "Kasa hareketi #$id güncellendi (eski=$eski_tutar, yeni=$yeni_tutar)");
            safeRedirect(url('kasa_hareket_goruntule', ['id'=>$id, 'guncellendi'=>1]));
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}

$islemRenk = ['tahsilat'=>'success','tediye'=>'danger','virman'=>'primary','gelir'=>'info','gider'=>'warning'];
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    <strong>Düzenleme kapsamı:</strong> Tarih, tutar, belge no ve açıklama değiştirilebilir. <br>
    <small>Kasa, cari, karşı kasa veya işlem tipini değiştirmek için <a href="<?= url('kasa_hareket_goruntule', ['id'=>$id]) ?>" class="alert-link">hareketi silip yenisini oluşturun</a>.</small>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>
            <i class="fas fa-edit"></i> Kasa Hareketi Düzenle —
            <span class="badge bg-<?= $islemRenk[$h['islem_tipi']] ?? 'secondary' ?>"><?= kasaIslemAd($h['islem_tipi']) ?></span>
            <small class="text-muted">Fiş: <?= htmlspecialchars($h['fis_no']) ?></small>
        </strong>
        <a href="<?= url('kasa_hareket_goruntule', ['id'=>$id]) ?>" class="btn btn-sm btn-secondary"><i class="fas fa-arrow-left"></i> Geri</a>
    </div>
    <div class="card-body">
        <table class="table table-sm table-bordered mb-3">
            <tr>
                <th width="180">Kasa</th>
                <td><?= htmlspecialchars($h['kasa_kod'].' - '.$h['kasa_ad']) ?> (<?= kasaTipiAd($h['kasa_tip']) ?>)</td>
                <th width="120">Yön</th>
                <td>
                    <?php if ($h['tip']==='giris'): ?>
                        <span class="badge bg-success">GİRİŞ</span>
                    <?php else: ?>
                        <span class="badge bg-danger">ÇIKIŞ</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($h['cari_ad']): ?>
            <tr>
                <th>İlgili Cari</th>
                <td colspan="3"><?= htmlspecialchars($h['cari_kod'].' - '.$h['cari_ad']) ?></td>
            </tr>
            <?php endif; ?>
            <?php if ($h['karsi_kasa_ad']): ?>
            <tr>
                <th>Karşı Kasa</th>
                <td colspan="3"><?= htmlspecialchars($h['karsi_kasa_ad']) ?></td>
            </tr>
            <?php endif; ?>
        </table>

        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= htmlspecialchars($h['tarih']) ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tutar *</label>
                    <div class="input-group">
                        <input type="number" name="tutar" class="form-control form-control-lg" step="0.01" min="0.01" value="<?= htmlspecialchars($h['tutar']) ?>" required>
                        <span class="input-group-text">₺</span>
                    </div>
                    <small class="text-muted">Önceki: <strong><?= formatMoney($h['tutar']) ?> ₺</strong></small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Belge No</label>
                    <input type="text" name="belge_no" class="form-control" maxlength="50" value="<?= htmlspecialchars($h['belge_no'] ?? '') ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($h['aciklama'] ?? '') ?></textarea>
            </div>

            <?php if ($h['hareket_id'] || $h['karsi_hareket_id']): ?>
            <div class="alert alert-warning py-2">
                <small>
                    <i class="fas fa-link"></i> Bu hareket bağlı kayıtları da güncelleyecek:
                    <?php if ($h['hareket_id']): ?><strong>Cari hareketi</strong> + cari bakiyesi<?php endif; ?>
                    <?php if ($h['hareket_id'] && $h['karsi_hareket_id']): ?> ve <?php endif; ?>
                    <?php if ($h['karsi_hareket_id']): ?><strong>Karşı kasa hareketi</strong> + karşı kasa bakiyesi<?php endif; ?>.
                </small>
            </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-success btn-lg"><i class="fas fa-save"></i> Güncelle</button>
            <a href="<?= url('kasa_hareket_goruntule', ['id'=>$id]) ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>
