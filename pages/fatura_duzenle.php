<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Fatura ID gerekli!</div>'; return; }

$stmt = $db->prepare("SELECT * FROM `faturalar` WHERE `id`=?");
$stmt->execute([$id]);
$fatura = $stmt->fetch();
if (!$fatura) { echo '<div class="alert alert-danger">Fatura bulunamadı!</div>'; return; }
if ($fatura['durum'] !== 'aktif') {
    echo '<div class="alert alert-warning">İptal edilmiş fatura düzenlenemez!</div>'; return;
}

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`satis_fiyat`,`alis_fiyat`,`kdv_orani`,`miktar`,`raf_kodu`,`aciklama`,`barkod` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

$gecerliTipler = ['satis','alis','iade_satis','iade_alis'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fatura_tipi = $_POST['fatura_tipi'] ?? $fatura['fatura_tipi'];
    if (!in_array($fatura_tipi, $gecerliTipler, true)) $fatura_tipi = 'satis';

    $cari_id   = safeInt($_POST['cari_id'] ?? 0);
    $tarih     = clean($_POST['tarih'] ?? date('Y-m-d'));
    $vade_tarih= !empty($_POST['vade_tarih']) ? clean($_POST['vade_tarih']) : null;
    $aciklama  = clean(trim($_POST['aciklama'] ?? ''));

    $urun_ids        = $_POST['urun_id']        ?? [];
    $urun_adlar      = $_POST['urun_ad']        ?? [];
    $miktarlar       = $_POST['miktar']         ?? [];
    $birimler        = $_POST['birim']          ?? [];
    $birim_fiyatlar  = $_POST['birim_fiyat']    ?? [];
    $kdv_oranlari    = $_POST['kdv_orani']      ?? [];
    $indirim_oranlari= $_POST['indirim_orani']  ?? [];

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
    } else {
        try {
            $db->beginTransaction();

            // 1) Eski etkileri GERİ AL
            $eskiTip = $fatura['fatura_tipi'];
            // Cari geri al
            if (in_array($eskiTip, ['satis','iade_alis'], true)) {
                $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` - ? WHERE `id`=?")
                   ->execute([$fatura['genel_toplam'], $fatura['cari_id']]);
            } else {
                $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? WHERE `id`=?")
                   ->execute([$fatura['genel_toplam'], $fatura['cari_id']]);
            }
            // Stok geri al
            $maliyetEtkilenen = []; // düzenleme sonrası ağırlıklı ortalama maliyeti tazelenecek ürünler
            $eskiKalemler = $db->prepare("SELECT * FROM `fatura_kalemler` WHERE `fatura_id`=?");
            $eskiKalemler->execute([$id]);
            foreach ($eskiKalemler->fetchAll() as $k) {
                if ($k['stok_id']) {
                    $maliyetEtkilenen[] = (int)$k['stok_id'];
                    if (in_array($eskiTip, ['satis','iade_alis'], true)) {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")
                           ->execute([$k['miktar'], $k['stok_id']]);
                    } else {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")
                           ->execute([$k['miktar'], $k['stok_id']]);
                    }
                }
            }
            // Eski kalem/hareket sil
            $db->prepare("DELETE FROM `fatura_kalemler` WHERE `fatura_id`=?")->execute([$id]);
            $db->prepare("DELETE FROM `hareketler` WHERE `fatura_id`=?")->execute([$id]);
            $db->prepare("DELETE FROM `stok_hareketler` WHERE `fatura_id`=?")->execute([$id]);

            // 2) Yeni hali kaydet
            $ara_toplam = 0; $kdv_toplam = 0; $indirim_toplam = 0;
            $fatura_no = $fatura['fatura_no']; // numara korunur

            for ($i = 0; $i < count($urun_adlar); $i++) {
                $uAd = trim($urun_adlar[$i]);
                if (!$uAd) continue;
                $uId = !empty($urun_ids[$i]) ? safeInt($urun_ids[$i]) : null;
                $uMiktar = safeFloat($miktarlar[$i] ?? 0);
                if ($uMiktar <= 0) continue;
                $uBirim  = clean($birimler[$i] ?? 'Adet');
                $uFiyat  = safeFloat($birim_fiyatlar[$i] ?? 0);
                $uKdv    = safeFloat($kdv_oranlari[$i] ?? 0);
                $uIndOran= safeFloat($indirim_oranlari[$i] ?? 0);

                $satir_toplam = $uMiktar * $uFiyat;
                $indirim_tutar = $satir_toplam * $uIndOran / 100;
                $net_tutar = $satir_toplam - $indirim_tutar;
                $kdv_tutar = $net_tutar * $uKdv / 100;
                $kalem_toplam = $net_tutar + $kdv_tutar;

                $ara_toplam += $net_tutar;
                $kdv_toplam += $kdv_tutar;
                $indirim_toplam += $indirim_tutar;

                $db->prepare("INSERT INTO `fatura_kalemler` (`fatura_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$id, $uId, clean($uAd), $uMiktar, $uBirim, $uFiyat, $uKdv, $kdv_tutar, $uIndOran, $indirim_tutar, $kalem_toplam]);

                if ($uId) {
                    $maliyetEtkilenen[] = $uId;
                    if (in_array($fatura_tipi, ['satis','iade_alis'], true)) {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                        $hTip = 'cikis';
                        $hBirimFiyat = $uFiyat;
                    } else {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                        $hTip = 'giris';
                        $hBirimFiyat = $uMiktar > 0 ? round($net_tutar / $uMiktar, 2) : $uFiyat;
                    }
                    $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`fatura_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
                        ->execute([$uId, $id, $hTip, $uMiktar, $hBirimFiyat, $tarih, 'Fatura: '.$fatura_no.' (düzenleme)', $_SESSION['user_id']]);
                }
            }

            // Etkilenen ürünlerin ağırlıklı ortalama maliyetini geçmişten yeniden hesapla
            if ($maliyetEtkilenen) {
                stokMaliyetYenidenHesaplaCoklu($db, $maliyetEtkilenen);
            }

            $genel_toplam = $ara_toplam + $kdv_toplam;

            $db->prepare("UPDATE `faturalar` SET `fatura_tipi`=?,`cari_id`=?,`tarih`=?,`vade_tarih`=?,`ara_toplam`=?,`kdv_toplam`=?,`indirim_toplam`=?,`genel_toplam`=?,`aciklama`=? WHERE `id`=?")
                ->execute([$fatura_tipi, $cari_id, $tarih, $vade_tarih, $ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam, $aciklama, $id]);

            if ($fatura_tipi === 'satis')      { $borc=$genel_toplam; $alacak=0; $blTipi='Satış Faturası'; }
            elseif ($fatura_tipi === 'alis')   { $borc=0; $alacak=$genel_toplam; $blTipi='Alış Faturası'; }
            elseif ($fatura_tipi === 'iade_satis') { $borc=0; $alacak=$genel_toplam; $blTipi='Satış İade Faturası'; }
            else { $borc=$genel_toplam; $alacak=0; $blTipi='Alış İade Faturası'; }

            $db->prepare("INSERT INTO `hareketler` (`cari_id`,`fatura_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$cari_id, $id, $tarih, $fatura_no, $blTipi, $aciklama ?: $blTipi, $borc, $alacak, $_SESSION['user_id']]);

            $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? - ? WHERE `id`=?")
               ->execute([$borc, $alacak, $cari_id]);

            $db->commit();
            logActivity('fatura_duzenle', "Fatura: $fatura_no");
            $mesaj = "Fatura <strong>" . htmlspecialchars($fatura_no) . "</strong> güncellendi! <a href='" . url('fatura_goruntule', ['id' => $id]) . "' class='alert-link'>Görüntüle →</a>";
            setFlash('success', $mesaj);
            redirectTo('fatura_duzenle', ['id' => $id]);

            // güncel veriyi tekrar yükle
            $stmt = $db->prepare("SELECT * FROM `faturalar` WHERE `id`=?");
            $stmt->execute([$id]);
            $fatura = $stmt->fetch();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}

