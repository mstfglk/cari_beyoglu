<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = ''; $hata = '';

// POST işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'ekle') {
            $ad = clean(trim($_POST['ad'] ?? ''));
            $aciklama = clean(trim($_POST['aciklama'] ?? ''));
            if (!$ad) {
                $hata = 'Kategori adı zorunludur!';
            } elseif (mb_strlen($ad) > 100) {
                $hata = 'Kategori adı en fazla 100 karakter olmalı!';
            } else {
                $check = $db->prepare("SELECT COUNT(*) FROM `stok_kategoriler` WHERE `ad`=?");
                $check->execute([$ad]);
                if ($check->fetchColumn() > 0) {
                    $hata = 'Bu kategori zaten kayıtlı!';
                } else {
                    $db->prepare("INSERT INTO `stok_kategoriler` (`ad`,`aciklama`) VALUES (?,?)")->execute([$ad, $aciklama]);
                    logActivity('kategori_ekle', "Kategori: $ad");
                    $mesaj = 'Kategori eklendi!';
                }
            }
        } elseif ($action === 'duzenle') {
            $kid = safeInt($_POST['id'] ?? 0);
            $ad = clean(trim($_POST['ad'] ?? ''));
            $aciklama = clean(trim($_POST['aciklama'] ?? ''));
            if (!$kid || !$ad) {
                $hata = 'Kategori ID ve adı zorunludur!';
            } elseif (mb_strlen($ad) > 100) {
                $hata = 'Kategori adı en fazla 100 karakter olmalı!';
            } else {
                $check = $db->prepare("SELECT COUNT(*) FROM `stok_kategoriler` WHERE `ad`=? AND `id`<>?");
                $check->execute([$ad, $kid]);
                if ($check->fetchColumn() > 0) {
                    $hata = 'Bu isimde başka kategori var!';
                } else {
                    $db->prepare("UPDATE `stok_kategoriler` SET `ad`=?,`aciklama`=? WHERE `id`=?")->execute([$ad, $aciklama, $kid]);
                    logActivity('kategori_duzenle', "ID=$kid: $ad");
                    $mesaj = 'Kategori güncellendi!';
                }
            }
        } elseif ($action === 'sil') {
            $kid = safeInt($_POST['id'] ?? 0);
            if ($kid) {
                // Bu kategoride ürün var mı?
                $sayim = $db->prepare("SELECT COUNT(*) FROM `stok` WHERE `kategori_id`=? AND `is_active`=1");
                $sayim->execute([$kid]);
                $urunSayisi = $sayim->fetchColumn();

                if ($urunSayisi > 0) {
                    $hata = "Bu kategoride <strong>$urunSayisi</strong> aktif ürün var! Önce ürünleri başka kategoriye taşıyın veya silin.";
                } else {
                    $db->prepare("DELETE FROM `stok_kategoriler` WHERE `id`=?")->execute([$kid]);
                    logActivity('kategori_sil', "ID=$kid");
                    $mesaj = 'Kategori silindi!';
                }
            }
        }
    }
}

// Kategorileri al + her birinin ürün sayısı
$kategoriler = $db->query("
    SELECT k.*, (SELECT COUNT(*) FROM `stok` s WHERE s.kategori_id=k.id AND s.is_active=1) as urun_sayisi
    FROM `stok_kategoriler` k
    ORDER BY k.ad ASC
")->fetchAll();

// Düzenleme modu
$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenleKategori = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `stok_kategoriler` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenleKategori = $s->fetch();
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<div class="row">
    <!-- Sol: Form -->
    <div class="col-md-4">
        <div class="card">
            <div class="card-header bg-<?= $duzenleKategori ? 'warning' : 'success' ?> text-<?= $duzenleKategori ? 'dark' : 'white' ?>">
                <h6 class="mb-0">
                    <i class="fas fa-<?= $duzenleKategori ? 'edit' : 'plus' ?>"></i>
                    <?= $duzenleKategori ? 'Kategori Düzenle' : 'Yeni Kategori' ?>
                </h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $duzenleKategori ? 'duzenle' : 'ekle' ?>">
                    <?php if ($duzenleKategori): ?>
                        <input type="hidden" name="id" value="<?= $duzenleKategori['id'] ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Kategori Adı *</label>
                        <input type="text" name="ad" class="form-control" value="<?= htmlspecialchars($duzenleKategori['ad'] ?? '') ?>" required maxlength="100" autofocus>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Açıklama</label>
                        <textarea name="aciklama" class="form-control" rows="3" maxlength="500" placeholder="İsteğe bağlı..."><?= htmlspecialchars($duzenleKategori['aciklama'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-<?= $duzenleKategori ? 'warning' : 'success' ?> w-100">
                        <i class="fas fa-save"></i>
                        <?= $duzenleKategori ? 'Güncelle' : 'Kategori Ekle' ?>
                    </button>
                    <?php if ($duzenleKategori): ?>
                        <a href="<?= url('stok_kategoriler') ?>" class="btn btn-secondary w-100 mt-2">İptal</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>

    <!-- Sağ: Liste -->
    <div class="col-md-8">
        <div class="card">
            <div class="card-header bg-white">
                <h6 class="mb-0">
                    <i class="fas fa-list"></i>
                    Kategoriler <span class="badge bg-secondary"><?= count($kategoriler) ?></span>
                </h6>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th>Ad</th>
                                <th>Açıklama</th>
                                <th class="text-center">Ürün</th>
                                <th class="text-center">İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($kategoriler as $k): ?>
                            <tr class="<?= $duzenleId == $k['id'] ? 'table-warning' : '' ?>">
                                <td><strong><?= htmlspecialchars($k['ad']) ?></strong></td>
                                <td><small class="text-muted"><?= htmlspecialchars($k['aciklama'] ?? '-') ?></small></td>
                                <td class="text-center">
                                    <a href="<?= url('stok', ['kategori' => $k['id']]) ?>" class="badge bg-info text-decoration-none">
                                        <?= $k['urun_sayisi'] ?> ürün
                                    </a>
                                </td>
                                <td class="text-center">
                                    <a href="<?= url('stok_kategoriler', ['duzenle' => $k['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <button type="button" class="btn btn-sm btn-danger" title="Sil"
                                        onclick="kategoriSil(<?= $k['id'] ?>, '<?= htmlspecialchars($k['ad'], ENT_QUOTES) ?>', <?= $k['urun_sayisi'] ?>)">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$kategoriler): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">Henüz kategori yok</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="id" id="silId">
</form>

<script>
function kategoriSil(id, ad, urunSayisi) {
    if (urunSayisi > 0) {
        alert('Bu kategoride ' + urunSayisi + ' aktif ürün var!\nÖnce ürünleri başka kategoriye taşıyın.');
        return;
    }
    if (confirm('"' + ad + '" kategorisi silinecek. Emin misiniz?')) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}
</script>
