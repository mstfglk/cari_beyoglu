<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = ''; $hata = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'iptal') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $iId = safeInt($_POST['id'] ?? 0);
        $f = $db->prepare("SELECT * FROM `satis_fisleri` WHERE `id`=? AND `durum`='aktif'");
        $f->execute([$iId]);
        $fis = $f->fetch();
        if ($fis) {
            try {
                $db->beginTransaction();

                // Bu fişe bağlı kasa hareketi (nakit/kart/havale tahsilatı) varsa geri al —
                // aksi halde kasa, artık var olmayan bir satışın parasını almış gibi görünmeye
                // devam eder (satis_fis_duzenle.php'deki aynı desenle tutarlı).
                $eskiHareketler = $db->prepare("SELECT * FROM `hareketler` WHERE `satis_fis_id`=?");
                $eskiHareketler->execute([$fis['id']]);
                foreach ($eskiHareketler->fetchAll() as $eh) {
                    $kst = $db->prepare("SELECT * FROM `kasa_hareketler` WHERE `hareket_id`=?");
                    $kst->execute([$eh['id']]);
                    $kh = $kst->fetch();
                    if ($kh) {
                        $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$kh['id']]);
                        updateKasaBakiye($kh['kasa_id']);
                    }
                }

                $kalemler = $db->prepare("SELECT * FROM `satis_fis_kalemler` WHERE `fis_id`=?");
                $kalemler->execute([$fis['id']]);
                foreach ($kalemler->fetchAll() as $k) {
                    if ($k['stok_id']) {
                        $db->prepare("UPDATE `stok` SET `miktar` = `miktar` + ? WHERE `id`=?")->execute([$k['miktar'], $k['stok_id']]);
                    }
                }

                $db->prepare("DELETE FROM `hareketler` WHERE `satis_fis_id`=?")->execute([$fis['id']]);
                $db->prepare("DELETE FROM `stok_hareketler` WHERE `satis_fis_id`=?")->execute([$fis['id']]);
                $db->prepare("UPDATE `satis_fisleri` SET `durum`='iptal' WHERE `id`=?")->execute([$fis['id']]);

                // Cari bakiyeyi sabit genel_toplam ile artırıp azaltmak yerine, silinen hareketler
                // sonrası gerçek durumu tek güvenilir kaynaktan (hareketler tablosu SUM'ı) yeniden
                // hesapla. Nakit/kart/havale fişlerde cariye net etki zaten sıfırdı (borç+tahsilat
                // birbirini götürüyordu); sabit tutar düşmek bu fişlerde bakiyeyi yanlış yöne kaydırırdı.
                updateCariBakiye($fis['cari_id']);

                $db->commit();
                logActivity('satis_fis_iptal', "Fiş: {$fis['fis_no']}");
                $mesaj = "Satış fişi <strong>" . htmlspecialchars($fis['fis_no']) . "</strong> iptal edildi.";
                setFlash('success', $mesaj);
                redirectTo('satis_fisleri');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $hata = 'Hata: '.$e->getMessage();
            }
        }
    }
}

// Fatura bağla / kaldır (bir satış fişini sistemdeki bir faturaya ya da harici bir fatura numarasına bağlar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fatura_bagla') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $fisId = safeInt($_POST['id'] ?? 0);
        $tip = ($_POST['fatura_tip'] ?? 'sistem') === 'manuel' ? 'manuel' : 'sistem';
        $yeniFaturaId = null; $yeniManuel = null;
        if ($tip === 'sistem') {
            $yeniFaturaId = safeInt($_POST['fatura_id'] ?? 0) ?: null;
        } else {
            $yeniManuel = clean(trim($_POST['fatura_no_manuel'] ?? '')) ?: null;
        }
        $db->prepare("UPDATE `satis_fisleri` SET `fatura_id`=?, `fatura_no_manuel`=? WHERE `id`=?")
           ->execute([$yeniFaturaId, $yeniManuel, $fisId]);
        logActivity('satis_fis_fatura_bagla', "Fiş ID: $fisId, Fatura ID: " . ($yeniFaturaId ?? '-') . ", Manuel: " . ($yeniManuel ?? '-'));
        setFlash('success', 'Fatura bağlantısı güncellendi.');
        redirectTo('satis_fisleri');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'fatura_kaldir') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $fisId = safeInt($_POST['id'] ?? 0);
        $db->prepare("UPDATE `satis_fisleri` SET `fatura_id`=NULL, `fatura_no_manuel`=NULL WHERE `id`=?")->execute([$fisId]);
        logActivity('satis_fis_fatura_kaldir', "Fiş ID: $fisId");
        setFlash('success', 'Fatura bağlantısı kaldırıldı.');
        redirectTo('satis_fisleri');
    }
}

