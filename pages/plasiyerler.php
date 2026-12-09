<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

const PLASIYER_PERIYOT = ['haftalik' => 'Haftalık', 'on_bes_gunluk' => '15 Günlük', 'aylik' => 'Aylık'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'ekle' || $action === 'duzenle') {
            $pid       = safeInt($_POST['id'] ?? 0);
            $ad        = clean(trim($_POST['ad'] ?? ''));
            $telefon   = clean(trim($_POST['telefon'] ?? ''));
            $email     = trim($_POST['email'] ?? '');
            $oran      = round((float)str_replace(',', '.', $_POST['prim_orani'] ?? '0'), 2);
            $periyot   = $_POST['odeme_periyodu'] ?? 'aylik';
            $aciklama  = clean(trim($_POST['aciklama'] ?? ''));

            if (!isset(PLASIYER_PERIYOT[$periyot])) $periyot = 'aylik';

            if (!$ad) {
                $hata = 'Plasiyer adı zorunludur!';
            } elseif ($oran < 0 || $oran > 100) {
                $hata = 'Prim oranı 0 ile 100 arasında olmalı!';
            } elseif ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $hata = 'Geçerli bir e-posta girin!';
            } elseif ($action === 'duzenle' && !$pid) {
                $hata = 'Geçersiz kayıt!';
            } else {
                if ($action === 'ekle') {
                    $db->prepare("INSERT INTO `plasiyerler` (`ad`,`telefon`,`email`,`prim_orani`,`odeme_periyodu`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?)")
                       ->execute([$ad, $telefon, $email, $oran, $periyot, $aciklama, $_SESSION['user_id']]);
                    logActivity('plasiyer_ekle', "Plasiyer: $ad (%$oran)");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Plasiyer eklendi.');
                } else {
                    $db->prepare("UPDATE `plasiyerler` SET `ad`=?,`telefon`=?,`email`=?,`prim_orani`=?,`odeme_periyodu`=?,`aciklama`=? WHERE `id`=?")
                       ->execute([$ad, $telefon, $email, $oran, $periyot, $aciklama, $pid]);
                    logActivity('plasiyer_duzenle', "Plasiyer #$pid: $ad (%$oran)");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Plasiyer güncellendi. <small>Oran değişikliği yalnızca bundan sonraki hak edişlere uygulanır.</small>');
                }
                redirectTo('plasiyerler');
            }
        } elseif ($action === 'durum') {
            $pid = safeInt($_POST['id'] ?? 0);
            $db->prepare("UPDATE `plasiyerler` SET `is_active` = 1 - `is_active` WHERE `id` = ?")->execute([$pid]);
            logActivity('plasiyer_durum', "Plasiyer #$pid durum değişti");
            setFlash('success', '<i class="fas fa-check-circle"></i> Durum güncellendi.');
            redirectTo('plasiyerler');
        } elseif ($action === 'sil') {
            $pid = safeInt($_POST['id'] ?? 0);
            $hakedisVar = (int)$db->query("SELECT COUNT(*) FROM `plasiyer_hakedis` WHERE `plasiyer_id` = " . (int)$pid)->fetchColumn();
            $atamaVar   = (int)$db->query("SELECT COUNT(*) FROM `cariler` WHERE `plasiyer_id` = " . (int)$pid)->fetchColumn();
            if ($hakedisVar > 0 || $atamaVar > 0) {
                $hata = "Bu plasiyerin $hakedisVar hak edişi ve $atamaVar müşteri ataması var — silinemez. Bunun yerine <strong>pasife</strong> alın.";
            } else {
                $db->prepare("DELETE FROM `plasiyerler` WHERE `id` = ?")->execute([$pid]);
                logActivity('plasiyer_sil', "Plasiyer #$pid silindi");
                setFlash('success', '<i class="fas fa-check-circle"></i> Plasiyer silindi.');
                redirectTo('plasiyerler');
            }
        }
    }
}

$plasiyerler = plasiyerListesiOzet($db);

$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenle = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `plasiyerler` WHERE `id` = ?");
    $s->execute([$duzenleId]);
    $duzenle = $s->fetch();
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<h4 class="mb-3"><i class="fas fa-user-tie text-primary"></i> Plasiyerler</h4>

