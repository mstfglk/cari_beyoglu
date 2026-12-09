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
try {
    $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>stok_sayim</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}


$durum = clean($_GET['durum'] ?? '');
$where = "1=1";
$params = [];
if (in_array($durum, ['taslak','onayli','iptal'], true)) {
    $where .= " AND ss.durum = ?";
    $params[] = $durum;
}

$stmt = $db->prepare("SELECT ss.*, u.full_name AS olusturan, u2.full_name AS onaylayan_ad,
    (SELECT COUNT(*) FROM `stok_sayim_detay` WHERE `sayim_id`=ss.id) AS kalem_sayi
    FROM `stok_sayim` ss
    LEFT JOIN `users` u ON ss.created_by = u.id
    LEFT JOIN `users` u2 ON ss.onaylayan = u2.id
    WHERE $where
    ORDER BY ss.id DESC");
$stmt->execute($params);
$sayimlar = $stmt->fetchAll();
?>

<div class="card mb-3">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
            <div>
                <a href="<?= url('stok_sayim') ?>" class="btn btn-sm <?= !$durum?'btn-primary':'btn-outline-primary' ?>">Tümü</a>
                <a href="<?= url('stok_sayim', ['durum'=>'taslak']) ?>" class="btn btn-sm <?= $durum==='taslak'?'btn-warning':'btn-outline-warning' ?>">Taslak</a>
                <a href="<?= url('stok_sayim', ['durum'=>'onayli']) ?>" class="btn btn-sm <?= $durum==='onayli'?'btn-success':'btn-outline-success' ?>">Onaylı</a>
                <a href="<?= url('stok_sayim', ['durum'=>'iptal']) ?>" class="btn btn-sm <?= $durum==='iptal'?'btn-secondary':'btn-outline-secondary' ?>">İptal</a>
            </div>
            <a href="<?= url('stok_sayim_olustur') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Sayım Fişi</a>
        </div>
    </div>
</div>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    <strong>Stok Sayımı:</strong> Yeni sayım fişi oluşturup ürünleri ekleyin, fiziksel sayım sonucunu girin. Onayladığınızda sistem stoğu otomatik düzeltilir, farklar stok hareketi olarak yazılır.
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-striped table-hover mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Fiş No</th>
                        <th>Tarih</th>
                        <th>Açıklama</th>
                        <th class="text-center">Kalem</th>
                        <th class="text-end">Fark Adet</th>
                        <th class="text-end">Fark Tutar</th>
                        <th>Durum</th>
                        <th>Oluşturan</th>
                        <th>Onay</th>
                        <th class="text-center" width="120">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$sayimlar): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">Sayım fişi yok. <a href="<?= url('stok_sayim_olustur') ?>">Yeni oluştur</a>.</td></tr>
                <?php endif; ?>
                <?php foreach ($sayimlar as $s): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($s['fis_no']) ?></strong></td>
                        <td><?= date('d.m.Y', strtotime($s['tarih'])) ?></td>
                        <td><small><?= htmlspecialchars($s['aciklama'] ?? '-') ?></small></td>
                        <td class="text-center"><span class="badge bg-info"><?= $s['kalem_sayi'] ?></span></td>
                        <td class="text-end <?= $s['toplam_fark_adet']<0?'text-danger':($s['toplam_fark_adet']>0?'text-success':'') ?>">
                            <?= number_format($s['toplam_fark_adet'],3) ?>
                        </td>
                        <td class="text-end <?= $s['toplam_fark_tutar']<0?'text-danger':($s['toplam_fark_tutar']>0?'text-success':'') ?>">
                            <?= formatMoney($s['toplam_fark_tutar']) ?> ₺
                        </td>
                        <td><span class="badge bg-<?= sayimDurumRenk($s['durum']) ?>"><?= sayimDurumAd($s['durum']) ?></span></td>
                        <td><small><?= htmlspecialchars($s['olusturan'] ?? '-') ?></small></td>
                        <td><small>
                            <?php if ($s['onaylayan_ad']): ?>
                                <?= htmlspecialchars($s['onaylayan_ad']) ?><br>
                                <span class="text-muted"><?= date('d.m.Y H:i', strtotime($s['onay_tarih'])) ?></span>
                            <?php else: ?>-<?php endif; ?>
                        </small></td>
                        <td class="text-center">
                            <a href="<?= url('stok_sayim_goruntule', ['id'=>$s['id']]) ?>" class="btn btn-sm btn-info" title="Detay"><i class="fas fa-eye"></i></a>
                            <?php if ($s['durum'] === 'taslak'): ?>
                                <a href="<?= url('stok_sayim_duzenle', ['id'=>$s['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
