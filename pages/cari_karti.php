<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();
$id = safeInt($_GET['id'] ?? 0);
$mod = clean($_GET['mod'] ?? 'goster'); // goster | yazdir | mail
$donem = clean($_GET['donem'] ?? 'tumu'); // tumu | bu_ay | son_30 | son_90

if (!$id) { echo '<div class="alert alert-danger">Cari ID gerekli!</div>'; return; }

// Cari bilgisi
$st = $db->prepare("SELECT * FROM `cariler` WHERE `id`=?");
$st->execute([$id]);
$cari = $st->fetch();
if (!$cari) { echo '<div class="alert alert-danger">Cari bulunamadı!</div>'; return; }

// Tarih filtresi
$tarihKosul = '';
$tarihParams = [];
switch ($donem) {
    case 'bu_ay':
        $tarihKosul = " AND h.tarih >= ?";
        $tarihParams = [date('Y-m-01')];
        break;
    case 'son_30':
        $tarihKosul = " AND h.tarih >= ?";
        $tarihParams = [date('Y-m-d', strtotime('-30 days'))];
        break;
    case 'son_90':
        $tarihKosul = " AND h.tarih >= ?";
        $tarihParams = [date('Y-m-d', strtotime('-90 days'))];
        break;
}

// Hareketler
$hSql = "SELECT h.* FROM `hareketler` h WHERE h.cari_id = ?" . $tarihKosul . " ORDER BY h.tarih DESC, h.id DESC LIMIT 50";
$hSt = $db->prepare($hSql);
$hSt->execute(array_merge([$id], $tarihParams));
$hareketler = $hSt->fetchAll();

