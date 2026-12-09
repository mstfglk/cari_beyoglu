<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Bu sayfaya sadece yönetici erişebilir.</div>'; return; }
checkCSRF();

$db = getDB();

function mukerrerleriBul(PDO $db, $tablo, $noKolon) {
    $tablo = preg_replace('/[^a-z_]/i', '', $tablo);
    $noKolon = preg_replace('/[^a-z_]/i', '', $noKolon);

    try {
        $sql = "
            SELECT f.id, f.$noKolon as belge_no, f.cari_id, c.kod as cari_kod, c.ad as cari_ad,
                   f.tarih, f.genel_toplam, f.durum, f.created_at, f.created_by,
                   u.full_name as olusturan
            FROM `$tablo` f
            JOIN `cariler` c ON f.cari_id = c.id
            LEFT JOIN `users` u ON f.created_by = u.id
            WHERE f.durum = 'iptal'
              AND EXISTS (
                  SELECT 1 FROM `$tablo` f2
                  WHERE f2.cari_id = f.cari_id
                    AND ABS(f2.genel_toplam - f.genel_toplam) < 0.01
                    AND f2.id != f.id
                    AND ABS(TIMESTAMPDIFF(SECOND, f.created_at, f2.created_at)) <= 180
              )
            ORDER BY f.cari_id, f.created_at
        ";
        return $db->query($sql)->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

$mesaj = ''; $hata = '';

// === SİLME İŞLEMİ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'temizle') {
    $secilenIds = $_POST['sil_ids'] ?? [];
    $tablo = clean($_POST['tablo'] ?? '');

    if (!in_array($tablo, ['satis_fisleri', 'faturalar'], true)) {
        $hata = 'Geçersiz tablo!';
    } elseif (empty($secilenIds)) {
        $hata = 'Silinecek kayıt seçilmedi!';
    } else {
        $silindi = 0; $atlandi = 0; $hatalar = [];
        $kalemTablo = $tablo === 'satis_fisleri' ? 'satis_fis_kalemler' : 'fatura_kalemler';
        $kalemFk    = $tablo === 'satis_fisleri' ? 'fis_id' : 'fatura_id';
        $noKolon = $tablo === 'satis_fisleri' ? 'fis_no' : 'fatura_no';
        $fkKolon = $tablo === 'satis_fisleri' ? 'satis_fis_id' : 'fatura_id';

        $db->beginTransaction();
        try {
            foreach ($secilenIds as $id) {
                $id = (int)$id;
                if ($id <= 0) continue;

                $st = $db->prepare("SELECT * FROM `$tablo` WHERE id = ?");
                $st->execute([$id]);
                $kayit = $st->fetch();
                if (!$kayit) { $atlandi++; continue; }

                if ($kayit['durum'] !== 'iptal') {
                    $hatalar[] = "Kayıt #$id aktif — atlandı (sadece iptal kayıtlar silinebilir)";
                    $atlandi++; continue;
                }

                $belgeNo = $kayit[$noKolon];

                // 1) Cari hareketleri sil
                try {
                    $db->prepare("DELETE FROM `hareketler` WHERE `$fkKolon` = ?")->execute([$id]);
                } catch (Exception $e) {}

                // 2) Kasa hareketleri sil
                try {
                    $db->prepare("DELETE FROM `kasa_hareketler` WHERE belge_no = ? OR fis_no = ?")->execute([$belgeNo, $belgeNo]);
                } catch (Exception $e) {}

                // 3) Kalemleri sil
                $db->prepare("DELETE FROM `$kalemTablo` WHERE `$kalemFk` = ?")->execute([$id]);
                // Stok hareket bağlarını temizle (yetim satır kalmasın)
                try { $db->prepare("DELETE FROM `stok_hareketler` WHERE `$fkKolon` = ?")->execute([$id]); } catch (Exception $e) {}

                // 4) Ana kaydı sil
                $db->prepare("DELETE FROM `$tablo` WHERE id = ?")->execute([$id]);

                logActivity('mukerrer_temizlik', "Mükerrer $tablo silindi: $belgeNo (id=$id)");
                $silindi++;
            }
            $db->commit();
            $mesajIcerik = "<strong>$silindi</strong> mükerrer kayıt silindi.";
            if ($atlandi > 0) $mesajIcerik .= " <strong>$atlandi</strong> atlandı.";
            if ($hatalar) $mesajIcerik .= "<br><small>" . implode('<br>', array_map('htmlspecialchars', $hatalar)) . "</small>";

            setFlash('success', $mesajIcerik);
            redirectTo('mukerrer_temizlik');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hata = 'Hata oluştu: ' . $e->getMessage();
        }
    }
}

$satisIptal = mukerrerleriBul($db, 'satis_fisleri', 'fis_no');
$faturaIptal = mukerrerleriBul($db, 'faturalar', 'fatura_no');

function grupla($kayitlar) {
    $gruplar = [];
    foreach ($kayitlar as $k) {
        $key = $k['cari_id'] . '_' . round($k['genel_toplam'], 2) . '_' . substr($k['created_at'], 0, 16);
        if (!isset($gruplar[$key])) {
            $gruplar[$key] = ['cari_kod' => $k['cari_kod'], 'cari_ad' => $k['cari_ad'], 'tutar' => $k['genel_toplam'], 'created' => $k['created_at'], 'kayitlar' => []];
        }
        $gruplar[$key]['kayitlar'][] = $k;
    }
    return array_filter($gruplar, function($g) { return count($g['kayitlar']) >= 2; });
}

$satisGruplar  = grupla($satisIptal);
$faturaGruplar = grupla($faturaIptal);
$toplamSatis  = array_sum(array_map(function($g) { return count($g['kayitlar']); }, $satisGruplar));
$toplamFatura = array_sum(array_map(function($g) { return count($g['kayitlar']); }, $faturaGruplar));
?>

<h2 class="mb-3"><i class="fas fa-broom"></i> Mükerrer Kayıt Temizliği</h2>

<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="alert alert-info">
    <h6 class="mb-2"><i class="fas fa-info-circle"></i> Nasıl Çalışır?</h6>
    <p class="mb-1">Yanlışlıkla çift basılma, sabırsız tıklama vb. sebeplerle aynı belgenin <strong>iptal edilmiş</strong> kopyaları varsa burada listelenir ve güvenle silinir.</p>
    <p class="mb-1"><strong>Tespit:</strong> Aynı cari + aynı tutar + 3 dakika içinde + iptal durumu.</p>
    <p class="mb-0 text-danger"><strong>⚠️ Sadece iptal kayıtlar silinir.</strong> Aktif kayıtlar bu sayfadan asla silinemez.</p>
</div>

<div class="row mb-3">
    <div class="col-md-6">
        <div class="card border-warning">
            <div class="card-body text-center">
                <h6 class="text-muted">Mükerrer Satış Fişleri</h6>
                <h2 class="<?= $toplamSatis > 0 ? 'text-warning' : 'text-success' ?>"><?= $toplamSatis ?></h2>
                <small class="text-muted"><?= count($satisGruplar) ?> grupta</small>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card border-warning">
            <div class="card-body text-center">
                <h6 class="text-muted">Mükerrer Faturalar</h6>
                <h2 class="<?= $toplamFatura > 0 ? 'text-warning' : 'text-success' ?>"><?= $toplamFatura ?></h2>
                <small class="text-muted"><?= count($faturaGruplar) ?> grupta</small>
            </div>
        </div>
    </div>
</div>

<?php
function renderGruplar($gruplar, $tablo, $baslik) {
    if (empty($gruplar)) {
        echo '<div class="card mb-3"><div class="card-body text-center text-success py-4"><i class="fas fa-check-circle fa-3x mb-2"></i><p class="mb-0">'.htmlspecialchars($baslik).' için mükerrer kayıt yok 🎉</p></div></div>';
        return;
    }
?>
<form method="POST" id="<?= htmlspecialchars($tablo) ?>Form" onsubmit="return confirm('Seçili kayıtlar SİLİNECEK ve geri alınamayacak. Devam edilsin mi?');">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="temizle">
    <input type="hidden" name="tablo" value="<?= htmlspecialchars($tablo) ?>">

    <div class="card mb-3 border-warning">
        <div class="card-header bg-warning text-dark d-flex justify-content-between flex-wrap gap-2">
            <h6 class="mb-0"><i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($baslik) ?></h6>
            <div>
                <button type="button" class="btn btn-sm btn-light" onclick="tumunuSec('<?= htmlspecialchars($tablo) ?>Form', true)">Tümünü Seç</button>
                <button type="button" class="btn btn-sm btn-light" onclick="tumunuSec('<?= htmlspecialchars($tablo) ?>Form', false)">Temizle</button>
                <button type="button" class="btn btn-sm btn-dark" onclick="ilkleriBirak('<?= htmlspecialchars($tablo) ?>Form')"><i class="fas fa-magic"></i> Her gruptan ilki hariç seç</button>
            </div>
        </div>
        <div class="card-body p-0">
            <?php foreach ($gruplar as $g): ?>
            <div class="border-bottom p-3">
                <div class="row mb-2">
                    <div class="col-md-6"><strong><?= htmlspecialchars($g['cari_kod'].' - '.$g['cari_ad']) ?></strong></div>
                    <div class="col-md-3"><span class="badge bg-secondary"><?= date('d.m.Y H:i', strtotime($g['created'])) ?></span></div>
                    <div class="col-md-3 text-end fw-bold text-danger"><?= formatMoney($g['tutar']) ?> ₺ × <?= count($g['kayitlar']) ?> kayıt</div>
                </div>
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr><th width="40"><input type="checkbox" onchange="grupSec(this)"></th><th>Belge No</th><th>Oluşturan</th><th>Saat</th><th>Durum</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($g['kayitlar'] as $k): ?>
                        <tr>
                            <td><input type="checkbox" name="sil_ids[]" value="<?= (int)$k['id'] ?>" class="form-check-input"></td>
                            <td><code><?= htmlspecialchars($k['belge_no']) ?></code></td>
                            <td><?= htmlspecialchars($k['olusturan'] ?? '-') ?></td>
                            <td><?= date('H:i:s', strtotime($k['created_at'])) ?></td>
                            <td><span class="badge bg-danger">İptal</span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-danger"><i class="fas fa-trash"></i> Seçili Mükerrer Kayıtları Sil</button>
        </div>
    </div>
</form>
<?php
}
?>

<?php renderGruplar($satisGruplar, 'satis_fisleri', 'Satış Fişleri'); ?>
<?php renderGruplar($faturaGruplar, 'faturalar', 'Faturalar'); ?>

<script>
function tumunuSec(formId, sec) {
    document.getElementById(formId).querySelectorAll('input[name="sil_ids[]"]').forEach(function(cb) { cb.checked = sec; });
}
function grupSec(headerCb) {
    headerCb.closest('table').querySelectorAll('input[name="sil_ids[]"]').forEach(function(cb) { cb.checked = headerCb.checked; });
}
function ilkleriBirak(formId) {
    document.getElementById(formId).querySelectorAll('.border-bottom').forEach(function(grup) {
        grup.querySelectorAll('input[name="sil_ids[]"]').forEach(function(cb, idx) { cb.checked = (idx !== 0); });
    });
}
</script>
