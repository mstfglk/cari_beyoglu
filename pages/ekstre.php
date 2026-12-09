<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();

$cari_id = $_GET['cari_id'] ?? '';
$baslangic = $_GET['baslangic'] ?? '';
$bitis = $_GET['bitis'] ?? '';
$detay = !empty($_GET['detay']) ? 1 : 0;

if (!function_exists('ekstreMiktarStr')) {
    function ekstreMiktarStr($m) {
        $s = rtrim(rtrim(number_format((float)$m, 3, ',', '.'), '0'), ',');
        return $s === '' ? '0' : $s;
    }
}

$cariListesi = $db->query("SELECT `id`,`kod`,`ad` FROM `cariler` WHERE `is_active`=1 ORDER BY `kod`")->fetchAll();

$cari = null;
$hareketler = [];

if ($cari_id) {
    $stmt = $db->prepare("SELECT * FROM `cariler` WHERE `id`=?");
    $stmt->execute([$cari_id]);
    $cari = $stmt->fetch();

    if ($cari) {
        // sf.fatura_id / sf.fatura_no_manuel: satış fişi satırında hangi faturayla faturalandırıldığını göstermek için
        $sql = "SELECT h.*, sf.fatura_id as sf_fatura_id, sf.fatura_no_manuel as sf_fatura_no_manuel, fat2.fatura_no as sf_bagli_fatura_no
                FROM `hareketler` h
                LEFT JOIN `satis_fisleri` sf ON h.satis_fis_id = sf.id
                LEFT JOIN `faturalar` fat2 ON sf.fatura_id = fat2.id
                WHERE h.cari_id=?";
        $params = [$cari_id];

        if ($baslangic) {
            $sql .= " AND h.`tarih`>=?";
            $params[] = $baslangic;
        }
        if ($bitis) {
            $sql .= " AND h.`tarih`<=?";
            $params[] = $bitis;
        }
        $sql .= " ORDER BY h.`tarih` ASC, h.`id` ASC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $hareketler = $stmt->fetchAll();
    }
}

// Detaylı göster: satış fişi satırlarının altına kalemlerini basmak için tek sorguda topluca çek
$kalemlerMap = [];
if ($detay && $hareketler) {
    $fisIdler = array_values(array_unique(array_filter(array_column($hareketler, 'satis_fis_id'))));
    if ($fisIdler) {
        $ph = implode(',', array_fill(0, count($fisIdler), '?'));
        $kSt = $db->prepare("SELECT * FROM `satis_fis_kalemler` WHERE `fis_id` IN ($ph) ORDER BY `fis_id`, `id`");
        $kSt->execute($fisIdler);
        foreach ($kSt->fetchAll() as $k) {
            $kalemlerMap[$k['fis_id']][] = $k;
        }
    }
}
?>

