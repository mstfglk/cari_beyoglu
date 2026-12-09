<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
checkCSRF();
$db = getDB();
$mesaj = ''; $hata = '';

// Stoksuz manuel kalem girişi açık mı? (Yönetim > Firma Ayarları)
$manuelKalemAktif = manuelKalemAktifMi();

$cariListesi = $db->query("SELECT `id`,`kod`,`ad`,`bakiye`,`borc_limiti`,`vade_gun` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$kasaListesi = $db->query("SELECT `id`,`kod`,`ad`,`tip` FROM `kasalar` WHERE `is_active`=1 ORDER BY `tip`, `ad`")->fetchAll();
$urunListesi = $db->query("SELECT s.`id`,s.`kod`,s.`ad`,s.`birim`,s.`satis_fiyat`,s.`alis_fiyat`,s.`kdv_orani`,s.`miktar`,s.`raf_kodu`,s.`aciklama`,s.`barkod`, mk.`ad` AS marka_ad FROM `stok` s LEFT JOIN `urun_markalari` mk ON s.marka_id = mk.id WHERE s.`is_active`=1 ORDER BY s.`kod`")->fetchAll();

// Araç markaları — satış fişinde zorunlu seçim (Yönetim > Araç Markaları)
$aracMarkalari = $db->query("SELECT `ad` FROM `arac_markalari` WHERE `is_active`=1 ORDER BY `siralama` ASC, `ad` ASC")->fetchAll(PDO::FETCH_COLUMN);

// Hızlı ürün ekleme modalı için kategoriler + sıradaki otomatik kod
$kategoriListesi = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$sonrakiStokKodu = yeniStokKodu($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // === ÇİFT KAYIT KORUMASI ===
    if (function_exists('checkIdempotency') && !checkIdempotency()) {
        setFlash('warning', '<i class="fas fa-shield-alt"></i> Bu form daha önce gönderildi. Mükerrer kayıt önlendi.');
        redirectTo('satis_fisleri');
    }

    $cari_id    = safeInt($_POST['cari_id'] ?? 0);
    $tarih      = clean($_POST['tarih'] ?? date('Y-m-d'));
    $odeme_tipi = clean($_POST['odeme_tipi'] ?? 'acik_hesap');
    $aciklama   = clean(trim($_POST['aciklama'] ?? ''));
    $plaka      = strtoupper(clean(trim($_POST['plaka'] ?? '')));
    // Marka yalnızca tanımlı listeden kabul edilir (beyaz liste — çift kodlama sorununu önler)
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

    // Manuel kalem kapalıysa: stok seçilmemiş (urun_id boş) ama adı yazılmış satırları reddet
    $manuelIhlal = false;
    if (!$manuelKalemAktif) {
        for ($i = 0; $i < count($urun_adlar); $i++) {
            if (trim($urun_adlar[$i]) !== '' && empty($urun_ids[$i])) { $manuelIhlal = true; break; }
        }
    }

    if (!$cari_id || !$tarih || count($urun_adlar) == 0) {
        $hata = 'Cari, tarih ve en az bir kalem gereklidir!';
    } elseif ($marka === '' || !in_array($marka, $aracMarkalari, true)) {
        $hata = 'Araç markası seçimi zorunludur! (Yönetim > Araç Markaları)';
    } elseif ($manuelIhlal) {
        $hata = 'Stoksuz manuel kalem girişi devre dışı. Tüm kalemleri stok listesinden seçmelisiniz.';
    } else {
        try {
            // Önce kalemleri hesaplayıp toplamı bulalım (limit kontrolü için)
            $on_ara_toplam = 0; $on_kdv_toplam = 0;
            for ($i = 0; $i < count($urun_adlar); $i++) {
                if (!trim($urun_adlar[$i])) continue;
                $m = safeFloat($miktarlar[$i] ?? 0);
                if ($m <= 0) continue;
                $f = safeFloat($birim_fiyatlar[$i] ?? 0);
                $k = safeFloat($kdv_oranlari[$i] ?? 0);
                $iO = safeFloat($indirim_oranlari[$i] ?? 0);
                $st_ = $m * $f;
                $ind_ = $st_ * $iO / 100;
                $net_ = $st_ - $ind_;
                $on_ara_toplam += $net_;
                $on_kdv_toplam += $net_ * $k / 100;
            }
            $on_genel_toplam = $on_ara_toplam + $on_kdv_toplam;

            // KREDİ LİMİTİ KONTROLÜ — sadece açık hesap satışlarda
            $limit_onay = !empty($_POST['limit_onay']);
            if ($odeme_tipi === 'acik_hesap' && !$limit_onay) {
                $cariBilgi = $db->prepare("SELECT `ad`,`bakiye`,`borc_limiti` FROM `cariler` WHERE `id`=?");
                $cariBilgi->execute([$cari_id]);
                $cInfo = $cariBilgi->fetch();
                if ($cInfo && (float)$cInfo['borc_limiti'] > 0) {
                    $yeni_bakiye = (float)$cInfo['bakiye'] + $on_genel_toplam;
                    if ($yeni_bakiye > (float)$cInfo['borc_limiti']) {
                        $asim = $yeni_bakiye - (float)$cInfo['borc_limiti'];
                        throw new Exception(sprintf(
                            'KREDİ LİMİTİ AŞILIYOR! %s için limit %s ₺, yeni bakiye %s ₺ olacak (%s ₺ aşım). Yine de devam etmek için aşağıdaki "Limiti aşmayı onayla" kutusunu işaretleyin.',
                            htmlspecialchars($cInfo['ad']),
                            formatMoney($cInfo['borc_limiti']),
                            formatMoney($yeni_bakiye),
                            formatMoney($asim)
                        ));
                    }
                }
            }

            // DB DUPLICATE DETECTOR — son 60 sn aynı cari+tutar varsa engelle
            if (function_exists('detectDuplicateRecord')) {
                $dupId = detectDuplicateRecord($db, 'satis_fisleri', $cari_id, $on_genel_toplam, 60);
                if ($dupId) {
                    setFlash('warning', '<i class="fas fa-shield-alt"></i> 60 saniye içinde aynı tutarda fiş zaten kaydedilmiş. <a href="' . url('satis_fis_goruntule', ['id' => $dupId]) . '" class="alert-link">Mevcut fişi görüntüle →</a>');
                    redirectTo('satis_fisleri');
                }
            }

            $db->beginTransaction();
            $fis_no = generateSatisFisNo($db);

            // Vade tarihi: açık hesap ise cari'nin vade_gun'ünü kullanarak otomatik hesapla
            $vade_tarihi = null;
            if ($odeme_tipi === 'acik_hesap') {
                $vd = $db->prepare("SELECT `vade_gun` FROM `cariler` WHERE `id`=?");
                $vd->execute([$cari_id]);
                $vg = (int)$vd->fetchColumn();
                if ($vg > 0) {
                    $vade_tarihi = date('Y-m-d', strtotime($tarih . ' +' . $vg . ' days'));
                }
            }

            $ara_toplam = 0; $kdv_toplam = 0; $indirim_toplam = 0;

            // Mevcut sütunlara göre dinamik INSERT (migration koşmadıysa eski kolonlarla çalış)
            $sfCols = $db->query("SHOW COLUMNS FROM `satis_fisleri`")->fetchAll(PDO::FETCH_COLUMN);
            $cols   = ['fis_no','cari_id','tarih','odeme_tipi','aciklama','created_by'];
            $vals   = [$fis_no, $cari_id, $tarih, $odeme_tipi, $aciklama, $_SESSION['user_id']];
            if (in_array('vade_tarihi', $sfCols)) { $cols[] = 'vade_tarihi'; $vals[] = $vade_tarihi; }
            if (in_array('plaka',       $sfCols)) { $cols[] = 'plaka';       $vals[] = $plaka ?: null; }
            if (in_array('marka',       $sfCols)) { $cols[] = 'marka';       $vals[] = $marka ?: null; }

            $sql = "INSERT INTO `satis_fisleri` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")";
            $st = $db->prepare($sql);
            $st->execute($vals);
            $fis_id = $db->lastInsertId();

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
                    ->execute([$fis_id, $uId, clean($uAd), $uMiktar, $uBirim, $uFiyat, $uMaliyet, $uKdv, $kdv_tutar, $uIndOran, $indirim_tutar, $kalem_toplam]);

                if ($uId) {
                    // Satış fişi her zaman stoktan çıkış
                    $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                    $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`satis_fis_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
                        ->execute([$uId, $fis_id, 'cikis', $uMiktar, $uFiyat, $tarih, 'Satış Fişi: '.$fis_no, $_SESSION['user_id']]);
                }
            }

            $genel_toplam = $ara_toplam + $kdv_toplam;

            $db->prepare("UPDATE `satis_fisleri` SET `ara_toplam`=?, `kdv_toplam`=?, `indirim_toplam`=?, `genel_toplam`=? WHERE `id`=?")
                ->execute([$ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam, $fis_id]);

            // Cari hareket — her satışta cari ekstreye yazılır
            // Açık hesap: borçlandır. Nakit/Kart/Havale: borçlandır + aynı anda kasa üzerinden alacak (tahsilat) yaz → bakiyeye etki sıfır.
            $db->prepare("INSERT INTO `hareketler` (`cari_id`,`satis_fis_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$cari_id, $fis_id, $tarih, $fis_no, 'Satış Fişi', $aciklama ?: 'Satış Fişi ('.$odeme_tipi.')', $genel_toplam, 0, $_SESSION['user_id']]);

            $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? WHERE `id`=?")
               ->execute([$genel_toplam, $cari_id]);

            // === NAKİT / KART / HAVALE SATIŞ → KASAYA OTOMATİK İŞLE ===
            // Açık hesap dışındaki ödeme tiplerinde, ödeme tipine uygun kasayı bul ve oraya giriş yaz
            // Aynı anda cariye alacak (tahsilat) hareketi yazarak bakiyeyi sıfırla
            if (in_array($odeme_tipi, ['nakit','kart','havale'], true)) {
                // Hedef kasayı bul: kullanıcı seçtiyse onu kullan, yoksa ödeme tipine en uygun aktif kasayı bul
                $secilen_kasa_id = safeInt($_POST['kasa_id'] ?? 0);
                $hedef_kasa_id   = null;

                if ($secilen_kasa_id > 0) {
                    // Kullanıcının seçtiği kasa
                    $kc = $db->prepare("SELECT id FROM `kasalar` WHERE id=? AND is_active=1");
                    $kc->execute([$secilen_kasa_id]);
                    $hedef_kasa_id = $kc->fetchColumn() ?: null;
                }

                if (!$hedef_kasa_id) {
                    // Ödeme tipine uygun ilk aktif kasayı bul
                    // NOT: Kasa tipleri: 'nakit', 'banka', 'pos' — 'kart' değil!
                    $kasaTipMap = ['nakit' => 'nakit', 'kart' => 'pos', 'havale' => 'banka'];
                    $aranan_tip = $kasaTipMap[$odeme_tipi];
                    $kf = $db->prepare("SELECT id FROM `kasalar` WHERE tip=? AND is_active=1 ORDER BY id ASC LIMIT 1");
                    $kf->execute([$aranan_tip]);
                    $hedef_kasa_id = $kf->fetchColumn() ?: null;
                }

                if (!$hedef_kasa_id) {
                    throw new Exception('Bu ödeme tipine uygun aktif bir kasa bulunamadı. Lütfen önce Kasa & Banka menüsünden bir kasa ekleyin (' . $odeme_tipi . ' tipinde).');
                }

                // Cariye alacak (tahsilat) yaz → satıştaki borcu sıfırlar
                $tahsilatAciklama = 'Satış Tahsilatı (' . $odeme_tipi . ') - Fiş: ' . $fis_no;
                $db->prepare("INSERT INTO `hareketler` (`cari_id`,`satis_fis_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                    ->execute([$cari_id, $fis_id, $tarih, $fis_no, 'Tahsilat', $tahsilatAciklama, 0, $genel_toplam, $_SESSION['user_id']]);
                $hareket_id = $db->lastInsertId();

                // Cari bakiyeyi geri çek (alacak)
                $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` - ? WHERE `id`=?")
                   ->execute([$genel_toplam, $cari_id]);

                // Kasaya giriş yaz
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

            $db->commit();
            logActivity('satis_fis_olustur', "Satış Fişi: $fis_no ($odeme_tipi)");

            // PRG Pattern: Başarı sonrası redirect → geri tuşu hatasını (ERR_CACHE_MISS) önler
            setFlash('success', "Satış Fişi <strong>" . htmlspecialchars($fis_no) . "</strong> başarıyla oluşturuldu! <a href='" . url('satis_fis_goruntule', ['id' => $fis_id]) . "' class='alert-link'>Görüntüle →</a>");
            redirectTo('satis_fis_olustur');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}
?>

<?php if ($hata): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div>
    <?php if (strpos($hata, 'KREDİ LİMİTİ') !== false): ?>
        <div class="alert alert-warning">
            <strong><i class="fas fa-exclamation-triangle"></i> Devam etmek istiyorsanız:</strong>
            Aşağıdaki "<em>Kaydet</em>" butonuna basmadan önce form'un altındaki <strong>"Limiti aşmayı onayla"</strong> kutusunu işaretleyin.
            Form bilgileriniz korundu, tekrar girmenize gerek yok.
        </div>
    <?php endif; ?>
<?php endif; ?>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    <strong>Satış Fişi</strong> — Fatura kesilmeden yapılan satıştır. Stoktan düşer, cariyi borçlandırır.
    Sonradan toplu fatura kesilmek üzere takip edilebilir.
</div>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<style>
    .select2-container { width: 100% !important; }
    .select2-container .select2-selection--single { height: 32px; font-size: 13px; }
    .kalem-card { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 8px; padding: 12px; margin-bottom: 10px; position: relative; }
    .kalem-no { position: absolute; top: -8px; left: 10px; background: #198754; color: white; border-radius: 50%; width: 22px; height: 22px; text-align: center; font-size: 11px; line-height: 22px; }
    .kalem-sil-btn { position: absolute; top: 5px; right: 5px; }
    .ozet-kutu { background: linear-gradient(135deg, #198754, #20c997); color: white; border-radius: 12px; padding: 20px; }

    /* "Ürün Ara ve Ekle" kartı sayfa kayarken üstte yapışsın */
    .urun-ekle-sticky {
        position: sticky;
        top: 10px;
        z-index: 100;
        box-shadow: 0 4px 12px rgba(0,0,0,0.10);
        border: 2px solid #0d6efd !important;
        background-color: #eef5ff !important;
        transition: box-shadow 0.2s ease;
    }
    .urun-ekle-sticky:hover {
        box-shadow: 0 6px 20px rgba(0,0,0,0.15);
    }
    .urun-ekle-sticky .card-body {
        padding: 14px 16px;
    }
    /* Yazdırırken sticky'i kapat */
    @media print {
        .urun-ekle-sticky {
            position: static !important;
            box-shadow: none !important;
            border: none !important;
            background: transparent !important;
        }
    }
    /* Mobilde top mesafesini biraz azalt */
    @media (max-width: 768px) {
        .urun-ekle-sticky { top: 5px; }
    }
</style>

<div class="card">
    <div class="card-body">
        <form method="POST" id="fisForm">
            <?= csrfField() ?>
            <?= function_exists('idempotencyField') ? idempotencyField() : '' ?>
            <?= function_exists('formTimestampField') ? formTimestampField() : '' ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Cari *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): ?>
                            <option value="<?= $c['id'] ?>"
                                    data-bakiye="<?= (float)$c['bakiye'] ?>"
                                    data-limit="<?= (float)$c['borc_limiti'] ?>"
                                    data-vade="<?= (int)$c['vade_gun'] ?>">
                                <?= htmlspecialchars($c['kod'].' - '.$c['ad']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="cariBakiyeBilgi" class="mt-1" style="display:none; font-size:13px;"></div>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Tarih *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Ödeme Tipi</label>
                    <select name="odeme_tipi" id="odemeTipi" class="form-select">
                        <option value="acik_hesap">Açık Hesap (Vade)</option>
                        <option value="nakit">Nakit</option>
                        <option value="kart">Kart</option>
                        <option value="havale">Havale / EFT</option>
                    </select>
                </div>
                <div class="col-md-3 mb-3" id="kasaSecimWrap" style="display:none;">
                    <label class="form-label fw-bold">Kasa <small class="text-muted">(opsiyonel)</small></label>
                    <select name="kasa_id" id="kasaSelect" class="form-select">
                        <option value="">Otomatik seç (ödeme tipine göre)</option>
                        <?php foreach ($kasaListesi as $k): ?>
                            <option value="<?= $k['id'] ?>" data-tip="<?= htmlspecialchars($k['tip']) ?>">
                                <?= htmlspecialchars($k['ad']) ?> <small>(<?= htmlspecialchars(ucfirst($k['tip'])) ?>)</small>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Tahsilat bu kasaya işlenecek</small>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label"><i class="fas fa-car"></i> Plaka</label>
                    <input type="text" name="plaka" class="form-control text-uppercase" placeholder="34 ABC 123" maxlength="20" style="font-family: 'Courier New', monospace; font-weight: bold;">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold"><i class="fas fa-car"></i> Araç Markası *</label>
                    <?php if (empty($aracMarkalari)): ?>
                        <div class="alert alert-warning py-2 mb-0 small">
                            <i class="fas fa-exclamation-triangle"></i> Tanımlı araç markası yok.
                            <?php if (isAdmin()): ?><a href="<?= url('arac_markalari') ?>">Marka ekleyin →</a><?php else: ?>Yöneticiye bildirin.<?php endif; ?>
                        </div>
                    <?php else: ?>
                        <select name="marka" id="markaSelect" class="form-select" required>
                            <option value="">Marka seçin...</option>
                            <?php foreach ($aracMarkalari as $mk): ?>
                                <option value="<?= htmlspecialchars($mk) ?>" <?= (($_POST['marka'] ?? '') === $mk) ? 'selected' : '' ?>><?= htmlspecialchars($mk) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" placeholder="Notlar..." maxlength="500">
                </div>
            </div>

            <hr>

            <div id="markaKilitUyari" class="alert alert-warning py-2" style="display:none;">
                <i class="fas fa-lock"></i> Ürün eklemek için önce <strong>Araç Markası</strong> seçin.
            </div>

            <div id="urunEkleKart" class="card bg-light mb-3 urun-ekle-sticky">
    <div class="card-body">
        <h6 class="mb-3"><i class="fas fa-search"></i> Ürün Ara ve Ekle
            <small class="text-muted ms-2" style="font-size:11px;">📌 Sayfa kayarken sabit kalır</small>
        </h6>

                    <!-- ============ BARKOD OKUYUCU ============ -->
                    <div class="row mb-2">
                        <div class="col-md-12">
                            <div class="input-group barkod-input-group">
                                <span class="input-group-text bg-primary text-white">
                                    <i class="fas fa-barcode"></i> Barkod
                                </span>
                                <input type="text"
                                       id="barkodInput"
                                       class="form-control form-control-lg"
                                       placeholder="🔍 F2 ile odakla → Barkodu okutun veya elle yazın, ENTER'a basın..."
                                       autocomplete="off"
                                       style="font-family:monospace; font-weight:600;">
                                <button type="button" class="btn btn-warning" onclick="document.getElementById('barkodInput').focus(); document.getElementById('barkodInput').select();" title="Barkod okumaya odaklan (F2)">
                                    <i class="fas fa-bullseye"></i> Odaklan (F2)
                                </button>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-1">
                                <small class="text-muted">
                                    💡 USB barkod okuyucu: Odaklanınca (kutu maviye döner) okuttuğun otomatik eklenir. Aynı barkod → adet artar.
                                </small>
                                <small class="text-muted">
                                    <span class="badge bg-secondary">F2</span> hızlı barkod moda geç
                                </small>
                            </div>
                        </div>
                    </div>
                    <style>
                    /* Barkod input aktif olduğunda görsel gösterge */
                    .barkod-input-group input:focus {
                        border-color: #0d6efd !important;
                        box-shadow: 0 0 0 0.25rem rgba(13,110,253,.25) !important;
                        background: #e7f5ff !important;
                    }
                    .barkod-input-group.barkod-aktif .input-group-text {
                        background: #198754 !important;
                        animation: barkodPulse 1.5s ease-in-out infinite;
                    }
                    @keyframes barkodPulse {
                        0%, 100% { box-shadow: 0 0 0 0 rgba(25,135,84,0.7); }
                        50% { box-shadow: 0 0 0 8px rgba(25,135,84,0); }
                    }
                    </style>
                    <hr class="my-2">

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
                        <small class="text-muted ms-2">Stokta yoksa yeni kart oluştur (maliyet + satış fiyatı ile)</small>
                        <?php if ($manuelKalemAktif): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm ms-2" onclick="manuelKalemEkle()"><i class="fas fa-pen"></i> Manuel Kalem (Stoksuz)</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <h5 class="mb-3"><i class="fas fa-list"></i> Kalemler <span class="badge bg-success" id="kalemSayisi">0</span></h5>

            <div id="kalemContainer">
                <div class="text-center text-muted py-4" id="bosUyari">
                    <i class="fas fa-cash-register fa-3x mb-2"></i>
                    <p>Satış yapılacak ürünleri ekleyin</p>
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
                <button type="submit" class="btn btn-success btn-lg" id="kaydetBtn" disabled>
                    <i class="fas fa-cash-register"></i> Satışı Kaydet
                </button>
                <a href="<?= url('satis_fisleri') ?>" class="btn btn-secondary btn-lg">İptal</a>

                <div class="form-check d-inline-block ms-3" style="vertical-align:middle">
                    <input class="form-check-input" type="checkbox" name="limit_onay" value="1" id="limitOnay"<?= (!empty($_POST['limit_onay']) || (isset($hata) && strpos($hata, 'KREDİ LİMİTİ') !== false)) ? '' : '' ?>>
                    <label class="form-check-label text-danger" for="limitOnay">
                        <i class="fas fa-exclamation-triangle"></i> Limiti aşmayı onayla
                    </label>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ============ HIZLI ÜRÜN EKLE MODALI ============ -->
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

    // Cari seçildiğinde bakiye + limit bilgisini göster
    function fmtMoney(n) {
        return (n || 0).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function cariBakiyeGuncelle() {
        var sel = document.getElementById('cariSelect');
        var opt = sel.options[sel.selectedIndex];
        var bilgi = document.getElementById('cariBakiyeBilgi');
        if (!opt || !opt.value) { bilgi.style.display = 'none'; return; }
        var bakiye = parseFloat(opt.dataset.bakiye || 0);
        var limit = parseFloat(opt.dataset.limit || 0);
        var vade = parseInt(opt.dataset.vade || 0);

        var html = '';
        if (bakiye > 0) {
            html += '<span class="badge bg-danger">Borç: ' + fmtMoney(bakiye) + ' ₺</span> ';
        } else if (bakiye < 0) {
            html += '<span class="badge bg-info">Alacaklı: ' + fmtMoney(Math.abs(bakiye)) + ' ₺</span> ';
        } else {
            html += '<span class="badge bg-secondary">Bakiye sıfır</span> ';
        }
        if (limit > 0) {
            var dolu = Math.max(0, Math.min(100, (bakiye / limit) * 100));
            var renk = dolu >= 100 ? 'danger' : (dolu >= 80 ? 'warning' : 'success');
            html += '<span class="badge bg-' + renk + '">Limit: ' + fmtMoney(limit) + ' ₺ ('+ dolu.toFixed(0) +'% dolu)</span> ';
        }
        if (vade > 0) {
            html += '<span class="badge bg-dark">Vade: ' + vade + ' gün</span>';
        }
        bilgi.innerHTML = html;
        bilgi.style.display = 'block';
    }
    $('#cariSelect').on('change', cariBakiyeGuncelle);
    $('#urunArama').on('select2:select', function(){ $('#eklemeMiktar').focus().select(); });
    $('#eklemeMiktar').on('keypress', function(e) { if (e.which===13) { e.preventDefault(); urunEkle(); } });

    // Ödeme tipine göre kasa seçim alanını göster/gizle
    function kasaSecimGuncelle() {
        var ot = document.getElementById('odemeTipi').value;
        var wrap = document.getElementById('kasaSecimWrap');
        if (ot === 'acik_hesap') {
            wrap.style.display = 'none';
        } else {
            wrap.style.display = '';
            // Ödeme tipine uygun kasayı vurgula (otomatik seçilecek olan)
            var tipMap = { 'nakit': 'nakit', 'kart': 'kart', 'havale': 'banka' };
            var hedef = tipMap[ot];
            var sel = document.getElementById('kasaSelect');
            for (var i = 0; i < sel.options.length; i++) {
                var opt = sel.options[i];
                if (opt.dataset.tip === hedef) {
                    opt.style.fontWeight = 'bold';
                } else {
                    opt.style.fontWeight = '';
                }
            }
        }
    }
    $('#odemeTipi').on('change', kasaSecimGuncelle);
    kasaSecimGuncelle();

    // Araç markası zorunluluğu — seçilene kadar ürün ekleme alanı kilitli
    $('#markaSelect').on('change', function() {
        this.classList.remove('is-invalid');
        markaKilidiGuncelle();
    });
    markaKilidiGuncelle();
});

// ============================================================
// BARKOD OKUYUCU SİSTEMİ
// USB barkod okuyucular klavye gibi çalışır:
// - Inputa odakta okutulan barkod karakter karakter "yazılır"
// - Sonunda Enter tuşu basılır (otomatik)
//
// UX İyileştirmesi:
// - İlk açılışta focus barkod inputuna
// - Ama KULLANICI başka yere geçerse OTOMATİK FOCUS GERİ DÖNMEZ
// - Yerine: Görsel gösterge + F2 klavye kısayolu ile hızlı geçiş
// ============================================================
$(document).ready(function() {
    var $barkodInput = $('#barkodInput');

    // Sayfa açılır açılmaz barkod inputuna focus (sadece 1 kez)
    setTimeout(function() { $barkodInput.focus(); }, 200);

    // Enter tuşu basıldığında barkod işle
    $barkodInput.on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            var barkod = $(this).val().trim();
            if (barkod.length < 3) {
                $(this).val('').focus();
                return;
            }
            barkodIleEkle(barkod);
            $(this).val('').focus();
        }
    });

    // Barkod inputu odaklıyken görsel gösterge
    $barkodInput.on('focus', function() {
        $(this).closest('.input-group').addClass('barkod-aktif');
    }).on('blur', function() {
        $(this).closest('.input-group').removeClass('barkod-aktif');
    });

    // === F2 KLAVYE KISAYOLU — HIZLI BARKOD MODA GEÇ ===
    $(document).on('keydown', function(e) {
        // F2 tuşu: barkod inputuna hızlı odaklan
        if (e.which === 113) { // F2
            e.preventDefault();
            $barkodInput.focus().select();
        }
        // ESC: barkod inputundan çık (ürün arama ile aynı işlev)
        if (e.which === 27 && document.activeElement === $barkodInput[0]) {
            $barkodInput.val('').blur();
        }
    });
});

/**
 * Barkod ile ürünü bul ve ekle (veya adet artır)
 */
function barkodIleEkle(barkod) {
    if (!markaSeciliMi()) { markaUyar(); return; }
    // 1. Önce mevcut kalemler arasında bu barkod var mı bak?
    var bulunduMu = false;
    $('.kalem-card').each(function() {
        var $card = $(this);
        var urunId = $card.find('input[name="urun_id[]"]').val();
        if (!urunId) return; // manuel kalem
        // urunListesi'nden id ile barkodu bul
        var $opt = $('#urunArama option[value="' + urunId + '"]');
        if ($opt.length && $opt.data('barkod') == barkod) {
            // Adet 1 artır
            var $miktarInput = $card.find('input[name="miktar[]"]');
            var yeniMiktar = (parseFloat($miktarInput.val()) || 0) + 1;
            $miktarInput.val(yeniMiktar).trigger('input');
            $card.css('background', '#d1e7dd').delay(400).queue(function(n) {
                $(this).css('background', ''); n();
            });
            barkodSesUyari('artirildi');
            bulunduMu = true;
            return false; // each döngüsünü kır
        }
    });

    if (bulunduMu) return;

    // 2. Yeni ürün — urunListesi'nden barkodla bul
    var bulunan = null;
    $('#urunArama option').each(function() {
        var $opt = $(this);
        if ($opt.data('barkod') == barkod) {
            bulunan = $opt;
            return false;
        }
    });

    if (bulunan) {
        kalemEkle({
            id: bulunan.val(),
            kod: bulunan.data('kod'),
            ad: bulunan.data('ad'),
            birim: bulunan.data('birim'),
            fiyat: bulunan.data('fiyat'),
            alis: bulunan.data('alis'),
            kdv: bulunan.data('kdv'),
            stok: bulunan.data('stok'),
            miktar: 1
        });
        barkodSesUyari('eklendi');
    } else {
        // Bulunamadı — uyarı + "yeni ürün ekle" kısayolu
        barkodSesUyari('hata');
        var $alert = $('<div class="alert alert-warning alert-dismissible position-fixed" style="top:20px;right:20px;z-index:9999;box-shadow:0 4px 20px rgba(0,0,0,0.2);max-width:340px;">' +
            '<i class="fas fa-exclamation-triangle"></i> <strong>Barkod bulunamadı:</strong> <code>' + barkod + '</code>' +
            '<div class="mt-2"><button type="button" class="btn btn-sm btn-primary" id="barkodYeniUrunBtn"><i class="fas fa-bolt"></i> Yeni ürün olarak ekle</button></div>' +
            '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
            '</div>');
        $('body').append($alert);
        $alert.find('#barkodYeniUrunBtn').on('click', function() {
            $alert.remove();
            hizliUrunAc(barkod);
        });
        setTimeout(function() { $alert.fadeOut(500, function() { $(this).remove(); }); }, 8000);
    }
}

/**
 * Basit ses uyarısı (Web Audio API ile bip sesi)
 */
function barkodSesUyari(tip) {
    try {
        var ctx = new (window.AudioContext || window.webkitAudioContext)();
        var osc = ctx.createOscillator();
        var gain = ctx.createGain();
        osc.connect(gain); gain.connect(ctx.destination);
        var freq = tip === 'hata' ? 200 : (tip === 'artirildi' ? 1000 : 800);
        var sure = tip === 'hata' ? 0.3 : 0.1;
        osc.frequency.value = freq;
        gain.gain.setValueAtTime(0.1, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + sure);
        osc.start(); osc.stop(ctx.currentTime + sure);
    } catch(e) {}
}

// ============================================================
// ARAÇ MARKASI ZORUNLULUĞU
// Marka seçilmeden ürün/kalem eklenemez.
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
function markaKilidiGuncelle() {
    var acik = markaSeciliMi();
    var kart = document.getElementById('urunEkleKart');
    var barkod = document.getElementById('barkodInput');
    if (kart) {
        kart.style.opacity = acik ? '' : '0.55';
        kart.style.pointerEvents = acik ? '' : 'none';
    }
    if (barkod) barkod.disabled = !acik;
    var uyari = document.getElementById('markaKilitUyari');
    if (uyari) uyari.style.display = acik ? 'none' : '';
}

function urunEkle() {
    if (!markaSeciliMi()) { markaUyar(); return; }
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
    if (!markaSeciliMi()) { markaUyar(); return; }
    kalemEkle({ id:'', kod:'', ad:'', birim:'Adet', fiyat:0, kdv:0, stok:'-', miktar:1, manuel:true });
}

// ============================================================
// HIZLI ÜRÜN EKLEME
// ============================================================
var HU = {
    url: '<?= url('api_urun_hizli_ekle') ?>',
    modal: null
};

function hizliUrunAc(barkodOn) {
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
    if (barkodOn) document.getElementById('hu_barkod').value = barkodOn;
    if (!HU.modal) HU.modal = new bootstrap.Modal(document.getElementById('hizliUrunModal'));
    HU.modal.show();
    setTimeout(function(){ document.getElementById('hu_ad').focus(); }, 300);
}

function huMarjHesap(kaynak) {
    var alis  = parseFloat(document.getElementById('hu_alis').value) || 0;
    var marj  = parseFloat(document.getElementById('hu_marj').value);
    var satis = parseFloat(document.getElementById('hu_satis').value) || 0;

    if (kaynak === 'satis') {
        // Satış elle yazıldı → marj alanını güncelle (maliyet üzeri)
        if (alis > 0) {
            marj = (satis - alis) / alis * 100;
            document.getElementById('hu_marj').value = marj.toFixed(1);
        }
    } else {
        // alış veya marj değişti → satışı hesapla (marj boş değilse)
        if (!isNaN(marj) && alis > 0) {
            satis = alis * (1 + marj / 100);
            document.getElementById('hu_satis').value = satis.toFixed(2);
        }
    }

    // Bilgi satırı: gerçek marj (satıştan) + birim kâr
    var birimKar = satis - alis;
    var gercekMarj = satis > 0 ? (birimKar / satis * 100) : 0;
    document.getElementById('hu_marjBilgi').textContent =
        'Birim kâr: ' + birimKar.toLocaleString('tr-TR',{minimumFractionDigits:2}) + ' ₺  ·  ' +
        'Satıştan marj: %' + gercekMarj.toFixed(1);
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

        // Ürünü arama select'ine ekle (sonraki aramalar + barkod için)
        var opt = new Option(u.kod + ' - ' + u.ad + ' | Stok: ' + u.miktar, u.id, false, false);
        opt.dataset.kod = u.kod; opt.dataset.ad = u.ad; opt.dataset.birim = u.birim;
        opt.dataset.fiyat = u.satis_fiyat; opt.dataset.alis = u.alis_fiyat; opt.dataset.kdv = u.kdv_orani;
        opt.dataset.raf = ''; opt.dataset.aciklama = ''; opt.dataset.barkod = u.barkod; opt.dataset.stok = u.miktar;
        document.getElementById('urunArama').appendChild(opt);

        // Fişe kalem olarak ekle
        kalemEkle({
            id: u.id, kod: u.kod, ad: u.ad, birim: u.birim,
            fiyat: u.satis_fiyat, alis: u.alis_fiyat, kdv: u.kdv_orani, stok: u.miktar, miktar: 1
        });
        barkodSesUyari('eklendi');
        HU.modal.hide();
    })
    .catch(function(e){
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-plus"></i> Oluştur ve Fişe Ekle';
        $hata.textContent = 'Sunucu hatası: ' + e.message; $hata.classList.remove('d-none');
    });
}

function huBuyukHarfeCevir(el) {
    var start = el.selectionStart, end = el.selectionEnd;
    var buyuk = el.value.toLocaleUpperCase('tr-TR');
    if (buyuk !== el.value) {
        el.value = buyuk;
        if (start !== null) el.setSelectionRange(start, end);
    }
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

function kalemEkle(u) {
    kalemIndex++;
    document.getElementById('bosUyari').style.display = 'none';
    var manuel = !u.id;
    var stokSayi = (!manuel && u.stok !== '-' && u.stok !== '' && u.stok != null && !isNaN(parseFloat(u.stok))) ? parseFloat(u.stok) : null;
    var html = `
    <div class="kalem-card" id="kalem_${kalemIndex}" data-stok="${stokSayi === null ? '' : stokSayi}">
        <span class="kalem-no">${kalemIndex}</span>
        <button type="button" class="btn btn-sm btn-outline-danger kalem-sil-btn" onclick="kalemSil(${kalemIndex})"><i class="fas fa-times"></i></button>
        <input type="hidden" name="urun_id[]" value="${u.id||''}">
        <div class="row g-2">
            <div class="col-md-3">
                <label class="form-label small text-muted mb-0">${manuel ? 'Ürün/Hizmet Adı (Manuel)' : 'Ürün'}</label>
                <div class="input-group input-group-sm">
                    ${manuel ? '<span class="input-group-text bg-warning text-dark" title="Stoksuz manuel kalem"><i class="fas fa-pen"></i></span>' : '<span class="input-group-text bg-success text-white">' + u.kod + '</span>'}
                    <input type="text" name="urun_ad[]" class="form-control" value="${(u.ad||'').toLocaleUpperCase('tr-TR').replace(/"/g,'&quot;')}" ${manuel ? 'placeholder="Stoksuz kalem adı yazın..."' : 'readonly'} required>
                </div>
                ${manuel ? '<small class="text-warning"><i class="fas fa-info-circle"></i> Stok hareketi oluşturulmayacak</small>' : '<small class="text-muted">Stok: <strong>' + u.stok + '</strong></small> <small class="stok-uyari text-danger fw-bold ms-1"></small>' + (u.marka ? ' <small class="badge bg-info text-dark">' + u.marka + '</small>' : '')}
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
                <input type="number" name="maliyet[]" class="form-control form-control-sm hesapla kalem-maliyet" step="0.01" min="0" value="${(u.alis!=null && u.alis!=='') ? u.alis : 0}" title="Alış maliyeti (KDV hariç)">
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
                <input type="number" name="indirim_orani[]" class="form-control form-control-sm hesapla" step="0.01" min="0" max="100" value="0">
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
        // Manuel kalem eklendi → ürün adına odaklan
        var yeniKalem = document.getElementById('kalem_' + kalemIndex);
        var nameInput = yeniKalem.querySelector('input[name="urun_ad[]"]');
        if (nameInput) nameInput.focus();
    }
}

