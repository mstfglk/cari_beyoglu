<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cari_id = safeInt($_POST['cari_id'] ?? 0);
    $tarih = clean($_POST['tarih'] ?? date('Y-m-d'));
    $belge_no = clean(trim($_POST['belge_no'] ?? ''));
    $belge_tipi = clean($_POST['belge_tipi'] ?? '');
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));
    $borc = safeFloat($_POST['borc'] ?? 0);
    $alacak = safeFloat($_POST['alacak'] ?? 0);

    // Tarih doğrulama
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçerli bir tarih girin!';
    } elseif (!$cari_id || !$tarih || !$belge_tipi) {
        $hata = 'Cari, Tarih ve Belge Tipi zorunludur!';
    } elseif ($borc == 0 && $alacak == 0) {
        $hata = 'Borç veya Alacak tutarından birini girin!';
    } elseif ($borc < 0 || $alacak < 0) {
        $hata = 'Tutar negatif olamaz!';
    } else {
        // Cari var mı kontrol
        $check = $db->prepare("SELECT COUNT(*) FROM `cariler` WHERE `id`=? AND `is_active`=1");
        $check->execute([$cari_id]);
        if ($check->fetchColumn() == 0) {
            $hata = 'Geçersiz cari seçimi!';
        } else {
            try {
                $db->beginTransaction();
                $stmt = $db->prepare("INSERT INTO `hareketler` (`cari_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?)");
                $stmt->execute([$cari_id, $tarih, $belge_no, $belge_tipi, $aciklama, $borc, $alacak, $_SESSION['user_id']]);

                // Artımlı toplama yerine tek güvenilir kaynaktan (hareketler SUM'ı) yeniden hesapla —
                // INSERT başarılı olup bu adım araya giren bir hatayla yarım kalırsa bile bir sonraki
                // çağrıda kendiliğinden düzelir.
                updateCariBakiye($cari_id);
                $db->commit();

                logActivity('hareket_ekle', "Hareket eklendi: Cari=$cari_id, Borç=$borc, Alacak=$alacak");
                $mesaj = 'Hareket başarıyla eklendi!';
                setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
                redirectTo('hareketler');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Hareket eklenemedi: ' . $e->getMessage();
            }
        }
    }
}
?>

<?php if ($mesaj): ?>
    <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div>
<?php endif; ?>
<?php if ($hata): ?>
    <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['kod'] . ' - ' . $c['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Belge No</label>
                    <input type="text" name="belge_no" class="form-control" maxlength="50">
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Belge Tipi *</label>
                    <select name="belge_tipi" class="form-select" required>
                        <option value="">Seçin</option>
                        <option value="Fatura">Fatura</option>
                        <option value="İrsaliye">İrsaliye</option>
                        <option value="Tahsilat">Tahsilat</option>
                        <option value="Ödeme">Ödeme</option>
                        <option value="Açılış">Açılış Fişi</option>
                        <option value="Virman">Virman</option>
                        <option value="Diğer">Diğer</option>
                    </select>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Ödeme Tutarı</label>
                    <div class="input-group">
                        <input type="number" name="borc" class="form-control" step="0.01" min="0" value="0">
                        <span class="input-group-text">₺</span>
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Tahsilat Tutarı</label>
                    <div class="input-group">
                        <input type="number" name="alacak" class="form-control" step="0.01" min="0" value="0">
                        <span class="input-group-text">₺</span>
                    </div>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="2" maxlength="500"></textarea>
            </div>
            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= url('hareketler') ?>" class="btn btn-secondary">İptal</a>
        </form>
    </div>
</div>

<!-- Select2 — Cari arama için -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(function() {
    $('#cariSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara (kod veya ad)...',
        width: '100%'
    });
});
</script>