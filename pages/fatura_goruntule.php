<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$id = safeInt($_GET['id'] ?? 0);

$stmt = $db->prepare("SELECT f.*, c.ad as cari_ad, c.kod as cari_kod, c.vergi_no, c.vergi_dairesi, c.telefon as cari_tel, c.adres as cari_adres, c.sehir as cari_sehir, u.full_name as olusturan
    FROM `faturalar` f
    JOIN `cariler` c ON f.cari_id = c.id
    LEFT JOIN `users` u ON f.created_by = u.id
    WHERE f.id=?");
$stmt->execute([$id]);
$fatura = $stmt->fetch();

if (!$fatura) { echo '<div class="alert alert-danger">Fatura bulunamadı!</div>'; return; }

$kalemler = $db->prepare("SELECT fk.*, s.kod as stok_kod, s.raf_kodu FROM `fatura_kalemler` fk LEFT JOIN `stok` s ON fk.stok_id = s.id WHERE fk.fatura_id=?");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();

$baslik = faturaTipiAd($fatura['fatura_tipi']);
?>

<div class="no-print mb-3">
    <button onclick="window.print()" class="btn btn-primary"><i class="fas fa-print"></i> Yazdır</button>
    <?php if ($fatura['durum'] === 'aktif'): ?>
        <a href="<?= url('fatura_duzenle', ['id' => $id]) ?>" class="btn btn-warning"><i class="fas fa-edit"></i> Düzenle</a>
    <?php endif; ?>
    <a href="<?= navBackUrl(url('faturalar')) ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Geri Dön</a>
</div>

<?php if ($fatura['durum'] === 'iptal'): ?>
    <div class="alert alert-danger"><i class="fas fa-ban"></i> Bu fatura iptal edilmiştir!</div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <div class="row mb-4">
            <div class="col-md-6">
                <h3 class="text-uppercase"><?= htmlspecialchars($baslik) ?></h3>
                <table class="table table-sm table-borderless">
                    <tr><td><strong>Fatura No:</strong></td><td><?= htmlspecialchars($fatura['fatura_no']) ?></td></tr>
                    <tr><td><strong>Tarih:</strong></td><td><?= date('d.m.Y', strtotime($fatura['tarih'])) ?></td></tr>
                    <?php if ($fatura['vade_tarih']): ?>
                    <tr><td><strong>Vade:</strong></td><td><?= date('d.m.Y', strtotime($fatura['vade_tarih'])) ?></td></tr>
                    <?php endif; ?>
                    <tr><td><strong>Durum:</strong></td><td>
                        <span class="badge bg-<?= $fatura['durum'] === 'aktif' ? 'success' : 'danger' ?>">
                            <?= $fatura['durum'] === 'aktif' ? 'Aktif' : 'İptal' ?>
                        </span>
                    </td></tr>
                </table>
            </div>
            <div class="col-md-6">
                <div class="card bg-light">
                    <div class="card-body">
                        <h6>Cari Bilgileri</h6>
                        <strong><?= htmlspecialchars($fatura['cari_kod'] . ' - ' . $fatura['cari_ad']) ?></strong><br>
                        <?php if ($fatura['vergi_no']): ?>VN: <?= htmlspecialchars($fatura['vergi_no']) ?> - <?= htmlspecialchars($fatura['vergi_dairesi'] ?? '') ?><br><?php endif; ?>
                        <?php if ($fatura['cari_tel']): ?>Tel: <?= htmlspecialchars($fatura['cari_tel']) ?><br><?php endif; ?>
                        <?php if ($fatura['cari_adres']): ?><?= htmlspecialchars($fatura['cari_adres']) ?> / <?= htmlspecialchars($fatura['cari_sehir'] ?? '') ?><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered">
                <thead class="table-dark">
                    <tr>
                        <th>#</th><th>Kod</th><th>Raf</th><th>Ürün Adı</th><th class="text-end">Miktar</th>
                        <th>Birim</th><th class="text-end">Birim Fiyat</th><th class="text-end">KDV %</th>
                        <th class="text-end">KDV ₺</th><th class="text-end">İndirim</th><th class="text-end">Toplam</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($kalemler as $i => $k): ?>
                    <tr>
                        <td><?= $i+1 ?></td>
                        <td><?= htmlspecialchars($k['stok_kod'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($k['raf_kodu'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($k['urun_ad']) ?></td>
                        <td class="text-end"><?= $k['miktar'] ?></td>
                        <td><?= htmlspecialchars($k['birim']) ?></td>
                        <td class="text-end"><?= formatMoney($k['birim_fiyat']) ?></td>
                        <td class="text-end">%<?= $k['kdv_orani'] ?></td>
                        <td class="text-end"><?= formatMoney($k['kdv_tutar']) ?></td>
                        <td class="text-end"><?= $k['indirim_tutar'] > 0 ? formatMoney($k['indirim_tutar']) : '-' ?></td>
                        <td class="text-end"><strong><?= formatMoney($k['toplam']) ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="row justify-content-end">
            <div class="col-md-4">
                <table class="table table-bordered">
                    <tr><td>Ara Toplam</td><td class="text-end"><?= formatMoney($fatura['ara_toplam']) ?> ₺</td></tr>
                    <?php if ($fatura['indirim_toplam'] > 0): ?>
                    <tr><td>İndirim</td><td class="text-end text-danger">-<?= formatMoney($fatura['indirim_toplam']) ?> ₺</td></tr>
                    <?php endif; ?>
                    <tr><td>KDV</td><td class="text-end"><?= formatMoney($fatura['kdv_toplam']) ?> ₺</td></tr>
                    <tr class="table-warning"><td><strong>GENEL TOPLAM</strong></td><td class="text-end"><strong style="font-size:18px"><?= formatMoney($fatura['genel_toplam']) ?> ₺</strong></td></tr>
                </table>
            </div>
        </div>

        <?php if ($fatura['aciklama']): ?>
        <div class="mt-3 p-3 bg-light rounded">
            <strong>Açıklama:</strong> <?= htmlspecialchars($fatura['aciklama']) ?>
        </div>
        <?php endif; ?>

        <div class="mt-3 text-muted small">
            Oluşturan: <?= htmlspecialchars($fatura['olusturan'] ?? '-') ?> | <?= date('d.m.Y H:i', strtotime($fatura['created_at'])) ?>
        </div>
    </div>
</div>
