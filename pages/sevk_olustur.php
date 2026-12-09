<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();
$mesaj = '';
$hata = '';

// SATIŞ FİŞİNDEN VERİ ÇEK (GET parametre)
$satisFisId = safeInt($_GET['satis_fis_id'] ?? 0);
$onDoluCari = null;
$onDoluKalemler = [];
$onDoluAlici = ['ad' => '', 'tel' => '', 'adres' => ''];
$onDoluNot = '';
if ($satisFisId > 0) {
    try {
        // Fişi çek
        $fs = $db->prepare("
            SELECT sf.*, c.kod AS c_kod, c.ad AS c_ad, c.telefon AS c_tel, c.adres AS c_adres, c.sehir AS c_sehir
            FROM satis_fisleri sf
            JOIN cariler c ON sf.cari_id = c.id
            WHERE sf.id = ? AND sf.durum = 'aktif'
        ");
        $fs->execute([$satisFisId]);
        $satisFisi = $fs->fetch();

        if ($satisFisi) {
            $onDoluCari = [
                'id' => $satisFisi['cari_id'],
                'kod' => $satisFisi['c_kod'],
                'ad' => $satisFisi['c_ad'],
            ];
            $onDoluAlici = [
                'ad' => $satisFisi['c_ad'],
                'tel' => $satisFisi['c_tel'] ?? '',
                'adres' => trim(($satisFisi['c_adres'] ?? '') . ' ' . ($satisFisi['c_sehir'] ?? '')),
            ];
            $onDoluNot = "Satış Fişi: " . $satisFisi['fis_no']
                       . (!empty($satisFisi['plaka']) ? " · Plaka: " . $satisFisi['plaka'] : '')
                       . (!empty($satisFisi['marka']) ? " · Marka: " . $satisFisi['marka'] : '');

            // Kalemleri çek
            $kk = $db->prepare("
                SELECT k.*, s.kod AS stok_kod, s.birim AS stok_birim
                FROM satis_fis_kalemler k
                LEFT JOIN stok s ON k.stok_id = s.id
                WHERE k.fis_id = ?
                ORDER BY k.id ASC
            ");
            $kk->execute([$satisFisId]);
            $onDoluKalemler = $kk->fetchAll();
        }
    } catch (Exception $e) {
        // Sessiz — form boş açılacak
    }
}

$cariListesi = $db->query("SELECT `id`,`kod`,`ad`,`telefon`,`adres`,`sehir` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`miktar` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$faturaListesi = $db->query("SELECT f.id, f.fatura_no, f.genel_toplam, c.ad as cari_ad FROM `faturalar` f JOIN `cariler` c ON f.cari_id=c.id WHERE f.fatura_tipi='satis' AND f.durum='aktif' ORDER BY f.created_at DESC LIMIT 50")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF kontrolü sadece POST'ta
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!verifyCSRFToken($csrfToken)) {
        $hata = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
    } else {
        $cari_id = safeInt($_POST['cari_id'] ?? 0);
        $fatura_id = safeInt($_POST['fatura_id'] ?? 0) ?: null;
        $alici_ad = clean(trim($_POST['alici_ad'] ?? ''));
        $alici_adres = clean(trim($_POST['alici_adres'] ?? ''));
        $alici_tel = clean(trim($_POST['alici_tel'] ?? ''));
        $duzenleme_tarih = clean($_POST['duzenleme_tarih'] ?? date('Y-m-d'));
        $sevk_tarih = clean($_POST['sevk_tarih'] ?? '') ?: null;
        $kargo_firma = clean(trim($_POST['kargo_firma'] ?? ''));
        $takip_no = clean(trim($_POST['takip_no'] ?? ''));
        $paket_sayisi = safeInt($_POST['paket_sayisi'] ?? 1);
        $toplam_agirlik = safeFloat($_POST['toplam_agirlik'] ?? 0);
        $notlar = clean(trim($_POST['notlar'] ?? ''));
        $teslim_eden = clean(trim($_POST['teslim_eden'] ?? ''));

        $urun_ids = $_POST['urun_id'] ?? [];
        $urun_adlar = $_POST['urun_ad'] ?? [];
        $miktarlar = $_POST['miktar'] ?? [];
        $birimler = $_POST['birim'] ?? [];

        // Mükerrer ürün koruması — aynı stok kartı birden fazla satırda geldiyse tek kaleme birleştir
        $_mk = mergeMukerrerKalemler([
            'urun_id' => $urun_ids, 'urun_ad' => $urun_adlar,
            'miktar' => $miktarlar, 'birim' => $birimler,
        ]);
        $urun_ids = $_mk['urun_id']; $urun_adlar = $_mk['urun_ad'];
        $miktarlar = $_mk['miktar']; $birimler = $_mk['birim'];

        // Boş kalemleri filtrele
        $gecerliKalem = 0;
        for ($i = 0; $i < count($urun_adlar); $i++) {
            if (trim($urun_adlar[$i]) !== '') $gecerliKalem++;
        }

        if (!$cari_id) {
            $hata = 'Cari seçimi zorunludur!';
        } elseif ($gecerliKalem == 0) {
            $hata = 'En az bir ürün ekleyin!';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $duzenleme_tarih)) {
            $hata = 'Geçerli bir tarih girin!';
        } else {
            try {
                $db->beginTransaction();
                $sevk_no = generateSevkNo($db);

                $stmt = $db->prepare("INSERT INTO `sevkler` (`sevk_no`,`fatura_id`,`cari_id`,`alici_ad`,`alici_adres`,`alici_tel`,`duzenleme_tarih`,`sevk_tarih`,`kargo_firma`,`takip_no`,`paket_sayisi`,`toplam_agirlik`,`notlar`,`teslim_eden`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$sevk_no, $fatura_id, $cari_id, $alici_ad, $alici_adres, $alici_tel, $duzenleme_tarih, $sevk_tarih, $kargo_firma, $takip_no, $paket_sayisi, $toplam_agirlik, $notlar, $teslim_eden, $_SESSION['user_id']]);
                $sevk_id = $db->lastInsertId();

                for ($i = 0; $i < count($urun_adlar); $i++) {
                    $uAd = clean(trim($urun_adlar[$i]));
                    if (!$uAd) continue;
                    $uId = safeInt($urun_ids[$i]) ?: null;
                    $uMiktar = safeFloat($miktarlar[$i]);
                    $uBirim = clean($birimler[$i]);

                    if ($uMiktar <= 0) continue;

                    $db->prepare("INSERT INTO `sevk_kalemler` (`sevk_id`,`stok_id`,`urun_ad`,`miktar`,`birim`) VALUES (?,?,?,?,?)")
                        ->execute([$sevk_id, $uId, $uAd, $uMiktar, $uBirim]);
                }

                $db->commit();
                logActivity('sevk_olustur', "Sevk fişi oluşturuldu: $sevk_no");
                $mesaj = "Sevk fişi <strong>$sevk_no</strong> oluşturuldu! <a href='" . url('sevk_goruntule', ['id' => $sevk_id]) . "' class='alert-link'>Görüntüle / Yazdır →</a>";
                setFlash('success', $mesaj);
                redirectTo('sevk_olustur');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Hata: ' . htmlspecialchars($e->getMessage());
            }
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<div class="card">
    <div class="card-body">
        <form method="POST" id="sevkForm">
            <?= csrfField() ?>
            
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required onchange="cariBilgiDoldur(this)">
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>" 
                                <?= ($onDoluCari && $onDoluCari['id'] == $c['id']) ? 'selected' : '' ?>
                                data-ad="<?= htmlspecialchars($c['ad']) ?>" 
                                data-tel="<?= htmlspecialchars($c['telefon'] ?? '') ?>" 
                                data-adres="<?= htmlspecialchars(($c['adres'] ?? '') . ' / ' . ($c['sehir'] ?? '')) ?>">
                                <?= htmlspecialchars($c['kod'] . ' - ' . $c['ad']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($onDoluCari): ?>
                        <small class="text-success"><i class="fas fa-check-circle"></i> Satış fişinden otomatik seçildi</small>
                    <?php endif; ?>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Bağlı Fatura (İsteğe Bağlı)</label>
                    <select name="fatura_id" class="form-select">
                        <option value="">Fatura seçilmedi</option>
                        <?php foreach ($faturaListesi as $f): ?>
                            <option value="<?= $f['id'] ?>"><?= htmlspecialchars($f['fatura_no']) ?> - <?= htmlspecialchars($f['cari_ad']) ?> (<?= formatMoney($f['genel_toplam']) ?>₺)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 mb-3">
                    <label class="form-label fw-bold">Düzenleme Tarihi</label>
                    <input type="date" name="duzenleme_tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-2 mb-3">
                    <label class="form-label">Sevk Tarihi</label>
                    <input type="date" name="sevk_tarih" class="form-control" value="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <!-- Alıcı Bilgileri -->
            <div class="card bg-light mb-3">
                <div class="card-header bg-light">
                    <h6 class="mb-0"><i class="fas fa-map-marker-alt"></i> Alıcı Bilgileri</h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4 mb-2">
                            <label class="form-label">Alıcı Adı</label>
                            <input type="text" name="alici_ad" id="aliciAd" class="form-control" maxlength="200" value="<?= htmlspecialchars($onDoluAlici['ad']) ?>">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">Telefon</label>
                            <input type="text" name="alici_tel" id="aliciTel" class="form-control" maxlength="50" value="<?= htmlspecialchars($onDoluAlici['tel']) ?>">
                        </div>
                        <div class="col-md-6 mb-2">
                            <label class="form-label">Adres</label>
                            <input type="text" name="alici_adres" id="aliciAdres" class="form-control" maxlength="500" value="<?= htmlspecialchars($onDoluAlici['adres']) ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Kargo Bilgileri -->
            <div class="card bg-light mb-3">
                <div class="card-header bg-light">
                    <h6 class="mb-0"><i class="fas fa-truck"></i> Kargo Bilgileri</h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3 mb-2">
                            <label class="form-label">Kargo Firması</label>
                            <select name="kargo_firma" class="form-select">
                                <option value="">Seçin</option>
                                <option>Yurtiçi Kargo</option>
                                <option>Aras Kargo</option>
                                <option>MNG Kargo</option>
                                <option>PTT Kargo</option>
                                <option>Sürat Kargo</option>
                                <option>UPS</option>
                                <option>DHL</option>
                                <option>Elden Teslim</option>
                                <option>Diğer</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-2">
                            <label class="form-label">Takip No</label>
                            <input type="text" name="takip_no" class="form-control" maxlength="100">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">Paket Sayısı</label>
                            <input type="number" name="paket_sayisi" class="form-control" value="1" min="1">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">Ağırlık (kg)</label>
                            <input type="number" name="toplam_agirlik" class="form-control" step="0.01" min="0" value="0">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">Teslim Eden</label>
                            <input type="text" name="teslim_eden" class="form-control" value="<?= htmlspecialchars($_SESSION['full_name']) ?>" maxlength="100">
                        </div>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label">Notlar</label>
                <textarea name="notlar" class="form-control" rows="2" placeholder="Kargolarınızı Teslim Alırken Kontrol ediniz..." maxlength="500"></textarea>
            </div>

            <hr>
            <h5><i class="fas fa-list"></i> Sevk Kalemleri <span class="badge bg-primary" id="kalemSayisi">0</span></h5>

            <!-- Ürün Arama -->
            <div class="card bg-light mb-3">
                <div class="card-body">
                    <h6><i class="fas fa-search"></i> Ürün Ara ve Ekle</h6>
                    <div class="row">
                        <div class="col-md-8">
                            <select id="urunArama" class="form-select">
                                <option value="">Ürün adı veya kodu ile arayın...</option>
                                <?php foreach ($urunListesi as $u): ?>
                                    <option value="<?= $u['id'] ?>" 
                                        data-kod="<?= htmlspecialchars($u['kod']) ?>" 
                                        data-ad="<?= htmlspecialchars($u['ad']) ?>" 
                                        data-birim="<?= $u['birim'] ?>" 
                                        data-stok="<?= $u['miktar'] ?>">
                                        <?= htmlspecialchars($u['kod'] . ' - ' . $u['ad'] . ' | Stok: ' . $u['miktar'] . ' ' . $u['birim']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <input type="number" id="eklemeMiktar" class="form-control" value="1" min="0.001" step="0.001" placeholder="Miktar">
                        </div>
                        <div class="col-md-2">
                            <button type="button" class="btn btn-success w-100" onclick="stokUrunEkle()">
                                <i class="fas fa-plus"></i> Ekle
                            </button>
                        </div>
                    </div>
                    <div class="mt-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="manuelKalemEkle()">
                            <i class="fas fa-pen"></i> Manuel Kalem Ekle
                        </button>
                    </div>
                </div>
            </div>

            <!-- Kalemler -->
            <div id="kalemContainer">
                <div class="text-center text-muted py-3" id="bosUyari">
                    <i class="fas fa-inbox fa-2x mb-2"></i>
                    <p>Sevk edilecek ürünleri ekleyin</p>
                </div>
            </div>

            <hr>
            <button type="submit" class="btn btn-success btn-lg" id="kaydetBtn" disabled>
                <i class="fas fa-save"></i> Sevk Fişini Kaydet
            </button>
            <a href="<?= url('sevkler') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
let kalemIndex = 0;

$(document).ready(function() {
    $('#urunArama').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Ürün adı veya kodu ile arayın...',
        allowClear: true,
        language: {
            noResults: function() { return "Ürün bulunamadı"; }
        }
    });

    $('#cariSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara...',
        allowClear: true
    });

    $('#eklemeMiktar').on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            stokUrunEkle();
        }
    });

    // SATIŞ FİŞİNDEN GELEN KALEMLERİ OTOMATİK EKLE
    <?php if (!empty($onDoluKalemler)): ?>
    var onDoluKalemler = <?= json_encode(array_map(function($k) {
        return [
            'id' => $k['stok_id'] ?? '',
            'kod' => $k['stok_kod'] ?? '',
            'ad' => $k['urun_ad'] ?? '',
            'birim' => $k['birim'] ?? 'Adet',
            'miktar' => (float)($k['miktar'] ?? 1),
            'stok' => '-',
        ];
    }, $onDoluKalemler), JSON_UNESCAPED_UNICODE) ?>;
    onDoluKalemler.forEach(function(k) { kalemEkle(k); });
    // Not alanına satış fişi bilgisi
    var notlarEl = document.querySelector('textarea[name="notlar"]');
    if (notlarEl && !notlarEl.value) {
        notlarEl.value = <?= json_encode($onDoluNot) ?>;
    }
    <?php endif; ?>
});

