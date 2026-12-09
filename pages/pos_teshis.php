<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Sadece yönetici erişebilir.</div>'; return; }
$db = getDB();

// === TUTARSIZLIK TESPİTİ ===
// Nakit/kart/havale ödemesi ile kesilmiş satış fişleri
// ama karşılığında kasa_hareketler tablosunda tahsilat YAZILMAMIŞ olanlar

$sorunlular = [];
try {
    $st = $db->query("
        SELECT sf.id, sf.fis_no, sf.tarih, sf.odeme_tipi, sf.genel_toplam, sf.durum,
               c.kod as cari_kod, c.ad as cari_ad,
               (SELECT COUNT(*) FROM `kasa_hareketler` kh
                WHERE kh.fis_no = sf.fis_no
                  AND kh.islem_tipi='tahsilat') as kasa_hareket_sayisi
        FROM `satis_fisleri` sf
        JOIN `cariler` c ON sf.cari_id = c.id
        WHERE sf.durum='aktif'
          AND sf.odeme_tipi IN ('nakit','kart','havale')
        HAVING kasa_hareket_sayisi = 0
        ORDER BY sf.tarih DESC, sf.id DESC
    ");
    $sorunlular = $st->fetchAll();
} catch (Exception $e) {
    echo '<div class="alert alert-danger">Sorgu hatası: ' . htmlspecialchars($e->getMessage()) . '</div>';
    return;
}

// Ödeme tipi bazlı kırılım
$tipToplamlar = ['nakit'=>0, 'kart'=>0, 'havale'=>0];
foreach ($sorunlular as $s) {
    $tipToplamlar[$s['odeme_tipi']] = ($tipToplamlar[$s['odeme_tipi']] ?? 0) + (float)$s['genel_toplam'];
}
$topEksik = array_sum($tipToplamlar);

// === DÜZELTME İŞLEMİ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'duzelt') {
    checkCSRF();
    $secilenler = $_POST['fis_ids'] ?? [];
    $duzeltildi = 0; $hatali = 0;

    foreach ($secilenler as $fid) {
        $fid = (int)$fid;
        if ($fid <= 0) continue;

        try {
            $db->beginTransaction();

            // Fiş bilgilerini çek
            $fSt = $db->prepare("SELECT * FROM `satis_fisleri` WHERE id=? AND durum='aktif'");
            $fSt->execute([$fid]);
            $fis = $fSt->fetch();
            if (!$fis) { $db->rollBack(); continue; }

            // Kasa tipi belirleme
            $kasaTipMap = ['nakit' => 'nakit', 'kart' => 'pos', 'havale' => 'banka'];
            $aranan_tip = $kasaTipMap[$fis['odeme_tipi']] ?? null;
            if (!$aranan_tip) { $db->rollBack(); $hatali++; continue; }

            $kf = $db->prepare("SELECT id FROM `kasalar` WHERE tip=? AND is_active=1 ORDER BY id ASC LIMIT 1");
            $kf->execute([$aranan_tip]);
            $kasa_id = $kf->fetchColumn();
            if (!$kasa_id) { $db->rollBack(); $hatali++; continue; }

            // Cariye tahsilat hareket yaz (varsa atla)
            $hCheck = $db->prepare("SELECT id FROM `hareketler` WHERE satis_fis_id=? AND belge_tipi='Tahsilat'");
            $hCheck->execute([$fid]);
            $mevcut_hareket_id = $hCheck->fetchColumn();

            if (!$mevcut_hareket_id) {
                $tahsilatAciklama = 'Satış Tahsilatı (' . $fis['odeme_tipi'] . ') - Fiş: ' . $fis['fis_no'] . ' [Otomatik düzeltme]';
                $db->prepare("INSERT INTO `hareketler` (`cari_id`,`satis_fis_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                    ->execute([$fis['cari_id'], $fid, $fis['tarih'], $fis['fis_no'], 'Tahsilat', $tahsilatAciklama, 0, $fis['genel_toplam'], $_SESSION['user_id']]);
                $mevcut_hareket_id = $db->lastInsertId();

                // Cari bakiyesini tek güvenilir kaynaktan (hareketler SUM'ı) yeniden hesapla
                updateCariBakiye($fis['cari_id']);
            }

            // Kasa hareketi yaz
            kasaHareketYaz($db, [
                'kasa_id'    => $kasa_id,
                'tarih'      => $fis['tarih'],
                'tip'        => 'giris',
                'islem_tipi' => 'tahsilat',
                'tutar'      => $fis['genel_toplam'],
                'cari_id'    => $fis['cari_id'],
                'hareket_id' => $mevcut_hareket_id,
                'fis_no'     => $fis['fis_no'],
                'belge_no'   => $fis['fis_no'],
                'aciklama'   => 'Satış Tahsilatı (' . $fis['odeme_tipi'] . ') - Fiş: ' . $fis['fis_no'] . ' [Otomatik düzeltme]',
            ]);

            $db->commit();
            logActivity('pos_tutarsizlik_duzelt', "Fiş #$fid ({$fis['fis_no']}) için tahsilat düzeltmesi yapıldı");
            $duzeltildi++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $hatali++;
        }
    }

    setFlash('success', "<strong>$duzeltildi</strong> fiş için tahsilat düzeltmesi yapıldı." . ($hatali > 0 ? " <strong class='text-warning'>$hatali</strong> hatalı." : ''));
    redirectTo('pos_teshis');
}
?>

<h2 class="mb-3"><i class="fas fa-stethoscope text-warning"></i> POS/Tahsilat Tutarsızlık Teşhisi</h2>

<div class="alert alert-info">
    <h6 class="mb-2"><i class="fas fa-info-circle"></i> Bu Sayfa Ne Yapar?</h6>
    <p class="mb-2">
        Sistem geçmişinde bir bug vardı: <strong>Kart</strong> ödemesi seçilen satışlarda kasa mapping'i yanlıştı
        (<code>'kart' → 'kart'</code> aranıyor ama kasa tipi <code>'pos'</code>). Bu yüzden:
    </p>
    <ul class="mb-2">
        <li>Satış fişi <strong>hareketler</strong> tablosunda görünüyor ✅</li>
        <li>Ama <strong>kasa_hareketler</strong> tablosuna tahsilat yazılmamış olabilir ❌</li>
        <li>Sonuç: Dashboard'da <strong>Toplam Tahsilat</strong> eksik görünüyor</li>
    </ul>
    <p class="mb-0">Aşağıda tespit edilen fişleri seç ve "Düzelt" tuşuna bas → sistem eksik tahsilatları otomatik oluşturur.</p>
</div>

<?php if (empty($sorunlular)): ?>
    <div class="card border-success">
        <div class="card-body text-center py-5">
            <i class="fas fa-check-circle text-success" style="font-size:64px;"></i>
            <h4 class="mt-3 text-success">Tebrikler kral! 🎉</h4>
            <p class="mb-0">Tüm nakit/kart/havale satışlarınızın kasa hareketi mevcut. Tutarsızlık yok.</p>
        </div>
    </div>
<?php else: ?>

<!-- ÖZET KARTLAR -->
<div class="row mb-3">
    <div class="col-md-3">
        <div class="card bg-danger text-white">
            <div class="card-body text-center py-3">
                <h6 class="mb-1">Toplam Sorunlu Fiş</h6>
                <h3 class="mb-0"><?= count($sorunlular) ?></h3>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-success text-white">
            <div class="card-body text-center py-3">
                <h6 class="mb-1">💵 Nakit Eksik</h6>
                <h4 class="mb-0"><?= formatMoney($tipToplamlar['nakit']) ?> ₺</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-primary text-white">
            <div class="card-body text-center py-3">
                <h6 class="mb-1">🏦 Havale Eksik</h6>
                <h4 class="mb-0"><?= formatMoney($tipToplamlar['havale']) ?> ₺</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-warning text-dark">
            <div class="card-body text-center py-3">
                <h6 class="mb-1">💳 POS/Kart Eksik</h6>
                <h4 class="mb-0"><?= formatMoney($tipToplamlar['kart']) ?> ₺</h4>
            </div>
        </div>
    </div>
</div>

<form method="POST" onsubmit="return confirm('Seçili fişler için OTOMATİK tahsilat kaydı oluşturulacak. Devam edilsin mi?');">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="duzelt">

    <div class="card">
        <div class="card-header bg-warning d-flex justify-content-between align-items-center">
            <h6 class="mb-0"><i class="fas fa-list"></i> Tutarsız Satış Fişleri (<?= count($sorunlular) ?>)</h6>
            <div>
                <button type="button" class="btn btn-sm btn-light" onclick="secTumFisler(true)">Tümünü Seç</button>
                <button type="button" class="btn btn-sm btn-light" onclick="secTumFisler(false)">Temizle</button>
                <button type="submit" class="btn btn-sm btn-dark"><i class="fas fa-magic"></i> Seçilenleri Düzelt</button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th width="40"><input type="checkbox" id="tumSec" onchange="secTumFisler(this.checked)"></th>
                            <th>Tarih</th>
                            <th>Fiş No</th>
                            <th>Cari</th>
                            <th>Ödeme</th>
                            <th class="text-end">Tutar</th>
                            <th>Görüntüle</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sorunlular as $s):
                            $odemeRenk = ['nakit'=>'success','kart'=>'warning','havale'=>'primary'][$s['odeme_tipi']] ?? 'secondary';
                            $odemeAd = ['nakit'=>'💵 Nakit','kart'=>'💳 POS/Kart','havale'=>'🏦 Havale'][$s['odeme_tipi']] ?? $s['odeme_tipi'];
                        ?>
                        <tr>
                            <td><input type="checkbox" name="fis_ids[]" value="<?= $s['id'] ?>" class="form-check-input fis-cb"></td>
                            <td><?= date('d.m.Y', strtotime($s['tarih'])) ?></td>
                            <td><code><?= htmlspecialchars($s['fis_no']) ?></code></td>
                            <td>
                                <?= htmlspecialchars($s['cari_kod']) ?>
                                <small class="d-block text-muted"><?= htmlspecialchars($s['cari_ad']) ?></small>
                            </td>
                            <td><span class="badge bg-<?= $odemeRenk ?>"><?= $odemeAd ?></span></td>
                            <td class="text-end fw-bold"><?= formatMoney($s['genel_toplam']) ?> ₺</td>
                            <td>
                                <a href="<?= url('satis_fis_goruntule', ['id' => $s['id']]) ?>" target="_blank" class="btn btn-sm btn-outline-primary">
                                    <i class="fas fa-eye"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-secondary fw-bold">
                        <tr>
                            <td colspan="5">TOPLAM EKSİK TAHSİLAT</td>
                            <td class="text-end text-danger"><?= formatMoney($topEksik) ?> ₺</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</form>

<script>
function secTumFisler(secili) {
    document.querySelectorAll('.fis-cb').forEach(cb => cb.checked = secili);
    document.getElementById('tumSec').checked = secili;
}
</script>

<?php endif; ?>
