<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$id = safeInt($_GET['id'] ?? 0);
$hata = '';

// Fatura bağla / kaldır
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['fatura_bagla', 'fatura_kaldir'], true)) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $postId = safeInt($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'fatura_kaldir') {
            $db->prepare("UPDATE `satis_fisleri` SET `fatura_id`=NULL, `fatura_no_manuel`=NULL WHERE `id`=?")->execute([$postId]);
            logActivity('satis_fis_fatura_kaldir', "Fiş ID: $postId");
            setFlash('success', 'Fatura bağlantısı kaldırıldı.');
        } else {
            $tip = ($_POST['fatura_tip'] ?? 'sistem') === 'manuel' ? 'manuel' : 'sistem';
            $yeniFaturaId = null; $yeniManuel = null;
            if ($tip === 'sistem') {
                $yeniFaturaId = safeInt($_POST['fatura_id'] ?? 0) ?: null;
            } else {
                $yeniManuel = clean(trim($_POST['fatura_no_manuel'] ?? '')) ?: null;
            }
            $db->prepare("UPDATE `satis_fisleri` SET `fatura_id`=?, `fatura_no_manuel`=? WHERE `id`=?")
               ->execute([$yeniFaturaId, $yeniManuel, $postId]);
            logActivity('satis_fis_fatura_bagla', "Fiş ID: $postId, Fatura ID: " . ($yeniFaturaId ?? '-') . ", Manuel: " . ($yeniManuel ?? '-'));
            setFlash('success', 'Fatura bağlantısı güncellendi.');
        }
        redirectTo('satis_fis_goruntule', ['id' => $postId]);
    }
}

