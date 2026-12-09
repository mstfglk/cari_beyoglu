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

$db = getDB();
try {
    $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>kasa_hareketler</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}


$kasa_id = safeInt($_GET['id'] ?? 0);
if (!$kasa_id) { echo '<div class="alert alert-danger">Kasa ID gerekli. <a href="'.url('kasalar').'">Geri</a></div>'; return; }

$st = $db->prepare("SELECT * FROM `kasalar` WHERE `id`=?");
$st->execute([$kasa_id]);
$kasa = $st->fetch();
if (!$kasa) { echo '<div class="alert alert-danger">Kasa bulunamadı.</div>'; return; }

$bas = clean($_GET['bas'] ?? '');
$bit = clean($_GET['bit'] ?? '');
$tip = clean($_GET['tip'] ?? '');
$islem = clean($_GET['islem'] ?? '');

$where = ['kh.kasa_id = ?'];
$params = [$kasa_id];

if ($bas) { $where[] = 'kh.tarih >= ?'; $params[] = $bas; }
if ($bit) { $where[] = 'kh.tarih <= ?'; $params[] = $bit; }
if (in_array($tip, ['giris','cikis'], true)) { $where[] = 'kh.tip = ?'; $params[] = $tip; }
if (in_array($islem, ['tahsilat','tediye','virman','gelir','gider','acilis'], true)) { $where[] = 'kh.islem_tipi = ?'; $params[] = $islem; }

$wsql = implode(' AND ', $where);

$sql = "SELECT kh.*, c.kod AS cari_kod, c.ad AS cari_ad, ks.ad AS karsi_kasa_ad
        FROM `kasa_hareketler` kh
        LEFT JOIN `cariler` c ON kh.cari_id = c.id
        LEFT JOIN `kasalar` ks ON kh.karsi_kasa_id = ks.id
        WHERE $wsql
        ORDER BY kh.tarih ASC, kh.id ASC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$hareketler = $stmt->fetchAll();

// Toplamlar
$top_giris = 0; $top_cikis = 0;
foreach ($hareketler as $h) {
    if ($h['tip'] === 'giris') $top_giris += (float)$h['tutar'];
    else $top_cikis += (float)$h['tutar'];
}

$islemRenk = [
    'tahsilat'=>'success','tediye'=>'danger','virman'=>'primary',
    'gelir'=>'info','gider'=>'warning','acilis'=>'secondary'
];

$yazdirma = isset($_GET['yazdir']);
?>

