<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
$db = getDB();
$mesaj = ''; $hata = '';

// Sil — sadece POST + CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sil') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $silId = safeInt($_POST['id'] ?? 0);
        if ($silId) {
            $db->prepare("UPDATE `stok` SET `is_active`=0 WHERE `id`=?")->execute([$silId]);
            logActivity('stok_sil', "Ürün pasif: $silId");
            $mesaj = 'Ürün silindi (pasif edildi)!';
            setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
            redirectTo('stok');
        }
    }
}

$search   = clean($_GET['ara'] ?? '');
$kategori = safeInt($_GET['kategori'] ?? 0);
$marka    = safeInt($_GET['marka'] ?? 0);
$kritik   = !empty($_GET['kritik']);

$sql = "SELECT s.*, sk.ad as kategori_ad, mk.ad as marka_ad FROM `stok` s LEFT JOIN `stok_kategoriler` sk ON s.kategori_id = sk.id LEFT JOIN `urun_markalari` mk ON s.marka_id = mk.id WHERE s.is_active=1";
$params = [];

if ($search) {
    // Esnek çok kelimeli arama: her kelime (sırasız) ad/kod/barkod/raf/açıklamanın
    // herhangi birinde geçiyorsa eşleşir — "ön balata" ve "balata ön" aynı sonucu bulur.
    $kelimeler = array_filter(preg_split('/\s+/', trim($search)));
    foreach ($kelimeler as $kelime) {
        $sql .= " AND (s.ad LIKE ? OR s.kod LIKE ? OR s.barkod LIKE ? OR s.raf_kodu LIKE ? OR s.aciklama LIKE ?)";
        $like = "%$kelime%";
        $params = array_merge($params, [$like,$like,$like,$like,$like]);
    }
}
if ($kategori) { $sql .= " AND s.kategori_id=?"; $params[] = $kategori; }
if ($marka)    { $sql .= " AND s.marka_id=?"; $params[] = $marka; }
if ($kritik)   { $sql .= " AND s.miktar <= s.min_miktar"; }
$sql .= " ORDER BY s.kod ASC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$urunler = $stmt->fetchAll();

$kategoriler = $db->query("SELECT * FROM `stok_kategoriler` ORDER BY `ad`")->fetchAll();
$markalar = $db->query("SELECT * FROM `urun_markalari` WHERE `is_active`=1 ORDER BY `siralama`,`ad`")->fetchAll();
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= htmlspecialchars($hata) ?></div><?php endif; ?>

