<?php
/**
 * FİYAT SORGULAMA MODU
 * Sadece barkod okuma + fiyat/stok görüntüleme
 * Satış yapmadan, hızlı sorgu için.
 * URL: /fiyat-sorgula
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$isHTTPS = !empty($_SERVER['HTTPS']) || ($_SERVER['SERVER_PORT'] ?? 80) == 443
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$isLocalhost = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true);
$kameraCalisir = $isHTTPS || $isLocalhost;

$firmaAd = getFirmaAyar('firma_ad') ?: 'Beyoğlu Otomotiv';
?><!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#17a2b8">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title>Fiyat Sorgula — <?= htmlspecialchars($firmaAd) ?></title>

    <link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="assets/vendor/fontawesome/all.min.css">
    <link rel="stylesheet" href="mobile/mobil.css?v=2">
    <style>
    .fs-topbar { background: linear-gradient(135deg, #17a2b8 0%, #138496 100%) !important; }
    .fs-topbar-title { color: white; }
    .fs-urun-kart {
        background: white;
        border-radius: 16px;
        padding: 20px;
        margin: 16px;
        box-shadow: 0 4px 15px rgba(0,0,0,0.08);
        animation: fsSlide 0.3s;
    }
    @keyframes fsSlide { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
    .fs-urun-ad {
        font-size: 20px;
        font-weight: 700;
        color: #212529;
        margin-bottom: 4px;
    }
    .fs-urun-kod {
        font-family: monospace;
        color: #6c757d;
        font-size: 13px;
        margin-bottom: 16px;
    }
    .fs-fiyat-kutu {
        background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
        color: white;
        border-radius: 12px;
        padding: 20px;
        text-align: center;
        margin-bottom: 12px;
    }
    .fs-fiyat-label {
        font-size: 12px;
        opacity: 0.85;
        letter-spacing: 2px;
    }
    .fs-fiyat-tutar {
        font-size: 40px;
        font-weight: 800;
        margin: 4px 0;
        letter-spacing: -1px;
    }
    .fs-stok-row {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 10px;
    }
    .fs-stok-item {
        background: #f8f9fa;
        padding: 14px;
        border-radius: 10px;
        text-align: center;
    }
    .fs-stok-label {
        font-size: 11px;
        color: #6c757d;
        letter-spacing: 1px;
        margin-bottom: 4px;
    }
    .fs-stok-value {
        font-size: 22px;
        font-weight: 700;
        color: #212529;
    }
    .fs-stok-value.uyari { color: #dc3545; }
    .fs-stok-value.iyi { color: #28a745; }
    .fs-alt-buton {
        margin: 16px;
    }
    .fs-son-okumalar {
        margin: 16px;
        max-height: 200px;
        overflow-y: auto;
    }
    .fs-son-okuma-item {
        background: white;
        padding: 8px 12px;
        border-radius: 8px;
        margin-bottom: 6px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 13px;
        border-left: 3px solid #17a2b8;
    }
    .fs-arama-sonuc {
        margin: 0 16px 16px;
        background: white;
        border-radius: 12px;
        box-shadow: 0 4px 15px rgba(0,0,0,0.08);
        overflow: hidden;
        max-height: 320px;
        overflow-y: auto;
    }
    .fs-arama-item {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        padding: 12px 14px;
        border-bottom: 1px solid #f1f1f1;
        cursor: pointer;
    }
    .fs-arama-item:last-child { border-bottom: none; }
    .fs-arama-item:active, .fs-arama-item:hover { background: #f8f9fa; }
    .fs-arama-item-ad { font-weight: 600; color: #212529; font-size: 14px; }
    .fs-arama-item-kod { color: #6c757d; font-size: 12px; font-family: monospace; }
    .fs-arama-item-fiyat { font-weight: 700; color: #17a2b8; font-size: 15px; white-space: nowrap; }
    .fs-arama-bos { padding: 16px; text-align: center; color: #6c757d; font-size: 13px; }
    </style>
</head>
<body>

<div class="mpos-topbar fs-topbar">
    <div class="mpos-topbar-left">
        <a href="<?= url('dashboard') ?>" class="mpos-topbar-btn" title="Çık">
            <i class="fas fa-times"></i>
        </a>
    </div>
    <div class="mpos-topbar-title fs-topbar-title">
        <i class="fas fa-search-dollar"></i> Fiyat Sorgula
    </div>
    <div class="mpos-topbar-right">
        <a href="<?= url('mobil_pos') ?>" class="mpos-topbar-btn" title="Satış Moduna Geç">
            <i class="fas fa-cash-register"></i>
        </a>
    </div>
</div>

<div class="mpos-ekran mpos-ekran-aktif">
    <div class="mpos-baslik">
        <span class="mpos-adim" style="background:#d1ecf1; color:#0c5460;">Sadece Sorgu</span>
        <h2>Barkod Okut</h2>
        <p class="text-muted small mb-0">Satış YAPILMAZ - sadece fiyat ve stok gösterilir</p>
    </div>

    <!-- KAMERA ALANI -->
    <div class="mpos-kamera-alani" id="kameraAlani">
        <?php if (!$kameraCalisir): ?>
            <div class="mpos-kamera-uyari">
                <i class="fas fa-lock"></i>
                <p><strong>Kamera Kilitli</strong></p>
                <p style="font-size:12px; opacity:0.8;">HTTPS gerekli.</p>
            </div>
        <?php else: ?>
            <video id="kameraVideo" playsinline muted autoplay></video>
            <div class="mpos-kamera-cerceve">
                <div class="mpos-kamera-cizgi"></div>
            </div>
            <div class="mpos-kamera-durum" id="kameraDurum">
                <i class="fas fa-circle-notch fa-spin"></i> Kamera açılıyor...
            </div>
            <button class="mpos-kamera-flas" id="flasBtn" onclick="flasToggle()" style="display:none;">
                <i class="fas fa-bolt"></i>
            </button>
            <button class="mpos-kamera-baslat" id="kameraBaslatBtn" onclick="kameraBaslat()" style="display:none;">
                <i class="fas fa-camera"></i> Kamerayı Başlat
            </button>
        <?php endif; ?>
    </div>

    <!-- MANUEL GIRİŞ -->
    <div class="mpos-manuel-giris">
        <input type="text" id="manuelBarkod" class="form-control form-control-lg"
               placeholder="Ürün adı, barkod veya stok kodu yazın..."
               autocomplete="off" inputmode="text">
        <button class="btn btn-info btn-lg" onclick="manuelSorgu()">
            <i class="fas fa-search"></i>
        </button>
    </div>

    <!-- İSİMLE CANLI ARAMA SONUÇLARI -->
    <div id="adAramaSonuc" class="fs-arama-sonuc" style="display:none;"></div>

    <!-- BULUNAN ÜRÜN -->
    <div id="urunKart" style="display:none;"></div>

    <!-- SON OKUMALAR (TARIH) -->
    <div id="sonOkumalar" class="fs-son-okumalar" style="display:none;">
        <div class="text-muted small mb-2"><i class="fas fa-history"></i> Son sorgulananlar</div>
        <div id="sonOkumalarListe"></div>
    </div>

    <!-- BOŞ DURUM -->
    <div id="bosDurum" class="mpos-bos">
        <i class="fas fa-search-dollar" style="color:#17a2b8;"></i>
        <p>Bir ürün barkodunu kameraya tut<br>veya elle ürün adı / kod yaz</p>
    </div>
</div>

<!-- TOAST -->
<div id="mposToast" class="mpos-toast"></div>

<script>
    window.MPOS_ZXingReady = new Promise(function(resolve, reject) {
        function checkReady() { return typeof ZXingBrowser !== 'undefined'; }
        function loadCDN() {
            var cdn = document.createElement('script');
            cdn.src = 'https://cdn.jsdelivr.net/npm/@zxing/browser@0.1.5/umd/index.min.js';
            cdn.onload = function() { setTimeout(function() { checkReady() ? resolve(true) : reject(new Error('ZXing yüklenmedi')); }, 50); };
            cdn.onerror = function() { reject(new Error('ZXing CDN yüklenmedi')); };
            document.head.appendChild(cdn);
        }
        var s = document.createElement('script');
        s.src = 'assets/vendor/zxing/zxing.min.js';
        s.onload = function() { setTimeout(function() { checkReady() ? resolve(true) : loadCDN(); }, 50); };
        s.onerror = loadCDN;
        document.head.appendChild(s);
    });
</script>

<script>
const FS = {
    apiUrl: '<?= url('api_urun_ara') ?>',
    kameraAktif: false,
    zxingReader: null,
    videoStream: null,
    sonBarkod: '',
    sonBarkodZaman: 0,
    sonOkumalar: []
};

function paraFormat(n) {
    return (parseFloat(n) || 0).toLocaleString('tr-TR', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}
function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function kameraBaslat() {
    if (FS.kameraAktif) return;
    const durumEl = document.getElementById('kameraDurum');
    if (durumEl) durumEl.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Kütüphane yükleniyor...';

    window.MPOS_ZXingReady.then(() => {
        if (typeof ZXingBrowser === 'undefined') throw new Error('ZXing tanımlı değil');
        if (durumEl) durumEl.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Kamera açılıyor...';
        const reader = new ZXingBrowser.BrowserMultiFormatReader();
        FS.zxingReader = reader;
        const constraints = { video: { facingMode: {ideal: 'environment'}, width:{ideal:1280}, height:{ideal:720} } };
        return reader.decodeFromConstraints(constraints, 'kameraVideo', (result, err) => {
            if (result) barkodOkundu(result.getText());
        }).then(controls => {
            FS.videoStream = controls;
            FS.kameraAktif = true;
            if (durumEl) durumEl.innerHTML = '<i class="fas fa-camera"></i> Hedefe tut';
            document.getElementById('flasBtn').style.display = 'flex';
        });
    }).catch(err => {
        console.error('[FS] Kamera hatası:', err);
        if (durumEl) durumEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> Hata: ' + err.message;
        document.getElementById('kameraBaslatBtn').style.display = 'block';
    });
}

function flasToggle() {
    try {
        const video = document.getElementById('kameraVideo');
        const track = video.srcObject && video.srcObject.getVideoTracks()[0];
        if (!track || !track.getCapabilities().torch) return;
        const settings = track.getSettings();
        track.applyConstraints({advanced: [{torch: !settings.torch}]});
    } catch (e) {}
}

function barkodOkundu(barkod) {
    barkod = String(barkod)
        .replace(/[\u0000-\u001F\u007F-\u009F\u200B-\u200F\u2028-\u202F\uFEFF]/g, '')
        .trim();
    if (!barkod) return;

    const simdi = Date.now();
    if (barkod === FS.sonBarkod && (simdi - FS.sonBarkodZaman) < 2500) return;
    FS.sonBarkod = barkod;
    FS.sonBarkodZaman = simdi;

    bip();
    urunSorgula(barkod);
}

function manuelSorgu() {
    const inp = document.getElementById('manuelBarkod');
    const barkod = inp.value.trim();
    if (!barkod) return;
    adAramaGizle();
    urunSorgula(barkod);
    inp.value = '';
}

document.getElementById('manuelBarkod').addEventListener('keypress', e => {
    if (e.key === 'Enter') { e.preventDefault(); manuelSorgu(); }
});

// ============================================================
// İSİMLE CANLI ARAMA (ürün adı bilinmeyen/barkodu okunamayan durumlar için)
// ============================================================
let adAramaTimer = null;
let adAramaSayaci = 0;

document.getElementById('manuelBarkod').addEventListener('input', e => {
    const deger = e.target.value.trim();
    clearTimeout(adAramaTimer);
    if (deger.length < 2) { adAramaGizle(); return; }
    adAramaTimer = setTimeout(() => adAramaYap(deger), 250);
});

function adAramaYap(terim) {
    const istekNo = ++adAramaSayaci;
    const sep = FS.apiUrl.includes('?') ? '&' : '?';
    fetch(FS.apiUrl + sep + 'ad=' + encodeURIComponent(terim))
        .then(r => r.json())
        .then(data => {
            if (istekNo !== adAramaSayaci) return; // eski istek — yoksay
            adAramaGoster(data.ok ? (data.liste || []) : []);
        })
        .catch(() => { if (istekNo === adAramaSayaci) adAramaGizle(); });
}

function adAramaGoster(liste) {
    const kutu = document.getElementById('adAramaSonuc');
    if (!liste.length) {
        kutu.innerHTML = '<div class="fs-arama-bos">Eşleşen ürün yok</div>';
        kutu.style.display = 'block';
        return;
    }
    kutu.innerHTML = liste.map((u, i) => `
        <div class="fs-arama-item" onclick="adAramaSecildi(${i})">
            <div>
                <div class="fs-arama-item-ad">${escapeHtml(u.ad || '')}</div>
                <div class="fs-arama-item-kod">${escapeHtml(u.kod || '')}${u.barkod ? ' · ' + escapeHtml(u.barkod) : ''} · Stok: ${u.miktar}</div>
            </div>
            <div class="fs-arama-item-fiyat">${paraFormat(u.satis_fiyat)} ₺</div>
        </div>
    `).join('');
    kutu.style.display = 'block';
    FS.adAramaListe = liste;
}

function adAramaSecildi(i) {
    const u = (FS.adAramaListe || [])[i];
    if (!u) return;
    adAramaGizle();
    document.getElementById('manuelBarkod').value = '';
    bip();
    urunGoster(u);
}

function adAramaGizle() {
    adAramaSayaci++; // bekleyen fetch sonuçlarını geçersiz kıl
    document.getElementById('adAramaSonuc').style.display = 'none';
}

function urunSorgula(barkod) {
    const sep = FS.apiUrl.includes('?') ? '&' : '?';
    fetch(FS.apiUrl + sep + 'barkod=' + encodeURIComponent(barkod))
        .then(r => r.text().then(t => {
            try { return JSON.parse(t); } catch (e) { throw new Error('Yanıt hatası'); }
        }))
        .then(data => {
            if (!data.ok || !data.urun) {
                toastGoster('❌ Ürün bulunamadı: ' + barkod, 'error');
                document.getElementById('bosDurum').style.display = 'block';
                document.getElementById('urunKart').style.display = 'none';
                bip(true);
                return;
            }
            urunGoster(data.urun);
        })
        .catch(e => {
            console.error(e);
            toastGoster('Sunucuya erişilemedi', 'error');
        });
}

function urunGoster(urun) {
    const stokDurum = urun.miktar <= 0 ? 'uyari' : (urun.miktar < 5 ? 'uyari' : 'iyi');
    const stokMetin = urun.miktar <= 0 ? 'STOKTA YOK' : urun.miktar + ' ' + (urun.birim || 'Adet');

    document.getElementById('bosDurum').style.display = 'none';
    document.getElementById('urunKart').style.display = 'block';
    document.getElementById('urunKart').innerHTML = `
        <div class="fs-urun-kart">
            <div class="fs-urun-ad">${escapeHtml(urun.ad || 'İsimsiz')}</div>
            <div class="fs-urun-kod">
                <i class="fas fa-barcode"></i> ${escapeHtml(urun.kod || '')}
                ${urun.barkod && urun.barkod !== urun.kod ? '· ' + escapeHtml(urun.barkod) : ''}
            </div>
            <div class="fs-fiyat-kutu">
                <div class="fs-fiyat-label">SATIŞ FİYATI</div>
                <div class="fs-fiyat-tutar">${paraFormat(urun.satis_fiyat)} ₺</div>
                ${urun.kdv_orani > 0 ? '<small>KDV ' + urun.kdv_orani + '% dahil</small>' : ''}
            </div>
            <div class="fs-stok-row">
                <div class="fs-stok-item">
                    <div class="fs-stok-label">STOK</div>
                    <div class="fs-stok-value ${stokDurum}">${stokMetin}</div>
                </div>
                <div class="fs-stok-item">
                    <div class="fs-stok-label">ALIŞ</div>
                    <div class="fs-stok-value">${paraFormat(urun.alis_fiyat)} ₺</div>
                </div>
            </div>
        </div>
    `;

    // Son okumaya ekle
    FS.sonOkumalar.unshift({
        ad: urun.ad,
        kod: urun.kod,
        fiyat: urun.satis_fiyat,
        stok: urun.miktar,
        birim: urun.birim,
        zaman: new Date()
    });
    if (FS.sonOkumalar.length > 10) FS.sonOkumalar.pop();
    sonOkumalarGuncelle();
}

function sonOkumalarGuncelle() {
    if (FS.sonOkumalar.length <= 1) {
        document.getElementById('sonOkumalar').style.display = 'none';
        return;
    }
    document.getElementById('sonOkumalar').style.display = 'block';
    document.getElementById('sonOkumalarListe').innerHTML = FS.sonOkumalar.slice(1).map(o => `
        <div class="fs-son-okuma-item">
            <div>
                <div>${escapeHtml(o.ad || '')}</div>
                <small class="text-muted">${escapeHtml(o.kod)} · Stok: ${o.stok}</small>
            </div>
            <div><strong>${paraFormat(o.fiyat)} ₺</strong></div>
        </div>
    `).join('');
}

function bip(hata = false) {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.connect(gain); gain.connect(ctx.destination);
        osc.frequency.value = hata ? 200 : 1000;
        gain.gain.value = 0.15;
        osc.start();
        setTimeout(() => { osc.stop(); ctx.close(); }, hata ? 300 : 100);
    } catch (e) {}
    if (navigator.vibrate) navigator.vibrate(hata ? [50, 30, 50] : 40);
}

function toastGoster(msg, tip = 'info') {
    const el = document.getElementById('mposToast');
    el.textContent = msg;
    el.className = 'mpos-toast mpos-toast-' + tip + ' mpos-toast-goster';
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.remove('mpos-toast-goster'), 2500);
}

setTimeout(kameraBaslat, 300);
</script>
</body>
</html>