// Özet istatistikler
$ozetSt = $db->prepare("
    SELECT
      COUNT(*) AS islem_sayisi,
      COALESCE(SUM(borc),0) AS top_borc,
      COALESCE(SUM(alacak),0) AS top_alacak,
      MIN(tarih) AS ilk_islem,
      MAX(tarih) AS son_islem
    FROM `hareketler`
    WHERE cari_id = ?" . $tarihKosul);
$ozetSt->execute(array_merge([$id], $tarihParams));
$ozet = $ozetSt->fetch();

// Vadesi geçmiş borç
$bugun = date('Y-m-d');
$vadesiGecmis = 0;
try {
    $vg1 = $db->prepare("SELECT COALESCE(SUM(genel_toplam),0) FROM `satis_fisleri` WHERE cari_id=? AND durum='aktif' AND odeme_tipi='acik_hesap' AND vade_tarihi IS NOT NULL AND vade_tarihi < ?");
    $vg1->execute([$id, $bugun]);
    $vadesiGecmis += (float)$vg1->fetchColumn();

    $vg2 = $db->prepare("SELECT COALESCE(SUM(genel_toplam),0) FROM `faturalar` WHERE cari_id=? AND durum='aktif' AND vade_tarihi IS NOT NULL AND vade_tarihi < ? AND fatura_tipi='satis'");
    $vg2->execute([$id, $bugun]);
    $vadesiGecmis += (float)$vg2->fetchColumn();
} catch (Exception $e) {}

// Firma bilgileri (mektup başlığı için)
$fAd     = getFirmaAyar('firma_ad');
$fAdres  = getFirmaAyar('firma_adres');
$fTel    = getFirmaAyar('firma_tel');
$fWeb    = getFirmaAyar('firma_web1');
$fVergi  = getFirmaAyar('firma_vergi_no');

// E-posta gönderme işlemi (POST)
$mesaj = ''; $hata = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mail_gonder') {
    checkCSRF();
    $alici = trim($_POST['alici'] ?? '');
    if (!filter_var($alici, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta adresi girin!';
    } else {
        // E-posta HTML gövdesi
        $emailBody = '<h3>' . htmlspecialchars($fAd) . ' — Cari Kartı</h3>';
        $emailBody .= '<p>Sayın <strong>' . htmlspecialchars($cari['ad']) . '</strong>,</p>';
        $emailBody .= '<p>Hesap durumunuz aşağıdadır:</p>';
        $emailBody .= '<table style="width:100%; border-collapse:collapse; margin:15px 0;">';
        $emailBody .= '<tr><td style="padding:6px; background:#f5f5f5;">Cari Kodu</td><td style="padding:6px;">' . htmlspecialchars($cari['kod']) . '</td></tr>';
        $emailBody .= '<tr><td style="padding:6px; background:#f5f5f5;">Güncel Bakiye</td><td style="padding:6px; color:' . ($cari['bakiye'] > 0 ? '#d32f2f' : '#388e3c') . '; font-weight:bold;">' . formatMoney(abs($cari['bakiye'])) . ' ₺ ' . ($cari['bakiye'] > 0 ? '(Borç)' : ($cari['bakiye'] < 0 ? '(Alacak)' : '')) . '</td></tr>';
        if ($vadesiGecmis > 0) {
            $emailBody .= '<tr><td style="padding:6px; background:#fff3cd;">Vadesi Geçmiş Borç</td><td style="padding:6px; color:#d32f2f; font-weight:bold;">' . formatMoney($vadesiGecmis) . ' ₺</td></tr>';
        }
        $emailBody .= '</table>';
        $emailBody .= '<p>Detaylı bilgi için bizimle iletişime geçebilirsiniz.</p>';
        $emailBody .= '<p>İyi günler dileriz.<br><strong>' . htmlspecialchars($fAd) . '</strong></p>';

        try {
            sendMail($alici, $fAd . ' — Hesap Durumu (' . $cari['kod'] . ')', $emailBody);
            logActivity('cari_mail', "Cari kartı mail gönderildi: {$cari['kod']} → $alici");
            setFlash('success', '<i class="fas fa-envelope-circle-check"></i> E-posta <strong>' . htmlspecialchars($alici) . '</strong> adresine gönderildi!');
            redirectTo('cari_karti', ['id' => $id]);
        } catch (Exception $e) {
            $hata = 'E-posta gönderilemedi: ' . $e->getMessage();
        }
    }
}

// Yazdırma modu: header/footer'sız sade HTML
if ($mod === 'yazdir'):
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<title>Cari Kartı — <?= htmlspecialchars($cari['ad']) ?></title>
<style>
    body { font-family: Arial, sans-serif; max-width: 800px; margin: 20px auto; padding: 20px; color: #333; font-size: 13px; }
    .header { border-bottom: 3px solid #1e3a5f; padding-bottom: 15px; margin-bottom: 20px; display: flex; justify-content: space-between; }
    .firma { font-weight: bold; font-size: 16px; color: #1e3a5f; }
    .firma-detay { font-size: 11px; color: #666; line-height: 1.4; }
    .baslik { background: #1e3a5f; color: white; padding: 8px 12px; margin: 20px 0 10px; font-weight: bold; }
    .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 20px; margin-bottom: 15px; }
    .info-row { display: flex; padding: 5px 0; border-bottom: 1px solid #eee; }
    .info-row span:first-child { font-weight: bold; min-width: 130px; color: #555; }
    .bakiye-box { background: #f5f5f5; border-left: 4px solid #1e3a5f; padding: 12px 15px; margin: 15px 0; font-size: 16px; }
    .bakiye-tutar { font-size: 22px; font-weight: bold; }
    .borc { color: #d32f2f; }
    .alacak { color: #388e3c; }
    table.hareket { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.hareket th, table.hareket td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; font-size: 12px; }
    table.hareket th { background: #f0f0f0; }
    table.hareket .text-end { text-align: right; }
    .footer { margin-top: 30px; padding-top: 15px; border-top: 1px solid #ddd; font-size: 11px; color: #666; text-align: center; }
    .uyari { background: #fff3cd; border: 1px solid #ffc107; padding: 10px; margin: 15px 0; border-radius: 4px; }
    @media print { body { margin: 0; } .no-print { display: none !important; } }
</style>
</head>
<body>
    <div class="no-print" style="text-align:right; margin-bottom:10px;">
        <button onclick="window.print()" style="background:#007bff;color:white;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;">🖨️ Yazdır / PDF Kaydet</button>
        <button onclick="window.close()" style="background:#6c757d;color:white;border:none;padding:8px 16px;border-radius:4px;cursor:pointer;">Kapat</button>
    </div>

    <div class="header">
        <div>
            <div class="firma"><?= htmlspecialchars($fAd) ?></div>
            <div class="firma-detay">
                <?= nl2br(htmlspecialchars($fAdres ?? '')) ?><br>
                Tel: <?= htmlspecialchars($fTel ?? '') ?>
                <?= $fVergi ? '<br>Vergi No: ' . htmlspecialchars($fVergi) : '' ?>
                <?= $fWeb ? '<br>' . htmlspecialchars($fWeb) : '' ?>
            </div>
        </div>
        <div style="text-align:right;">
            <h2 style="margin:0; color:#1e3a5f;">CARİ KARTI</h2>
            <div style="font-size:11px; color:#666;">Tarih: <?= date('d.m.Y H:i') ?></div>
        </div>
    </div>

    <div class="baslik">MÜŞTERİ BİLGİLERİ</div>
    <div class="info-grid">
        <div class="info-row"><span>Cari Kodu:</span><span><?= htmlspecialchars($cari['kod']) ?></span></div>
        <div class="info-row"><span>Cari Adı:</span><span><strong><?= htmlspecialchars($cari['ad']) ?></strong></span></div>
        <div class="info-row"><span>Tip:</span><span><?= htmlspecialchars(ucfirst(str_replace('_', '/', $cari['tip']))) ?></span></div>
        <div class="info-row"><span>Vergi No:</span><span><?= htmlspecialchars($cari['vergi_no'] ?? '-') ?></span></div>
        <div class="info-row"><span>Vergi Dairesi:</span><span><?= htmlspecialchars($cari['vergi_dairesi'] ?? '-') ?></span></div>
        <div class="info-row"><span>Telefon:</span><span><?= htmlspecialchars($cari['telefon'] ?? '-') ?></span></div>
        <div class="info-row"><span>E-posta:</span><span><?= htmlspecialchars($cari['email'] ?? '-') ?></span></div>
        <div class="info-row"><span>Şehir:</span><span><?= htmlspecialchars($cari['sehir'] ?? '-') ?></span></div>
    </div>
    <?php if (!empty($cari['adres'])): ?>
    <div class="info-row" style="margin-top:8px;"><span style="min-width:130px;font-weight:bold;color:#555;">Adres:</span><span><?= nl2br(htmlspecialchars($cari['adres'])) ?></span></div>
    <?php endif; ?>

    <div class="bakiye-box">
        <div>Güncel Bakiye:</div>
        <div class="bakiye-tutar <?= $cari['bakiye'] > 0 ? 'borc' : ($cari['bakiye'] < 0 ? 'alacak' : '') ?>">
            <?= formatMoney(abs($cari['bakiye'])) ?> ₺
            <?= $cari['bakiye'] > 0 ? '(BORÇLU)' : ($cari['bakiye'] < 0 ? '(ALACAKLI)' : '(SIFIR)') ?>
        </div>
        <?php if ((float)$cari['borc_limiti'] > 0): ?>
            <div style="font-size:12px; margin-top:5px;">Borç Limiti: <?= formatMoney($cari['borc_limiti']) ?> ₺ &nbsp;|&nbsp; Vade: <?= (int)$cari['vade_gun'] ?> gün</div>
        <?php endif; ?>
    </div>

    <?php if ($vadesiGecmis > 0): ?>
    <div class="uyari">
        <strong>⚠️ Vadesi Geçmiş Borç:</strong> <span class="borc"><?= formatMoney($vadesiGecmis) ?> ₺</span>
    </div>
    <?php endif; ?>

    <?php if (!empty($hareketler)): ?>
    <div class="baslik">SON İŞLEMLER (<?= $donem === 'tumu' ? 'Tümü' : ($donem === 'bu_ay' ? 'Bu Ay' : ($donem === 'son_30' ? 'Son 30 Gün' : 'Son 90 Gün')) ?>)</div>
    <table class="hareket">
        <thead>
            <tr><th>#</th><th>Tarih</th><th>Belge</th><th>Tip</th><th>Açıklama</th><th class="text-end">Borç</th><th class="text-end">Alacak</th></tr>
        </thead>
        <tbody>
            <?php $kalan = 0; foreach ($hareketler as $i => $h): $kalan += $h['borc'] - $h['alacak']; ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                <td><?= htmlspecialchars($h['belge_no'] ?? '-') ?></td>
                <td><?= htmlspecialchars($h['belge_tipi']) ?></td>
                <td><?= htmlspecialchars($h['aciklama'] ?? '-') ?></td>
                <td class="text-end borc"><?= $h['borc'] > 0 ? formatMoney($h['borc']) : '-' ?></td>
                <td class="text-end alacak"><?= $h['alacak'] > 0 ? formatMoney($h['alacak']) : '-' ?></td>
            </tr>
            <?php endforeach; ?>
            <tr style="background:#f5f5f5; font-weight:bold;">
                <td colspan="5" class="text-end">TOPLAM:</td>
                <td class="text-end borc"><?= formatMoney($ozet['top_borc']) ?></td>
                <td class="text-end alacak"><?= formatMoney($ozet['top_alacak']) ?></td>
            </tr>
        </tbody>
    </table>
    <?php endif; ?>

    <div class="footer">
        Bu cari kartı <?= date('d.m.Y H:i') ?> tarihinde oluşturulmuştur. Belge bilgilendirme amaçlıdır.
    </div>

    <script>window.print && setTimeout(function(){ if (window.location.search.indexOf('autoprint=1') > -1) window.print(); }, 500);</script>
</body>
</html>
<?php exit; endif; ?>

<!-- NORMAL GÖSTERİM MODU -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h2 class="mb-0"><i class="fas fa-id-card"></i> Cari Kartı — <?= htmlspecialchars($cari['ad']) ?></h2>
    <?= navBackButton(url('cariler'), 'Cariler Listesi', 'btn-outline-secondary') ?>
</div>

<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="row mb-3">
    <div class="col-md-12">
        <div class="btn-toolbar">
            <a href="<?= url('cari_karti', ['id' => $id, 'mod' => 'yazdir']) ?>" class="btn btn-primary me-2" target="_blank">
                <i class="fas fa-print"></i> Yazdır / PDF Kaydet
            </a>
            <button type="button" class="btn btn-success me-2" data-bs-toggle="modal" data-bs-target="#mailModal">
                <i class="fas fa-envelope"></i> E-posta Gönder
            </button>
            <?php if (!empty($cari['telefon'])): ?>
            <a href="https://wa.me/<?= preg_replace('/\D/', '', '90' . ltrim($cari['telefon'], '0')) ?>?text=<?= urlencode($fAd . " - Sayın " . $cari['ad'] . ",\nHesap durumunuz:\nGüncel Bakiye: " . formatMoney(abs($cari['bakiye'])) . " ₺ " . ($cari['bakiye'] > 0 ? '(Borç)' : '') . ($vadesiGecmis > 0 ? "\nVadesi Geçmiş: " . formatMoney($vadesiGecmis) . " ₺" : '')) ?>"
               target="_blank" class="btn btn-success me-2" style="background:#25D366; border-color:#25D366;">
                <i class="fab fa-whatsapp"></i> WhatsApp ile Gönder
            </a>
            <?php endif; ?>
            <a href="<?= url('ekstre', ['cari_id' => $id]) ?>" class="btn btn-info me-2"><i class="fas fa-file-alt"></i> Detaylı Ekstre</a>
            <a href="<?= url('cari_duzenle', ['id' => $id]) ?>" class="btn btn-warning me-2"><i class="fas fa-edit"></i> Düzenle</a>
            <a href="<?= url('cariler') ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Geri</a>
        </div>
    </div>
</div>

<!-- Dönem filtresi -->
<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="d-flex gap-2 align-items-center">
            <input type="hidden" name="page" value="cari_karti">
            <input type="hidden" name="id" value="<?= $id ?>">
            <label class="fw-bold mb-0">Dönem:</label>
            <select name="donem" class="form-select" style="max-width:200px;" onchange="this.form.submit()">
                <option value="tumu" <?= $donem === 'tumu' ? 'selected' : '' ?>>Tüm İşlemler</option>
                <option value="bu_ay" <?= $donem === 'bu_ay' ? 'selected' : '' ?>>Bu Ay</option>
                <option value="son_30" <?= $donem === 'son_30' ? 'selected' : '' ?>>Son 30 Gün</option>
                <option value="son_90" <?= $donem === 'son_90' ? 'selected' : '' ?>>Son 90 Gün</option>
            </select>
        </form>
    </div>
</div>

<!-- Özet Kartlar -->
<div class="row mb-3">
    <div class="col-md-3">
        <div class="card text-center border-<?= $cari['bakiye'] > 0 ? 'danger' : ($cari['bakiye'] < 0 ? 'info' : 'secondary') ?>">
            <div class="card-body">
                <h6 class="text-muted mb-2">Güncel Bakiye</h6>
                <h3 class="<?= $cari['bakiye'] > 0 ? 'text-danger' : ($cari['bakiye'] < 0 ? 'text-info' : '') ?>">
                    <?= formatMoney(abs($cari['bakiye'])) ?> ₺
                </h3>
                <small class="text-muted"><?= $cari['bakiye'] > 0 ? 'Borçlu' : ($cari['bakiye'] < 0 ? 'Alacaklı' : 'Sıfır') ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center border-warning">
            <div class="card-body">
                <h6 class="text-muted mb-2">Vadesi Geçmiş</h6>
                <h3 class="<?= $vadesiGecmis > 0 ? 'text-danger' : 'text-muted' ?>"><?= formatMoney($vadesiGecmis) ?> ₺</h3>
                <small class="text-muted"><?= $vadesiGecmis > 0 ? 'Acil tahsilat!' : 'Geçen yok' ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center border-primary">
            <div class="card-body">
                <h6 class="text-muted mb-2">Toplam İşlem</h6>
                <h3 class="text-primary"><?= (int)$ozet['islem_sayisi'] ?></h3>
                <small class="text-muted">
                    <?= $ozet['ilk_islem'] ? 'İlk: ' . date('d.m.Y', strtotime($ozet['ilk_islem'])) : '-' ?>
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center border-success">
            <div class="card-body">
                <h6 class="text-muted mb-2">Toplam Ciro</h6>
                <h4 class="text-success"><?= formatMoney($ozet['top_borc']) ?> ₺</h4>
                <small class="text-muted"><?= $ozet['son_islem'] ? 'Son: ' . date('d.m.Y', strtotime($ozet['son_islem'])) : '-' ?></small>
            </div>
        </div>
    </div>
</div>

<!-- Cari Detay -->
<div class="row">
    <div class="col-md-5">
        <div class="card">
            <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-user"></i> Kimlik Bilgileri</h6></div>
            <div class="card-body">
                <table class="table table-sm">
                    <tr><td><strong>Kod:</strong></td><td><?= htmlspecialchars($cari['kod']) ?></td></tr>
                    <tr><td><strong>Ad:</strong></td><td><?= htmlspecialchars($cari['ad']) ?></td></tr>
                    <tr><td><strong>Tip:</strong></td><td><?= htmlspecialchars(ucfirst(str_replace('_', '/', $cari['tip']))) ?></td></tr>
                    <tr><td><strong>Vergi No:</strong></td><td><?= htmlspecialchars($cari['vergi_no'] ?? '-') ?></td></tr>
                    <tr><td><strong>Vergi D:</strong></td><td><?= htmlspecialchars($cari['vergi_dairesi'] ?? '-') ?></td></tr>
                    <tr><td><strong>Telefon:</strong></td><td>
                        <?php if (!empty($cari['telefon'])): ?>
                            <a href="tel:<?= htmlspecialchars($cari['telefon']) ?>"><?= htmlspecialchars($cari['telefon']) ?></a>
                        <?php else: ?>-<?php endif; ?>
                    </td></tr>
                    <tr><td><strong>E-posta:</strong></td><td><?= htmlspecialchars($cari['email'] ?? '-') ?></td></tr>
                    <tr><td><strong>Şehir:</strong></td><td><?= htmlspecialchars($cari['sehir'] ?? '-') ?></td></tr>
                    <tr><td><strong>Adres:</strong></td><td><?= nl2br(htmlspecialchars($cari['adres'] ?? '-')) ?></td></tr>
                    <?php if ((float)$cari['borc_limiti'] > 0): ?>
                    <tr><td><strong>Borç Limiti:</strong></td><td><?= formatMoney($cari['borc_limiti']) ?> ₺</td></tr>
                    <tr><td><strong>Vade:</strong></td><td><?= (int)$cari['vade_gun'] ?> gün</td></tr>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card">
            <div class="card-header bg-info text-white d-flex justify-content-between">
                <h6 class="mb-0"><i class="fas fa-history"></i> Son İşlemler</h6>
                <small><?= count($hareketler) ?> işlem (max 50)</small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height:500px; overflow-y:auto;">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Tarih</th>
                                <th>Belge</th>
                                <th>Açıklama</th>
                                <th class="text-end">Borç</th>
                                <th class="text-end">Alacak</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($hareketler as $h): ?>
                            <tr>
                                <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                                <td><small><?= htmlspecialchars($h['belge_no'] ?? '-') ?></small></td>
                                <td><small><?= htmlspecialchars(substr($h['aciklama'] ?? '-', 0, 40)) ?></small></td>
                                <td class="text-end text-danger"><?= $h['borc'] > 0 ? formatMoney($h['borc']) : '-' ?></td>
                                <td class="text-end text-success"><?= $h['alacak'] > 0 ? formatMoney($h['alacak']) : '-' ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($hareketler)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">Bu dönemde işlem yok</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- E-posta Gönder Modal -->
<div class="modal fade" id="mailModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mail_gonder">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="fas fa-envelope"></i> Cari Kartını E-posta ile Gönder</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Bu cariye hesap durumu özet bilgisi e-posta ile gönderilecek.</p>
                    <div class="mb-3">
                        <label class="form-label">Alıcı E-posta</label>
                        <input type="email" name="alici" class="form-control" required
                               value="<?= htmlspecialchars($cari['email'] ?? '') ?>"
                               placeholder="ornek@firma.com">
                        <small class="text-muted">Varsayılan olarak cari kartındaki e-posta gelir, değiştirebilirsiniz.</small>
                    </div>
                    <div class="alert alert-info">
                        <small>
                            <i class="fas fa-info-circle"></i> Mesaj içeriği: Cari kodu, güncel bakiye
                            <?= $vadesiGecmis > 0 ? ' ve <strong>vadesi geçmiş borç uyarısı</strong>' : '' ?>.
                        </small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-paper-plane"></i> Gönder</button>
                </div>
            </form>
        </div>
    </div>
</div>
