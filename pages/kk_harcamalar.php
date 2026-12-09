<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();

try { $db->query("SELECT 1 FROM `kk_harcamalar` LIMIT 1"); }
catch (PDOException $e) { if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} } }

$kartlar = $db->query("SELECT `id`,`kod`,`banka_ad`,`kart_adi`,`son_dort` FROM `kk_kartlar` ORDER BY `is_active` DESC,`banka_ad`")->fetchAll();
$kategoriler = kkKategoriler();

$fKart  = safeInt($_GET['kart'] ?? 0);
$fBas   = clean($_GET['bas'] ?? date('Y-m-01', strtotime('-2 months')));
$fBit   = clean($_GET['bit'] ?? date('Y-m-d'));
$fKat   = clean($_GET['kategori'] ?? '');
$fTip   = clean($_GET['tip'] ?? '');
$fTaksit= clean($_GET['taksit'] ?? '');
$fAra   = clean(trim($_GET['ara'] ?? ''));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fBas)) $fBas = date('Y-m-01', strtotime('-2 months'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fBit)) $fBit = date('Y-m-d');

$w = ["h.tarih BETWEEN ? AND ?"];
$a = [$fBas, $fBit];
if ($fKart) { $w[] = "h.kart_id = ?"; $a[] = $fKart; }
if ($fKat)  { $w[] = "h.kategori = ?"; $a[] = $fKat; }
if ($fTip && array_key_exists($fTip, KK_HARCAMA_TIPLERI)) { $w[] = "h.tip = ?"; $a[] = $fTip; }
if ($fTaksit === 'taksitli') $w[] = "h.taksit_sayisi > 1";
elseif ($fTaksit === 'tekcekim') $w[] = "h.taksit_sayisi <= 1";
if ($fAra) { $w[] = "(h.aciklama LIKE ? OR h.isyeri LIKE ?)"; $a[] = "%$fAra%"; $a[] = "%$fAra%"; }

$sql = "SELECT h.*, k.banka_ad, k.kart_adi, k.son_dort, k.kod AS kart_kod, c.ad AS cari_ad
        FROM kk_harcamalar h
        JOIN kk_kartlar k ON k.id = h.kart_id
        LEFT JOIN cariler c ON c.id = h.cari_id
        WHERE " . implode(' AND ', $w) . "
        ORDER BY h.tarih DESC, h.id DESC";
$st = $db->prepare($sql);
$st->execute($a);
$harcamalar = $st->fetchAll();

$topHarcama = 0; $topIade = 0; $adet = 0;
foreach ($harcamalar as $h) {
    if ($h['durum'] !== 'aktif') continue;
    $adet++;
    if ($h['tip'] === 'iade') $topIade += $h['tutar'];
    else $topHarcama += $h['tutar'];
}
$netToplam = $topHarcama - $topIade;
?>

<h4 class="mb-3"><i class="fas fa-list text-primary"></i> Kredi Kartı Harcamaları</h4>

