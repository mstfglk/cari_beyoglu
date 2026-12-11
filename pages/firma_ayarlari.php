<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
checkCSRF();
$db = getDB();
$mesaj = ''; $hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $alanlar = ['firma_ad','firma_baslik','firma_adres','firma_tel','firma_web1','firma_web2','firma_vergi_no','firma_vergi_dairesi','sevk_uyari','sevk_default_format','satis_fis_default_format'];
    try {
        foreach ($alanlar as $a) {
            $val = clean(trim($_POST[$a] ?? ''));
            if (in_array($a, ['sevk_default_format','satis_fis_default_format'], true) && !in_array($val, ['a4','80mm'], true)) $val = 'a4';
            setFirmaAyar($a, $val);
        }
        // Satış fişi: stoksuz manuel kalem girişi (checkbox — işaretsizse POST'ta gelmez)
        setFirmaAyar('manuel_kalem_aktif', !empty($_POST['manuel_kalem_aktif']) ? '1' : '0');
        // Fatura: stoksuz manuel kalem girişi (tüm fatura tipleri)
        setFirmaAyar('fatura_manuel_kalem_aktif', !empty($_POST['fatura_manuel_kalem_aktif']) ? '1' : '0');
        // Cache resetle (statik değişken)
        // getFirmaAyar() yeniden okunması için yeni request gerekir; mevcut sayfada yenile
        logActivity('firma_ayar_guncelle', 'Firma ayarları güncellendi');
        $mesaj = 'Firma ayarları güncellendi! Değişikliklerin yansıması için sayfayı yenileyin.';
        setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
        redirectTo('firma_ayarlari');
    } catch (Exception $e) {
        $hata = 'Hata: '.$e->getMessage();
    }
}

// Cache temizleyerek tekrar oku
$ayarlar = $db->query("SELECT `anahtar`,`deger` FROM `firma_ayarlar`")->fetchAll(PDO::FETCH_KEY_PAIR);
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= htmlspecialchars($mesaj) ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header bg-white"><h5 class="mb-0"><i class="fas fa-building"></i> Firma Bilgileri (Sevk Fişi ve Fatura Başlığında Kullanılır)</h5></div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Firma Adı (Uzun)</label>
                    <input type="text" name="firma_ad" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_ad'] ?? '') ?>" maxlength="200" placeholder="Örn: YEDEK PARÇA OTOMOTİV LTD. ŞTİ.">
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Marka / Kısa Başlık</label>
                    <input type="text" name="firma_baslik" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_baslik'] ?? '') ?>" maxlength="100" placeholder="Örn: Ceppar">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Adres</label>
                <textarea name="firma_adres" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($ayarlar['firma_adres'] ?? '') ?></textarea>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Telefon / GSM</label>
                    <input type="text" name="firma_tel" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_tel'] ?? '') ?>" maxlength="50">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Web Sitesi 1</label>
                    <input type="text" name="firma_web1" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_web1'] ?? '') ?>" maxlength="100" placeholder="www.firma.com">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Web Sitesi 2</label>
                    <input type="text" name="firma_web2" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_web2'] ?? '') ?>" maxlength="100">
                </div>
            </div>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Vergi No</label>
                    <input type="text" name="firma_vergi_no" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_vergi_no'] ?? '') ?>" maxlength="20">
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Vergi Dairesi</label>
                    <input type="text" name="firma_vergi_dairesi" class="form-control" value="<?= htmlspecialchars($ayarlar['firma_vergi_dairesi'] ?? '') ?>" maxlength="100">
                </div>
            </div>
            <hr>
            <h6>Sevk Fişi Ayarları</h6>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Varsayılan Yazdırma Formatı</label>
                    <select name="sevk_default_format" class="form-select">
                        <option value="a4"   <?= ($ayarlar['sevk_default_format'] ?? '')==='a4'   ? 'selected' : '' ?>>A4 (2 nüsha)</option>
                        <option value="80mm" <?= ($ayarlar['sevk_default_format'] ?? '')==='80mm' ? 'selected' : '' ?>>80 mm Termal</option>
                    </select>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Alt Uyarı Metni (Sevk Fişi Sonu)</label>
                <textarea name="sevk_uyari" class="form-control" rows="2" maxlength="500"><?= htmlspecialchars($ayarlar['sevk_uyari'] ?? '') ?></textarea>
            </div>
            <hr>
            <h6>Satış Fişi Ayarları</h6>
            <?php $sfFormat = in_array($ayarlar['satis_fis_default_format'] ?? '', ['a4','80mm'], true)
                ? $ayarlar['satis_fis_default_format']
                : (($ayarlar['sevk_default_format'] ?? 'a4') === '80mm' ? '80mm' : 'a4'); ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Varsayılan Yazdırma Formatı</label>
                    <select name="satis_fis_default_format" class="form-select">
                        <option value="a4"   <?= $sfFormat==='a4'   ? 'selected' : '' ?>>A4</option>
                        <option value="80mm" <?= $sfFormat==='80mm' ? 'selected' : '' ?>>80 mm Termal</option>
                    </select>
                    <small class="text-muted">Satış fişi görüntüle ekranı bu formatla açılır.</small>
                </div>
            </div>
            <?php $manuelKalemAktif = (($ayarlar['manuel_kalem_aktif'] ?? '1') !== '0'); ?>
            <div class="form-check form-switch mb-2">
                <input type="checkbox" class="form-check-input" role="switch" id="manuel_kalem_aktif" name="manuel_kalem_aktif" value="1" <?= $manuelKalemAktif ? 'checked' : '' ?>>
                <label class="form-check-label" for="manuel_kalem_aktif">
                    Stoksuz "Manuel Kalem" girişine izin ver
                </label>
            </div>
            <p class="text-muted small mb-3">
                <i class="fas fa-info-circle"></i>
                Kapatıldığında, satış fişi oluşturma ve düzenleme ekranlarındaki
                <strong>"Manuel Kalem (Stoksuz)"</strong> butonu gizlenir ve tüm kalemlerin
                stok listesinden seçilmesi zorunlu olur. Stoklu satışa geçtiyseniz bu ayarı kapatın.
            </p>

            <h6>Fatura Ayarları</h6>
            <?php $faturaManuelAktif = (($ayarlar['fatura_manuel_kalem_aktif'] ?? '1') !== '0'); ?>
            <div class="form-check form-switch mb-2">
                <input type="checkbox" class="form-check-input" role="switch" id="fatura_manuel_kalem_aktif" name="fatura_manuel_kalem_aktif" value="1" <?= $faturaManuelAktif ? 'checked' : '' ?>>
                <label class="form-check-label" for="fatura_manuel_kalem_aktif">
                    Faturada stoksuz "Manuel Kalem" girişine izin ver
                </label>
            </div>
            <p class="text-muted small mb-3">
                <i class="fas fa-info-circle"></i>
                Kapatıldığında, fatura oluşturma ve düzenleme ekranlarındaki <strong>"Manuel Kalem"</strong>
                butonu gizlenir; satış, alış ve iade faturalarının tümünde kalemler stok listesinden seçilir
                (stokta yoksa <strong>"Hızlı Ürün Ekle"</strong> ile kart açılır). Eski faturalardaki manuel kalemler korunur.
            </p>

            <button type="submit" class="btn btn-success"><i class="fas fa-save"></i> Kaydet</button>
            <a href="<?= appUrl('index.php') ?>" class="btn btn-secondary">İptal</a>
        </form>
    </div>
</div>
