<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!function_exists('sayimDurumAd')) { function sayimDurumAd($d) { return ['taslak'=>'Taslak','onayli'=>'Onaylı','iptal'=>'İptal'][$d] ?? $d; } }
if (!function_exists('sayimDurumRenk')) { function sayimDurumRenk($d) { return ['taslak'=>'warning','onayli'=>'success','iptal'=>'secondary'][$d] ?? 'secondary'; } }
if (!function_exists('kasaIslemAd')) { function kasaIslemAd($i) { return ['tahsilat'=>'Tahsilat','tediye'=>'Tediye','virman'=>'Virman','gelir'=>'Gelir','gider'=>'Gider','acilis'=>'Açılış'][$i] ?? $i; } }
if (!function_exists('kasaTipiAd')) { function kasaTipiAd($t) { return ['nakit'=>'Nakit Kasa','banka'=>'Banka Hesabı','pos'=>'POS / Kredi Kartı'][$t] ?? $t; } }
if (!function_exists('safeRedirect')) {
    function safeRedirect($u) {
        if (!headers_sent()) { header('Location: '.$u); exit; }
        echo '<meta http-equiv="refresh" content="0;url='.htmlspecialchars($u).'"><script>location.replace('.json_encode($u).');</script>';
        exit;
    }
}

checkCSRF();
$db = getDB();
try {
    $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `stok_sayim` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>stok_sayim</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}

$hata = '';

$kategoriler = $db->query("SELECT `id`,`ad` FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tarih = clean($_POST['tarih'] ?? date('Y-m-d'));
    $aciklama = clean(trim($_POST['aciklama'] ?? ''));
    $kategori_id = safeInt($_POST['kategori_id'] ?? 0);
    $on_yukle = !empty($_POST['on_yukle']);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih)) {
        $hata = 'Geçersiz tarih.';
    } else {
        try {
            $db->beginTransaction();
            $fis_no = generateSayimFisNo($db);

            $st = $db->prepare("INSERT INTO `stok_sayim`
                (`fis_no`,`tarih`,`aciklama`,`durum`,`kategori_id`,`created_by`)
                VALUES (?,?,?,?,?,?)");
            $st->execute([$fis_no, $tarih, $aciklama, 'taslak', $kategori_id ?: null, $_SESSION['user_id'] ?? null]);
            $sayim_id = (int)$db->lastInsertId();

            // Ön-yükleme: kategoriye ait (veya tüm) ürünleri detaya ekle
            if ($on_yukle) {
                $sql = "SELECT `id`,`miktar`,`alis_fiyat` FROM `stok` WHERE `is_active`=1";
                $params = [];
                if ($kategori_id) {
                    $sql .= " AND `kategori_id` = ?";
                    $params[] = $kategori_id;
                }
                $sStmt = $db->prepare($sql);
                $sStmt->execute($params);
                $urunler = $sStmt->fetchAll();
                $ins = $db->prepare("INSERT INTO `stok_sayim_detay`
                    (`sayim_id`,`stok_id`,`sistem_miktar`,`sayilan_miktar`,`fark`,`birim_fiyat`,`fark_tutar`)
                    VALUES (?,?,?,?,0,?,0)");
                foreach ($urunler as $u) {
                    $ins->execute([$sayim_id, $u['id'], $u['miktar'], $u['miktar'], $u['alis_fiyat']]);
                }
            }

            $db->commit();
            logActivity('sayim_olustur', "Sayım fişi: $fis_no");
            safeRedirect(url('stok_sayim_duzenle', ['id'=>$sayim_id]));
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata: ' . $e->getMessage();
        }
    }
}
?>

<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header bg-success text-white">
        <strong><i class="fas fa-clipboard-check"></i> Yeni Stok Sayım Fişi</strong>
    </div>
    <div class="card-body">
        <div class="alert alert-info">
            <i class="fas fa-info-circle"></i> Sayım fişi oluşturduktan sonra ürünleri tek tek ekleyebilir veya tüm ürünleri/kategoriyi ön-yükleyip sayılan miktarları girebilirsiniz. Onaylayana kadar stok etkilenmez.
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Sayım Tarihi *</label>
                    <input type="date" name="tarih" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Kategori (Opsiyonel)</label>
                    <select name="kategori_id" class="form-select">
                        <option value="0">Tüm Kategoriler</option>
                        <?php foreach ($kategoriler as $k): ?>
                            <option value="<?= $k['id'] ?>"><?= htmlspecialchars($k['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Belirli kategoriyi sayıyorsanız seçin.</small>
                </div>
                <div class="col-md-5 mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" name="aciklama" class="form-control" maxlength="500" placeholder="Örn: Yıl sonu sayımı, depo sayımı...">
                </div>
            </div>
            <div class="mb-3 form-check">
                <input type="checkbox" class="form-check-input" name="on_yukle" id="onYukle" checked>
                <label class="form-check-label" for="onYukle">
                    <strong>Ürünleri ön-yükle</strong> — Seçili kategoriye ait (veya tüm aktif) ürünleri sistem miktarlarıyla otomatik ekle. Siz sadece sayılan miktarları gireceksiniz.
                </label>
            </div>
            <button type="submit" class="btn btn-success btn-lg"><i class="fas fa-arrow-right"></i> Oluştur ve Devam Et</button>
            <a href="<?= url('stok_sayim') ?>" class="btn btn-secondary btn-lg">İptal</a>
        </form>
    </div>
</div>