<form method="GET" class="card card-body py-2 mb-3 no-print">
    <input type="hidden" name="page" value="kk_harcamalar">
    <div class="row g-2">
        <div class="col-md-2"><label class="form-label small mb-0">Kart</label>
            <select name="kart" class="form-select form-select-sm">
                <option value="0">Tüm kartlar</option>
                <?php foreach ($kartlar as $k): ?><option value="<?= $k['id'] ?>" <?= $fKart == $k['id'] ? 'selected' : '' ?>><?= htmlspecialchars($k['banka_ad'].' '.$k['kart_adi']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><label class="form-label small mb-0">Başlangıç</label><input type="date" name="bas" class="form-control form-control-sm" value="<?= htmlspecialchars($fBas) ?>"></div>
        <div class="col-md-2"><label class="form-label small mb-0">Bitiş</label><input type="date" name="bit" class="form-control form-control-sm" value="<?= htmlspecialchars($fBit) ?>"></div>
        <div class="col-md-2"><label class="form-label small mb-0">Kategori</label>
            <select name="kategori" class="form-select form-select-sm"><option value="">Tümü</option>
                <?php foreach ($kategoriler as $kt): ?><option value="<?= htmlspecialchars($kt) ?>" <?= $fKat === $kt ? 'selected' : '' ?>><?= htmlspecialchars($kt) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><label class="form-label small mb-0">Tip</label>
            <select name="tip" class="form-select form-select-sm"><option value="">Tümü</option>
                <?php foreach (KK_HARCAMA_TIPLERI as $tk => $tv): ?><option value="<?= $tk ?>" <?= $fTip === $tk ? 'selected' : '' ?>><?= $tv ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><label class="form-label small mb-0">Ödeme Şekli</label>
            <select name="taksit" class="form-select form-select-sm">
                <option value="">Tümü</option>
                <option value="tekcekim" <?= $fTaksit === 'tekcekim' ? 'selected' : '' ?>>Tek çekim</option>
                <option value="taksitli" <?= $fTaksit === 'taksitli' ? 'selected' : '' ?>>Taksitli</option>
            </select>
        </div>
        <div class="col-md-3"><label class="form-label small mb-0">Ara (açıklama / işyeri)</label><input type="text" name="ara" class="form-control form-control-sm" value="<?= htmlspecialchars($fAra) ?>"></div>
        <div class="col-md-3 d-flex align-items-end gap-1">
            <button class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> Filtrele</button>
            <a href="<?= url('kk_harcamalar') ?>" class="btn btn-outline-secondary btn-sm">Sıfırla</a>
            <a href="<?= url('kk_harcama_ekle') ?>" class="btn btn-success btn-sm ms-auto"><i class="fas fa-plus"></i> Ekle</a>
        </div>
    </div>
</form>

<div class="row g-2 mb-3">
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">İşlem Adedi</div><div class="h5 mb-0"><?= $adet ?></div></div></div></div>
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">Toplam Harcama</div><div class="h5 mb-0 text-danger"><?= formatMoney($topHarcama) ?> ₺</div></div></div></div>
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">Toplam İade</div><div class="h5 mb-0 text-success"><?= formatMoney($topIade) ?> ₺</div></div></div></div>
    <div class="col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="text-muted small">Net</div><div class="h5 mb-0"><?= formatMoney($netToplam) ?> ₺</div></div></div></div>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead class="table-dark"><tr>
                <th>Tarih</th><th>Kart</th><th>Açıklama</th><th>Kategori</th><th class="text-center">Taksit</th><th class="text-end">Tutar</th><th class="text-center no-print">İşlem</th>
            </tr></thead>
            <tbody>
            <?php if (!$harcamalar): ?><tr><td colspan="7" class="text-center text-muted py-4">Kayıt bulunamadı</td></tr><?php endif; ?>
            <?php foreach ($harcamalar as $h): ?>
                <tr class="<?= $h['durum'] === 'iptal' ? 'text-muted text-decoration-line-through' : '' ?>">
                    <td><small><?= date('d.m.Y', strtotime($h['tarih'])) ?></small></td>
                    <td><small><a href="<?= url('kredi_karti_detay', ['id' => $h['kart_id']]) ?>"><?= htmlspecialchars($h['banka_ad']) ?> ****<?= htmlspecialchars($h['son_dort'] ?: '') ?></a></small></td>
                    <td>
                        <?= htmlspecialchars($h['aciklama']) ?>
                        <?php if ($h['tip'] !== 'harcama'): ?><span class="badge bg-<?= $h['tip'] === 'iade' ? 'success' : 'dark' ?>"><?= KK_HARCAMA_TIPLERI[$h['tip']] ?></span><?php endif; ?>
                        <?php if ($h['isyeri']): ?><small class="d-block text-muted"><?= htmlspecialchars($h['isyeri']) ?><?= $h['cari_ad'] ? ' · '.htmlspecialchars($h['cari_ad']) : '' ?></small><?php endif; ?>
                    </td>
                    <td><small><?= htmlspecialchars($h['kategori'] ?: '—') ?></small></td>
                    <td class="text-center"><?= $h['taksit_sayisi'] > 1 ? $h['taksit_sayisi'].'x' : '—' ?></td>
                    <td class="text-end fw-bold <?= $h['tip'] === 'iade' ? 'text-success' : '' ?>"><?= formatMoney($h['tutar']) ?> ₺</td>
                    <td class="text-center no-print">
                        <a href="<?= url('kk_harcama_ekle', ['duzenle' => $h['id']]) ?>" class="btn btn-sm btn-outline-warning"><i class="fas fa-edit"></i></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
