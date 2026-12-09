<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!function_exists('sayimDurumAd')) { function sayimDurumAd($d) { return ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'][$d] ?? $d; } }
if (!function_exists('sayimDurumRenk')) { function sayimDurumRenk($d) { return ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'][$d] ?? 'secondary'; } }
if (!function_exists('kasaIslemAd')) { function kasaIslemAd($i) { return ['tahsilat'=>'Tahsilat','tediye'=>'Tediye','virman'=>'Virman','gelir'=>'Gelir','gider'=>'Gider','acilis'=>'Açılış'][$i] ?? $i; } }
if (!function_exists('kasaTipiAd')) { function kasaTipiAd($t) { return ['nakit'=>'Nakit Kasa','banka'=>'Banka Hesabı','pos'=>'POS / Kredi Kartı'][$t] ?? $t; } }
if (!function_exists('safeRedirect')) {
    function safeRedirect($u) {
        if (!headers_sent()) { header('Location: '.$u); exit; }
        echo '<meta http-equiv="refresh" content="0;url='.htmlspecialchars($u).'"><script>location.replace('.json_encode($u).');</script>';
        exit;
    }
}

$db = getDB();

// Filtreler
$bas = clean($_GET['bas'] ?? date('Y-m-01'));
$bit = clean($_GET['bit'] ?? date('Y-m-d'));
$kategori_id = safeInt($_GET['kategori_id'] ?? 0);
$tab = clean($_GET['tab'] ?? 'kritik');

// Kategoriler
$kategoriler = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();

// Genel istatistikler
$genelSql = "SELECT
    COUNT(*) AS toplam_urun,
    SUM(CASE WHEN `miktar` <= 0 THEN 1 ELSE 0 END) AS biten,
    SUM(CASE WHEN `miktar` > 0 AND `miktar` <= `min_miktar` THEN 1 ELSE 0 END) AS kritik,
    SUM(CASE WHEN `miktar` > `min_miktar` THEN 1 ELSE 0 END) AS normal,
    COALESCE(SUM(`miktar` * `alis_fiyat`), 0) AS toplam_deger
    FROM `stok` WHERE `is_active`=1";
$genel = $db->query($genelSql)->fetch();

// Tab içerikleri
$urunler = [];
$katWhere = $kategori_id ? "AND s.kategori_id = " . (int)$kategori_id : '';

if ($tab === 'kritik') {
    $urunler = $db->query("SELECT s.*, k.ad AS kategori_ad
        FROM `stok` s LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
        WHERE s.is_active=1 AND s.miktar > 0 AND s.miktar <= s.min_miktar $katWhere
        ORDER BY s.miktar ASC")->fetchAll();
} elseif ($tab === 'biten') {
    $urunler = $db->query("SELECT s.*, k.ad AS kategori_ad
        FROM `stok` s LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
        WHERE s.is_active=1 AND s.miktar <= 0 $katWhere
        ORDER BY s.ad ASC")->fetchAll();
} elseif ($tab === 'hareket') {
    $sql = "SELECT s.id, s.kod, s.ad, s.birim, s.miktar AS guncel_miktar, k.ad AS kategori_ad,
        COALESCE(SUM(CASE WHEN sh.hareket_tipi IN ('giris','iade_satis') THEN sh.miktar ELSE 0 END),0) AS toplam_giris,
        COALESCE(SUM(CASE WHEN sh.hareket_tipi IN ('cikis','iade_alis') THEN sh.miktar ELSE 0 END),0) AS toplam_cikis,
        COUNT(sh.id) AS hareket_sayi
        FROM `stok` s
        LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
        LEFT JOIN `stok_hareketler` sh ON sh.stok_id=s.id AND sh.tarih BETWEEN ? AND ?
        WHERE s.is_active=1 $katWhere
        GROUP BY s.id
        HAVING hareket_sayi > 0
        ORDER BY hareket_sayi DESC, s.ad";
    $stmt = $db->prepare($sql);
    $stmt->execute([$bas, $bit]);
    $urunler = $stmt->fetchAll();
} elseif ($tab === 'tumu') {
    $urunler = $db->query("SELECT s.*, k.ad AS kategori_ad
        FROM `stok` s LEFT JOIN `stok_kategoriler` k ON s.kategori_id=k.id
        WHERE s.is_active=1 $katWhere
        ORDER BY s.kod")->fetchAll();
}
?>

<!-- Üst istatistik kartları -->
<div class="row mb-3">
    <div class="col-md-3 col-6 mb-2">
        <div class="card text-bg-primary"><div class="card-body py-2">
            <div class="small">Toplam Ürün</div>
            <div class="h4 mb-0"><?= number_format($genel['toplam_urun']) ?></div>
        </div></div>
    </div>
    <div class="col-md-3 col-6 mb-2">
        <div class="card text-bg-danger"><div class="card-body py-2">
            <div class="small"><i class="fas fa-times-circle"></i> Biten</div>
            <div class="h4 mb-0"><?= number_format($genel['biten']) ?></div>
        </div></div>
    </div>
    <div class="col-md-3 col-6 mb-2">
        <div class="card text-bg-warning"><div class="card-body py-2">
            <div class="small"><i class="fas fa-exclamation-triangle"></i> Kritik</div>
            <div class="h4 mb-0"><?= number_format($genel['kritik']) ?></div>
        </div></div>
    </div>
    <div class="col-md-3 col-6 mb-2">
        <div class="card text-bg-success"><div class="card-body py-2">
            <div class="small"><i class="fas fa-warehouse"></i> Toplam Değer</div>
            <div class="h5 mb-0"><?= formatMoney($genel['toplam_deger']) ?> ₺</div>
        </div></div>
    </div>
</div>

<!-- Tab seçici + filtre -->
<div class="card mb-3">
    <div class="card-header">
        <ul class="nav nav-tabs card-header-tabs">
            <li class="nav-item">
                <a class="nav-link <?= $tab==='kritik'?'active':'' ?>" href="<?= url('stok_rapor', ['tab'=>'kritik','kategori_id'=>$kategori_id ?: null]) ?>">
                    <i class="fas fa-exclamation-triangle text-warning"></i> Kritik Stok
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $tab==='biten'?'active':'' ?>" href="<?= url('stok_rapor', ['tab'=>'biten','kategori_id'=>$kategori_id ?: null]) ?>">
                    <i class="fas fa-times-circle text-danger"></i> Biten Ürünler
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $tab==='hareket'?'active':'' ?>" href="<?= url('stok_rapor', ['tab'=>'hareket','bas'=>$bas,'bit'=>$bit,'kategori_id'=>$kategori_id ?: null]) ?>">
                    <i class="fas fa-exchange-alt"></i> Hareket Raporu
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $tab==='tumu'?'active':'' ?>" href="<?= url('stok_rapor', ['tab'=>'tumu','kategori_id'=>$kategori_id ?: null]) ?>">
                    <i class="fas fa-list"></i> Tüm Envanter
                </a>
            </li>
        </ul>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="page" value="stok_rapor">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
            <div class="col-md-3">
                <label class="form-label small">Kategori</label>
                <select name="kategori_id" class="form-select form-select-sm">
                    <option value="0">Tüm Kategoriler</option>
                    <?php foreach ($kategoriler as $kk): ?>
                        <option value="<?= $kk['id'] ?>" <?= $kategori_id==$kk['id']?'selected':'' ?>><?= htmlspecialchars($kk['ad']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($tab === 'hareket'): ?>
                <div class="col-md-2">
                    <label class="form-label small">Başlangıç</label>
                    <input type="date" name="bas" class="form-control form-control-sm" value="<?= htmlspecialchars($bas) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small">Bitiş</label>
                    <input type="date" name="bit" class="form-control form-control-sm" value="<?= htmlspecialchars($bit) ?>">
                </div>
            <?php endif; ?>
            <div class="col-md-3">
                <button class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Filtrele</button>
                <a href="<?= url('export_envanter', ['tab'=>$tab,'bas'=>$bas,'bit'=>$bit,'kategori_id'=>$kategori_id ?: null]) ?>" class="btn btn-success btn-sm">
                    <i class="fas fa-file-excel"></i> Excel İndir
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Tablo -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <?php if ($tab === 'hareket'): ?>
                <table class="table table-striped table-hover mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>Kod</th>
                            <th>Ürün</th>
                            <th>Kategori</th>
                            <th class="text-end">Giriş</th>
                            <th class="text-end">Çıkış</th>
                            <th class="text-end">Net</th>
                            <th class="text-end">Güncel Stok</th>
                            <th class="text-center">Hareket</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$urunler): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Bu tarih aralığında hareket yok.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($urunler as $u): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($u['kod']) ?></strong></td>
                            <td><?= htmlspecialchars($u['ad']) ?></td>
                            <td><small><?= htmlspecialchars($u['kategori_ad'] ?? '-') ?></small></td>
                            <td class="text-end text-success"><?= number_format($u['toplam_giris'],3) ?></td>
                            <td class="text-end text-danger"><?= number_format($u['toplam_cikis'],3) ?></td>
                            <td class="text-end"><strong><?= number_format($u['toplam_giris']-$u['toplam_cikis'],3) ?></strong></td>
                            <td class="text-end"><?= number_format($u['guncel_miktar'],3) ?> <?= htmlspecialchars($u['birim']) ?></td>
                            <td class="text-center"><span class="badge bg-info"><?= $u['hareket_sayi'] ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <table class="table table-striped table-hover mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>Kod</th>
                            <th>Ürün</th>
                            <th>Kategori</th>
                            <th class="text-end">Stok</th>
                            <th class="text-end">Min</th>
                            <th class="text-end">Alış Fiyat</th>
                            <th class="text-end">Stok Değeri</th>
                            <th class="text-center">Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$urunler): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Kayıt bulunamadı.</td></tr>
                    <?php endif; ?>
                    <?php $topDeger = 0; ?>
                    <?php foreach ($urunler as $u): $deger = $u['miktar'] * $u['alis_fiyat']; $topDeger += $deger; ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($u['kod']) ?></strong></td>
                            <td>
                                <a href="<?= url('stok_duzenle', ['id'=>$u['id']]) ?>"><?= htmlspecialchars($u['ad']) ?></a>
                                <?php if ($u['raf_kodu']): ?><br><small class="text-muted"><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($u['raf_kodu']) ?></small><?php endif; ?>
                            </td>
                            <td><small><?= htmlspecialchars($u['kategori_ad'] ?? '-') ?></small></td>
                            <td class="text-end <?= $u['miktar']<=0?'text-danger fw-bold':($u['miktar']<=$u['min_miktar']?'text-warning fw-bold':'') ?>">
                                <?= number_format($u['miktar'],3) ?> <?= htmlspecialchars($u['birim']) ?>
                            </td>
                            <td class="text-end text-muted"><?= number_format($u['min_miktar'],3) ?></td>
                            <td class="text-end"><?= formatMoney($u['alis_fiyat']) ?> ₺</td>
                            <td class="text-end"><?= formatMoney($deger) ?> ₺</td>
                            <td class="text-center">
                                <?php if ($u['miktar'] <= 0): ?>
                                    <span class="badge bg-danger">BİTTİ</span>
                                <?php elseif ($u['miktar'] <= $u['min_miktar']): ?>
                                    <span class="badge bg-warning text-dark">KRİTİK</span>
                                <?php else: ?>
                                    <span class="badge bg-success">NORMAL</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if ($urunler): ?>
                    <tfoot class="table-light">
                        <tr>
                            <th colspan="6" class="text-end">Toplam Stok Değeri:</th>
                            <th class="text-end"><?= formatMoney($topDeger) ?> ₺</th>
                            <th></th>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>
