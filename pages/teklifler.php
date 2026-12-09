<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();

$mesaj = ''; $hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';
        $tid = safeInt($_POST['id'] ?? 0);

        if ($action === 'sil' && $tid) {
            $db->prepare("DELETE FROM `teklif_kalemler` WHERE `teklif_id`=?")->execute([$tid]);
            $db->prepare("DELETE FROM `teklifler` WHERE `id`=?")->execute([$tid]);
            logActivity('teklif_sil', "ID=$tid");
            $mesaj = 'Teklif silindi!'; setFlash('success', '<i class="fas fa-check-circle"></i> '.$mesaj); redirectTo('teklifler');
        } elseif ($action === 'durum' && $tid) {
            $yeniDurum = clean($_POST['yeni_durum'] ?? '');
            $izinli = ['beklemede','onaylandi','reddedildi','faturalandi','suresi_doldu'];
            if (in_array($yeniDurum, $izinli, true)) {
                $db->prepare("UPDATE `teklifler` SET `durum`=? WHERE `id`=?")->execute([$yeniDurum, $tid]);
                $mesaj = 'Teklif durumu güncellendi!'; setFlash('success', '<i class="fas fa-check-circle"></i> '.$mesaj); redirectTo('teklifler');
            }
        } elseif ($action === 'faturalastir' && $tid) {
            $stmt = $db->prepare("SELECT * FROM `teklifler` WHERE `id`=? AND `durum`='onaylandi'");
            $stmt->execute([$tid]);
            $teklif = $stmt->fetch();
            if ($teklif) {
                $kalemStmt = $db->prepare("SELECT * FROM `teklif_kalemler` WHERE `teklif_id`=?");
                $kalemStmt->execute([$tid]);
                $teklifKalemler = $kalemStmt->fetchAll();
                if (count($teklifKalemler) > 0) {
                    try {
                        $db->beginTransaction();
                        $fatura_no = generateFaturaNo($db, 'satis');
                        $stmt = $db->prepare("INSERT INTO `faturalar` (`fatura_no`,`fatura_tipi`,`cari_id`,`tarih`,`vade_tarih`,`ara_toplam`,`kdv_toplam`,`indirim_toplam`,`genel_toplam`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                        $stmt->execute([
                            $fatura_no, 'satis', $teklif['cari_id'], date('Y-m-d'), null,
                            $teklif['ara_toplam'], $teklif['kdv_toplam'], $teklif['indirim_toplam'], $teklif['genel_toplam'],
                            'Tekliften oluşturuldu: ' . $teklif['teklif_no'],
                            $_SESSION['user_id']
                        ]);
                        $fatura_id = $db->lastInsertId();
                        foreach ($teklifKalemler as $tk) {
                            $db->prepare("INSERT INTO `fatura_kalemler` (`fatura_id`,`stok_id`,`urun_ad`,`miktar`,`birim`,`birim_fiyat`,`kdv_orani`,`kdv_tutar`,`indirim_orani`,`indirim_tutar`,`toplam`) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                                ->execute([$fatura_id, $tk['stok_id'], $tk['urun_ad'], $tk['miktar'], $tk['birim'], $tk['birim_fiyat'], $tk['kdv_orani'], $tk['kdv_tutar'], $tk['indirim_orani'], $tk['indirim_tutar'], $tk['toplam']]);
                            if ($tk['stok_id']) {
                                $db->prepare("UPDATE `stok` SET `miktar` = `miktar` - ? WHERE `id`=?")->execute([$tk['miktar'], $tk['stok_id']]);
                                $db->prepare("INSERT INTO `stok_hareketler` (`stok_id`,`fatura_id`,`hareket_tipi`,`miktar`,`birim_fiyat`,`tarih`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?)")
                                    ->execute([$tk['stok_id'], $fatura_id, 'cikis', $tk['miktar'], $tk['birim_fiyat'], date('Y-m-d'), 'Fatura: '.$fatura_no.' (Teklif: '.$teklif['teklif_no'].')', $_SESSION['user_id']]);
                            }
                        }
                        $db->prepare("INSERT INTO `hareketler` (`cari_id`,`fatura_id`,`tarih`,`belge_no`,`belge_tipi`,`aciklama`,`borc`,`alacak`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                            ->execute([$teklif['cari_id'], $fatura_id, date('Y-m-d'), $fatura_no, 'Fatura', 'Satış Faturası (Teklif: '.$teklif['teklif_no'].')', $teklif['genel_toplam'], 0, $_SESSION['user_id']]);
                        $db->prepare("UPDATE `cariler` SET `bakiye` = `bakiye` + ? WHERE `id`=?")->execute([$teklif['genel_toplam'], $teklif['cari_id']]);
                        $db->prepare("UPDATE `teklifler` SET `durum`='faturalandi' WHERE `id`=?")->execute([$tid]);
                        $db->commit();
                        logActivity('teklif_faturalastir', "Teklif: {$teklif['teklif_no']} → Fatura: $fatura_no");
                        $mesaj = "Teklif <strong>".htmlspecialchars($teklif['teklif_no'])."</strong> faturalaştırıldı! Fatura No: <strong><a href='" . url('fatura_goruntule', ['id' => $fatura_id]) . "'>".htmlspecialchars($fatura_no)."</a></strong>";
                        setFlash('success', $mesaj);
                        redirectTo('teklifler');
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) $db->rollBack();
                        $hata = 'Hata: ' . $e->getMessage();
                    }
                }
            } else {
                $hata = 'Sadece <strong>onaylanmış</strong> teklifler faturalaştırılabilir!';
            }
        }
    }
}
if ($mesaj) echo '<div class="alert alert-success">'.$mesaj.'</div>';
if ($hata)  echo '<div class="alert alert-danger">'.$hata.'</div>';

