<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

// "GENEL / MARKASIZ" kaydı — silinmesin / pasife alınmasın (araçsız satışların tek çıkış kapısı)
const ARAC_MARKA_KORUMALI = 'GENEL / MARKASIZ';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'ekle' || $action === 'duzenle') {
            $ad = mb_strtoupper(clean(trim($_POST['ad'] ?? '')), 'UTF-8');
            $siralama = safeInt($_POST['siralama'] ?? 0);
            $mid = safeInt($_POST['id'] ?? 0);

            if (!$ad) {
                $hata = 'Marka adı zorunludur!';
            } elseif (mb_strlen($ad) > 60) {
                $hata = 'Marka adı en fazla 60 karakter olabilir!';
            } elseif ($action === 'duzenle' && !$mid) {
                $hata = 'Geçersiz kayıt!';
            } else {
                // Aynı isimde başka kayıt var mı?
                $check = $db->prepare("SELECT COUNT(*) FROM `arac_markalari` WHERE `ad`=? AND `id`<>?");
                $check->execute([$ad, $action === 'duzenle' ? $mid : 0]);
                if ($check->fetchColumn() > 0) {
                    $hata = 'Bu marka zaten kayıtlı!';
                } elseif ($action === 'ekle') {
                    $db->prepare("INSERT INTO `arac_markalari` (`ad`,`siralama`) VALUES (?,?)")->execute([$ad, $siralama]);
                    logActivity('arac_marka_ekle', "Marka: $ad");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Marka eklendi!');
                    redirectTo('arac_markalari');
                } else {
                    $eski = $db->prepare("SELECT `ad` FROM `arac_markalari` WHERE `id`=?");
                    $eski->execute([$mid]);
                    $eskiAd = $eski->fetchColumn();
                    if ($eskiAd === ARAC_MARKA_KORUMALI && $ad !== ARAC_MARKA_KORUMALI) {
                        $hata = '"' . ARAC_MARKA_KORUMALI . '" kaydının adı değiştirilemez!';
                    } else {
                        $db->prepare("UPDATE `arac_markalari` SET `ad`=?,`siralama`=? WHERE `id`=?")->execute([$ad, $siralama, $mid]);
                        logActivity('arac_marka_duzenle', "ID=$mid: $ad");
                        setFlash('success', '<i class="fas fa-check-circle"></i> Marka güncellendi!');
                        redirectTo('arac_markalari');
                    }
                }
            }
        } elseif ($action === 'durum') {
            $mid = safeInt($_POST['id'] ?? 0);
            $m = $db->prepare("SELECT `ad`,`is_active` FROM `arac_markalari` WHERE `id`=?");
            $m->execute([$mid]);
            $row = $m->fetch();
            if (!$row) {
                $hata = 'Kayıt bulunamadı!';
            } elseif ($row['ad'] === ARAC_MARKA_KORUMALI) {
                $hata = '"' . ARAC_MARKA_KORUMALI . '" kaydı pasife alınamaz!';
            } else {
                $yeni = $row['is_active'] ? 0 : 1;
                $db->prepare("UPDATE `arac_markalari` SET `is_active`=? WHERE `id`=?")->execute([$yeni, $mid]);
                logActivity('arac_marka_durum', "ID=$mid → " . ($yeni ? 'aktif' : 'pasif'));
                setFlash('success', '<i class="fas fa-check-circle"></i> Durum güncellendi!');
                redirectTo('arac_markalari');
            }
        } elseif ($action === 'sil') {
            $mid = safeInt($_POST['id'] ?? 0);
            $m = $db->prepare("SELECT `ad` FROM `arac_markalari` WHERE `id`=?");
            $m->execute([$mid]);
            $ad = $m->fetchColumn();
            if (!$ad) {
                $hata = 'Kayıt bulunamadı!';
            } elseif ($ad === ARAC_MARKA_KORUMALI) {
                $hata = '"' . ARAC_MARKA_KORUMALI . '" kaydı silinemez!';
            } else {
                // Marka fişlerde ada göre saklandığı için silme geçmişi bozmaz; yine de kaç fişte kullanıldığını bildir
                $kullanim = $db->prepare("SELECT COUNT(*) FROM `satis_fisleri` WHERE `marka`=?");
                $kullanim->execute([$ad]);
                $sayi = (int)$kullanim->fetchColumn();
                $db->prepare("DELETE FROM `arac_markalari` WHERE `id`=?")->execute([$mid]);
                logActivity('arac_marka_sil', "ID=$mid: $ad ($sayi fişte kayıtlı)");
                setFlash('success', '<i class="fas fa-check-circle"></i> "' . htmlspecialchars($ad) . '" silindi.' . ($sayi > 0 ? ' (' . $sayi . ' eski fişteki marka bilgisi korunur.)' : ''));
                redirectTo('arac_markalari');
            }
        }
    }
}

