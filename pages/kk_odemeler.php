<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();

try { $db->query("SELECT 1 FROM `kk_odemeler` LIMIT 1"); }
catch (PDOException $e) { if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} } }

// Silme
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'odeme_sil') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Güvenlik doğrulaması başarısız!');
    } else {
        $oid = safeInt($_POST['odeme_id'] ?? 0);
        try {
            $db->beginTransaction();
            $kid = kkOdemeSil($db, $oid);
            $db->commit();
            if ($kid) {
                logActivity('kk_odeme_sil', "KK ödeme #$oid silindi (kart #$kid)");
                setFlash('success', '<i class="fas fa-check-circle"></i> Ödeme silindi, kasa hareketi geri alındı.');
            } else {
                setFlash('warning', 'Ödeme bulunamadı (daha önce silinmiş olabilir).');
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('danger', 'Silme hatası: ' . htmlspecialchars($e->getMessage()));
        }
    }
    redirectTo('kk_odemeler', array_filter(['kart' => $_GET['kart'] ?? null, 'bas' => $_GET['bas'] ?? null, 'bit' => $_GET['bit'] ?? null, 'kasa' => $_GET['kasa'] ?? null]));
}

$kartlar = $db->query("SELECT `id`,`kod`,`banka_ad`,`kart_adi`,`son_dort` FROM `kk_kartlar` ORDER BY `is_active` DESC,`banka_ad`")->fetchAll();
$kasalar = $db->query("SELECT `id`,`ad` FROM `kasalar` ORDER BY `ad`")->fetchAll();

