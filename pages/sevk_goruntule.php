<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$id = safeInt($_GET['id'] ?? 0);

$stmt = $db->prepare("SELECT s.*, c.ad as cari_ad, c.kod as cari_kod, c.telefon as cari_tel, c.adres as cari_adres, c.sehir as cari_sehir, f.fatura_no
    FROM `sevkler` s JOIN `cariler` c ON s.cari_id=c.id LEFT JOIN `faturalar` f ON s.fatura_id=f.id WHERE s.id=?");
$stmt->execute([$id]);
$sevk = $stmt->fetch();
if (!$sevk) { echo '<div class="alert alert-danger">Sevk fişi bulunamadı!</div>'; return; }

$kalemler = $db->prepare("SELECT sk.*, st.kod as stok_kod, st.raf_kodu FROM `sevk_kalemler` sk LEFT JOIN `stok` st ON sk.stok_id=st.id WHERE sk.sevk_id=?");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();

$durumAd = ['hazirlaniyor'=>'Hazırlanıyor','kargoda'=>'Kargoda','teslim_edildi'=>'Teslim Edildi','iptal'=>'İptal'];

// Firma ayarları
$fAd     = getFirmaAyar('firma_ad');
$fBaslik = getFirmaAyar('firma_baslik');
$fAdres  = getFirmaAyar('firma_adres');
$fTel    = getFirmaAyar('firma_tel');
$fWeb1   = getFirmaAyar('firma_web1');
$fWeb2   = getFirmaAyar('firma_web2');
$fUyari  = getFirmaAyar('sevk_uyari');
$fDefaultFormat = getFirmaAyar('sevk_default_format') ?: 'a4';

// Format: a4 (varsayılan) veya 80mm
$format = clean($_GET['format'] ?? $fDefaultFormat);
if (!in_array($format, ['a4','80mm'], true)) $format = 'a4';
?>

<div class="no-print mb-3">
    <button onclick="window.print()" class="btn btn-primary btn-lg"><i class="fas fa-print"></i> Yazdır</button>

    <div class="btn-group ms-2">
        <a href="<?= url('sevk_goruntule', ['id' => $id, 'format' => 'a4']) ?>"   class="btn <?= $format==='a4'?'btn-dark':'btn-outline-dark' ?>"><i class="fas fa-file"></i> A4</a>
        <a href="<?= url('sevk_goruntule', ['id' => $id, 'format' => '80mm']) ?>" class="btn <?= $format==='80mm'?'btn-dark':'btn-outline-dark' ?>"><i class="fas fa-receipt"></i> 80 mm Termal</a>
    </div>

    <a href="<?= navBackUrl(url('sevkler')) ?>" class="btn btn-secondary ms-2"><i class="fas fa-arrow-left"></i> Geri</a>
    <span class="ms-3 badge bg-<?= ['hazirlaniyor'=>'warning','kargoda'=>'info','teslim_edildi'=>'success','iptal'=>'danger'][$sevk['durum']] ?? 'secondary' ?> fs-6">
        <?= $durumAd[$sevk['durum']] ?? $sevk['durum'] ?>
    </span>
    <?php if (!empty($sevk['takip_no'])): ?>
        <span class="ms-2 badge bg-dark fs-6">Takip: <?= htmlspecialchars($sevk['takip_no']) ?></span>
    <?php endif; ?>
    <?php if (isAdmin()): ?>
        <a href="<?= url('firma_ayarlari') ?>" class="btn btn-link btn-sm ms-2"><i class="fas fa-cog"></i> Firma Bilgisi Düzenle</a>
    <?php endif; ?>
</div>

<?php if ($format === '80mm'): ?>
<!-- =================== 80 MM TERMAL FİŞ =================== -->
<style>
@media print {
    @page { size: 80mm auto; margin: 2mm; }
    body { background:white !important; margin:0 !important; padding:0 !important; }
    .no-print { display:none !important; }
    .main-content { margin:0 !important; padding:0 !important; }
    .sevk-80 { box-shadow:none !important; border:none !important; }
}
.sevk-80 {
    width: 76mm;
    margin: 0 auto;
    background: white;
    font-family: 'Arial Black', 'Helvetica Neue', Arial, sans-serif;
    font-size: 13px;
    font-weight: 700;
    padding: 4mm 3mm;
    color: #000;
    line-height: 1.4;
    box-shadow: 0 2px 8px rgba(0,0,0,0.12);
    -webkit-font-smoothing: none;
    text-rendering: geometricPrecision;
}
.sevk-80 .merkez { text-align: center; }
.sevk-80 .bold { font-weight: 900; }
.sevk-80 .buyuk { font-size: 17px; font-weight: 900; letter-spacing: 0.5px; }
.sevk-80 .cok-buyuk { font-size: 20px; font-weight: 900; letter-spacing: 1px; }
.sevk-80 .cizgi { border-bottom: 2px solid #000; margin: 5px 0; }
.sevk-80 .cizgi-ince { border-bottom: 1px dashed #000; margin: 4px 0; }
.sevk-80 table { width: 100%; font-size: 13px; font-weight: 700; border-collapse: collapse; }
.sevk-80 td { padding: 2px 0; vertical-align: top; }
.sevk-80 .urun-tablo th { border-bottom: 2px solid #000; font-size: 12px; text-align: left; padding: 4px 0; font-weight: 900; }
.sevk-80 .urun-tablo td { padding: 4px 0; border-bottom: 1px dotted #000; font-weight: 700; }
.sevk-80 .urun-ad { font-size: 12.5px; font-weight: 700; }
.sevk-80 .urun-kod { font-size: 11px; font-weight: 900; }
.sevk-80 .imza-alani { margin-top: 14px; }
.sevk-80 .imza-alani div { border-top: 1px solid #000; margin-top: 22px; padding-top: 2px; text-align: center; font-size: 11px; font-weight: 700; }
.sevk-80 .label { font-weight: 900; }
</style>
<div class="sevk-80">
    <div class="merkez cok-buyuk"><?= htmlspecialchars($fBaslik ?: $fAd) ?></div>
    <?php if ($fAd && $fBaslik && $fAd !== $fBaslik): ?>
        <div class="merkez bold"><?= htmlspecialchars($fAd) ?></div>
    <?php endif; ?>
    <div class="merkez"><?= htmlspecialchars($fAdres) ?></div>
    <?php if ($fTel): ?><div class="merkez">Tel: <?= htmlspecialchars($fTel) ?></div><?php endif; ?>
    <?php if ($fWeb1): ?><div class="merkez"><?= htmlspecialchars($fWeb1) ?></div><?php endif; ?>

    <div class="cizgi"></div>
    <div class="merkez cok-buyuk">SEVK FİŞİ</div>
    <div class="cizgi"></div>

    <table>
        <tr><td class="label">No:</td><td class="bold"><?= htmlspecialchars($sevk['sevk_no']) ?></td></tr>
        <tr><td class="label">Tarih:</td><td><?= date('d.m.Y', strtotime($sevk['duzenleme_tarih'])) ?></td></tr>
        <?php if ($sevk['sevk_tarih']): ?>
        <tr><td class="label">Sevk:</td><td><?= date('d.m.Y', strtotime($sevk['sevk_tarih'])) ?></td></tr>
        <?php endif; ?>
        <?php if ($sevk['fatura_no']): ?>
        <tr><td class="label">Fatura:</td><td><?= htmlspecialchars($sevk['fatura_no']) ?></td></tr>
        <?php endif; ?>
    </table>

    <div class="cizgi"></div>
    <div class="bold">ALICI:</div>
    <div><?= htmlspecialchars($sevk['alici_ad'] ?? $sevk['cari_ad']) ?></div>
    <?php if (!empty($sevk['alici_tel'])): ?>
        <div>Tel: <?= htmlspecialchars($sevk['alici_tel']) ?></div>
    <?php endif; ?>
    <?php if (!empty($sevk['alici_adres'])): ?>
        <div><?= htmlspecialchars($sevk['alici_adres']) ?></div>
    <?php endif; ?>

    <?php if ($sevk['kargo_firma'] || $sevk['takip_no']): ?>
    <div class="cizgi"></div>
    <?php if ($sevk['kargo_firma']): ?><div>Kargo: <?= htmlspecialchars($sevk['kargo_firma']) ?></div><?php endif; ?>
    <?php if ($sevk['takip_no']): ?><div>Takip: <?= htmlspecialchars($sevk['takip_no']) ?></div><?php endif; ?>
    <?php endif; ?>

    <div class="cizgi"></div>
    <table class="urun-tablo">
        <thead>
            <tr><th>ÜRÜN</th><th style="text-align:right; width:35%">MİKTAR</th></tr>
        </thead>
        <tbody>
            <?php foreach ($kalemler as $k): ?>
            <tr>
                <td class="urun-ad">
                    <?php if ($k['stok_kod']): ?><strong><?= htmlspecialchars($k['stok_kod']) ?></strong> <?php endif; ?>
                    <?= htmlspecialchars($k['urun_ad']) ?>
                    <?php if (!empty($k['raf_kodu'])): ?> <small>(<?= htmlspecialchars($k['raf_kodu']) ?>)</small><?php endif; ?>
                </td>
                <td style="text-align:right"><?= rtrim(rtrim(number_format($k['miktar'], 3, '.', ''), '0'), '.') ?> <?= htmlspecialchars($k['birim']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="cizgi"></div>
    <div>Toplam Kalem: <strong><?= count($kalemler) ?></strong></div>
    <?php if ($sevk['paket_sayisi']): ?>
        <div>Paket: <strong><?= $sevk['paket_sayisi'] ?></strong></div>
    <?php endif; ?>

    <?php if ($sevk['notlar']): ?>
    <div class="cizgi"></div>
    <div><strong>Not:</strong> <?= htmlspecialchars($sevk['notlar']) ?></div>
    <?php endif; ?>

    <div class="imza-alani">
        <div>Teslim Eden <?= $sevk['teslim_eden'] ? '<br>'.htmlspecialchars($sevk['teslim_eden']) : '' ?></div>
        <div>Teslim Alan</div>
    </div>

    <div class="cizgi"></div>
    <div class="merkez" style="font-size:9px">
        <?= htmlspecialchars($fUyari) ?>
    </div>
    <div class="merkez" style="font-size:9px; margin-top:4px">
        Bu fiş <?= date('d.m.Y H:i') ?> tarihinde alınmıştır.
    </div>
</div>

<?php else: ?>
<!-- =================== A4 SEVK FİŞİ (TEK SAYFA, 2 NÜSHA ÜST-ALT) =================== -->
<style>
@media print {
    @page { size: A4; margin: 8mm; }
    body { background:white !important; margin:0 !important; padding:0 !important; }
    .no-print { display:none !important; }
    .main-content { margin:0 !important; padding:0 !important; }
    .sevk-sayfa { page-break-after: avoid; }
    .sevk-fis { box-shadow:none !important; border:2px solid #000 !important; }
    .sevk-kesim { display: block !important; }
}
/* Tek sayfada iki nüsha üst-alt */
.sevk-sayfa {
    max-width: 800px;
    margin: 0 auto;
}
.sevk-fis {
    background: white;
    border: 2px solid #333;
    border-radius: 0;
    margin: 0 auto 8px;
    font-family: Arial, sans-serif;
    font-size: 11px;
}
.sevk-kesim {
    text-align: center;
    padding: 4px 0;
    color: #666;
    font-size: 10px;
    border-top: 1px dashed #999;
    border-bottom: 1px dashed #999;
    margin: 6px 0 8px;
    letter-spacing: 3px;
}
.sevk-header { display: flex; justify-content: space-between; align-items: flex-start; padding: 10px 14px; border-bottom: 2px solid #333; }
.sevk-header-left h2 { margin:0; font-size:18px; }
.sevk-header-left a { color:#0066cc; text-decoration:underline; font-size:12px; }
.sevk-header-right { text-align:right; }
.sevk-header-right h2 { margin:0 0 3px; font-size:20px; font-weight:bold; }
.sevk-header-right .firma-bilgi { font-size:10px; line-height:1.5; }
.sevk-bilgi { padding:6px 14px; border-bottom:1px solid #999; font-size:11px; }
.sevk-bilgi table { width:100%; }
.sevk-bilgi td { padding:2px 0; }
.sevk-bilgi .label { font-weight:bold; width:115px; }
.sevk-tablo { width:100%; border-collapse:collapse; font-size:11px; }
.sevk-tablo th { background:#333; color:white; padding:5px 8px; text-align:left; font-weight:bold; font-size:11px; }
.sevk-tablo td { padding:4px 8px; border-bottom:1px solid #ddd; }
.sevk-tablo .miktar { text-align:center; width:80px; }
.sevk-tablo .birim { text-align:center; width:70px; }
.sevk-empty td { height:16px; }
.sevk-footer { padding:8px 14px; border-top:2px solid #333; }
.sevk-imza { display:flex; justify-content:space-between; margin-top:8px; }
.sevk-imza div { width:45%; text-align:center; }
.sevk-imza .imza-cizgi { border-top:1px solid #333; margin-top:26px; padding-top:3px; font-weight:bold; font-size:11px; }
.sevk-uyari { background:#f5f5f5; padding:5px 14px; text-align:center; font-size:10px; color:#666; border-top:1px solid #999; }
</style>

<?php
function sevkA4Render($sevk, $kalemler, $kopya, $fAd, $fBaslik, $fAdres, $fTel, $fWeb1, $fWeb2, $fUyari) {
    ob_start(); ?>
<div class="sevk-fis">
    <div class="sevk-header">
        <div class="sevk-header-left">
            <?php if ($fWeb1): ?><a href="https://<?= htmlspecialchars($fWeb1) ?>" target="_blank"><?= htmlspecialchars($fWeb1) ?></a><br><?php endif; ?>
            <h2>SEVK FİŞİ</h2>
            <small><?= htmlspecialchars($kopya) ?></small>
        </div>
        <div class="sevk-header-right">
            <?php if ($fWeb2): ?><a href="https://<?= htmlspecialchars($fWeb2) ?>" target="_blank"><?= htmlspecialchars($fWeb2) ?></a><?php endif; ?>
            <?php if ($fBaslik): ?><h2><?= htmlspecialchars($fBaslik) ?></h2><?php endif; ?>
            <div class="firma-bilgi">
                <strong><?= htmlspecialchars($fAd) ?></strong><br>
                <?= nl2br(htmlspecialchars($fAdres)) ?><br>
                <?php if ($fTel): ?><strong>GSM: <?= htmlspecialchars($fTel) ?></strong><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="sevk-bilgi">
        <table>
            <tr>
                <td style="width:60%; vertical-align:top;">
                    <table>
                        <tr><td class="label">Sayın :</td><td><?= htmlspecialchars($sevk['alici_ad'] ?? $sevk['cari_ad']) ?></td></tr>
                        <tr><td class="label">Adresi :</td><td><?= htmlspecialchars($sevk['alici_adres'] ?? '') ?></td></tr>
                        <tr><td class="label">Tel :</td><td><?= htmlspecialchars($sevk['alici_tel'] ?? '') ?></td></tr>
                        <?php if (!empty($sevk['notlar'])): ?>
                        <tr><td class="label">Not :</td><td><?= htmlspecialchars($sevk['notlar']) ?></td></tr>
                        <?php endif; ?>
                    </table>
                </td>
                <td style="width:40%; vertical-align:top;">
                    <table>
                        <tr><td class="label">Düzenleme Tarihi :</td><td><?= date('d.m.Y', strtotime($sevk['duzenleme_tarih'])) ?></td></tr>
                        <tr><td class="label">Fiili Sevk Tarihi :</td><td><?= $sevk['sevk_tarih'] ? date('d.m.Y', strtotime($sevk['sevk_tarih'])) : '...../...../........' ?></td></tr>
                        <tr><td class="label">Sevk No :</td><td><strong><?= htmlspecialchars($sevk['sevk_no']) ?></strong></td></tr>
                        <?php if (!empty($sevk['fatura_no'])): ?>
                        <tr><td class="label">Fatura No :</td><td><?= htmlspecialchars($sevk['fatura_no']) ?></td></tr>
                        <?php endif; ?>
                        <?php if (!empty($sevk['kargo_firma'])): ?>
                        <tr><td class="label">Kargo :</td><td><?= htmlspecialchars($sevk['kargo_firma']) ?></td></tr>
                        <?php endif; ?>
                        <?php if (!empty($sevk['takip_no'])): ?>
                        <tr><td class="label">Takip No :</td><td><?= htmlspecialchars($sevk['takip_no']) ?></td></tr>
                        <?php endif; ?>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    <table class="sevk-tablo">
        <thead>
            <tr><th style="width:60%">CİNSİ</th><th class="miktar">MİKTAR</th><th class="birim">BİRİM</th></tr>
        </thead>
        <tbody>
            <?php foreach ($kalemler as $k): ?>
            <tr>
                <td>
                    <?= htmlspecialchars(($k['stok_kod'] ? $k['stok_kod'].' - ' : '') . $k['urun_ad']) ?>
                    <?php if (!empty($k['raf_kodu'])): ?> <small class="text-muted">[Raf: <?= htmlspecialchars($k['raf_kodu']) ?>]</small><?php endif; ?>
                </td>
                <td class="miktar"><?= $k['miktar'] ?></td>
                <td class="birim"><?= htmlspecialchars($k['birim']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php $bos = max(0, 6 - count($kalemler)); for ($i=0; $i<$bos; $i++): ?>
            <tr class="sevk-empty"><td>&nbsp;</td><td></td><td></td></tr>
            <?php endfor; ?>
        </tbody>
    </table>

    <div class="sevk-footer">
        <div class="sevk-imza">
            <div>
                <div class="imza-cizgi">Teslim Eden İmza</div>
                <?php if (!empty($sevk['teslim_eden'])): ?><small><?= htmlspecialchars($sevk['teslim_eden']) ?></small><?php endif; ?>
            </div>
            <div>
                <div class="imza-cizgi">Teslim Alan İmza</div>
                <?php if (!empty($sevk['teslim_alan'])): ?><small><?= htmlspecialchars($sevk['teslim_alan']) ?></small><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="sevk-uyari"><?= htmlspecialchars($fUyari) ?></div>
</div>
<?php return ob_get_clean();
}

?>
<div class="sevk-sayfa">
    <?php
    echo sevkA4Render($sevk, $kalemler, '1. Kopya (Firma Nüshası)', $fAd, $fBaslik, $fAdres, $fTel, $fWeb1, $fWeb2, $fUyari);
    ?>
    <div class="sevk-kesim">✂ · · · · · · · · · · · · · · · · · KESİM ÇİZGİSİ · · · · · · · · · · · · · · · · · ✂</div>
    <?php
    echo sevkA4Render($sevk, $kalemler, '2. Kopya (Müşteri Nüshası)', $fAd, $fBaslik, $fAdres, $fTel, $fWeb1, $fWeb2, $fUyari);
    ?>
</div>

<?php endif; ?>