$stmt = $db->prepare("SELECT f.*, c.ad as cari_ad, c.kod as cari_kod, c.telefon as cari_tel, c.adres as cari_adres, c.sehir as cari_sehir, c.bakiye as cari_bakiye, u.full_name as olusturan, fat.fatura_no as bagli_fatura_no
    FROM `satis_fisleri` f
    JOIN `cariler` c ON f.cari_id = c.id
    LEFT JOIN `users` u ON f.created_by = u.id
    LEFT JOIN `faturalar` fat ON f.fatura_id = fat.id
    WHERE f.id=?");
$stmt->execute([$id]);
$fis = $stmt->fetch();
if (!$fis) { echo '<div class="alert alert-danger">Teklif fişi bulunamadı!</div>'; return; }

// "Fatura Bağla" modalı için bu cariye ait faturalar
$stmt2 = $db->prepare("SELECT id, fatura_no FROM `faturalar` WHERE `cari_id`=? AND `durum` != 'iptal' ORDER BY `tarih` DESC");
$stmt2->execute([$fis['cari_id']]);
$cariFaturalari = $stmt2->fetchAll();

$kalemler = $db->prepare("SELECT k.*, s.kod as stok_kod, s.raf_kodu, mk.ad as marka_ad FROM `satis_fis_kalemler` k LEFT JOIN `stok` s ON k.stok_id = s.id LEFT JOIN `urun_markalari` mk ON s.marka_id = mk.id WHERE k.fis_id=?");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();

$fAd     = getFirmaAyar('firma_ad');
$fBaslik = getFirmaAyar('firma_baslik');
$fAdres  = getFirmaAyar('firma_adres');
$fTel    = getFirmaAyar('firma_tel');
$fWeb1   = getFirmaAyar('firma_web1');

$odemeAd = ['acik_hesap'=>'Açık Hesap','nakit'=>'Nakit','kart'=>'Kart','havale'=>'Havale'];
// Varsayılan format: satış fişine özel ayar → yoksa sevk fişi ayarı → yoksa a4
$sfVarsayilan = getFirmaAyar('satis_fis_default_format') ?: getFirmaAyar('sevk_default_format') ?: 'a4';
$format = clean($_GET['format'] ?? $sfVarsayilan);
if (!in_array($format, ['a4','80mm'], true)) $format = 'a4';

// İç bilgi: maliyet / kâr (KDV hariç net satış - miktar x satır maliyeti). Müşteriye YAZDIRILMAZ.
$icMaliyet = 0.0; $icNetSatis = 0.0;
foreach ($kalemler as $k) {
    $net = (float)$k['toplam'] - (float)$k['kdv_tutar'];
    $icNetSatis += $net;
    $icMaliyet  += (float)$k['miktar'] * (float)($k['alis_fiyat'] ?? 0);
}
$icKar = $icNetSatis - $icMaliyet;
$icMarj = $icNetSatis > 0 ? ($icKar / $icNetSatis * 100) : 0;
?>

<?php if ($hata): ?><div class="no-print alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="no-print mb-3">
    <button onclick="window.print()" class="btn btn-primary"><i class="fas fa-print"></i> Yazdır</button>
    <?php if ($fis['durum'] === 'aktif'): ?>
        <a href="<?= url('satis_fis_duzenle', ['id' => $id]) ?>" class="btn btn-warning"><i class="fas fa-edit"></i> Düzenle</a>
        <a href="<?= url('sevk_olustur', ['satis_fis_id' => $id]) ?>" class="btn btn-info" title="Bu fişten sevk fişi oluştur">
            <i class="fas fa-truck"></i> Sevk Fişi Oluştur
        </a>
    <?php endif; ?>
    <div class="btn-group ms-2">
        <a href="<?= url('satis_fis_goruntule', ['id' => $id, 'format' => 'a4']) ?>"   class="btn <?= $format==='a4'?'btn-dark':'btn-outline-dark' ?>"><i class="fas fa-file"></i> A4</a>
        <a href="<?= url('satis_fis_goruntule', ['id' => $id, 'format' => '80mm']) ?>" class="btn <?= $format==='80mm'?'btn-dark':'btn-outline-dark' ?>"><i class="fas fa-receipt"></i> 80 mm</a>
    </div>
    <a href="<?= navBackUrl(url('satis_fisleri')) ?>" class="btn btn-secondary ms-2"><i class="fas fa-arrow-left"></i> Geri</a>
    <?php if ($fis['durum']==='iptal'): ?>
        <span class="ms-3 badge bg-danger fs-6">İPTAL</span>
    <?php endif; ?>

    <span class="ms-3">
        <?php if (!empty($fis['fatura_id'])): ?>
            <a href="<?= url('fatura_goruntule', ['id' => $fis['fatura_id']]) ?>" class="badge bg-success text-decoration-none fs-6" title="Faturayı görüntüle">
                <i class="fas fa-link"></i> Fatura: <?= htmlspecialchars($fis['bagli_fatura_no'] ?? '') ?>
            </a>
        <?php elseif (!empty($fis['fatura_no_manuel'])): ?>
            <span class="badge bg-info text-dark fs-6" title="Harici (sistem dışı) fatura">
                <i class="fas fa-external-link-alt"></i> Fatura: <?= htmlspecialchars($fis['fatura_no_manuel']) ?>
            </span>
        <?php else: ?>
            <span class="badge bg-secondary fs-6">Faturasız</span>
        <?php endif; ?>
        <button type="button" class="btn btn-sm btn-outline-primary" title="Fatura Bağla/Değiştir" onclick="faturaBaglaAc()">
            <i class="fas fa-link"></i> Fatura Bağla
        </button>
    </span>
</div>

<?php if ($format === '80mm'): ?>
<style>
@media print {
    @page { size: 80mm auto; margin: 2mm; }
    body { background:white !important; margin:0 !important; padding:0 !important; }
    .no-print { display:none !important; }
    .main-content { margin:0 !important; padding:0 !important; }
    .fis-80 {
        box-shadow:none !important;
        font-weight: 700 !important;
        color: #000 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .fis-80 .bold,
    .fis-80 .buyuk,
    .fis-80 .toplam { font-weight: 900 !important; }
}
/* 80mm Termal Fiş — KOYU MODU (Önceden silik kalıyordu) */
.fis-80 {
    width:76mm;
    margin:0 auto;
    background:white;
    font-family:'Courier New','Consolas',monospace;
    font-size:12px;
    font-weight:700;           /* Normal 400 → 700: yarı kalın */
    padding:4mm 3mm;
    color:#000;                /* Saf siyah */
    line-height:1.4;
    box-shadow:0 2px 8px rgba(0,0,0,0.12);
    -webkit-font-smoothing: none;       /* Anti-aliasing'i kapat → keskin görünüm */
    -moz-osx-font-smoothing: grayscale;
    text-rendering: optimizeLegibility;
    letter-spacing: 0.3px;
}
.fis-80 .merkez { text-align:center; }
.fis-80 .bold   { font-weight:900; }
.fis-80 .buyuk  { font-size:15px; font-weight:900; letter-spacing:0.8px; }
.fis-80 .cizgi  { border-bottom:1.5px solid #000; margin:5px 0; }
.fis-80 table   { width:100%; font-size:12px; border-collapse:collapse; font-weight:700; }
.fis-80 td      { padding:1.5px 0; }
.fis-80 .toplam { font-size:14px; font-weight:900; }
.fis-80 .baslik-fis {
    font-size:17px;
    font-weight:900;
    letter-spacing:2px;
    padding:3px 0;
    border-top: 2px solid #000;
    border-bottom: 2px solid #000;
}
</style>
<div class="fis-80">
    <div class="merkez buyuk"><?= htmlspecialchars($fBaslik ?: $fAd) ?></div>
    <div class="merkez"><?= htmlspecialchars($fAdres) ?></div>
    <?php if ($fTel): ?><div class="merkez">Tel: <?= htmlspecialchars($fTel) ?></div><?php endif; ?>
    <div class="cizgi"></div>
    <div class="merkez baslik-fis">TEKLİF FİŞİ</div>
    <table>
        <tr><td>No:</td><td class="bold"><?= htmlspecialchars($fis['fis_no']) ?></td></tr>
        <tr><td>Tarih:</td><td><?= date('d.m.Y H:i', strtotime($fis['created_at'])) ?></td></tr>
        <tr><td>Cari:</td><td><?= htmlspecialchars($fis['cari_ad']) ?></td></tr>
        <?php if (!empty($fis['plaka'])): ?>
        <tr><td>Plaka:</td><td class="bold"><?= htmlspecialchars($fis['plaka']) ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($fis['marka'])): ?>
        <tr><td>Araç:</td><td><?= htmlspecialchars($fis['marka']) ?></td></tr>
        <?php endif; ?>
        <tr><td>Ödeme:</td><td><?= $odemeAd[$fis['odeme_tipi']] ?? $fis['odeme_tipi'] ?></td></tr>
    </table>
    <div class="cizgi"></div>
    <table>
        <?php foreach ($kalemler as $k): ?>
        <tr><td colspan="2" class="bold"><?= !empty($k['stok_kod']) ? htmlspecialchars($k['stok_kod']) . ' - ' : '' ?><?= htmlspecialchars($k['urun_ad']) ?><?= !empty($k['marka_ad']) ? ' (' . htmlspecialchars($k['marka_ad']) . ')' : '' ?></td></tr>
        <tr>
            <td><?= rtrim(rtrim(number_format($k['miktar'],3,'.',''),'0'),'.') ?> <?= htmlspecialchars($k['birim']) ?> x <?= formatMoney($k['birim_fiyat']) ?></td>
            <td style="text-align:right"><?= formatMoney($k['toplam']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <div class="cizgi"></div>
    <table>
        <tr><td>Ara Toplam:</td><td style="text-align:right"><?= formatMoney($fis['ara_toplam']) ?></td></tr>
        <?php if ($fis['indirim_toplam'] > 0): ?>
        <tr><td>İndirim:</td><td style="text-align:right">-<?= formatMoney($fis['indirim_toplam']) ?></td></tr>
        <?php endif; ?>
        <tr><td>KDV:</td><td style="text-align:right"><?= formatMoney($fis['kdv_toplam']) ?></td></tr>
        <tr class="toplam"><td>TOPLAM:</td><td style="text-align:right"><?= formatMoney($fis['genel_toplam']) ?> TL</td></tr>
    </table>
    <div class="cizgi"></div>
    <?php
    // Cari Güncel Bakiye — fiş aktifse zaten bakiyeye dahil
    $cb = (float)$fis['cari_bakiye'];
    $bakiyeEtiket = $cb > 0 ? 'Güncel Bakiye' : ($cb < 0 ? 'Alacaklı' : 'Bakiye');
    ?>
    <table>
        <tr class="toplam"><td><?= $bakiyeEtiket ?>:</td><td style="text-align:right"><?= formatMoney(abs($cb)) ?> TL</td></tr>
    </table>
    <div class="cizgi"></div>
    <div class="merkez" style="font-size:10px; font-weight:700;">Bu bir teklif fişidir, satış belgesi değildir.</div>
    <div class="merkez" style="font-size:10px; font-weight:600;"><?= date('d.m.Y H:i') ?></div>
</div>
<?php else: ?>
<div class="card">
    <div class="card-body">
        <div class="row mb-4">
            <div class="col-md-6">
                <h3>TEKLİF FİŞİ</h3>
                <table class="table table-sm table-borderless">
                    <tr><td><strong>Fiş No:</strong></td><td><?= htmlspecialchars($fis['fis_no']) ?></td></tr>
                    <tr><td><strong>Tarih:</strong></td><td><?= date('d.m.Y', strtotime($fis['tarih'])) ?></td></tr>
                    <tr><td><strong>Ödeme Tipi:</strong></td><td><?= $odemeAd[$fis['odeme_tipi']] ?? $fis['odeme_tipi'] ?></td></tr>
                    <?php if (!empty($fis['plaka'])): ?>
                    <tr><td><strong>Plaka:</strong></td><td><span class="badge bg-dark fs-6" style="font-family:'Courier New',monospace;letter-spacing:1px"><?= htmlspecialchars($fis['plaka']) ?></span></td></tr>
                    <?php endif; ?>
                    <?php if (!empty($fis['marka'])): ?>
                    <tr><td><strong>Marka/Model:</strong></td><td><?= htmlspecialchars($fis['marka']) ?></td></tr>
                    <?php endif; ?>
                    <tr><td><strong>Durum:</strong></td><td>
                        <span class="badge bg-<?= $fis['durum'] === 'aktif' ? 'success' : 'danger' ?>">
                            <?= $fis['durum'] === 'aktif' ? 'Aktif' : 'İptal' ?>
                        </span>
                    </td></tr>
                </table>
            </div>
            <div class="col-md-6">
                <div class="card bg-light">
                    <div class="card-body">
                        <h6>Müşteri</h6>
                        <strong><?= htmlspecialchars($fis['cari_kod'].' - '.$fis['cari_ad']) ?></strong><br>
                        <?php if ($fis['cari_tel']): ?>Tel: <?= htmlspecialchars($fis['cari_tel']) ?><br><?php endif; ?>
                        <?php if ($fis['cari_adres']): ?><?= htmlspecialchars($fis['cari_adres']) ?><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <table class="table table-bordered">
            <thead class="table-dark">
                <tr><th>#</th><th>Kod</th><th>Raf</th><th>Ürün</th><th class="text-end">Miktar</th><th>Birim</th><th class="text-end">Fiyat</th><th class="text-end">KDV%</th><th class="text-end">Toplam</th></tr>
            </thead>
            <tbody>
                <?php foreach ($kalemler as $i=>$k): ?>
                <tr>
                    <td><?= $i+1 ?></td>
                    <td><?= htmlspecialchars($k['stok_kod'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($k['raf_kodu'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($k['urun_ad']) ?><?php if (!empty($k['marka_ad'])): ?><br><span class="badge bg-info text-dark"><?= htmlspecialchars($k['marka_ad']) ?></span><?php endif; ?></td>
                    <td class="text-end"><?= $k['miktar'] ?></td>
                    <td><?= htmlspecialchars($k['birim']) ?></td>
                    <td class="text-end"><?= formatMoney($k['birim_fiyat']) ?></td>
                    <td class="text-end">%<?= $k['kdv_orani'] ?></td>
                    <td class="text-end"><strong><?= formatMoney($k['toplam']) ?></strong></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="row justify-content-end">
            <div class="col-md-4">
                <table class="table table-bordered">
                    <tr><td>Ara Toplam</td><td class="text-end"><?= formatMoney($fis['ara_toplam']) ?> ₺</td></tr>
                    <?php if ($fis['indirim_toplam']>0): ?>
                    <tr><td>İndirim</td><td class="text-end text-danger">-<?= formatMoney($fis['indirim_toplam']) ?> ₺</td></tr>
                    <?php endif; ?>
                    <tr><td>KDV</td><td class="text-end"><?= formatMoney($fis['kdv_toplam']) ?> ₺</td></tr>
                    <tr class="table-success"><td><strong>TOPLAM</strong></td><td class="text-end"><strong style="font-size:18px"><?= formatMoney($fis['genel_toplam']) ?> ₺</strong></td></tr>
                    <?php
                    $cb = (float)$fis['cari_bakiye'];
                    $bakiyeEtiket = $cb > 0 ? 'GÜNCEL BAKİYE' : ($cb < 0 ? 'GÜNCEL ALACAK' : 'GÜNCEL BAKİYE');
                    $bakiyeRenk   = $cb > 0 ? 'table-warning' : ($cb < 0 ? 'table-info' : 'table-light');
                    ?>
                    <tr class="<?= $bakiyeRenk ?>">
                        <td><strong><?= $bakiyeEtiket ?></strong></td>
                        <td class="text-end"><strong style="font-size:16px"><?= formatMoney(abs($cb)) ?> ₺</strong></td>
                    </tr>
                </table>
            </div>
        </div>

        <?php if ($fis['aciklama']): ?>
        <div class="mt-3 p-3 bg-light rounded">
            <strong>Açıklama:</strong> <?= htmlspecialchars($fis['aciklama']) ?>
        </div>
        <?php endif; ?>

        <div class="no-print mt-3">
            <div class="card border-warning">
                <div class="card-header bg-warning-subtle py-2">
                    <i class="fas fa-lock text-warning"></i> <strong>İç Bilgi — Maliyet / Kâr</strong>
                    <small class="text-muted ms-1">(sadece personel; fiş çıktısında görünmez)</small>
                </div>
                <div class="card-body py-2">
                    <div class="row text-center">
                        <div class="col"><small class="text-muted d-block">Net Satış (KDV hariç)</small><strong><?= formatMoney($icNetSatis) ?> ₺</strong></div>
                        <div class="col"><small class="text-muted d-block">Toplam Maliyet</small><strong class="text-warning"><?= formatMoney($icMaliyet) ?> ₺</strong></div>
                        <div class="col"><small class="text-muted d-block">Kâr</small><strong class="<?= $icKar >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($icKar) ?> ₺</strong></div>
                        <div class="col"><small class="text-muted d-block">Marj</small><strong class="<?= $icKar >= 0 ? 'text-success' : 'text-danger' ?>">%<?= number_format($icMarj, 1, ',', '.') ?></strong></div>
                    </div>
                    <?php if ($icMaliyet <= 0): ?>
                        <div class="small text-muted mt-1"><i class="fas fa-info-circle"></i> Kalemlerde maliyet bilgisi yok; kâr eksik hesaplanmış olabilir.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="mt-3 text-muted small">
            <em>Bu bir teklif fişidir, satış belgesi değildir. Resmi satış için fatura düzenlenecektir.</em>
        </div>

        <div class="mt-2 text-muted small">
            Oluşturan: <?= htmlspecialchars($fis['olusturan'] ?? '-') ?> | <?= date('d.m.Y H:i', strtotime($fis['created_at'])) ?>
        </div>
    </div>
</div>
<?php endif; ?>

<form method="POST" id="faturaKaldirForm" class="no-print" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="fatura_kaldir">
    <input type="hidden" name="id" value="<?= (int)$id ?>">
</form>

<!-- FATURA BAĞLA MODAL -->
<div class="modal fade no-print" id="faturaBaglaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="fatura_bagla">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-link"></i> Fatura Bağla — <?= htmlspecialchars($fis['fis_no']) ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="fatura_tip" id="faturaTipSistem" value="sistem" <?= empty($fis['fatura_no_manuel']) ? 'checked' : '' ?> onchange="faturaTipDegisti()">
                            <label class="form-check-label" for="faturaTipSistem">Sistemde kayıtlı bir fatura seç</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="fatura_tip" id="faturaTipManuel" value="manuel" <?= !empty($fis['fatura_no_manuel']) ? 'checked' : '' ?> onchange="faturaTipDegisti()">
                            <label class="form-check-label" for="faturaTipManuel">Harici fatura numarası gir (e-fatura vb.)</label>
                        </div>
                    </div>
                    <div id="faturaSistemBlok">
                        <label class="form-label small text-muted">Fatura</label>
                        <select name="fatura_id" id="faturaBaglaSelect" class="form-select">
                            <option value="">-- Seçiniz --</option>
                            <?php foreach ($cariFaturalari as $cf): ?>
                                <option value="<?= (int)$cf['id'] ?>" <?= (int)$fis['fatura_id'] === (int)$cf['id'] ? 'selected' : '' ?>><?= htmlspecialchars($cf['fatura_no']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (empty($cariFaturalari)): ?>
                            <small class="text-muted d-block mt-1">Bu cariye ait sistemde kayıtlı fatura bulunamadı.</small>
                        <?php endif; ?>
                    </div>
                    <div id="faturaManuelBlok" style="display:none;">
                        <label class="form-label small text-muted">Harici Fatura No</label>
                        <input type="text" name="fatura_no_manuel" id="faturaBaglaManuelInput" class="form-control" placeholder="Örn: 2026/1234" value="<?= htmlspecialchars($fis['fatura_no_manuel'] ?? '') ?>">
                    </div>
                </div>
                <div class="modal-footer">
                    <?php if (!empty($fis['fatura_id']) || !empty($fis['fatura_no_manuel'])): ?>
                        <button type="button" class="btn btn-outline-danger me-auto" onclick="faturaBaglaKaldir()"><i class="fas fa-unlink"></i> Bağlantıyı Kaldır</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                    <button type="submit" class="btn btn-primary">Kaydet</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
var faturaBaglaModalEl = null;

function faturaTipDegisti() {
    var sistem = document.getElementById('faturaTipSistem').checked;
    document.getElementById('faturaSistemBlok').style.display = sistem ? 'block' : 'none';
    document.getElementById('faturaManuelBlok').style.display = sistem ? 'none' : 'block';
}

function faturaBaglaAc() {
    faturaTipDegisti();
    if (!faturaBaglaModalEl) faturaBaglaModalEl = new bootstrap.Modal(document.getElementById('faturaBaglaModal'));
    faturaBaglaModalEl.show();
}

function faturaBaglaKaldir() {
    if (confirm('Fatura bağlantısı kaldırılacak. Emin misiniz?')) {
        document.getElementById('faturaKaldirForm').submit();
    }
}
</script>