function kalemSil(i) {
    var el = document.getElementById('kalem_' + i);
    if (el) { el.remove(); hesapla();
        if (document.querySelectorAll('.kalem-card').length === 0) {
            document.getElementById('bosUyari').style.display = 'block';
        }
    }
}

function hesapla() {
    var ara=0, kdv=0, ind=0, sayi=0, maliyetTop=0, karTop=0;

    // Aynı ürün birden fazla satırdaysa toplam miktarı stokla karşılaştır
    var urunToplamMiktar = {};
    document.querySelectorAll('.kalem-card').forEach(function(c) {
        var uid = (c.querySelector('input[name="urun_id[]"]').value || '').trim();
        if (!uid) return;
        var m = parseFloat(c.querySelector('input[name="miktar[]"]').value) || 0;
        urunToplamMiktar[uid] = (urunToplamMiktar[uid] || 0) + m;
    });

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

        // Kâr = KDV hariç net satış - (miktar x birim maliyet)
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

        // Stok yeterlilik uyarısı (stoklu kalemler)
        var uyariEl = c.querySelector('.stok-uyari');
        if (uyariEl) {
            var stokStr = c.getAttribute('data-stok');
            var uid = (c.querySelector('input[name="urun_id[]"]').value || '').trim();
            if (stokStr !== '' && stokStr !== null && uid) {
                var stok = parseFloat(stokStr);
                var istenen = urunToplamMiktar[uid] || m;
                if (istenen > stok) {
                    uyariEl.textContent = '⚠ Stok yetersiz! (eldeki: ' + stok.toLocaleString('tr-TR') + ')';
                } else {
                    uyariEl.textContent = '';
                }
            }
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
</script>
