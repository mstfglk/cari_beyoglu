<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = ''; $hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sil') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $silId = safeInt($_POST['id'] ?? 0);
        $h = $db->prepare("SELECT * FROM `hareketler` WHERE `id`=?");
        $h->execute([$silId]);
        $hareket = $h->fetch();
        if ($hareket) {
            if (!empty($hareket['fatura_id']) || !empty($hareket['satis_fis_id'])) {
                $hata = 'Bu hareket bir fatura/satış fişine bağlı. Önce belgeyi iptal edin.';
            } elseif (!empty($hareket['kasa_hareket_id'])) {
                // Bu hareket bir kasa tahsilat/tediye işleminden geliyor — genel silme burada
                // yapılırsa kasa tarafı hiç düzeltilmez ve kasa bakiyesi kalıcı olarak yanlış kalır.
                // Bu tür hareketler yalnızca ilgili kasa hareketi ekranından (Kasalar > Hareket Sil)
                // silinmeli, çünkü orası hem hareketler hem kasa_hareketler tarafını birlikte düzeltiyor.
                $hata = 'Bu hareket bir kasa işlemine (tahsilat/tediye) bağlı. Silmek için Kasalar bölümündeki ilgili hareketi kullanın.';
            } else {
                try {
                    $db->beginTransaction();
                    $db->prepare("DELETE FROM `hareketler` WHERE `id`=?")->execute([$silId]);
                    // Delta ile yamamak yerine tam yeniden hesaplama: bu cari için
                    // önceden birikmiş bir sapma varsa bu işlemde de kendiliğinden düzelir.
                    updateCariBakiye($hareket['cari_id']);
                    $db->commit();
                    logActivity('hareket_sil', "ID=$silId");
                    $mesaj = 'Hareket silindi!';
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $hata = 'Hareket silinemedi: ' . $e->getMessage();
                }
            }
        }
    }
}

$cari_id   = safeInt($_GET['cari_id'] ?? 0);
$baslangic = clean($_GET['baslangic'] ?? '');
$bitis     = clean($_GET['bitis'] ?? '');

$sql = "SELECT h.*, c.ad as cari_ad, c.kod as cari_kod FROM `hareketler` h JOIN `cariler` c ON h.cari_id = c.id WHERE 1=1";
$params = [];
if ($cari_id) { $sql .= " AND h.cari_id=?"; $params[] = $cari_id; }
if ($baslangic && preg_match('/^\d{4}-\d{2}-\d{2}$/', $baslangic)) { $sql .= " AND h.tarih>=?"; $params[] = $baslangic; }
if ($bitis && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bitis)) { $sql .= " AND h.tarih<=?"; $params[] = $bitis; }
$sql .= " ORDER BY h.tarih DESC, h.id DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$hareketler = $stmt->fetchAll();

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <input type="hidden" name="page" value="hareketler">
            <div class="col-md-3">
                <select name="cari_id" id="cariFiltreSelect" class="form-select">
                    <option value="">Tüm Cariler</option>
                    <?php foreach ($cariListesi as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $cari_id == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['kod'] . ' - ' . $c['ad']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><input type="date" name="baslangic" class="form-control" value="<?= htmlspecialchars($baslangic) ?>"></div>
            <div class="col-md-2"><input type="date" name="bitis" class="form-control" value="<?= htmlspecialchars($bitis) ?>"></div>
            <div class="col-md-5">
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrele</button>
                <a href="<?= url('hareketler') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('hareket_ekle') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Hareket</a>
            </div>
        </form>
    </div>
</div>

<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="id" id="silId">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-dark">
                    <tr>
                        <th>Tarih</th><th>Cari</th><th>Belge No</th><th>Belge Tipi</th><th>Açıklama</th>
                        <th class="text-end">Borç</th><th class="text-end">Alacak</th><th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($hareketler) > 0): foreach ($hareketler as $h):
                        $bagli = !empty($h['fatura_id']) || !empty($h['satis_fis_id']) || !empty($h['kasa_hareket_id']);
                    ?>
                    <tr>
                        <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                        <td><strong><?= htmlspecialchars($h['cari_kod']) ?></strong> - <?= htmlspecialchars($h['cari_ad']) ?></td>
                        <td>
                            <?php if ($h['fatura_id']): ?>
                                <a href="<?= url('fatura_goruntule', ['id' => $h['fatura_id']]) ?>"><?= htmlspecialchars($h['belge_no'] ?? '-') ?></a>
                            <?php elseif ($h['satis_fis_id']): ?>
                                <a href="<?= url('satis_fis_goruntule', ['id' => $h['satis_fis_id']]) ?>"><?= htmlspecialchars($h['belge_no'] ?? '-') ?></a>
                            <?php else: ?>
                                <?= htmlspecialchars($h['belge_no'] ?? '-') ?>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge bg-secondary"><?= htmlspecialchars($h['belge_tipi']) ?></span></td>
                        <td><?= htmlspecialchars($h['aciklama'] ?? '-') ?></td>
                        <td class="text-end text-danger"><?= $h['borc'] > 0 ? formatMoney($h['borc']) . ' ₺' : '-' ?></td>
                        <td class="text-end text-success"><?= $h['alacak'] > 0 ? formatMoney($h['alacak']) . ' ₺' : '-' ?></td>
                        <td class="text-center">
                            <?php if ($bagli): ?>
                                <?php $bagliBaslik = !empty($h['kasa_hareket_id']) ? 'Kasa işlemine bağlı — Kasalar bölümünden silinmeli' : 'Belgeden silinmeli'; ?>
                                <span class="badge bg-light text-dark" title="<?= $bagliBaslik ?>"><i class="fas fa-link"></i> Bağlı</span>
                            <?php else: ?>
                                <button type="button" class="btn btn-sm btn-danger" onclick="hareketSil(<?= $h['id'] ?>)"><i class="fas fa-trash"></i></button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; else: ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Kayıt bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="text-muted">Toplam: <?= count($hareketler) ?> kayıt</div>
    </div>
</div>

<script>
function hareketSil(id) {
    if (confirm('Bu hareketi silmek istediğinize emin misiniz?')) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}
</script>

<!-- Select2 — Cari arama için -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(function() {
    $('#cariFiltreSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara (kod veya ad)...',
        width: '100%',
        allowClear: true
    });
});
</script>