<!-- Filtre -->
<div class="card mb-3">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <input type="hidden" name="page" value="ekstre">
            <div class="col-md-4">
                <label class="form-label">Cari Seçin</label>
                <select name="cari_id" id="ekstreCariSelect" class="form-select" required>
                    <option value="">Cari Seçin</option>
                    <?php foreach ($cariListesi as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $cari_id == $c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['kod'] . ' - ' . $c['ad']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Başlangıç</label>
                <input type="date" name="baslangic" class="form-control" value="<?= $baslangic ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Bitiş</label>
                <input type="date" name="bitis" class="form-control" value="<?= $bitis ?>">
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100"><i class="fas fa-search"></i> Göster</button>
            </div>
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="detayCheck" name="detay" value="1" <?= $detay ? 'checked' : '' ?> onchange="this.form.submit()">
                    <label class="form-check-label" for="detayCheck">
                        <i class="fas fa-list-ul"></i> Detaylı Göster — satış fişlerinin içindeki kalemleri de listele
                    </label>
                </div>
            </div>
        </form>
    </div>
</div>

<?php if ($cari): ?>
<!-- Cari Bilgileri -->
<div class="card mb-3">
    <div class="card-body">
        <div class="row">
            <div class="col-md-3"><strong>Kod:</strong> <?= htmlspecialchars($cari['kod']) ?></div>
            <div class="col-md-3"><strong>Ad:</strong> <?= htmlspecialchars($cari['ad']) ?></div>
            <div class="col-md-3"><strong>Telefon:</strong> <?= htmlspecialchars($cari['telefon'] ?? '-') ?></div>
            <div class="col-md-3"><strong>Güncel Bakiye:</strong> 
                <span class="<?= $cari['bakiye'] >= 0 ? 'text-danger' : 'text-success' ?>">
                    <strong><?= formatMoney($cari['bakiye']) ?> ₺</strong>
                </span>
            </div>
        </div>
    </div>
</div>

<!-- Ekstre Tablosu -->
<div class="card">
    <div class="card-header bg-white d-flex justify-content-between">
        <h5 class="mb-0"><i class="fas fa-file-alt"></i> Hesap Ekstresi</h5>
        <div>
            <?= navBackButton(null, 'Geri', 'btn-sm btn-outline-secondary') ?>
            <?php if ($cari_id): ?>
                <a href="<?= url('export_cari_ekstre', ['cari_id'=>$cari_id,'bas'=>$baslangic,'bit'=>$bitis,'detay'=>$detay]) ?>" class="btn btn-sm btn-success"><i class="fas fa-file-excel"></i> Excel</a>
            <?php endif; ?>
            <button onclick="window.print()" class="btn btn-sm btn-outline-primary"><i class="fas fa-print"></i> Yazdır</button>
        </div>
    </div>
    <div class="card-body">
        <?php if (count($hareketler) > 0): ?>
        <?php
        $topBorc = 0;
        $topAlacak = 0;
        $kalan = 0;
        ?>
        <div class="table-responsive">
            <table class="table table-bordered table-striped">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>Tarih</th>
                        <th>Belge No</th>
                        <th>Belge Tipi</th>
                        <th>Açıklama</th>
                        <th class="text-end">Borç</th>
                        <th class="text-end">Alacak</th>
                        <th class="text-end">Bakiye</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hareketler as $i => $h): ?>
                    <?php
                    $topBorc += $h['borc'];
                    $topAlacak += $h['alacak'];
                    $kalan += $h['borc'] - $h['alacak'];

                    // Modal'da gösterilecek belge tipi/id (tek yerde belirleyelim)
                    $belgeModalPage = null;
                    $belgeModalId = null;
                    $belgeIcon = null;
                    $belgeRenk = null;
                    $belgeTitle = null;
                    if (!empty($h['kasa_hareket_id'])) {
                        $belgeModalPage = 'kasa_hareket_goruntule';
                        $belgeModalId = $h['kasa_hareket_id'];
                        $belgeIcon = 'fa-wallet';
                        $belgeRenk = 'info';
                        $belgeTitle = 'Kasa hareketi';
                    } elseif (!empty($h['fatura_id'])) {
                        $belgeModalPage = 'fatura_goruntule';
                        $belgeModalId = $h['fatura_id'];
                        $belgeIcon = 'fa-file-invoice';
                        $belgeRenk = 'primary';
                        $belgeTitle = 'Fatura';
                    } elseif (!empty($h['satis_fis_id'])) {
                        $belgeModalPage = 'satis_fis_goruntule';
                        $belgeModalId = $h['satis_fis_id'];
                        $belgeIcon = 'fa-receipt';
                        $belgeRenk = 'success';
                        $belgeTitle = 'Satış fişi';
                    }

                    // Satış fişi ise, hangi faturayla eşleştirildiğini göster (faturalandı mı takibi)
                    $sfFaturaEtiket = null; $sfFaturaLink = null;
                    if (!empty($h['satis_fis_id'])) {
                        if (!empty($h['sf_fatura_id'])) {
                            $sfFaturaEtiket = $h['sf_bagli_fatura_no'];
                            $sfFaturaLink = url('fatura_goruntule', ['id' => $h['sf_fatura_id']]);
                        } elseif (!empty($h['sf_fatura_no_manuel'])) {
                            $sfFaturaEtiket = $h['sf_fatura_no_manuel'] . ' (harici)';
                        }
                    }

                    // URL'leri PHP ile hazır oluştur (pretty URL / query-string fark etmez, url() halleder)
                    $tamSayfaUrl = $belgeModalPage ? url($belgeModalPage, ['id' => $belgeModalId]) : '';
                    // Fragment URL için doğrudan index.php tabanlı URL kullanıyoruz (rewrite'a bağımlı kalmıyoruz)
                    $appBase = rtrim(str_replace('/index.php', '', $_SERVER['SCRIPT_NAME'] ?? ''), '/');
                    $fragmentUrl = $belgeModalPage
                        ? $appBase . '/index.php?' . http_build_query(['page' => $belgeModalPage, 'id' => $belgeModalId, 'fragment' => 1])
                        : '';
                    ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                        <td>
                            <?= htmlspecialchars($h['belge_no'] ?? '-') ?>
                            <?php if ($belgeModalPage): ?>
                                <a href="<?= htmlspecialchars($tamSayfaUrl) ?>"
                                   class="text-<?= $belgeRenk ?> ms-1 belge-modal-link"
                                   data-fragment-url="<?= htmlspecialchars($fragmentUrl) ?>"
                                   data-full-url="<?= htmlspecialchars($tamSayfaUrl) ?>"
                                   data-title="<?= htmlspecialchars(($belgeTitle ?? '') . ' — ' . ($h['belge_no'] ?? ''), ENT_QUOTES) ?>"
                                   title="<?= $belgeTitle ?> (modal'da aç)">
                                    <i class="fas <?= $belgeIcon ?>"></i>
                                </a>
                            <?php endif; ?>
                            <?php if ($sfFaturaEtiket): ?>
                                <?php if ($sfFaturaLink): ?>
                                    <a href="<?= htmlspecialchars($sfFaturaLink) ?>" class="badge bg-success text-decoration-none ms-1" title="Faturayı görüntüle">
                                        <i class="fas fa-file-invoice"></i> <?= htmlspecialchars($sfFaturaEtiket) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="badge bg-info text-dark ms-1" title="Harici (sistem dışı) fatura">
                                        <i class="fas fa-external-link-alt"></i> <?= htmlspecialchars($sfFaturaEtiket) ?>
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($h['belge_tipi']) ?></td>
                        <td><?= htmlspecialchars($h['aciklama'] ?? '-') ?></td>
                        <td class="text-end text-danger"><?= $h['borc'] > 0 ? formatMoney($h['borc']) : '-' ?></td>
                        <td class="text-end text-success"><?= $h['alacak'] > 0 ? formatMoney($h['alacak']) : '-' ?></td>
                        <td class="text-end <?= $kalan >= 0 ? 'text-danger' : 'text-success' ?>">
                            <strong><?= formatMoney($kalan) ?></strong>
                        </td>
                    </tr>
                    <?php if ($detay && !empty($h['satis_fis_id']) && !empty($kalemlerMap[$h['satis_fis_id']])): ?>
                    <tr class="ekstre-detay-satir">
                        <td></td>
                        <td colspan="7" class="p-0">
                            <table class="table table-sm table-borderless mb-0 ekstre-kalem-tablo">
                                <thead>
                                    <tr class="text-muted small">
                                        <th style="width:45%">Ürün</th>
                                        <th class="text-end">Miktar</th>
                                        <th class="text-end">Birim Fiyat</th>
                                        <th class="text-end">Tutar</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($kalemlerMap[$h['satis_fis_id']] as $k): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($k['urun_ad']) ?></td>
                                        <td class="text-end"><?= ekstreMiktarStr($k['miktar']) ?> <?= htmlspecialchars($k['birim']) ?></td>
                                        <td class="text-end"><?= formatMoney($k['birim_fiyat']) ?></td>
                                        <td class="text-end"><?= formatMoney($k['toplam']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
                <tfoot class="table-warning">
                    <tr>
                        <th colspan="5" class="text-end">TOPLAM:</th>
                        <th class="text-end text-danger"><?= formatMoney($topBorc) ?> ₺</th>
                        <th class="text-end text-success"><?= formatMoney($topAlacak) ?> ₺</th>
                        <th class="text-end <?= $kalan >= 0 ? 'text-danger' : 'text-success' ?>"><?= formatMoney($kalan) ?> ₺</th>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php else: ?>
            <div class="text-center text-muted py-4">
                <i class="fas fa-inbox fa-3x mb-3"></i>
                <p>Bu cari için hareket kaydı bulunamadı</p>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php elseif ($cari_id): ?>
    <div class="alert alert-warning">Cari bulunamadı!</div>
<?php else: ?>
    <div class="alert alert-info"><i class="fas fa-info-circle"></i> Ekstre görmek için yukarıdan bir cari seçin.</div>
<?php endif; ?>

<!-- BELGE DETAY MODAL (Fatura / Satış Fişi / Kasa Hareketi) -->
<div class="modal fade" id="belgeModal" tabindex="-1" aria-labelledby="belgeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title" id="belgeModalLabel"><i class="fas fa-file-alt"></i> Belge Detayı</h5>
                <div class="ms-auto me-2">
                    <a href="#" id="belgeTamSayfaLink" class="btn btn-sm btn-outline-primary" target="_blank">
                        <i class="fas fa-external-link-alt"></i> Tam Sayfa Aç
                    </a>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body" id="belgeModalBody">
                <div class="text-center py-5">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Yükleniyor...</span>
                    </div>
                    <p class="mt-2 text-muted">Belge yükleniyor...</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
            </div>
        </div>
    </div>
</div>

<!-- Select2 — Cari arama için -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(function() {
    $('#ekstreCariSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '🔍 Cari ara (kod veya ad)...',
        width: '100%'
    });
});
</script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var modalEl = document.getElementById('belgeModal');
    if (!modalEl) return;
    var modal = new bootstrap.Modal(modalEl);
    var modalBody = document.getElementById('belgeModalBody');
    var modalTitle = document.getElementById('belgeModalLabel');
    var tamSayfaLink = document.getElementById('belgeTamSayfaLink');

    // Tüm belge linklerini yakala
    document.querySelectorAll('.belge-modal-link').forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            var fragmentUrl = this.dataset.fragmentUrl;
            var fullUrl = this.dataset.fullUrl;
            var title = this.dataset.title || 'Belge Detayı';

            if (!fragmentUrl) {
                console.error('Fragment URL bulunamadı', this);
                return;
            }

            modalTitle.innerHTML = '<i class="fas fa-file-alt"></i> ' + title;
            tamSayfaLink.href = fullUrl;

            // Loading göster
            modalBody.innerHTML = '<div class="text-center py-5">' +
                '<div class="spinner-border text-primary" role="status"><span class="visually-hidden">Yükleniyor...</span></div>' +
                '<p class="mt-2 text-muted">Belge yükleniyor...</p></div>';

            modal.show();

            // AJAX ile fragment'ı çek
            fetch(fragmentUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function(r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.text();
                })
                .then(function(html) {
                    modalBody.innerHTML = '<div class="modal-belge-icerik">' + html + '</div>';
                    // Modal içinde "Geri Dön" tarzı butonları gizle (anlamsız)
                    modalBody.querySelectorAll('.no-print a').forEach(function(el) {
                        var txt = (el.textContent || '').toLowerCase();
                        if (txt.indexOf('geri') > -1 || txt.indexOf('listele') > -1) {
                            el.style.display = 'none';
                        }
                    });
                })
                .catch(function(err) {
                    modalBody.innerHTML = '<div class="alert alert-danger">' +
                        '<i class="fas fa-exclamation-triangle"></i> Belge yüklenemedi: ' +
                        (err.message || 'Bilinmeyen hata') +
                        '<br><small>URL: <code>' + fragmentUrl + '</code></small></div>';
                });
        });
    });
});
</script>

<style>
/* Ekstre "Detaylı Göster" — satış fişi kalem alt-tablosu */
.ekstre-detay-satir { background: #f8f9fa; }
.ekstre-detay-satir td { border-top: none !important; }
.ekstre-kalem-tablo { font-size: 12.5px; }
.ekstre-kalem-tablo th { border-bottom: 1px solid #dee2e6 !important; font-weight: 600; }
.ekstre-kalem-tablo td, .ekstre-kalem-tablo th { padding: 4px 8px; }

/* Modal içindeki belge görünümü için minik düzeltmeler */
#belgeModal .modal-belge-icerik .card {
    border: none;
    box-shadow: none;
}
#belgeModal .modal-belge-icerik .no-print {
    margin-bottom: 1rem !important;
}
/* Modal açıkken yazdır butonu modal'ı yazdırmasın diye */
@media print {
    .modal { display: none !important; }
}
</style>