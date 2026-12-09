<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();

$kartId = safeInt($_GET['id'] ?? 0);
$donem  = clean($_GET['donem'] ?? '');

$k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
$k->execute([$kartId]);
$kart = $k->fetch();
if (!$kart) { echo '<div class="alert alert-danger">Kart bulunamadı!</div>'; return; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $donem)) { echo '<div class="alert alert-danger">Geçersiz dönem!</div>'; return; }

if (function_exists('kkEkstreleriGuncelle')) { try { kkEkstreleriGuncelle($db, $kartId); } catch (Throwable $e) {} }

$acikDonem = kkAcikDonem((int)$kart['kesim_gunu']);
$gelecek = $donem > $acikDonem;
$acik = $donem === $acikDonem;

// Snapshot (kapanmış dönem) varsa oradan; yoksa canlı türet
$e = $db->prepare("SELECT * FROM `kk_ekstreler` WHERE `kart_id`=? AND `kesim_tarihi`=?");
$e->execute([$kartId, $donem]);
$ekstre = $e->fetch();

// Bu döneme düşen taksit satırları (harcama detayı ile)
$kalemler = $db->prepare("
    SELECT t.taksit_no, t.tutar AS taksit_tutar, t.son_odeme_tarihi,
           h.id AS harcama_id, h.tarih, h.tutar AS harcama_tutar, h.aciklama, h.isyeri, h.kategori,
           h.taksit_sayisi, h.tip, h.durum, c.ad AS cari_ad
    FROM kk_taksitler t
    JOIN kk_harcamalar h ON h.id = t.harcama_id
    LEFT JOIN cariler c ON c.id = h.cari_id
    WHERE t.kart_id = ? AND t.ekstre_donem = ? AND h.durum = 'aktif'
    ORDER BY h.tarih, h.id, t.taksit_no
");
$kalemler->execute([$kartId, $donem]);
$kalemler = $kalemler->fetchAll();

$donemTekcekim = 0; $donemTaksit = 0;
foreach ($kalemler as $km) {
    if ($km['taksit_sayisi'] > 1) $donemTaksit += $km['taksit_tutar'];
    else $donemTekcekim += $km['taksit_tutar'];
}

if ($ekstre) {
    $oncekiDevir = (float)$ekstre['onceki_devir'];
    $toplamBorc  = (float)$ekstre['toplam_borc'];
    $asgari      = (float)$ekstre['asgari_odeme'];
    $odenen      = (float)$ekstre['odenen'];
    $durum       = $ekstre['durum'];
    $sonOdeme    = $ekstre['son_odeme_tarihi'];
    $donemBas    = $ekstre['donem_baslangic'];
} else {
    // Açık / gelecek dönem — canlı hesap (önceki devir = bir önceki dönemin kalan borcu)
    $d = new DateTime($donem);
    [$py, $pm] = kkAddMonthsYM((int)$d->format('Y'), (int)$d->format('n'), -1);
    $oncekiKesim = kkClampDay($py, $pm, (int)$kart['kesim_gunu']);
    $donemBas = (new DateTime($oncekiKesim))->modify('+1 day')->format('Y-m-d');
    $pe = $db->prepare("SELECT (toplam_borc - odenen) FROM `kk_ekstreler` WHERE `kart_id`=? AND `kesim_tarihi`=?");
    $pe->execute([$kartId, $oncekiKesim]);
    $oncekiDevir = $pe->fetchColumn();
    if ($oncekiDevir === false) {
        // hiç snapshot yok → kartın devir bakiyesi (ilk dönemse)
        $ilk = $db->prepare("SELECT MIN(ekstre_donem) FROM `kk_taksitler` WHERE `kart_id`=?");
        $ilk->execute([$kartId]);
        $oncekiDevir = ($ilk->fetchColumn() === $donem) ? (float)$kart['devir_bakiye'] : 0;
    }
    $oncekiDevir = (float)$oncekiDevir;
    $toplamBorc = round($oncekiDevir + $donemTekcekim + $donemTaksit, 2);
    $asgari = round(max(0, $toplamBorc) * (float)$kart['asgari_oran'] / 100, 2);
    // bu döneme işaretli ödemeler
    $odenen = 0;
    $sonOdeme = kkSonOdemeTarihi($donem, (int)$kart['son_odeme_gun_farki']);
    $durum = $gelecek ? 'gelecek' : 'acik';
}

$fAd    = getFirmaAyar('firma_ad') ?: 'FİRMA';
$fBaslik= getFirmaAyar('firma_baslik');
$fAdres = getFirmaAyar('firma_adres');
$fTel   = getFirmaAyar('firma_tel');

$durumRenk = ['odendi'=>'success','kismi'=>'warning','gecikmis'=>'danger','acik'=>'primary','gelecek'=>'secondary'][$durum] ?? 'secondary';
$durumAd   = ['odendi'=>'Ödendi','kismi'=>'Kısmi Ödendi','gecikmis'=>'Gecikmiş','acik'=>'Açık Dönem','gelecek'=>'Gelecek Dönem'][$durum] ?? $durum;
?>

<style>
@media print {
    .sidebar, .top-bar, .no-print { display:none !important; }
    .main-content { margin:0 !important; padding:0 !important; }
    .kk-ekstre { box-shadow:none !important; border:none !important; }
}
.kk-ekstre { max-width: 800px; margin: 0 auto; }
.kk-ekstre .baslik { border-bottom:2px solid #1e3a5f; padding-bottom:8px; margin-bottom:14px; }
.kk-ozet-tablo td { padding:4px 8px; }
</style>

<div class="no-print mb-3 d-flex gap-2">
    <button onclick="window.print()" class="btn btn-primary"><i class="fas fa-print"></i> Yazdır</button>
    <a href="<?= url('kredi_karti_detay', ['id' => $kartId]) ?>" class="btn btn-secondary">← Kart Detayı</a>
    <?php
    // önceki / sonraki dönem
    $dd = new DateTime($donem);
    [$ny,$nm] = kkAddMonthsYM((int)$dd->format('Y'),(int)$dd->format('n'),1);
    [$oy,$om] = kkAddMonthsYM((int)$dd->format('Y'),(int)$dd->format('n'),-1);
    ?>
    <a href="<?= url('kk_ekstre_goruntule', ['id'=>$kartId,'donem'=>kkClampDay($oy,$om,(int)$kart['kesim_gunu'])]) ?>" class="btn btn-outline-dark">← Önceki</a>
    <a href="<?= url('kk_ekstre_goruntule', ['id'=>$kartId,'donem'=>kkClampDay($ny,$nm,(int)$kart['kesim_gunu'])]) ?>" class="btn btn-outline-dark">Sonraki →</a>
</div>

<div class="card kk-ekstre">
    <div class="card-body">
        <div class="d-flex justify-content-between baslik">
            <div>
                <h5 class="mb-0"><?= htmlspecialchars($fAd) ?></h5>
                <?php if ($fAdres): ?><small class="text-muted"><?= htmlspecialchars($fAdres) ?></small><br><?php endif; ?>
                <?php if ($fTel): ?><small class="text-muted"><?= htmlspecialchars($fTel) ?></small><?php endif; ?>
            </div>
            <div class="text-end">
                <h5 class="mb-0">HESAP EKSTRESİ</h5>
                <span class="badge bg-<?= $durumRenk ?>"><?= $durumAd ?></span>
            </div>
        </div>

        <div class="row mb-3">
            <div class="col-6">
                <table class="kk-ozet-tablo">
                    <tr><td class="text-muted">Kart</td><td><strong><?= htmlspecialchars(kkKartEtiket($kart)) ?></strong></td></tr>
                    <tr><td class="text-muted">Kart Sahibi</td><td><?= htmlspecialchars($kart['kart_sahibi'] ?: '-') ?></td></tr>
                    <tr><td class="text-muted">Dönem</td><td><?= date('d.m.Y', strtotime($donemBas)) ?> – <?= date('d.m.Y', strtotime($donem)) ?></td></tr>
                </table>
            </div>
            <div class="col-6">
                <table class="kk-ozet-tablo">
                    <tr><td class="text-muted">Hesap Kesim</td><td><strong><?= date('d.m.Y', strtotime($donem)) ?></strong></td></tr>
                    <tr><td class="text-muted">Son Ödeme Tarihi</td><td><strong class="text-danger"><?= date('d.m.Y', strtotime($sonOdeme)) ?></strong></td></tr>
                    <tr><td class="text-muted">Ekstre No</td><td><?= htmlspecialchars($kart['kod']) ?>-<?= date('Ym', strtotime($donem)) ?></td></tr>
                </table>
            </div>
        </div>

        <table class="table table-sm">
            <thead class="table-light"><tr>
                <th>İşlem Tarihi</th><th>Açıklama</th><th class="text-center">Taksit</th><th class="text-end">Tutar</th>
            </tr></thead>
            <tbody>
            <?php if (!$kalemler): ?><tr><td colspan="4" class="text-center text-muted py-3">Bu dönemde işlem yok</td></tr><?php endif; ?>
            <?php foreach ($kalemler as $km): ?>
                <tr>
                    <td><?= date('d.m.Y', strtotime($km['tarih'])) ?></td>
                    <td>
                        <?= htmlspecialchars($km['aciklama']) ?>
                        <?php if ($km['tip'] !== 'harcama'): ?><span class="badge bg-dark"><?= KK_HARCAMA_TIPLERI[$km['tip']] ?? $km['tip'] ?></span><?php endif; ?>
                        <?php if ($km['isyeri'] || $km['kategori']): ?><small class="d-block text-muted"><?= htmlspecialchars(trim($km['isyeri'].' '.($km['kategori']?'· '.$km['kategori']:''))) ?></small><?php endif; ?>
                    </td>
                    <td class="text-center"><?= $km['taksit_sayisi'] > 1 ? $km['taksit_no'].'/'.$km['taksit_sayisi'] : '—' ?></td>
                    <td class="text-end"><?= formatMoney($km['taksit_tutar']) ?> ₺</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <div class="row justify-content-end">
            <div class="col-md-6">
                <table class="table table-sm">
                    <tr><td>Önceki Dönem Bakiyesi</td><td class="text-end"><?= formatMoney($oncekiDevir) ?> ₺</td></tr>
                    <tr><td>Bu Dönem Tek Çekim</td><td class="text-end"><?= formatMoney($donemTekcekim) ?> ₺</td></tr>
                    <tr><td>Bu Dönem Taksitler</td><td class="text-end"><?= formatMoney($donemTaksit) ?> ₺</td></tr>
                    <?php if ($odenen > 0): ?><tr class="text-success"><td>Yapılan Ödemeler</td><td class="text-end">-<?= formatMoney($odenen) ?> ₺</td></tr><?php endif; ?>
                    <tr class="table-dark"><td><strong>DÖNEM BORCU</strong></td><td class="text-end"><strong><?= formatMoney($toplamBorc) ?> ₺</strong></td></tr>
                    <tr><td>Asgari Ödeme (%<?= rtrim(rtrim(number_format($kart['asgari_oran'],2,',','.'),'0'),',') ?>)</td><td class="text-end"><?= formatMoney($asgari) ?> ₺</td></tr>
                    <?php if ($odenen > 0): ?><tr><td>Kalan</td><td class="text-end fw-bold"><?= formatMoney(max(0,$toplamBorc-$odenen)) ?> ₺</td></tr><?php endif; ?>
                </table>
            </div>
        </div>

        <?php if ($acik): ?>
            <div class="alert alert-primary no-print py-2 small mb-0"><i class="fas fa-info-circle"></i> Bu dönem henüz kesilmedi — <?= date('d.m.Y', strtotime($donem)) ?> tarihine kadar yapılacak harcamalar bu ekstreye eklenecek.</div>
        <?php elseif ($gelecek): ?>
            <div class="alert alert-secondary no-print py-2 small mb-0"><i class="fas fa-clock"></i> Gelecek dönem tahmini — yalnızca şu ana kadar girilmiş taksitleri gösterir.</div>
        <?php endif; ?>
    </div>
</div>