<div class="card mb-3 no-print">
    <div class="card-body">
        <form method="GET" class="row g-2">
            <input type="hidden" name="page" value="stok">
            <div class="col-md-4">
                <input type="text" name="ara" class="form-control" placeholder="Kod, ad, raf, barkod, açıklama... (çok kelime, sırasız)" value="<?= htmlspecialchars($search) ?>" autofocus>
            </div>
            <div class="col-md-2">
                <select name="kategori" class="form-select">
                    <option value="">Tüm Kategoriler</option>
                    <?php foreach ($kategoriler as $k): ?>
                        <option value="<?= $k['id'] ?>" <?= $kategori == $k['id'] ? 'selected' : '' ?>><?= htmlspecialchars($k['ad']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select name="marka" class="form-select">
                    <option value="">Tüm Markalar</option>
                    <?php foreach ($markalar as $mk): ?>
                        <option value="<?= $mk['id'] ?>" <?= $marka == $mk['id'] ? 'selected' : '' ?>><?= htmlspecialchars($mk['ad']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select name="kritik" class="form-select">
                    <option value="">Tüm Stoklar</option>
                    <option value="1" <?= $kritik ? 'selected' : '' ?>>Kritik Stoklar</option>
                </select>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Ara</button>
                <a href="<?= url('stok') ?>" class="btn btn-secondary">Temizle</a>
                <a href="<?= url('stok_ekle') ?>" class="btn btn-success"><i class="fas fa-plus"></i> Yeni Ürün</a>
                <a href="<?= url('etiket_yazdir') ?>" class="btn btn-info"><i class="fas fa-tags"></i> Toplu Etiket</a>
            </div>
        </form>
    </div>
</div>

<form method="POST" id="silForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="sil">
    <input type="hidden" name="id" id="silId">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover table-striped align-middle">
                <thead class="table-dark">
                    <tr>
                        <th width="60">Resim</th>
                        <th>Kod</th>
                        <th>Raf</th>
                        <th>Ürün Adı</th>
                        <th>Kategori</th>
                        <th>Marka</th>
                        <th>Birim</th>
                        <th class="text-end">Alış ₺</th>
                        <th class="text-end">Satış ₺</th>
                        <th class="text-end">Miktar</th>
                        <th class="text-end">Min</th>
                        <th class="text-center">Durum</th>
                        <th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($urunler as $u):
                        $kritikMi = $u['miktar'] <= $u['min_miktar'];
                    ?>
                    <tr class="<?= $kritikMi ? 'table-danger' : '' ?>">
                        <td class="text-center">
                            <?php if (!empty($u['resim'])): ?>
                                <a href="javascript:void(0)"
                                   onclick="resimPopupGoster('uploads/urunler/<?= htmlspecialchars($u['resim']) ?>', '<?= htmlspecialchars(addslashes($u['kod'].' - '.$u['ad'])) ?>')"
                                   title="Resmi büyüt">
                                    <img src="uploads/urunler/thumb_<?= htmlspecialchars($u['resim']) ?>"
                                         alt="<?= htmlspecialchars($u['ad']) ?>"
                                         style="width:44px;height:44px;object-fit:cover;border-radius:6px;border:1px solid #dee2e6;cursor:pointer;transition:transform 0.2s;"
                                         onmouseover="this.style.transform='scale(1.1)'"
                                         onmouseout="this.style.transform='scale(1)'">
                                </a>
                            <?php else: ?>
                                <span class="text-muted" style="font-size:24px;"><i class="fas fa-image"></i></span>
                            <?php endif; ?>
                        </td>
                        <td><strong><?= htmlspecialchars($u['kod']) ?></strong>
                            <?php if (!empty($u['barkod'])): ?>
                                <br><small class="text-muted font-monospace" style="font-size:10px;">
                                    <i class="fas fa-barcode"></i> <?= htmlspecialchars($u['barkod']) ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($u['raf_kodu'])): ?>
                                <span class="badge bg-dark"><?= htmlspecialchars($u['raf_kodu']) ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($u['ad']) ?>
                            <?php if (!empty($u['aciklama'])): ?>
                                <br><small class="text-muted" title="<?= htmlspecialchars($u['aciklama']) ?>">
                                    <i class="fas fa-info-circle"></i>
                                    <?= htmlspecialchars(mb_substr($u['aciklama'], 0, 80)) . (mb_strlen($u['aciklama'])>80 ? '...' : '') ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($u['kategori_ad'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($u['marka_ad'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($u['birim']) ?></td>
                        <td class="text-end"><?= formatMoney($u['alis_fiyat']) ?></td>
                        <td class="text-end"><?= formatMoney($u['satis_fiyat']) ?></td>
                        <td class="text-end"><strong><?= $u['miktar'] ?></strong></td>
                        <td class="text-end"><?= $u['min_miktar'] ?></td>
                        <td class="text-center">
                            <?php if ($kritikMi): ?>
                                <span class="badge bg-danger"><i class="fas fa-exclamation-triangle"></i> Kritik</span>
                            <?php else: ?>
                                <span class="badge bg-success">Normal</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <a href="<?= url('stok_duzenle', ['id' => $u['id']]) ?>" class="btn btn-sm btn-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                            <a href="<?= url('etiket_yazdir', ['ids' => $u['id'], 'adetler' => $u['id'].':1']) ?>" target="_blank" class="btn btn-sm btn-info" title="Etiket Yazdır"><i class="fas fa-tags"></i></a>
                            <button type="button" class="btn btn-sm btn-danger" onclick="urunSil(<?= $u['id'] ?>, '<?= htmlspecialchars($u['kod'].' - '.$u['ad'], ENT_QUOTES) ?>')" title="Sil"><i class="fas fa-trash"></i></button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$urunler): ?>
                        <tr><td colspan="12" class="text-center text-muted py-4">Ürün bulunamadı</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="text-muted">Toplam: <?= count($urunler) ?> ürün</div>
    </div>
</div>

<!-- ============ RESIM POPUP MODAL (Lightbox) ============ -->
<div class="modal fade" id="resimPopupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content" style="background:rgba(0,0,0,0.95); border:none;">
            <div class="modal-header border-0">
                <h6 class="modal-title text-white" id="resimPopupBaslik" style="text-shadow:0 2px 4px rgba(0,0,0,0.5);"></h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body text-center p-2">
                <img id="resimPopupImg" src="" alt=""
                     style="max-width:100%; max-height:75vh; object-fit:contain; border-radius:8px; box-shadow:0 10px 40px rgba(0,0,0,0.5);">
            </div>
            <div class="modal-footer border-0 justify-content-between">
                <a id="resimPopupYeniSekme" href="#" target="_blank" class="btn btn-sm btn-outline-light">
                    <i class="fas fa-external-link-alt"></i> Yeni Sekmede Aç
                </a>
                <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Kapat (ESC)</button>
            </div>
        </div>
    </div>
</div>

<script>
function urunSil(id, ad) {
    if (confirm(ad + ' silinecek (pasif edilecek). Emin misiniz?')) {
        document.getElementById('silId').value = id;
        document.getElementById('silForm').submit();
    }
}

function resimPopupGoster(url, baslik) {
    document.getElementById('resimPopupImg').src = url;
    document.getElementById('resimPopupBaslik').textContent = baslik;
    document.getElementById('resimPopupYeniSekme').href = url;
    var modal = new bootstrap.Modal(document.getElementById('resimPopupModal'));
    modal.show();
}
</script>