$search = $_GET['ara'] ?? '';
$durum = $_GET['durum'] ?? '';

$sql = "SELECT t.*, c.ad as cari_ad, c.kod as cari_kod FROM `teklifler` t JOIN `cariler` c ON t.cari_id = c.id WHERE 1=1";
$params = [];
if ($search) {
    $sql .= " AND (t.teklif_no LIKE ? OR c.ad LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if ($durum) {
    $sql .= " AND t.durum=?";
    $params[] = $durum;
}
$sql .= " ORDER BY t.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$teklifler = $stmt->fetchAll();

$durumRenk = ['beklemede'=>'warning','onaylandi'=>'success','reddedildi'=>'danger','faturalandi'=>'info','suresi_doldu'=>'secondary'];
$durumAd = ['beklemede'=>'Beklemede','onaylandi'=>'Onaylandı','reddedildi'=>'Reddedildi','faturalandi'=>'Faturalandı','suresi_doldu'=>'Süresi Doldu'];
?>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="teklifler">
            <div class="col-md-3">
                <input type="text" name="ara" class="form-control" placeholder="Teklif No veya Cari..." value="<?= htmlspecialchars($search) ?>">
            </div>
            <div class="col-md-2">
                <select name="durum" class="form-select">
                    <option value="">Tüm Durumlar</option>
                    <?php foreach ($durumAd as $k => $v): ?>
                        <option value="<?= $k ?>" <?= $durum === $k ? 'selected' : '' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-7">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Ara</button>
                <a href="<?= url('teklifler') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('teklif_olustur') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Teklif</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-dark">
                    <tr>
                        <th>Teklif No</th>
                        <th>Cari</th>
                        <th>Tarih</th>
                        <th>Geçerlilik</th>
                        <th class="text-end">Toplam</th>
                        <th>Durum</th>
                        <th class="text-center">İşlemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($teklifler as $t): ?>
                    <tr class="<?= $t['durum'] === 'reddedildi' ? 'table-secondary' : '' ?>">
                        <td><strong><?= htmlspecialchars($t['teklif_no']) ?></strong></td>
                        <td><?= htmlspecialchars($t['cari_kod'] . ' - ' . $t['cari_ad']) ?></td>
                        <td><?= date('d.m.Y', strtotime($t['tarih'])) ?></td>
                        <td>
                            <?php if ($t['gecerlilik_tarih']): ?>
                                <?php
                                $gecerlilik = strtotime($t['gecerlilik_tarih']);
                                $bugun = strtotime(date('Y-m-d'));
                                $sureDoldu = $gecerlilik < $bugun && $t['durum'] === 'beklemede';
                                ?>
                                <span class="<?= $sureDoldu ? 'text-danger fw-bold' : '' ?>">
                                    <?= date('d.m.Y', $gecerlilik) ?>
                                    <?= $sureDoldu ? ' ⚠️' : '' ?>
                                </span>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><strong><?= formatMoney($t['genel_toplam']) ?> ₺</strong></td>
                        <td>
                            <span class="badge bg-<?= $durumRenk[$t['durum']] ?? 'secondary' ?>">
                                <?= $durumAd[$t['durum']] ?? $t['durum'] ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <div class="btn-group btn-group-sm">
                                <a href="<?= url('teklif_goruntule', ['id' => $t['id']]) ?>" class="btn btn-info" title="Görüntüle/Yazdır">
                                    <i class="fas fa-eye"></i>
                                </a>
                                
                                <?php if ($t['durum'] === 'beklemede'): ?>
                                    <button type="button" class="btn btn-success" title="Onayla" onclick="teklifAction('durum', <?= $t['id'] ?>, 'onaylandi', 'Teklifi onaylamak istediğinize emin misiniz?')">
                                        <i class="fas fa-check"></i>
                                    </button>
                                    <button type="button" class="btn btn-warning" title="Reddet" onclick="teklifAction('durum', <?= $t['id'] ?>, 'reddedildi', 'Teklifi reddetmek istediğinize emin misiniz?')">
                                        <i class="fas fa-times"></i>
                                    </button>
                                <?php endif; ?>
                                
                                <?php if ($t['durum'] === 'onaylandi'): ?>
                                    <button type="button" class="btn btn-primary" title="Faturalaştır" onclick="teklifAction('faturalastir', <?= $t['id'] ?>, '', 'Bu teklif faturalaştırılacak.\n\n• Satış faturası oluşturulacak\n• Stok düşülecek\n• Cari bakiye güncellenecek\n\nDevam etmek istiyor musunuz?')">
                                        <i class="fas fa-file-invoice-dollar"></i> Faturalaştır
                                    </button>
                                <?php endif; ?>
                                
                                <?php if ($t['durum'] !== 'faturalandi'): ?>
                                    <button type="button" class="btn btn-danger" title="Sil" onclick="teklifAction('sil', <?= $t['id'] ?>, '', 'Bu teklifi silmek istediğinize emin misiniz?')">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$teklifler): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">Teklif bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="text-muted small">Toplam: <?= count($teklifler) ?> teklif</div>
    </div>