$search = clean($_GET['ara'] ?? '');
$odeme  = clean($_GET['odeme'] ?? '');
$faturaDurum = clean($_GET['fatura_durum'] ?? '');

$sql = "SELECT f.*, c.ad as cari_ad, c.kod as cari_kod, fat.fatura_no as bagli_fatura_no
        FROM `satis_fisleri` f
        JOIN `cariler` c ON f.cari_id=c.id
        LEFT JOIN `faturalar` fat ON f.fatura_id=fat.id
        WHERE 1=1";
$params = [];
if ($search) {
    $sql .= " AND (f.fis_no LIKE ? OR c.ad LIKE ? OR f.plaka LIKE ? OR f.marka LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
}
if ($odeme)  { $sql .= " AND f.odeme_tipi=?"; $params[] = $odeme; }
if ($faturaDurum === 'evet') {
    $sql .= " AND (f.fatura_id IS NOT NULL OR f.fatura_no_manuel IS NOT NULL)";
} elseif ($faturaDurum === 'hayir') {
    $sql .= " AND f.fatura_id IS NULL AND f.fatura_no_manuel IS NULL";
}
$sql .= " ORDER BY f.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$fisler = $stmt->fetchAll();

$odemeAd = ['acik_hesap'=>'Açık Hesap','nakit'=>'Nakit','kart'=>'Kart','havale'=>'Havale'];
$odemeRenk = ['acik_hesap'=>'warning','nakit'=>'success','kart'=>'info','havale'=>'primary'];

