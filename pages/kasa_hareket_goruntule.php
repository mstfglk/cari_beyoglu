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


$id = safeInt($_GET['id'] ?? 0);
if (!$id) { echo '<div class="alert alert-danger">Hareket ID gerekli.</div>'; return; }

$st = $db->prepare("SELECT kh.*,
    k.kod AS kasa_kod, k.ad AS kasa_ad, k.tip AS kasa_tip,
    c.kod AS cari_kod, c.ad AS cari_ad,
    ks.ad AS karsi_kasa_ad,
    u.full_name AS olusturan
    FROM `kasa_hareketler` kh
    LEFT JOIN `kasalar` k ON kh.kasa_id = k.id
    LEFT JOIN `cariler` c ON kh.cari_id = c.id
    LEFT JOIN `kasalar` ks ON kh.karsi_kasa_id = ks.id
    LEFT JOIN `users` u ON kh.created_by = u.id
    WHERE kh.id=?");
$st->execute([$id]);
$h = $st->fetch();
if (!$h) { echo '<div class="alert alert-danger">Hareket bulunamadı.</div>'; return; }

$islemRenk = ['tahsilat'=>'success','tediye'=>'danger','virman'=>'primary','gelir'=>'info','gider'=>'warning','acilis'=>'secondary'];
?>

<?php if (!empty($_GET['guncellendi'])): ?>
<div class="alert alert-success"><i class="fas fa-check-circle"></i> Kasa hareketi güncellendi.</div>
<?php endif; ?>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>
            <i class="fas fa-file-alt"></i> Kasa Hareketi Detayı —
            <span class="badge bg-<?= $islemRenk[$h['islem_tipi']] ?? 'secondary' ?>"><?= kasaIslemAd($h['islem_tipi']) ?></span>
        </strong>
        <div>
            <?= navBackButton(url('kasa_ekstre', ['id'=>$h['kasa_id']]), 'Geri', 'btn-sm btn-outline-secondary') ?>
            <?php if ($h['islem_tipi'] !== 'acilis'): ?>
                <a href="<?= url('kasa_hareket_duzenle', ['id'=>$h['id']]) ?>" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i> Düzenle</a>
            <?php endif; ?>
            <?php if (isAdmin() && $h['islem_tipi'] !== 'acilis'): ?>
                <a href="<?= url('kasa_hareket_sil', ['id'=>$h['id']]) ?>" class="btn btn-sm btn-danger"
                   onclick="return confirm('Bu hareketi tüm bağlantılarıyla birlikte SİLMEK istediğinize emin misiniz? Cari/karşı kasa otomatik geri alınır.');">
                    <i class="fas fa-trash"></i> Sil
                </a>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <table class="table table-bordered">
            <tr><th width="200">Fiş No</th><td><strong><?= htmlspecialchars($h['fis_no'] ?? '-') ?></strong></td></tr>
            <tr><th>Tarih</th><td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td></tr>
            <tr><th>Kasa</th><td><?= htmlspecialchars($h['kasa_kod'].' - '.$h['kasa_ad']) ?> (<?= kasaTipiAd($h['kasa_tip']) ?>)</td></tr>
            <tr><th>İşlem Tipi</th><td><?= kasaIslemAd($h['islem_tipi']) ?></td></tr>
            <tr><th>Yön</th><td>
                <?php if ($h['tip']==='giris'): ?>
                    <span class="badge bg-success">GİRİŞ</span>
                <?php else: ?>
                    <span class="badge bg-danger">ÇIKIŞ</span>
                <?php endif; ?>
            </td></tr>
            <tr><th>Tutar</th><td><h4><?= formatMoney($h['tutar']) ?> ₺</h4></td></tr>
            <tr><th>Hareket Sonrası Bakiye</th><td><?= formatMoney($h['kasa_bakiye']) ?> ₺</td></tr>
            <?php if ($h['cari_ad']): ?>
                <tr><th>İlgili Cari</th>
                    <td>
                        <a href="<?= url('ekstre', ['cari_id'=>$h['cari_id']]) ?>">
                            <?= htmlspecialchars($h['cari_kod'].' - '.$h['cari_ad']) ?>
                        </a>
                    </td></tr>
            <?php endif; ?>
            <?php if ($h['karsi_kasa_ad']): ?>
                <tr><th>Karşı Kasa</th>
                    <td>
                        <a href="<?= url('kasa_ekstre', ['id'=>$h['karsi_kasa_id']]) ?>">
                            <?= htmlspecialchars($h['karsi_kasa_ad']) ?>
                        </a>
                    </td></tr>
            <?php endif; ?>
            <?php if ($h['belge_no']): ?>
                <tr><th>Belge No</th><td><?= htmlspecialchars($h['belge_no']) ?></td></tr>
            <?php endif; ?>
            <tr><th>Açıklama</th><td><?= htmlspecialchars($h['aciklama'] ?? '-') ?></td></tr>
            <tr><th>Oluşturan</th><td><?= htmlspecialchars($h['olusturan'] ?? '-') ?> — <?= date('d.m.Y H:i', strtotime($h['created_at'])) ?></td></tr>
        </table>
    </div>
</div>
