<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`satis_fiyat`,`alis_fiyat`,`kdv_orani`,`miktar`,`raf_kodu`,`aciklama`,`barkod` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

$gecerliTipler = ['satis','alis','iade_satis','iade_alis'];

// Stoksuz manuel kalem girişi açık mı? (Yönetim > Firma Ayarları — tüm fatura tipleri)
$manuelKalemAktif = faturaManuelKalemAktifMi();

// Hızlı ürün ekleme modalı için kategoriler + sıradaki otomatik kod
$kategoriListesi = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$sonrakiStokKodu = yeniStokKodu($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // === ÇİFT KAYIT KORUMASI ===
    if (function_exists('checkIdempotency') && !checkIdempotency()) {
        setFlash('warning', '<i class="fas fa-shield-alt"></i> Bu form daha önce gönderildi. Mükerrer kayıt önlendi.');
        redirectTo('faturalar');
    }

    $fatura_tipi = $_POST['fatura_tipi'] ?? 'satis';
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

    // Manuel kalem kapalıysa: stok kartı seçilmemiş (urun_id boş) dolu satır kabul edilmez
    $manuelIhlal = false;
    if (!$manuelKalemAktif) {
        foreach ($urun_adlar as $i => $ad) {
            if (trim((string)$ad) !== '' && empty($urun_ids[$i])) { $manuelIhlal = true; break; }
        }
    }

    if (!$cari_id || !$tarih || count($urun_adlar) == 0) {
        $hata = 'Cari, tarih ve en az bir kalem gereklidir!';
    } elseif ($manuelIhlal) {
        $hata = 'Stoksuz manuel kalem girişi devre dışı. Tüm kalemleri stok listesinden seçin; stokta yoksa "Hızlı Ürün Ekle" ile kart açın.';
    } else {
        // DUPLICATE KORUMASI — son 30 sn aynı cariye fatura kesilmiş mi?
        try {
            $dupCheck = $db->prepare("SELECT id, fatura_no FROM `faturalar` WHERE cari_id = ? AND fatura_tipi = ? AND durum = 'aktif' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 SECOND) ORDER BY created_at DESC LIMIT 1");
            $dupCheck->execute([$cari_id, $fatura_tipi]);
            $dup = $dupCheck->fetch();
            if ($dup) {
                setFlash('warning', '<i class="fas fa-shield-alt"></i> 30 saniye içinde bu cariye ' . htmlspecialchars($fatura_tipi) . ' faturası kesilmiş (' . htmlspecialchars($dup['fatura_no']) . '). Mükerrer kayıt önlendi.');
                redirectTo('faturalar');
            }
        } catch (Exception $e) {}

        try {
            $db->beginTransaction();

            $fatura_no = generateFaturaNo($db, $fatura_tipi);
            $ara_toplam = 0; $kdv_toplam = 0; $indirim_toplam = 0;
            $maliyetEtkilenen = []; // alış girişinde ağırlıklı ortalama maliyeti güncellenecek ürünler

            $stmt = $db->prepare("INSERT INTO `faturalar` (`fatura_no`,`fatura_tipi`,`cari_id`,`tarih`,`vade_tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$fatura_no, $fatura_tipi, $cari_id, $tarih, $vade_tarih, $aciklama, $_SESSION['user_id']]);
            $fatura_id = $db->lastInsertId();

            for ($i = 0; $i < count($urun_adlar); $i++) {
                $uAd = trim($urun_adlar[$i]);
                if (!$uAd) continue;

                $uId = !empty($urun_ids[$i]) ? safeInt($urun_ids[$i]) : null;
                $uMiktar = safeFloat($miktarlar[$i] ?? 0);
                $uBirim  = clean($birimler[$i] ?? 'Adet');
                $uFiyat  = safeFloat($birim_fiyatlar[$i] ?? 0);
                $uKdv    = safeFloat($kdv_oranlari[$i] ?? 0);
                $uIndOran= safeFloat($indirim_oranlari[$i] ?? 0);

                if ($uMiktar <= 0) continue;

                $satir_toplam = $uMiktar * $uFiyat;
                $indirim_tutar = $satir_toplam * $uIndOran / 100;
                $net_tutar = $satir_toplam - $indirim_tutar;
                $kdv_tutar = $net_tutar * $uKdv / 100;
                $kalem_toplam = $net_tutar + $kdv_tutar;

                $ara_toplam += $net_tutar;
                $kdv_toplam += $kdv_tutar;
                $indirim_toplam += $indirim_tutar;

                $db->prepare("INSERT INTO `fatura_kalemler` (`fatura_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$fatura_id, $uId, clean($uAd), $uMiktar, $uBirim, $uFiyat, $uKdv, $kdv_tutar, $uIndOran, $indirim_tutar, $kalem_toplam]);

                // Stok hareket yönü:
                // satis      -> stok düş (çıkış)
                // alis       -> stok artar (giriş)
                // iade_satis -> Müşteri ürünü iade etti -> stok artar (giriş)
                // iade_alis  -> Tedarikçiye iade -> stok düşer (çıkış)
                if ($uId) {
                    if (in_array($fatura_tipi, ['satis','iade_alis'], true)) {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                        $hTip = 'cikis';
                        $hBirimFiyat = $uFiyat;
                    } else {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")->execute([$uMiktar, $uId]);
                        $hTip = 'giris';
                        // Giriş (maliyet) hareketine indirim düşülmüş net birim fiyatı yaz — KDV hariç gerçek birim maliyet
                        $hBirimFiyat = $uMiktar > 0 ? round($net_tutar / $uMiktar, 2) : $uFiyat;
                        if ($fatura_tipi === 'alis') $maliyetEtkilenen[] = $uId;
                    }
                    $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`fatura_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
                        ->execute([$uId, $fatura_id, $hTip, $uMiktar, $hBirimFiyat, $tarih, 'Fatura: '.$fatura_no, $_SESSION['user_id']]);
                }
            }

            // Alış faturası → etkilenen ürünlerin ağırlıklı ortalama maliyetini yeniden hesapla
            if ($maliyetEtkilenen) {
                stokMaliyetYenidenHesaplaCoklu($db, $maliyetEtkilenen);
            }

            $genel_toplam = $ara_toplam + $kdv_toplam;

            $db->prepare("UPDATE `faturalar` SET `ara_toplam`=?, `kdv_toplam`=?, `indirim_toplam`=?, `genel_toplam`=? WHERE `id`=?")
                ->execute([$ara_toplam, $kdv_toplam, $indirim_toplam, $genel_toplam, $fatura_id]);

            // Cari hareket yönü:
            // satis      -> cari borçlanır (BORÇ)
            // alis       -> bize borçlu olduğumuz fatura (ALACAK)
            // iade_satis -> Müşteriye para/alacak iadesi (ALACAK)
            // iade_alis  -> Tedarikçiden para iadesi (BORÇ azaltıcı: yine BORÇ kaydı eksi yön)
            if ($fatura_tipi === 'satis') {
                $borc = $genel_toplam; $alacak = 0; $blTipi = 'Satış Faturası';
            } elseif ($fatura_tipi === 'alis') {
                $borc = 0; $alacak = $genel_toplam; $blTipi = 'Alış Faturası';
            } elseif ($fatura_tipi === 'iade_satis') {
                $borc = 0; $alacak = $genel_toplam; $blTipi = 'Satış İade Faturası';
            } else { // iade_alis
                $borc = $genel_toplam; $alacak = 0; $blTipi = 'Alış İade Faturası';
            }

            $db->prepare("INSERT INTO `hareketler` (`cari_id`,`fatura_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$cari_id, $fatura_id, $tarih, $fatura_no, $blTipi, $aciklama ?: $blTipi, $borc, $alacak, $_SESSION['user_id']]);

            $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? - ? WHERE `id`=?")
               ->execute([$borc, $alacak, $cari_id]);

            $db->commit();
            logActivity('fatura_olustur', "Fatura: $fatura_no ($fatura_tipi)");
            $mesaj = "Fatura <strong>" . htmlspecialchars($fatura_no) . "</strong> oluşturuldu! <a href='" . url('fatura_goruntule', ['id' => $fatura_id]) . "' class='alert-link'>Görüntüle →</a> &nbsp;|&nbsp; <a href='" . url('fatura_duzenle', ['id' => $fatura_id]) . "' class='alert-link'>Düzenle</a>";
            setFlash('success', $mesaj);
            redirectTo('fatura_olustur');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">

<style>
    .select2-container { width: 100% !important; }
    .select2-container .select2-selection--single { height: 32px; font-size: 13px; }
    .kalem-card { background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 8px; padding: 12px; margin-bottom: 10px; position: relative; }
    .kalem-card:hover { border-color: #86b7fe; }
    .kalem-no { position: absolute; top: -8px; left: 10px; background: #0d6efd; color: white; border-radius: 50%; width: 22px; height: 22px; text-align: center; font-size: 11px; line-height: 22px; }
    .kalem-sil-btn { position: absolute; top: 5px; right: 5px; }
    .urun-stok-badge { font-size: 11px; padding: 2px 6px; }
    .ozet-kutu { background: linear-gradient(135deg, #1e3a5f, #2c5f8a); color: white; border-radius: 12px; padding: 20px; }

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
        <form method="POST" id="faturaForm">
             <?= csrfField() ?>
             <?= function_exists('idempotencyField') ? idempotencyField() : '' ?>
             <?= function_exists('formTimestampField') ? formTimestampField() : '' ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Fatura Tipi *</label>
                    <select name="fatura_tipi" id="faturaTipi" class="form-select" required onchange="faturaTipiDegisti()">
                        <option value="satis">📤 Satış Faturası</option>
                        <option value="alis">📥 Alış Faturası</option>
                        <option value="iade_satis">↩️ Satış İade Faturası</option>
                        <option value="iade_alis">↪️ Alış İade Faturası</option>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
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
                    <label class="form-label fw-bold">Vade Tarihi</label>
                    <input type="date" name="vade_tarih" class="form-control">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Açıklama</label>
                <input type="text" name="aciklama" class="form-control" placeholder="Fatura açıklaması..." maxlength="500">
            </div>

            <hr>

            <div class="card bg-light mb-3 urun-ekle-sticky">
                <div class="card-body">
                    <h6 class="mb-3"><i class="fas fa-search"></i> Ürün Ara ve Ekle
                        <small class="text-muted ms-2" style="font-size:11px;">📌 Sayfa kayarken sabit kalır</small>
                    </h6>
                    <div class="row">
                        <div class="col-md-8">
                            <select id="urunArama" class="form-select">
                                <option value="">Ürün adı, kodu, raf kodu veya barkod ile arayın...</option>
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
                                        <?= htmlspecialchars($u['kod']) ?> <?= $u['raf_kodu'] ? '['.htmlspecialchars($u['raf_kodu']).']' : '' ?> - <?= htmlspecialchars($u['ad']) ?> | Stok: <?= $u['miktar'] ?> <?= htmlspecialchars($u['birim']) ?>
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
                        <button type="button" class="btn btn-primary btn-sm" onclick="hizliUrunAc()"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</button>
                        <small class="text-muted ms-2">Stokta yoksa yeni kart oluştur ve faturaya ekle</small>
                        <?php if ($manuelKalemAktif): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm ms-2" onclick="manuelKalemEkle()">
                            <i class="fas fa-pen"></i> Manuel Kalem Ekle (Stokta olmayan)
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <h5 class="mb-3"><i class="fas fa-list"></i> Fatura Kalemleri <span class="badge bg-primary" id="kalemSayisi">0</span></h5>

            <div id="kalemContainer">
                <div class="text-center text-muted py-4" id="bosUyari">
                    <i class="fas fa-inbox fa-3x mb-2"></i>
                    <p>Henüz ürün eklenmedi. Yukarıdan ürün arayıp ekleyin.</p>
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
                <button type="submit" class="btn btn-success btn-lg" id="kaydetBtn" disabled>
                    <i class="fas fa-save"></i> Faturayı Kaydet
                </button>
                <a href="<?= url('faturalar') ?>" class="btn btn-secondary btn-lg">İptal</a>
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
              <?php foreach (['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'] as $b): ?>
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
            <small class="text-muted" id="hu_bilgi"></small>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
        <button type="button" class="btn btn-primary" id="hu_kaydet"><i class="fas fa-plus"></i> Oluştur ve Faturaya Ekle</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
let kalemIndex = 0;

$(document).ready(function() {
    $('#urunArama').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Ürün ara... (birden fazla kelime, sırasız — örn: \'r9 balata\' veya \'balata ön\')',
        allowClear: true,
        language: {
            // Bulunamadı → aranan metinle "Hızlı Ürün Ekle" kısayolu
            // (select2 açılır listesi mousedown olayını belgeye iletmez → olay doğrudan butona bağlanır)
            noResults: function() {
                var $m = $('<span>Ürün bulunamadı. <button type="button" class="btn btn-sm btn-primary ms-2 hu-bulunamadi-btn"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</button></span>');
                $m.find('button').on('mousedown', function(e) {
                    e.preventDefault(); e.stopPropagation();
                    var terim = ($('.select2-container--open .select2-search__field').val() || '').trim();
                    $('#urunArama').select2('close');
                    hizliUrunAc(terim);
                });
                return $m;
            },
            searching: function() { return "Aranıyor..."; }
        },
        templateResult: formatUrun,
        templateSelection: formatUrunSecim,
        matcher: urunMatcher
    });

    $('#cariSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara...',
        allowClear: true
    });

    $('#urunArama').on('select2:select', function() {
        $('#eklemeMiktar').focus().select();
    });

    $('#eklemeMiktar').on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            stokUrunEkle();
        }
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
    var el = urun.element;
    var $el = $(el);
    var kod = $el.data('kod');
    var ad  = $el.data('ad');
    var stok= $el.data('stok');
    var birim=$el.data('birim');
    var raf = $el.data('raf') || '';
    var aciklama = $el.data('aciklama') || '';
    var satis = parseFloat($el.data('satis')).toLocaleString('tr-TR', {minimumFractionDigits:2});
    var alis  = parseFloat($el.data('alis')).toLocaleString('tr-TR', {minimumFractionDigits:2});
    var stokClass = stok > 0 ? 'bg-success' : 'bg-danger';

    return $(
        '<div>' +
            '<div class="d-flex justify-content-between align-items-center">' +
                '<div><strong>' + kod + '</strong>' + (raf ? ' <span class="badge bg-dark">Raf: ' + raf + '</span>' : '') + ' - ' + ad + '</div>' +
                '<div>' +
                    '<span class="badge ' + stokClass + ' urun-stok-badge me-1">Stok: ' + stok + ' ' + birim + '</span>' +
                    '<span class="badge bg-info urun-stok-badge">S: ' + satis + '₺</span> ' +
                    '<span class="badge bg-warning text-dark urun-stok-badge">A: ' + alis + '₺</span>' +
                '</div>' +
            '</div>' +
            (aciklama ? '<small class="text-muted">' + aciklama + '</small>' : '') +
        '</div>'
    );
}

function formatUrunSecim(urun) {
    if (!urun.id) return urun.text;
    var $el = $(urun.element);
    return $el.data('kod') + (($el.data('raf')) ? ' ['+$el.data('raf')+']' : '') + ' - ' + $el.data('ad');
}

function stokUrunEkle() {
    var sel = document.getElementById('urunArama');
    var opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) { alert('Lütfen bir ürün seçin!'); return; }

    var miktar = parseFloat(document.getElementById('eklemeMiktar').value) || 1;
    var tip = document.getElementById('faturaTipi').value;
    // alış ve alış iadesinde alış fiyatı; satış ve satış iadesinde satış fiyatı
    var fiyat = (tip === 'alis' || tip === 'iade_alis') ? opt.dataset.alis : opt.dataset.satis;

    // Mükerrer ürün kontrolü — zaten listedeyse yeni satır açma, miktarı artır
    if (window.mukerrerKalemKontrol && mukerrerKalemKontrol(opt.value, miktar, { recalc: hesaplaToplamlar })) {
        $('#urunArama').val(null).trigger('change');
        document.getElementById('eklemeMiktar').value = 1;
        $('#urunArama').select2('open');
        return;
    }

    kalemEkle({
        id: opt.value, kod: opt.dataset.kod, ad: opt.dataset.ad, birim: opt.dataset.birim,
        fiyat: fiyat, kdv: opt.dataset.kdv, stok: opt.dataset.stok, miktar: miktar
    });

    $('#urunArama').val(null).trigger('change');
    document.getElementById('eklemeMiktar').value = 1;
    $('#urunArama').select2('open');
}

var MANUEL_KALEM_AKTIF = <?= $manuelKalemAktif ? 'true' : 'false' ?>;
function manuelKalemEkle() {
    if (!MANUEL_KALEM_AKTIF) { alert('Stoksuz manuel kalem girişi kapalı. Ürünü stoktan seçin veya "Hızlı Ürün Ekle" kullanın.'); return; }
    kalemEkle({ id:'', kod:'', ad:'', birim:'Adet', fiyat:0, kdv:0, stok:'-', miktar:1 });
}

// ============================================================
// HIZLI ÜRÜN EKLEME (ortak API: api_urun_hizli_ekle → urunOlustur)
// ============================================================
var HU = {
    url: '<?= url('api_urun_hizli_ekle') ?>',
    modal: null
};

// Alış faturası ve satış iadesi stoğu ZATEN artırır → açılış stoğu girilirse çift sayılır.
function huStokGirisliTip() {
    var tip = document.getElementById('faturaTipi').value;
    return tip === 'alis' || tip === 'iade_satis';
}

function hizliUrunAc(adOn) {
    document.getElementById('hizliUrunHata').classList.add('d-none');
    ['hu_ad','hu_kod','hu_barkod','hu_raf','hu_marj'].forEach(function(id){ document.getElementById(id).value = ''; });
    document.getElementById('hu_kategori').value = '';
    document.getElementById('hu_birim').value = 'Adet';
    document.getElementById('hu_kdv').value = '20';
    document.getElementById('hu_alis').value = '0';
    document.getElementById('hu_satis').value = '0';
    document.getElementById('hu_miktar').value = '0';
    document.getElementById('hu_min').value = '0';
    document.getElementById('hu_marjBilgi').textContent = '';
    if (adOn) document.getElementById('hu_ad').value = adOn.toLocaleUpperCase('tr-TR');

    var miktarEl = document.getElementById('hu_miktar');
    var bilgi = document.getElementById('hu_bilgi');
    if (huStokGirisliTip()) {
        miktarEl.disabled = true;
        bilgi.innerHTML = '<i class="fas fa-info-circle"></i> Ürün kartı <strong>0 stokla</strong> açılır ve faturaya 1 adet eklenir; miktarı faturada düzeltin. ' +
            'Stok, fatura kaydedilince fatura miktarı kadar artar (açılış stoğu girilmez, çift sayılmasın diye).';
    } else {
        miktarEl.disabled = false;
        bilgi.innerHTML = '<i class="fas fa-info-circle"></i> Ürün stok kartı olarak kaydedilir ve faturaya 1 adet eklenir. ' +
            'Eldeki miktar 0 bırakılırsa fatura kaydında stok eksiye düşer (sonra alış faturasıyla düzeltirsiniz).';
    }

    if (!HU.modal) HU.modal = new bootstrap.Modal(document.getElementById('hizliUrunModal'));
    HU.modal.show();
    setTimeout(function(){ document.getElementById(adOn ? 'hu_alis' : 'hu_ad').focus(); }, 300);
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
    if (btn.disabled) return;
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Kaydediliyor...';

    var tokenEl = document.querySelector('#faturaForm input[name="csrf_token"]');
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
        miktar: huStokGirisliTip() ? 0 : (parseFloat(document.getElementById('hu_miktar').value) || 0),
        min_miktar: parseFloat(document.getElementById('hu_min').value) || 0
    };

    fetch(HU.url, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(payload)
    })
    .then(function(r){ return r.json(); })
    .then(function(data){
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-plus"></i> Oluştur ve Faturaya Ekle';
        if (!data.ok) { $hata.textContent = data.hata || 'Bilinmeyen hata'; $hata.classList.remove('d-none'); return; }
        var u = data.urun;

        // Ürünü arama listesine ekle (sonraki aramalar + fatura tipi değişiminde fiyat güncelleme için)
        var opt = new Option(u.kod + ' - ' + u.ad + ' | Stok: ' + u.miktar + ' ' + u.birim, u.id, false, false);
        opt.dataset.kod = u.kod; opt.dataset.ad = u.ad; opt.dataset.birim = u.birim;
        opt.dataset.satis = u.satis_fiyat; opt.dataset.alis = u.alis_fiyat; opt.dataset.kdv = u.kdv_orani;
        opt.dataset.raf = payload.raf_kodu; opt.dataset.aciklama = ''; opt.dataset.barkod = u.barkod || ''; opt.dataset.stok = u.miktar;
        document.getElementById('urunArama').appendChild(opt);

        var tip = document.getElementById('faturaTipi').value;
        var fiyat = (tip === 'alis' || tip === 'iade_alis') ? u.alis_fiyat : u.satis_fiyat;
        kalemEkle({
            id: u.id, kod: u.kod, ad: u.ad, birim: u.birim,
            fiyat: fiyat, kdv: u.kdv_orani, stok: u.miktar, miktar: 1
        });
        HU.modal.hide();
    })
    .catch(function(e){
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-plus"></i> Oluştur ve Faturaya Ekle';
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
        document.getElementById(id).addEventListener('input', urunAdUppercase);
    });
});

function kalemEkle(urun) {
    kalemIndex++;
    document.getElementById('bosUyari').style.display = 'none';

    var html = `
    <div class="kalem-card" id="kalem_${kalemIndex}">
        <span class="kalem-no">${kalemIndex}</span>
        <button type="button" class="btn btn-sm btn-outline-danger kalem-sil-btn" onclick="kalemSil(${kalemIndex})">
            <i class="fas fa-times"></i> Sil
        </button>

        <input type="hidden" name="urun_id[]" value="${urun.id}">

        <div class="row g-2">
            <div class="col-md-4">
                <label class="form-label small text-muted mb-0">Ürün Adı</label>
                <div class="input-group input-group-sm">
                    ${urun.kod ? '<span class="input-group-text bg-primary text-white">' + urun.kod + '</span>' : ''}
                    <input type="text" name="urun_ad[]" class="form-control" value="${(urun.ad||'').toLocaleUpperCase('tr-TR')}" ${urun.id ? 'readonly' : ''} required>
                </div>
                ${urun.stok !== '-' ? '<small class="text-muted">Mevcut stok: <strong>' + urun.stok + ' ' + urun.birim + '</strong></small>' : ''}
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Miktar</label>
                <input type="number" name="miktar[]" class="form-control form-control-sm hesapla" step="0.001" min="0.001" value="${urun.miktar}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">Birim</label>
                <select name="birim[]" class="form-select form-select-sm">
                    ${['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli'].map(b =>
                        '<option' + (b === urun.birim ? ' selected' : '') + '>' + b + '</option>'
                    ).join('')}
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-muted mb-0">Birim Fiyat (₺)</label>
                <input type="number" name="birim_fiyat[]" class="form-control form-control-sm hesapla" step="0.01" min="0" value="${urun.fiyat}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">KDV %</label>
                <select name="kdv_orani[]" class="form-select form-select-sm hesapla">
                    ${[0,1,10,20].map(k =>
                        '<option value="' + k + '"' + (k == urun.kdv ? ' selected' : '') + '>%' + k + '</option>'
                    ).join('')}
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small text-muted mb-0">İnd. %</label>
                <input type="number" name="indirim_orani[]" class="form-control form-control-sm hesapla" step="0.01" min="0" max="100" value="0">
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
    if (el) {
        el.remove();
        hesaplaToplamlar();
        var kalemler = document.querySelectorAll('.kalem-card');
        if (kalemler.length === 0) {
            document.getElementById('bosUyari').style.display = 'block';
            kalemIndex = 0;
        }
        kalemler.forEach(function(k, i) {
            k.querySelector('.kalem-no').textContent = i + 1;
        });
    }
}

function faturaTipiDegisti() {
    var tip = document.getElementById('faturaTipi').value;
    document.querySelectorAll('.kalem-card').forEach(function(card) {
        var urunId = card.querySelector('input[name="urun_id[]"]').value;
        if (urunId) {
            var opt = document.querySelector('#urunArama option[value="' + urunId + '"]');
            if (opt) {
                var fiyat = (tip === 'alis' || tip === 'iade_alis') ? opt.dataset.alis : opt.dataset.satis;
                card.querySelector('input[name="birim_fiyat[]"]').value = fiyat;
            }
        }
    });
    hesaplaToplamlar();
}

function hesaplaToplamlar() {
    var araToplam = 0, topKdv = 0, topIndirim = 0, kalemSayisi = 0;

    document.querySelectorAll('.kalem-card').forEach(function(card) {
        kalemSayisi++;
        var miktar = parseFloat(card.querySelector('input[name="miktar[]"]').value) || 0;
        var fiyat = parseFloat(card.querySelector('input[name="birim_fiyat[]"]').value) || 0;
        var kdvOran = parseFloat(card.querySelector('select[name="kdv_orani[]"]').value) || 0;
        var indOran = parseFloat(card.querySelector('input[name="indirim_orani[]"]').value) || 0;

        var satirTutar = miktar * fiyat;
        var indirim = satirTutar * indOran / 100;
        var net = satirTutar - indirim;
        var kdv = net * kdvOran / 100;
        var toplam = net + kdv;

        araToplam += net; topKdv += kdv; topIndirim += indirim;
        card.querySelector('.satir-toplam').textContent = toplam.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    });

    document.getElementById('araToplam').textContent = araToplam.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    document.getElementById('topKdv').textContent = topKdv.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    document.getElementById('topIndirim').textContent = topIndirim.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    document.getElementById('genelToplam').textContent = (araToplam + topKdv).toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    document.getElementById('kalemSayisi').textContent = kalemSayisi;
    document.getElementById('kaydetBtn').disabled = (kalemSayisi === 0);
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
