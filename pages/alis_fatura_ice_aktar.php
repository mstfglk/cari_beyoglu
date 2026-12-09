<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

try { $db->query("SELECT 1 FROM `xml_ice_aktar` LIMIT 1"); }
catch (PDOException $e) { if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} } }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'yukle') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } elseif (empty($_FILES['dosyalar']) || empty(array_filter($_FILES['dosyalar']['name'] ?? []))) {
        $hata = 'Lütfen en az bir .xml veya .zip dosyası seçin.';
    } else {
        $toplamEklenen = 0; $toplamAtlanan = []; $toplamHatali = [];
        $f = $_FILES['dosyalar'];
        $n = count($f['name']);
        for ($i = 0; $i < $n; $i++) {
            if ($f['error'][$i] !== UPLOAD_ERR_OK || !$f['name'][$i]) {
                if ($f['error'][$i] !== UPLOAD_ERR_OK && $f['name'][$i]) {
                    $toplamHatali[] = $f['name'][$i] . ': yükleme hatası (kod ' . $f['error'][$i] . ')';
                }
                continue;
            }
            $ext = strtolower(pathinfo($f['name'][$i], PATHINFO_EXTENSION));
            if (!in_array($ext, ['xml', 'zip'], true)) {
                $toplamHatali[] = $f['name'][$i] . ': desteklenmeyen dosya türü (.xml veya .zip olmalı)';
                continue;
            }
            try {
                $r = iceAktarDosyaIsle($db, $f['tmp_name'][$i], $f['name'][$i], $_SESSION['user_id']);
                $toplamEklenen += count($r['eklenen']);
                $toplamAtlanan = array_merge($toplamAtlanan, $r['atlanan']);
                $toplamHatali = array_merge($toplamHatali, $r['hatali']);
            } catch (Throwable $e) {
                $toplamHatali[] = $f['name'][$i] . ': ' . $e->getMessage();
            }
        }

        $ozet = [];
        if ($toplamEklenen > 0) $ozet[] = "<strong>$toplamEklenen</strong> fatura taslağı oluşturuldu, onayınızı bekliyor.";
        if ($toplamAtlanan) $ozet[] = count($toplamAtlanan) . ' dosya mükerrer olduğu için atlandı.';
        if ($toplamHatali) $ozet[] = count($toplamHatali) . ' dosyada hata oluştu.';

        if ($toplamEklenen > 0) {
            logActivity('ice_aktar_yukle', "$toplamEklenen taslak fatura içe aktarıldı");
            setFlash('success', '<i class="fas fa-check-circle"></i> ' . implode(' ', $ozet));
        } elseif ($toplamAtlanan && !$toplamHatali) {
            setFlash('warning', '<i class="fas fa-info-circle"></i> ' . implode(' ', $ozet));
        } else {
            setFlash('danger', '<i class="fas fa-exclamation-circle"></i> ' . implode(' ', $ozet ?: ['Hiçbir dosya işlenemedi.']));
        }
        if ($toplamHatali) {
            setFlash('warning', '<i class="fas fa-triangle-exclamation"></i> Hata detayları: ' . htmlspecialchars(implode(' · ', array_slice($toplamHatali, 0, 5))));
        }
        redirectTo('alis_fatura_ice_aktar');
    }
}

// Reddet
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reddet') {
    if (verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $id = safeInt($_POST['id'] ?? 0);
        $db->prepare("UPDATE `xml_ice_aktar` SET `durum`='reddedildi' WHERE `id`=? AND `durum`='bekliyor'")->execute([$id]);
        logActivity('ice_aktar_reddet', "Taslak #$id reddedildi");
        setFlash('success', 'Taslak reddedildi.');
    }
    redirectTo('alis_fatura_ice_aktar');
}

// Reddedilen taslağı tekrar onay bekleyene al (yeniden yüklemeye gerek kalmadan)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'geri_al') {
    if (verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $id = safeInt($_POST['id'] ?? 0);
        $db->prepare("UPDATE `xml_ice_aktar` SET `durum`='bekliyor' WHERE `id`=? AND `durum`='reddedildi'")->execute([$id]);
        logActivity('ice_aktar_geri_al', "Taslak #$id tekrar onay bekleyene alındı");
        setFlash('success', 'Taslak tekrar onay bekleyenlere alındı.');
    }
    redirectTo('alis_fatura_ice_aktar');
}

