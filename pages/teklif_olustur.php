<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`satis_fiyat`,`alis_fiyat`,`kdv_orani`,`miktar` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cari_id = safeInt($_POST['cari_id'] ?? 0);
    $tarih = clean($_POST['tarih'] ?? date('Y-m-d'));
    $gecerlilik = clean($_POST['gecerlilik_tarih'] ?? '') ?: null;
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));
    
    $urun_ids = $_POST['urun_id'] ?? [];
    $urun_adlar = $_POST['urun_ad'] ?? [];
    $miktarlar = $_POST['miktar'] ?? [];
    $birimler = $_POST['birim'] ?? [];
    $birim_fiyatlar = $_POST['birim_fiyat'] ?? [];
    $kdv_oranlari = $_POST['kdv_orani'] ?? [];
    $indirim_oranlari = $_POST['indirim_orani'] ?? [];

    // Mükerrer ürün koruması — aynı stok kartı birden fazla satırda geldiyse tek kaleme birleştir
    $_mk = mergeMukerrerKalemler([
        'urun_id' => $urun_ids, 'urun_ad' => $urun_adlar, 'miktar' => $miktarlar,
        'birim' => $birimler, 'birim_fiyat' => $birim_fiyatlar,
        'kdv_orani' => $kdv_oranlari, 'indirim_orani' => $indirim_oranlari,
    ]);
    $urun_ids = $_mk['urun_id']; $urun_adlar = $_mk['urun_ad']; $miktarlar = $_mk['miktar'];
    $birimler = $_mk['birim']; $birim_fiyatlar = $_mk['birim_fiyat'];
    $kdv_oranlari = $_mk['kdv_orani']; $indirim_oranlari = $_mk['indirim_orani'];

    if (!$cari_id || !$tarih || count($urun_adlar) == 0) {
        $hata = 'Cari, tarih ve en az bir kalem gereklidir!';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçerli bir tarih girin!';
    } else {
        try {
            $db->beginTransaction();
            $teklif_no = generateTeklifNo($db);
            $ara_toplam = 0; $kdv_toplam = 0; $indirim_toplam = 0;

            $stmt = $db->prepare("INSERT INTO `teklifler` (`teklif_no`,`cari_id`,`tarih`,`gecerlilik_tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?)");
            $stmt->execute([$teklif_no, $cari_id, $tarih, $gecerlilik, $aciklama, $_SESSION['user_id']]);
            $teklif_id = $db->lastInsertId();

            for ($i = 0; $i < count($urun_adlar); $i++) {
                $uAd = clean(trim($urun_adlar[$i]));
                if (!$uAd) continue;

                $uId = safeInt($urun_ids[$i]) ?: null;
                $uMiktar = safeFloat($miktarlar[$i]);
                $uBirim = clean($birimler[$i]);
                $uFiyat = safeFloat($birim_fiyatlar[$i]);
                $uKdv = safeFloat($kdv_oranlari[$i]);
                $uInd = safeFloat($indirim_oranlari[$i]);

                if ($uMiktar <= 0) continue;

                $satir = $uMiktar * $uFiyat;
                $ind_tutar = $satir * $uInd / 100;
                $net = $satir - $ind_tutar;
                $kdv_tutar = $net * $uKdv / 100;
                $toplam = $net + $kdv_tutar;

                $ara_toplam += $net;
                $kdv_toplam += $kdv_tutar;
                $indirim_toplam += $ind_tutar;

                $db->prepare("INSERT INTO `teklif_kalemler` (`teklif_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$teklif_id, $uId, $uAd, $uMiktar, $uBirim, $uFiyat, $uKdv, $kdv_tutar, $uInd, $ind_tutar, $toplam]);
            }

            $genel_toplam = $ara_toplam + $kdv_toplam;
            $db->prepare("UPDATE `teklifler` SET `ara_toplam`=?,`kdv_toplam`=?,`indirim_toplam`=?,`genel_toplam`=? WHERE `id`=?")
                ->execute([$ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam, $teklif_id]);

            $db->commit();
            logActivity('teklif_olustur', "Teklif oluşturuldu: $teklif_no, Toplam: $genel_toplam");
            $mesaj = "Teklif <strong>$teklif_no</strong> oluşturuldu! <a href='" . url('teklif_goruntule', ['id' => $teklif_id]) . "' class='alert-link'>Görüntüle →</a>";
            setFlash('success', $mesaj);
            redirectTo('teklif_olustur');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . htmlspecialchars($e->getMessage());
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= $hata ?></div><?php endif; ?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<div class="card">
    <div class="card-body">
        <form method="POST" id="teklifForm">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label">Geçerlilik Tarihi</label>
                    <input type="date" name="gecerlilik_tarih" class="form-control" value="<?= date('Y-m-d', strtotime('+15 days')) ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <input type="text" name="aciklama" class="form-control" placeholder="Teklif notu...">
            </div>

            <hr>
            <div class="card bg-light mb-3">
                <div class="card-body">
                    <h6><i class="fas fa-search"></i> Ürün Ara ve Ekle</h6>
                    <div class="row">
                        <div class="col-md-8">
                            <select id="urunArama" class="form-select">
                                <option value="">Ürün arayın...</option>
                                <?php foreach ($urunListesi as $u): ?>
                                    <option value="<?= $u['id'] ?>" data-kod="<?= htmlspecialchars($u['kod']) ?>" data-ad="<?= htmlspecialchars($u['ad']) ?>" data-birim="<?= $u['birim'] ?>" data-satis="<?= $u['satis_fiyat'] ?>" data-kdv="<?= $u['kdv_orani'] ?>" data-stok="<?= $u['miktar'] ?>">
                                        <?= htmlspecialchars($u['kod'].' - '.$u['ad'].' | Fiyat: '.formatMoney($u['satis_fiyat']).'₺') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <input type="number" id="eklemeMiktar" class="form-control" value="1" min="0.001" step="0.001">
                        </div>
                        <div class="col-md-2">
                            <button type="button" class="btn btn-success w-100" onclick="stokUrunEkle()"><i class="fas fa-plus"></i> Ekle</button>
                        </div>
                    </div>
                </div>
            </div>

            <div id="kalemContainer">
                <div class="text-center text-muted py-4" id="bosUyari">
                    <i class="fas fa-inbox fa-3x mb-2"></i><p>Ürün ekleyin</p>
                </div>
            </div>

            <hr>
            <div class="row justify-content-end">
                <div class="col-md-4">
                    <table class="table table-sm">
                        <tr><td>Ara Toplam:</td><td class="text-end" id="araToplam">0,00 ₺</td></tr>
                        <tr><td>İndirim:</td><td class="text-end text-danger" id="topIndirim">0,00 ₺</td></tr>
                        <tr><td>KDV:</td><td class="text-end" id="topKdv">0,00 ₺</td></tr>
                        <tr class="table-warning"><td><strong>TOPLAM:</strong></td><td class="text-end"><strong id="genelToplam">0,00 ₺</strong></td></tr>
                    </table>
                </div>
            </div>

            <button type="submit" class="btn btn-success btn-lg" id="kaydetBtn" disabled><i class="fas fa-save"></i> Teklifi Kaydet</button>
            <a href="<?= url('teklifler') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
let kalemIndex = 0;
$(document).ready(function() {
    $('#urunArama').select2({ theme:'bootstrap-5', placeholder:'🔍 Ürün arayın...', allowClear:true });
    $('#cariSelect').select2({ theme:'bootstrap-5', placeholder:'🔍 Cari ara...' });
    $('#eklemeMiktar').on('keypress', function(e) { if(e.which===13){e.preventDefault();stokUrunEkle();} });
});

function stokUrunEkle() {
    var sel = document.getElementById('urunArama');
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) { alert('Ürün seçin!'); return; }
    var miktar = parseFloat(document.getElementById('eklemeMiktar').value) || 1;
    // Mükerrer ürün kontrolü — zaten listedeyse yeni satır açma, miktarı artır
    if (window.mukerrerKalemKontrol && mukerrerKalemKontrol(opt.value, miktar, { rowSelector:'#kalemContainer .card', recalc: hesaplaToplamlar })) {
        $('#urunArama').val(null).trigger('change');
        document.getElementById('eklemeMiktar').value = 1;
        return;
    }
    kalemEkle({ id:opt.value, kod:opt.dataset.kod, ad:opt.dataset.ad, birim:opt.dataset.birim, fiyat:opt.dataset.satis, kdv:opt.dataset.kdv, miktar:miktar });
    $('#urunArama').val(null).trigger('change');
    document.getElementById('eklemeMiktar').value = 1;
}

function kalemEkle(u) {
    kalemIndex++;
    document.getElementById('bosUyari').style.display = 'none';
    var html = `<div class="card mb-2" id="kalem_${kalemIndex}" style="border-left:3px solid #0d6efd;">
        <div class="card-body py-2">
            <input type="hidden" name="urun_id[]" value="${u.id}">
            <div class="row g-2 align-items-center">
                <div class="col-md-3">
                    <small class="text-muted">Ürün</small>
                    ${u.kod?'<span class="badge bg-primary me-1">'+u.kod+'</span>':''}
                    <input type="text" name="urun_ad[]" class="form-control form-control-sm" value="${u.ad}" ${u.id?'readonly':''} required>
                </div>
                <div class="col-md-1"><small class="text-muted">Miktar</small>
                    <input type="number" name="miktar[]" class="form-control form-control-sm hesapla" step="0.001" value="${u.miktar}" required></div>
                <div class="col-md-1"><small class="text-muted">Birim</small>
                    <select name="birim[]" class="form-select form-select-sm">
                    ${['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'].map(b=>'<option'+(b===u.birim?' selected':'')+'>'+b+'</option>').join('')}
                    </select></div>
                <div class="col-md-2"><small class="text-muted">Birim Fiyat</small>
                    <input type="number" name="birim_fiyat[]" class="form-control form-control-sm hesapla" step="0.01" value="${u.fiyat}" required></div>
                <div class="col-md-1"><small class="text-muted">KDV%</small>
                    <select name="kdv_orani[]" class="form-select form-select-sm hesapla">
                    ${[0,1,10,20].map(k=>'<option value="'+k+'"'+(k==u.kdv?' selected':'')+'>%'+k+'</option>').join('')}
                    </select></div>
                <div class="col-md-1"><small class="text-muted">İnd.%</small>
                    <input type="number" name="indirim_orani[]" class="form-control form-control-sm hesapla" step="0.01" value="0"></div>
                <div class="col-md-2"><small class="text-muted">Toplam</small>
                    <div class="form-control form-control-sm bg-light fw-bold text-end satir-toplam">0,00 ₺</div></div>
                <div class="col-md-1 text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="kalemSil(${kalemIndex})"><i class="fas fa-times"></i></button></div>
            </div>
        </div></div>`;
    document.getElementById('kalemContainer').insertAdjacentHTML('beforeend', html);
    bindEvents(); hesaplaToplamlar();
}

function kalemSil(i) { var el=document.getElementById('kalem_'+i); if(el){el.remove();hesaplaToplamlar();
    if(!document.querySelectorAll('#kalemContainer .card').length){document.getElementById('bosUyari').style.display='block';kalemIndex=0;}}}

function hesaplaToplamlar() {
    var at=0,tk=0,ti=0,ks=0;
    document.querySelectorAll('#kalemContainer .card').forEach(function(c){
        ks++;
        var m=parseFloat(c.querySelector('input[name="miktar[]"]').value)||0;
        var f=parseFloat(c.querySelector('input[name="birim_fiyat[]"]').value)||0;
        var k=parseFloat(c.querySelector('select[name="kdv_orani[]"]').value)||0;
        var io=parseFloat(c.querySelector('input[name="indirim_orani[]"]').value)||0;
        var s=m*f, ind=s*io/100, n=s-ind, kdv=n*k/100, t=n+kdv;
        at+=n; tk+=kdv; ti+=ind;
        c.querySelector('.satir-toplam').textContent=t.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    });
    document.getElementById('araToplam').textContent=at.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topKdv').textContent=tk.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topIndirim').textContent=ti.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('genelToplam').textContent=(at+tk).toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('kaydetBtn').disabled=(ks===0);
}

function bindEvents(){document.querySelectorAll('.hesapla').forEach(function(e){e.oninput=hesaplaToplamlar;e.onchange=hesaplaToplamlar;});}
</script>