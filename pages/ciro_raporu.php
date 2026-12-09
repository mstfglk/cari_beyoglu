<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();

// Dönem seçimi
$donem = clean($_GET['donem'] ?? 'bu_hafta');
$bugun = date('Y-m-d');

switch ($donem) {
    case 'bugun':
        $baslangic = $bitis = $bugun;
        $donemAd = 'Bugün';
        break;
    case 'dun':
        $baslangic = $bitis = date('Y-m-d', strtotime('-1 day'));
        $donemAd = 'Dün';
        break;
    case 'bu_hafta':
        $baslangic = date('Y-m-d', strtotime('monday this week'));
        $bitis = $bugun;
        $donemAd = 'Bu Hafta';
        break;
    case 'gecen_hafta':
        $baslangic = date('Y-m-d', strtotime('monday last week'));
        $bitis = date('Y-m-d', strtotime('sunday last week'));
        $donemAd = 'Geçen Hafta';
        break;
    case 'bu_ay':
        $baslangic = date('Y-m-01');
        $bitis = $bugun;
        $donemAd = 'Bu Ay';
        break;
    case 'gecen_ay':
        $baslangic = date('Y-m-01', strtotime('first day of last month'));
        $bitis = date('Y-m-t', strtotime('last day of last month'));
        $donemAd = 'Geçen Ay';
        break;
    case 'son_30':
        $baslangic = date('Y-m-d', strtotime('-30 days'));
        $bitis = $bugun;
        $donemAd = 'Son 30 Gün';
        break;
    case 'son_90':
        $baslangic = date('Y-m-d', strtotime('-90 days'));
        $bitis = $bugun;
        $donemAd = 'Son 90 Gün';
        break;
    case 'ozel':
        $baslangic = clean($_GET['baslangic'] ?? date('Y-m-01'));
        $bitis = clean($_GET['bitis'] ?? $bugun);
        $donemAd = 'Özel Dönem';
        break;
    default:
        $donem = 'bu_hafta';
        $baslangic = date('Y-m-d', strtotime('monday this week'));
        $bitis = $bugun;
        $donemAd = 'Bu Hafta';
}