// Taslağı tamamen sil (bekleyen ya da reddedilen — aynı ETTN ile yeniden yükleme yapılabilsin diye)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sil') {
    if (verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $id = safeInt($_POST['id'] ?? 0);
        $chk = $db->prepare("SELECT `id` FROM `xml_ice_aktar` WHERE `id`=? AND `durum` IN ('bekliyor','reddedildi')");
        $chk->execute([$id]);
        if ($chk->fetch()) {
            $db->prepare("DELETE FROM `xml_ice_aktar_kalem` WHERE `xml_ice_aktar_id`=?")->execute([$id]);
            $db->prepare("DELETE FROM `xml_ice_aktar` WHERE `id`=?")->execute([$id]);
            logActivity('ice_aktar_sil', "Taslak #$id silindi");
            setFlash('success', 'Taslak silindi. Aynı fatura XML\'i tekrar yüklenebilir.');
        }
    }
    redirectTo('alis_fatura_ice_aktar');
}

// Taslakları toplu sil (bekleyen ya da reddedilen)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toplu_sil') {
    if (verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $ids = array_filter(array_map('safeInt', $_POST['ids'] ?? []));
        if ($ids) {
            $db->beginTransaction();
            try {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $chk = $db->prepare("SELECT `id` FROM `xml_ice_aktar` WHERE `durum` IN ('bekliyor','reddedildi') AND `id` IN ($ph)");
                $chk->execute($ids);
                $silinecek = array_column($chk->fetchAll(), 'id');
                if ($silinecek) {
                    $ph2 = implode(',', array_fill(0, count($silinecek), '?'));
                    $db->prepare("DELETE FROM `xml_ice_aktar_kalem` WHERE `xml_ice_aktar_id` IN ($ph2)")->execute($silinecek);
                    $db->prepare("DELETE FROM `xml_ice_aktar` WHERE `id` IN ($ph2)")->execute($silinecek);
                }
                $db->commit();
                logActivity('ice_aktar_toplu_sil', count($silinecek) . ' taslak toplu silindi');
                setFlash('success', count($silinecek) . ' taslak silindi.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                setFlash('danger', 'Toplu silme sırasında hata oluştu.');
            }
        } else {
            setFlash('warning', 'Silmek için en az bir taslak seçin.');
        }
    }
    redirectTo('alis_fatura_ice_aktar');
}

