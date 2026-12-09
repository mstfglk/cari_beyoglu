<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

try { $db->query("SELECT 1 FROM `kk_kartlar` LIMIT 1"); }
catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
}

$kartlar = $db->query("SELECT * FROM `kk_kartlar` WHERE `is_active`=1 ORDER BY `banka_ad`,`kart_adi`")->fetchAll();
$kategoriler = kkKategoriler();
$cariListesi = $db->query("SELECT `id`,`kod`,`ad`,`vergi_no`,`telefon` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

// Düzenleme?
$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenle = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `kk_harcamalar` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenle = $s->fetch();
    if (!$duzenle) { echo '<div class="alert alert-danger">Harcama bulunamadı!</div>'; return; }
}

$onKartId = $duzenle['kart_id'] ?? (safeInt($_GET['kart'] ?? 0) ?: ($kartlar[0]['id'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $hid       = safeInt($_POST['id'] ?? 0);
        $kartId    = safeInt($_POST['kart_id'] ?? 0);
        $tarih     = clean($_POST['tarih'] ?? date('Y-m-d'));
        $tutar     = safeFloat($_POST['tutar'] ?? 0);
        $aciklama  = clean(trim($_POST['aciklama'] ?? ''));
        $isyeri    = clean(trim($_POST['isyeri'] ?? ''));
        $kategori  = clean(trim($_POST['kategori'] ?? ''));
        $tip       = array_key_exists($_POST['tip'] ?? '', KK_HARCAMA_TIPLERI) ? $_POST['tip'] : 'harcama';
        $taksit    = ($tip === 'harcama') ? max(1, min(36, safeInt($_POST['taksit_sayisi'] ?? 1))) : 1;
        $cariId    = safeInt($_POST['cari_id'] ?? 0) ?: null;

        $kartOk = false;
        foreach ($kartlar as $kk) { if ($kk['id'] == $kartId) { $kartOk = true; break; } }
        // düzenlemede pasif kart da geçerli olabilir
        if (!$kartOk && $hid) {
            $ck = $db->prepare("SELECT COUNT(*) FROM `kk_kartlar` WHERE `id`=?"); $ck->execute([$kartId]);
            $kartOk = $ck->fetchColumn() > 0;
        }

        if (!$kartOk) {
            $hata = 'Geçerli bir kart seçin!';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
            $hata = 'Geçerli bir tarih girin!';
        } elseif ($tutar <= 0) {
            $hata = 'Tutar sıfırdan büyük olmalı!';
        } elseif (!$aciklama) {
            $hata = 'Açıklama zorunludur!';
        } else {
            try {
                $db->beginTransaction();
                if ($hid) {
                    $db->prepare("UPDATE `kk_harcamalar` SET `kart_id`=?,`tarih`=?,`tutar`=?,`aciklama`=?,`isyeri`=?,`kategori`=?,`taksit_sayisi`=?,`tip`=?,`cari_id`=? WHERE `id`=?")
                       ->execute([$kartId,$tarih,$tutar,$aciklama,$isyeri,$kategori,$taksit,$tip,$cariId,$hid]);
                    $harcamaId = $hid;
                    $logMsg = "KK harcama #$hid güncellendi ($tutar ₺)";
                    $logAct = 'kk_harcama_duzenle';
                } else {
                    $db->prepare("INSERT INTO `kk_harcamalar` (`kart_id`,`tarih`,`tutar`,`aciklama`,`isyeri`,`kategori`,`taksit_sayisi`,`tip`,`cari_id`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?,?)")
                       ->execute([$kartId,$tarih,$tutar,$aciklama,$isyeri,$kategori,$taksit,$tip,$cariId,$_SESSION['user_id']]);
                    $harcamaId = (int)$db->lastInsertId();
                    $logMsg = "KK harcama: $tutar ₺ ($taksit taksit) - $aciklama";
                    $logAct = 'kk_harcama_ekle';
                }
                kkHarcamaTaksitleriYaz($db, (int)$harcamaId);
                kkHarcamaCariSenkronize($db, (int)$harcamaId);
                $db->commit();
                logActivity($logAct, $logMsg);
                setFlash('success', '<i class="fas fa-check-circle"></i> Harcama kaydedildi.');
                redirectTo('kredi_karti_detay', ['id' => $kartId]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Hata: ' . $e->getMessage();
            }
        }
        $onKartId = $kartId;
    }
}

$val = function($f, $def = '') use ($duzenle) { return htmlspecialchars($duzenle[$f] ?? $_POST[$f] ?? $def); };
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<?php if (!$kartlar && !$duzenle): ?>
    <div class="alert alert-warning">Önce bir <a href="<?= url('kredi_kartlari') ?>">kredi kartı tanımlayın</a>.</div>
    <?php return; endif; ?>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header bg-<?= $duzenle ? 'warning' : 'primary' ?> text-<?= $duzenle ? 'dark' : 'white' ?> py-2">
                <h6 class="mb-0"><i class="fas fa-<?= $duzenle ? 'edit' : 'plus' ?>"></i> <?= $duzenle ? 'Harcama Düzenle' : 'Yeni Kredi Kartı Harcaması' ?></h6>
            </div>
            <div class="card-body">
                <form method="POST" id="hForm">
                    <?= csrfField() ?>
                    <?php if ($duzenle): ?><input type="hidden" name="id" value="<?= $duzenle['id'] ?>"><?php endif; ?>

                    <div class="row g-2">
                        <div class="col-md-7 mb-2">
                            <label class="form-label small fw-bold">Kart *</label>
                            <select name="kart_id" id="kartSelect" class="form-select form-select-sm" required>
                                <?php foreach ($kartlar as $k): ?>
                                    <option value="<?= $k['id'] ?>"
                                            data-kesim="<?= (int)$k['kesim_gunu'] ?>"
                                            data-gunfark="<?= (int)$k['son_odeme_gun_farki'] ?>"
                                            data-ilk="<?= htmlspecialchars($k['taksit_ilk_ekstre']) ?>"
                                            <?= $onKartId == $k['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars(kkKartEtiket($k)) ?> — kesim <?= (int)$k['kesim_gunu'] ?>
                                    </option>
                                <?php endforeach; ?>
                                <?php if ($duzenle && !in_array($duzenle['kart_id'], array_column($kartlar, 'id'))):
                                    $pk = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?"); $pk->execute([$duzenle['kart_id']]); $pkr = $pk->fetch(); ?>
                                    <option value="<?= $pkr['id'] ?>" data-kesim="<?= (int)$pkr['kesim_gunu'] ?>" data-gunfark="<?= (int)$pkr['son_odeme_gun_farki'] ?>" data-ilk="<?= htmlspecialchars($pkr['taksit_ilk_ekstre']) ?>" selected><?= htmlspecialchars(kkKartEtiket($pkr)) ?> (pasif)</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-5 mb-2">
                            <label class="form-label small fw-bold">İşlem Tarihi *</label>
                            <input type="date" name="tarih" id="tarihInput" class="form-control form-control-sm" required value="<?= $val('tarih', date('Y-m-d')) ?>">
                        </div>
                    </div>

                    <div class="row g-2">
                        <div class="col-md-5 mb-2">
                            <label class="form-label small fw-bold">Tutar (₺) *</label>
                            <input type="number" name="tutar" id="tutarInput" class="form-control form-control-sm" step="0.01" min="0.01" required value="<?= $val('tutar') ?>">
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="form-label small">Tip</label>
                            <select name="tip" id="tipSelect" class="form-select form-select-sm">
                                <?php foreach (KK_HARCAMA_TIPLERI as $k => $v): ?>
                                    <option value="<?= $k ?>" <?= ($duzenle['tip'] ?? $_POST['tip'] ?? 'harcama') === $k ? 'selected' : '' ?>><?= $v ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4 mb-2">
                            <label class="form-label small fw-bold">Taksit Sayısı</label>
                            <input type="number" name="taksit_sayisi" id="taksitInput" class="form-control form-control-sm" min="1" max="36" value="<?= htmlspecialchars($duzenle['taksit_sayisi'] ?? $_POST['taksit_sayisi'] ?? '1') ?>">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold">Açıklama *</label>
                        <input type="text" name="aciklama" class="form-control form-control-sm" required maxlength="255" value="<?= $val('aciklama') ?>" placeholder="Ne için harcandı?">
                    </div>

                    <div class="row g-2">
                        <div class="col-md-6 mb-2">
                            <label class="form-label small">İşyeri</label>
                            <input type="text" name="isyeri" class="form-control form-control-sm" maxlength="150" value="<?= $val('isyeri') ?>" placeholder="Shell, A101…">
                        </div>
                        <div class="col-md-6 mb-2">
                            <label class="form-label small">Kategori</label>
                            <input type="text" name="kategori" class="form-control form-control-sm" list="katListe" maxlength="50" value="<?= $val('kategori') ?>">
                            <datalist id="katListe">
                                <?php foreach ($kategoriler as $kat): ?><option value="<?= htmlspecialchars($kat) ?>"><?php endforeach; ?>
                            </datalist>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small">İlgili Cari <span class="text-muted">(opsiyonel — "Harcama"/"İade" tipinde seçilirse carinin bakiyesine de işlenir, ödeme yapılmış gibi)</span></label>
                        <select name="cari_id" id="cariSelect" class="form-select form-select-sm">
                            <option value="">— Yok —</option>
                            <?php foreach ($cariListesi as $c): ?>
                                <option value="<?= $c['id'] ?>"
                                    data-kod="<?= htmlspecialchars($c['kod']) ?>"
                                    data-ad="<?= htmlspecialchars($c['ad']) ?>"
                                    data-vergino="<?= htmlspecialchars($c['vergi_no'] ?? '') ?>"
                                    data-tel="<?= htmlspecialchars($c['telefon'] ?? '') ?>"
                                    <?= ($duzenle['cari_id'] ?? $_POST['cari_id'] ?? '') == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-<?= $duzenle ? 'warning' : 'success' ?>"><i class="fas fa-save"></i> <?= $duzenle ? 'Güncelle' : 'Kaydet' ?></button>
                    <a href="<?= url($duzenle ? 'kredi_karti_detay' : 'kredi_kartlari', $duzenle ? ['id' => $duzenle['kart_id']] : []) ?>" class="btn btn-secondary">İptal</a>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-primary">
            <div class="card-header bg-light py-2"><h6 class="mb-0"><i class="fas fa-calendar-alt text-primary"></i> Taksit Planı Önizleme</h6></div>
            <div class="card-body">
                <div id="planOzet" class="mb-2 small text-muted"></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>#</th><th>Ekstre Dönemi</th><th>Son Ödeme</th><th class="text-end">Tutar</th></tr></thead>
                        <tbody id="planBody"><tr><td colspan="4" class="text-center text-muted py-3">Tutar girin…</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<style>.select2-container{width:100% !important;} .select2-container .select2-selection--single{height:31px;font-size:13px;}</style>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
// Türkçe karakterleri sadeleştirip küçük harfe çevirir (ö/ü/ş/ç/ğ/ı farkı olmadan arama için)
function turkceNormalize(s) {
    return (s || '').toString().toLocaleLowerCase('tr')
        .replace(/ı/g, 'i').replace(/ğ/g, 'g').replace(/ü/g, 'u')
        .replace(/ş/g, 's').replace(/ö/g, 'o').replace(/ç/g, 'c');
}
// Çok kelimeli, sırasız, esnek cari arama — kod, ad, vergi no, telefon üzerinde.
function cariAramaMatcher(params, data) {
    if ($.trim(params.term) === '') return data;
    if (typeof data.text === 'undefined') return null;
    var el = $(data.element);
    var hay = turkceNormalize([el.data('kod'), el.data('ad'), el.data('vergino'), el.data('tel')].join(' '));
    var tokenlar = turkceNormalize(params.term).split(/\s+/).filter(Boolean);
    var hepsiEslesti = tokenlar.every(function(tok) { return hay.indexOf(tok) > -1; });
    return hepsiEslesti ? data : null;
}
$(document).ready(function() {
    $('#cariSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara... (birden fazla kelime, sırasız)',
        allowClear: true,
        matcher: cariAramaMatcher
    });
});
</script>

<script>
// ---- Client-side taksit önizleme (server ile aynı algoritma) ----
function clampDay(y, m, day){
    while (m > 12){ m -= 12; y++; }
    while (m < 1){ m += 12; y--; }
    var son = new Date(y, m, 0).getDate();
    var d = Math.max(1, Math.min(day, son));
    return new Date(y, m - 1, d);
}
function fmtDate(dt){ return ('0'+dt.getDate()).slice(-2)+'.'+('0'+(dt.getMonth()+1)).slice(-2)+'.'+dt.getFullYear(); }
function fmtISO(dt){ return dt.getFullYear()+'-'+('0'+(dt.getMonth()+1)).slice(-2)+'-'+('0'+dt.getDate()).slice(-2); }
function addMonthsYM(y, m, add){ var t = y*12 + (m-1) + add; return [Math.floor(t/12), (t%12)+1]; }
function ekstreDonem(iso, kesim){
    var p = iso.split('-'); var y=+p[0], m=+p[1], gun=+p[2];
    var kb = clampDay(y, m, kesim);
    if (gun <= kb.getDate()) return kb;
    var nm = addMonthsYM(y, m, 1);
    return clampDay(nm[0], nm[1], kesim);
}
function fmtMoney(n){ return (n||0).toLocaleString('tr-TR', {minimumFractionDigits:2, maximumFractionDigits:2}); }

function planYenile(){
    var opt = document.getElementById('kartSelect').selectedOptions[0];
    if (!opt) return;
    var kesim = +opt.dataset.kesim, gunFark = +opt.dataset.gunfark, ilk = opt.dataset.ilk;
    var tarih = document.getElementById('tarihInput').value;
    var tutar = parseFloat(document.getElementById('tutarInput').value) || 0;
    var tip = document.getElementById('tipSelect').value;
    var N = (tip === 'harcama') ? Math.max(1, parseInt(document.getElementById('taksitInput').value) || 1) : 1;
    var isaret = (tip === 'iade') ? -1 : 1;

    var body = document.getElementById('planBody');
    var ozet = document.getElementById('planOzet');
    if (!tarih || tutar <= 0){ body.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-3">Tutar girin…</td></tr>'; ozet.textContent=''; return; }

    var d0 = ekstreDonem(tarih, kesim);
    if (N > 1 && ilk === 'sonraki'){ var n = addMonthsYM(d0.getFullYear(), d0.getMonth()+1, 1); d0 = clampDay(n[0], n[1], kesim); }

    var tt = Math.floor((tutar / N) * 100) / 100;
    var ilkT = Math.round((tutar - tt * (N - 1)) * 100) / 100;

    var y0 = d0.getFullYear(), m0 = d0.getMonth()+1, rows = '';
    for (var i = 1; i <= N; i++){
        var ym = addMonthsYM(y0, m0, i - 1);
        var kesimDt = clampDay(ym[0], ym[1], kesim);
        var sonOdeme = new Date(kesimDt); sonOdeme.setDate(sonOdeme.getDate() + gunFark);
        var t = isaret * ((i === 1) ? ilkT : tt);
        rows += '<tr><td>'+i+'</td><td>'+fmtDate(kesimDt)+'</td><td>'+fmtDate(sonOdeme)+'</td><td class="text-end">'+fmtMoney(t)+' ₺</td></tr>';
    }
    body.innerHTML = rows;
    if (N > 1) ozet.innerHTML = '<strong>'+N+' taksit</strong> · ilk taksit '+fmtDate(clampDay(y0,m0,kesim))+' ekstresinde · aylık ~'+fmtMoney(isaret*tt)+' ₺';
    else ozet.innerHTML = (tip==='iade'?'İade — ':'Tek çekim — ') + fmtDate(d0) + ' ekstresine düşer';
}
['kartSelect','tarihInput','tutarInput','taksitInput','tipSelect'].forEach(function(id){
    var el = document.getElementById(id);
    el.addEventListener('input', planYenile);
    el.addEventListener('change', planYenile);
});
document.getElementById('tipSelect').addEventListener('change', function(){
    document.getElementById('taksitInput').disabled = (this.value !== 'harcama');
    if (this.value !== 'harcama') document.getElementById('taksitInput').value = 1;
});
planYenile();
</script>