function cariBilgiDoldur(sel) {
    var opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) {
        document.getElementById('aliciAd').value = opt.dataset.ad || '';
        document.getElementById('aliciTel').value = opt.dataset.tel || '';
        document.getElementById('aliciAdres').value = opt.dataset.adres || '';
    }
}

// Select2 change event ile de çalışsın
$(document).on('change', '#cariSelect', function() {
    cariBilgiDoldur(this);
});

function stokUrunEkle() {
    var sel = document.getElementById('urunArama');
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) {
        alert('Lütfen bir ürün seçin!');
        return;
    }
    var miktar = parseFloat(document.getElementById('eklemeMiktar').value) || 1;
    // Mükerrer ürün kontrolü — zaten listedeyse yeni satır açma, miktarı artır
    if (window.mukerrerKalemKontrol && mukerrerKalemKontrol(opt.value, miktar, { rowSelector:'#kalemContainer .card', recalc: guncelleKalemSayisi })) {
        $('#urunArama').val(null).trigger('change');
        document.getElementById('eklemeMiktar').value = 1;
        $('#urunArama').select2('open');
        return;
    }
    kalemEkle({
        id: opt.value,
        kod: opt.dataset.kod,
        ad: opt.dataset.ad,
        birim: opt.dataset.birim,
        stok: opt.dataset.stok,
        miktar: miktar
    });
    $('#urunArama').val(null).trigger('change');
    document.getElementById('eklemeMiktar').value = 1;
    $('#urunArama').select2('open');
}