$bekleyen = $db->query("
    SELECT x.*, c.kod AS cari_kod, c.ad AS cari_ad,
           (SELECT COUNT(*) FROM xml_ice_aktar_kalem k WHERE k.xml_ice_aktar_id=x.id) AS kalem_sayisi,
           (SELECT COUNT(*) FROM xml_ice_aktar_kalem k WHERE k.xml_ice_aktar_id=x.id AND k.stok_id IS NULL) AS eslesmeyen
    FROM xml_ice_aktar x
    LEFT JOIN cariler c ON c.id = x.cari_id
    WHERE x.durum = 'bekliyor'
    ORDER BY x.created_at DESC
")->fetchAll();

$sonIslenen = $db->query("
    SELECT x.*, c.kod AS cari_kod, c.ad AS cari_ad
    FROM xml_ice_aktar x LEFT JOIN cariler c ON c.id = x.cari_id
    WHERE x.durum IN ('onaylandi','reddedildi')
    ORDER BY x.created_at DESC LIMIT 15
")->fetchAll();
?>

<h4 class="mb-3"><i class="fas fa-file-import text-primary"></i> Alış Faturası İçe Aktar (XML)</h4>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    TÜRMOB / e-Fatura portalından indirdiğiniz <strong>.xml</strong> dosyalarını (tek tek veya toplu bir <strong>.zip</strong>
    içinde) buraya yükleyin. Sistem tedarikçiyi vergi no'dan, ürünleri daha önce eşleştirdiyseniz otomatik tanır;
    geri kalanı bir sonraki ekranda gözden geçirip onaylarsınız — hiçbir şey onaylamadan stoğa/faturaya işlenmez.
</div>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <form method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="yukle">
            <div class="row g-2 align-items-end">
                <div class="col-md-8">
                    <label class="form-label fw-bold">XML / ZIP Dosyaları</label>
                    <input type="file" name="dosyalar[]" class="form-control" accept=".xml,.zip" multiple required>
                    <small class="text-muted">Birden fazla .xml seçebilir ya da tek bir .zip yükleyebilirsiniz.</small>
                </div>
                <div class="col-md-4">
                    <button type="submit" class="btn btn-primary w-100"><i class="fas fa-upload"></i> Yükle ve İşle</button>
                </div>
            </div>
        </form>
    </div>
</div>

<h5 class="mb-2 d-flex align-items-center justify-content-between">
    <span><i class="fas fa-clock"></i> Onay Bekleyen Taslaklar <span class="badge bg-warning text-dark"><?= count($bekleyen) ?></span></span>
    <button type="button" class="btn btn-sm btn-danger d-none" id="topluSilBtnBekleyen" onclick="iaTopluSil('bekleyen')"><i class="fas fa-trash"></i> Seçilenleri Sil (<span id="topluSilSayiBekleyen">0</span>)</button>
</h5>
<form method="POST" id="topluSilFormBekleyen">
<?= csrfField() ?>
<input type="hidden" name="action" value="toplu_sil">
<div class="card mb-4">
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead class="table-light"><tr>
                <th style="width:2rem"></th><th>Fatura No</th><th>Tarih</th><th>Tedarikçi</th><th class="text-center">Kalem</th>
                <th class="text-end">XML Toplamı</th><th class="text-center">Eşleşme</th><th class="text-center">İşlem</th>
            </tr></thead>
            <tbody>
            <?php if (!$bekleyen): ?><tr><td colspan="8" class="text-center text-muted py-4">Bekleyen taslak yok</td></tr><?php endif; ?>
            <?php foreach ($bekleyen as $b): ?>
                <tr>
                    <td class="text-center"><input type="checkbox" class="form-check-input ia-chk-bekleyen" name="ids[]" value="<?= $b['id'] ?>" onchange="iaTopluSilGuncelle('bekleyen')"></td>
                    <td><?= htmlspecialchars($b['fatura_no'] ?: '—') ?><br><small class="text-muted"><?= htmlspecialchars($b['kaynak_dosya']) ?></small></td>
                    <td><?= $b['fatura_tarih'] ? date('d.m.Y', strtotime($b['fatura_tarih'])) : '—' ?></td>
                    <td>
                        <?php if ($b['cari_id']): ?>
                            <span class="badge bg-success">Eşleşti</span> <?= htmlspecialchars($b['cari_kod'] . ' - ' . $b['cari_ad']) ?>
                        <?php else: ?>
                            <span class="badge bg-warning text-dark">Cari seçilmedi</span><br><small class="text-muted"><?= htmlspecialchars($b['tedarikci_unvan'] ?: $b['tedarikci_vkn'] ?: '—') ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="text-center"><?= (int)$b['kalem_sayisi'] ?></td>
                    <td class="text-end"><?= formatMoney($b['xml_genel_toplam']) ?> ₺</td>
                    <td class="text-center">
                        <?php if ($b['eslesmeyen'] > 0): ?>
                            <span class="badge bg-danger"><?= (int)$b['eslesmeyen'] ?> eşleşmedi</span>
                        <?php else: ?>
                            <span class="badge bg-success">Tümü eşleşti</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center text-nowrap">
                        <a href="<?= url('alis_fatura_ice_aktar_onay', ['id' => $b['id']]) ?>" class="btn btn-sm btn-primary"><i class="fas fa-eye"></i> Gözden Geçir</a>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="iaReddet(<?= $b['id'] ?>)" title="Reddet — Son İşlenenler'de kalsın"><i class="fas fa-times"></i> Reddet</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="iaSil(<?= $b['id'] ?>)" title="Doğrudan sil — hiçbir yerde iz bırakmaz"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</form>

<h5 class="mb-2 d-flex align-items-center justify-content-between">
    <span><i class="fas fa-history"></i> Son İşlenenler</span>
    <button type="button" class="btn btn-sm btn-danger d-none" id="topluSilBtn" onclick="iaTopluSil()"><i class="fas fa-trash"></i> Seçilenleri Sil (<span id="topluSilSayi">0</span>)</button>
</h5>
<form method="POST" id="topluSilForm">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="toplu_sil">
    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light"><tr><th style="width:2rem"></th><th>Fatura No</th><th>Tedarikçi</th><th class="text-end">Tutar</th><th class="text-center">Durum</th><th></th></tr></thead>
                <tbody>
                <?php if (!$sonIslenen): ?><tr><td colspan="6" class="text-center text-muted py-3">Kayıt yok</td></tr><?php endif; ?>
                <?php foreach ($sonIslenen as $s): ?>
                    <tr>
                        <td class="text-center">
                            <?php if ($s['durum'] === 'reddedildi'): ?>
                                <input type="checkbox" class="form-check-input ia-chk" name="ids[]" value="<?= $s['id'] ?>" onchange="iaTopluSilGuncelle()">
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($s['fatura_no'] ?: '—') ?></td>
                        <td><?= htmlspecialchars($s['cari_ad'] ?: $s['tedarikci_unvan'] ?: '—') ?></td>
                        <td class="text-end"><?= formatMoney($s['genel_toplam'] ?: $s['xml_genel_toplam']) ?> ₺</td>
                        <td class="text-center">
                            <?= $s['durum'] === 'onaylandi' ? '<span class="badge bg-success">Onaylandı</span>' : '<span class="badge bg-secondary">Reddedildi</span>' ?>
                        </td>
                        <td class="text-nowrap">
                            <?php if ($s['fatura_id']): ?>
                                <a href="<?= url('fatura_goruntule', ['id' => $s['fatura_id']]) ?>" class="btn btn-sm btn-outline-primary">Faturayı Gör</a>
                            <?php elseif ($s['durum'] === 'reddedildi'): ?>
                                <button type="button" class="btn btn-sm btn-outline-success" onclick="iaGeriAl(<?= $s['id'] ?>)" title="Yeniden yüklemeden, tekrar onay bekleyenlere al"><i class="fas fa-rotate-left"></i> Tekrar Aktarıma Al</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="iaSil(<?= $s['id'] ?>)" title="Taslağı sil — aynı XML tekrar yüklenebilir olsun"><i class="fas fa-trash"></i> Sil</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</form>

<form method="POST" id="reddetForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="reddet"><input type="hidden" name="id" id="reddetId"></form>
<form method="POST" id="geriAlForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="geri_al"><input type="hidden" name="id" id="geriAlId"></form>
<form method="POST" id="silForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="sil"><input type="hidden" name="id" id="silId"></form>
<script>
function iaReddet(id) {
    if (confirm('Bu taslak reddedilecek, hiçbir fatura oluşmayacak. Emin misiniz?')) {
        document.getElementById('reddetId').value = id;
        document.getElementById('reddetForm').submit();
    }
}
function iaGeriAl(id) {
    if (confirm('Bu taslak tekrar "Onay Bekleyen Taslaklar" listesine alınacak. Devam edilsin mi?')) {
        document.getElementById('geriAlId').value = id;
        document.getElementById('geriAlForm').submit();
    }
}
function iaSil(id) {
    if (confirm('Bu taslak kalıcı olarak silinecek. Aynı fatura XML\'ini tekrar yükleyebilirsiniz. Emin misiniz?')) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}
function iaTopluSilGuncelle(hangi) {
    const chkClass = hangi === 'bekleyen' ? 'ia-chk-bekleyen' : 'ia-chk';
    const suffix = hangi === 'bekleyen' ? 'Bekleyen' : '';
    const n = document.querySelectorAll('.' + chkClass + ':checked').length;
    document.getElementById('topluSilSayi' + suffix).textContent = n;
    document.getElementById('topluSilBtn' + suffix).classList.toggle('d-none', n === 0);
}
function iaTopluSil(hangi) {
    const chkClass = hangi === 'bekleyen' ? 'ia-chk-bekleyen' : 'ia-chk';
    const formId = hangi === 'bekleyen' ? 'topluSilFormBekleyen' : 'topluSilForm';
    const n = document.querySelectorAll('.' + chkClass + ':checked').length;
    if (n === 0) return;
    const mesaj = hangi === 'bekleyen'
        ? (n + ' bekleyen taslak kalıcı olarak silinecek, hiçbir fatura oluşmayacak. Aynı XML\'ler tekrar yüklenebilir olacak. Emin misiniz?')
        : (n + ' reddedilen taslak kalıcı olarak silinecek. Aynı XML\'ler tekrar yüklenebilir olacak. Emin misiniz?');
    if (confirm(mesaj)) {
        document.getElementById(formId).submit();
    }
}
</script>
