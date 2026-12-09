<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();

// Filtreler
$satisGun   = safeInt($_GET['satis_gun']   ?? 30);
$kapsamaGun = safeInt($_GET['kapsama_gun'] ?? 30);
$oluGun     = safeInt($_GET['olu_gun']     ?? 90);
$kategoriId = safeInt($_GET['kategori_id'] ?? 0) ?: null;
if (!in_array($satisGun, [15, 30, 60, 90, 180], true)) $satisGun = 30;
if ($kapsamaGun < 1 || $kapsamaGun > 180) $kapsamaGun = 30;
if (!in_array($oluGun, [30, 60, 90, 180, 365], true)) $oluGun = 90;

$kategoriler = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();

$analiz  = stokSiparisAnaliz($db, $satisGun, $kapsamaGun, $oluGun, $kategoriId);
$ozet    = $analiz['ozet'];
$siparis = $analiz['siparis'];
$negatif = $analiz['negatif'];
$olu     = $analiz['olu'];

$toplamSiparisMaliyet = array_sum(array_column($siparis, 'maliyet'));

if (!function_exists('so_sayi')) {
    function so_sayi($n) { return rtrim(rtrim(number_format((float)$n, 2, ',', '.'), '0'), ','); }
}
$aciliyetRozet = [
    'kritik' => ['bg-danger', 'KRİTİK'],
    'yuksek' => ['bg-warning text-dark', 'YÜKSEK'],
    'orta'   => ['bg-info text-dark', 'ORTA'],
    'dusuk'  => ['bg-secondary', 'DÜŞÜK'],
];
?>

<h4 class="mb-3"><i class="fas fa-cart-plus text-primary"></i> Sipariş Önerisi &amp; Envanter Analizi</h4>

<!-- Özet kartlar -->
<div class="row g-2 mb-3">
    <div class="col-md-3 col-6">
        <div class="card text-bg-primary"><div class="card-body py-2">
            <div class="small"><i class="fas fa-warehouse"></i> Envanter Değeri</div>
            <div class="h5 mb-0"><?= formatMoney($ozet['envanter_deger']) ?> ₺</div>
            <div class="small opacity-75"><?= (int)$ozet['urun_sayisi'] ?> aktif ürün (ağırlıklı ort. maliyet)</div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card text-bg-secondary"><div class="card-body py-2">
            <div class="small"><i class="fas fa-hourglass-half"></i> Ölü Sermaye</div>
            <div class="h5 mb-0"><?= formatMoney($ozet['olu_sermaye']) ?> ₺</div>
            <div class="small opacity-75"><?= $oluGun ?> gündür hareketsiz stok</div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card <?= $ozet['negatif_adet'] > 0 ? 'text-bg-danger' : 'text-bg-success' ?>"><div class="card-body py-2">
            <div class="small"><i class="fas fa-triangle-exclamation"></i> Negatif Stok</div>
            <div class="h5 mb-0"><?= (int)$ozet['negatif_adet'] ?> ürün</div>
            <div class="small opacity-75"><?= $ozet['negatif_adet'] > 0 ? 'Stok düzeltmesi gerekli' : 'Temiz' ?></div>
        </div></div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card <?= $ozet['siparis_adet'] > 0 ? 'text-bg-warning' : 'text-bg-success' ?>"><div class="card-body py-2">
            <div class="small text-dark"><i class="fas fa-cart-plus"></i> Sipariş Önerilen</div>
            <div class="h5 mb-0 text-dark"><?= (int)$ozet['siparis_adet'] ?> ürün</div>
            <div class="small text-dark opacity-75">≈ <?= formatMoney($toplamSiparisMaliyet) ?> ₺ tahmini</div>
        </div></div>
    </div>
</div>

