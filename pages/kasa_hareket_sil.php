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

if (!isAdmin()) { echo '<div class="alert alert-danger">Yetkiniz yok.</div>'; return; }

$db = getDB();
try {
    $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1");
} catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kasa_hareketler` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5>
              <p><strong>kasa_hareketler</strong> tablosu bulunamadı. v3.1 paketindeki <code>includes/config.php</code> sunucuya yüklenmemiş olabilir.</p>
              <p>Lütfen <code>includes/config.php</code>\'i üzerine yazın ve ana sayfayı yenileyin.</p></div>';
        return;
    }
}


$id = safeInt($_GET['id'] ?? $_POST['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Hareket ID gerekli.</div>'; return; }

$st = $db->prepare("SELECT * FROM `kasa_hareketler` WHERE `id`=?");
$st->execute([$id]);
$h = $st->fetch();
if (!$h) { echo '<div class="alert alert-danger">Hareket bulunamadı.</div>'; return; }

if ($h['islem_tipi'] === 'acilis') {
    echo '<div class="alert alert-warning">Açılış hareketi buradan silinemez. Kasa düzenle sayfasından açılış bakiyesini 0 yapın.</div>';
    echo '<a href="'.url('kasa_duzenle', ['id'=>$h['kasa_id']]).'" class="btn btn-warning">Kasayı Düzenle</a>';
    return;
}

// Kredi kartı ödemesine bağlı hareket: kart ödemesi tarafından yönetilir
if (function_exists('kkKasaHareketOdemesi') && ($kkOd = kkKasaHareketOdemesi($db, (int)$h['id']))) {
    echo '<div class="alert alert-warning"><i class="fas fa-credit-card"></i> Bu kasa hareketi bir <strong>kredi kartı ödemesine</strong> bağlı ('
        . htmlspecialchars($kkOd['banka_ad'] . ' ****' . $kkOd['son_dort']) . ', ' . formatMoney($kkOd['tutar']) . ' ₺).<br>'
        . 'Kart borcu ile kasanın tutarlı kalması için ödemeyi <strong>Kredi Kartı Ödemeleri</strong> ekranından düzenleyin veya silin.</div>';
    echo '<a href="' . url('kk_odeme_ekle', ['duzenle' => $kkOd['id'], 'donus' => 'liste']) . '" class="btn btn-warning"><i class="fas fa-edit"></i> Ödemeyi Düzenle</a> ';
    echo '<a href="' . url('kk_odemeler', ['kart' => $kkOd['kart_id']]) . '" class="btn btn-outline-primary">Ödemeler</a> ';
    echo '<a href="' . url('kasa_hareket_goruntule', ['id' => $h['id']]) . '" class="btn btn-secondary">Geri</a>';
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCSRF();
    try {
        $db->beginTransaction();

        $kasa_id = $h['kasa_id'];
        $karsi_kasa_id = null;
        $etkilenen_cari_id = null;

        // 1) Bağlı cari hareketini sil
        if ($h['hareket_id']) {
            $cst = $db->prepare("SELECT `cari_id` FROM `hareketler` WHERE `id`=?");
            $cst->execute([$h['hareket_id']]);
            $ch = $cst->fetch();
            if ($ch) {
                $etkilenen_cari_id = $ch['cari_id'];
                $db->prepare("DELETE FROM `hareketler` WHERE `id`=?")->execute([$h['hareket_id']]);
            }
        }

        // 2) Virman karşı hareketini sil
        if ($h['karsi_hareket_id']) {
            $kst = $db->prepare("SELECT * FROM `kasa_hareketler` WHERE `id`=?");
            $kst->execute([$h['karsi_hareket_id']]);
            $kh = $kst->fetch();
            if ($kh) {
                $karsi_kasa_id = $kh['kasa_id'];
                $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$kh['id']]);
            }
        }

        // 3) Kendi kaydını sil
        $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$id]);

        // 4) Bakiyeleri kalan gerçek hareket kayıtlarından baştan hesapla
        // (kasalar.bakiye'yi delta ile yamamak yerine — silinen satırdan SONRAKİ
        // tüm satırların kasa_bakiye fotoğrafı da bu şekilde doğru kalır)
        updateKasaBakiye($kasa_id);
        if ($karsi_kasa_id) {
            updateKasaBakiye($karsi_kasa_id);
        }
        if ($etkilenen_cari_id) {
            updateCariBakiye($etkilenen_cari_id);
        }

        $db->commit();
        logActivity('kasa_hareket_sil', "Kasa hareketi #$id silindi (tip={$h['islem_tipi']}, tutar={$h['tutar']})");
        safeRedirect(url('kasa_ekstre', ['id'=>$h['kasa_id']]));
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        logActivity('kasa_hareket_sil_hata', $e->getMessage()); echo '<div class="alert alert-danger">İşlem sırasında bir hata oluştu. Hata loglandı, yönetici incelenmek üzere bilgilendirildi.</div>';
        return;
    }
}
?>

<div class="card">
    <div class="card-header bg-danger text-white">
        <strong><i class="fas fa-trash"></i> Kasa Hareketini Sil — Onay</strong>
    </div>
    <div class="card-body">
        <div class="alert alert-warning">
            <h5><i class="fas fa-exclamation-triangle"></i> Dikkat!</h5>
            <p>Bu hareketi silmek üzeresiniz. Şunlar yapılacak:</p>
            <ul>
                <li>Kasa bakiyesi <strong><?= formatMoney($h['tutar']) ?> ₺</strong> kadar geri alınacak.</li>
                <?php if ($h['hareket_id']): ?>
                    <li>İlgili cari hareketi silinecek ve cari bakiye geri alınacak.</li>
                <?php endif; ?>
                <?php if ($h['karsi_hareket_id']): ?>
                    <li>Karşı kasa hareketi de silinecek (virman çift kayıt geri alımı).</li>
                <?php endif; ?>
            </ul>
        </div>
        <table class="table">
            <tr><th>Fiş No</th><td><?= htmlspecialchars($h['fis_no']) ?></td></tr>
            <tr><th>Tarih</th><td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td></tr>
            <tr><th>İşlem</th><td><?= kasaIslemAd($h['islem_tipi']) ?> / <?= strtoupper($h['tip']) ?></td></tr>
            <tr><th>Tutar</th><td><strong><?= formatMoney($h['tutar']) ?> ₺</strong></td></tr>
            <tr><th>Açıklama</th><td><?= htmlspecialchars($h['aciklama']) ?></td></tr>
        </table>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $h['id'] ?>">
            <button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Evet, Sil</button>
            <a href="<?= url('kasa_hareket_goruntule', ['id'=>$h['id']]) ?>" class="btn btn-secondary">Vazgeç</a>
        </form>
    </div>
</div>