// Kalemleri çek (form için)
$kalemler = $db->prepare("SELECT * FROM `fatura_kalemler` WHERE `fatura_id`=? ORDER BY `id`");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="alert alert-warning">
    <i class="fas fa-edit"></i> <strong>Düzenleme modu</strong> — Fatura No: <strong><?= htmlspecialchars($fatura['fatura_no']) ?></strong>
    (kayıt sonrası: stok ve cari bakiye yeniden hesaplanır, fatura numarası korunur)
</div>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<style>
    .select2-container { width: 100% !important; }
    .select2-container .select2-selection--single { height: 32px; font-size: 13px; }
    .kalem-card { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 8px; padding: 12px; margin-bottom: 10px; position: relative; }
    .kalem-no { position: absolute; top: -8px; left: 10px; background: #ffc107; color: #000; border-radius: 50%; width: 22px; height: 22px; text-align: center; font-size: 11px; line-height: 22px; }
    .kalem-sil-btn { position: absolute; top: 5px; right: 5px; }
    .ozet-kutu { background: linear-gradient(135deg, #b88a00, #d4a017); color: white; border-radius: 12px; padding: 20px; }
</style>

<div class="card">
    <div class="card-body">
        <form method="POST" id="faturaForm">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Fatura Tipi *</label>
                    <select name="fatura_tipi" id="faturaTipi" class="form-select" required onchange="faturaTipiDegisti()">
                        <?php foreach (['satis'=>'📤 Satış','alis'=>'📥 Alış','iade_satis'=>'↩️ Satış İade','iade_alis'=>'↪️ Alış İade'] as $tk=>$tv): ?>
                            <option value="<?= $tk ?>" <?= $fatura['fatura_tipi']===$tk?'selected':'' ?>><?= $tv ?> Faturası</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $fatura['cari_id']==$c['id']?'selected':'' ?>><?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= htmlspecialchars($fatura['tarih']) ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Vade Tarihi</label>
                    <input type="date" name="vade_tarih" class="form-control" value="<?= htmlspecialchars($fatura['vade_tarih'] ?? '') ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <input type="text" name="aciklama" class="form-control" value="<?= htmlspecialchars($fatura['aciklama'] ?? '') ?>" maxlength="500">
            </div>

            <hr>

            <div class="card bg-light mb-3">
                <div class="card-body">
                    <h6 class="mb-3"><i class="fas fa-search"></i> Ürün Ara ve Ekle</h6>
                    <div class="row">
                        <div class="col-md-8">
                            <select id="urunArama" class="form-select">
                                <option value="">Ürün adı, kodu, raf kodu ile arayın...</option>
                                <?php foreach ($urunListesi as $u): ?>
                                    <option value="<?= $u['id'] ?>"
                                        data-kod="<?= htmlspecialchars($u['kod']) ?>"
                                        data-ad="<?= htmlspecialchars($u['ad']) ?>"
                                        data-birim="<?= htmlspecialchars($u['birim']) ?>"
                                        data-satis="<?= $u['satis_fiyat'] ?>"
                                        data-alis="<?= $u['alis_fiyat'] ?>"
                                        data-kdv="<?= $u['kdv_orani'] ?>"
                                        data-raf="<?= htmlspecialchars($u['raf_kodu'] ?? '') ?>"
                                        data-aciklama="<?= htmlspecialchars($u['aciklama'] ?? '') ?>"
                                        data-barkod="<?= htmlspecialchars($u['barkod'] ?? '') ?>"
                                        data-stok="<?= $u['miktar'] ?>">
                                        <?= htmlspecialchars($u['kod']) ?> <?= $u['raf_kodu'] ? '['.htmlspecialchars($u['raf_kodu']).']' : '' ?> - <?= htmlspecialchars($u['ad']) ?> | Stok: <?= $u['miktar'] ?>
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
                    <div class="mt-2">
                        <?php if (faturaManuelKalemAktifMi()): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="manuelKalemEkle()"><i class="fas fa-pen"></i> Manuel Kalem</button>
                        <?php else: ?>
                        <small class="text-muted"><i class="fas fa-lock"></i> Stoksuz manuel kalem girişi kapalı (Yönetim &gt; Firma Ayarları). Mevcut manuel kalemler korunur.</small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <h5 class="mb-3"><i class="fas fa-list"></i> Fatura Kalemleri <span class="badge bg-warning text-dark" id="kalemSayisi">0</span></h5>

            <div id="kalemContainer">
                <div class="text-center text-muted py-4" id="bosUyari" style="display:none">
                    <i class="fas fa-inbox fa-3x mb-2"></i>
                    <p>Henüz ürün eklenmedi.</p>
                </div>
            </div>

            <hr>

            <div class="row justify-content-end">
                <div class="col-md-5">
                    <div class="ozet-kutu">
                        <table class="table table-sm table-borderless text-white mb-0">
                            <tr><td>Ara Toplam:</td><td class="text-end" id="araToplam">0,00 ₺</td></tr>
                            <tr><td>İndirim:</td><td class="text-end" id="topIndirim">0,00 ₺</td></tr>
                            <tr><td>KDV:</td><td class="text-end" id="topKdv">0,00 ₺</td></tr>
                            <tr><td colspan="2"><hr style="border-color:rgba(255,255,255,0.3)"></td></tr>
                            <tr><td><strong style="font-size:18px">GENEL TOPLAM:</strong></td><td class="text-end"><strong style="font-size:22px" id="genelToplam">0,00 ₺</strong></td></tr>
                        </table>
                    </div>
                </div>
            </div>

            <div class="mt-4">
                <button type="submit" class="btn btn-warning btn-lg" id="kaydetBtn">
                    <i class="fas fa-save"></i> Değişiklikleri Kaydet
                </button>
                <a href="<?= url('fatura_goruntule', ['id' => $id]) ?>" class="btn btn-info btn-lg"><i class="fas fa-eye"></i> Görüntüle</a>
                <a href="<?= url('faturalar') ?>" class="btn btn-secondary btn-lg">Vazgeç</a>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
let kalemIndex = 0;

// Mevcut kalemleri yükle
const mevcutKalemler = <?= json_encode(array_map(function($k){
    return [
        'id'=>$k['stok_id'] ?? '',
        'kod'=>'',
        'ad'=>$k['urun_ad'],
        'birim'=>$k['birim'],
        'fiyat'=>$k['birim_fiyat'],
        'kdv'=>$k['kdv_orani'],
        'stok'=>'-',
        'miktar'=>$k['miktar'],
        'indirim'=>$k['indirim_orani'],
    ];
}, $kalemler)) ?>;

$(document).ready(function() {
    $('#urunArama').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Ürün ara... (birden fazla kelime, sırasız — örn: \'r9 balata\' veya \'balata ön\')',
        allowClear: true,
        matcher: urunMatcher,
        templateResult: formatUrun,
        templateSelection: formatUrunSecim
    });
    $('#cariSelect').select2({ theme:'bootstrap-5', placeholder:'🔍 Cari ara...', allowClear:true });

    $('#urunArama').on('select2:select', function() { $('#eklemeMiktar').focus().select(); });
    $('#eklemeMiktar').on('keypress', function(e) {
        if (e.which === 13) { e.preventDefault(); stokUrunEkle(); }
    });

    // Mevcut kalemleri yükle (ürün adıyla eşle ki kod gözüksün)
    mevcutKalemler.forEach(function(k) {
        if (k.id) {
            var opt = document.querySelector('#urunArama option[value="' + k.id + '"]');
            if (opt) { k.kod = opt.dataset.kod || ''; k.birim = k.birim || opt.dataset.birim; }
        }
        kalemEkle(k);
    });
});

// Türkçe karakterleri sadeleştirip küçük harfe çevirir (ö/ü/ş/ç/ğ/ı farkı olmadan arama için)
function turkceNormalize(s) {
    return (s || '').toString().toLocaleLowerCase('tr')
        .replace(/ı/g, 'i').replace(/ğ/g, 'g').replace(/ü/g, 'u')
        .replace(/ş/g, 's').replace(/ö/g, 'o').replace(/ç/g, 'c');
}
// Çok kelimeli, sırasız, esnek ürün arama: her kelime (token) haystack'in HERHANGİ bir
// yerinde geçiyorsa eşleşir — "ön balata", "balata ön" ve "bala on" hepsi aynı sonucu bulur.
function urunMatcher(params, data) {
    if ($.trim(params.term) === '') return data;
    if (typeof data.text === 'undefined') return null;
    var el = $(data.element);
    var hay = turkceNormalize([el.data('kod'), el.data('ad'), el.data('raf'), el.data('aciklama'), el.data('barkod')].join(' '));
    var tokenlar = turkceNormalize(params.term).split(/\s+/).filter(Boolean);
    var hepsiEslesti = tokenlar.every(function(tok) { return hay.indexOf(tok) > -1; });
    return hepsiEslesti ? data : null;
}

function formatUrun(urun) {
    if (!urun.id) return urun.text;
    var $el = $(urun.element);
    var raf = $el.data('raf') || '';
    var aciklama = $el.data('aciklama') || '';
    return $('<div><div><strong>' + $el.data('kod') + '</strong>' + (raf?' <span class="badge bg-dark">Raf: '+raf+'</span>':'') + ' - ' + $el.data('ad') + ' <span class="badge bg-success ms-1">Stok: ' + $el.data('stok') + '</span></div>' + (aciklama?'<small class="text-muted">'+aciklama+'</small>':'') + '</div>');
}
function formatUrunSecim(urun) {
    if (!urun.id) return urun.text;
    var $el = $(urun.element);
    return $el.data('kod') + ' - ' + $el.data('ad');
}

function stokUrunEkle() {
    var sel = document.getElementById('urunArama');
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) { alert('Ürün seçin!'); return; }
    var miktar = parseFloat(document.getElementById('eklemeMiktar').value) || 1;
    var tip = document.getElementById('faturaTipi').value;
    var fiyat = (tip === 'alis' || tip === 'iade_alis') ? opt.dataset.alis : opt.dataset.satis;
    // Mükerrer ürün kontrolü — zaten listedeyse yeni satır açma, miktarı artır
    if (window.mukerrerKalemKontrol && mukerrerKalemKontrol(opt.value, miktar, { recalc: hesaplaToplamlar })) {
        $('#urunArama').val(null).trigger('change');
        document.getElementById('eklemeMiktar').value = 1;
        $('#urunArama').select2('open');
        return;
    }
    kalemEkle({ id:opt.value, kod:opt.dataset.kod, ad:opt.dataset.ad, birim:opt.dataset.birim, fiyat:fiyat, kdv:opt.dataset.kdv, stok:opt.dataset.stok, miktar:miktar });
    $('#urunArama').val(null).trigger('change');
    document.getElementById('eklemeMiktar').value = 1;
    $('#urunArama').select2('open');
}
function manuelKalemEkle() {
    kalemEkle({ id:'', kod:'', ad:'', birim:'Adet', fiyat:0, kdv:0, stok:'-', miktar:1 });
}

function kalemEkle(urun) {
    kalemIndex++;
    var bos = document.getElementById('bosUyari'); if (bos) bos.style.display = 'none';
    var indir = urun.indirim || 0;
    var html = `
    <div class="kalem-card" id="kalem_${kalemIndex}">
        <span class="kalem-no">${kalemIndex}</span>
        <button type="button" class="btn btn-sm btn-outline-danger kalem-sil-btn" onclick="kalemSil(${kalemIndex})"><i class="fas fa-times"></i> Sil</button>
        <input type="hidden" name="urun_id[]" value="${urun.id||''}">
        <div class="row g-2">
            <div class="col-md-4">
                <label class="form-label small text-muted mb-0">Ürün Adı</label>
                <div class="input-group input-group-sm">
                    ${urun.kod ? '<span class="input-group-text bg-primary text-white">' + urun.kod + '</span>' : ''}
                    <input type="text" name="urun_ad[]" class="form-control" value="${(urun.ad||'').toLocaleUpperCase('tr-TR').replace(/"/g,'&quot;')}" ${urun.id ? 'readonly' : ''} required>
                </div>
                ${urun.stok !== '-' ? '<small class="text-muted">Stok: <strong>' + urun.stok + '</strong></small>' : ''}
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Miktar</label>
                <input type="number" name="miktar[]" class="form-control form-control-sm hesapla" step="0.001" min="0.001" value="${urun.miktar}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Birim</label>
                <select name="birim[]" class="form-select form-select-sm">
                    ${['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'].map(b => '<option' + (b===urun.birim?' selected':'') + '>' + b + '</option>').join('')}
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-0">Birim Fiyat</label>
                <input type="number" name="birim_fiyat[]" class="form-control form-control-sm hesapla" step="0.01" min="0" value="${urun.fiyat}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">KDV %</label>
                <select name="kdv_orani[]" class="form-select form-select-sm hesapla">
                    ${[0,1,10,20].map(k => '<option value="' + k + '"' + (k==urun.kdv?' selected':'') + '>%' + k + '</option>').join('')}
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">İnd. %</label>
                <input type="number" name="indirim_orani[]" class="form-control form-control-sm hesapla" step="0.01" min="0" max="100" value="${indir}">
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-0">Satır Toplam</label>
                <div class="form-control form-control-sm bg-white fw-bold text-end satir-toplam">0,00 ₺</div>
            </div>
        </div>
    </div>`;
    document.getElementById('kalemContainer').insertAdjacentHTML('beforeend', html);
    bindEvents();
    hesaplaToplamlar();
}

function kalemSil(index) {
    var el = document.getElementById('kalem_' + index);
    if (el) { el.remove(); hesaplaToplamlar();
        document.querySelectorAll('.kalem-card').forEach(function(k,i){ k.querySelector('.kalem-no').textContent = i+1; });
    }
}

function faturaTipiDegisti() {
    // İste-bağlı: tip değişimi fiyatları güncellemesin (kullanıcı manuel ayarlamış olabilir)
    hesaplaToplamlar();
}

function hesaplaToplamlar() {
    var araToplam=0, topKdv=0, topIndirim=0, kalemSayisi=0;
    document.querySelectorAll('.kalem-card').forEach(function(card) {
        kalemSayisi++;
        var miktar = parseFloat(card.querySelector('input[name="miktar[]"]').value) || 0;
        var fiyat  = parseFloat(card.querySelector('input[name="birim_fiyat[]"]').value) || 0;
        var kdvOran= parseFloat(card.querySelector('select[name="kdv_orani[]"]').value) || 0;
        var indOran= parseFloat(card.querySelector('input[name="indirim_orani[]"]').value) || 0;
        var st = miktar*fiyat; var ind=st*indOran/100; var net=st-ind; var kdv=net*kdvOran/100; var top=net+kdv;
        araToplam+=net; topKdv+=kdv; topIndirim+=ind;
        card.querySelector('.satir-toplam').textContent = top.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    });
    document.getElementById('araToplam').textContent  = araToplam.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topKdv').textContent     = topKdv.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topIndirim').textContent = topIndirim.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('genelToplam').textContent= (araToplam+topKdv).toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('kalemSayisi').textContent= kalemSayisi;
    document.getElementById('kaydetBtn').disabled = (kalemSayisi===0);
}

function birimFiyatSelectAll() {
    this.select();
}

function urunAdUppercase() {
    var start = this.selectionStart, end = this.selectionEnd;
    this.value = this.value.toLocaleUpperCase('tr-TR');
    if (start !== null && end !== null) {
        this.setSelectionRange(start, end);
    }
}

function bindEvents() {
    document.querySelectorAll('.hesapla').forEach(function(el) {
        el.removeEventListener('input', hesaplaToplamlar);
        el.addEventListener('input', hesaplaToplamlar);
        el.removeEventListener('change', hesaplaToplamlar);
        el.addEventListener('change', hesaplaToplamlar);
    });
    document.querySelectorAll('input[name="birim_fiyat[]"]').forEach(function(el) {
        el.removeEventListener('focus', birimFiyatSelectAll);
        el.addEventListener('focus', birimFiyatSelectAll);
    });
    document.querySelectorAll('input[name="urun_ad[]"]:not([readonly])').forEach(function(el) {
        el.removeEventListener('input', urunAdUppercase);
        el.addEventListener('input', urunAdUppercase);
    });
}
</script>
