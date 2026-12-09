<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
checkCSRF();
$db = getDB();
$mesaj = ''; $hata = '';

$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Fiş ID gerekli!</div>'; return; }

$stmt = $db->prepare("SELECT * FROM `satis_fisleri` WHERE `id`=?");
$stmt->execute([$id]);
$fis = $stmt->fetch();
if (!$fis) { echo '<div class="alert alert-danger">Satış fişi bulunamadı!</div>'; return; }
if ($fis['durum'] !== 'aktif') {
    echo '<div class="alert alert-warning">İptal edilmiş fiş düzenlenemez!</div>'; return;
}

// Stoksuz manuel kalem girişi açık mı? (Yönetim > Firma Ayarları)
// Not: Kapalı olsa bile, fişte önceden var olan manuel kalemler korunur — yalnızca
// yeni manuel kalem eklemeyi sağlayan buton gizlenir.
$manuelKalemAktif = manuelKalemAktifMi();

// Hızlı ürün ekleme modalı için kategoriler + sıradaki otomatik kod
$kategoriListesi = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$sonrakiStokKodu = yeniStokKodu($db);

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT s.`id`,s.`kod`,s.`ad`,s.`birim`,s.`satis_fiyat`,s.`alis_fiyat`,s.`kdv_orani`,s.`miktar`,s.`raf_kodu`,s.`aciklama`,s.`barkod`, mk.`ad` AS marka_ad FROM `stok` s LEFT JOIN `urun_markalari` mk ON s.marka_id = mk.id WHERE s.`is_active`=1 ORDER BY s.`kod`")->fetchAll();