<?php if ($yazdirma): ?>
<style>
    @media print {
        .sidebar, .main-content > .row:first-child, .no-print, button, a.btn { display: none !important; }
        .main-content { margin-left: 0 !important; padding: 0 !important; }
        body { background: white; }
        .card { border: 1px solid #000 !important; box-shadow: none !important; }
    }
</style>
<?php endif; ?>

<div class="card mb-3 no-print">
    <div class="card-body">
        <form method="GET" class="row align-items-end">
            <input type="hidden" name="page" value="kasa_ekstre">
            <input type="hidden" name="id" value="<?= $kasa_id ?>">
            <div class="col-md-2"><label class="form-label">Başlangıç</label>
                <input type="date" name="bas" class="form-control" value="<?= htmlspecialchars($bas) ?>"></div>
            <div class="col-md-2"><label class="form-label">Bitiş</label>
                <input type="date" name="bit" class="form-control" value="<?= htmlspecialchars($bit) ?>"></div>
            <div class="col-md-2"><label class="form-label">Yön</label>
                <select name="tip" class="form-select">
                    <option value="">Tümü</option>
                    <option value="giris" <?= $tip==='giris'?'selected':'' ?>>Giriş</option>
                    <option value="cikis" <?= $tip==='cikis'?'selected':'' ?>>Çıkış</option>
                </select></div>
            <div class="col-md-2"><label class="form-label">İşlem Tipi</label>
                <select name="islem" class="form-select">
                    <option value="">Tümü</option>
                    <?php foreach (['tahsilat','tediye','virman','gelir','gider','acilis'] as $iv): ?>
                        <option value="<?= $iv ?>" <?= $islem===$iv?'selected':'' ?>><?= kasaIslemAd($iv) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="col-md-4">
                <button class="btn btn-primary"><i class="fas fa-search"></i> Filtrele</button>
                <a href="<?= url('kasa_ekstre', ['id'=>$kasa_id]) ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('kasa_ekstre', ['id'=>$kasa_id,'bas'=>$bas,'bit'=>$bit,'tip'=>$tip,'islem'=>$islem,'yazdir'=>1]) ?>" class="btn btn-info"><i class="fas fa-print"></i> Yazdır</a>
                <a href="<?= url('export_kasa_ekstre', ['id'=>$kasa_id,'bas'=>$bas,'bit'=>$bit]) ?>" class="btn btn-success"><i class="fas fa-file-excel"></i> Excel</a>
            </div>
        </form>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <h4 class="mb-0">
                    <?= htmlspecialchars($kasa['kod'].' - '.$kasa['ad']) ?>
                    <span class="badge bg-<?= ['nakit'=>'success','banka'=>'primary','pos'=>'warning'][$kasa['tip']] ?? 'secondary' ?>">
                        <?= kasaTipiAd($kasa['tip']) ?>
                    </span>
                </h4>
                <?php if ($kasa['banka_ad'] || $kasa['iban']): ?>
                    <small class="text-muted"><?= htmlspecialchars($kasa['banka_ad']) ?> <?= htmlspecialchars($kasa['iban']) ?></small>
                <?php endif; ?>
            </div>
            <div class="text-end">
                <div class="small text-muted">Güncel Bakiye</div>
                <h3 class="<?= $kasa['bakiye']<0?'text-danger':'text-success' ?> mb-0">
                    <?= formatMoney($kasa['bakiye']) ?> ₺
                </h3>
            </div>
        </div>
    </div>
</div>

<div class="row mb-3">
    <div class="col-md-4"><div class="card text-bg-success">
        <div class="card-body py-2">
            <div class="small">Toplam Giriş</div>
            <div class="h5 mb-0"><?= formatMoney($top_giris) ?> ₺</div>
        </div></div></div>
    <div class="col-md-4"><div class="card text-bg-danger">
        <div class="card-body py-2">
            <div class="small">Toplam Çıkış</div>
            <div class="h5 mb-0"><?= formatMoney($top_cikis) ?> ₺</div>
        </div></div></div>
    <div class="col-md-4"><div class="card text-bg-dark">
        <div class="card-body py-2">
            <div class="small">Net (Filtre içi)</div>
            <div class="h5 mb-0"><?= formatMoney($top_giris - $top_cikis) ?> ₺</div>
        </div></div></div>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Tarih</th>
                        <th>Fiş No</th>
                        <th>İşlem</th>
                        <th>İlgili</th>
                        <th>Açıklama</th>
                        <th class="text-end">Giriş</th>
                        <th class="text-end">Çıkış</th>
                        <th class="text-end">Bakiye</th>
                        <th class="text-center no-print">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$hareketler): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">Hareket yok.</td></tr>
                <?php endif; ?>
                <?php foreach ($hareketler as $h): ?>
                <tr>
                    <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                    <td><small><?= htmlspecialchars($h['fis_no'] ?? '-') ?></small></td>
                    <td>
                        <span class="badge bg-<?= $islemRenk[$h['islem_tipi']] ?? 'secondary' ?>">
                            <?= kasaIslemAd($h['islem_tipi']) ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($h['cari_ad']): ?>
                            <small><?= htmlspecialchars($h['cari_kod'].' - '.$h['cari_ad']) ?></small>
                        <?php elseif ($h['karsi_kasa_ad']): ?>
                            <small><i class="fas fa-exchange-alt"></i> <?= htmlspecialchars($h['karsi_kasa_ad']) ?></small>
                        <?php else: ?>
                            <small class="text-muted">-</small>
                        <?php endif; ?>
                    </td>
                    <td><small><?= htmlspecialchars($h['aciklama'] ?? '') ?></small></td>
                    <td class="text-end text-success">
                        <?= $h['tip']==='giris' ? formatMoney($h['tutar']).' ₺' : '' ?>
                    </td>
                    <td class="text-end text-danger">
                        <?= $h['tip']==='cikis' ? formatMoney($h['tutar']).' ₺' : '' ?>
                    </td>
                    <td class="text-end"><strong><?= formatMoney($h['kasa_bakiye']) ?> ₺</strong></td>
                    <td class="text-center no-print">
                        <a href="<?= url('kasa_hareket_goruntule', ['id'=>$h['id']]) ?>" class="btn btn-sm btn-info" title="Detay">
                            <i class="fas fa-eye"></i>
                        </a>
                        <?php if ($h['islem_tipi'] !== 'acilis'): ?>
                            <a href="<?= url('kasa_hareket_duzenle', ['id'=>$h['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle">
                                <i class="fas fa-edit"></i>
                            </a>
                            <?php if (isAdmin()): ?>
                                <a href="<?= url('kasa_hareket_sil', ['id'=>$h['id']]) ?>" class="btn btn-sm btn-danger" title="Sil"
                                   onclick="return confirm('Bu hareketi tüm bağlantılarıyla silmek istediğinize emin misiniz?');">
                                    <i class="fas fa-trash"></i>
                                </a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($yazdirma): ?>
<script>window.onload = function(){ setTimeout(window.print, 300); }</script>
<?php endif; ?>