// === ÖZET CIROLAR ===
// Satış fişleri
$sf = $db->prepare("
    SELECT COUNT(*) as adet, COALESCE(SUM(genel_toplam),0) as toplam,
           COALESCE(SUM(CASE WHEN odeme_tipi='nakit' THEN genel_toplam ELSE 0 END),0) as nakit,
           COALESCE(SUM(CASE WHEN odeme_tipi='kart' THEN genel_toplam ELSE 0 END),0) as kart,
           COALESCE(SUM(CASE WHEN odeme_tipi='havale' THEN genel_toplam ELSE 0 END),0) as havale,
           COALESCE(SUM(CASE WHEN odeme_tipi='acik_hesap' THEN genel_toplam ELSE 0 END),0) as acik_hesap
    FROM `satis_fisleri`
    WHERE durum='aktif' AND tarih BETWEEN ? AND ?
");
$sf->execute([$baslangic, $bitis]);
$satisOzet = $sf->fetch();

// Faturalar
$ft = $db->prepare("
    SELECT COUNT(*) as adet, COALESCE(SUM(genel_toplam),0) as toplam
    FROM `faturalar`
    WHERE durum='aktif' AND fatura_tipi='satis' AND tarih BETWEEN ? AND ?
");
$ft->execute([$baslangic, $bitis]);
$faturaOzet = $ft->fetch();

// Tahsilatlar (kasa girişleri)
$th = $db->prepare("
    SELECT COUNT(*) as adet, COALESCE(SUM(tutar),0) as toplam
    FROM `kasa_hareketler`
    WHERE tip='giris' AND tarih BETWEEN ? AND ?
");
$th->execute([$baslangic, $bitis]);
$tahsilatOzet = $th->fetch();

// Ödemeler (kasa çıkışları)
$od = $db->prepare("
    SELECT COUNT(*) as adet, COALESCE(SUM(tutar),0) as toplam
    FROM `kasa_hareketler`
    WHERE tip='cikis' AND tarih BETWEEN ? AND ?
");
$od->execute([$baslangic, $bitis]);
$odemeOzet = $od->fetch();

// === GÜNLÜK GRAFİK VERİSİ ===
$gunluk = $db->prepare("
    SELECT tarih, COUNT(*) as adet, COALESCE(SUM(genel_toplam),0) as ciro
    FROM `satis_fisleri`
    WHERE durum='aktif' AND tarih BETWEEN ? AND ?
    GROUP BY tarih
    ORDER BY tarih ASC
");
$gunluk->execute([$baslangic, $bitis]);
$gunlukVeri = $gunluk->fetchAll();

// === EN ÇOK SATAN ÜRÜNLER (Kar dahil) ===
$enCokSatan = $db->prepare("
    SELECT sk.urun_ad, s.kod as urun_kod,
           SUM(sk.miktar) as toplam_miktar,
           SUM(sk.toplam) as toplam_tutar,
           COALESCE(SUM(sk.miktar * sk.alis_fiyat), 0) as toplam_maliyet,
           COUNT(DISTINCT sk.fis_id) as fis_sayisi
    FROM `satis_fis_kalemler` sk
    JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
    LEFT JOIN `stok` s ON sk.stok_id = s.id
    WHERE sf.durum='aktif' AND sf.tarih BETWEEN ? AND ?
    GROUP BY sk.urun_ad, s.kod
    ORDER BY toplam_tutar DESC
    LIMIT 15
");
try { $enCokSatan->execute([$baslangic, $bitis]); $urunler = $enCokSatan->fetchAll(); }
catch (Exception $e) { $urunler = []; }

// === KAR ANALİZİ (YENİ) ===
$karOzet = ['satis'=>0, 'maliyet'=>0, 'kar'=>0, 'yuzde'=>0];
try {
    $karSt = $db->prepare("
        SELECT
            COALESCE(SUM(sk.toplam), 0) as satis,
            COALESCE(SUM(sk.miktar * sk.alis_fiyat), 0) as maliyet
        FROM `satis_fis_kalemler` sk
        JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
        WHERE sf.durum='aktif'
          AND sf.tarih BETWEEN ? AND ?
          AND sk.stok_id IS NOT NULL
    ");
    $karSt->execute([$baslangic, $bitis]);
    $karData = $karSt->fetch();
    $karOzet['satis'] = (float)($karData['satis'] ?? 0);
    $karOzet['maliyet'] = (float)($karData['maliyet'] ?? 0);
    $karOzet['kar'] = $karOzet['satis'] - $karOzet['maliyet'];
    $karOzet['yuzde'] = $karOzet['satis'] > 0 ? ($karOzet['kar'] / $karOzet['satis']) * 100 : 0;
} catch (Exception $e) {}

// === GÜNLÜK KAR DETAYI (YENİ) ===
$gunlukKarSt = $db->prepare("
    SELECT
        sf.tarih,
        COALESCE(SUM(sk.toplam), 0) as satis,
        COALESCE(SUM(sk.miktar * sk.alis_fiyat), 0) as maliyet
    FROM `satis_fis_kalemler` sk
    JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
    WHERE sf.durum='aktif'
      AND sf.tarih BETWEEN ? AND ?
      AND sk.stok_id IS NOT NULL
    GROUP BY sf.tarih
    ORDER BY sf.tarih ASC
");
$gunlukKarMap = [];
try {
    $gunlukKarSt->execute([$baslangic, $bitis]);
    foreach ($gunlukKarSt->fetchAll() as $g) {
        $gunlukKarMap[$g['tarih']] = [
            'satis'   => (float)$g['satis'],
            'maliyet' => (float)$g['maliyet'],
            'kar'     => (float)$g['satis'] - (float)$g['maliyet'],
        ];
    }
} catch (Exception $e) {}

// === EN ÇOK ALIŞVERİŞ YAPAN CARİLER ===
$enIyiCariler = $db->prepare("
    SELECT c.id, c.kod, c.ad, COUNT(sf.id) as fis_sayisi,
           COALESCE(SUM(sf.genel_toplam),0) as toplam_alisveris
    FROM `satis_fisleri` sf
    JOIN `cariler` c ON sf.cari_id = c.id
    WHERE sf.durum='aktif' AND sf.tarih BETWEEN ? AND ?
    GROUP BY c.id, c.kod, c.ad
    ORDER BY toplam_alisveris DESC
    LIMIT 10
");
$enIyiCariler->execute([$baslangic, $bitis]);
$topCariler = $enIyiCariler->fetchAll();

// Gün sayısı (ortalama hesabı için)
$gunFarki = max(1, (strtotime($bitis) - strtotime($baslangic)) / 86400 + 1);
$gunlukOrtalama = $satisOzet['toplam'] / $gunFarki;

?>

<h2 class="mb-3"><i class="fas fa-chart-line"></i> Ciro Raporu — <?= htmlspecialchars($donemAd) ?>
    <small class="text-muted fs-6">(<?= date('d.m.Y', strtotime($baslangic)) ?> — <?= date('d.m.Y', strtotime($bitis)) ?>)</small>
</h2>

<!-- Dönem Seçici -->
<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="page" value="ciro_raporu">
            <div class="col-md-3">
                <label class="form-label fw-bold">Dönem</label>
                <select name="donem" class="form-select" onchange="toggleOzel(this.value); this.form.submit()">
                    <option value="bugun" <?= $donem=='bugun'?'selected':'' ?>>Bugün</option>
                    <option value="dun" <?= $donem=='dun'?'selected':'' ?>>Dün</option>
                    <option value="bu_hafta" <?= $donem=='bu_hafta'?'selected':'' ?>>Bu Hafta</option>
                    <option value="gecen_hafta" <?= $donem=='gecen_hafta'?'selected':'' ?>>Geçen Hafta</option>
                    <option value="bu_ay" <?= $donem=='bu_ay'?'selected':'' ?>>Bu Ay</option>
                    <option value="gecen_ay" <?= $donem=='gecen_ay'?'selected':'' ?>>Geçen Ay</option>
                    <option value="son_30" <?= $donem=='son_30'?'selected':'' ?>>Son 30 Gün</option>
                    <option value="son_90" <?= $donem=='son_90'?'selected':'' ?>>Son 90 Gün</option>
                    <option value="ozel" <?= $donem=='ozel'?'selected':'' ?>>Özel Dönem</option>
                </select>
            </div>
            <div class="col-md-3" id="ozelBaslangic" style="<?= $donem=='ozel'?'':'display:none' ?>">
                <label class="form-label">Başlangıç</label>
                <input type="date" name="baslangic" class="form-control" value="<?= htmlspecialchars($baslangic) ?>">
            </div>
            <div class="col-md-3" id="ozelBitis" style="<?= $donem=='ozel'?'':'display:none' ?>">
                <label class="form-label">Bitiş</label>
                <input type="date" name="bitis" class="form-control" value="<?= htmlspecialchars($bitis) ?>">
            </div>
            <div class="col-md-3" id="ozelBtn" style="<?= $donem=='ozel'?'':'display:none' ?>">
                <button type="submit" class="btn btn-primary w-100"><i class="fas fa-filter"></i> Uygula</button>
            </div>
            <div class="col-md-3 text-end">
                <button type="button" onclick="window.print()" class="btn btn-outline-secondary"><i class="fas fa-print"></i> Yazdır</button>
            </div>
        </form>
    </div>
</div>

<!-- ÖZET KARTLAR -->
<div class="row mb-3">
    <div class="col-md-3 mb-3">
        <div class="card border-success">
            <div class="card-body text-center">
                <h6 class="text-muted mb-2"><i class="fas fa-cash-register"></i> Satış Fişleri</h6>
                <h3 class="text-success mb-1"><?= formatMoney($satisOzet['toplam']) ?> ₺</h3>
                <small class="text-muted"><?= $satisOzet['adet'] ?> fiş</small>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <div class="card border-primary">
            <div class="card-body text-center">
                <h6 class="text-muted mb-2"><i class="fas fa-file-invoice"></i> Faturalar</h6>
                <h3 class="text-primary mb-1"><?= formatMoney($faturaOzet['toplam']) ?> ₺</h3>
                <small class="text-muted"><?= $faturaOzet['adet'] ?> fatura</small>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <div class="card border-info">
            <div class="card-body text-center">
                <h6 class="text-muted mb-2"><i class="fas fa-hand-holding-usd"></i> Tahsilat (Kasa Girişi)</h6>
                <h3 class="text-info mb-1"><?= formatMoney($tahsilatOzet['toplam']) ?> ₺</h3>
                <small class="text-muted"><?= $tahsilatOzet['adet'] ?> işlem</small>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <div class="card border-danger">
            <div class="card-body text-center">
                <h6 class="text-muted mb-2"><i class="fas fa-money-bill-wave"></i> Ödeme (Kasa Çıkışı)</h6>
                <h3 class="text-danger mb-1"><?= formatMoney($odemeOzet['toplam']) ?> ₺</h3>
                <small class="text-muted"><?= $odemeOzet['adet'] ?> işlem</small>
            </div>
        </div>
    </div>
</div>

<!-- KAR ANALIZI -->
<div class="row mb-3">
    <div class="col-md-12">
        <div class="card border-success shadow-sm">
            <div class="card-header bg-gradient" style="background:linear-gradient(135deg, #28a745, #20c997);">
                <h6 class="mb-0 text-white"><i class="fas fa-chart-line"></i> Kâr Analizi
                    <small class="d-block text-white-50 mt-1" style="font-size:11px;font-weight:normal;">Bu dönem satılan ürünlerin (stok kaydı olan) alış-satış farkı</small>
                </h6>
            </div>
            <div class="card-body">
                <div class="row text-center">
                    <div class="col-md-3">
                        <div class="p-3 rounded" style="background:#e3f2fd;">
                            <small class="text-muted d-block mb-1"><i class="fas fa-shopping-cart"></i> Satış Tutarı</small>
                            <h4 class="text-primary mb-0"><?= formatMoney($karOzet['satis']) ?> ₺</h4>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 rounded" style="background:#fff8e1;">
                            <small class="text-muted d-block mb-1"><i class="fas fa-coins"></i> Toplam Maliyet</small>
                            <h4 class="text-warning mb-0"><?= formatMoney($karOzet['maliyet']) ?> ₺</h4>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 rounded" style="background:<?= $karOzet['kar'] >= 0 ? '#e8f5e9' : '#ffebee' ?>;">
                            <small class="text-muted d-block mb-1"><i class="fas fa-<?= $karOzet['kar'] >= 0 ? 'arrow-trend-up' : 'arrow-trend-down' ?>"></i> Net Kâr</small>
                            <h4 class="<?= $karOzet['kar'] >= 0 ? 'text-success' : 'text-danger' ?> mb-0"><?= formatMoney($karOzet['kar']) ?> ₺</h4>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 rounded" style="background:<?= $karOzet['yuzde'] >= 20 ? '#e8f5e9' : ($karOzet['yuzde'] >= 10 ? '#fff8e1' : '#ffebee') ?>;">
                            <small class="text-muted d-block mb-1"><i class="fas fa-percent"></i> Kâr Marjı</small>
                            <h4 class="<?= $karOzet['yuzde'] >= 20 ? 'text-success' : ($karOzet['yuzde'] >= 10 ? 'text-warning' : 'text-danger') ?> mb-0">
                                %<?= number_format($karOzet['yuzde'], 1, ',', '.') ?>
                            </h4>
                        </div>
                    </div>
                </div>
                <div class="alert alert-info mt-3 mb-0" style="font-size:12px;">
                    <i class="fas fa-info-circle"></i>
                    <strong>Not:</strong> Kâr analizi <strong>sadece stokta kayıtlı ürünlerin</strong> satışlarını içerir. Manuel/stoksuz kalemler dahil değildir.
                    Kâr marjı: <strong>%20+</strong> = Sağlıklı 🟢 | <strong>%10-20</strong> = Düşük 🟡 | <strong>%10 altı</strong> = Kritik 🔴
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ÖDEME TİPİ DAĞILIMI -->
<div class="row mb-3">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-pie-chart"></i> Ödeme Tipine Göre Satışlar</h6></div>
            <div class="card-body">
                <table class="table table-sm mb-0">
                    <tr>
                        <td><span class="badge bg-success">Nakit</span></td>
                        <td class="text-end fw-bold"><?= formatMoney($satisOzet['nakit']) ?> ₺</td>
                        <td class="text-end text-muted"><?= $satisOzet['toplam'] > 0 ? round(($satisOzet['nakit']/$satisOzet['toplam'])*100,1) : 0 ?>%</td>
                    </tr>
                    <tr>
                        <td><span class="badge bg-info">Kart</span></td>
                        <td class="text-end fw-bold"><?= formatMoney($satisOzet['kart']) ?> ₺</td>
                        <td class="text-end text-muted"><?= $satisOzet['toplam'] > 0 ? round(($satisOzet['kart']/$satisOzet['toplam'])*100,1) : 0 ?>%</td>
                    </tr>
                    <tr>
                        <td><span class="badge bg-primary">Havale</span></td>
                        <td class="text-end fw-bold"><?= formatMoney($satisOzet['havale']) ?> ₺</td>
                        <td class="text-end text-muted"><?= $satisOzet['toplam'] > 0 ? round(($satisOzet['havale']/$satisOzet['toplam'])*100,1) : 0 ?>%</td>
                    </tr>
                    <tr>
                        <td><span class="badge bg-warning text-dark">Açık Hesap</span></td>
                        <td class="text-end fw-bold"><?= formatMoney($satisOzet['acik_hesap']) ?> ₺</td>
                        <td class="text-end text-muted"><?= $satisOzet['toplam'] > 0 ? round(($satisOzet['acik_hesap']/$satisOzet['toplam'])*100,1) : 0 ?>%</td>
                    </tr>
                    <tr class="table-light fw-bold">
                        <td>TOPLAM</td>
                        <td class="text-end"><?= formatMoney($satisOzet['toplam']) ?> ₺</td>
                        <td class="text-end">100%</td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-info text-white"><h6 class="mb-0"><i class="fas fa-chart-bar"></i> Önemli Metrikler</h6></div>
            <div class="card-body">
                <table class="table table-sm mb-0">
                    <tr><td>Dönem Gün Sayısı</td><td class="text-end fw-bold"><?= $gunFarki ?> gün</td></tr>
                    <tr><td>Günlük Ortalama Ciro</td><td class="text-end fw-bold text-success"><?= formatMoney($gunlukOrtalama) ?> ₺</td></tr>
                    <tr><td>Fiş Başına Ortalama</td><td class="text-end fw-bold"><?= $satisOzet['adet'] > 0 ? formatMoney($satisOzet['toplam']/$satisOzet['adet']) : '0,00' ?> ₺</td></tr>
                    <tr><td>Tahsilat / Satış Oranı</td><td class="text-end fw-bold">
                        <?php $oran = $satisOzet['toplam'] > 0 ? ($tahsilatOzet['toplam']/$satisOzet['toplam'])*100 : 0; ?>
                        <span class="badge bg-<?= $oran >= 80 ? 'success' : ($oran >= 50 ? 'warning' : 'danger') ?>">
                            %<?= round($oran, 1) ?>
                        </span>
                    </td></tr>
                    <tr class="table-light"><td>Net Nakit Akışı (Tahsilat - Ödeme)</td><td class="text-end fw-bold <?= ($tahsilatOzet['toplam']-$odemeOzet['toplam']) >= 0 ? 'text-success' : 'text-danger' ?>">
                        <?= formatMoney($tahsilatOzet['toplam']-$odemeOzet['toplam']) ?> ₺
                    </td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- GÜNLÜK CIRO TABLOSU -->
<?php if (!empty($gunlukVeri)): ?>
<div class="card mb-3">
    <div class="card-header bg-dark text-white"><h6 class="mb-0"><i class="fas fa-calendar-day"></i> Günlük Satış Dökümü (Kâr Analizli)</h6></div>
    <div class="card-body p-0">
        <div class="table-responsive" style="max-height:500px;">
            <table class="table table-sm table-hover mb-0">
                <thead class="table-light sticky-top">
                    <tr>
                        <th>Tarih</th>
                        <th>Gün</th>
                        <th class="text-center">Fiş</th>
                        <th class="text-end">Ciro</th>
                        <th class="text-end text-warning">Maliyet</th>
                        <th class="text-end text-success">Kâr</th>
                        <th class="text-end">Marj %</th>
                        <th>Grafik</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $maxCiro = max(array_column($gunlukVeri, 'ciro'));
                    $gunAd = ['Pazar','Pazartesi','Salı','Çarşamba','Perşembe','Cuma','Cumartesi'];
                    $topMaliyet = 0; $topKar = 0;
                    foreach ($gunlukVeri as $g):
                        $bar = $maxCiro > 0 ? ($g['ciro'] / $maxCiro) * 100 : 0;
                        $w = (int)date('w', strtotime($g['tarih']));
                        $km = $gunlukKarMap[$g['tarih']] ?? ['satis'=>0,'maliyet'=>0,'kar'=>0];
                        $gunMarj = $km['satis'] > 0 ? ($km['kar'] / $km['satis']) * 100 : 0;
                        $topMaliyet += $km['maliyet'];
                        $topKar += $km['kar'];
                    ?>
                    <tr>
                        <td><?= date('d.m.Y', strtotime($g['tarih'])) ?></td>
                        <td><?= $gunAd[$w] ?></td>
                        <td class="text-center"><?= $g['adet'] ?></td>
                        <td class="text-end fw-bold text-success"><?= formatMoney($g['ciro']) ?> ₺</td>
                        <td class="text-end text-warning"><?= formatMoney($km['maliyet']) ?> ₺</td>
                        <td class="text-end fw-bold <?= $km['kar'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($km['kar']) ?> ₺</td>
                        <td class="text-end">
                            <?php if ($km['satis'] > 0): ?>
                                <span class="badge bg-<?= $gunMarj >= 20 ? 'success' : ($gunMarj >= 10 ? 'warning' : 'danger') ?>">
                                    %<?= number_format($gunMarj, 1, ',', '.') ?>
                                </span>
                            <?php else: ?>
                                <small class="text-muted">-</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="background:#e9ecef; border-radius:4px; height:18px; position:relative; min-width:80px;">
                                <div style="background:linear-gradient(90deg, #28a745, #20c997); width:<?= $bar ?>%; height:100%; border-radius:4px;"></div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach;
                    $topMarj = $satisOzet['toplam'] > 0 && $topMaliyet > 0 ? ($topKar / $karOzet['satis']) * 100 : 0;
                    ?>
                </tbody>
                <tfoot class="table-secondary fw-bold">
                    <tr>
                        <td colspan="2">TOPLAM</td>
                        <td class="text-center"><?= $satisOzet['adet'] ?></td>
                        <td class="text-end"><?= formatMoney($satisOzet['toplam']) ?> ₺</td>
                        <td class="text-end text-warning"><?= formatMoney($topMaliyet) ?> ₺</td>
                        <td class="text-end <?= $topKar >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($topKar) ?> ₺</td>
                        <td class="text-end">
                            <span class="badge bg-<?= $topMarj >= 20 ? 'success' : ($topMarj >= 10 ? 'warning' : 'danger') ?>">
                                %<?= number_format($topMarj, 1, ',', '.') ?>
                            </span>
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row">
    <!-- EN ÇOK SATAN ÜRÜNLER -->
    <?php if (!empty($urunler)): ?>
    <div class="col-md-7 mb-3">
        <div class="card h-100">
            <div class="card-header bg-success text-white"><h6 class="mb-0"><i class="fas fa-fire"></i> En Çok Satan Ürünler (Top 15) — Kâr Analizli</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Ürün</th>
                                <th class="text-end">Miktar</th>
                                <th class="text-end">Satış</th>
                                <th class="text-end text-warning">Maliyet</th>
                                <th class="text-end">Kâr / Marj</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($urunler as $i => $u):
                                $urunKar = (float)$u['toplam_tutar'] - (float)$u['toplam_maliyet'];
                                $urunMarj = $u['toplam_tutar'] > 0 ? ($urunKar / $u['toplam_tutar']) * 100 : 0;
                            ?>
                            <tr>
                                <td><strong><?= $i+1 ?></strong></td>
                                <td>
                                    <?= htmlspecialchars($u['urun_ad']) ?>
                                    <?php if (!empty($u['urun_kod'])): ?><small class="d-block text-muted"><?= htmlspecialchars($u['urun_kod']) ?></small><?php endif; ?>
                                </td>
                                <td class="text-end"><?= rtrim(rtrim(number_format($u['toplam_miktar'], 2, ',', '.'), '0'), ',') ?></td>
                                <td class="text-end fw-bold text-success"><?= formatMoney($u['toplam_tutar']) ?> ₺</td>
                                <td class="text-end text-warning"><?= formatMoney($u['toplam_maliyet']) ?> ₺</td>
                                <td class="text-end">
                                    <div class="fw-bold <?= $urunKar >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatMoney($urunKar) ?> ₺</div>
                                    <?php if ($u['toplam_maliyet'] > 0): ?>
                                        <span class="badge bg-<?= $urunMarj >= 20 ? 'success' : ($urunMarj >= 10 ? 'warning' : 'danger') ?>" style="font-size:9px;">
                                            %<?= number_format($urunMarj, 1, ',', '.') ?>
                                        </span>
                                    <?php else: ?>
                                        <small class="text-muted">manuel</small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- EN ÇOK ALIŞVERİŞ YAPAN CARİLER -->
    <?php if (!empty($topCariler)): ?>
    <div class="col-md-5 mb-3">
        <div class="card h-100">
            <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-trophy"></i> En İyi Müşteriler (Top 10)</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Cari</th>
                                <th class="text-center">Fiş</th>
                                <th class="text-end">Toplam</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($topCariler as $i => $c): ?>
                            <tr>
                                <td><strong><?= $i+1 ?></strong></td>
                                <td>
                                    <a href="<?= url('ekstre', ['cari_id' => $c['id']]) ?>" class="text-decoration-none">
                                        <strong><?= htmlspecialchars($c['ad']) ?></strong>
                                        <small class="d-block text-muted"><?= htmlspecialchars($c['kod']) ?></small>
                                    </a>
                                </td>
                                <td class="text-center"><span class="badge bg-secondary"><?= $c['fis_sayisi'] ?></span></td>
                                <td class="text-end fw-bold text-success"><?= formatMoney($c['toplam_alisveris']) ?> ₺</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
function toggleOzel(v) {
    var d = v === 'ozel' ? '' : 'none';
    document.getElementById('ozelBaslangic').style.display = d;
    document.getElementById('ozelBitis').style.display = d;
    document.getElementById('ozelBtn').style.display = d;
}
</script>
