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

// Otomatik kod öner
function nextKasaKod($db) {
    $son = $db->query("SELECT `kod` FROM `kasalar` WHERE `kod` LIKE 'K%' ORDER BY `id` DESC LIMIT 1")->fetchColumn();
    $n = $son ? intval(substr($son, 1)) + 1 : 1;
    return 'K' . str_pad($n, 3, '0', STR_PAD_LEFT);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kod = clean(trim($_POST['kod'] ?? ''));
    $ad  = clean(trim($_POST['ad'] ?? ''));
    $tip = clean($_POST['tip'] ?? 'nakit');
    if (!in_array($tip, ['nakit','banka','pos'], true)) $tip = 'nakit';
    $banka_ad = clean(trim($_POST['banka_ad'] ?? ''));
    $sube     = clean(trim($_POST['sube'] ?? ''));
    $hesap_no = clean(trim($_POST['hesap_no'] ?? ''));
    $iban     = clean(trim($_POST['iban'] ?? ''));
    $iban     = strtoupper(preg_replace('/\s+/', '', $iban));
    $para_birimi = clean($_POST['para_birimi'] ?? 'TRY');
    $acilis = safeFloat($_POST['acilis_bakiye'] ?? 0);
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));

    if (!$kod || !$ad) {
        $hata = 'Kod ve ad zorunlu.';
    } else {
        $chk = $db->prepare("SELECT COUNT(*) FROM `kasalar` WHERE `kod`=?");
        $chk->execute([$kod]);
        if ($chk->fetchColumn() > 0) {
            $hata = 'Bu kod zaten kullanımda.';
        } else {
            try {
                $db->beginTransaction();
                $st = $db->prepare("INSERT INTO `kasalar`
                    (`kod`,`ad`,`tip`,`banka_ad`,`sube`,`hesap_no`,`iban`,`para_birimi`,`acilis_bakiye`,`bakiye`,`aciklama`,`created_by`)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
                $st->execute([$kod,$ad,$tip,$banka_ad,$sube,$hesap_no,$iban,$para_birimi,$acilis,$acilis,$aciklama,$_SESSION['user_id'] ?? null]);
                $kasa_id = (int)$db->lastInsertId();

                // Açılış bakiyesi varsa açılış hareketi yaz (bakiyeyi tekrar artırmasın diye doğrudan ekliyoruz)
                if ($acilis != 0) {
                    $tip_h = $acilis > 0 ? 'giris' : 'cikis';
                    $tutar = abs($acilis);
                    $fis = generateKasaFisNo($db, 'acilis');
                    $ins = $db->prepare("INSERT INTO `kasa_hareketler`
                        (`kasa_id`,`tarih`,`tip`,`islem_tipi`,`tutar`,`kasa_bakiye`,`fis_no`,`aciklama`,`created_by`)
                        VALUES (?,?,?,?,?,?,?,?,?)");
                    $ins->execute([$kasa_id, date('Y-m-d'), $tip_h, 'acilis', $tutar, $acilis, $fis, 'Açılış bakiyesi', $_SESSION['user_id'] ?? null]);
                }

                $db->commit();
                logActivity('kasa_ekle', "Kasa eklendi: $kod - $ad");
                safeRedirect(url('kasalar'));
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Hata: ' . $e->getMessage();
            }
        }
    }
}

$onerilenKod = nextKasaKod($db);
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header"><strong><i class="fas fa-plus"></i> Yeni Kasa / Banka Hesabı</strong></div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Kasa Kodu *</label>
                    <input type="text" name="kod" class="form-control" value="<?= htmlspecialchars($_POST['kod'] ?? $onerilenKod) ?>" required maxlength="20">
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Ad *</label>
                    <input type="text" name="ad" class="form-control" value="<?= htmlspecialchars($_POST['ad'] ?? '') ?>" required maxlength="150" placeholder="Örn: Merkez Nakit Kasa, İş Bankası TL">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Tip *</label>
                    <select name="tip" class="form-select" id="tipSelect" required>
                        <?php $secili = $_POST['tip'] ?? 'nakit'; ?>
                        <option value="nakit"  <?= $secili==='nakit'?'selected':'' ?>>Nakit Kasa</option>
                        <option value="banka"  <?= $secili==='banka'?'selected':'' ?>>Banka Hesabı</option>
                        <option value="pos"    <?= $secili==='pos'?'selected':'' ?>>POS / Kredi Kartı</option>
                    </select>
                </div>
            </div>

            <div id="bankaAlanlari" style="display:none">
                <hr>
                <h6 class="text-muted"><i class="fas fa-university"></i> Banka Bilgileri</h6>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Banka Adı</label>
                        <input type="text" name="banka_ad" class="form-control" value="<?= htmlspecialchars($_POST['banka_ad'] ?? '') ?>" maxlength="100">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Şube</label>
                        <input type="text" name="sube" class="form-control" value="<?= htmlspecialchars($_POST['sube'] ?? '') ?>" maxlength="100">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Hesap No</label>
                        <input type="text" name="hesap_no" class="form-control" value="<?= htmlspecialchars($_POST['hesap_no'] ?? '') ?>" maxlength="50">
                    </div>
                    <div class="col-md-8 mb-3">
                        <label class="form-label">IBAN</label>
                        <input type="text" name="iban" class="form-control text-uppercase" value="<?= htmlspecialchars($_POST['iban'] ?? '') ?>" maxlength="40" placeholder="TR00 0000 0000 0000 0000 0000 00">
                    </div>
                </div>
            </div>

            <hr>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Para Birimi</label>
                    <select name="para_birimi" class="form-select">
                        <?php $pb = $_POST['para_birimi'] ?? 'TRY';
                            foreach (['TRY'=>'₺ TL','USD'=>'$ USD','EUR'=>'€ EUR','GBP'=>'£ GBP'] as $k=>$v): ?>
                            <option value="<?= $k ?>" <?= $pb===$k?'selected':'' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Açılış Bakiyesi</label>
                    <div class="input-group">
                        <input type="number" name="acilis_bakiye" class="form-control" step="0.01" value="<?= htmlspecialchars($_POST['acilis_bakiye'] ?? '0') ?>">
                        <span class="input-group-text">₺</span>
                    </div>
                    <small class="text-muted">Negatif değer de girilebilir.</small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" value="<?= htmlspecialchars($_POST['aciklama'] ?? '') ?>" maxlength="500">
                </div>
            </div>

            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= url('kasalar') ?>" class="btn btn-secondary">İptal</a>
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