<!-- Filtre -->
<div class="card mb-3"><div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
        <input type="hidden" name="page" value="siparis_onerisi">
        <div class="col-md-2">
            <label class="form-label small">Satış Dönemi</label>
            <select name="satis_gun" class="form-select form-select-sm">
                <?php foreach ([15, 30, 60, 90, 180] as $g): ?>
                    <option value="<?= $g ?>" <?= $satisGun == $g ? 'selected' : '' ?>>Son <?= $g ?> gün</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Stok Kapsama</label>
            <select name="kapsama_gun" class="form-select form-select-sm">
                <?php foreach ([15, 30, 45, 60, 90] as $g): ?>
                    <option value="<?= $g ?>" <?= $kapsamaGun == $g ? 'selected' : '' ?>><?= $g ?> günlük</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Ölü Stok Eşiği</label>
            <select name="olu_gun" class="form-select form-select-sm">
                <?php foreach ([30, 60, 90, 180, 365] as $g): ?>
                    <option value="<?= $g ?>" <?= $oluGun == $g ? 'selected' : '' ?>><?= $g ?> gün</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Kategori</label>
            <select name="kategori_id" class="form-select form-select-sm">
                <option value="0">Tüm Kategoriler</option>
                <?php foreach ($kategoriler as $k): ?>
                    <option value="<?= $k['id'] ?>" <?= $kategoriId == $k['id'] ? 'selected' : '' ?>><?= htmlspecialchars($k['ad']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <button class="btn btn-primary btn-sm"><i class="fas fa-rotate"></i> Hesapla</button>
        </div>
    </form>
    <div class="small text-muted mt-2">
        <i class="fas fa-info-circle"></i>
        Önerilen sipariş = (günlük ortalama satış × stok kapsama günü) + minimum stok − mevcut stok.
        Satış hızı; satış fişi, mobil POS ve satış faturası çıkışlarından hesaplanır.
    </div>
</div></div>

<!-- Negatif stok -->
<?php if ($negatif): ?>
<div class="card border-danger mb-3">
    <div class="card-header bg-danger text-white py-2">
        <i class="fas fa-triangle-exclamation"></i> Negatif Stoklu Ürünler — <?= count($negatif) ?>
        <small class="ms-2">Sistemde eksi görünüyor. Stok sayımı yapın veya alış girişi eksik.</small>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="table-light"><tr>
                <th>Kod</th><th>Ürün</th><th>Raf</th><th class="text-end">Mevcut</th><th class="text-end">Değer (₺)</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($negatif as $n): ?>
                <tr class="table-danger">
                    <td><strong><?= htmlspecialchars($n['kod']) ?></strong></td>
                    <td><a href="<?= url('stok_duzenle', ['id' => $n['id']]) ?>"><?= htmlspecialchars($n['ad']) ?></a></td>
                    <td><small><?= htmlspecialchars($n['raf_kodu'] ?? '-') ?></small></td>
                    <td class="text-end fw-bold text-danger"><?= so_sayi($n['mevcut']) ?> <?= htmlspecialchars($n['birim']) ?></td>
                    <td class="text-end"><?= formatMoney($n['deger']) ?></td>
                    <td><a href="<?= url('stok_hareketleri', ['stok_id' => $n['id']]) ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-clock-rotate-left"></i> Hareketler</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Sipariş önerisi -->
<div class="card mb-3">
    <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-cart-plus text-primary"></i> Sipariş Önerisi <span class="badge bg-primary"><?= count($siparis) ?></span></h6></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-dark"><tr>
                <th>Aciliyet</th><th>Kod</th><th>Ürün</th>
                <th class="text-end">Mevcut</th><th class="text-end">Min</th>
                <th class="text-end">Satılan<br><small>(<?= $satisGun ?>g)</small></th>
                <th class="text-end">Günlük Ort.</th>
                <th class="text-end">Kalan Gün</th>
                <th class="text-end">ÖNERİLEN</th>
                <th class="text-end">Tahmini ₺</th>
            </tr></thead>
            <tbody>
            <?php if (!$siparis): ?>
                <tr><td colspan="10" class="text-center text-muted py-4">Bu kriterlere göre sipariş önerisi yok. 👍</td></tr>
            <?php endif; ?>
            <?php foreach ($siparis as $s): [$rozetCls, $rozetTxt] = $aciliyetRozet[$s['aciliyet']]; ?>
                <tr>
                    <td><span class="badge <?= $rozetCls ?>"><?= $rozetTxt ?></span></td>
                    <td><strong><?= htmlspecialchars($s['kod']) ?></strong></td>
                    <td>
                        <a href="<?= url('stok_duzenle', ['id' => $s['id']]) ?>"><?= htmlspecialchars($s['ad']) ?></a>
                        <?php if ($s['raf_kodu']): ?><small class="text-muted ms-1"><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($s['raf_kodu']) ?></small><?php endif; ?>
                    </td>
                    <td class="text-end <?= $s['mevcut'] <= 0 ? 'text-danger fw-bold' : '' ?>"><?= so_sayi($s['mevcut']) ?></td>
                    <td class="text-end text-muted"><?= so_sayi($s['min']) ?></td>
                    <td class="text-end"><?= so_sayi($s['satilan']) ?></td>
                    <td class="text-end"><?= number_format($s['gunluk_ort'], 2, ',', '.') ?></td>
                    <td class="text-end">
                        <?php if ($s['kalan_gun'] === null): ?>
                            <span class="text-muted">—</span>
                        <?php else: ?>
                            <span class="<?= $s['kalan_gun'] <= 7 ? 'text-danger fw-bold' : ($s['kalan_gun'] <= $kapsamaGun ? 'text-warning' : '') ?>"><?= round($s['kalan_gun']) ?> gün</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-bold fs-6"><?= so_sayi($s['onerilen']) ?> <?= htmlspecialchars($s['birim']) ?></td>
                    <td class="text-end"><?= formatMoney($s['maliyet']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($siparis): ?>
            <tfoot class="table-light"><tr>
                <th colspan="9" class="text-end">Toplam Tahmini Sipariş Maliyeti:</th>
                <th class="text-end"><?= formatMoney($toplamSiparisMaliyet) ?> ₺</th>
            </tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<!-- Ölü stok -->
<div class="card mb-3">
    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
        <h6 class="mb-0"><i class="fas fa-hourglass-half text-secondary"></i> Ölü Stok — <?= $oluGun ?> gündür hareketsiz <span class="badge bg-secondary"><?= count($olu) ?></span></h6>
        <span class="badge bg-warning text-dark">Bağlı Sermaye: <?= formatMoney($ozet['olu_sermaye']) ?> ₺</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="table-dark"><tr>
                <th>Kod</th><th>Ürün</th><th>Raf</th>
                <th class="text-end">Stok</th><th class="text-end">Bağlı Sermaye (₺)</th>
                <th class="text-end">Son Satış</th>
            </tr></thead>
            <tbody>
            <?php if (!$olu): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">Ölü stok yok. 👍</td></tr>
            <?php endif; ?>
            <?php foreach ($olu as $o): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($o['kod']) ?></strong></td>
                    <td><a href="<?= url('stok_duzenle', ['id' => $o['id']]) ?>"><?= htmlspecialchars($o['ad']) ?></a></td>
                    <td><small><?= htmlspecialchars($o['raf_kodu'] ?? '-') ?></small></td>
                    <td class="text-end"><?= so_sayi($o['mevcut']) ?> <?= htmlspecialchars($o['birim']) ?></td>
                    <td class="text-end fw-bold text-warning"><?= formatMoney($o['deger']) ?></td>
                    <td class="text-end">
                        <?php if ($o['son_cikis'] === null): ?>
                            <span class="badge bg-dark">Hiç satılmadı</span>
                        <?php else: ?>
                            <small><?= date('d.m.Y', strtotime($o['son_cikis'])) ?> <span class="text-muted">(<?= (int)$o['gun_once'] ?> gün önce)</span></small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
