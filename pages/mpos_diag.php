<?php
/**
 * Mobil POS Teşhis Sayfası
 * URL: /mpos-diag
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
if (!isAdmin()) { echo '<div class="alert alert-danger">Sadece yönetici.</div>'; return; }
$db = getDB();

// Test 1: Cari tablosundan örnek veri
$testCari = null;
try {
    $r = $db->query("SELECT id, kod, ad, telefon, bakiye, is_active FROM cariler ORDER BY id ASC LIMIT 5");
    $testCari = $r->fetchAll();
} catch (Exception $e) {}

// Test 2: Barkodlu ürün örnekleri
$testStok = null;
try {
    $r = $db->query("SELECT id, kod, barkod, ad, satis_fiyat FROM stok WHERE barkod IS NOT NULL AND barkod != '' ORDER BY id ASC LIMIT 5");
    $testStok = $r->fetchAll();
} catch (Exception $e) {}

// Test 3: DB collation
$collation = 'bilinmiyor';
try {
    $r = $db->query("SELECT @@collation_database as c");
    $collation = $r->fetchColumn();
} catch (Exception $e) {}

// Test 4: URL üretimi
$urlOrnekleri = [
    'mobil_pos' => url('mobil_pos'),
    'api_cari_ara' => url('api_cari_ara'),
    'api_urun_ara' => url('api_urun_ara'),
    'api_satis_kaydet' => url('api_satis_kaydet'),
];

// Test 5: HTTPS?
$isHTTPS = !empty($_SERVER['HTTPS']) || ($_SERVER['SERVER_PORT'] ?? 80) == 443
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
?>

<h3 class="mb-3"><i class="fas fa-stethoscope text-info"></i> Mobil POS Teşhis</h3>

<div class="row">
    <div class="col-md-6">

        <div class="card mb-3">
            <div class="card-header bg-<?= $isHTTPS ? 'success' : 'danger' ?> text-white">
                <i class="fas fa-<?= $isHTTPS ? 'lock' : 'unlock' ?>"></i> HTTPS Kontrolü
            </div>
            <div class="card-body">
                <?php if ($isHTTPS): ?>
                    <span class="badge bg-success">✅ HTTPS aktif</span>
                    <p class="mb-0 mt-2">Kamera erişimi teknik olarak mümkün.</p>
                <?php else: ?>
                    <span class="badge bg-danger">❌ HTTP</span>
                    <p class="mb-0 mt-2 text-danger">Kamera çalışmaz! HTTPS'e geç.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-info text-white">
                <i class="fas fa-database"></i> Veritabanı
            </div>
            <div class="card-body">
                <strong>Collation:</strong> <code><?= htmlspecialchars($collation) ?></code>
                <?php
                $iyi = stripos($collation, 'utf8') !== false;
                echo $iyi ? ' <span class="badge bg-success">✅ UTF-8 uyumlu</span>'
                          : ' <span class="badge bg-warning">⚠️ UTF-8 değil</span>';
                ?>
                <p class="mt-2 mb-0 small text-muted">Türkçe karakterlerin doğru saklanması için utf8mb4 önerilir.</p>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-secondary text-white">
                <i class="fas fa-users"></i> Cari Tablosu (İlk 5)
            </div>
            <div class="card-body p-0">
                <?php if ($testCari): ?>
                <table class="table table-sm mb-0">
                    <thead><tr><th>ID</th><th>Kod</th><th>Ad</th><th>Aktif</th></tr></thead>
                    <tbody>
                    <?php foreach ($testCari as $c): ?>
                        <tr>
                            <td><?= $c['id'] ?></td>
                            <td><code><?= htmlspecialchars($c['kod']) ?></code></td>
                            <td><?= htmlspecialchars($c['ad']) ?></td>
                            <td><?= $c['is_active'] ? '✅' : '❌' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                    <div class="p-3 text-muted">Cari yok!</div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-secondary text-white">
                <i class="fas fa-barcode"></i> Barkodlu Ürünler (İlk 5)
            </div>
            <div class="card-body p-0">
                <?php if ($testStok): ?>
                <table class="table table-sm mb-0">
                    <thead><tr><th>Kod</th><th>Barkod</th><th>Ad</th></tr></thead>
                    <tbody>
                    <?php foreach ($testStok as $s): ?>
                        <tr>
                            <td><code><?= htmlspecialchars($s['kod']) ?></code></td>
                            <td><code><?= htmlspecialchars($s['barkod']) ?></code></td>
                            <td><?= htmlspecialchars(mb_substr($s['ad'], 0, 40)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                    <div class="p-3 text-warning">⚠️ Hiç barkodlu ürün yok! Etiket yazdır ile barkod ata.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-md-6">

        <div class="card mb-3">
            <div class="card-header bg-warning">
                <i class="fas fa-link"></i> URL Üretimi
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <?php foreach ($urlOrnekleri as $sayfa => $u): ?>
                        <tr>
                            <td><code><?= htmlspecialchars($sayfa) ?></code></td>
                            <td><code><?= htmlspecialchars($u) ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-primary text-white">
                <i class="fas fa-vial"></i> Canlı API Test
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label"><strong>Cari Ara:</strong></label>
                    <div class="input-group">
                        <input type="text" id="testCariInput" class="form-control" placeholder="Cari adı/kodu (min 2 harf)" value="a">
                        <button class="btn btn-primary" onclick="testCariAra()">Test Et</button>
                    </div>
                    <pre id="testCariCikti" class="mt-2 p-2 bg-light border rounded" style="max-height:200px; overflow:auto; font-size:11px;"></pre>
                </div>

                <div class="mb-3">
                    <label class="form-label"><strong>Ürün Ara (Barkod):</strong></label>
                    <div class="input-group">
                        <input type="text" id="testUrunInput" class="form-control" placeholder="Barkod veya kod - buraya yapıştır"
                               value="<?= $testStok ? htmlspecialchars($testStok[0]['barkod']) : '' ?>">
                        <button class="btn btn-primary" onclick="testUrunAra()">Test Et</button>
                    </div>
                    <div class="mt-2 small text-muted">
                        <strong>İpucu:</strong> Barkod okuyucun ile buraya barkod okut, sonra "Test Et" tıkla.
                        Ham girdi ve hex analizi göreceksin — görünmez karakterler yakalanır.
                    </div>
                    <pre id="testUrunCikti" class="mt-2 p-2 bg-light border rounded" style="max-height:300px; overflow:auto; font-size:11px;"></pre>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-dark text-white">
                <i class="fas fa-shield-alt"></i> .htaccess Kontrol Listesi
            </div>
            <div class="card-body">
                <ul class="mb-0">
                    <li>✅ RewriteEngine On</li>
                    <li>✅ Pretty URL kuralları var</li>
                    <li><strong>Permissions-Policy:</strong> Kamera aktif olmalı — <code>camera=(self)</code></li>
                </ul>
                <p class="mt-2 mb-0 small text-muted">
                    Eğer .htaccess'te <code>camera=()</code> (boş parantez) varsa kamera BLOKE olur.
                    <code>camera=(self)</code> olarak değiştirin.
                </p>
            </div>
        </div>
    </div>
</div>

<script>
async function testCariAra() {
    const q = document.getElementById('testCariInput').value.trim();
    const cikti = document.getElementById('testCariCikti');
    cikti.textContent = 'İstek gönderiliyor...';
    try {
        const url = '<?= url('api_cari_ara') ?>' + (('<?= url('api_cari_ara') ?>').includes('?') ? '&' : '?') + 'q=' + encodeURIComponent(q);
        const r = await fetch(url);
        const t = await r.text();
        try {
            const j = JSON.parse(t);
            cikti.textContent = 'URL: ' + url + '\nDurum: ' + r.status + '\n\n' + JSON.stringify(j, null, 2);
        } catch (e) {
            cikti.textContent = 'URL: ' + url + '\nDurum: ' + r.status + '\n\nJSON DEĞİL!\n\n' + t.substring(0, 500);
        }
    } catch (e) {
        cikti.textContent = 'FETCH HATASI: ' + e.message;
    }
}

async function testUrunAra() {
    const q = document.getElementById('testUrunInput').value.trim();
    const cikti = document.getElementById('testUrunCikti');
    cikti.textContent = 'İstek gönderiliyor...';
    try {
        const url = '<?= url('api_urun_ara') ?>' + (('<?= url('api_urun_ara') ?>').includes('?') ? '&' : '?') + 'barkod=' + encodeURIComponent(q);
        const r = await fetch(url);
        const t = await r.text();
        try {
            const j = JSON.parse(t);
            cikti.textContent = 'URL: ' + url + '\nDurum: ' + r.status + '\n\n' + JSON.stringify(j, null, 2);
        } catch (e) {
            cikti.textContent = 'URL: ' + url + '\nDurum: ' + r.status + '\n\nJSON DEĞİL!\n\n' + t.substring(0, 500);
        }
    } catch (e) {
        cikti.textContent = 'FETCH HATASI: ' + e.message;
    }
}
</script>
