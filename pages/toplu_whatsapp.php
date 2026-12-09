<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();
$fAd = getFirmaAyar('firma_ad');
$fTel = getFirmaAyar('firma_tel');

// Filtre tipi
$tip = clean($_GET['tip'] ?? 'vadesi_gecmis'); // vadesi_gecmis | borclu | limit_asan | tumu

// Mesaj şablonu (varsayılan ya da kullanıcı tanımlı)
$varsayilanSablon = "Sayın {ad},\n\n{firma} olarak size hatırlatmak isteriz:\n\n📊 Güncel Bakiyeniz: {bakiye} ₺\n{vade_uyari}\n\nÖdeme veya bilgi için bizimle iletişime geçebilirsiniz.\n📞 {firma_tel}\n\nİyi günler dileriz.";
$sablon = $_POST['sablon'] ?? $varsayilanSablon;

// Cari listesi sorgusu
$bugun = date('Y-m-d');
$cariler = [];

if ($tip === 'vadesi_gecmis') {
    $sql = "
        SELECT DISTINCT c.id, c.kod, c.ad, c.telefon, c.bakiye, c.email,
            LEAST(
                (SELECT COALESCE(SUM(genel_toplam), 0) FROM `satis_fisleri` WHERE cari_id=c.id AND durum='aktif' AND odeme_tipi='acik_hesap' AND vade_tarihi IS NOT NULL AND vade_tarihi < ?) +
                (SELECT COALESCE(SUM(genel_toplam), 0) FROM `faturalar` WHERE cari_id=c.id AND durum='aktif' AND vade_tarihi IS NOT NULL AND vade_tarihi < ? AND fatura_tipi='satis'),
                c.bakiye
            ) AS vade_borc
        FROM `cariler` c
        WHERE c.is_active = 1
          AND c.telefon IS NOT NULL AND c.telefon != ''
          AND c.bakiye > 0
        HAVING vade_borc > 0
        ORDER BY vade_borc DESC
    ";
    $st = $db->prepare($sql);
    $st->execute([$bugun, $bugun]);
    $cariler = $st->fetchAll();
} elseif ($tip === 'borclu') {
    $cariler = $db->query("
        SELECT id, kod, ad, telefon, bakiye, email, 0 AS vade_borc
        FROM `cariler`
        WHERE is_active = 1
          AND telefon IS NOT NULL AND telefon != ''
          AND bakiye > 0
        ORDER BY bakiye DESC
    ")->fetchAll();
} elseif ($tip === 'limit_asan') {
    $cariler = $db->query("
        SELECT id, kod, ad, telefon, bakiye, email, 0 AS vade_borc, borc_limiti, (bakiye - borc_limiti) AS asim
        FROM `cariler`
        WHERE is_active = 1
          AND telefon IS NOT NULL AND telefon != ''
          AND borc_limiti > 0
          AND bakiye > borc_limiti
        ORDER BY (bakiye - borc_limiti) DESC
    ")->fetchAll();
} else { // tumu
    $cariler = $db->query("
        SELECT id, kod, ad, telefon, bakiye, email, 0 AS vade_borc
        FROM `cariler`
        WHERE is_active = 1 AND telefon IS NOT NULL AND telefon != ''
        ORDER BY ad
        LIMIT 100
    ")->fetchAll();
}

// Telefon → WhatsApp formatına dönüştür (sadece rakam, başında 90)
function whatsappFormat($tel) {
    $clean = preg_replace('/\D/', '', $tel);
    if (substr($clean, 0, 1) === '0') $clean = substr($clean, 1);
    if (substr($clean, 0, 2) !== '90' && strlen($clean) === 10) $clean = '90' . $clean;
    return $clean;
}

// Şablonu cari için doldur
function sablonDoldur($sablon, $cari, $fAd, $fTel) {
    $vadeUyari = '';
    if (!empty($cari['vade_borc']) && $cari['vade_borc'] > 0) {
        $vadeUyari = "\n⚠️ Vadesi Geçmiş Borç: " . number_format((float)$cari['vade_borc'], 2, ',', '.') . " ₺";
    }
    return strtr($sablon, [
        '{ad}'         => $cari['ad'],
        '{kod}'        => $cari['kod'],
        '{firma}'      => $fAd,
        '{firma_tel}'  => $fTel ?? '',
        '{bakiye}'     => number_format(abs((float)$cari['bakiye']), 2, ',', '.'),
        '{vade_uyari}' => $vadeUyari,
    ]);
}
?>

<h2 class="mb-3"><i class="fab fa-whatsapp text-success"></i> Toplu WhatsApp Bildirim</h2>

<div class="alert alert-info">
    <i class="fas fa-info-circle"></i>
    <strong>Nasıl çalışır?</strong> Aşağıdaki listeden hangi cariye WhatsApp mesajı göndermek istiyorsanız <strong>"WhatsApp Aç"</strong> butonuna tıklayın.
    Mesaj otomatik hazır gelir, sadece WhatsApp'ta <strong>"Gönder"</strong>e basmanız yeterli.
    Ücretsiz çalışır — WhatsApp Business API gerektirmez.
</div>

<!-- Filtre ve Şablon -->
<div class="row mb-3">
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header bg-light"><h6 class="mb-0"><i class="fas fa-filter"></i> Cari Filtresi</h6></div>
            <div class="card-body">
                <form method="GET">
                    <input type="hidden" name="page" value="toplu_whatsapp">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Hangi carilere?</label>
                        <select name="tip" class="form-select" onchange="this.form.submit()">
                            <option value="vadesi_gecmis" <?= $tip === 'vadesi_gecmis' ? 'selected' : '' ?>>🔴 Vadesi Geçmiş Borcu Olanlar</option>
                            <option value="borclu" <?= $tip === 'borclu' ? 'selected' : '' ?>>💰 Borçlu Cariler</option>
                            <option value="limit_asan" <?= $tip === 'limit_asan' ? 'selected' : '' ?>>⚠️ Borç Limiti Aşanlar</option>
                            <option value="tumu" <?= $tip === 'tumu' ? 'selected' : '' ?>>👥 Tüm Cariler (max 100)</option>
                        </select>
                    </div>
                    <p class="mb-0"><strong><?= count($cariler) ?></strong> cari bulundu</p>
                </form>
            </div>
        </div>
    </div>
    <div class="col-md-8">
        <div class="card h-100">
            <div class="card-header bg-light d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="fas fa-comment-dots"></i> Mesaj Şablonu</h6>
                <small class="text-muted">Değişkenler: <code>{ad}</code> <code>{kod}</code> <code>{firma}</code> <code>{firma_tel}</code> <code>{bakiye}</code> <code>{vade_uyari}</code></small>
            </div>
            <div class="card-body">
                <form method="POST" id="sablonForm">
                    <input type="hidden" name="tip" value="<?= htmlspecialchars($tip) ?>">
                    <textarea name="sablon" class="form-control font-monospace" rows="6" style="font-size:13px;"><?= htmlspecialchars($sablon) ?></textarea>
                    <small class="text-muted">Şablonu değiştirdikten sonra aşağıdaki butonlar otomatik güncellenir.</small>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Cari Listesi -->
<div class="card">
    <div class="card-header bg-success text-white"><h6 class="mb-0"><i class="fab fa-whatsapp"></i> Bildirim Gönderilecek Cariler</h6></div>
    <div class="card-body p-0">
        <?php if (empty($cariler)): ?>
            <div class="alert alert-warning m-3"><i class="fas fa-info-circle"></i> Bu filtreye uygun cari bulunamadı. (Telefon numarası girilmiş olması gerekir.)</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Cari</th>
                        <th>Telefon</th>
                        <th class="text-end">Bakiye</th>
                        <?php if ($tip === 'vadesi_gecmis'): ?><th class="text-end">Vadesi Geçmiş</th><?php endif; ?>
                        <?php if ($tip === 'limit_asan'): ?><th class="text-end">Aşım</th><?php endif; ?>
                        <th>Önizleme</th>
                        <th class="text-center">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($cariler as $i => $c): ?>
                    <?php
                    $mesaj = sablonDoldur($sablon, $c, $fAd, $fTel);
                    $waNum = whatsappFormat($c['telefon']);
                    $waUrl = 'https://wa.me/' . $waNum . '?text=' . urlencode($mesaj);
                    ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td>
                            <strong><?= htmlspecialchars($c['ad']) ?></strong>
                            <small class="d-block text-muted"><?= htmlspecialchars($c['kod']) ?></small>
                        </td>
                        <td>
                            <a href="tel:<?= htmlspecialchars($c['telefon']) ?>" class="text-decoration-none">
                                <i class="fas fa-phone"></i> <?= htmlspecialchars($c['telefon']) ?>
                            </a>
                        </td>
                        <td class="text-end <?= $c['bakiye'] > 0 ? 'text-danger fw-bold' : 'text-success' ?>">
                            <?= formatMoney(abs($c['bakiye'])) ?> ₺
                        </td>
                        <?php if ($tip === 'vadesi_gecmis'): ?>
                        <td class="text-end text-danger fw-bold"><?= formatMoney($c['vade_borc']) ?> ₺</td>
                        <?php endif; ?>
                        <?php if ($tip === 'limit_asan'): ?>
                        <td class="text-end text-danger fw-bold">+<?= formatMoney($c['asim']) ?> ₺</td>
                        <?php endif; ?>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                    data-bs-toggle="popover" data-bs-trigger="hover focus"
                                    data-bs-title="Mesaj Önizleme" data-bs-html="true"
                                    data-bs-content="<pre style='white-space:pre-wrap;font-size:11px;margin:0;'><?= htmlspecialchars($mesaj, ENT_QUOTES) ?></pre>">
                                <i class="fas fa-eye"></i> Gör
                            </button>
                        </td>
                        <td class="text-center">
                            <a href="<?= $waUrl ?>" target="_blank" class="btn btn-sm" style="background:#25D366;color:white;">
                                <i class="fab fa-whatsapp"></i> WhatsApp Aç
                            </a>
                            <a href="<?= url('cari_karti', ['id' => $c['id']]) ?>" class="btn btn-sm btn-info" title="Cari Kartı">
                                <i class="fas fa-id-card"></i>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Popover'ları aktive et
    var popoverList = [].slice.call(document.querySelectorAll('[data-bs-toggle="popover"]'));
    popoverList.map(function (el) { return new bootstrap.Popover(el); });

    // Şablon değiştiğinde sayfayı yeniden submit et (POST ile)
    var ta = document.querySelector('textarea[name="sablon"]');
    if (ta) {
        var timer;
        ta.addEventListener('input', function() {
            clearTimeout(timer);
            timer = setTimeout(function() {
                document.getElementById('sablonForm').submit();
            }, 1500); // 1.5 sn yazma duraklarsa yenile
        });
    }
});
</script>
