<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

try { $db->query("SELECT 1 FROM `kk_odemeler` LIMIT 1"); }
catch (PDOException $e) { if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} } }

$kartlar = $db->query("SELECT * FROM `kk_kartlar` WHERE `is_active`=1 ORDER BY `banka_ad`,`kart_adi`")->fetchAll();
$kasaListesi = $db->query("SELECT `id`,`kod`,`ad`,`tip`,`bakiye` FROM `kasalar` WHERE `is_active`=1 AND `tip` IN ('banka','nakit') ORDER BY FIELD(`tip`,'banka','nakit'),`ad`")->fetchAll();

// Düzenleme?
$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenle = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `kk_odemeler` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenle = $s->fetch();
    if (!$duzenle) { echo '<div class="alert alert-danger">Ödeme bulunamadı!</div>'; return; }
}

$kartId = (int)($duzenle['kart_id'] ?? (safeInt($_GET['kart'] ?? 0) ?: ($kartlar[0]['id'] ?? 0)));
$kart = null;
if ($kartId) {
    $k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
    $k->execute([$kartId]);
    $kart = $k->fetch() ?: null;
}
$donus = clean($_GET['donus'] ?? '') === 'liste' ? 'liste' : 'detay';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız! Sayfayı yenileyip tekrar deneyin.';
    } else {
        $postKart = safeInt($_POST['kart_id'] ?? 0);
        $k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
        $k->execute([$postKart]);
        $kart = $k->fetch() ?: null;
        $kartId = $postKart;
        try {
            if (!$kart) throw new Exception('Geçerli bir kart seçin.');
            if ($duzenle && (int)$duzenle['kart_id'] !== $postKart) throw new Exception('Ödemenin kartı değiştirilemez; silip doğru karta yeniden girin.');
            $db->beginTransaction();
            $id = kkOdemeKaydet($db, $kart, [
                'tarih'     => clean($_POST['tarih'] ?? ''),
                'tutar'     => safeFloat($_POST['tutar'] ?? 0),
                'ekstre_id' => safeInt($_POST['ekstre_id'] ?? 0),
                'kasa_id'   => safeInt($_POST['kasa_id'] ?? 0),
                'tip'       => $_POST['tip'] ?? 'manuel',
                'aciklama'  => (string)($_POST['aciklama'] ?? ''), // ham saklanır, çıktıda escape edilir
            ], $duzenle ? (int)$duzenle['id'] : null);
            $db->commit();
            $tutarTxt = formatMoney(safeFloat($_POST['tutar'] ?? 0));
            logActivity($duzenle ? 'kk_odeme_duzenle' : 'kk_odeme_ekle', "KK ödeme #$id: $tutarTxt ₺ (" . kkKartEtiket($kart) . ")");
            setFlash('success', '<i class="fas fa-check-circle"></i> ' . $tutarTxt . ' ₺ ödeme ' . ($duzenle ? 'güncellendi' : 'kaydedildi') . '.');
            if (($_POST['donus'] ?? '') === 'liste') redirectTo('kk_odemeler');
            redirectTo('kredi_karti_detay', ['id' => $kartId]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = $e->getMessage();
        }
    }
}

if (!$kartlar && !$duzenle) {
    echo '<div class="alert alert-info"><i class="fas fa-info-circle"></i> Önce bir kredi kartı tanımlayın. <a href="' . url('kredi_kartlari') . '">Kartlar</a></div>';
    return;
}

$oneri = $kart ? kkOdemeOneri($db, $kart) : null;
$ekstreler = [];
if ($kart) {
    $e = $db->prepare("SELECT * FROM `kk_ekstreler` WHERE `kart_id`=? ORDER BY `kesim_tarihi` DESC");
    $e->execute([$kartId]);
    $ekstreler = $e->fetchAll();
}

