<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
require_once __DIR__ . '/../includes/barkod_helper.php';
checkCSRF();
$db = getDB();
$mesaj = ''; $hata = '';
$id = safeInt($_GET['id'] ?? 0);

$stmt = $db->prepare("SELECT * FROM `stok` WHERE `id`=?");
$stmt->execute([$id]);
$urun = $stmt->fetch();

if (!$urun) { echo '<div class="alert alert-danger">Ürün bulunamadı!</div>'; return; }

$kategoriler = $db->query("SELECT * FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$urunMarkalari = $db->query("SELECT * FROM `urun_markalari` WHERE `is_active`=1 ORDER BY `siralama`,`ad`")->fetchAll();

// Resim sil aksiyonu
if (($_GET['action'] ?? '') === 'resim_sil' && !empty($urun['resim'])) {
    urunResimSil($urun['resim']);
    $db->prepare("UPDATE `stok` SET resim = NULL WHERE id = ?")->execute([$id]);
    setFlash('success', 'Resim silindi.');
    redirectTo('stok_duzenle', ['id' => $id]);
}

// Ağırlıklı ortalama maliyeti stok hareket geçmişinden yeniden hesapla
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'maliyet_hesapla') {
    $yeni = stokMaliyetYenidenHesapla($db, $id);
    if ($yeni === null) {
        setFlash('warning', '<i class="fas fa-info-circle"></i> Bu ürün için kayıtlı alış hareketi yok — maliyet değiştirilmedi. Elle girebilirsiniz.');
    } else {
        logActivity('stok_maliyet_hesapla', "{$urun['kod']}: {$urun['alis_fiyat']} → {$yeni}");
        setFlash('success', '<i class="fas fa-calculator"></i> Ağırlıklı ortalama maliyet yeniden hesaplandı: <strong>' . formatMoney($yeni) . ' ₺</strong> (önceki: ' . formatMoney($urun['alis_fiyat']) . ' ₺)');
    }
    redirectTo('stok_duzenle', ['id' => $id]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ad          = clean(trim($_POST['ad'] ?? ''));
    $barkod      = clean(trim($_POST['barkod'] ?? ''));
    $raf_kodu    = clean(trim($_POST['raf_kodu'] ?? ''));
    $kategori_id = safeInt($_POST['kategori_id'] ?? 0) ?: null;
    $marka_id    = safeInt($_POST['marka_id'] ?? 0) ?: null;
    $birim       = clean($_POST['birim'] ?? 'Adet');
    $alis_fiyat  = safeFloat($_POST['alis_fiyat'] ?? 0);
    $satis_fiyat = safeFloat($_POST['satis_fiyat'] ?? 0);
    $kdv_orani   = safeFloat($_POST['kdv_orani'] ?? 0);
    $min_miktar  = safeFloat($_POST['min_miktar'] ?? 0);
    $aciklama    = clean(trim($_POST['aciklama'] ?? ''));

    if (!$ad) {
        $hata = 'Ürün adı zorunludur!';
    } elseif ($alis_fiyat < 0 || $satis_fiyat < 0) {
        $hata = 'Fiyat negatif olamaz!';
    } else {
        // Barkod boşsa otomatik üret
        if (empty($barkod)) {
            $barkod = autoUretBarkod($db, $id);
        }
        $stmt = $db->prepare("UPDATE `stok` SET `barkod`=?,`raf_kodu`=?,`ad`=?,`kategori_id`=?,`marka_id`=?,`birim`=?,`alis_fiyat`=?,`satis_fiyat`=?,`kdv_orani`=?,`min_miktar`=?,`aciklama`=? WHERE `id`=?");
        $stmt->execute([$barkod, $raf_kodu, $ad, $kategori_id, $marka_id, $birim, $alis_fiyat, $satis_fiyat, $kdv_orani, $min_miktar, $aciklama, $id]);

        // Resim upload (varsa)
        if (!empty($_FILES['resim']['name'])) {
            // Eski resmi sil
            if (!empty($urun['resim'])) urunResimSil($urun['resim']);
            // Yenisini yükle
            $resimAd = urunResimUpload($_FILES['resim'], $urun['kod']);
            if ($resimAd) {
                $db->prepare("UPDATE `stok` SET resim = ? WHERE id = ?")->execute([$resimAd, $id]);
            }
        }

        logActivity('stok_duzenle', "Ürün düzenlendi: {$urun['kod']} - $ad");
        $mesaj = 'Ürün güncellendi!';
        setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
        redirectTo('stok');
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header bg-white">
        <h5><i class="fas fa-edit"></i> <?= htmlspecialchars($urun['kod'] . ' - ' . $urun['ad']) ?> | Mevcut Stok: <strong><?= $urun['miktar'] ?> <?= htmlspecialchars($urun['birim']) ?></strong></h5>
    </div>
    <div class="card-body">
        <form method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Ürün Kodu</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($urun['kod']) ?>" disabled>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Barkod</label>
                    <input type="text" name="barkod" class="form-control" value="<?= htmlspecialchars($urun['barkod'] ?? '') ?>" maxlength="50">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Raf Kodu</label>
                    <input type="text" name="raf_kodu" class="form-control" value="<?= htmlspecialchars($urun['raf_kodu'] ?? '') ?>" placeholder="Örn: A1-R3" maxlength="50">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Ürün Adı *</label>
                    <input type="text" name="ad" class="form-control" value="<?= htmlspecialchars($urun['ad']) ?>" required maxlength="200">
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Kategori</label>
                    <select name="kategori_id" class="form-select">
                        <option value="">Seçin</option>
                        <?php foreach ($kategoriler as $k): ?>
                            <option value="<?= $k['id'] ?>" <?= $urun['kategori_id'] == $k['id'] ? 'selected' : '' ?>><?= htmlspecialchars($k['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Marka</label>
                    <select name="marka_id" class="form-select">
                        <option value="">Seçin</option>
                        <?php foreach ($urunMarkalari as $mk): ?>
                            <option value="<?= $mk['id'] ?>" <?= $urun['marka_id'] == $mk['id'] ? 'selected' : '' ?>><?= htmlspecialchars($mk['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Birim</label>
                    <select name="birim" class="form-select">
                        <?php foreach (['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'] as $b): ?>
                            <option <?= $urun['birim'] === $b ? 'selected' : '' ?>><?= $b ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">KDV %</label>
                    <select name="kdv_orani" class="form-select">
                        <?php foreach ([0,1,10,20] as $k): ?>
                            <option value="<?= $k ?>" <?= $urun['kdv_orani'] == $k ? 'selected' : '' ?>>%<?= $k ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">Alış Fiyatı <small class="text-muted">(ağırlıklı ort. maliyet)</small></label>
                    <input type="number" name="alis_fiyat" class="form-control" step="0.01" min="0" value="<?= $urun['alis_fiyat'] ?>">
                    <button type="submit" form="maliyetHesaplaForm" class="btn btn-sm btn-outline-secondary mt-1" title="Alış hareket geçmişinden yeniden hesapla">
                        <i class="fas fa-calculator"></i> Maliyeti yeniden hesapla
                    </button>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Satış Fiyatı</label>
                    <input type="number" name="satis_fiyat" class="form-control" step="0.01" min="0" value="<?= $urun['satis_fiyat'] ?>">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Minimum Miktar</label>
                    <input type="number" name="min_miktar" class="form-control" step="0.001" min="0" value="<?= $urun['min_miktar'] ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <textarea name="aciklama" class="form-control" rows="3" maxlength="500"><?= htmlspecialchars($urun['aciklama'] ?? '') ?></textarea>
            </div>

            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label"><i class="fas fa-image"></i> Ürün Resmi</label>
                    <?php if (!empty($urun['resim'])): ?>
                        <div class="d-flex align-items-center gap-3 mb-2 p-2 border rounded">
                            <img src="uploads/urunler/thumb_<?= htmlspecialchars($urun['resim']) ?>"
                                 alt="<?= htmlspecialchars($urun['ad']) ?>"
                                 style="width:80px;height:80px;object-fit:cover;border-radius:8px;border:1px solid #dee2e6;">
                            <div class="flex-grow-1">
                                <div class="small text-muted">Mevcut resim</div>
                                <a href="<?= url('stok_duzenle', ['id' => $id, 'action' => 'resim_sil']) ?>"
                                   onclick="return confirm('Resim silinsin mi?')"
                                   class="btn btn-sm btn-outline-danger mt-1">
                                    <i class="fas fa-trash"></i> Resmi Sil
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>
                    <input type="file" name="resim" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                    <small class="text-muted">Yeni resim yüklenirse eski silinir. Max 5MB.</small>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label"><i class="fas fa-barcode"></i> Barkod Bilgileri</label>
                    <div class="p-2 border rounded bg-light">
                        <?php if (!empty($urun['barkod'])): ?>
                            <div class="font-monospace fw-bold"><?= htmlspecialchars($urun['barkod']) ?></div>
                            <small class="text-muted">Otomatik üretilen EAN-13 (boş bırakırsanız yenisi üretilir)</small>
                        <?php else: ?>
                            <div class="text-muted">Barkod yok — kaydedince otomatik üretilecek</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-warning"><i class="fas fa-save"></i> Güncelle</button>
            <a href="<?= url('stok') ?>" class="btn btn-secondary">Geri Dön</a>
            <a href="<?= url('etiket_yazdir', ['ids' => $id, 'adetler' => $id . ':1']) ?>" target="_blank" class="btn btn-info ms-2">
                <i class="fas fa-tags"></i> Etiket Yazdır
            </a>
        </form>

        <form method="POST" id="maliyetHesaplaForm" class="d-none">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="maliyet_hesapla">
        </form>
    </div>
</div>