// "Fatura Bağla" modalında cariye göre seçilebilecek faturalar
$faturalarByCari = [];
foreach ($db->query("SELECT id, fatura_no, cari_id FROM `faturalar` WHERE `durum` != 'iptal' ORDER BY `tarih` DESC")->fetchAll() as $fat) {
    $faturalarByCari[$fat['cari_id']][] = ['id' => $fat['id'], 'no' => $fat['fatura_no']];
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="satis_fisleri">
            <div class="col-md-3"><input type="text" name="ara" class="form-control" placeholder="Fiş No, Cari, Plaka, Marka..." value="<?= htmlspecialchars($search) ?>"></div>
            <div class="col-md-2">
                <select name="odeme" class="form-select">
                    <option value="">Tüm Ödemeler</option>
                    <?php foreach ($odemeAd as $k=>$v): ?>
                        <option value="<?= $k ?>" <?= $odeme===$k?'selected':'' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select name="fatura_durum" class="form-select">
                    <option value="">Fatura Durumu (Tümü)</option>
                    <option value="evet" <?= $faturaDurum==='evet'?'selected':'' ?>>Faturalandı</option>
                    <option value="hayir" <?= $faturaDurum==='hayir'?'selected':'' ?>>Faturalanmadı</option>
                </select>
            </div>
            <div class="col-md-5">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Ara</button>
                <a href="<?= url('satis_fisleri') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('satis_fis_olustur') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Satış Fişi</a>
            </div>
        </form>
    </div>
</div>

<form method="POST" id="iptalForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="iptal">
    <input type="hidden" name="id" id="iptalId">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-dark">
                    <tr>
                        <th>Fiş No</th><th>Cari</th><th>Plaka / Marka</th><th>Tarih</th><th>Ödeme</th>
                        <th class="text-end">Ara Toplam</th><th class="text-end">KDV</th>
                        <th class="text-end">Toplam</th><th>Durum</th><th>Fatura</th><th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fisler as $f): ?>
                    <?php
                    // Açıklama varsa tooltip için hazırla (HTML escape)
                    $tooltipMetin = '';
                    if (!empty($f['aciklama'])) {
                        $tooltipMetin = htmlspecialchars($f['aciklama'], ENT_QUOTES);
                    }
                    $trAttr = $tooltipMetin
                        ? ' data-bs-toggle="tooltip" data-bs-placement="top" data-bs-html="true" title="' . $tooltipMetin . '" style="cursor:help"'
                        : '';
                    ?>
                    <tr class="<?= $f['durum'] === 'iptal' ? 'table-secondary' : '' ?>"<?= $trAttr ?>>
                        <td>
                            <strong><?= htmlspecialchars($f['fis_no']) ?></strong>
                            <?php if (!empty($f['aciklama'])): ?>
                                <i class="fas fa-sticky-note text-warning ms-1" title="Notu var"></i>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($f['cari_kod'].' - '.$f['cari_ad']) ?></td>
                        <td>
                            <?php if (!empty($f['plaka'])): ?>
                                <span class="badge bg-dark" style="font-family:'Courier New',monospace;letter-spacing:1px"><?= htmlspecialchars($f['plaka']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($f['marka'])): ?>
                                <small class="text-muted d-block"><?= htmlspecialchars($f['marka']) ?></small>
                            <?php endif; ?>
                            <?php if (empty($f['plaka']) && empty($f['marka'])): ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td><?= date('d.m.Y', strtotime($f['tarih'])) ?></td>
                        <td><span class="badge bg-<?= $odemeRenk[$f['odeme_tipi']] ?? 'secondary' ?>"><?= $odemeAd[$f['odeme_tipi']] ?? $f['odeme_tipi'] ?></span></td>
                        <td class="text-end"><?= formatMoney($f['ara_toplam']) ?></td>
                        <td class="text-end"><?= formatMoney($f['kdv_toplam']) ?></td>
                        <td class="text-end"><strong><?= formatMoney($f['genel_toplam']) ?> ₺</strong></td>
                        <td><?= $f['durum']==='aktif' ? '<span class="badge bg-success">Aktif</span>' : '<span class="badge bg-danger">İptal</span>' ?></td>
                        <td>
                            <?php if (!empty($f['fatura_id'])): ?>
                                <a href="<?= url('fatura_goruntule', ['id' => $f['fatura_id']]) ?>" class="badge bg-success text-decoration-none" title="Faturayı görüntüle">
                                    <i class="fas fa-link"></i> <?= htmlspecialchars($f['bagli_fatura_no'] ?? '') ?>
                                </a>
                            <?php elseif (!empty($f['fatura_no_manuel'])): ?>
                                <span class="badge bg-info text-dark" title="Harici (sistem dışı) fatura">
                                    <i class="fas fa-external-link-alt"></i> <?= htmlspecialchars($f['fatura_no_manuel']) ?>
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Faturasız</span>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-outline-primary ms-1 py-0 px-1" title="Fatura Bağla/Değiştir"
                                onclick="faturaBaglaAc(<?= (int)$f['id'] ?>, '<?= htmlspecialchars($f['fis_no'], ENT_QUOTES) ?>', <?= (int)$f['cari_id'] ?>, <?= $f['fatura_id'] ? (int)$f['fatura_id'] : 'null' ?>, '<?= htmlspecialchars($f['fatura_no_manuel'] ?? '', ENT_QUOTES) ?>')">
                                <i class="fas fa-link" style="font-size:11px"></i>
                            </button>
                        </td>
                        <td class="text-center">
                            <div class="btn-group btn-group-sm">
                                <a href="<?= url('satis_fis_goruntule', ['id' => $f['id']]) ?>" class="btn btn-info" title="Görüntüle"><i class="fas fa-eye"></i></a>
                                <?php if ($f['durum']==='aktif'): ?>
                                    <a href="<?= url('satis_fis_duzenle', ['id' => $f['id']]) ?>" class="btn btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                                    <button type="button" class="btn btn-danger" title="İptal" onclick="iptalEt(<?= $f['id'] ?>, '<?= htmlspecialchars($f['fis_no'], ENT_QUOTES) ?>')"><i class="fas fa-ban"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$fisler): ?>
                        <tr><td colspan="11" class="text-center text-muted py-4">Satış fişi bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<form method="POST" id="faturaKaldirForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="fatura_kaldir">
    <input type="hidden" name="id" id="faturaKaldirId">
</form>