function manuelKalemEkle() {
    kalemEkle({
        id: '',
        kod: '',
        ad: '',
        birim: 'Adet',
        stok: '-',
        miktar: 1
    });
}

function kalemEkle(u) {
    kalemIndex++;
    document.getElementById('bosUyari').style.display = 'none';

    var birimOptions = ['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'].map(function(b) {
        return '<option' + (b === u.birim ? ' selected' : '') + '>' + b + '</option>';
    }).join('');

    var html = '<div class="card mb-2" id="kalem_' + kalemIndex + '" style="border-left:3px solid #198754;">' +
        '<div class="card-body py-2">' +
        '<input type="hidden" name="urun_id[]" value="' + (u.id || '') + '">' +
        '<div class="row g-2 align-items-center">' +
            '<div class="col-md-1 text-center"><span class="badge bg-success fs-6">' + kalemIndex + '</span></div>' +
            '<div class="col-md-5">' +
                '<label class="form-label small text-muted mb-0">Ürün</label>' +
                (u.kod ? '<span class="badge bg-primary me-1">' + u.kod + '</span>' : '') +
                '<input type="text" name="urun_ad[]" class="form-control form-control-sm" value="' + u.ad + '" ' + (u.id ? 'readonly' : 'placeholder="Ürün adı yazın"') + ' required>' +
                (u.stok !== '-' ? '<small class="text-muted">Stok: <strong>' + u.stok + ' ' + u.birim + '</strong></small>' : '') +
            '</div>' +
            '<div class="col-md-2">' +
                '<label class="form-label small text-muted mb-0">Miktar</label>' +
                '<input type="number" name="miktar[]" class="form-control form-control-sm" step="0.001" min="0.001" value="' + u.miktar + '" required>' +
            '</div>' +
            '<div class="col-md-2">' +
                '<label class="form-label small text-muted mb-0">Birim</label>' +
                '<select name="birim[]" class="form-select form-select-sm">' + birimOptions + '</select>' +
            '</div>' +
            '<div class="col-md-2 text-end">' +
                '<button type="button" class="btn btn-sm btn-outline-danger mt-3" onclick="kalemSil(' + kalemIndex + ')">' +
                    '<i class="fas fa-times"></i> Sil' +
                '</button>' +
            '</div>' +
        '</div>' +
        '</div></div>';

    document.getElementById('kalemContainer').insertAdjacentHTML('beforeend', html);
    guncelleKalemSayisi();
}

function kalemSil(index) {
    var el = document.getElementById('kalem_' + index);
    if (el) {
        el.remove();
        guncelleKalemSayisi();

        // Numaraları yeniden düzenle
        var kalemler = document.querySelectorAll('#kalemContainer .card');
        if (kalemler.length === 0) {
            document.getElementById('bosUyari').style.display = 'block';
            kalemIndex = 0;
        } else {
            kalemler.forEach(function(k, i) {
                var badge = k.querySelector('.badge.bg-success');
                if (badge) badge.textContent = i + 1;
            });
        }
    }
}

function guncelleKalemSayisi() {
    var sayi = document.querySelectorAll('#kalemContainer .card').length;
    document.getElementById('kalemSayisi').textContent = sayi;
    document.getElementById('kaydetBtn').disabled = (sayi === 0);
}
</script>