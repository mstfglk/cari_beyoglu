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

$cariList = $db->query("SELECT `id`,`kod`,`ad`,`bakiye` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$kasaList = $db->query("SELECT `id`,`kod`,`ad`,`tip`,`bakiye` FROM `kasalar` WHERE `is_active`=1 ORDER BY `tip`,`kod`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cari_id = safeInt($_POST['cari_id'] ?? 0);
    $kasa_id = safeInt($_POST['kasa_id'] ?? 0);
    $tarih   = clean($_POST['tarih'] ?? date('Y-m-d'));
    $tutar   = safeFloat($_POST['tutar'] ?? 0);
    $belge_no = clean(trim($_POST['belge_no'] ?? ''));
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));

    if (!$cari_id || !$kasa_id || $tutar <= 0) {
        $hata = 'Cari, kasa ve sıfırdan büyük tutar zorunlu.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçersiz tarih.';
    } else {
        try {
            $db->beginTransaction();

            $c = $db->prepare("SELECT `ad` FROM `cariler` WHERE `id`=? AND `is_active`=1");
            $c->execute([$cari_id]);
            $cariAd = $c->fetchColumn();
            if (!$cariAd) throw new Exception('Cari bulunamadı.');

            $kc = $db->prepare("SELECT `ad`,`bakiye` FROM `kasalar` WHERE `id`=? AND `is_active`=1");
            $kc->execute([$kasa_id]);
            $kasaRow = $kc->fetch();
            if (!$kasaRow) throw new Exception('Kasa bulunamadı.');

            $fis_no = generateKasaFisNo($db, 'tediye');

            // 1) Cari hareketi — borç (tediye → bakiye artar)
            $hAciklama = ($aciklama ? $aciklama . ' — ' : '') . "Ödeme ({$kasaRow['ad']}) [Fiş: $fis_no]";
            $hIns = $db->prepare("INSERT INTO `hareketler`
                (`cari_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`)
                VALUES (?,?,?,?,?,?,?,?)");
            $hIns->execute([$cari_id, $tarih, ($belge_no ?: $fis_no), 'Ödeme', $hAciklama, $tutar, 0, $_SESSION['user_id'] ?? null]);
            $hareket_id = (int)$db->lastInsertId();

            $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? WHERE `id`=?")->execute([$tutar, $cari_id]);

            // 2) Kasa hareketi — çıkış
            $kasa_hareket_id = kasaHareketYaz($db, [
                'kasa_id'    => $kasa_id,
                'tarih'      => $tarih,
                'tip'        => 'cikis',
                'islem_tipi' => 'tediye',
                'tutar'      => $tutar,
                'cari_id'    => $cari_id,
                'hareket_id' => $hareket_id,
                'fis_no'     => $fis_no,
                'belge_no'   => $belge_no,
                'aciklama'   => $aciklama ?: "$cariAd ödemesi",
            ]);

            $db->prepare("UPDATE `hareketler` SET `kasa_hareket_id`=? WHERE `id`=?")->execute([$kasa_hareket_id, $hareket_id]);

            $db->commit();
            logActivity('kasa_tediye', "Tediye: $cariAd, $tutar TL, kasa={$kasaRow['ad']}");
            $mesaj = "Ödeme başarıyla kaydedildi. Fiş No: <strong>$fis_no</strong>";
            setFlash('success', $mesaj);
            redirectTo('kasa_tediye');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<style>.select2-container{width:100% !important}</style>

<div class="card">
    <div class="card-header bg-danger text-white">
        <strong><i class="fas fa-money-bill-wave"></i> Tediye — Cariye / Tedarikçiye Ödeme</strong>
    </div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Cari (Kime) *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari seçin...</option>
                        <?php foreach ($cariList as $c): ?>
                            <option value="<?= $c['id'] ?>" data-bakiye="<?= $c['bakiye'] ?>">
                                <?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?>
                                (Bakiye: <?= formatMoney($c['bakiye']) ?> ₺)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small id="cariBakiye" class="text-muted"></small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Kasa / Hesap (Nereden) *</label>
                    <select name="kasa_id" class="form-select" required>
                        <option value="">Kasa seçin...</option>
                        <?php foreach ($kasaList as $k): ?>
                            <option value="<?= $k['id'] ?>">
                                <?= htmlspecialchars($k['kod'].' - '.$k['ad']) ?>
                                (<?= kasaTipiAd($k['tip']) ?> — Bakiye: <?= formatMoney($k['bakiye']) ?> ₺)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row">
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
                <div class="col-md-3 mb-3">
                    <label class="form-label">Belge No</label>
                    <input type="text" name="belge_no" class="form-control" maxlength="50" placeholder="Çek/dekont/makbuz no">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label d-block">&nbsp;</label>
                    <button type="button" class="btn btn-outline-secondary w-100" onclick="bakiyeyiAl()" title="Cariye olan borcun tamamını yaz">
                        <i class="fas fa-equals"></i> Borcun Tamamı
                    </button>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="2" maxlength="500"></textarea>
            </div>
            <button type="submit" class="btn btn-danger btn-lg"><i class="fas fa-save"></i> Ödemeyi Kaydet</button>
            <a href="<?= url('kasalar') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(function(){
    $('#cariSelect').select2({theme:'bootstrap-5', placeholder:'Cari seçin veya arayın...'});
    $('#cariSelect').on('change', function(){
        var b = parseFloat($(this).find(':selected').data('bakiye') || 0);
        $('#cariBakiye').html(b < 0
            ? '<span class="text-success">Bakiye: '+Math.abs(b).toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺ (Siz cariye BORÇLUSUNUZ)</span>'
            : (b > 0
                ? '<span class="text-danger">Bakiye: '+b.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺ (Cari size borçlu)</span>'
                : '<span class="text-muted">Bakiye sıfır</span>'));
    });
});
function bakiyeyiAl() {
    var b = parseFloat($('#cariSelect').find(':selected').data('bakiye') || 0);
    if (b < 0) $('input[name=tutar]').val(Math.abs(b).toFixed(2));
    else alert('Cariye borcunuz yok.');
}
</script>
