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

checkCSRF();
$db = getDB();
try {
    $db->query("SELECT 1 FROM `kasalar` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kasalar` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>kasalar</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}

$mesaj = $hata = '';

// Pasif/Aktif değiştir
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle') {
    if (!isAdmin()) { $hata = 'Yetkiniz yok.'; }
    else {
        $id = safeInt($_POST['id'] ?? 0);
        $st = $db->prepare("UPDATE `kasalar` SET `is_active` = 1 - `is_active` WHERE `id`=?");
        $st->execute([$id]);
        logActivity('kasa_toggle', "Kasa #$id aktif/pasif");
        $mesaj = 'Kasa durumu güncellendi.';
    }
}

// Sil — sadece HİÇ hareket olmayan kasa silinebilir
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sil') {
    if (!isAdmin()) { $hata = 'Yetkiniz yok.'; }
    else {
        $id = safeInt($_POST['id'] ?? 0);
        $har = $db->prepare("SELECT COUNT(*) FROM `kasa_hareketler` WHERE `kasa_id`=?");
        $har->execute([$id]);
        if ($har->fetchColumn() > 0) {
            $hata = 'Bu kasaya ait hareket var. Silinemez. Pasif yapabilirsiniz.';
        } else {
            $db->prepare("DELETE FROM `kasalar` WHERE `id`=?")->execute([$id]);
            logActivity('kasa_sil', "Kasa #$id silindi");
            $mesaj = 'Kasa silindi.';
        }
    }
}

$kasalar = $db->query("SELECT * FROM `kasalar` ORDER BY `is_active` DESC, `tip`, `kod`")->fetchAll();

$toplamlar = ['nakit'=>0,'banka'=>0,'pos'=>0,'all'=>0];
foreach ($kasalar as $k) {
    if (!$k['is_active']) continue;
    $toplamlar[$k['tip']] = ($toplamlar[$k['tip']] ?? 0) + (float)$k['bakiye'];
    $toplamlar['all'] += (float)$k['bakiye'];
}

$tipRenk = ['nakit'=>'success','banka'=>'primary','pos'=>'warning'];
$tipIkon = ['nakit'=>'fa-money-bill-wave','banka'=>'fa-university','pos'=>'fa-credit-card'];
?>

<?php if ($mesaj): ?><div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="row mb-3">
    <div class="col-md-3 col-6">
        <div class="card text-bg-success">
            <div class="card-body py-3">
                <div class="small"><i class="fas fa-money-bill-wave"></i> Nakit Toplam</div>
                <div class="h4 mb-0"><?= formatMoney($toplamlar['nakit']) ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card text-bg-primary">
            <div class="card-body py-3">
                <div class="small"><i class="fas fa-university"></i> Banka Toplam</div>
                <div class="h4 mb-0"><?= formatMoney($toplamlar['banka']) ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card text-bg-warning">
            <div class="card-body py-3">
                <div class="small"><i class="fas fa-credit-card"></i> POS Toplam</div>
                <div class="h4 mb-0"><?= formatMoney($toplamlar['pos']) ?> ₺</div>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card text-bg-dark">
            <div class="card-body py-3">
                <div class="small"><i class="fas fa-wallet"></i> GENEL TOPLAM</div>
                <div class="h4 mb-0"><?= formatMoney($toplamlar['all']) ?> ₺</div>
            </div>
        </div>
    </div>
</div>

<form method="POST" id="iptalForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" id="iptalAction">
    <input type="hidden" name="id" id="iptalId">
</form>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="fas fa-wallet"></i> Kasalar ve Hesaplar</strong>
        <a href="<?= url('kasa_ekle') ?>" class="btn btn-success btn-sm"><i class="fas fa-plus"></i> Yeni Kasa</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-striped mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Kod</th>
                        <th>Ad</th>
                        <th>Tip</th>
                        <th>Banka / IBAN</th>
                        <th class="text-end">Açılış</th>
                        <th class="text-end">Bakiye</th>
                        <th>Durum</th>
                        <th class="text-center" width="220">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$kasalar): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">Henüz kasa yok. <a href="<?= url('kasa_ekle') ?>">Yeni kasa ekleyin</a>.</td></tr>
                <?php endif; ?>
                <?php foreach ($kasalar as $k): ?>
                <tr class="<?= !$k['is_active'] ? 'table-secondary' : '' ?>">
                    <td><strong><?= htmlspecialchars($k['kod']) ?></strong></td>
                    <td><?= htmlspecialchars($k['ad']) ?></td>
                    <td>
                        <span class="badge bg-<?= $tipRenk[$k['tip']] ?? 'secondary' ?>">
                            <i class="fas <?= $tipIkon[$k['tip']] ?? 'fa-wallet' ?>"></i>
                            <?= kasaTipiAd($k['tip']) ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($k['banka_ad']): ?>
                            <small><?= htmlspecialchars($k['banka_ad']) ?></small><br>
                        <?php endif; ?>
                        <?php if ($k['iban']): ?>
                            <small class="text-muted"><?= htmlspecialchars($k['iban']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="text-end"><?= formatMoney($k['acilis_bakiye']) ?> ₺</td>
                    <td class="text-end">
                        <strong class="<?= $k['bakiye'] < 0 ? 'text-danger' : 'text-success' ?>">
                            <?= formatMoney($k['bakiye']) ?> ₺
                        </strong>
                    </td>
                    <td>
                        <?php if ($k['is_active']): ?>
                            <span class="badge bg-success">Aktif</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Pasif</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <a href="<?= url('kasa_ekstre', ['id'=>$k['id']]) ?>" class="btn btn-sm btn-info" title="Ekstre">
                            <i class="fas fa-file-alt"></i>
                        </a>
                        <a href="<?= url('kasa_duzenle', ['id'=>$k['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle">
                            <i class="fas fa-edit"></i>
                        </a>
                        <?php if (isAdmin()): ?>
                            <button type="button" class="btn btn-sm btn-secondary"
                                onclick="if(confirm('Aktif/Pasif değiştirilsin mi?')){document.getElementById('iptalAction').value='toggle';document.getElementById('iptalId').value=<?= $k['id'] ?>;document.getElementById('iptalForm').submit();}">
                                <i class="fas fa-power-off"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-danger"
                                onclick="if(confirm('Bu kasayı SİLMEK istediğinize emin misiniz? (Hareketi olmayan kasa silinebilir.)')){document.getElementById('iptalAction').value='sil';document.getElementById('iptalId').value=<?= $k['id'] ?>;document.getElementById('iptalForm').submit();}">
                                <i class="fas fa-trash"></i>
                            </button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="mt-3 d-flex gap-2 flex-wrap">
    <a href="<?= url('kasa_tahsilat') ?>" class="btn btn-success"><i class="fas fa-hand-holding-usd"></i> Tahsilat</a>
    <a href="<?= url('kasa_tediye') ?>" class="btn btn-danger"><i class="fas fa-money-bill-wave"></i> Tediye</a>
    <a href="<?= url('kasa_virman') ?>" class="btn btn-primary"><i class="fas fa-exchange-alt"></i> Virman</a>
    <a href="<?= url('kasa_gelir') ?>" class="btn btn-outline-success"><i class="fas fa-arrow-down"></i> Gelir</a>
    <a href="<?= url('kasa_gider') ?>" class="btn btn-outline-danger"><i class="fas fa-arrow-up"></i> Gider</a>
</div>
