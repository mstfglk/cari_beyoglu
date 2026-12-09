<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
require_once __DIR__ . '/../includes/barkod_helper.php';
checkCSRF();
$db = getDB();
$mesaj = ''; $hata = '';
$kategoriler = $db->query("SELECT * FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$urunMarkalari = $db->query("SELECT * FROM `urun_markalari` WHERE `is_active`=1 ORDER BY `siralama`,`ad`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $db->beginTransaction();
        $yeni = urunOlustur($db, [
            'kod'         => clean(trim($_POST['kod'] ?? '')),
            'ad'          => clean(trim($_POST['ad'] ?? '')),
            'barkod'      => clean(trim($_POST['barkod'] ?? '')),
            'raf_kodu'    => clean(trim($_POST['raf_kodu'] ?? '')),
            'kategori_id' => safeInt($_POST['kategori_id'] ?? 0) ?: null,
            'marka_id'    => safeInt($_POST['marka_id'] ?? 0) ?: null,
            'birim'       => clean($_POST['birim'] ?? 'Adet'),
            'alis_fiyat'  => safeFloat($_POST['alis_fiyat'] ?? 0),
            'satis_fiyat' => safeFloat($_POST['satis_fiyat'] ?? 0),
            'kdv_orani'   => safeFloat($_POST['kdv_orani'] ?? 0),
            'miktar'      => safeFloat($_POST['miktar'] ?? 0),
            'min_miktar'  => safeFloat($_POST['min_miktar'] ?? 0),
            'aciklama'    => clean(trim($_POST['aciklama'] ?? '')),
        ], (int)$_SESSION['user_id']);

        // Resim upload (varsa) — ürün id'si gerektiği için oluşturmadan sonra
        if (!empty($_FILES['resim']['name'])) {
            $resimAd = urunResimUpload($_FILES['resim'], $yeni['kod']);
            if ($resimAd) {
                $db->prepare("UPDATE `stok` SET resim = ? WHERE id = ?")->execute([$resimAd, $yeni['id']]);
            }
        }

        $db->commit();
        logActivity('stok_ekle', "Ürün eklendi: {$yeni['kod']} - {$yeni['ad']}");
        setFlash('success', '<i class="fas fa-check-circle"></i> Ürün başarıyla eklendi! (' . htmlspecialchars($yeni['kod']) . ')');
        redirectTo('stok');
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $hata = $e->getMessage();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $hata = 'Kayıt hatası: ' . $e->getMessage();
    }
}

$yeniKod = yeniStokKodu($db);
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" enctype="multipart/form-data" id="stokEkleForm">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Ürün Kodu *</label>
                    <input type="text" name="kod" class="form-control" value="<?= htmlspecialchars($yeniKod) ?>" required pattern="[A-Za-z0-9\-_]+" maxlength="30">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Barkod <small class="text-muted">(boş bırak otomatik üret)</small></label>
                    <input type="text" name="barkod" class="form-control" maxlength="50" placeholder="869... veya boş bırak">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Raf Kodu</label>
                    <input type="text" name="raf_kodu" class="form-control" placeholder="Örn: A1-R3" maxlength="50">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Ürün Adı *</label>
                    <input type="text" name="ad" class="form-control" required maxlength="200">
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Kategori</label>
                    <select name="kategori_id" class="form-select">
                        <option value="">Seçin</option>
                        <?php foreach ($kategoriler as $k): ?>
                            <option value="<?= $k['id'] ?>"><?= htmlspecialchars($k['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Marka</label>
                    <select name="marka_id" class="form-select">
                        <option value="">Seçin</option>
                        <?php foreach ($urunMarkalari as $mk): ?>
                            <option value="<?= $mk['id'] ?>"><?= htmlspecialchars($mk['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Birim</label>
                    <select name="birim" class="form-select">
                        <option>Adet</option><option>Kg</option><option>Lt</option>
                        <option>Mt</option><option>Paket</option><option>Kutu</option>
                        <option>Torba</option><option>Koli</option>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">KDV Oranı %</label>
                    <select name="kdv_orani" class="form-select">
                        <option value="0" selected>%0</option>
                        <option value="1">%1</option>
                        <option value="10">%10</option>
                        <option value="20">%20</option>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Alış Fiyatı (Maliyet) *</label>
                    <input type="number" name="alis_fiyat" id="se_alis" class="form-control" step="0.01" min="0.01" value="" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Satış Fiyatı</label>
                    <input type="number" name="satis_fiyat" id="se_satis" class="form-control" step="0.01" min="0" value="0">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Açılış Miktarı</label>
                    <input type="number" name="miktar" class="form-control" step="0.001" min="0" value="0">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Minimum Miktar</label>
                    <input type="number" name="min_miktar" class="form-control" step="0.001" min="0" value="0">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="3" maxlength="500" placeholder="Ürünle ilgili notlar..."></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label"><i class="fas fa-image"></i> Ürün Resmi <small class="text-muted">(opsiyonel, max 5MB — JPG, PNG, WEBP)</small></label>
                <input type="file" name="resim" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                <small class="text-muted">Resim yüklendiğinde otomatik 200x200 thumbnail oluşturulur.</small>
            </div>
            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= url('stok') ?>" class="btn btn-secondary">İptal</a>
        </form>
    </div>
</div>

<script>
document.getElementById('stokEkleForm').addEventListener('submit', function (e) {
    var alis = parseFloat(document.getElementById('se_alis').value) || 0;
    if (alis <= 0) {
        alert('Maliyet (alış fiyatı) girilmesi zorunludur, 0 olamaz.');
        e.preventDefault();
    }
});
</script>
