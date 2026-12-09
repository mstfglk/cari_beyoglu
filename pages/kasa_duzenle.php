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

$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Kasa ID gerekli.</div>'; return; }

$stmt = $db->prepare("SELECT * FROM `kasalar` WHERE `id`=?");
$stmt->execute([$id]);
$k = $stmt->fetch();
if (!$k) { echo '<div class="alert alert-danger">Kasa bulunamadı.</div>'; return; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ad  = clean(trim($_POST['ad'] ?? ''));
    $tip = clean($_POST['tip'] ?? 'nakit');
    if (!in_array($tip, ['nakit','banka','pos'], true)) $tip = 'nakit';
    $banka_ad = clean(trim($_POST['banka_ad'] ?? ''));
    $sube     = clean(trim($_POST['sube'] ?? ''));
    $hesap_no = clean(trim($_POST['hesap_no'] ?? ''));
    $iban     = strtoupper(preg_replace('/\s+/', '', clean(trim($_POST['iban'] ?? ''))));
    $para_birimi = clean($_POST['para_birimi'] ?? 'TRY');
    $yeniAcilis = safeFloat($_POST['acilis_bakiye'] ?? 0);
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));

    if (!$ad) {
        $hata = 'Ad zorunlu.';
    } else {
        try {
            $db->beginTransaction();

            $eskiAcilis = (float)$k['acilis_bakiye'];
            $delta = $yeniAcilis - $eskiAcilis;

            $db->prepare("UPDATE `kasalar` SET `ad`=?,`tip`=?,`banka_ad`=?,`sube`=?,`hesap_no`=?,`iban`=?,`para_birimi`=?,`acilis_bakiye`=?,`aciklama`=? WHERE `id`=?")
               ->execute([$ad,$tip,$banka_ad,$sube,$hesap_no,$iban,$para_birimi,$yeniAcilis,$aciklama,$id]);

            // Açılış değiştiyse açılış hareketini de güncelle (yoksa oluştur)
            $ah = $db->prepare("SELECT `id` FROM `kasa_hareketler` WHERE `kasa_id`=? AND `islem_tipi`='acilis' ORDER BY `id` LIMIT 1");
            $ah->execute([$id]);
            $acilisHId = $ah->fetchColumn();
            if ($yeniAcilis != 0) {
                $tip_h = $yeniAcilis > 0 ? 'giris' : 'cikis';
                $tutar = abs($yeniAcilis);
                if ($acilisHId) {
                    // kasa_bakiye burada artık delta ile yamanmıyor; updateKasaBakiye()
                    // aşağıda TÜM kasayı (bu satır dahil, sonraki tüm satırlarıyla
                    // birlikte) kronolojik olarak yeniden hesaplayacak.
                    $db->prepare("UPDATE `kasa_hareketler` SET `tip`=?,`tutar`=? WHERE `id`=?")
                       ->execute([$tip_h, $tutar, $acilisHId]);
                } else {
                    $fis = generateKasaFisNo($db, 'acilis');
                    $db->prepare("INSERT INTO `kasa_hareketler`
                        (`kasa_id`,`tarih`,`tip`,`islem_tipi`,`tutar`,`kasa_bakiye`,`fis_no`,`aciklama`,`created_by`)
                        VALUES (?,?,?,?,?,?,?,?,?)")
                       ->execute([$id, date('Y-m-d'), $tip_h, 'acilis', $tutar, $yeniAcilis, $fis, 'Açılış bakiyesi (sonradan eklendi)', $_SESSION['user_id'] ?? null]);
                }
            } elseif ($acilisHId) {
                // Açılış 0 oldu → hareketi sil
                $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$acilisHId]);
            }

            // Açılış bakiyesi değiştiği/eklendiği/silindiği için kasanın tamamı
            // hareket kayıtlarından baştan sona yeniden hesaplanır (delta yerine).
            updateKasaBakiye($id);

            $db->commit();
            logActivity('kasa_duzenle', "Kasa #$id güncellendi");
            $mesaj = 'Kasa güncellendi.';
            setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
            redirectTo('kasalar');
            $stmt->execute([$id]); $k = $stmt->fetch();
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
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="fas fa-edit"></i> Kasa Düzenle — <?= htmlspecialchars($k['kod']) ?></strong>
        <div>
            <span class="me-2">Mevcut Bakiye:
                <strong class="<?= $k['bakiye']<0?'text-danger':'text-success' ?>">
                    <?= formatMoney($k['bakiye']) ?> ₺
                </strong>
            </span>
            <a href="<?= url('kasa_ekstre', ['id'=>$k['id']]) ?>" class="btn btn-sm btn-info"><i class="fas fa-file-alt"></i> Ekstre</a>
        </div>
    </div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Kasa Kodu</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($k['kod']) ?>" disabled>
                    <small class="text-muted">Kod değiştirilemez.</small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Ad *</label>
                    <input type="text" name="ad" class="form-control" value="<?= htmlspecialchars($k['ad']) ?>" required maxlength="150">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Tip *</label>
                    <select name="tip" class="form-select" id="tipSelect" required>
                        <option value="nakit" <?= $k['tip']==='nakit'?'selected':'' ?>>Nakit Kasa</option>
                        <option value="banka" <?= $k['tip']==='banka'?'selected':'' ?>>Banka Hesabı</option>
                        <option value="pos"   <?= $k['tip']==='pos'?'selected':'' ?>>POS / Kredi Kartı</option>
                    </select>
                </div>
            </div>

            <div id="bankaAlanlari">
                <hr>
                <h6 class="text-muted"><i class="fas fa-university"></i> Banka Bilgileri</h6>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Banka Adı</label>
                        <input type="text" name="banka_ad" class="form-control" value="<?= htmlspecialchars($k['banka_ad'] ?? '') ?>" maxlength="100">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Şube</label>
                        <input type="text" name="sube" class="form-control" value="<?= htmlspecialchars($k['sube'] ?? '') ?>" maxlength="100">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Hesap No</label>
                        <input type="text" name="hesap_no" class="form-control" value="<?= htmlspecialchars($k['hesap_no'] ?? '') ?>" maxlength="50">
                    </div>
                    <div class="col-md-8 mb-3">
                        <label class="form-label">IBAN</label>
                        <input type="text" name="iban" class="form-control text-uppercase" value="<?= htmlspecialchars($k['iban'] ?? '') ?>" maxlength="40">
                    </div>
                </div>
            </div>

            <hr>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Para Birimi</label>
                    <select name="para_birimi" class="form-select">
                        <?php foreach (['TRY'=>'₺ TL','USD'=>'$ USD','EUR'=>'€ EUR','GBP'=>'£ GBP'] as $kk=>$vv): ?>
                            <option value="<?= $kk ?>" <?= $k['para_birimi']===$kk?'selected':'' ?>><?= $vv ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Açılış Bakiyesi</label>
                    <div class="input-group">
                        <input type="number" name="acilis_bakiye" class="form-control" step="0.01" value="<?= htmlspecialchars($k['acilis_bakiye']) ?>">
                        <span class="input-group-text">₺</span>
                    </div>
                    <small class="text-warning">Dikkat: açılış değişirse mevcut bakiye delta kadar güncellenir.</small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" value="<?= htmlspecialchars($k['aciklama'] ?? '') ?>" maxlength="500">
                </div>
            </div>

            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Güncelle</button>
            <a href="<?= url('kasalar') ?>" class="btn btn-secondary">Geri</a>
        </form>
    </div>
</div>

<script>
(function(){
    const sel = document.getElementById('tipSelect');
    const banka = document.getElementById('bankaAlanlari');
    function toggle() {
        banka.style.display = (sel.value === 'banka' || sel.value === 'pos') ? 'block' : 'none';
    }
    sel.addEventListener('change', toggle);
    toggle();
})();
</script>
