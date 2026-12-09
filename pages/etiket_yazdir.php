<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
require_once __DIR__ . '/../includes/barkod_helper.php';

$db = getDB();
$boyut = clean($_GET['boyut'] ?? '40x25'); // 40x25 | 80mm | a4
$sifreliFiyat = !isset($_GET['sifre']) || $_GET['sifre'] !== '0';

// Hangi ürünler basılacak?
$urun_ids = $_GET['ids'] ?? '';
$ids = array_filter(array_map('intval', explode(',', $urun_ids)));
$adetler = $_GET['adetler'] ?? ''; // "1:5,2:3" → ürün 1 için 5 etiket, 2 için 3
$adetMap = [];
if ($adetler) {
    foreach (explode(',', $adetler) as $pair) {
        $parts = explode(':', $pair);
        if (count($parts) === 2) {
            $adetMap[(int)$parts[0]] = max(1, min(100, (int)$parts[1]));
        }
    }
}

// Eğer hiçbir id verilmediyse, filtre/seçim formu göster
if (empty($ids)) {
    $kategoriler = $db->query("SELECT id, ad FROM `stok_kategoriler` ORDER BY ad")->fetchAll();
    $urunler = $db->query("SELECT id, kod, ad, barkod, raf_kodu, satis_fiyat, kategori_id FROM `stok` WHERE is_active = 1 ORDER BY kod LIMIT 500")->fetchAll();
    ?>
    <h2 class="mb-3"><i class="fas fa-tags"></i> Etiket Yazdırma</h2>

    <div class="alert alert-info">
        <i class="fas fa-info-circle"></i>
        Ürünleri seç, etiket boyutunu belirle, "Etiketleri Yazdır" butonuna bas. Etiketler yeni sekmede açılır, oradan yazdırabilirsin.
    </div>

    <form method="GET" target="_blank">
        <input type="hidden" name="page" value="etiket_yazdir">

        <div class="card mb-3">
            <div class="card-header bg-primary text-white"><h6 class="mb-0">📐 Etiket Boyutu</h6></div>
            <div class="card-body">
                <div class="row g-2">
                    <div class="col-md-4">
                        <label class="card border-2 p-3 d-block" style="cursor:pointer">
                            <input type="radio" name="boyut" value="40x25" checked>
                            <strong>40×25 mm Termal Etiket</strong>
                            <small class="d-block text-muted">Profesyonel raf etiketi (Argox, Zebra, Honeywell vb.)</small>
                        </label>
                    </div>
                    <div class="col-md-4">
                        <label class="card border-2 p-3 d-block" style="cursor:pointer">
                            <input type="radio" name="boyut" value="80mm">
                            <strong>80 mm Termal Fiş</strong>
                            <small class="d-block text-muted">Mevcut fiş printerınla (büyük etiket)</small>
                        </label>
                    </div>
                    <div class="col-md-4">
                        <label class="card border-2 p-3 d-block" style="cursor:pointer">
                            <input type="radio" name="boyut" value="a4">
                            <strong>A4 — 24 Etiket / Sayfa</strong>
                            <small class="d-block text-muted">Avery 3475 uyumlu (3×8), lazer yazıcı</small>
                        </label>
                    </div>
                </div>

                <div class="form-check mt-3">
                    <input type="checkbox" class="form-check-input" id="sifreChk" name="sifre" value="1" checked>
                    <label class="form-check-label" for="sifreChk">
                        <strong>🔐 Roma rakamı ile şifreli fiyat ekle</strong>
                        <small class="text-muted d-block">Müşteri normal fiyatı görür, sen küçük puntoyla Roma rakamlı şifreyi görürsün (klasik usta taktiği)</small>
                    </label>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-success text-white d-flex justify-content-between">
                <h6 class="mb-0">📦 Ürün Seçimi</h6>
                <div>
                    <button type="button" class="btn btn-sm btn-light" onclick="seciliMi(true)">Tümünü Seç</button>
                    <button type="button" class="btn btn-sm btn-light" onclick="seciliMi(false)">Temizle</button>
                </div>
            </div>
            <div class="card-body">
                <input type="text" id="urunFilter" class="form-control mb-2" placeholder="🔍 Filtrele (kod, ad, raf no...)">
                <div class="table-responsive" style="max-height:500px; overflow-y:auto;">
                    <table class="table table-sm table-hover">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th width="30"><input type="checkbox" id="tumSec" onchange="seciliMi(this.checked)"></th>
                                <th>Kod</th>
                                <th>Ad</th>
                                <th>Barkod</th>
                                <th>Raf</th>
                                <th class="text-end">Fiyat</th>
                                <th width="80" class="text-center">Adet</th>
                            </tr>
                        </thead>
                        <tbody id="urunTbody">
                            <?php foreach ($urunler as $u): ?>
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="<?= $u['id'] ?>" class="form-check-input urun-cb"></td>
                                <td><code><?= htmlspecialchars($u['kod']) ?></code></td>
                                <td><?= htmlspecialchars($u['ad']) ?></td>
                                <td><small><?= htmlspecialchars($u['barkod'] ?? '-') ?></small></td>
                                <td><?= htmlspecialchars($u['raf_kodu'] ?? '-') ?></td>
                                <td class="text-end"><?= formatMoney($u['satis_fiyat']) ?> ₺</td>
                                <td><input type="number" name="adet[<?= $u['id'] ?>]" value="1" min="1" max="50" class="form-control form-control-sm" style="width:60px"></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer">
                <button type="submit" class="btn btn-primary btn-lg" id="yazdirBtn">
                    <i class="fas fa-print"></i> Etiketleri Hazırla ve Yazdır
                </button>
                <span class="ms-2 text-muted">Seçili: <span id="secimSayisi">0</span> ürün</span>
            </div>
        </div>
    </form>

    <script>
    function seciliMi(durum) {
        document.querySelectorAll('.urun-cb').forEach(function(cb) { cb.checked = durum; });
        secimSay();
    }
    function secimSay() {
        document.getElementById('secimSayisi').textContent = document.querySelectorAll('.urun-cb:checked').length;
    }
    document.getElementById('urunTbody').addEventListener('change', secimSay);

    // Filtre
    document.getElementById('urunFilter').addEventListener('input', function() {
        var q = this.value.toLowerCase();
        document.querySelectorAll('#urunTbody tr').forEach(function(tr) {
            tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
        });
    });

    // Form submit: ids ve adet'leri tek query'e çevir
    document.querySelector('form').addEventListener('submit', function(e) {
        e.preventDefault();
        var ids = [], adetler = [];
        document.querySelectorAll('.urun-cb:checked').forEach(function(cb) {
            var id = cb.value;
            var adetInput = document.querySelector('input[name="adet[' + id + ']"]');
            var adet = adetInput ? parseInt(adetInput.value) || 1 : 1;
            ids.push(id);
            adetler.push(id + ':' + adet);
        });
        if (ids.length === 0) { alert('En az bir ürün seçin!'); return; }
        var boyut = document.querySelector('input[name="boyut"]:checked').value;
        var sifre = document.getElementById('sifreChk').checked ? '1' : '0';
        var url = '?page=etiket_yazdir&boyut=' + boyut + '&sifre=' + sifre + '&ids=' + ids.join(',') + '&adetler=' + encodeURIComponent(adetler.join(','));
        window.open(url, '_blank');
    });
    </script>
    <?php
    return;
}