</div>

<!-- Bilgi kartı -->
<div class="card mt-3">
    <div class="card-header bg-info text-white">
        <h6 class="mb-0"><i class="fas fa-info-circle"></i> Teklif Akışı</h6>
    </div>
    <div class="card-body">
        <div class="d-flex align-items-center justify-content-center flex-wrap">
            <span class="badge bg-warning p-2 m-1">📝 Beklemede</span>
            <i class="fas fa-arrow-right mx-2 text-muted"></i>
            <span class="badge bg-success p-2 m-1">✅ Onaylandı</span>
            <i class="fas fa-arrow-right mx-2 text-muted"></i>
            <span class="badge bg-primary p-2 m-1">📄 Faturalaştır</span>
            <i class="fas fa-arrow-right mx-2 text-muted"></i>
            <span class="badge bg-info p-2 m-1">💰 Faturalandı</span>
        </div>
        <p class="text-center text-muted small mt-2 mb-0">
            Faturalaştırma: Stok otomatik düşer, cari bakiye güncellenir, satış faturası oluşur.
        </p>
    </div>
</div>
<form method="POST" id="teklifActionForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" id="teklifActionType">
    <input type="hidden" name="id" id="teklifActionId">
    <input type="hidden" name="yeni_durum" id="teklifYeniDurum">
</form>

<script>
function teklifAction(type, id, durum, msg) {
    if (confirm(msg)) {
        document.getElementById('teklifActionType').value = type;
        document.getElementById('teklifActionId').value = id;
        document.getElementById('teklifYeniDurum').value = durum;
        document.getElementById('teklifActionForm').submit();
    }
}
</script>
