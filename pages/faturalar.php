<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = '';
$hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'iptal') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız.';
    } else {
        $iptalId = safeInt($_POST['id'] ?? 0);
        $f = $db->prepare("SELECT * FROM `faturalar` WHERE `id`=? AND `durum`='aktif'");
        $f->execute([$iptalId]);
        $fatura = $f->fetch();

        if ($fatura) {
            try {
                $db->beginTransaction();
                $tip = $fatura['fatura_tipi'];

                if (in_array($tip, ['satis','iade_alis'], true)) {
                    $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` - ? WHERE `id`=?")
                       ->execute([$fatura['genel_toplam'], $fatura['cari_id']]);
                } else {
                    $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? WHERE `id`=?")
                       ->execute([$fatura['genel_toplam'], $fatura['cari_id']]);
                }

                $kalemler = $db->prepare("SELECT * FROM `fatura_kalemler` WHERE `fatura_id`=?");
                $kalemler->execute([$fatura['id']]);
                $maliyetEtkilenen = [];
                foreach ($kalemler->fetchAll() as $k) {
                    if ($k['stok_id']) {
                        $maliyetEtkilenen[] = (int)$k['stok_id'];
                        if (in_array($tip, ['satis','iade_alis'], true)) {
                            $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")
                               ->execute([$k['miktar'], $k['stok_id']]);
                        } else {
                            $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")
                               ->execute([$k['miktar'], $k['stok_id']]);
                        }
                    }
                }

                $db->prepare("DELETE FROM `hareketler` WHERE `fatura_id`=?")->execute([$fatura['id']]);
                $db->prepare("DELETE FROM `stok_hareketler` WHERE `fatura_id`=?")->execute([$fatura['id']]);
                $db->prepare("UPDATE `faturalar` SET `durum`='iptal' WHERE `id`=?")->execute([$fatura['id']]);

                // İptal edilen alış faturasının maliyet etkisini geri al (geçmişten yeniden hesapla)
                if ($maliyetEtkilenen) {
                    stokMaliyetYenidenHesaplaCoklu($db, $maliyetEtkilenen);
                }

                $db->commit();
                logActivity('fatura_iptal', "Fatura iptal: {$fatura['fatura_no']}");
                $mesaj = "Fatura <strong>" . htmlspecialchars($fatura['fatura_no']) . "</strong> iptal edildi.";
                setFlash('success', $mesaj);
                redirectTo('faturalar');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'İptal hatası: ' . $e->getMessage();
            }
        } else {
            $hata = 'Fatura bulunamadı veya zaten iptal!';
        }
    }
}

$faturaTipi = clean($_GET['tip'] ?? '');
$search = clean($_GET['ara'] ?? '');

$sql = "SELECT f.*, c.ad as cari_ad, c.kod as cari_kod FROM `faturalar` f JOIN `cariler` c ON f.cari_id = c.id WHERE 1=1";
$params = [];
if ($faturaTipi) { $sql .= " AND f.fatura_tipi=?"; $params[] = $faturaTipi; }
if ($search) { $sql .= " AND (f.fatura_no LIKE ? OR c.ad LIKE ?)"; $params[] = "%$search%"; $params[] = "%$search%"; }
$sql .= " ORDER BY f.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$faturalar = $stmt->fetchAll();

$tipRozet = [
    'satis'      => ['bg-primary', 'Satış'],
    'alis'       => ['bg-info',    'Alış'],
    'iade_satis' => ['bg-warning text-dark', 'Satış İade'],
    'iade_alis'  => ['bg-danger',  'Alış İade'],
];
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="faturalar">
            <div class="col-md-3">
                <input type="text" name="ara" class="form-control" placeholder="Fatura No veya Cari ara..." value="<?= htmlspecialchars($search) ?>">
            </div>
            <div class="col-md-2">
                <select name="tip" class="form-select">
                    <option value="">Tüm Tipler</option>
                    <option value="satis"      <?= $faturaTipi === 'satis' ? 'selected' : '' ?>>Satış Faturası</option>
                    <option value="alis"       <?= $faturaTipi === 'alis' ? 'selected' : '' ?>>Alış Faturası</option>
                    <option value="iade_satis" <?= $faturaTipi === 'iade_satis' ? 'selected' : '' ?>>Satış İade</option>
                    <option value="iade_alis"  <?= $faturaTipi === 'iade_alis' ? 'selected' : '' ?>>Alış İade</option>
                </select>
            </div>
            <div class="col-md-7">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Ara</button>
                <a href="<?= url('faturalar') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('fatura_olustur') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Fatura</a>
            </div>
        </form>
    </div>
</div>

<form method="POST" id="iptalForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="iptal">
    <input type="hidden" name="id" id="iptalId">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-dark">
                    <tr>
                        <th>Fatura No</th><th>Tip</th><th>Cari</th><th>Tarih</th>
                        <th class="text-end">Ara Toplam</th><th class="text-end">KDV</th>
                        <th class="text-end">Genel Toplam</th><th>Durum</th><th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($faturalar as $f):
                        $rozet = $tipRozet[$f['fatura_tipi']] ?? ['bg-secondary', $f['fatura_tipi']];
                    ?>
                    <tr class="<?= $f['durum'] === 'iptal' ? 'table-secondary' : '' ?>">
                        <td><strong><?= htmlspecialchars($f['fatura_no']) ?></strong></td>
                        <td><span class="badge <?= $rozet[0] ?>"><?= $rozet[1] ?></span></td>
                        <td><?= htmlspecialchars($f['cari_kod'] . ' - ' . $f['cari_ad']) ?></td>
                        <td><?= date('d.m.Y', strtotime($f['tarih'])) ?></td>
                        <td class="text-end"><?= formatMoney($f['ara_toplam']) ?></td>
                        <td class="text-end"><?= formatMoney($f['kdv_toplam']) ?></td>
                        <td class="text-end"><strong><?= formatMoney($f['genel_toplam']) ?> ₺</strong></td>
                        <td>
                            <?php if ($f['durum'] === 'aktif'): ?>
                                <span class="badge bg-success">Aktif</span>
                            <?php else: ?>
                                <span class="badge bg-danger">İptal</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <div class="btn-group btn-group-sm">
                                <a href="<?= url('fatura_goruntule', ['id' => $f['id']]) ?>" class="btn btn-info" title="Görüntüle"><i class="fas fa-eye"></i></a>
                                <?php if ($f['durum'] === 'aktif'): ?>
                                    <a href="<?= url('fatura_duzenle', ['id' => $f['id']]) ?>" class="btn btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                                    <button type="button" class="btn btn-danger" title="İptal" onclick="faturaIptalEt(<?= $f['id'] ?>, '<?= htmlspecialchars($f['fatura_no'], ENT_QUOTES) ?>')"><i class="fas fa-ban"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$faturalar): ?>
                        <tr><td colspan="9" class="text-center text-muted py-4">Fatura bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function faturaIptalEt(id, no) {
    if (confirm('Fatura ' + no + ' iptal edilecek. Stok ve cari bakiye geri alınacak. Emin misiniz?')) {
        document.getElementById('iptalId').value = id;
        document.getElementById('iptalForm').submit();
    }
}
</script>
