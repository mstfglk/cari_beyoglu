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
    $kasa_id = safeInt($_POST['kasa_id'] ?? 0);
    $tarih   = clean($_POST['tarih'] ?? date('Y-m-d'));
    $tutar   = safeFloat($_POST['tutar'] ?? 0);
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));
    $belge_no = clean(trim($_POST['belge_no'] ?? ''));

    if (!$kasa_id || $tutar <= 0 || !$aciklama) {
        $hata = 'Kasa, açıklama ve tutar zorunlu.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçersiz tarih.';
    } else {
        try {
            $db->beginTransaction();
            $fis_no = generateKasaFisNo($db, 'gelir');
            kasaHareketYaz($db, [
                'kasa_id'=>$kasa_id, 'tarih'=>$tarih,
                'tip'=>'giris', 'islem_tipi'=>'gelir',
                'tutar'=>$tutar, 'fis_no'=>$fis_no,
                'belge_no'=>$belge_no, 'aciklama'=>$aciklama,
            ]);
            $db->commit();
            logActivity('kasa_gelir', "Gelir girişi: $tutar TL — $aciklama");
            $mesaj = "Gelir kaydedildi. Fiş: <strong>$fis_no</strong>";
            setFlash('success', $mesaj);
            redirectTo('kasa_gelir');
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
    <div class="card-header bg-success text-white">
        <strong><i class="fas fa-arrow-down"></i> Gelir Girişi (Cari Dışı)</strong>
    </div>
    <div class="card-body">
        <div class="alert alert-info">
            <i class="fas fa-info-circle"></i> <strong>Kullanım:</strong> Cariden değil farklı bir kaynaktan gelen tutarlar için kullanın. Örn: kira geliri, faiz, başka şirketten gelen para. Cari bakiyeyi etkilemez, sadece kasa girişi yapılır.
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Kasa *</label>
                    <select name="kasa_id" class="form-select" required>
                        <option value="">Kasa seçin...</option>
                        <?php foreach ($kasaList as $k): ?>
                            <option value="<?= $k['id'] ?>">
                                <?= htmlspecialchars($k['kod'].' - '.$k['ad']) ?>
                                (<?= kasaTipiAd($k['tip']) ?> — <?= formatMoney($k['bakiye']) ?> ₺)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tutar *</label>
                    <div class="input-group">
                        <input type="number" name="tutar" class="form-control form-control-lg" step="0.01" min="0.01" required>
                        <span class="input-group-text">₺</span>
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Belge No</label>
                    <input type="text" name="belge_no" class="form-control" maxlength="50">
                </div>
                <div class="col-md-8 mb-3">
                    <label class="form-label fw-bold">Açıklama *</label>
                    <input type="text" name="aciklama" class="form-control" maxlength="500" required placeholder="Örn: Kira geliri, banka faizi...">
                </div>
            </div>
            <button type="submit" class="btn btn-success btn-lg"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= url('kasalar') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>