<div class="row">
    <div class="col-md-4">
        <div class="card">
            <div class="card-header bg-<?= $duzenle ? 'warning' : 'success' ?> text-<?= $duzenle ? 'dark' : 'white' ?> py-2">
                <h6 class="mb-0"><i class="fas fa-<?= $duzenle ? 'edit' : 'plus' ?>"></i> <?= $duzenle ? 'Plasiyer Düzenle' : 'Yeni Plasiyer' ?></h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $duzenle ? 'duzenle' : 'ekle' ?>">
                    <?php if ($duzenle): ?><input type="hidden" name="id" value="<?= $duzenle['id'] ?>"><?php endif; ?>

                    <div class="mb-2">
                        <label class="form-label small fw-bold">Ad Soyad *</label>
                        <input type="text" name="ad" class="form-control" required maxlength="150" value="<?= htmlspecialchars($duzenle['ad'] ?? '') ?>" autofocus>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-7">
                            <label class="form-label small">Telefon</label>
                            <input type="text" name="telefon" class="form-control form-control-sm" maxlength="30" value="<?= htmlspecialchars($duzenle['telefon'] ?? '') ?>">
                        </div>
                        <div class="col-5">
                            <label class="form-label small fw-bold">Prim % *</label>
                            <input type="number" name="prim_orani" class="form-control form-control-sm" step="0.01" min="0" max="100" required value="<?= htmlspecialchars($duzenle['prim_orani'] ?? '0') ?>">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">E-posta</label>
                        <input type="email" name="email" class="form-control form-control-sm" maxlength="100" value="<?= htmlspecialchars($duzenle['email'] ?? '') ?>">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Prim Ödeme Periyodu</label>
                        <select name="odeme_periyodu" class="form-select form-select-sm">
                            <?php foreach (PLASIYER_PERIYOT as $k => $v): ?>
                                <option value="<?= $k ?>" <?= ($duzenle['odeme_periyodu'] ?? 'aylik') === $k ? 'selected' : '' ?>><?= $v ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small">Açıklama</label>
                        <textarea name="aciklama" class="form-control form-control-sm" rows="2" maxlength="500"><?= htmlspecialchars($duzenle['aciklama'] ?? '') ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-<?= $duzenle ? 'warning' : 'success' ?> w-100">
                        <i class="fas fa-save"></i> <?= $duzenle ? 'Güncelle' : 'Ekle' ?>
                    </button>
                    <?php if ($duzenle): ?><a href="<?= url('plasiyerler') ?>" class="btn btn-secondary w-100 mt-2">İptal</a><?php endif; ?>
                </form>
            </div>
        </div>
        <div class="alert alert-info small mt-3 mb-0">
            <i class="fas fa-info-circle"></i>
            Prim, müşteriden <strong>tahsil edilen tutar</strong> üzerinden hesaplanır (satış değil).
            Milat: <strong><?= htmlspecialchars(plasiyerBaslangicTarihi($db)) ?></strong> — öncesi sayılmaz.
        </div>
    </div>

    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-list"></i> Kayıtlı Plasiyerler <span class="badge bg-secondary"><?= count($plasiyerler) ?></span></h6></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-dark"><tr>
                        <th>Ad</th><th class="text-end">Prim %</th><th class="text-center">Periyot</th>
                        <th class="text-center">Müşteri</th>
                        <th class="text-end">Toplam Hak Ediş</th><th class="text-end">Ödenen</th><th class="text-end">Bekleyen</th>
                        <th class="text-center">İşlem</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$plasiyerler): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Henüz plasiyer yok.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($plasiyerler as $p): ?>
                        <tr class="<?= $p['is_active'] ? '' : 'text-muted' ?> <?= $duzenleId == $p['id'] ? 'table-warning' : '' ?>">
                            <td>
                                <strong><?= htmlspecialchars($p['ad']) ?></strong>
                                <?php if (!$p['is_active']): ?><span class="badge bg-secondary ms-1">Pasif</span><?php endif; ?>
                                <?php if ($p['telefon']): ?><small class="d-block text-muted"><?= htmlspecialchars($p['telefon']) ?></small><?php endif; ?>
                            </td>
                            <td class="text-end fw-bold">%<?= number_format($p['prim_orani'], 2, ',', '.') ?></td>
                            <td class="text-center"><small><?= PLASIYER_PERIYOT[$p['odeme_periyodu']] ?? $p['odeme_periyodu'] ?></small></td>
                            <td class="text-center"><span class="badge bg-info"><?= (int)$p['musteri_sayisi'] ?></span></td>
                            <td class="text-end"><?= formatMoney($p['toplam_hakedis']) ?> ₺</td>
                            <td class="text-end text-success"><?= formatMoney($p['odenen']) ?> ₺</td>
                            <td class="text-end fw-bold <?= $p['bekleyen'] > 0 ? 'text-warning' : '' ?>"><?= formatMoney($p['bekleyen']) ?> ₺</td>
                            <td class="text-center text-nowrap">
                                <a href="<?= url('plasiyer_rapor', ['plasiyer_id' => $p['id']]) ?>" class="btn btn-sm btn-outline-primary" title="Rapor"><i class="fas fa-chart-line"></i></a>
                                <a href="<?= url('plasiyerler', ['duzenle' => $p['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                                <button type="button" class="btn btn-sm btn-outline-secondary" title="<?= $p['is_active'] ? 'Pasife al' : 'Aktifleştir' ?>" onclick="plDurum(<?= $p['id'] ?>)"><i class="fas fa-<?= $p['is_active'] ? 'eye-slash' : 'eye' ?>"></i></button>
                                <?php if ($p['musteri_sayisi'] == 0 && $p['toplam_hakedis'] == 0): ?>
                                    <button type="button" class="btn btn-sm btn-danger" title="Sil" onclick="plSil(<?= $p['id'] ?>, '<?= htmlspecialchars($p['ad'], ENT_QUOTES) ?>')"><i class="fas fa-trash"></i></button>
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

<form method="POST" id="plDurumForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="durum"><input type="hidden" name="id" id="plDurumId"></form>
<form method="POST" id="plSilForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="sil"><input type="hidden" name="id" id="plSilId"></form>

<script>
function plDurum(id) { document.getElementById('plDurumId').value = id; document.getElementById('plDurumForm').submit(); }
function plSil(id, ad) { if (confirm('"' + ad + '" plasiyeri silinecek. Emin misiniz?')) { document.getElementById('plSilId').value = id; document.getElementById('plSilForm').submit(); } }
</script>