// ============================================================
// YAZDIRMA MODU — Ürünleri getir ve etiketleri çıkar
// ============================================================
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$urunler = $db->prepare("SELECT id, kod, ad, barkod, raf_kodu, satis_fiyat FROM `stok` WHERE id IN ($placeholders)");
$urunler->execute($ids);
$urunler = $urunler->fetchAll();

// id → urun map
$urunMap = [];
foreach ($urunler as $u) $urunMap[$u['id']] = $u;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<title>Etiketler — <?= htmlspecialchars($boyut) ?></title>
<?= etiketCSS() ?>
<style>
body { background: #f0f0f0; padding: 0; margin: 0; }
.no-print-bar { background: #1e3a5f; color: white; padding: 10px; text-align: center; }
.no-print-bar button { background: #007bff; color: white; border: none; padding: 8px 20px; border-radius: 4px; cursor: pointer; margin: 0 5px; font-size: 14px; }
.no-print-bar button:hover { background: #0056b3; }
.icerik { padding: 10mm; background: white; min-height: 100vh; }
@media print {
    .no-print-bar { display: none; }
    .icerik { padding: 0; }
}
</style>
</head>
<body>
<div class="no-print-bar no-print">
    <strong>📄 <?= count($ids) ?> ürün için etiketler hazırlandı</strong> —
    <button onclick="window.print()">🖨️ Yazdır</button>
    <button onclick="window.close()" style="background:#6c757d">Kapat</button>
</div>

<div class="icerik">
<?php if ($boyut === 'a4'): ?>
    <div class="etiket-a4-sayfa">
    <?php foreach ($ids as $id):
        if (!isset($urunMap[$id])) continue;
        $adet = $adetMap[$id] ?? 1;
        for ($i = 0; $i < $adet; $i++):
            echo etiketRender($urunMap[$id], 'a4', $sifreliFiyat);
        endfor;
    endforeach; ?>
    </div>
<?php else: ?>
    <?php foreach ($ids as $id):
        if (!isset($urunMap[$id])) continue;
        $adet = $adetMap[$id] ?? 1;
        for ($i = 0; $i < $adet; $i++):
            echo etiketRender($urunMap[$id], $boyut, $sifreliFiyat);
        endfor;
    endforeach; ?>
<?php endif; ?>
</div>

<script>
// Otomatik yazdırma diyalogu (kullanıcı tercih edebilsin)
// window.addEventListener('load', function() { setTimeout(function(){ window.print(); }, 500); });
</script>
</body>
</html>
<?php
exit;
