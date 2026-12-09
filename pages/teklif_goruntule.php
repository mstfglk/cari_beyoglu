<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();
$id = $_GET['id'] ?? 0;

$stmt = $db->prepare("SELECT t.*, c.ad as cari_ad, c.kod as cari_kod, c.vergi_no, c.vergi_dairesi, c.telefon as cari_tel, c.email as cari_email, c.adres as cari_adres, c.sehir as cari_sehir, u.full_name as olusturan
    FROM `teklifler` t JOIN `cariler` c ON t.cari_id=c.id LEFT JOIN `users` u ON t.created_by=u.id WHERE t.id=?");
$stmt->execute([$id]);
$teklif = $stmt->fetch();
if (!$teklif) { echo '<div class="alert alert-danger">Teklif bulunamadı!</div>'; return; }

$kalemler = $db->prepare("SELECT tk.*, s.kod as stok_kod FROM `teklif_kalemler` tk LEFT JOIN `stok` s ON tk.stok_id=s.id WHERE tk.teklif_id=?");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();

$durumRenk = ['beklemede'=>'warning','onaylandi'=>'success','reddedildi'=>'danger','faturalandi'=>'info'];
$durumAd = ['beklemede'=>'Beklemede','onaylandi'=>'Onaylandı','reddedildi'=>'Reddedildi','faturalandi'=>'Faturalandı'];
?>

<style>
@media print {
    .no-print { display:none !important; }
    .teklif-print { border:none !important; box-shadow:none !important; }
}
.teklif-header { background:linear-gradient(135deg,#1e3a5f,#2c5f8a); color:white; padding:25px; border-radius:12px 12px 0 0; }
</style>

<div class="no-print mb-3">
    <button onclick="window.print()" class="btn btn-primary"><i class="fas fa-print"></i> Yazdır</button>
    <a href="<?= navBackUrl(url('teklifler')) ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Geri</a>
</div>

<div class="card teklif-print">
    <div class="teklif-header">
        <div class="row">
            <div class="col-6">
                <h2 class="mb-0">TEKLİF</h2>
                <h5><?= $teklif['teklif_no'] ?></h5>
            </div>
            <div class="col-6 text-end">
                <h3>Ceppar</h3>
                <small>YEDEK PARÇA OTOMOTİV<br>
                Kaptanpaşa Mah. Uzunca Sokak<br>
                No:19/A Beyoğlu/İstanbul<br>
                GSM: 0542 558 44 43<br>
                www.ceppar.net</small>
            </div>
        </div>
    </div>
    <div class="card-body">
        <div class="row mb-4">
            <div class="col-md-6">
                <div class="card bg-light">
                    <div class="card-body">
                        <h6 class="text-muted">MÜŞTERİ BİLGİLERİ</h6>
                        <strong><?= htmlspecialchars($teklif['cari_ad']) ?></strong><br>
                        <?php if ($teklif['cari_adres']): ?><?= htmlspecialchars($teklif['cari_adres']) ?> / <?= $teklif['cari_sehir'] ?><br><?php endif; ?>
                        <?php if ($teklif['cari_tel']): ?>Tel: <?= $teklif['cari_tel'] ?><br><?php endif; ?>
                        <?php if ($teklif['cari_email']): ?>E-posta: <?= $teklif['cari_email'] ?><br><?php endif; ?>
                        <?php if ($teklif['vergi_no']): ?>VN: <?= $teklif['vergi_no'] ?> - <?= $teklif['vergi_dairesi'] ?><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <table class="table table-sm">
                    <tr><td><strong>Teklif No:</strong></td><td><?= $teklif['teklif_no'] ?></td></tr>
                    <tr><td><strong>Tarih:</strong></td><td><?= date('d.m.Y', strtotime($teklif['tarih'])) ?></td></tr>
                    <tr><td><strong>Geçerlilik:</strong></td><td><?= $teklif['gecerlilik_tarih'] ? date('d.m.Y', strtotime($teklif['gecerlilik_tarih'])) : '-' ?></td></tr>
                    <tr><td><strong>Durum:</strong></td><td><span class="badge bg-<?= $durumRenk[$teklif['durum']] ?? 'secondary' ?>"><?= $durumAd[$teklif['durum']] ?? $teklif['durum'] ?></span></td></tr>
                </table>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered">
                <thead class="table-dark">
                    <tr><th>#</th><th>Ürün Kodu</th><th>Ürün Adı</th><th class="text-end">Miktar</th><th>Birim</th><th class="text-end">Birim Fiyat</th><th class="text-end">KDV</th><th class="text-end">Toplam</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($kalemler as $i=>$k): ?>
                    <tr>
                        <td><?= $i+1 ?></td>
                        <td><?= htmlspecialchars($k['stok_kod'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($k['urun_ad']) ?></td>
                        <td class="text-end"><?= $k['miktar'] ?></td>
                        <td><?= $k['birim'] ?></td>
                        <td class="text-end"><?= formatMoney($k['birim_fiyat']) ?> ₺</td>
                        <td class="text-end"><?= formatMoney($k['kdv_tutar']) ?> ₺</td>
                        <td class="text-end"><strong><?= formatMoney($k['toplam']) ?> ₺</strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="row justify-content-end">
            <div class="col-md-4">
                <table class="table table-bordered">
                    <tr><td>Ara Toplam</td><td class="text-end"><?= formatMoney($teklif['ara_toplam']) ?> ₺</td></tr>
                    <?php if ($teklif['indirim_toplam'] > 0): ?>
                    <tr><td>İndirim</td><td class="text-end text-danger">-<?= formatMoney($teklif['indirim_toplam']) ?> ₺</td></tr>
                    <?php endif; ?>
                    <tr><td>KDV</td><td class="text-end"><?= formatMoney($teklif['kdv_toplam']) ?> ₺</td></tr>
                    <tr class="table-warning"><td><strong>GENEL TOPLAM</strong></td><td class="text-end"><strong style="font-size:18px"><?= formatMoney($teklif['genel_toplam']) ?> ₺</strong></td></tr>
                </table>
            </div>
        </div>

        <?php if ($teklif['aciklama']): ?>
        <div class="p-3 bg-light rounded mt-3"><strong>Not:</strong> <?= htmlspecialchars($teklif['aciklama']) ?></div>
        <?php endif; ?>

        <div class="mt-3 text-muted small">Hazırlayan: <?= $teklif['olusturan'] ?? '-' ?> | <?= date('d.m.Y H:i', strtotime($teklif['created_at'])) ?></div>
    </div>
</div>