// Araç markaları — zorunlu seçim. Fişte kayıtlı marka listede yoksa (eski serbest metin) onu da ekle.
$aracMarkalari = $db->query("SELECT `ad` FROM `arac_markalari` WHERE `is_active`=1 ORDER BY `siralama` ASC, `ad` ASC")->fetchAll(PDO::FETCH_COLUMN);
$fisMarka = trim($fis['marka'] ?? '');
if ($fisMarka !== '' && !in_array($fisMarka, $aracMarkalari, true)) {
    array_unshift($aracMarkalari, $fisMarka);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cari_id    = safeInt($_POST['cari_id'] ?? 0);
    $tarih      = clean($_POST['tarih'] ?? date('Y-m-d'));
    $odeme_tipi = clean($_POST['odeme_tipi'] ?? 'acik_hesap');
    if (!in_array($odeme_tipi, ['acik_hesap','nakit','kart','havale'], true)) $odeme_tipi = 'acik_hesap';
    $aciklama   = clean(trim($_POST['aciklama'] ?? ''));
    $plaka      = strtoupper(clean(trim($_POST['plaka'] ?? '')));
    // Marka yalnızca listeden kabul edilir (eski serbest metin değer de listeye eklendi)
    $markaRaw   = trim($_POST['marka'] ?? '');
    $marka      = in_array($markaRaw, $aracMarkalari, true) ? $markaRaw : '';

    $urun_ids        = $_POST['urun_id']        ?? [];
    $urun_adlar      = $_POST['urun_ad']        ?? [];
    $miktarlar       = $_POST['miktar']         ?? [];
    $birimler        = $_POST['birim']          ?? [];
    $birim_fiyatlar  = $_POST['birim_fiyat']    ?? [];
    $maliyetler      = $_POST['maliyet']        ?? [];
    $kdv_oranlari    = $_POST['kdv_orani']      ?? [];
    $indirim_oranlari= $_POST['indirim_orani']  ?? [];

    // Mükerrer ürün koruması — aynı stok kartı birden fazla satırda geldiyse tek kaleme birleştir
    $_mk = mergeMukerrerKalemler([
        'urun_id' => $urun_ids, 'urun_ad' => $urun_adlar, 'miktar' => $miktarlar,
        'birim' => $birimler, 'birim_fiyat' => $birim_fiyatlar, 'maliyet' => $maliyetler,
        'kdv_orani' => $kdv_oranlari, 'indirim_orani' => $indirim_oranlari,
    ]);
    $urun_ids = $_mk['urun_id']; $urun_adlar = $_mk['urun_ad']; $miktarlar = $_mk['miktar'];
    $birimler = $_mk['birim']; $birim_fiyatlar = $_mk['birim_fiyat']; $maliyetler = $_mk['maliyet'];
    $kdv_oranlari = $_mk['kdv_orani']; $indirim_oranlari = $_mk['indirim_orani'];

    if (!$cari_id || !$tarih) {
        $hata = 'Cari ve tarih gereklidir!';
    } elseif ($marka === '' || !in_array($marka, $aracMarkalari, true)) {
        $hata = 'Araç markası seçimi zorunludur!';
    } elseif (count(array_filter($urun_adlar, fn($a) => trim($a) !== '')) === 0) {
        $hata = 'En az bir kalem gereklidir! (Tüm kalemleri çıkardıysanız fişi iptal edin.)';
    } else {
        try {
            $db->beginTransaction();

            // Kasa hareketlerini ve bağlı cariler_bakiye etkilerini güvenle geri al
            $eskiHareketler = $db->prepare("SELECT * FROM `hareketler` WHERE `satis_fis_id`=?");
            $eskiHareketler->execute([$id]);
            foreach ($eskiHareketler->fetchAll() as $eh) {
                // Kasa hareketi varsa onu da sil ve kasa bakiyesini düzelt
                $kst = $db->prepare("SELECT * FROM `kasa_hareketler` WHERE `hareket_id`=?");
                $kst->execute([$eh['id']]);
                $kh = $kst->fetch();
                if ($kh) {
                    $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$kh['id']]);
                    // Artımlı yama yerine ilgili kasadaki tüm hareketleri yeniden hesapla — hem toplam
                    // bakiyeyi hem kronolojik bakiye fotoğraflarını (kasa_bakiye) düzeltir. Bu sayede
                    // ödeme tipi/kasa değişiminde eski kasanın ekstresi kalıcı olarak bozuk kalmaz.
                    updateKasaBakiye($kh['kasa_id']);
                }
            }
            
            // Stok geri al (eski kalemlerin stoktan düştüğü miktarı iade et — aksi halde
            // her düzenlemede stok bir kez daha düşer ve gerçek olmayan negatif stok birikir)
            $eskiKalemler = $db->prepare("SELECT * FROM `satis_fis_kalemler` WHERE `fis_id`=?");
            $eskiKalemler->execute([$id]);
            foreach ($eskiKalemler->fetchAll() as $ek) {
                if ($ek['stok_id']) {
                    $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")->execute([$ek['miktar'], $ek['stok_id']]);
                }
            }

            // Eski kalemleri ve hareketleri sil (bakiye en sonda fonksiyonla düzeltilecek)
            $db->prepare("DELETE FROM `satis_fis_kalemler` WHERE `fis_id`=?")->execute([$id]);
            $db->prepare("DELETE FROM `hareketler` WHERE `satis_fis_id`=?")->execute([$id]);
            $db->prepare("DELETE FROM `stok_hareketler` WHERE `satis_fis_id`=?")->execute([$id]);

            // 2) Yeni hali kaydet
            $ara_toplam = 0; $kdv_toplam = 0; $indirim_toplam = 0;
            $fis_no = $fis['fis_no']; // numara korunur

            for ($i = 0; $i < count($urun_adlar); $i++) {
                $uAd = trim($urun_adlar[$i]);
                if (!$uAd) continue;
                $uId = !empty($urun_ids[$i]) ? safeInt($urun_ids[$i]) : null;
                $uMiktar = safeFloat($miktarlar[$i] ?? 0);
                if ($uMiktar <= 0) continue;
                $uBirim  = clean($birimler[$i] ?? 'Adet');
                $uFiyat  = safeFloat($birim_fiyatlar[$i] ?? 0);
                $uMaliyet= safeFloat($maliyetler[$i] ?? 0);
                $uKdv    = safeFloat($kdv_oranlari[$i] ?? 0);
                $uIndOran= safeFloat($indirim_oranlari[$i] ?? 0);

                // Maliyet boş bırakıldıysa ürünün güncel kart maliyetini kullan
                if ($uMaliyet <= 0 && $uId) {
                    $mq = $db->prepare("SELECT `alis_fiyat` FROM `stok` WHERE `id`=?");
                    $mq->execute([$uId]);
                    $uMaliyet = (float)$mq->fetchColumn();
                }

                $satir_toplam = $uMiktar * $uFiyat;
                $indirim_tutar = $satir_toplam * $uIndOran / 100;
                $net_tutar = $satir_toplam - $indirim_tutar;
                $kdv_tutar = $net_tutar * $uKdv / 100;
                $kalem_toplam = $net_tutar + $kdv_tutar;

                $ara_toplam += $net_tutar;
                $kdv_toplam += $kdv_tutar;
                $indirim_toplam += $indirim_tutar;

                $db->prepare("INSERT INTO `satis_fis_kalemler` (`fis_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`alis_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$id, $uId, clean($uAd), $uMiktar, $uBirim, $uFiyat, $uMaliyet, $uKdv, $kdv_tutar, $uIndOran, $indirim_tutar, $kalem_toplam]);

                if ($uId) {
                    // Satış fişi her zaman stoktan çıkış
                    $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                    $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`satis_fis_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
                        ->execute([$uId, $id, 'cikis', $uMiktar, $uFiyat, $tarih, 'Satış Fişi: '.$fis_no.' (düzenleme)', $_SESSION['user_id']]);
                }
            }

            $genel_toplam = $ara_toplam + $kdv_toplam;

            // Mevcut sütunlara göre dinamik UPDATE (migration koşmadıysa eski kolonlarla çalış)
            $sfCols = $db->query("SHOW COLUMNS FROM `satis_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
            $sets   = ['`cari_id`=?', '`tarih`=?', '`odeme_tipi`=?', '`aciklama`=?', '`ara_toplam`=?', '`kdv_toplam`=?', '`indirim_toplam`=?', '`genel_toplam`=?'];
            $vals   = [$cari_id, $tarih, $odeme_tipi, $aciklama, $ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam];
            if (in_array('plaka', $sfCols)) { $sets[] = '`plaka`=?'; $vals[] = $plaka ?: null; }
            if (in_array('marka', $sfCols)) { $sets[] = '`marka`=?'; $vals[] = $marka ?: null; }
            $vals[] = $id;
            $db->prepare("UPDATE `satis_fisleri` SET " . implode(', ', $sets) . " WHERE `id`=?")->execute($vals);

            // Yeni cari hareket
            $db->prepare("INSERT INTO `hareketler` (`cari_id`,`satis_fis_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$cari_id, $id, $tarih, $fis_no, 'Satış Fişi', $aciklama ?: 'Satış Fişi ('.$odeme_tipi.') - düzenleme', $genel_toplam, 0, $_SESSION['user_id']]);

            // NAKİT / KART / HAVALE İSE KASAYA İŞLE VE TAHSİLAT EKLE
            if (in_array($odeme_tipi, ['nakit','kart','havale'], true)) {
                $kasaTipMap = ['nakit' => 'nakit', 'kart' => 'pos', 'havale' => 'banka'];
                $aranan_tip = $kasaTipMap[$odeme_tipi];
                $kf = $db->prepare("SELECT id FROM `kasalar` WHERE tip=? AND is_active=1 ORDER BY id ASC LIMIT 1");
                $kf->execute([$aranan_tip]);
                $hedef_kasa_id = $kf->fetchColumn() ?: null;

                if ($hedef_kasa_id) {
                    $tahsilatAciklama = 'Satış Tahsilatı (' . $odeme_tipi . ') - Fiş: ' . $fis_no;
                    $db->prepare("INSERT INTO `hareketler` (`cari_id`,`satis_fis_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                        ->execute([$cari_id, $id, $tarih, $fis_no, 'Tahsilat', $tahsilatAciklama, 0, $genel_toplam, $_SESSION['user_id']]);
                    $hareket_id = $db->lastInsertId();

                    kasaHareketYaz($db, [
                        'kasa_id'    => $hedef_kasa_id,
                        'tarih'      => $tarih,
                        'tip'        => 'giris',
                        'islem_tipi' => 'tahsilat',
                        'tutar'      => $genel_toplam,
                        'cari_id'    => $cari_id,
                        'hareket_id' => $hareket_id,
                        'fis_no'     => $fis_no,
                        'belge_no'   => $fis_no,
                        'aciklama'   => $tahsilatAciklama,
                    ]);
                }
            }
            
            // En son cari bakiyeyi tek bir güvenli fonksiyonla hesapla
            updateCariBakiye($cari_id);
            if ($fis['cari_id'] != $cari_id) {
                updateCariBakiye($fis['cari_id']); // Eğer cari değişmişse eskisini de güncelle
            }

            $db->commit();
            logActivity('satis_fis_duzenle', "Fiş: $fis_no");
            $mesaj = "Satış Fişi <strong>" . htmlspecialchars($fis_no) . "</strong> güncellendi! <a href='" . url('satis_fis_goruntule', ['id' => $id]) . "' class='alert-link'>Görüntüle →</a>";
            setFlash('success', $mesaj);
            redirectTo('satis_fis_duzenle', ['id' => $id]);

            // Güncel veriyi tekrar yükle
            $stmt = $db->prepare("SELECT * FROM `satis_fisleri` WHERE `id`=?");
            $stmt->execute([$id]);
            $fis = $stmt->fetch();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}

// Kalemleri çek (form için)
$kalemler = $db->prepare("SELECT * FROM `satis_fis_kalemler` WHERE `fis_id`=? ORDER BY `id`");
$kalemler->execute([$id]);
$kalemler = $kalemler->fetchAll();
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="alert alert-warning">
    <i class="fas fa-edit"></i> <strong>Düzenleme modu</strong> — Fiş No: <strong><?= htmlspecialchars($fis['fis_no']) ?></strong>
    <br><small>İade/iptal durumunda kalemleri çıkarın veya miktarı azaltın. Stok ve cari bakiye otomatik yeniden hesaplanır. Fiş numarası korunur.</small>
</div>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<style>
    .select2-container { width: 100% !important; }
    .select2-container .select2-selection--single { height: 32px; font-size: 13px; }
    .kalem-card { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 8px; padding: 12px; margin-bottom: 10px; position: relative; }
    .kalem-no { position: absolute; top: -8px; left: 10px; background: #ffc107; color: #000; border-radius: 50%; width: 22px; height: 22px; text-align: center; font-size: 11px; line-height: 22px; font-weight: bold; }
    .kalem-sil-btn { position: absolute; top: 5px; right: 5px; }
    .ozet-kutu { background: linear-gradient(135deg, #198754, #20c997); color: white; border-radius: 12px; padding: 20px; }
</style>

<div class="card">
    <div class="card-body">
        <form method="POST" id="fisForm">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= $fis['cari_id']==$c['id']?'selected':'' ?>><?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= htmlspecialchars($fis['tarih']) ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Ödeme Tipi</label>
                    <select name="odeme_tipi" class="form-select">
                        <?php foreach (['acik_hesap'=>'Açık Hesap (Vade)','nakit'=>'Nakit','kart'=>'Kart','havale'=>'Havale / EFT'] as $k=>$v): ?>
                            <option value="<?= $k ?>" <?= $fis['odeme_tipi']===$k?'selected':'' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label"><i class="fas fa-car"></i> Plaka</label>
                    <input type="text" name="plaka" class="form-control text-uppercase" value="<?= htmlspecialchars($fis['plaka'] ?? '') ?>" placeholder="34 ABC 123" maxlength="20" style="font-family: 'Courier New', monospace; font-weight: bold;">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold"><i class="fas fa-car"></i> Araç Markası *</label>
                    <?php $seciliMarka = $_POST['marka'] ?? ($fis['marka'] ?? ''); ?>
                    <select name="marka" id="markaSelect" class="form-select" required>
                        <option value="">Marka seçin...</option>
                        <?php foreach ($aracMarkalari as $mk): ?>
                            <option value="<?= htmlspecialchars($mk) ?>" <?= ($seciliMarka === $mk) ? 'selected' : '' ?>><?= htmlspecialchars($mk) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" value="<?= htmlspecialchars($fis['aciklama'] ?? '') ?>" maxlength="500" placeholder="Notlar...">
                </div>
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
                                        data-fiyat="<?= $u['satis_fiyat'] ?>"
                                        data-alis="<?= $u['alis_fiyat'] ?>"
                                        data-kdv="<?= $u['kdv_orani'] ?>"
                                        data-raf="<?= htmlspecialchars($u['raf_kodu'] ?? '') ?>"
                                        data-aciklama="<?= htmlspecialchars($u['aciklama'] ?? '') ?>"
                                        data-barkod="<?= htmlspecialchars($u['barkod'] ?? '') ?>"
                                        data-marka="<?= htmlspecialchars($u['marka_ad'] ?? '') ?>"
                                        data-stok="<?= $u['miktar'] ?>">
                                        <?= htmlspecialchars($u['kod']) ?> <?= $u['raf_kodu'] ? '['.htmlspecialchars($u['raf_kodu']).']' : '' ?> - <?= htmlspecialchars($u['ad']) ?><?= $u['marka_ad'] ? ' ('.htmlspecialchars($u['marka_ad']).')' : '' ?> | Stok: <?= $u['miktar'] ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <input type="number" id="eklemeMiktar" class="form-control" value="1" min="0.001" step="0.001">
                        </div>
                        <div class="col-md-2">
                            <button type="button" class="btn btn-success w-100" onclick="urunEkle()"><i class="fas fa-plus"></i> Ekle</button>
                        </div>
                    </div>
                    <div class="mt-2">
                        <button type="button" class="btn btn-primary btn-sm" onclick="hizliUrunAc()"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</button>
                        <?php if ($manuelKalemAktif): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="manuelKalemEkle()"><i class="fas fa-pen"></i> Manuel Kalem (Stoksuz)</button>
                        <small class="text-muted ms-2">Stokta olmayan ürün/hizmet için</small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <h5 class="mb-3"><i class="fas fa-list"></i> Kalemler <span class="badge bg-warning text-dark" id="kalemSayisi">0</span></h5>

            <div id="kalemContainer">
                <div class="text-center text-muted py-4" id="bosUyari" style="display:none">
                    <i class="fas fa-inbox fa-3x mb-2"></i>
                    <p>Henüz kalem yok. Tümünü çıkardıysanız fişi listeden iptal edin.</p>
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
                            <tr><td><strong style="font-size:18px">TOPLAM:</strong></td><td class="text-end"><strong style="font-size:22px" id="genelToplam">0,00 ₺</strong></td></tr>
                        </table>
                    </div>
                    <div id="karOzetKutu" class="no-print border rounded p-2 mt-2 bg-light" style="font-size:13px;">
                        <div class="d-flex justify-content-between"><span class="text-muted"><i class="fas fa-lock"></i> İç bilgi — müşteri görmez</span></div>
                        <div class="d-flex justify-content-between"><span>Tahmini Maliyet:</span><span class="text-end" id="ozetMaliyet">0,00 ₺</span></div>
                        <div class="d-flex justify-content-between"><span>Tahmini Kâr:</span><span class="text-end fw-bold text-success" id="ozetKar">0,00 ₺</span></div>
                    </div>
                </div>
            </div>

            <div class="mt-4">
                <button type="submit" class="btn btn-warning btn-lg" id="kaydetBtn">
                    <i class="fas fa-save"></i> Değişiklikleri Kaydet
                </button>
                <a href="<?= url('satis_fis_goruntule', ['id' => $id]) ?>" class="btn btn-info btn-lg"><i class="fas fa-eye"></i> Görüntüle</a>
                <a href="<?= url('satis_fisleri') ?>" class="btn btn-secondary btn-lg">Vazgeç</a>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="hizliUrunModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div id="hizliUrunHata" class="alert alert-danger d-none"></div>
        <div class="row g-2">
          <div class="col-md-8">
            <label class="form-label small fw-bold mb-0">Ürün Adı *</label>
            <input type="text" id="hu_ad" class="form-control" maxlength="200" placeholder="Örn: FREN BALATA ÖN TAKIM">
          </div>
          <div class="col-md-4">
            <label class="form-label small text-muted mb-0">Ürün Kodu</label>
            <input type="text" id="hu_kod" class="form-control" maxlength="30" placeholder="<?= htmlspecialchars($sonrakiStokKodu) ?> (boş = otomatik)">
          </div>
          <div class="col-md-4">
            <label class="form-label small text-muted mb-0">Barkod</label>
            <input type="text" id="hu_barkod" class="form-control" maxlength="50" placeholder="boş = otomatik EAN-13">
          </div>
          <div class="col-md-4">
            <label class="form-label small text-muted mb-0">Kategori</label>
            <select id="hu_kategori" class="form-select">
              <option value="">— Seçin —</option>
              <?php foreach ($kategoriListesi as $kat): ?>
                <option value="<?= (int)$kat['id'] ?>"><?= htmlspecialchars($kat['ad']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <label class="form-label small text-muted mb-0">Birim</label>
            <select id="hu_birim" class="form-select">
              <?php foreach (['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli','Hizmet'] as $b): ?>
                <option><?= $b ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <label class="form-label small text-muted mb-0">Raf Kodu</label>
            <input type="text" id="hu_raf" class="form-control" maxlength="50" placeholder="A1-R3">
          </div>

          <div class="col-12"><hr class="my-2"></div>

          <div class="col-md-3">
            <label class="form-label small fw-bold text-warning mb-0">Alış Fiyatı * <small class="text-muted">(KDV hariç)</small></label>
            <input type="number" id="hu_alis" class="form-control" step="0.01" min="0" value="0">
          </div>
          <div class="col-md-3">
            <label class="form-label small text-muted mb-0">Kâr oranı % <small>(maliyet üzeri)</small></label>
            <input type="number" id="hu_marj" class="form-control" step="0.1" min="0" placeholder="örn: 40">
          </div>
          <div class="col-md-3">
            <label class="form-label small fw-bold mb-0">Satış Fiyatı * <small class="text-muted">(KDV hariç)</small></label>
            <input type="number" id="hu_satis" class="form-control" step="0.01" min="0" value="0">
          </div>
          <div class="col-md-3">
            <label class="form-label small text-muted mb-0">KDV %</label>
            <select id="hu_kdv" class="form-select">
              <?php foreach ([0,1,10,20] as $kk): ?><option value="<?= $kk ?>">%<?= $kk ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <small id="hu_marjBilgi" class="text-muted"></small>
          </div>

          <div class="col-12"><hr class="my-2"></div>

          <div class="col-md-4">
            <label class="form-label small text-muted mb-0">Eldeki Miktar (açılış stoğu)</label>
            <input type="number" id="hu_miktar" class="form-control" step="0.001" min="0" value="0">
          </div>
          <div class="col-md-4">
            <label class="form-label small text-muted mb-0">Minimum Miktar</label>
            <input type="number" id="hu_min" class="form-control" step="0.001" min="0" value="0">
          </div>
          <div class="col-12">
            <small class="text-muted"><i class="fas fa-info-circle"></i> Ürün stok kartı olarak kaydedilir ve fişe 1 adet olarak eklenir. Miktar 0 bırakılırsa satışta stok eksiye düşer (sonra alış faturasıyla düzeltirsiniz).</small>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
        <button type="button" class="btn btn-primary" id="hu_kaydet"><i class="fas fa-plus"></i> Oluştur ve Fişe Ekle</button>
      </div>
    </div>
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
        'alis'=>$k['alis_fiyat'] ?? 0,
        'kdv'=>$k['kdv_orani'],
        'stok'=>'-',
        'miktar'=>$k['miktar'],
        'indirim'=>$k['indirim_orani'],
    ];
}, $kalemler)) ?>;

// Türkçe karakterleri sadeleştirip küçük harfe çevirir (ö/ü/ş/ç/ğ/ı farkı olmadan arama için)
function turkceNormalize(s) {
    return (s || '').toString().toLocaleLowerCase('tr')
        .replace(/ı/g, 'i').replace(/ğ/g, 'g').replace(/ü/g, 'u')
        .replace(/ş/g, 's').replace(/ö/g, 'o').replace(/ç/g, 'c');
}
// Çok kelimeli, sırasız, esnek ürün arama: her kelime (token) haystack'in HERHANGİ bir
// yerinde geçiyorsa eşleşir — "ön balata", "balata ön" ve "bala on" hepsi aynı sonucu bulur.
function urunAramaMatcher(p, d) {
    if ($.trim(p.term) === '') return d;
    if (typeof d.text === 'undefined') return null;
    var $e = $(d.element);
    var hay = turkceNormalize([$e.data('kod'), $e.data('ad'), $e.data('raf'), $e.data('aciklama'), $e.data('barkod')].join(' '));
    var tokenlar = turkceNormalize(p.term).split(/\s+/).filter(Boolean);
    var hepsiEslesti = tokenlar.every(function(tok) { return hay.indexOf(tok) > -1; });
    return hepsiEslesti ? d : null;
}

$(document).ready(function() {
    $('#urunArama').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Ürün ara... (birden fazla kelime, sırasız — örn: \'r9 balata\' veya \'balata ön\')',
        allowClear: true,
        matcher: urunAramaMatcher,
        templateResult: function(u){
            if (!u.id) return u.text;
            var $e = $(u.element);
            var raf = $e.data('raf')||'';
            var ac = $e.data('aciklama')||'';
            var marka = $e.data('marka')||'';
            return $('<div><div><strong>'+$e.data('kod')+'</strong>'+(raf?' <span class="badge bg-dark">'+raf+'</span>':'')+' - '+$e.data('ad')+(marka?' <span class="badge bg-info text-dark ms-1">'+marka+'</span>':'')+' <span class="badge bg-success ms-1">Stok: '+$e.data('stok')+'</span></div>'+(ac?'<small class="text-muted">'+ac+'</small>':'')+'</div>');
        }
    });
    $('#cariSelect').select2({ theme:'bootstrap-5', placeholder:'🔍 Cari ara...' });
    $('#urunArama').on('select2:select', function(){ $('#eklemeMiktar').focus().select(); });
    $('#eklemeMiktar').on('keypress', function(e) { if (e.which===13) { e.preventDefault(); urunEkle(); } });

    // Mevcut kalemleri yükle (ürün adıyla eşle ki kod gözüksün)
    mevcutKalemler.forEach(function(k) {
        if (k.id) {
            var opt = document.querySelector('#urunArama option[value="' + k.id + '"]');
            if (opt) { k.kod = opt.dataset.kod || ''; k.stok = opt.dataset.stok || '-'; k.marka = opt.dataset.marka || ''; }
        }
        kalemEkle(k);
    });
});

function urunEkle() {
    var sel = document.getElementById('urunArama');
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) { alert('Ürün seçin!'); return; }
    var m = parseFloat(document.getElementById('eklemeMiktar').value) || 1;
    // Mükerrer ürün kontrolü — zaten listedeyse yeni satır açma, miktarı artır
    if (window.mukerrerKalemKontrol && mukerrerKalemKontrol(opt.value, m, { recalc: hesapla })) {
        $('#urunArama').val(null).trigger('change');
        document.getElementById('eklemeMiktar').value = 1;
        $('#urunArama').select2('open');
        return;
    }
    kalemEkle({
        id:opt.value, kod:opt.dataset.kod, ad:opt.dataset.ad, birim:opt.dataset.birim,
        fiyat:opt.dataset.fiyat, alis:opt.dataset.alis, kdv:opt.dataset.kdv, stok:opt.dataset.stok,
        marka:opt.dataset.marka, miktar:m
    });
    $('#urunArama').val(null).trigger('change');
    document.getElementById('eklemeMiktar').value = 1;
    $('#urunArama').select2('open');
}

function manuelKalemEkle() {
    kalemEkle({ id:'', kod:'', ad:'', birim:'Adet', fiyat:0, kdv:0, stok:'-', miktar:1 });
}

function kalemEkle(u) {
    kalemIndex++;
    var bos = document.getElementById('bosUyari'); if (bos) bos.style.display = 'none';
    var ind = u.indirim || 0;
    var manuel = !u.id;
    var stokGoster = (u.stok !== undefined && u.stok !== '-' && u.stok !== '') ? u.stok : '-';
    var maliyetDeger = (u.alis != null && u.alis !== '') ? u.alis : 0;
    var html = `
    <div class="kalem-card" id="kalem_${kalemIndex}">
        <span class="kalem-no">${kalemIndex}</span>
        <button type="button" class="btn btn-sm btn-outline-danger kalem-sil-btn" onclick="kalemSil(${kalemIndex})"><i class="fas fa-times"></i> Sil</button>
        <input type="hidden" name="urun_id[]" value="${u.id||''}">
        <div class="row g-2">
            <div class="col-md-3">
                <label class="form-label small text-muted mb-0">${manuel ? 'Ürün/Hizmet Adı (Manuel)' : 'Ürün'}</label>
                <div class="input-group input-group-sm">
                    ${manuel ? '<span class="input-group-text bg-warning text-dark" title="Stoksuz manuel kalem"><i class="fas fa-pen"></i></span>' : (u.kod ? '<span class="input-group-text bg-success text-white">' + u.kod + '</span>' : '')}
                    <input type="text" name="urun_ad[]" class="form-control" value="${(u.ad||'').toLocaleUpperCase('tr-TR').replace(/"/g,'&quot;')}" ${manuel ? 'placeholder="Stoksuz kalem adı yazın..."' : 'readonly'} required>
                </div>
                ${manuel ? '<small class="text-warning"><i class="fas fa-info-circle"></i> Stok hareketi oluşturulmayacak</small>' : (stokGoster !== '-' ? '<small class="text-muted">Stok: <strong>' + stokGoster + '</strong></small>' : '')}${u.marka ? ' <small class="badge bg-info text-dark">' + u.marka + '</small>' : ''}
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Miktar</label>
                <input type="number" name="miktar[]" class="form-control form-control-sm hesapla" step="0.001" min="0.001" value="${u.miktar}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Birim</label>
                <select name="birim[]" class="form-select form-select-sm">
                    ${['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli','Hizmet'].map(b => '<option'+(b===u.birim?' selected':'')+'>'+b+'</option>').join('')}
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-warning mb-0" title="Alış maliyeti — sadece kâr hesabı için, müşteri görmez">Maliyet</label>
                <input type="number" name="maliyet[]" class="form-control form-control-sm hesapla kalem-maliyet" step="0.01" min="0" value="${maliyetDeger}" title="Alış maliyeti (KDV hariç)">
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-0">Birim Fiyat</label>
                <input type="number" name="birim_fiyat[]" class="form-control form-control-sm hesapla" step="0.01" min="0" value="${u.fiyat}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">KDV %</label>
                <select name="kdv_orani[]" class="form-select form-select-sm hesapla">
                    ${[0,1,10,20].map(k => '<option value="'+k+'"'+(k==u.kdv?' selected':'')+'>%'+k+'</option>').join('')}
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">İnd. %</label>
                <input type="number" name="indirim_orani[]" class="form-control form-control-sm hesapla" step="0.01" min="0" max="100" value="${ind}">
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-0">Toplam</label>
                <div class="form-control form-control-sm bg-white fw-bold text-end satir-toplam">0,00 ₺</div>
                <small class="d-block text-end no-print satir-kar text-muted" style="font-size:11px;">Kâr: 0,00 ₺</small>
            </div>
        </div>
    </div>`;
    document.getElementById('kalemContainer').insertAdjacentHTML('beforeend', html);
    bindEvents(); hesapla();
    if (manuel) {
        var yeniKalem = document.getElementById('kalem_' + kalemIndex);
        var nameInput = yeniKalem.querySelector('input[name="urun_ad[]"]');
        if (nameInput) nameInput.focus();
    }
}

function kalemSil(i) {
    var el = document.getElementById('kalem_' + i);
    if (el) {
        el.remove();
        hesapla();
        document.querySelectorAll('.kalem-card').forEach(function(k, idx) {
            k.querySelector('.kalem-no').textContent = idx+1;
        });
        if (document.querySelectorAll('.kalem-card').length === 0) {
            document.getElementById('bosUyari').style.display = 'block';
        }
    }
}

function hesapla() {
    var ara=0, kdv=0, ind=0, sayi=0, maliyetTop=0, karTop=0;
    document.querySelectorAll('.kalem-card').forEach(function(c) {
        sayi++;
        var m = parseFloat(c.querySelector('input[name="miktar[]"]').value)||0;
        var f = parseFloat(c.querySelector('input[name="birim_fiyat[]"]').value)||0;
        var k = parseFloat(c.querySelector('select[name="kdv_orani[]"]').value)||0;
        var i = parseFloat(c.querySelector('input[name="indirim_orani[]"]').value)||0;
        var mlEl = c.querySelector('input[name="maliyet[]"]');
        var ml = mlEl ? (parseFloat(mlEl.value)||0) : 0;
        var st = m*f; var inT = st*i/100; var net = st-inT; var kdT = net*k/100; var top = net+kdT;
        ara += net; kdv += kdT; ind += inT;
        c.querySelector('.satir-toplam').textContent = top.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';

        var satirMaliyet = m*ml;
        var satirKar = net - satirMaliyet;
        maliyetTop += satirMaliyet; karTop += satirKar;
        var karEl = c.querySelector('.satir-kar');
        if (karEl) {
            var yuzde = net>0 ? (satirKar/net*100) : 0;
            karEl.textContent = 'Kâr: ' + satirKar.toLocaleString('tr-TR',{minimumFractionDigits:2}) + ' ₺  (%' + yuzde.toFixed(1) + ')';
            karEl.className = 'd-block text-end no-print satir-kar ' + (satirKar < 0 ? 'text-danger' : 'text-success');
            karEl.style.fontSize = '11px';
        }
    });
    document.getElementById('araToplam').textContent  = ara.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topKdv').textContent     = kdv.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('topIndirim').textContent = ind.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('genelToplam').textContent= (ara+kdv).toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
    document.getElementById('kalemSayisi').textContent= sayi;
    document.getElementById('kaydetBtn').disabled = (sayi===0);

    var kb = document.getElementById('karOzetKutu');
    if (kb) {
        var yuzdeTop = ara>0 ? (karTop/ara*100) : 0;
        document.getElementById('ozetMaliyet').textContent = maliyetTop.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺';
        document.getElementById('ozetKar').textContent = karTop.toLocaleString('tr-TR',{minimumFractionDigits:2})+' ₺  (%'+yuzdeTop.toFixed(1)+')';
        document.getElementById('ozetKar').className = 'text-end fw-bold ' + (karTop < 0 ? 'text-danger' : 'text-success');
    }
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
        el.removeEventListener('input', hesapla); el.addEventListener('input', hesapla);
        el.removeEventListener('change', hesapla); el.addEventListener('change', hesapla);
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

// ============================================================
// ARAÇ MARKASI ZORUNLULUĞU (hızlı ürün ekleme için)
// ============================================================
function markaSeciliMi() {
    var s = document.getElementById('markaSelect');
    return !!(s && s.value.trim() !== '');
}
function markaUyar() {
    var s = document.getElementById('markaSelect');
    alert('Önce araç markasını seçin! Araçla ilgisi yoksa "GENEL / MARKASIZ" seçebilirsiniz.');
    if (s) { s.focus(); try { s.classList.add('is-invalid'); } catch(e){} }
}

// ============================================================
// HIZLI ÜRÜN EKLEME
// ============================================================
var HU = {
    url: '<?= url('api_urun_hizli_ekle') ?>',
    modal: null
};

function hizliUrunAc() {
    if (!markaSeciliMi()) { markaUyar(); return; }
    document.getElementById('hizliUrunHata').classList.add('d-none');
    ['hu_ad','hu_kod','hu_barkod','hu_raf','hu_marj'].forEach(function(id){ document.getElementById(id).value = ''; });
    document.getElementById('hu_kategori').value = '';
    document.getElementById('hu_birim').value = 'Adet';
    document.getElementById('hu_kdv').value = '0';
    document.getElementById('hu_alis').value = '0';
    document.getElementById('hu_satis').value = '0';
    document.getElementById('hu_miktar').value = '0';
    document.getElementById('hu_min').value = '0';
    document.getElementById('hu_marjBilgi').textContent = '';
    if (!HU.modal) HU.modal = new bootstrap.Modal(document.getElementById('hizliUrunModal'));
    HU.modal.show();
    setTimeout(function(){ document.getElementById('hu_ad').focus(); }, 300);
}

function huMarjHesap(kaynak) {
    var alis  = parseFloat(document.getElementById('hu_alis').value) || 0;
    var marj  = parseFloat(document.getElementById('hu_marj').value);
    var satis = parseFloat(document.getElementById('hu_satis').value) || 0;

    if (kaynak === 'satis') {
        if (alis > 0) {
            marj = (satis - alis) / alis * 100;
            document.getElementById('hu_marj').value = marj.toFixed(1);
        }
    } else {
        if (!isNaN(marj) && alis > 0) {
            satis = alis * (1 + marj / 100);
            document.getElementById('hu_satis').value = satis.toFixed(2);
        }
    }

    var birimKar = satis - alis;
    var gercekMarj = satis > 0 ? (birimKar / satis * 100) : 0;
    document.getElementById('hu_marjBilgi').textContent =
        'Birim kâr: ' + birimKar.toLocaleString('tr-TR',{minimumFractionDigits:2}) + ' ₺  ·  ' +
        'Satıştan marj: %' + gercekMarj.toFixed(1);
}

function huBuyukHarfeCevir(el) {
    var start = el.selectionStart, end = el.selectionEnd;
    var buyuk = el.value.toLocaleUpperCase('tr-TR');
    if (buyuk !== el.value) {
        el.value = buyuk;
        if (start !== null) el.setSelectionRange(start, end);
    }
}

function huKaydet() {
    var ad = document.getElementById('hu_ad').value.trim();
    var $hata = document.getElementById('hizliUrunHata');
    $hata.classList.add('d-none');
    if (!ad) { $hata.textContent = 'Ürün adı zorunludur.'; $hata.classList.remove('d-none'); return; }

    var alis  = parseFloat(document.getElementById('hu_alis').value) || 0;
    var satis = parseFloat(document.getElementById('hu_satis').value) || 0;
    if (alis <= 0) { $hata.textContent = 'Maliyet (alış fiyatı) girilmesi zorunludur, 0 olamaz.'; $hata.classList.remove('d-none'); return; }
    if (satis <= 0) { $hata.textContent = 'Satış fiyatı 0 olamaz.'; $hata.classList.remove('d-none'); return; }
    if (satis < alis && !confirm('Satış fiyatı alış fiyatından düşük — zararına satış. Devam edilsin mi?')) return;

    var btn = document.getElementById('hu_kaydet');
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Kaydediliyor...';

    var tokenEl = document.querySelector('#fisForm input[name="csrf_token"]');
    var payload = {
        csrf_token: tokenEl ? tokenEl.value : '',
        ad: ad,
        kod: document.getElementById('hu_kod').value.trim(),
        barkod: document.getElementById('hu_barkod').value.trim(),
        raf_kodu: document.getElementById('hu_raf').value.trim(),
        kategori_id: document.getElementById('hu_kategori').value || null,
        birim: document.getElementById('hu_birim').value,
        alis_fiyat: alis,
        satis_fiyat: satis,
        kdv_orani: parseFloat(document.getElementById('hu_kdv').value) || 0,
        miktar: parseFloat(document.getElementById('hu_miktar').value) || 0,
        min_miktar: parseFloat(document.getElementById('hu_min').value) || 0
    };

    fetch(HU.url, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(payload)
    })
    .then(function(r){ return r.json(); })
    .then(function(data){
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-plus"></i> Oluştur ve Fişe Ekle';
        if (!data.ok) { $hata.textContent = data.hata || 'Bilinmeyen hata'; $hata.classList.remove('d-none'); return; }
        var u = data.urun;

        var opt = new Option(u.kod + ' - ' + u.ad + ' | Stok: ' + u.miktar, u.id, false, false);
        opt.dataset.kod = u.kod; opt.dataset.ad = u.ad; opt.dataset.birim = u.birim;
        opt.dataset.fiyat = u.satis_fiyat; opt.dataset.alis = u.alis_fiyat; opt.dataset.kdv = u.kdv_orani;
        opt.dataset.raf = ''; opt.dataset.aciklama = ''; opt.dataset.barkod = u.barkod; opt.dataset.stok = u.miktar;
        document.getElementById('urunArama').appendChild(opt);

        kalemEkle({
            id: u.id, kod: u.kod, ad: u.ad, birim: u.birim,
            fiyat: u.satis_fiyat, alis: u.alis_fiyat, kdv: u.kdv_orani, stok: u.miktar, miktar: 1
        });
        HU.modal.hide();
    })
    .catch(function(e){
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-plus"></i> Oluştur ve Fişe Ekle';
        $hata.textContent = 'Sunucu hatası: ' + e.message; $hata.classList.remove('d-none');
    });
}

$(document).ready(function(){
    ['hu_alis','hu_marj'].forEach(function(id){
        document.getElementById(id).addEventListener('input', function(){ huMarjHesap('marj'); });
    });
    document.getElementById('hu_satis').addEventListener('input', function(){ huMarjHesap('satis'); });
    document.getElementById('hu_kaydet').addEventListener('click', huKaydet);
    ['hu_ad','hu_kod','hu_barkod','hu_raf'].forEach(function(id){
        document.getElementById(id).addEventListener('input', function(){ huBuyukHarfeCevir(this); });
    });
});
</script>