$fKart = safeInt($_GET['kart'] ?? 0);
$fKasa = clean($_GET['kasa'] ?? '');
$fBas  = clean($_GET['bas'] ?? date('Y-01-01'));
$fBit  = clean($_GET['bit'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fBas)) $fBas = date('Y-01-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fBit)) $fBit = date('Y-m-d');

$w = ["o.tarih BETWEEN ? AND ?"]; $a = [$fBas, $fBit];
if ($fKart) { $w[] = "o.kart_id = ?"; $a[] = $fKart; }
if ($fKasa === 'yok') { $w[] = "o.kasa_id IS NULL"; }
elseif ((int)$fKasa) { $w[] = "o.kasa_id = ?"; $a[] = (int)$fKasa; }

$st = $db->prepare("SELECT o.*, k.banka_ad, k.kart_adi, k.son_dort, k.kod AS kart_kod, ka.ad AS kasa_ad, e.kesim_tarihi
    FROM kk_odemeler o
    JOIN kk_kartlar k ON k.id = o.kart_id
    LEFT JOIN kasalar ka ON ka.id = o.kasa_id
    LEFT JOIN kk_ekstreler e ON e.id = o.ekstre_id
    WHERE " . implode(' AND ', $w) . "
    ORDER BY o.tarih DESC, o.id DESC");
$st->execute($a);
$odemeler = $st->fetchAll();

$toplam = array_sum(array_map(fn($o) => (float)$o['tutar'], $odemeler));
$kartToplam = [];
foreach ($odemeler as $o) {
    $kartToplam[$o['kart_id']]['ad'] = $o['banka_ad'] . ' ****' . $o['son_dort'];
    $kartToplam[$o['kart_id']]['t'] = ($kartToplam[$o['kart_id']]['t'] ?? 0) + (float)$o['tutar'];
}
$qs = array_filter(['kart' => $fKart ?: null, 'bas' => $fBas, 'bit' => $fBit, 'kasa' => $fKasa ?: null]);
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h4 class="mb-0"><i class="fas fa-money-check-alt text-primary"></i> Kredi Kartı Ödemeleri</h4>
    <a href="<?= url('kk_odeme_ekle', array_filter(['kart' => $fKart ?: null, 'donus' => 'liste'])) ?>" class="btn btn-primary"><i class="fas fa-plus"></i> Ödeme Yap</a>
</div>

<form method="GET" class="card card-body py-2 mb-3 no-print">
    <input type="hidden" name="page" value="kk_odemeler">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small mb-0">Kart</label>
            <select name="kart" class="form-select form-select-sm">
                <option value="0">Tüm kartlar</option>
                <?php foreach ($kartlar as $k): ?><option value="<?= $k['id'] ?>" <?= $fKart == $k['id'] ? 'selected' : '' ?>><?= htmlspecialchars(kkKartEtiket($k)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><label class="form-label small mb-0">Başlangıç</label><input type="date" name="bas" class="form-control form-control-sm" value="<?= htmlspecialchars($fBas) ?>"></div>
        <div class="col-md-2"><label class="form-label small mb-0">Bitiş</label><input type="date" name="bit" class="form-control form-control-sm" value="<?= htmlspecialchars($fBit) ?>"></div>
        <div class="col-md-2"><label class="form-label small mb-0">Kasa</label>
            <select name="kasa" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="yok" <?= $fKasa === 'yok' ? 'selected' : '' ?>>Kasaya yansımayan</option>
                <?php foreach ($kasalar as $ka): ?><option value="<?= $ka['id'] ?>" <?= $fKasa === (string)$ka['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ka['ad']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-1">
            <button class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Filtrele</button>
            <a href="<?= url('kk_odemeler') ?>" class="btn btn-outline-secondary btn-sm">Sıfırla</a>
        </div>
    </div>
</form>

<div class="row g-2 mb-3">
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">Ödeme Adedi</div><div class="h5 mb-0"><?= count($odemeler) ?></div></div></div></div>
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">Toplam Ödenen</div><div class="h5 mb-0 text-success"><?= formatMoney($toplam) ?> ₺</div></div></div></div>
    <?php if (count($kartToplam) > 1): ?>
    <div class="col-md-6"><div class="card border-0 shadow-sm"><div class="card-body py-2 small">
        <?php foreach ($kartToplam as $kt): ?><div class="d-flex justify-content-between"><span><?= htmlspecialchars($kt['ad']) ?></span><strong><?= formatMoney($kt['t']) ?> ₺</strong></div><?php endforeach; ?>
    </div></div></div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead class="table-dark"><tr>
                <th>Tarih</th><th>Kart</th><th>Tip</th><th>Ekstre</th><th>Kasa</th><th>Not</th><th class="text-end">Tutar</th><th class="text-center no-print">İşlem</th>
            </tr></thead>
            <tbody>
            <?php if (!$odemeler): ?><tr><td colspan="8" class="text-center text-muted py-4">Bu aralıkta ödeme yok</td></tr><?php endif; ?>
            <?php foreach ($odemeler as $o): ?>
                <tr>
                    <td><small><?= date('d.m.Y', strtotime($o['tarih'])) ?></small></td>
                    <td><small><a href="<?= url('kredi_karti_detay', ['id' => $o['kart_id']]) ?>"><?= htmlspecialchars($o['banka_ad']) ?> ****<?= htmlspecialchars($o['son_dort'] ?: '') ?></a></small></td>
                    <td><small><?= KK_ODEME_TIPLERI[$o['tip']] ?? htmlspecialchars($o['tip']) ?></small></td>
                    <td><small><?= $o['kesim_tarihi'] ? date('m.Y', strtotime($o['kesim_tarihi'])) : '<span class="text-muted">Otomatik</span>' ?></small></td>
                    <td><small><?= $o['kasa_ad'] ? htmlspecialchars($o['kasa_ad']) : '<span class="text-muted">—</span>' ?></small></td>
                    <td><small><?= htmlspecialchars($o['aciklama'] ?? '') ?></small></td>
                    <td class="text-end fw-bold text-success"><?= formatMoney($o['tutar']) ?> ₺</td>
                    <td class="text-center text-nowrap no-print">
                        <a href="<?= url('kk_odeme_ekle', ['duzenle' => $o['id'], 'donus' => 'liste']) ?>" class="btn btn-sm btn-outline-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                        <button type="button" class="btn btn-sm btn-outline-danger" title="Sil" onclick="kkOdemeSil(<?= $o['id'] ?>)"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<form method="POST" id="oSilForm" class="d-none" action="<?= url('kk_odemeler', $qs) ?>"><?= csrfField() ?><input type="hidden" name="action" value="odeme_sil"><input type="hidden" name="odeme_id" id="oSilId"></form>
<script>
function kkOdemeSil(id){ if(confirm('Ödeme silinecek. Kasaya işlendiyse o kasa hareketi de geri alınır. Emin misiniz?')){ document.getElementById('oSilId').value=id; document.getElementById('oSilForm').submit(); } }
</script>
