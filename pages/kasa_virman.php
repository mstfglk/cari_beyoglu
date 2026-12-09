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
    $db->query("SELECT 1 FROM `kasalar` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kasalar` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>kasalar</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}

$mesaj = $hata = '';

$kasaList = $db->query("SELECT `id`,`kod`,`ad`,`tip`,`bakiye` FROM `kasalar` WHERE `is_active`=1 ORDER BY `tip`,`kod`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kaynak_id = safeInt($_POST['kaynak_id'] ?? 0);
    $hedef_id  = safeInt($_POST['hedef_id'] ?? 0);
    $tarih   = clean($_POST['tarih'] ?? date('Y-m-d'));
    $tutar   = safeFloat($_POST['tutar'] ?? 0);
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));

    if (!$kaynak_id || !$hedef_id || $tutar <= 0) {
        $hata = 'Kaynak kasa, hedef kasa ve sıfırdan büyük tutar zorunlu.';
    } elseif ($kaynak_id === $hedef_id) {
        $hata = 'Kaynak ve hedef kasa farklı olmalı.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçersiz tarih.';
    } else {
        try {
            $db->beginTransaction();

            $kc = $db->prepare("SELECT `ad` FROM `kasalar` WHERE `id`=? AND `is_active`=1");
            $kc->execute([$kaynak_id]); $kaynakAd = $kc->fetchColumn();
            $kc->execute([$hedef_id]);  $hedefAd  = $kc->fetchColumn();
            if (!$kaynakAd || !$hedefAd) throw new Exception('Kasa bulunamadı.');

            $fis_no = generateKasaFisNo($db, 'virman');
            $aciklamaOrtak = $aciklama ?: "Virman: $kaynakAd → $hedefAd";

            // Kaynak — çıkış
            $cikis_id = kasaHareketYaz($db, [
                'kasa_id' => $kaynak_id, 'tarih' => $tarih,
                'tip' => 'cikis', 'islem_tipi' => 'virman',
                'tutar' => $tutar, 'karsi_kasa_id' => $hedef_id,
                'fis_no' => $fis_no,
                'aciklama' => "→ $hedefAd: $aciklamaOrtak",
            ]);
            // Hedef — giriş
            $giris_id = kasaHareketYaz($db, [
                'kasa_id' => $hedef_id, 'tarih' => $tarih,
                'tip' => 'giris', 'islem_tipi' => 'virman',
                'tutar' => $tutar, 'karsi_kasa_id' => $kaynak_id,
                'karsi_hareket_id' => $cikis_id,
                'fis_no' => $fis_no,
                'aciklama' => "← $kaynakAd: $aciklamaOrtak",
            ]);
            // İlk hareketin karsi_hareket_id'sini güncelle
            $db->prepare("UPDATE `kasa_hareketler` SET `karsi_hareket_id`=? WHERE `id`=?")->execute([$giris_id, $cikis_id]);

            $db->commit();
            logActivity('kasa_virman', "Virman: $kaynakAd → $hedefAd, $tutar TL");
            $mesaj = "Virman başarıyla kaydedildi. Fiş No: <strong>$fis_no</strong>";
            setFlash('success', $mesaj);
            redirectTo('kasa_virman');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header bg-primary text-white">
        <strong><i class="fas fa-exchange-alt"></i> Virman — Kasalar Arası Transfer</strong>
    </div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row align-items-end">
                <div class="col-md-5 mb-3">
                    <label class="form-label fw-bold text-danger">Kaynak Kasa (Çıkış) *</label>
                    <select name="kaynak_id" class="form-select" required>
                        <option value="">Kasa seçin...</option>
                        <?php foreach ($kasaList as $k): ?>
                            <option value="<?= $k['id'] ?>">
                                <?= htmlspecialchars($k['kod'].' - '.$k['ad']) ?>
                                (<?= kasaTipiAd($k['tip']) ?> — <?= formatMoney($k['bakiye']) ?> ₺)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 text-center mb-3">
                    <i class="fas fa-arrow-right fa-2x text-primary"></i>
                </div>
                <div class="col-md-5 mb-3">
                    <label class="form-label fw-bold text-success">Hedef Kasa (Giriş) *</label>
                    <select name="hedef_id" class="form-select" required>
                        <option value="">Kasa seçin...</option>
                        <?php foreach ($kasaList as $k): ?>
                            <option value="<?= $k['id'] ?>">
                                <?= htmlspecialchars($k['kod'].' - '.$k['ad']) ?>
                                (<?= kasaTipiAd($k['tip']) ?> — <?= formatMoney($k['bakiye']) ?> ₺)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Tutar *</label>
                    <div class="input-group">
                        <input type="number" name="tutar" class="form-control form-control-lg" step="0.01" min="0.01" required>
                        <span class="input-group-text">₺</span>
                    </div>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <input type="text" name="aciklama" class="form-control" maxlength="500" placeholder="Notlar...">
            </div>
            <button type="submit" class="btn btn-primary btn-lg"><i class="fas fa-save"></i> Virmanı Kaydet</button>
            <a href="<?= url('kasalar') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>