// Form değerleri (hata sonrası girilenler korunur)
$f = [
    'tarih'     => $_POST['tarih']     ?? ($duzenle['tarih'] ?? date('Y-m-d')),
    'tutar'     => $_POST['tutar']     ?? ($duzenle ? number_format((float)$duzenle['tutar'], 2, '.', '') : ''),
    'ekstre_id' => $_POST['ekstre_id'] ?? ($duzenle['ekstre_id'] ?? ''),
    'kasa_id'   => $_POST['kasa_id']   ?? ($duzenle ? ($duzenle['kasa_id'] ?? '') : ($kart['odeme_kasa_id'] ?? '')),
    'tip'       => $_POST['tip']       ?? ($duzenle['tip'] ?? 'manuel'),
    'aciklama'  => $_POST['aciklama']  ?? ($duzenle['aciklama'] ?? ''),
];
$n2 = fn($v) => number_format((float)$v, 2, '.', '');
?>

<style>
.kko-kutu { border-radius:10px; padding:10px 12px; background:#f8f9fa; border:1px solid #e9ecef; height:100%; }
.kko-kutu .lbl { font-size:11px; color:#6c757d; }
.kko-kutu .val { font-size:17px; font-weight:700; }
.kko-hizli .btn { text-align:left; }
.kko-hizli .btn small { display:block; font-weight:400; opacity:.85; }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h4 class="mb-0"><i class="fas fa-money-bill-wave text-primary"></i> <?= $duzenle ? 'Ödemeyi Düzenle' : 'Kredi Kartı Ödemesi' ?></h4>
    <div>
        <a href="<?= url('kk_odemeler') ?>" class="btn btn-outline-secondary btn-sm"><i class="fas fa-list"></i> Ödemeler</a>
        <?php if ($kart): ?><a href="<?= url('kredi_karti_detay', ['id' => $kartId]) ?>" class="btn btn-outline-primary btn-sm"><i class="fas fa-credit-card"></i> Kart Detayı</a><?php endif; ?>
    </div>
</div>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="row g-3">
<div class="col-lg-7">
<form method="POST" id="odemeForm" class="card">
    <?= csrfField() ?>
    <input type="hidden" name="donus" value="<?= $donus ?>">
    <div class="card-body">
        <div class="mb-3">
            <label class="form-label fw-bold">Kart</label>
            <?php if ($duzenle): ?>
                <input type="hidden" name="kart_id" value="<?= $kartId ?>">
                <div class="form-control bg-light"><?= htmlspecialchars($kart ? kkKartEtiket($kart) : '—') ?></div>
            <?php else: ?>
                <select name="kart_id" id="kartSec" class="form-select" required>
                    <?php foreach ($kartlar as $kk): ?>
                        <option value="<?= $kk['id'] ?>" <?= $kk['id'] == $kartId ? 'selected' : '' ?>><?= htmlspecialchars(kkKartEtiket($kk)) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </div>

        <?php if ($oneri): $son = $oneri['son_ekstre']; ?>
        <label class="form-label small text-muted mb-1">Hızlı tutar seç</label>
        <div class="row g-2 mb-3 kko-hizli">
            <div class="col-md-4">
                <button type="button" class="btn btn-outline-success w-100" data-tutar="<?= $n2($oneri['son_ekstre_kalan']) ?>" data-tip="tam" <?= $oneri['son_ekstre_kalan'] <= 0 ? 'disabled' : '' ?>>
                    <i class="fas fa-check-double"></i> Ekstreyi kapat
                    <small><?= formatMoney($oneri['son_ekstre_kalan']) ?> ₺</small>
                </button>
            </div>
            <div class="col-md-4">
                <button type="button" class="btn btn-outline-warning w-100" data-tutar="<?= $n2($oneri['asgari_kalan']) ?>" data-tip="asgari" <?= $oneri['asgari_kalan'] <= 0 ? 'disabled' : '' ?>>
                    <i class="fas fa-percentage"></i> Asgari
                    <small><?= formatMoney($oneri['asgari_kalan']) ?> ₺</small>
                </button>
            </div>
            <div class="col-md-4">
                <button type="button" class="btn btn-outline-danger w-100" data-tutar="<?= $n2($oneri['toplam_borc']) ?>" data-tip="tam" <?= $oneri['toplam_borc'] <= 0 ? 'disabled' : '' ?>>
                    <i class="fas fa-wallet"></i> Tüm borç
                    <small><?= formatMoney($oneri['toplam_borc']) ?> ₺ (taksitler dahil)</small>
                </button>
            </div>
        </div>
        <?php endif; ?>

        <div class="row g-2">
            <div class="col-md-6">
                <label class="form-label fw-bold">Tutar (₺)</label>
                <input type="number" name="tutar" id="tutar" class="form-control form-control-lg" step="0.01" min="0.01" required value="<?= htmlspecialchars($f['tutar']) ?>" placeholder="0,00">
                <div id="tutarUyari" class="form-text text-danger d-none"></div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-bold">Ödeme Tarihi</label>
                <input type="date" name="tarih" class="form-control form-control-lg" required value="<?= htmlspecialchars($f['tarih']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">Ödendiği Hesap / Kasa</label>
                <select name="kasa_id" id="kasaSec" class="form-select">
                    <option value="">— Kasaya yansıtma —</option>
                    <?php foreach ($kasaListesi as $ka): ?>
                        <option value="<?= $ka['id'] ?>" data-bakiye="<?= $n2($ka['bakiye'] + (($duzenle && (int)$duzenle['kasa_id'] === (int)$ka['id']) ? (float)$duzenle['tutar'] : 0)) ?>" <?= (string)$f['kasa_id'] === (string)$ka['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ka['ad']) ?> (<?= formatMoney($ka['bakiye']) ?> ₺)
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Seçilirse tutar bu kasadan çıkış olarak düşülür.</div>
                <div id="kasaUyari" class="form-text text-warning fw-bold d-none"></div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Ödeme Tipi</label>
                <select name="tip" id="tip" class="form-select">
                    <?php foreach (KK_ODEME_TIPLERI as $tk => $tv): ?><option value="<?= $tk ?>" <?= $f['tip'] === $tk ? 'selected' : '' ?>><?= $tv ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Hangi ekstre için?</label>
                <select name="ekstre_id" class="form-select">
                    <option value="">Otomatik (en eski borçtan düşülür)</option>
                    <?php foreach ($ekstreler as $e): ?>
                        <option value="<?= $e['id'] ?>" <?= (string)$f['ekstre_id'] === (string)$e['id'] ? 'selected' : '' ?>>
                            <?= date('m.Y', strtotime($e['kesim_tarihi'])) ?> — <?= formatMoney($e['toplam_borc']) ?> ₺ (ödenen <?= formatMoney($e['odenen']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Not</label>
                <input type="text" name="aciklama" class="form-control" maxlength="255" value="<?= htmlspecialchars($f['aciklama']) ?>" placeholder="Örn: EFT, otomatik ödeme...">
            </div>
        </div>
    </div>
    <div class="card-footer d-flex gap-2">
        <button type="submit" class="btn btn-primary btn-lg flex-grow-1"><i class="fas fa-save"></i> <?= $duzenle ? 'Ödemeyi Güncelle' : 'Ödemeyi Kaydet' ?></button>
        <a href="<?= $donus === 'liste' ? url('kk_odemeler') : url('kredi_karti_detay', ['id' => $kartId]) ?>" class="btn btn-outline-secondary btn-lg">Vazgeç</a>
    </div>
</form>
</div>

<?php if ($oneri): $o = $oneri['ozet']; $son = $oneri['son_ekstre']; ?>
<div class="col-lg-5">
    <div class="card">
        <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-file-invoice-dollar"></i> Borç Durumu</h6></div>
        <div class="card-body">
            <?php if ($o['gecikmis']): ?>
                <div class="alert alert-danger py-2"><i class="fas fa-exclamation-triangle"></i> Vadesi geçmiş <strong><?= formatMoney($o['vadesi_gecmis']) ?> ₺</strong> borç var!</div>
            <?php endif; ?>
            <div class="row g-2">
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Son ekstre (<?= $son ? date('m.Y', strtotime($son['kesim_tarihi'])) : '—' ?>) kalan</div><div class="val text-danger"><?= formatMoney($oneri['son_ekstre_kalan']) ?> ₺</div></div></div>
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Son ödeme tarihi</div><div class="val"><?= $son ? date('d.m.Y', strtotime($son['son_odeme_tarihi'])) : '—' ?></div></div></div>
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Asgari kalan</div><div class="val"><?= formatMoney($oneri['asgari_kalan']) ?> ₺</div></div></div>
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Bu dönem biriken (kesilmedi)</div><div class="val"><?= formatMoney($o['donem_ici']) ?> ₺</div></div></div>
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Toplam borç (taksitler dahil)</div><div class="val"><?= formatMoney($oneri['toplam_borc']) ?> ₺</div></div></div>
                <div class="col-6"><div class="kko-kutu"><div class="lbl">Kullanılabilir limit</div><div class="val text-success"><?= formatMoney($o['kullanilabilir_limit']) ?> ₺</div></div></div>
            </div>
            <small class="text-muted d-block mt-2">Sonraki kesim: <?= date('d.m.Y', strtotime($o['sonraki_kesim'])) ?> · Sonraki son ödeme: <?= date('d.m.Y', strtotime($o['sonraki_son_odeme'])) ?></small>
        </div>
    </div>
</div>
<?php endif; ?>
</div>

<script>
(function(){
    var kartSec = document.getElementById('kartSec');
    if (kartSec) kartSec.addEventListener('change', function(){
        var u = new URL(location.href); u.searchParams.set('kart', this.value); location.href = u.toString();
    });
    var tutar = document.getElementById('tutar'), tip = document.getElementById('tip'), uyari = document.getElementById('tutarUyari');
    var toplamBorc = <?= json_encode($oneri ? (float)$oneri['toplam_borc'] : 0) ?>;
    var duzenlemeEski = <?= json_encode($duzenle ? (float)$duzenle['tutar'] : 0) ?>;
    document.querySelectorAll('.kko-hizli [data-tutar]').forEach(function(b){
        b.addEventListener('click', function(){
            tutar.value = this.dataset.tutar; tip.value = this.dataset.tip;
            tutar.dispatchEvent(new Event('input')); tutar.focus();
        });
    });
    function kontrol(){
        var t = parseFloat(tutar.value) || 0;
        var limit = toplamBorc + duzenlemeEski;
        var fazla = t > limit + 0.01;
        uyari.classList.toggle('d-none', !fazla);
        if (fazla) uyari.textContent = 'Tutar toplam borçtan (' + limit.toLocaleString('tr-TR',{minimumFractionDigits:2}) + ' ₺) fazla. Fazlası kartta alacak (artı bakiye) olarak kalır.';
        return fazla;
    }
    var kasaSec = document.getElementById('kasaSec'), kasaUyari = document.getElementById('kasaUyari');
    function kasaKontrol(){
        var opt = kasaSec.options[kasaSec.selectedIndex], t = parseFloat(tutar.value) || 0;
        var b = opt && opt.dataset.bakiye !== undefined ? parseFloat(opt.dataset.bakiye) : null;
        var yetersiz = b !== null && t > b + 0.01;
        kasaUyari.classList.toggle('d-none', !yetersiz);
        if (yetersiz) kasaUyari.textContent = '⚠ Kasa bakiyesi (' + b.toLocaleString('tr-TR',{minimumFractionDigits:2}) + ' ₺) bu ödeme için yetersiz; kasa eksiye düşer.';
    }
    tutar.addEventListener('input', function(){ kontrol(); kasaKontrol(); });
    kasaSec.addEventListener('change', kasaKontrol); kasaKontrol();
    document.getElementById('odemeForm').addEventListener('submit', function(e){
        if (kontrol() && !confirm('Ödeme tutarı toplam borçtan fazla. Yine de kaydedilsin mi?')) e.preventDefault();
    });
    kontrol();
})();
</script>