<!-- FATURA BAĞLA MODAL -->
<div class="modal fade" id="faturaBaglaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="fatura_bagla">
            <input type="hidden" name="id" id="faturaBaglaFisId">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-link"></i> Fatura Bağla — <span id="faturaBaglaFisNo"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="fatura_tip" id="faturaTipSistem" value="sistem" onchange="faturaTipDegisti()">
                            <label class="form-check-label" for="faturaTipSistem">Sistemde kayıtlı bir fatura seç</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="fatura_tip" id="faturaTipManuel" value="manuel" onchange="faturaTipDegisti()">
                            <label class="form-check-label" for="faturaTipManuel">Harici fatura numarası gir (e-fatura vb.)</label>
                        </div>
                    </div>
                    <div id="faturaSistemBlok">
                        <label class="form-label small text-muted">Fatura</label>
                        <select name="fatura_id" id="faturaBaglaSelect" class="form-select">
                            <option value="">-- Seçiniz --</option>
                        </select>
                        <small class="text-muted d-block mt-1" id="faturaSistemUyari" style="display:none;">Bu cariye ait sistemde kayıtlı fatura bulunamadı.</small>
                    </div>
                    <div id="faturaManuelBlok" style="display:none;">
                        <label class="form-label small text-muted">Harici Fatura No</label>
                        <input type="text" name="fatura_no_manuel" id="faturaBaglaManuelInput" class="form-control" placeholder="Örn: 2026/1234">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="faturaBaglaKaldirBtn" onclick="faturaBaglaKaldir()" style="display:none;">
                        <i class="fas fa-unlink"></i> Bağlantıyı Kaldır
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                    <button type="submit" class="btn btn-primary">Kaydet</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
var faturalarByCari = <?= json_encode($faturalarByCari, JSON_UNESCAPED_UNICODE) ?>;
var faturaBaglaModal = null;

function iptalEt(id, no) {
    if (confirm('Fiş ' + no + ' iptal edilecek. Stok ve cari bakiye geri alınacak. Emin misiniz?')) {
        document.getElementById('iptalId').value = id;
        document.getElementById('iptalForm').submit();
    }
}

function faturaTipDegisti() {
    var sistem = document.getElementById('faturaTipSistem').checked;
    document.getElementById('faturaSistemBlok').style.display = sistem ? 'block' : 'none';
    document.getElementById('faturaManuelBlok').style.display = sistem ? 'none' : 'block';
}

function faturaBaglaAc(fisId, fisNo, cariId, mevcutFaturaId, mevcutManuel) {
    document.getElementById('faturaBaglaFisId').value = fisId;
    document.getElementById('faturaBaglaFisNo').textContent = fisNo;

    var select = document.getElementById('faturaBaglaSelect');
    select.innerHTML = '<option value="">-- Seçiniz --</option>';
    var liste = faturalarByCari[cariId] || [];
    liste.forEach(function (f) {
        var opt = document.createElement('option');
        opt.value = f.id;
        opt.textContent = f.no;
        if (String(f.id) === String(mevcutFaturaId)) opt.selected = true;
        select.appendChild(opt);
    });
    document.getElementById('faturaSistemUyari').style.display = liste.length === 0 ? 'block' : 'none';
    document.getElementById('faturaBaglaManuelInput').value = mevcutManuel || '';
    document.getElementById('faturaBaglaKaldirBtn').style.display = (mevcutFaturaId || mevcutManuel) ? 'inline-block' : 'none';

    document.getElementById('faturaTipManuel').checked = !!mevcutManuel;
    document.getElementById('faturaTipSistem').checked = !mevcutManuel;
    faturaTipDegisti();

    if (!faturaBaglaModal) faturaBaglaModal = new bootstrap.Modal(document.getElementById('faturaBaglaModal'));
    faturaBaglaModal.show();
}

function faturaBaglaKaldir() {
    if (confirm('Fatura bağlantısı kaldırılacak. Emin misiniz?')) {
        document.getElementById('faturaKaldirId').value = document.getElementById('faturaBaglaFisId').value;
        document.getElementById('faturaKaldirForm').submit();
    }
}

// Bootstrap tooltip aktifleştir (açıklama hover gösterimi)
document.addEventListener('DOMContentLoaded', function () {
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function (el) {
        return new bootstrap.Tooltip(el);
    });
});
</script>
