<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
// Güvenlik: gerekli fonksiyonlar config.php'de yoksa burada tanımla (eksik upload koruması)
if (!function_exists('sayimDurumAd')) {
    function sayimDurumAd($d) { return ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'][$d] ?? $d; }
}
if (!function_exists('sayimDurumRenk')) {
    function sayimDurumRenk($d) { return ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'][$d] ?? 'secondary'; }
}
if (!function_exists('safeRedirect')) {
    function safeRedirect($url) {
        if (!headers_sent()) { header('Location: ' . $url); exit; }
        echo '<meta http-equiv="refresh" content="0;url='.htmlspecialchars($url).'"><script>location.replace('.json_encode($url).');</script>';
        exit;
    }
}
checkCSRF();
$db = getDB();
$mesaj = $hata = '';

// Tablolar yoksa migration koş, sonra hala yoksa açık hata göster
try {
    $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) {
        try { initDB($db); } catch (Exception $ee) {}
    }
    try { $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5><i class="fas fa-database"></i> Veritabanı Eksik</h5>
              <p><strong>stok_sayim</strong> tablosu bulunamadı. Bu, eski config.php dosyasının üzerine yeni paket yüklenmediği anlamına gelir.</p>
              <p><strong>Çözüm:</strong> v3.1 paketinin <code>includes/config.php</code> dosyasını sunucuya yükleyin ve ana sayfayı yenileyin.</p>
              <p class="mb-0">Teknik detay: <code>'.htmlspecialchars($e2->getMessage()).'</code></p></div>';
        return;
    }
}

// Satır işaretleme sütunu (sayildi_at) yoksa ekle
try {
    $cols = $db->query("SHOW COLUMNS FROM `stok_sayim_detay`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('sayildi_at', $cols)) {
        $db->exec("ALTER TABLE `stok_sayim_detay` ADD COLUMN `sayildi_at` DATETIME DEFAULT NULL AFTER `aciklama`");
    }
} catch (PDOException $e) {}

$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Sayım ID gerekli.</div>'; return; }

$st = $db->prepare("SELECT ss.*, k.ad AS kategori_ad FROM `stok_sayim` ss
    LEFT JOIN `stok_kategoriler` k ON ss.kategori_id=k.id WHERE ss.id=?");
$st->execute([$id]);
$sayim = $st->fetch();
if (!$sayim) { echo '<div class="alert alert-danger">Sayım bulunamadı.</div>'; return; }

if ($sayim['durum'] !== 'taslak') {
    echo '<div class="alert alert-warning"><i class="fas fa-lock"></i> Bu sayım fişi <strong>'.sayimDurumAd($sayim['durum']).'</strong> durumunda, düzenlenemez.</div>';
    echo '<a href="'.url('stok_sayim_goruntule', ['id'=>$id]).'" class="btn btn-info">Detayı Görüntüle</a>';
    return;
}

// İşlemler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksiyon = $_POST['aksiyon'] ?? '';

    // Toplam fark güncelleyici
    $tamamlaToplam = function() use ($db, $id) {
        $r = $db->prepare("SELECT COALESCE(SUM(fark),0) AS f, COALESCE(SUM(fark_tutar),0) AS t FROM `stok_sayim_detay` WHERE sayim_id=?");
        $r->execute([$id]);
        $row = $r->fetch();
        $db->prepare("UPDATE `stok_sayim` SET `toplam_fark_adet`=?, `toplam_fark_tutar`=? WHERE `id`=?")
           ->execute([$row['f'], $row['t'], $id]);
    };

    // Tek satırın sayılan miktarını kaydet (fark/fark_tutar yeniden hesaplanır)
    $satirKaydet = function($detay_id, $say) use ($db, $id) {
        $r = $db->prepare("SELECT `sistem_miktar`,`birim_fiyat` FROM `stok_sayim_detay` WHERE `id`=? AND `sayim_id`=?");
        $r->execute([(int)$detay_id, $id]);
        $row = $r->fetch();
        if (!$row) return null;
        $say = max(0, (float)$say);
        $fark = $say - $row['sistem_miktar'];
        $fark_tutar = $fark * $row['birim_fiyat'];
        $db->prepare("UPDATE `stok_sayim_detay` SET `sayilan_miktar`=?, `fark`=?, `fark_tutar`=?, `sayildi_at`=NOW() WHERE `id`=?")
           ->execute([$say, $fark, $fark_tutar, (int)$detay_id]);
        return ['sayilan' => $say, 'fark' => $fark, 'fark_tutar' => $fark_tutar];
    };

    // Toplu değişiklikler JSON olarak gelir (max_input_vars=1000 sınırına takılmamak için)
    $jsonSatirlar = function() {
        $d = json_decode($_POST['sayilan_json'] ?? '', true);
        return is_array($d) ? $d : [];
    };

    try {
        if ($aksiyon === 'urun_ekle') {
            $stok_id = safeInt($_POST['stok_id'] ?? 0);
            $sayilan = safeFloat($_POST['sayilan'] ?? 0);
            if (!$stok_id) throw new Exception('Ürün seçin.');

            // Aynı ürün zaten varsa güncelle
            $varSt = $db->prepare("SELECT id FROM `stok_sayim_detay` WHERE `sayim_id`=? AND `stok_id`=?");
            $varSt->execute([$id, $stok_id]);
            if ($varSt->fetch()) throw new Exception('Bu ürün zaten listede. Listeden güncelleyin.');

            $sSt = $db->prepare("SELECT `miktar`,`alis_fiyat` FROM `stok` WHERE `id`=? AND `is_active`=1");
            $sSt->execute([$stok_id]);
            $s = $sSt->fetch();
            if (!$s) throw new Exception('Ürün bulunamadı.');

            $fark = $sayilan - $s['miktar'];
            $fark_tutar = $fark * $s['alis_fiyat'];

            $db->prepare("INSERT INTO `stok_sayim_detay`
                (`sayim_id`,`stok_id`,`sistem_miktar`,`sayilan_miktar`,`fark`,`birim_fiyat`,`fark_tutar`,`sayildi_at`)
                VALUES (?,?,?,?,?,?,?,NOW())")
               ->execute([$id, $stok_id, $s['miktar'], $sayilan, $fark, $s['alis_fiyat'], $fark_tutar]);
            $tamamlaToplam();
            $mesaj = 'Ürün eklendi.';
        }
        elseif ($aksiyon === 'urun_sil') {
            $detay_id = safeInt($_POST['detay_id'] ?? 0);
            $db->prepare("DELETE FROM `stok_sayim_detay` WHERE `id`=? AND `sayim_id`=?")->execute([$detay_id, $id]);
            $tamamlaToplam();
            $mesaj = 'Kalem silindi.';
        }
        elseif ($aksiyon === 'toplu_kaydet') {
            // Sadece değişen satırlar JSON olarak gelir
            $db->beginTransaction();
            $n = 0;
            foreach ($jsonSatirlar() as $detay_id => $deger) {
                if ($satirKaydet($detay_id, safeFloat($deger))) $n++;
            }
            $tamamlaToplam();
            $db->commit();
            $mesaj = $n ? "$n kalemin sayılan miktarı kaydedildi." : 'Kaydedilecek değişiklik yok.';
        }
        elseif ($aksiyon === 'onayla') {
            // Stok güncelle + stok hareketi yaz
            $db->beginTransaction();
            // Ekranda kaydedilmemiş değişiklik kaldıysa önce onları işle
            foreach ($jsonSatirlar() as $detay_id => $deger) {
                $satirKaydet($detay_id, safeFloat($deger));
            }
            $tamamlaToplam();
            $dSt = $db->prepare("SELECT * FROM `stok_sayim_detay` WHERE `sayim_id`=?");
            $dSt->execute([$id]);
            $kalemler = $dSt->fetchAll();
            if (!$kalemler) throw new Exception('Sayım kalemi yok, onaylanamaz.');

            foreach ($kalemler as $k) {
                if (abs($k['fark']) < 0.0001) continue; // Fark yoksa atla
                $hareket_tipi = $k['fark'] > 0 ? 'sayim_fazla' : 'sayim_eksik';
                $miktar_abs = abs($k['fark']);

                // Stok hareketi
                $db->prepare("INSERT INTO `stok_hareketler`
                    (`stok_id`,`sayim_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`)
                    VALUES (?,?,?,?,?,?,?,?)")
                   ->execute([$k['stok_id'], $id, $hareket_tipi, $miktar_abs, $k['birim_fiyat'],
                              $sayim['tarih'],
                              "Sayım fişi: {$sayim['fis_no']} — Sistem: {$k['sistem_miktar']} → Sayılan: {$k['sayilan_miktar']}",
                              $_SESSION['user_id'] ?? null]);

                // Stok miktarını sayılan değere getir (fark kadar değiştir)
                $db->prepare("UPDATE `stok` SET `miktar` = ? WHERE `id` = ?")
                   ->execute([$k['sayilan_miktar'], $k['stok_id']]);
            }

            // Sayım fişini onayla ve kapat (taslak değilse düzenlenemez)
            $db->prepare("UPDATE `stok_sayim` SET `durum`='onayli', `onaylayan`=?, `onay_tarih`=NOW() WHERE `id`=? AND `durum`='taslak'")
               ->execute([$_SESSION['user_id'] ?? null, $id]);

            $db->commit();
            logActivity('sayim_onay', "Sayım onaylandı ve kapatıldı: {$sayim['fis_no']}");
            safeRedirect(url('stok_sayim_goruntule', ['id'=>$id, 'onaylandi'=>1]));
        }
        elseif ($aksiyon === 'iptal') {
            $db->prepare("UPDATE `stok_sayim` SET `durum`='iptal' WHERE `id`=?")->execute([$id]);
            logActivity('sayim_iptal', "Sayım iptal: {$sayim['fis_no']}");
            safeRedirect(url('stok_sayim'));
        }

        // Sayfayı yenile
        $st->execute([$id]); $sayim = $st->fetch();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $hata = 'Hata: ' . $e->getMessage();
    }
}

// Kalemleri getir
$kStmt = $db->prepare("SELECT sd.*, s.kod, s.ad, s.birim, s.raf_kodu, s.barkod, k.ad AS kategori_ad
    FROM `stok_sayim_detay` sd
    LEFT JOIN `stok` s ON sd.stok_id = s.id
    LEFT JOIN `stok_kategoriler` k ON s.kategori_id = k.id
    WHERE sd.sayim_id=?
    ORDER BY s.kod");
$kStmt->execute([$id]);
$kalemler = $kStmt->fetchAll();

// Eklenebilecek ürünler (henüz listede olmayanlar)
$stokKalemler = $db->query("SELECT id, kod, ad, miktar, birim, barkod, raf_kodu FROM `stok` WHERE `is_active`=1 ORDER BY kod")->fetchAll();
$mevcutIds = array_column($kalemler, 'stok_id');
$sayilanAdet = count(array_filter($kalemler, fn($k) => !empty($k['sayildi_at'])));
?>
<style>
#kalemlerTbody tr.sayildi > td { background-color:#d1e7dd !important; }
#kalemlerTbody tr.sayildi > td:first-child { box-shadow: inset 4px 0 0 #198754; }
#kalemlerTbody tr.satir-flash > td { animation: satirFlash 1s ease-out; }
@keyframes satirFlash { 0% { background-color:#75b798; } 100% { background-color:#d1e7dd; } }
#kalemlerTbody tr.satir-hata > td { background-color:#f8d7da !important; }
.sayildi-rozet { display:none; font-size:.7rem; }
tr.sayildi .sayildi-rozet { display:inline-block; }
#sayimToast { position:fixed; bottom:20px; right:20px; z-index:9999; display:none; }
</style>
<div id="sayimToast" class="alert alert-success shadow py-2 px-3 mb-0"></div>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<style>.select2-container{width:100% !important}</style>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
        <strong>
            <i class="fas fa-clipboard-check"></i> Sayım Fişi: <?= htmlspecialchars($sayim['fis_no']) ?>
            <span class="badge bg-warning text-dark">Taslak</span>
        </strong>
        <div>
            <a href="<?= url('stok_sayim') ?>" class="btn btn-sm btn-secondary"><i class="fas fa-arrow-left"></i> Liste</a>
            <a href="<?= url('stok_sayim_goruntule', ['id'=>$id]) ?>" class="btn btn-sm btn-info"><i class="fas fa-eye"></i> Detay</a>
        </div>
    </div>
    <div class="card-body py-2">
        <div class="row">
            <div class="col-md-3"><small class="text-muted">Tarih:</small> <strong><?= date('d.m.Y', strtotime($sayim['tarih'])) ?></strong></div>
            <div class="col-md-3"><small class="text-muted">Kategori:</small> <strong><?= htmlspecialchars($sayim['kategori_ad'] ?? 'Tümü') ?></strong></div>
            <div class="col-md-3"><small class="text-muted">Kalem Sayısı:</small> <strong><?= count($kalemler) ?></strong></div>
            <div class="col-md-3"><small class="text-muted">Toplam Fark:</small>
                <strong id="toplamFarkTutar" class="<?= $sayim['toplam_fark_tutar']<0?'text-danger':($sayim['toplam_fark_tutar']>0?'text-success':'') ?>">
                    <?= formatMoney($sayim['toplam_fark_tutar']) ?> ₺
                </strong>
            </div>
        </div>
    </div>
</div>

<!-- Ürün ekleme -->
<div class="card mb-3">
    <div class="card-header"><strong><i class="fas fa-plus"></i> Ürün Ekle</strong></div>
    <div class="card-body">
        <!-- ============ BARKOD OKUYUCU ============ -->
        <div class="mb-3 p-3 bg-light rounded border border-primary">
            <label class="form-label fw-bold mb-1">
                <i class="fas fa-barcode text-primary"></i> Barkod Okuyucu
            </label>
            <div class="input-group">
                <input type="text" id="sayimBarkodInput"
                       class="form-control form-control-lg"
                       placeholder="🔍 Barkodu okutun → Sayılan miktarı 1 artar"
                       autocomplete="off"
                       style="font-family:monospace; font-weight:600;">
                <input type="number" id="sayimBarkodMiktar" class="form-control" value="1" min="0.001" step="0.001" style="max-width:100px;" title="Eklenecek miktar">
            </div>
            <small class="text-muted">💡 Okutulan barkod sayım listesinde varsa adet artırılır, yoksa otomatik eklenir.</small>
        </div>
        <hr>

        <form method="POST" class="row align-items-end g-2">
            <?= csrfField() ?>
            <input type="hidden" name="aksiyon" value="urun_ekle">
            <div class="col-md-7">
                <label class="form-label small">Ürün</label>
                <select name="stok_id" id="stokSelect" class="form-select" required>
                    <option value="">Ürün seçin...</option>
                    <?php foreach ($stokKalemler as $s): if (in_array($s['id'], $mevcutIds)) continue; ?>
                        <option value="<?= $s['id'] ?>"
                            data-barkod="<?= htmlspecialchars($s['barkod'] ?? '') ?>"
                            data-kod="<?= htmlspecialchars($s['kod'] ?? '') ?>"
                            data-ad="<?= htmlspecialchars($s['ad'] ?? '') ?>"
                            data-raf="<?= htmlspecialchars($s['raf_kodu'] ?? '') ?>"
                        ><?= htmlspecialchars($s['kod'].' - '.$s['ad']) ?> (Sistem: <?= number_format($s['miktar'],3) ?> <?= htmlspecialchars($s['birim']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small">Sayılan Miktar</label>
                <input type="number" name="sayilan" step="0.001" min="0" value="0" class="form-control" required>
            </div>
            <div class="col-md-2">
                <button class="btn btn-primary w-100"><i class="fas fa-plus"></i> Ekle</button>
            </div>
        </form>
    </div>
</div>

<!-- Toplu sayım girişi -->
<form method="POST" id="topluForm">
    <?= csrfField() ?>
    <input type="hidden" name="aksiyon" value="toplu_kaydet">
    <input type="hidden" name="sayilan_json" class="sayilan-json">

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <strong><i class="fas fa-list"></i> Kalemler (<span id="kalemGorunenSayisi"><?= count($kalemler) ?></span>)</strong>
                <span class="ms-2 small">Sayılan: <strong id="sayilanAdet"><?= $sayilanAdet ?></strong> / <?= count($kalemler) ?></span>
                <div class="progress mt-1" style="height:6px; min-width:200px;">
                    <div class="progress-bar bg-success" id="sayilanBar" style="width:<?= $kalemler ? round($sayilanAdet*100/count($kalemler)) : 0 ?>%"></div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <div class="btn-group btn-group-sm" role="group" id="durumFiltre">
                    <button type="button" class="btn btn-outline-secondary active" data-filtre="tumu">Tümü</button>
                    <button type="button" class="btn btn-outline-warning" data-filtre="sayilmayan">Sayılmayanlar</button>
                    <button type="button" class="btn btn-outline-success" data-filtre="sayilan">Sayılanlar</button>
                </div>
                <div style="min-width:220px;">
                    <input type="text" id="kalemAra" class="form-control form-control-sm" placeholder="🔍 Ürün kodu, ad veya raf ile ara...">
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Değişenleri Kaydet <span class="badge bg-light text-dark" id="kirliSayac">0</span></button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>Kod</th>
                            <th>Ürün</th>
                            <th>Raf</th>
                            <th class="text-end">Sistem</th>
                            <th class="text-end" width="160">Sayılan</th>
                            <th class="text-end">Fark</th>
                            <th class="text-end">Fark Tutarı</th>
                            <th class="text-center" width="100">İşlem</th>
                        </tr>
                    </thead>
                    <tbody id="kalemlerTbody">
                    <?php if (!$kalemler): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Henüz kalem yok. Yukarıdan ürün ekleyin.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($kalemler as $k): $sayildi = !empty($k['sayildi_at']); ?>
                        <tr class="<?= $sayildi ? 'sayildi' : '' ?>" data-detay-id="<?= $k['id'] ?>" data-stok-id="<?= $k['stok_id'] ?>" data-barkod="<?= htmlspecialchars($k['barkod'] ?? '') ?>"
                            data-kod="<?= htmlspecialchars(mb_strtolower($k['kod'] ?? '', 'UTF-8')) ?>"
                            data-ad="<?= htmlspecialchars(mb_strtolower($k['ad'] ?? '', 'UTF-8')) ?>"
                            data-raf="<?= htmlspecialchars(mb_strtolower($k['raf_kodu'] ?? '', 'UTF-8')) ?>">
                            <td class="text-nowrap"><small><?= htmlspecialchars($k['kod']) ?></small>
                                <span class="badge bg-success sayildi-rozet" title="Sayıldı"><i class="fas fa-check"></i> <span class="saat"><?= $sayildi ? substr($k['sayildi_at'], 11, 5) : '' ?></span></span>
                            </td>
                            <td><small><?= htmlspecialchars($k['ad']) ?></small></td>
                            <td><small class="text-muted"><?= htmlspecialchars($k['raf_kodu'] ?? '-') ?></small></td>
                            <td class="text-end"><?= number_format($k['sistem_miktar'],3) ?> <small><?= htmlspecialchars($k['birim']) ?></small></td>
                            <td>
                                <input type="number" step="0.001" min="0" inputmode="decimal"
                                       value="<?= htmlspecialchars(rtrim(rtrim(number_format($k['sayilan_miktar'],3,'.',''),'0'),'.')) ?>"
                                       class="form-control form-control-sm text-end sayilan-input"
                                       data-sistem="<?= $k['sistem_miktar'] ?>"
                                       data-birim-fiyat="<?= $k['birim_fiyat'] ?>"
                                       data-row="<?= $k['id'] ?>"
                       data-kayitli="<?= htmlspecialchars(rtrim(rtrim(number_format($k['sayilan_miktar'],3,'.',''),'0'),'.')) ?>">
                            </td>
                            <td class="text-end fark-hucre" id="fark-<?= $k['id'] ?>">
                                <span class="<?= $k['fark']<0?'text-danger':($k['fark']>0?'text-success':'text-muted') ?>">
                                    <?= number_format($k['fark'],3) ?>
                                </span>
                            </td>
                            <td class="text-end fark-tutar-hucre" id="fark-t-<?= $k['id'] ?>">
                                <span class="<?= $k['fark_tutar']<0?'text-danger':($k['fark_tutar']>0?'text-success':'text-muted') ?>">
                                    <?= formatMoney($k['fark_tutar']) ?> ₺
                                </span>
                            </td>
                            <td class="text-center text-nowrap">
                                <button type="button" class="btn btn-sm <?= $sayildi ? 'btn-success' : 'btn-outline-success' ?> satir-kaydet" data-row="<?= $k['id'] ?>" title="Bu satırı kaydet (Enter)">
                                    <i class="fas fa-check"></i>
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="silDetay(<?= $k['id'] ?>)" title="Sil">
                                    <i class="fas fa-times"></i>
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</form>

<!-- Onay / İptal -->
<div class="card mt-3">
    <div class="card-body d-flex gap-2 flex-wrap">
        <form method="POST" id="onayForm" onsubmit="return onayHazirla();">
            <?= csrfField() ?>
            <input type="hidden" name="aksiyon" value="onayla">
            <input type="hidden" name="sayilan_json" class="sayilan-json">
            <button type="submit" class="btn btn-success btn-lg" <?= !$kalemler?'disabled':'' ?>>
                <i class="fas fa-check-circle"></i> Tümünü Stoğa İşle ve Fişi Kapat
            </button>
        </form>
        <form method="POST" onsubmit="return confirm('Sayım fişini iptal etmek istediğinize emin misiniz?');">
            <?= csrfField() ?>
            <input type="hidden" name="aksiyon" value="iptal">
            <button type="submit" class="btn btn-outline-secondary btn-lg"><i class="fas fa-times"></i> İptal Et</button>
        </form>
    </div>
</div>

<!-- Sil formu (gizli) -->
<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="aksiyon" value="urun_sil">
    <input type="hidden" name="detay_id" id="silDetayId">
</form>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$('#stokSelect').select2({
    theme:'bootstrap-5', placeholder:'Ürün arayın (kod, ad veya raf)...',
    matcher: function(p, d) {
        if ($.trim(p.term) === '') return d;
        if (typeof d.text === 'undefined') return null;
        var t = p.term.toLocaleLowerCase('tr');
        var $e = $(d.element);
        var hay = (($e.data('kod')||'')+' '+($e.data('ad')||'')+' '+($e.data('raf')||'')).toLocaleLowerCase('tr');
        return hay.indexOf(t) > -1 ? d : null;
    }
});

// ============ BARKOD OKUYUCU ============
$(document).ready(function() {
    var $barkodInput = $('#sayimBarkodInput');
    if (!$barkodInput.length) return;

    setTimeout(function() { $barkodInput.focus(); }, 200);

    $barkodInput.on('keypress', function(e) {
        if (e.which !== 13) return;
        e.preventDefault();
        var barkod = $(this).val().trim();
        var artirMiktar = parseFloat($('#sayimBarkodMiktar').val()) || 1;
        if (barkod.length < 3) { $(this).val('').focus(); return; }
        sayimBarkodIsle(barkod, artirMiktar);
        $(this).val('').focus();
    });

    // Görsel gösterge
    $barkodInput.on('focus', function() {
        $(this).addClass('barkod-aktif-input');
    }).on('blur', function() {
        $(this).removeClass('barkod-aktif-input');
    });

    // F2 klavye kısayolu
    $(document).on('keydown', function(e) {
        if (e.which === 113) { // F2
            e.preventDefault();
            $barkodInput.focus().select();
        }
    });
});

function sayimBarkodIsle(barkod, miktar) {
    // 1) Tabloda zaten var mı?
    var $row = $('tr[data-barkod="' + barkod + '"]').first();
    if ($row.length) {
        var $input = $row.find('input.sayilan-input');
        var yeniDeger = (parseFloat($input.val()) || 0) + miktar;
        $input.val(yeniDeger).trigger('input');
        satirKaydet($input[0]);
        $row.css('background', '#d1e7dd');
        setTimeout(function() { $row.css('background', ''); }, 500);
        sayimBeep('artirildi');
        return;
    }

    // 2) Henüz eklenmemiş — stokSelect'ten bul ve form ile ekle
    var $opt = $('#stokSelect option[data-barkod="' + barkod + '"]').first();
    if ($opt.length) {
        $('#stokSelect').val($opt.val()).trigger('change');
        $('input[name="sayilan"]').val(miktar);
        sayimBeep('eklendi');
        // Otomatik submit
        $('input[name="aksiyon"][value="urun_ekle"]').closest('form').submit();
        return;
    }

    // 3) Bulunamadı
    sayimBeep('hata');
    var $alert = $('<div class="alert alert-warning alert-dismissible position-fixed" style="top:20px;right:20px;z-index:9999;box-shadow:0 4px 20px rgba(0,0,0,0.2);">' +
        '<i class="fas fa-exclamation-triangle"></i> <strong>Barkod bulunamadı:</strong> <code>' + barkod + '</code>' +
        '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
        '</div>');
    $('body').append($alert);
    setTimeout(function() { $alert.fadeOut(500, function() { $(this).remove(); }); }, 3000);
}

function sayimBeep(tip) {
    try {
        var ctx = new (window.AudioContext || window.webkitAudioContext)();
        var osc = ctx.createOscillator(); var gain = ctx.createGain();
        osc.connect(gain); gain.connect(ctx.destination);
        var freq = tip === 'hata' ? 200 : (tip === 'artirildi' ? 1000 : 800);
        var sure = tip === 'hata' ? 0.3 : 0.1;
        osc.frequency.value = freq;
        gain.gain.setValueAtTime(0.1, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + sure);
        osc.start(); osc.stop(ctx.currentTime + sure);
    } catch(e) {}
}

function silDetay(id) {
    if (!confirm('Bu kalemi sayım listesinden çıkarmak istediğinize emin misiniz?')) return;
    document.getElementById('silDetayId').value = id;
    document.getElementById('silForm').submit();
}

// ============ ARAMA + DURUM FİLTRESİ (kod / ad / raf, sayılan / sayılmayan) ============
var aktifFiltre = 'tumu';
function filtreUygula() {
    var ara = document.getElementById('kalemAra');
    var tbody = document.getElementById('kalemlerTbody');
    var sayac = document.getElementById('kalemGorunenSayisi');
    if (!tbody) return;
    var terim = ara ? ara.value.trim().toLocaleLowerCase('tr') : '';
    var satirlar = tbody.querySelectorAll('tr[data-detay-id]');
    var gorunen = 0;
    satirlar.forEach(function(tr) {
        var metin = !terim
            || (tr.dataset.kod || '').indexOf(terim) > -1
            || (tr.dataset.ad || '').indexOf(terim) > -1
            || (tr.dataset.raf || '').indexOf(terim) > -1;
        var sayildi = tr.classList.contains('sayildi');
        var durum = aktifFiltre === 'tumu' || (aktifFiltre === 'sayilan' ? sayildi : !sayildi);
        var goster = metin && durum;
        tr.style.display = goster ? '' : 'none';
        if (goster) gorunen++;
    });
    if (sayac) sayac.textContent = (terim || aktifFiltre !== 'tumu') ? (gorunen + ' / ' + satirlar.length) : satirlar.length;
}
document.getElementById('kalemAra') && document.getElementById('kalemAra').addEventListener('input', filtreUygula);
document.querySelectorAll('#durumFiltre [data-filtre]').forEach(function(b){
    b.addEventListener('click', function(){
        aktifFiltre = this.dataset.filtre;
        document.querySelectorAll('#durumFiltre [data-filtre]').forEach(function(x){ x.classList.toggle('active', x === b); });
        filtreUygula();
    });
});
function ilerlemeGuncelle(){
    var tum = document.querySelectorAll('#kalemlerTbody tr[data-detay-id]').length;
    var say = document.querySelectorAll('#kalemlerTbody tr[data-detay-id].sayildi').length;
    var a = document.getElementById('sayilanAdet'); if (a) a.textContent = say;
    var b = document.getElementById('sayilanBar'); if (b) b.style.width = (tum ? Math.round(say*100/tum) : 0) + '%';
}
var toastZaman;
function toastGoster(html){
    var t = document.getElementById('sayimToast');
    if (!t) return;
    t.innerHTML = html;
    t.style.display = 'block';
    clearTimeout(toastZaman);
    toastZaman = setTimeout(function(){ t.style.display = 'none'; }, 1800);
}
function satirIsaretle(tr, saat){
    tr.classList.remove('satir-hata', 'satir-flash');
    tr.classList.add('sayildi');
    void tr.offsetWidth; // animasyonu yeniden başlat
    tr.classList.add('satir-flash');
    var sa = tr.querySelector('.sayildi-rozet .saat'); if (sa) sa.textContent = saat || '';
    var btn = tr.querySelector('.satir-kaydet');
    if (btn) { btn.classList.remove('btn-outline-success'); btn.classList.add('btn-success'); }
    ilerlemeGuncelle();
    // "Sayılmayanlar" filtresindeyken kaydedilen satır kısa süre sonra listeden düşsün
    if (aktifFiltre === 'sayilmayan') setTimeout(filtreUygula, 900);
}

// ============ SATIR BAZLI KAYIT ============
var CSRF = <?= json_encode(generateCSRFToken()) ?>;
function fmtTL(v){ return v.toLocaleString('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2}); }
function sayilanInput(row){ return document.querySelector('.sayilan-input[data-row="'+row+'"]'); }
function kirliMi(inp){ return (parseFloat(inp.value)||0) !== (parseFloat(inp.dataset.kayitli)||0); }
function kirliGuncelle(){
    var n = 0;
    document.querySelectorAll('.sayilan-input').forEach(function(i){
        var k = kirliMi(i);
        i.classList.toggle('border-warning', k);
        i.classList.toggle('bg-warning-subtle', k);
        if (k) n++;
    });
    var s = document.getElementById('kirliSayac'); if (s) s.textContent = n;
    return n;
}
function kirliJson(){
    var d = {};
    document.querySelectorAll('.sayilan-input').forEach(function(i){
        if (kirliMi(i)) d[i.dataset.row] = parseFloat(i.value) || 0;
    });
    return JSON.stringify(d);
}
function farkGoster(inp){
    var row = inp.dataset.row;
    var fark = (parseFloat(inp.value)||0) - (parseFloat(inp.dataset.sistem)||0);
    var farkT = fark * (parseFloat(inp.dataset.birimFiyat)||0);
    var cls = fark<0?'text-danger':(fark>0?'text-success':'text-muted');
    document.getElementById('fark-'+row).innerHTML = '<span class="'+cls+'">'+fark.toFixed(3)+'</span>';
    document.getElementById('fark-t-'+row).innerHTML = '<span class="'+cls+'">'+fmtTL(farkT)+' ₺</span>';
}
function satirKaydet(inp){
    var row = inp.dataset.row;
    var tr = inp.closest('tr');
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('sayim_id', <?= (int)$id ?>);
    fd.append('detay_id', row);
    fd.append('sayilan', inp.value === '' ? '0' : inp.value);
    return fetch(<?= json_encode(url('api_sayim_satir_kaydet')) ?>, {method:'POST', body:fd, credentials:'same-origin'})
        .then(function(r){ return r.text(); })
        .then(function(t){ try { return JSON.parse(t); } catch(e) { throw new Error('Sunucu yanıtı okunamadı: ' + t.replace(/<[^>]*>/g,' ').trim().slice(0,150)); } })
        .then(function(j){
            if (!j.ok) throw new Error(j.hata || 'Kayıt hatası');
            inp.dataset.kayitli = String(j.sayilan);
            kirliGuncelle();
            var t = document.getElementById('toplamFarkTutar');
            if (t) {
                t.textContent = fmtTL(j.toplam_fark_tutar) + ' ₺';
                t.className = j.toplam_fark_tutar<0?'text-danger':(j.toplam_fark_tutar>0?'text-success':'');
            }
            satirIsaretle(tr, j.saat);
            var ad = tr.querySelector('td:nth-child(2)');
            toastGoster('<i class="fas fa-check-circle"></i> Kaydedildi: <strong>' + (ad ? ad.textContent.trim() : '') + '</strong> → ' + j.sayilan);
            return true;
        })
        .catch(function(e){
            tr.classList.add('satir-hata');
            alert('Satır kaydedilemedi: ' + e.message);
            return false;
        });
}
document.querySelectorAll('.sayilan-input').forEach(function(inp){
    inp.addEventListener('input', function(){ farkGoster(this); kirliGuncelle(); });
    inp.addEventListener('keydown', function(e){
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var self = this;
        satirKaydet(self).then(function(ok){
            if (!ok) return;
            // Arama kutusuna dön → sıradaki ürünü hemen arayabilsin
            var ara = document.getElementById('kalemAra');
            if (ara && ara.value) { ara.focus(); ara.select(); }
        });
    });
});
document.querySelectorAll('.satir-kaydet').forEach(function(b){
    b.addEventListener('click', function(){ satirKaydet(sayilanInput(this.dataset.row)); });
});
// Arama kutusunda Enter formu göndermesin; tek sonuç varsa sayılan kutusuna geç
document.getElementById('kalemAra') && document.getElementById('kalemAra').addEventListener('keydown', function(e){
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var gorunen = Array.prototype.filter.call(document.querySelectorAll('#kalemlerTbody tr[data-detay-id]'), function(tr){ return tr.style.display !== 'none'; });
    if (gorunen.length >= 1 && this.value.trim()) { var i = gorunen[0].querySelector('.sayilan-input'); i.focus(); i.select(); }
});
// Toplu kaydet: sadece değişen satırlar JSON ile gider (1000 alan sınırına takılmaz)
document.getElementById('topluForm').addEventListener('submit', function(){
    this.querySelector('.sayilan-json').value = kirliJson();
});
function onayHazirla(){
    var n = kirliGuncelle();
    var msg = 'Sayım fişi ONAYLANIP KAPATILACAK. Tüm farklar stoğa işlenecek ve fiş bir daha düzenlenemeyecek.';
    if (n) msg += '\n\nKaydedilmemiş ' + n + ' satır da işleme dahil edilecek.';
    var sayilmayan = Array.prototype.filter.call(document.querySelectorAll('#kalemlerTbody tr[data-detay-id]:not(.sayildi)'), function(tr){
        var i = tr.querySelector('.sayilan-input'); return !(i && kirliMi(i));
    }).length;
    if (sayilmayan) msg += '\n\nDİKKAT: ' + sayilmayan + ' satır henüz sayılmadı (işaretsiz). Bu satırlardaki mevcut değerler olduğu gibi işlenecek.';
    if (!confirm(msg + '\n\nDevam edilsin mi?')) return false;
    document.querySelector('#onayForm .sayilan-json').value = kirliJson();
    return true;
}
window.addEventListener('beforeunload', function(e){
    if (window.__gonderiliyor) return;
    if (kirliGuncelle()) { e.preventDefault(); e.returnValue = ''; }
});
document.querySelectorAll('form').forEach(function(f){ f.addEventListener('submit', function(){ window.__gonderiliyor = true; }); });
</script>
