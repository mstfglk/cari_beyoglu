<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$hata = '';

$draftId = safeInt($_GET['id'] ?? 0);
$d = $db->prepare("SELECT * FROM `xml_ice_aktar` WHERE `id`=?");
$d->execute([$draftId]);
$draft = $d->fetch();
if (!$draft) { echo '<div class="alert alert-danger">Taslak bulunamadı!</div>'; return; }
if ($draft['durum'] !== 'bekliyor') {
    echo '<div class="alert alert-warning">Bu taslak zaten işlenmiş (durum: ' . htmlspecialchars($draft['durum']) . ').</div>';
    echo '<a href="' . url('alis_fatura_ice_aktar') . '" class="btn btn-secondary">← Listeye Dön</a>';
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } elseif (($_POST['action'] ?? '') === 'reddet') {
        $db->prepare("UPDATE `xml_ice_aktar` SET `durum`='reddedildi' WHERE `id`=? AND `durum`='bekliyor'")->execute([$draftId]);
        logActivity('ice_aktar_reddet', "Taslak #$draftId reddedildi");
        setFlash('success', 'Taslak reddedildi.');
        redirectTo('alis_fatura_ice_aktar');
    } elseif (($_POST['action'] ?? '') === 'onayla') {
        $cariId    = safeInt($_POST['cari_id'] ?? 0);
        $faturaTipi= in_array($_POST['fatura_tipi'] ?? '', array_keys(ICE_AKTAR_FATURA_TIPLERI), true) ? $_POST['fatura_tipi'] : 'alis';
        $tarih     = clean($_POST['fatura_tarih'] ?? date('Y-m-d'));
        $aciklama  = clean(trim($_POST['aciklama'] ?? ''));

        $stokIdArr = $_POST['stok_id'] ?? [];
        $tKodArr   = $_POST['tedarikci_kod'] ?? [];
        $tAdArr    = $_POST['tedarikci_ad'] ?? [];
        $miktarArr = $_POST['miktar'] ?? [];
        $birimArr  = $_POST['birim'] ?? [];
        $fiyatArr  = $_POST['birim_fiyat'] ?? [];
        $kdvArr    = $_POST['kdv_orani'] ?? [];
        $sfGuncelleArr = $_POST['satis_fiyat_guncelle'] ?? [];
        $sfYeniArr     = $_POST['yeni_satis_fiyat'] ?? [];

        $kalemler = [];
        $satisFiyatGuncelle = [];
        for ($i = 0; $i < count($tAdArr); $i++) {
            $sId = safeInt($stokIdArr[$i] ?? 0) ?: null;
            $kalemler[] = [
                'tedarikci_kod' => trim((string)($tKodArr[$i] ?? '')),
                'tedarikci_ad'  => clean(trim((string)($tAdArr[$i] ?? ''))),
                'stok_id'       => $sId,
                'miktar'        => safeFloat($miktarArr[$i] ?? 0),
                'birim'         => clean($birimArr[$i] ?? 'Adet'),
                'birim_fiyat'   => safeFloat($fiyatArr[$i] ?? 0),
                'kdv_orani'     => safeFloat($kdvArr[$i] ?? 0),
            ];
            if ($sId && !empty($sfGuncelleArr[$i])) {
                $yeniFiyat = safeFloat($sfYeniArr[$i] ?? -1);
                if ($yeniFiyat >= 0) $satisFiyatGuncelle[$sId] = $yeniFiyat;
            }
        }

        if (!$cariId) {
            $hata = 'Tedarikçi (cari) seçmelisiniz.';
        } else {
            try {
                $faturaId = iceAktarFaturayaDonustur($db, $draftId, $cariId, $faturaTipi, $tarih, $aciklama, $kalemler, $_SESSION['user_id'], $satisFiyatGuncelle);
                logActivity('ice_aktar_onayla', "Taslak #$draftId → Fatura #$faturaId ({$draft['fatura_no']})" . ($satisFiyatGuncelle ? ' — ' . count($satisFiyatGuncelle) . ' ürünün satış fiyatı güncellendi' : ''));
                setFlash('success', '<i class="fas fa-check-circle"></i> Alış faturası oluşturuldu! <a href="' . url('fatura_goruntule', ['id' => $faturaId]) . '" class="alert-link">Görüntüle →</a>');
                redirectTo('fatura_goruntule', ['id' => $faturaId]);
            } catch (Throwable $e) {
                $hata = $e->getMessage();
                // Kullanıcının girdiği değerleri ekranda koru
                $draft['fatura_tipi'] = $faturaTipi;
                $draft['fatura_tarih'] = $tarih;
                $postAciklama = $aciklama;
                $postKalemOverride = $kalemler;
                $postCariId = $cariId;
            }
        }
    }
}

