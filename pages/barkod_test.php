<?php
/**
 * Barkod Kalibrasyon Test Sayfası
 * Çeşitli boyut/tip/genişlikte örnekler üretir.
 * Telefonla okuyup hangilerinin çalıştığını görürsün.
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Sadece yönetici.</div>'; return; }

require_once __DIR__ . '/../includes/barkod_helper.php';

// Test için farklı senaryolar
$testler = [
    ['baslik' => 'EAN-13 · barWidth=2 · h=50', 'kod' => '8690001000018', 'tip' => 'EAN13', 'h' => 50, 'bw' => 2],
    ['baslik' => 'EAN-13 · barWidth=3 · h=60', 'kod' => '8690001000018', 'tip' => 'EAN13', 'h' => 60, 'bw' => 3],
    ['baslik' => 'EAN-13 · barWidth=4 · h=70', 'kod' => '8690001000018', 'tip' => 'EAN13', 'h' => 70, 'bw' => 4],
    ['baslik' => 'CODE-128 · barWidth=2 · h=50', 'kod' => 'ABC12345', 'tip' => 'CODE128', 'h' => 50, 'bw' => 2],
    ['baslik' => 'CODE-128 · barWidth=3 · h=60', 'kod' => 'ABC12345', 'tip' => 'CODE128', 'h' => 60, 'bw' => 3],
    ['baslik' => 'CODE-128 · barWidth=4 · h=70', 'kod' => 'STOK-001', 'tip' => 'CODE128', 'h' => 70, 'bw' => 4],
    ['baslik' => 'CODE-128 · Uzun kod · bw=2', 'kod' => 'BEYOGLU-OTO-12345', 'tip' => 'CODE128', 'h' => 60, 'bw' => 2],
    ['baslik' => 'CODE-128 · Kısa kod · bw=4', 'kod' => '123', 'tip' => 'CODE128', 'h' => 70, 'bw' => 4],
];
?>

<div class="container">
    <h3 class="mb-3"><i class="fas fa-flask text-info"></i> Barkod Test/Kalibrasyon</h3>

    <div class="alert alert-info">
        <h6><i class="fas fa-info-circle"></i> Nasıl Kullanılır?</h6>
        <ol class="mb-0">
            <li>Bu sayfayı bilgisayarda aç (büyük ekran).</li>
            <li>Telefonundan <strong><?= url('mobil_pos') ?></strong> aç, kamerayı hazırla.</li>
            <li>Her barkodu tara — <strong>okununca</strong> altındaki metni göreceksin.</li>
            <li>Hangisi okundu, hangisi okunmadı — bana söyle, sistemi ayarlarım.</li>
        </ol>
    </div>

    <div class="row">
        <?php foreach ($testler as $t): ?>
            <div class="col-md-6 mb-3">
                <div class="card">
                    <div class="card-header bg-dark text-white">
                        <strong><?= htmlspecialchars($t['baslik']) ?></strong>
                    </div>
                    <div class="card-body text-center" style="background:white;">
                        <?= barkodSVG($t['kod'], $t['tip'], $t['h'], $t['bw']) ?>
                        <div class="mt-2">
                            <small class="text-muted">Beklenen: </small>
                            <code style="font-size:14px;"><?= htmlspecialchars($t['kod']) ?></code>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <hr>

    <h4 class="mt-4"><i class="fas fa-print"></i> Etiket Örnekleri (Yazdır)</h4>
    <div class="alert alert-warning">
        <strong>ÖNEMLİ:</strong> Yazıcıdan çıkardıktan sonra telefonla okumayı dene. Ekrandan farklı olabilir!
    </div>

    <?php echo etiketCSS(); ?>

    <div class="row">
        <div class="col-md-6 mb-3">
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <strong>50×30mm Etiket (küçük etiket printer)</strong>
                </div>
                <div class="card-body" style="background:#f5f5f5; text-align:center;">
                    <?php
                    $testUrun = [
                        'kod' => 'STK-001',
                        'ad' => 'Fren Balata Set',
                        'barkod' => '8690001000018',
                        'raf_kodu' => 'A3',
                        'satis_fiyat' => 345.50,
                    ];
                    echo etiketRender($testUrun, '40x25', true);
                    ?>
                </div>
            </div>
        </div>

        <div class="col-md-6 mb-3">
            <div class="card">
                <div class="card-header bg-success text-white">
                    <strong>80mm Etiket (POS/fiş printer)</strong>
                </div>
                <div class="card-body" style="background:#f5f5f5;">
                    <?php echo etiketRender($testUrun, '80mm', true); ?>
                </div>
            </div>
        </div>
    </div>

    <div class="text-center mt-3">
        <button onclick="window.print()" class="btn btn-primary btn-lg">
            <i class="fas fa-print"></i> Etiketleri Yazdır
        </button>
    </div>
</div>

<style>
@media print {
    .card-header, .container > h3, .container > .alert, .container > hr, .container > h4, button, .sidebar, .top-bar, nav {
        display: none !important;
    }
    body { background: white !important; }
}
</style>