$markalar = $db->query("
    SELECT m.*, (SELECT COUNT(*) FROM `satis_fisleri` s WHERE s.marka = m.ad) AS fis_sayisi
    FROM `arac_markalari` m
    ORDER BY m.siralama ASC, m.ad ASC
")->fetchAll();

$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenleMarka = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `arac_markalari` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenleMarka = $s->fetch();
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="row">
    <div class="col-md-4">
        <div class="card">
            <div class="card-header bg-<?= $duzenleMarka ? 'warning' : 'success' ?> text-<?= $duzenleMarka ? 'dark' : 'white' ?>">
                <h6 class="mb-0">
                    <i class="fas fa-<?= $duzenleMarka ? 'edit' : 'plus' ?>"></i>
                    <?= $duzenleMarka ? 'Marka Düzenle' : 'Yeni Araç Markası' ?>
                </h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $duzenleMarka ? 'duzenle' : 'ekle' ?>">
                    <?php if ($duzenleMarka): ?>
                        <input type="hidden" name="id" value="<?= $duzenleMarka['id'] ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Marka Adı *</label>
                        <input type="text" name="ad" class="form-control text-uppercase" value="<?= htmlspecialchars($duzenleMarka['ad'] ?? '') ?>" required maxlength="60" autofocus placeholder="Örn: FORD">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Sıralama</label>
                        <input type="number" name="siralama" class="form-control" value="<?= (int)($duzenleMarka['siralama'] ?? 10) ?>" min="0" max="9999">
                        <small class="text-muted">Küçük değer üstte listelenir. Aynı değerdekiler alfabetik sıralanır.</small>
                    </div>

                    <button type="submit" class="btn btn-<?= $duzenleMarka ? 'warning' : 'success' ?> w-100">
                        <i class="fas fa-save"></i>
                        <?= $duzenleMarka ? 'Güncelle' : 'Marka Ekle' ?>
                    </button>
                    <?php if ($duzenleMarka): ?>
                        <a href="<?= url('arac_markalari') ?>" class="btn btn-secondary w-100 mt-2">İptal</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <div class="alert alert-info mt-3 small mb-0">
            <i class="fas fa-info-circle"></i>
            Satış fişi oluşturulurken araç markası seçimi <strong>zorunludur</strong>. Araçla ilgisi olmayan
            satışlarda <strong><?= htmlspecialchars(ARAC_MARKA_KORUMALI) ?></strong> seçilir; bu kayıt silinemez / pasife alınamaz.
        </div>
    </div>

    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-white">
                <h6 class="mb-0">
                    <i class="fas fa-car"></i>
                    Araç Markaları <span class="badge bg-secondary"><?= count($markalar) ?></span>
                </h6>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th style="width:70px" class="text-center">Sıra</th>
                                <th>Marka</th>
                                <th class="text-center">Durum</th>
                                <th class="text-center">Fiş</th>
                                <th class="text-center">İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($markalar as $m): $korumali = ($m['ad'] === ARAC_MARKA_KORUMALI); ?>
                            <tr class="<?= $duzenleId == $m['id'] ? 'table-warning' : '' ?>">
                                <td class="text-center text-muted"><?= (int)$m['siralama'] ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($m['ad']) ?></strong>
                                    <?php if ($korumali): ?><i class="fas fa-lock text-muted ms-1" title="Korumalı kayıt"></i><?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($m['is_active']): ?>
                                        <span class="badge bg-success">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Pasif</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><span class="badge bg-info"><?= (int)$m['fis_sayisi'] ?></span></td>
                                <td class="text-center text-nowrap">
                                    <a href="<?= url('arac_markalari', ['duzenle' => $m['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <?php if (!$korumali): ?>
                                        <button type="button" class="btn btn-sm btn-<?= $m['is_active'] ? 'outline-secondary' : 'outline-success' ?>"
                                            title="<?= $m['is_active'] ? 'Pasife al' : 'Aktifleştir' ?>"
                                            onclick="markaDurum(<?= $m['id'] ?>)">
                                            <i class="fas fa-<?= $m['is_active'] ? 'eye-slash' : 'eye' ?>"></i>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-danger" title="Sil"
                                            onclick="markaSil(<?= $m['id'] ?>, '<?= htmlspecialchars($m['ad'], ENT_QUOTES) ?>', <?= (int)$m['fis_sayisi'] ?>)">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$markalar): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">Henüz marka yok</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<form method="POST" id="durumForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="durum">
    <input type="hidden" name="id" id="durumId">
</form>
<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="id" id="silId">
</form>

<script>
function markaDurum(id) {
    document.getElementById('durumId').value = id;
    document.getElementById('durumForm').submit();
}
function markaSil(id, ad, fisSayisi) {
    var mesaj = '"' + ad + '" markası silinecek.';
    if (fisSayisi > 0) {
        mesaj += '\n\nBu marka ' + fisSayisi + ' fişte kayıtlı. Eski fişlerdeki marka yazısı korunur, ' +
                 'ancak marka listeden kaldırılır. Devam edilsin mi?';
    } else {
        mesaj += ' Emin misiniz?';
    }
    if (confirm(mesaj)) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}
</script>