$kalemler = $db->prepare("SELECT k.*, s.kod AS stok_kod, s.ad AS stok_ad, s.birim AS stok_birim, s.satis_fiyat AS stok_satis_fiyat FROM xml_ice_aktar_kalem k LEFT JOIN stok s ON s.id=k.stok_id WHERE k.xml_ice_aktar_id=? ORDER BY k.satir_no");
$kalemler->execute([$draftId]);
$kalemler = $kalemler->fetchAll();

// POST'tan gelen düzenlemeleri (hata durumunda) satırlara geri uygula
if (!empty($postKalemOverride)) {
    foreach ($kalemler as $i => &$kk) {
        if (isset($postKalemOverride[$i])) {
            $kk['stok_id'] = $postKalemOverride[$i]['stok_id'];
            $kk['miktar'] = $postKalemOverride[$i]['miktar'];
            $kk['birim'] = $postKalemOverride[$i]['birim'];
            $kk['birim_fiyat'] = $postKalemOverride[$i]['birim_fiyat'];
            $kk['kdv_orani'] = $postKalemOverride[$i]['kdv_orani'];
        }
    }
    unset($kk);
}

$cariListesi = $db->query("SELECT `id`,`kod`,`ad`,`vergi_no` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$urunListesi = $db->query("SELECT `id`,`kod`,`ad`,`birim`,`satis_fiyat`,`alis_fiyat`,`kdv_orani`,`miktar`,`raf_kodu` FROM `stok` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();
$kategoriListesi = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$urunMarkalari = $db->query("SELECT `id`,`ad` FROM `urun_markalari` WHERE `is_active`=1 ORDER BY `siralama`,`ad`")->fetchAll();
$fiyatKademeleri = $db->query("SELECT `min_maliyet`,`max_maliyet`,`kar_yuzdesi` FROM `fiyat_kademeleri` WHERE `is_active`=1 ORDER BY `min_maliyet`")->fetchAll();
$sonrakiStokKodu = yeniStokKodu($db);

$eslesmeEtiket = [
    'hafiza_kod'   => ['success', 'Hafızadan (kod)'],
    'hafiza_ad'    => ['success', 'Hafızadan (ad)'],
    'stok_kod'     => ['info', 'Stok koduyla'],
    'ad_benzerlik' => ['warning', 'Benzerlik (kontrol edin)'],
];
?>

<div class="d-flex justify-content-between align-items-start mb-3">
    <div>
        <h4 class="mb-0"><i class="fas fa-file-import text-primary"></i> İçe Aktarım Onayı</h4>
        <small class="text-muted">Kaynak: <?= htmlspecialchars($draft['kaynak_dosya']) ?> · Fatura No: <?= htmlspecialchars($draft['fatura_no'] ?: '—') ?></small>
    </div>
    <a href="<?= url('alis_fatura_ice_aktar') ?>" class="btn btn-outline-secondary btn-sm">← Listeye Dön</a>
</div>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<form method="POST" id="onayForm">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="onayla">

    <div class="card mb-3">
        <div class="card-body">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Tedarikçi (Cari) *</label>
                    <select name="cari_id" id="cariSelect" class="form-select" required>
                        <option value="">Cari Seçin...</option>
                        <?php foreach ($cariListesi as $c): $sel = ($postCariId ?? $draft['cari_id']) == $c['id']; ?>
                            <option value="<?= $c['id'] ?>" <?= $sel ? 'selected' : '' ?>><?= htmlspecialchars($c['kod'] . ' - ' . $c['ad']) ?><?= $c['vergi_no'] ? ' (VKN: ' . htmlspecialchars($c['vergi_no']) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!$draft['cari_id']): ?>
                        <small class="text-danger"><i class="fas fa-exclamation-triangle"></i> VKN <?= htmlspecialchars($draft['tedarikci_vkn'] ?: '—') ?> (<?= htmlspecialchars($draft['tedarikci_unvan'] ?: '') ?>) için eşleşen cari bulunamadı — seçin veya önce yeni cari ekleyin.</small>
                    <?php else: ?>
                        <small class="text-success"><i class="fas fa-check"></i> VKN ile otomatik eşleşti.</small>
                    <?php endif; ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold">Fatura Tipi</label>
                    <select name="fatura_tipi" class="form-select">
                        <?php foreach (ICE_AKTAR_FATURA_TIPLERI as $tk => $tv): ?>
                            <option value="<?= $tk ?>" <?= $draft['fatura_tipi'] === $tk ? 'selected' : '' ?>><?= $tv ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">XML tipi: <?= htmlspecialchars($draft['fatura_tipi_xml'] ?: '—') ?></small>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold">Tarih</label>
                    <input type="date" name="fatura_tarih" class="form-control" value="<?= htmlspecialchars($draft['fatura_tarih'] ?: date('Y-m-d')) ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" maxlength="500" value="<?= htmlspecialchars($postAciklama ?? ('XML içe aktarım: ' . ($draft['fatura_no'] ?: $draft['kaynak_dosya']))) ?>">
                </div>
            </div>
        </div>
    </div>

    <h6 class="mb-2"><i class="fas fa-list"></i> Kalemler <span class="badge bg-secondary"><?= count($kalemler) ?></span>
        <button type="button" class="btn btn-primary btn-sm float-end" onclick="hizliUrunAc()"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</button>
    </h6>
    <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle" id="kalemTablosu">
            <thead class="table-dark">
                <tr>
                    <th style="min-width:220px;">Tedarikçi Satırı (XML)</th>
                    <th style="min-width:260px;">Eşleşen Stok Kartı</th>
                    <th style="width:100px;">Miktar</th>
                    <th style="width:100px;">Birim</th>
                    <th style="width:110px;">Birim Fiyat</th>
                    <th style="width:80px;">KDV %</th>
                    <th style="width:110px;" class="text-end">Satır Toplam</th>
                    <th style="min-width:170px;">Satış Fiyatı Önerisi</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($kalemler as $i => $k):
                $kaynak = $eslesmeEtiket[$k['eslesme_kaynagi']] ?? null;
                $mevcutSatis = (float)($k['stok_satis_fiyat'] ?? 0);
            ?>
                <tr class="kalem-satir" data-idx="<?= $i ?>">
                    <td>
                        <strong><?= htmlspecialchars($k['tedarikci_ad']) ?></strong>
                        <?php if ($k['tedarikci_kod']): ?><br><small class="text-muted">Kod: <?= htmlspecialchars($k['tedarikci_kod']) ?></small><?php endif; ?>
                        <br><small class="text-muted">XML tutar: <?= formatMoney($k['xml_satir_toplam']) ?> ₺</small>
                        <?php if ($k['orijinal_kdv_orani'] !== null): ?>
                            <br><small class="text-info"><i class="fas fa-circle-info"></i> XML KDV: %<?= rtrim(rtrim(number_format($k['orijinal_kdv_orani'], 2, ',', '.'), '0'), ',') ?> — fiyata dahil edildi</small>
                        <?php endif; ?>
                        <?php if ($k['dikkat']): ?><br><span class="badge bg-warning text-dark"><i class="fas fa-triangle-exclamation"></i> Kontrol edin</span><?php endif; ?>
                        <input type="hidden" name="tedarikci_kod[]" value="<?= htmlspecialchars($k['tedarikci_kod'] ?? '') ?>">
                        <input type="hidden" name="tedarikci_ad[]" value="<?= htmlspecialchars($k['tedarikci_ad']) ?>">
                    </td>
                    <td>
                        <select name="stok_id[]" class="form-select form-select-sm urun-select" required>
                            <option value="">— Seçin —</option>
                            <?php foreach ($urunListesi as $u): ?>
                                <option value="<?= $u['id'] ?>"
                                    data-kod="<?= htmlspecialchars($u['kod']) ?>" data-ad="<?= htmlspecialchars($u['ad']) ?>"
                                    data-birim="<?= htmlspecialchars($u['birim']) ?>" data-kdv="<?= $u['kdv_orani'] ?>"
                                    data-satis="<?= $u['satis_fiyat'] ?>"
                                    <?= $k['stok_id'] == $u['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($u['kod']) ?> - <?= htmlspecialchars($u['ad']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($kaynak): ?>
                            <span class="badge bg-<?= $kaynak[0] ?> mt-1"><?= $kaynak[1] ?></span>
                        <?php elseif (!$k['stok_id']): ?>
                            <span class="badge bg-danger mt-1"><i class="fas fa-question"></i> Eşleşmedi — seçin</span>
                        <?php endif; ?>
                    </td>
                    <td><input type="number" name="miktar[]" class="form-control form-control-sm hesapla" step="0.001" min="0.001" value="<?= htmlspecialchars((string)$k['miktar']) ?>" required></td>
                    <td>
                        <select name="birim[]" class="form-select form-select-sm">
                            <?php foreach (['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli','m²','m³'] as $b): ?>
                                <option <?= $b === $k['birim'] ? 'selected' : '' ?>><?= $b ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td><input type="number" name="birim_fiyat[]" class="form-control form-control-sm hesapla" step="0.0001" min="0" value="<?= htmlspecialchars((string)$k['birim_fiyat']) ?>" required></td>
                    <td>
                        <select name="kdv_orani[]" class="form-select form-select-sm hesapla">
                            <?php foreach ([0,1,10,20] as $kv): ?>
                                <option value="<?= $kv ?>" <?= (float)$k['kdv_orani'] == $kv ? 'selected' : '' ?>>%<?= $kv ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td class="text-end fw-bold satir-toplam">0,00 ₺</td>
                    <td>
                        <small class="text-muted d-block mevcut-satis-metin">Mevcut: <?= $k['stok_id'] ? formatMoney($mevcutSatis) . ' ₺' : '—' ?></small>
                        <small class="text-primary d-block oneri-metin">&nbsp;</small>
                        <div class="form-check form-check-inline mt-1 mb-0">
                            <input type="checkbox" class="form-check-input satis-guncelle-chk" name="satis_fiyat_guncelle[]" value="1" onchange="satisGuncelleToggle(this)">
                            <label class="form-check-label small">Uygula</label>
                        </div>
                        <input type="number" name="yeni_satis_fiyat[]" class="form-control form-control-sm yeni-satis-input" step="0.01" min="0" value="<?= $mevcutSatis > 0 ? htmlspecialchars((string)$mevcutSatis) : '' ?>" disabled>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="row justify-content-end mb-3">
        <div class="col-md-5">
            <div class="card">
                <div class="card-body">
                    <table class="table table-sm mb-0">
                        <tr><td>Ara Toplam:</td><td class="text-end" id="araToplam">0,00 ₺</td></tr>
                        <tr><td>KDV:</td><td class="text-end" id="kdvToplam">0,00 ₺</td></tr>
                        <tr class="table-dark"><td><strong>GENEL TOPLAM:</strong></td><td class="text-end"><strong id="genelToplam">0,00 ₺</strong></td></tr>
                        <tr><td>XML'deki Toplam:</td><td class="text-end"><?= formatMoney($draft['xml_genel_toplam']) ?> ₺</td></tr>
                    </table>
                    <div id="uyumUyari" class="alert alert-warning py-1 px-2 mt-2 mb-0 small d-none"><i class="fas fa-triangle-exclamation"></i> Hesaplanan toplam XML'deki tutardan farklı — kalemleri kontrol edin.</div>
                </div>
            </div>
        </div>
    </div>

    <button type="submit" class="btn btn-success btn-lg"><i class="fas fa-check"></i> Faturayı Oluştur</button>
    <button type="submit" name="reddet_btn" formnovalidate class="btn btn-outline-danger btn-lg" onclick="document.querySelector('input[name=action]').value='reddet'; return confirm('Taslak reddedilecek. Emin misiniz?');">İptal Et / Reddet</button>
</form>

<!-- ============ HIZLI ÜRÜN EKLE MODALI (satis_fis_olustur.php ile aynı) ============ -->
<div class="modal fade" id="hizliUrunModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title"><i class="fas fa-bolt"></i> Hızlı Ürün Ekle</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div id="hizliUrunHata" class="alert alert-danger d-none"></div>
        <div class="mb-2">
            <label class="form-label small fw-bold">Hangi satıra eklensin? *</label>
            <select id="hu_hedef" class="form-select"></select>
        </div>
        <div class="row g-2">
          <div class="col-md-8"><label class="form-label small fw-bold mb-0">Ürün Adı *</label><input type="text" id="hu_ad" class="form-control" maxlength="200"></div>
          <div class="col-md-4"><label class="form-label small text-muted mb-0">Ürün Kodu</label><input type="text" id="hu_kod" class="form-control" maxlength="30" placeholder="<?= htmlspecialchars($sonrakiStokKodu) ?> (boş = otomatik)"></div>
          <div class="col-md-4"><label class="form-label small text-muted mb-0">Kategori</label>
            <select id="hu_kategori" class="form-select"><option value="">— Seçin —</option>
              <?php foreach ($kategoriListesi as $kat): ?><option value="<?= (int)$kat['id'] ?>"><?= htmlspecialchars($kat['ad']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2"><label class="form-label small text-muted mb-0">Birim</label>
            <select id="hu_birim" class="form-select"><?php foreach (['Adet','Kg','Lt','Mt','Paket','Kutu','Torba','Koli','Hizmet'] as $b): ?><option><?= $b ?></option><?php endforeach; ?></select>
          </div>
          <div class="col-md-2"><label class="form-label small text-muted mb-0">Marka</label>
            <select id="hu_marka" class="form-select"><option value="">— Seçin —</option>
              <?php foreach ($urunMarkalari as $mk): ?><option value="<?= (int)$mk['id'] ?>"><?= htmlspecialchars($mk['ad']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-12"><hr class="my-1"></div>
          <div class="col-md-4"><label class="form-label small fw-bold text-warning mb-0">Alış Fiyatı *</label><input type="number" id="hu_alis" class="form-control" step="0.01" min="0" value="0"></div>
          <div class="col-md-4"><label class="form-label small fw-bold mb-0">Satış Fiyatı *</label><input type="number" id="hu_satis" class="form-control" step="0.01" min="0" value="0"></div>
          <div class="col-md-4"><label class="form-label small text-muted mb-0">KDV %</label>
            <select id="hu_kdv" class="form-select"><?php foreach ([0,1,10,20] as $kk): ?><option value="<?= $kk ?>">%<?= $kk ?></option><?php endforeach; ?></select>
          </div>
          <div class="col-12"><small class="text-muted" id="hu_oneri_metin">&nbsp;</small></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
        <button type="button" class="btn btn-primary" id="hu_kaydet"><i class="fas fa-plus"></i> Oluştur ve Ata</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.0/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<style>.select2-container{width:100% !important;} .select2-container .select2-selection--single{height:31px;font-size:13px;}</style>

<script>
$(document).ready(function() {
    $('#cariSelect').select2({ theme: 'bootstrap-5', placeholder: '🔍 Cari ara...' });
    $('.urun-select').each(function() {
        $(this).select2({
            theme: 'bootstrap-5', placeholder: '🔍 Ürün ara...', allowClear: true,
            matcher: function(p, d) {
                if ($.trim(p.term) === '') return d;
                if (typeof d.text === 'undefined') return null;
                var t = p.term.toLocaleLowerCase('tr');
                var hay = (d.text || '').toLocaleLowerCase('tr');
                return hay.indexOf(t) > -1 ? d : null;
            }
        });
    });
    document.querySelectorAll('.kalem-satir').forEach(function(tr) { satisOnerisiGuncelle(tr); });
    $(document).on('change', '.urun-select', function() {
        satisOnerisiGuncelle($(this).closest('.kalem-satir')[0]);
    });
});

// ============ MALİYET BAZLI KÂR MARJI ÖNERİSİ ============
var KADEMELER = <?= json_encode(array_map(function ($k) {
    return ['min' => (float)$k['min_maliyet'], 'max' => $k['max_maliyet'] !== null ? (float)$k['max_maliyet'] : null, 'yuzde' => (float)$k['kar_yuzdesi']];
}, $fiyatKademeleri)) ?>;

function oneriHesapla(maliyet) {
    if (!maliyet || maliyet <= 0) return null;
    var uygun = null;
    KADEMELER.forEach(function(k) {
        if (maliyet >= k.min && (k.max === null || maliyet <= k.max)) {
            if (!uygun || k.min > uygun.min) uygun = k;
        }
    });
    if (!uygun) return null;
    return { yuzde: uygun.yuzde, fiyat: Math.round(maliyet * (1 + uygun.yuzde / 100) * 100) / 100 };
}

function satisOnerisiGuncelle(tr) {
    if (!tr) return;
    var sel = tr.querySelector('.urun-select');
    var stokId = sel ? sel.value : '';
    var oneriEl = tr.querySelector('.oneri-metin');
    var mevcutEl = tr.querySelector('.mevcut-satis-metin');
    var input = tr.querySelector('.yeni-satis-input');
    var chk = tr.querySelector('.satis-guncelle-chk');
    if (!stokId) {
        oneriEl.innerHTML = '&nbsp;';
        mevcutEl.textContent = 'Mevcut: —';
        return;
    }
    var opt = sel.options[sel.selectedIndex];
    var mevcutSatis = parseFloat(opt.getAttribute('data-satis')) || 0;
    mevcutEl.textContent = 'Mevcut: ' + mevcutSatis.toLocaleString('tr-TR', {minimumFractionDigits: 2}) + ' ₺';

    var maliyet = parseFloat(tr.querySelector('input[name="birim_fiyat[]"]').value) || 0;
    var oneri = oneriHesapla(maliyet);
    if (oneri) {
        oneriEl.innerHTML = 'Öneri: <strong>' + oneri.fiyat.toLocaleString('tr-TR', {minimumFractionDigits: 2}) + ' ₺</strong> (%' + oneri.yuzde + ')';
        if (!chk.checked) input.value = oneri.fiyat;
    } else {
        oneriEl.innerHTML = '<span class="text-muted">Uygun kademe yok</span>';
        if (!chk.checked) input.value = mevcutSatis || '';
    }
}

function satisGuncelleToggle(chk) {
    var tr = chk.closest('.kalem-satir');
    var input = tr.querySelector('.yeni-satis-input');
    input.disabled = !chk.checked;
}

function hesapla() {
    var ara = 0, kdv = 0;
    document.querySelectorAll('.kalem-satir').forEach(function(tr) {
        var m = parseFloat(tr.querySelector('input[name="miktar[]"]').value) || 0;
        var f = parseFloat(tr.querySelector('input[name="birim_fiyat[]"]').value) || 0;
        var k = parseFloat(tr.querySelector('select[name="kdv_orani[]"]').value) || 0;
        var net = m * f;
        var kdvT = net * k / 100;
        ara += net; kdv += kdvT;
        tr.querySelector('.satir-toplam').textContent = (net + kdvT).toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
        satisOnerisiGuncelle(tr);
    });
    document.getElementById('araToplam').textContent = ara.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    document.getElementById('kdvToplam').textContent = kdv.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';
    var genel = ara + kdv;
    document.getElementById('genelToplam').textContent = genel.toLocaleString('tr-TR', {minimumFractionDigits:2}) + ' ₺';

    var xmlToplam = <?= (float)$draft['xml_genel_toplam'] ?>;
    var uyari = document.getElementById('uyumUyari');
    if (xmlToplam > 0 && Math.abs(genel - xmlToplam) > 0.05) uyari.classList.remove('d-none');
    else uyari.classList.add('d-none');
}
document.querySelectorAll('.hesapla').forEach(function(el) {
    el.addEventListener('input', hesapla);
    el.addEventListener('change', hesapla);
});
hesapla();

// ============ HIZLI ÜRÜN EKLE ============
var HU = { url: '<?= url('api_urun_hizli_ekle') ?>', modal: null };

function hizliUrunAc() {
    var sel = document.getElementById('hu_hedef');
    sel.innerHTML = '';
    document.querySelectorAll('.kalem-satir').forEach(function(tr, i) {
        var ad = tr.querySelector('input[name="tedarikci_ad[]"]').value;
        var opt = new Option((i + 1) + '. satır — ' + ad, i);
        sel.appendChild(opt);
    });
    document.getElementById('hizliUrunHata').classList.add('d-none');
    ['hu_ad', 'hu_kod'].forEach(function(id) { document.getElementById(id).value = ''; });
    document.getElementById('hu_kategori').value = '';
    document.getElementById('hu_marka').value = '';
    document.getElementById('hu_birim').value = 'Adet';
    document.getElementById('hu_kdv').value = '0';
    document.getElementById('hu_alis').value = '0';
    document.getElementById('hu_satis').value = '0';
    document.getElementById('hu_oneri_metin').innerHTML = '&nbsp;';
    HU.satisManuelDegisti = false;
    // seçili satırdan ürün adı + kodunu ön-doldur
    if (sel.options.length) {
        var idx = 0;
        var tr0 = document.querySelectorAll('.kalem-satir')[idx];
        document.getElementById('hu_ad').value = tr0.querySelector('input[name="tedarikci_ad[]"]').value;
        document.getElementById('hu_kod').value = tr0.querySelector('input[name="tedarikci_kod[]"]').value;
    }
    if (!HU.modal) HU.modal = new bootstrap.Modal(document.getElementById('hizliUrunModal'));
    HU.modal.show();
}

document.getElementById('hu_satis').addEventListener('input', function() { HU.satisManuelDegisti = true; });
document.getElementById('hu_alis').addEventListener('input', function() {
    var alis = parseFloat(this.value) || 0;
    var oneri = oneriHesapla(alis);
    var metin = document.getElementById('hu_oneri_metin');
    if (oneri) {
        metin.innerHTML = 'Kademe önerisi: <strong>' + oneri.fiyat.toLocaleString('tr-TR', {minimumFractionDigits: 2}) + ' ₺</strong> (%' + oneri.yuzde + ')';
        if (!HU.satisManuelDegisti) document.getElementById('hu_satis').value = oneri.fiyat;
    } else {
        metin.innerHTML = '&nbsp;';
    }
});

document.getElementById('hu_hedef').addEventListener('change', function() {
    var idx = parseInt(this.value);
    var tr = document.querySelectorAll('.kalem-satir')[idx];
    if (tr) {
        document.getElementById('hu_ad').value = tr.querySelector('input[name="tedarikci_ad[]"]').value;
        document.getElementById('hu_kod').value = tr.querySelector('input[name="tedarikci_kod[]"]').value;
    }
});

document.getElementById('hu_kaydet').addEventListener('click', function() {
    var ad = document.getElementById('hu_ad').value.trim();
    var $hata = document.getElementById('hizliUrunHata');
    $hata.classList.add('d-none');
    if (!ad) { $hata.textContent = 'Ürün adı zorunludur.'; $hata.classList.remove('d-none'); return; }
    var alis = parseFloat(document.getElementById('hu_alis').value) || 0;
    var satis = parseFloat(document.getElementById('hu_satis').value) || 0;
    if (alis <= 0) { $hata.textContent = 'Alış fiyatı zorunludur.'; $hata.classList.remove('d-none'); return; }

    var btn = this;
    btn.disabled = true;
    var tokenEl = document.querySelector('#onayForm input[name="csrf_token"]');
    fetch(HU.url, {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
            csrf_token: tokenEl.value, ad: ad,
            kod: document.getElementById('hu_kod').value.trim(),
            kategori_id: document.getElementById('hu_kategori').value || null,
            marka_id: document.getElementById('hu_marka').value || null,
            birim: document.getElementById('hu_birim').value,
            alis_fiyat: alis, satis_fiyat: satis,
            kdv_orani: parseFloat(document.getElementById('hu_kdv').value) || 0,
            miktar: 0, min_miktar: 0
        })
    }).then(function(r) { return r.json(); }).then(function(data) {
        btn.disabled = false;
        if (!data.ok) { $hata.textContent = data.hata || 'Bilinmeyen hata'; $hata.classList.remove('d-none'); return; }
        var u = data.urun;
        var hedefIdx = parseInt(document.getElementById('hu_hedef').value);
        var tr = document.querySelectorAll('.kalem-satir')[hedefIdx];
        if (tr) {
            var sel = tr.querySelector('.urun-select');
            var opt = new Option(u.kod + ' - ' + u.ad, u.id, true, true);
            opt.setAttribute('data-satis', u.satis_fiyat);
            sel.appendChild(opt);
            $(sel).trigger('change');
            var badge = tr.querySelector('td:nth-child(2) .badge');
            if (badge) badge.remove();
        }
        HU.modal.hide();
    }).catch(function(e) {
        btn.disabled = false;
        $hata.textContent = 'Sunucu hatası: ' + e.message; $hata.classList.remove('d-none');
    });
});
</script>
