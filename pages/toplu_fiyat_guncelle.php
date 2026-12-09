<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

$markaId = safeInt($_POST['marka_id'] ?? $_GET['marka_id'] ?? 0);
$yuzde   = isset($_POST['yuzde']) ? safeFloat($_POST['yuzde']) : (isset($_GET['yuzde']) ? safeFloat($_GET['yuzde']) : null);
$onizleme = [];
$secilenMarka = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'uygula') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } elseif (!$markaId) {
        $hata = 'Marka seçmelisiniz.';
    } elseif ($yuzde === null || abs($yuzde) < 0.01) {
        $hata = 'Geçerli bir yüzde girin (0 hariç).';
    } elseif ($yuzde <= -100) {
        $hata = 'Yüzde -100 veya daha düşük olamaz (fiyat negatif olur).';
    } else {
        $m = $db->prepare("SELECT `ad` FROM `urun_markalari` WHERE `id`=?");
        $m->execute([$markaId]);
        $markaAd = $m->fetchColumn();
        if (!$markaAd) {
            $hata = 'Marka bulunamadı.';
        } else {
            $db->beginTransaction();
            try {
                $etkilenen = $db->prepare("SELECT `id`,`satis_fiyat` FROM `stok` WHERE `marka_id`=? AND `is_active`=1");
                $etkilenen->execute([$markaId]);
                $satirlar = $etkilenen->fetchAll();
                $guncelle = $db->prepare("UPDATE `stok` SET `satis_fiyat`=? WHERE `id`=?");
                $sayac = 0;
                foreach ($satirlar as $s) {
                    $yeniFiyat = round((float)$s['satis_fiyat'] * (1 + $yuzde / 100), 2);
                    if ($yeniFiyat < 0) $yeniFiyat = 0;
                    $guncelle->execute([$yeniFiyat, $s['id']]);
                    $sayac++;
                }
                $db->commit();
                $yon = $yuzde > 0 ? 'zam' : 'indirim';
                logActivity('toplu_fiyat_guncelle', "$markaAd markası: %$yuzde $yon, $sayac ürün etkilendi");
                setFlash('success', '<i class="fas fa-check-circle"></i> "' . htmlspecialchars($markaAd) . '" markasında ' . $sayac . ' ürünün satış fiyatı güncellendi (%' . htmlspecialchars((string)$yuzde) . ').');
                redirectTo('toplu_fiyat_guncelle');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Güncelleme sırasında hata oluştu: ' . $e->getMessage();
            }
        }
    }
} elseif (($_POST['action'] ?? $_GET['action'] ?? '') === 'onizle' && $markaId) {
    $m = $db->prepare("SELECT * FROM `urun_markalari` WHERE `id`=?");
    $m->execute([$markaId]);
    $secilenMarka = $m->fetch();
    if ($secilenMarka && $yuzde !== null) {
        $st = $db->prepare("SELECT `id`,`kod`,`ad`,`satis_fiyat` FROM `stok` WHERE `marka_id`=? AND `is_active`=1 ORDER BY `ad`");
        $st->execute([$markaId]);
        $onizleme = $st->fetchAll();
    }
}

$markalar = $db->query("SELECT * FROM `urun_markalari` WHERE `is_active`=1 ORDER BY `siralama`,`ad`")->fetchAll();
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    Bir marka seçip yüzde girin (örn. <strong>5</strong> = %5 zam, <strong>-10</strong> = %10 indirim).
    Yalnızca <strong>satış fiyatı</strong> güncellenir, alış fiyatına dokunulmaz. Uygulamadan önce etkilenecek
    ürünleri ve yeni fiyatlarını önizleyebilirsiniz.
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="POST" id="onizleForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="onizle">
            <div class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label class="form-label fw-bold">Ürün Markası *</label>
                    <select name="marka_id" class="form-select" required>
                        <option value="">Marka Seçin...</option>
                        <?php foreach ($markalar as $m): ?>
                            <option value="<?= $m['id'] ?>" <?= $markaId == $m['id'] ? 'selected' : '' ?>><?= htmlspecialchars($m['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Yüzde (%) *</label>
                    <input type="number" name="yuzde" class="form-control" step="0.01" value="<?= $yuzde !== null ? htmlspecialchars((string)$yuzde) : '' ?>" placeholder="Örn: 5" required>
                </div>
                <div class="col-md-4">
                    <button type="submit" class="btn btn-primary w-100"><i class="fas fa-eye"></i> Önizle</button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php if ($secilenMarka && $onizleme): ?>
<div class="card">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <h6 class="mb-0"><i class="fas fa-layer-group"></i> Önizleme — <?= htmlspecialchars($secilenMarka['ad']) ?> (%<?= htmlspecialchars((string)$yuzde) ?>) <span class="badge bg-secondary"><?= count($onizleme) ?> ürün</span></h6>
    </div>
    <div class="card-body">
        <div class="table-responsive" style="max-height:420px;overflow-y:auto;">
            <table class="table table-sm table-striped align-middle mb-0">
                <thead class="table-dark"><tr><th>Kod</th><th>Ürün</th><th class="text-end">Mevcut Fiyat</th><th class="text-end">Yeni Fiyat</th></tr></thead>
                <tbody>
                <?php foreach ($onizleme as $u):
                    $yeni = round((float)$u['satis_fiyat'] * (1 + $yuzde / 100), 2);
                    if ($yeni < 0) $yeni = 0;
                ?>
                    <tr>
                        <td><?= htmlspecialchars($u['kod']) ?></td>
                        <td><?= htmlspecialchars($u['ad']) ?></td>
                        <td class="text-end"><?= formatMoney($u['satis_fiyat']) ?> ₺</td>
                        <td class="text-end fw-bold text-<?= $yuzde > 0 ? 'success' : 'danger' ?>"><?= formatMoney($yeni) ?> ₺</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form method="POST" class="mt-3" onsubmit="return confirm('<?= (int)count($onizleme) ?> ürünün satış fiyatı %<?= htmlspecialchars((string)$yuzde) ?> oranında güncellenecek. Bu işlem geri alınamaz. Emin misiniz?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="uygula">
            <input type="hidden" name="marka_id" value="<?= (int)$markaId ?>">
            <input type="hidden" name="yuzde" value="<?= htmlspecialchars((string)$yuzde) ?>">
            <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Uygula — <?= count($onizleme) ?> Ürünü Güncelle</button>
        </form>
    </div>
</div>
<?php elseif ($secilenMarka): ?>
    <div class="alert alert-warning">Bu markaya atanmış aktif ürün bulunamadı.</div>
<?php endif; ?>
