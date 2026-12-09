<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = ''; $hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'sil') {
            $sid = safeInt($_POST['id'] ?? 0);
            if ($sid) {
                $db->prepare("DELETE FROM `sevkler` WHERE `id`=?")->execute([$sid]);
                logActivity('sevk_sil', "ID=$sid");
                $mesaj = 'Sevk fişi silindi!';
                setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
                redirectTo('sevkler');
            }
        } elseif ($action === 'durum') {
            $sid  = safeInt($_POST['id'] ?? 0);
            $yeni = clean($_POST['yeni_durum'] ?? '');
            if ($sid && in_array($yeni, ['hazirlaniyor','kargoda','teslim_edildi','iptal'], true)) {
                $db->prepare("UPDATE `sevkler` SET `durum`=? WHERE `id`=?")->execute([$yeni, $sid]);
                $mesaj = 'Durum güncellendi!';
                setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
                redirectTo('sevkler');
            }
        }
    }
}

$search = clean($_GET['ara'] ?? '');
$durum  = clean($_GET['durum'] ?? '');

$sql = "SELECT s.*, c.ad as cari_ad, c.kod as cari_kod FROM `sevkler` s JOIN `cariler` c ON s.cari_id=c.id WHERE 1=1";
$params = [];
if ($search) { $sql .= " AND (s.sevk_no LIKE ? OR c.ad LIKE ? OR s.takip_no LIKE ?)"; $like="%$search%"; $params = array_merge($params, [$like,$like,$like]); }
if ($durum)  { $sql .= " AND s.durum=?"; $params[] = $durum; }
$sql .= " ORDER BY s.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$sevkler = $stmt->fetchAll();

$durumRenk = ['hazirlaniyor'=>'warning','kargoda'=>'info','teslim_edildi'=>'success','iptal'=>'danger'];
$durumAd   = ['hazirlaniyor'=>'Hazırlanıyor','kargoda'=>'Kargoda','teslim_edildi'=>'Teslim Edildi','iptal'=>'İptal'];
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="sevkler">
            <div class="col-md-3"><input type="text" name="ara" class="form-control" placeholder="Sevk No, Cari, Takip..." value="<?= htmlspecialchars($search) ?>"></div>
            <div class="col-md-2">
                <select name="durum" class="form-select">
                    <option value="">Tüm Durumlar</option>
                    <?php foreach ($durumAd as $k=>$v): ?>
                        <option value="<?= $k ?>" <?= $durum===$k?'selected':'' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-7">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Ara</button>
                <a href="<?= url('sevkler') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('sevk_olustur') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Sevk Fişi</a>
            </div>
        </form>
    </div>
</div>

<form method="POST" id="actionForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action"     id="actionType">
    <input type="hidden" name="id"         id="actionId">
    <input type="hidden" name="yeni_durum" id="actionDurum">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-dark">
                    <tr><th>Sevk No</th><th>Cari</th><th>Düzenleme</th><th>Sevk Tarihi</th><th>Kargo</th><th>Takip No</th><th>Durum</th><th class="text-center">İşlem</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($sevkler as $s): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($s['sevk_no']) ?></strong></td>
                        <td><?= htmlspecialchars($s['cari_kod'].' - '.$s['cari_ad']) ?></td>
                        <td><?= date('d.m.Y', strtotime($s['duzenleme_tarih'])) ?></td>
                        <td><?= $s['sevk_tarih'] ? date('d.m.Y', strtotime($s['sevk_tarih'])) : '-' ?></td>
                        <td><?= htmlspecialchars($s['kargo_firma'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($s['takip_no'] ?? '-') ?></td>
                        <td><span class="badge bg-<?= $durumRenk[$s['durum']] ?? 'secondary' ?>"><?= $durumAd[$s['durum']] ?? $s['durum'] ?></span></td>
                        <td class="text-center">
                            <div class="btn-group btn-group-sm">
                                <a href="<?= url('sevk_goruntule', ['id' => $s['id']]) ?>" class="btn btn-info" title="Görüntüle"><i class="fas fa-eye"></i></a>
                                <?php if ($s['durum']==='hazirlaniyor'): ?>
                                    <button type="button" class="btn btn-primary" title="Kargoya Ver" onclick="durumDegistir(<?= $s['id'] ?>,'kargoda')"><i class="fas fa-truck"></i></button>
                                <?php elseif ($s['durum']==='kargoda'): ?>
                                    <button type="button" class="btn btn-success" title="Teslim Edildi" onclick="durumDegistir(<?= $s['id'] ?>,'teslim_edildi')"><i class="fas fa-check"></i></button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-danger" title="Sil" onclick="sevkSil(<?= $s['id'] ?>, '<?= htmlspecialchars($s['sevk_no'], ENT_QUOTES) ?>')"><i class="fas fa-trash"></i></button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$sevkler): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Sevk fişi bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function sevkSil(id, no) {
    if (confirm('Sevk fişi ' + no + ' silinecek. Emin misiniz?')) {
        document.getElementById('actionType').value = 'sil';
        document.getElementById('actionId').value = id;
        document.getElementById('actionForm').submit();
    }
}
function durumDegistir(id, yeniDurum) {
    document.getElementById('actionType').value = 'durum';
    document.getElementById('actionId').value = id;
    document.getElementById('actionDurum').value = yeniDurum;
    document.getElementById('actionForm').submit();
}
</script>
