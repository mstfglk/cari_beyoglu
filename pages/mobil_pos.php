<?php
/**
 * ============================================================
 * BEYOĞLU MOBİL POS — Ana Sayfa
 * ============================================================
 * Mağara Adamı Protokolü: Saf PHP + ZXing (yerel), sıfır bağımlılık.
 * URL: /mobil-pos veya index.php?page=mobil_pos
 *
 * Bu sayfa mobile-first tasarımlı, kamera barkod okuma destekli
 * hızlı satış terminalidir. Tam ekran modunda çalışır.
 * ============================================================
 */
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

// HTTPS kontrolü (kamera erişimi için zorunlu)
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
    <meta name="theme-color" content="#0d6efd">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Beyoğlu POS">
    <title>Mobil POS — <?= htmlspecialchars($firmaAd) ?></title>

    <link rel="manifest" href="mobile/manifest.json">
    <link rel="apple-touch-icon" href="mobile/icon-192.png">

    <link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="assets/vendor/fontawesome/all.min.css">
    <link rel="stylesheet" href="mobile/mobil.css?v=1">
</head>
<body>

<!-- ============ ÜST BAR ============ -->
<div class="mpos-topbar">
    <div class="mpos-topbar-left">
        <a href="<?= url('dashboard') ?>" class="mpos-topbar-btn" title="Çık">
            <i class="fas fa-times"></i>
        </a>
    </div>
    <div class="mpos-topbar-title">
        <i class="fas fa-mobile-alt"></i> Mobil POS
    </div>
    <div class="mpos-topbar-right">
        <span class="mpos-user-badge"><?= strtoupper(mb_substr($_SESSION['full_name'] ?? 'U', 0, 1)) ?></span>
    </div>
</div>

<!-- ============ EKRAN 1: CARİ SEÇ ============ -->
<div id="ekranCari" class="mpos-ekran mpos-ekran-aktif">
    <div class="mpos-baslik">
        <span class="mpos-adim">Adım 1/3</span>
        <h2>Cari Seç</h2>
    </div>

    <div class="mpos-arama-kutu">
        <i class="fas fa-search mpos-arama-ikon"></i>
        <input type="text" id="cariAramaInput" class="mpos-arama-input"
               placeholder="Kod, ad, telefon (3 harf yaz)..."
               autocomplete="off" inputmode="search">
        <button id="cariAramaTemizle" class="mpos-arama-temizle" style="display:none;">
            <i class="fas fa-times"></i>
        </button>
    </div>

    <!-- Peşin/kayıtsız satış butonu -->
    <button class="mpos-pesin-btn" onclick="pesinSatisSec()">
        <i class="fas fa-user-plus"></i>
        <div>
            <div class="mpos-pesin-baslik">Peşin / Kayıtsız Satış</div>
            <div class="mpos-pesin-alt">Cari kayıt olmadan hızlı satış</div>
        </div>
    </button>

    <!-- Arama sonuçları -->
    <div id="cariSonucListe" class="mpos-liste"></div>

    <div id="cariBosDurum" class="mpos-bos">
        <i class="fas fa-user-friends"></i>
        <p>Cari aramaya başla veya <br>peşin satış seç</p>
    </div>
</div>

<!-- ============ EKRAN 2: ÜRÜN OKUT ============ -->
<div id="ekranOkut" class="mpos-ekran">
    <div class="mpos-baslik">
        <span class="mpos-adim">Adım 2/3</span>
        <h2 id="seciliCariAd">—</h2>
        <button class="mpos-cari-degistir" onclick="ekranGoster('Cari')">
            <i class="fas fa-exchange-alt"></i> Değiştir
        </button>
    </div>

    <!-- KAMERA ALANI -->
    <div class="mpos-kamera-alani" id="kameraAlani">
        <?php if (!$kameraCalisir): ?>
            <div class="mpos-kamera-uyari">
                <i class="fas fa-lock"></i>
                <p><strong>Kamera Kilitli</strong></p>
                <p style="font-size:12px; opacity:0.8;">HTTPS bağlantısı gerekli. Manuel giriş kullan.</p>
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

    <!-- MANUEL BARKOD GİRİŞ -->
    <div class="mpos-manuel-giris">
        <input type="text" id="manuelBarkod" class="form-control form-control-lg"
               placeholder="Barkod / stok kodu"
               autocomplete="off" inputmode="text">
        <button class="btn btn-primary btn-lg" onclick="manuelEkle()">
            <i class="fas fa-plus"></i>
        </button>
    </div>

    <!-- SEPET -->
    <div class="mpos-sepet-baslik">
        <span>Sepet <small id="sepetSayi">(0)</small></span>
        <span id="sepetToplam">0,00 ₺</span>
    </div>
    <div id="sepetListe" class="mpos-sepet"></div>

    <div id="sepetBosDurum" class="mpos-sepet-bos">
        <i class="fas fa-shopping-basket"></i>
        <p>Barkod okut veya elle gir</p>
    </div>

    <!-- ALT ÇUBUK: DEVAM ET -->
    <div class="mpos-alt-cubuk">
        <button class="btn btn-success btn-lg w-100" onclick="ekranGoster('Odeme')" id="devamBtn" disabled>
            <i class="fas fa-arrow-right"></i> Ödemeye Geç
            <span id="devamToplam"></span>
        </button>
    </div>
</div>

<!-- ============ EKRAN 3: ÖDEME ============ -->
<div id="ekranOdeme" class="mpos-ekran">
    <div class="mpos-baslik">
        <span class="mpos-adim">Adım 3/3</span>
        <h2>Ödeme Tipi</h2>
    </div>

    <!-- Toplam gösterge -->
    <div class="mpos-toplam-kart">
        <div class="mpos-toplam-etiket">TOPLAM</div>
        <div class="mpos-toplam-tutar" id="odemeToplam">0,00 ₺</div>
        <div class="mpos-toplam-alt">
            <span id="odemeCariAd">—</span> · <span id="odemeUrunSayi">0 ürün</span>
        </div>
    </div>

    <!-- Ödeme butonları -->
    <div class="mpos-odeme-grid">
        <button class="mpos-odeme-btn mpos-odeme-nakit" data-tip="nakit" onclick="odemeSec('nakit')">
            <i class="fas fa-money-bill-wave"></i>
            <span>Nakit</span>
        </button>
        <button class="mpos-odeme-btn mpos-odeme-kart" data-tip="kart" onclick="odemeSec('kart')">
            <i class="fas fa-credit-card"></i>
            <span>POS / Kart</span>
        </button>
        <button class="mpos-odeme-btn mpos-odeme-havale" data-tip="havale" onclick="odemeSec('havale')">
            <i class="fas fa-university"></i>
            <span>Havale / EFT</span>
        </button>
        <button class="mpos-odeme-btn mpos-odeme-acik" data-tip="acik_hesap" onclick="odemeSec('acik_hesap')" id="odemeAcikBtn">
            <i class="fas fa-book"></i>
            <span>Açık Hesap</span>
        </button>
    </div>

    <button class="btn btn-outline-secondary btn-lg w-100 mt-3" onclick="ekranGoster('Okut')">
        <i class="fas fa-arrow-left"></i> Geri Dön
    </button>
</div>

<!-- ============ EKRAN 4: BAŞARI ============ -->
<div id="ekranBasarili" class="mpos-ekran mpos-ekran-basarili">
    <div class="mpos-basari-icon">
        <i class="fas fa-check-circle"></i>
    </div>
    <h2>Satış Tamamlandı!</h2>
    <div class="mpos-basari-detay">
        <div>Fiş No: <strong id="basariFisNo">—</strong></div>
        <div class="mpos-basari-tutar" id="basariTutar">0,00 ₺</div>
        <div id="basariCariAd">—</div>
    </div>

    <div class="d-grid gap-2 mt-4">
        <a id="basariFisLink" href="#" target="_blank" class="btn btn-primary btn-lg">
            <i class="fas fa-file-alt"></i> Fişi Görüntüle
        </a>
        <a id="basariYazdirLink" href="#" target="_blank" class="btn btn-outline-primary btn-lg">
            <i class="fas fa-print"></i> 80mm Yazdır
        </a>
        <button class="btn btn-success btn-lg" onclick="yeniSatis()">
            <i class="fas fa-plus-circle"></i> Yeni Satış
        </button>
    </div>
</div>

<!-- ============ YÜKLENIYOR OVERLAY ============ -->
<div id="yukleniyorOverlay" class="mpos-yukleniyor" style="display:none;">
    <div class="mpos-yukleniyor-icerik">
        <i class="fas fa-circle-notch fa-spin"></i>
        <div id="yukleniyorMetin">İşleniyor...</div>
    </div>
</div>

<!-- ============ TOAST BILDIRIM ============ -->
<div id="mposToast" class="mpos-toast"></div>

<!-- ZXing barkod okuma kütüphanesi (önce yerel, yoksa CDN fallback) -->
<script>
    // ZXing yüklenme durumu
    window.MPOS_ZXingReady = new Promise(function(resolve, reject) {
        function checkReady() {
            if (typeof ZXingBrowser !== 'undefined') { resolve(true); return true; }
            return false;
        }
        function loadCDN() {
            console.warn('[MPOS] ZXing yerel yok/başarısız, CDN\'den yükleniyor...');
            var cdn = document.createElement('script');
            cdn.src = 'https://cdn.jsdelivr.net/npm/@zxing/browser@0.1.5/umd/index.min.js';
            cdn.onload = function() {
                setTimeout(function() {
                    if (checkReady()) console.log('[MPOS] ZXing CDN yüklendi');
                    else reject(new Error('ZXing CDN yüklendi ama global tanımlı değil'));
                }, 50);
            };
            cdn.onerror = function() { reject(new Error('ZXing CDN\'den de yüklenemedi')); };
            document.head.appendChild(cdn);
        }
        var s = document.createElement('script');
        s.src = 'assets/vendor/zxing/zxing.min.js';
        s.onload = function() {
            setTimeout(function() {
                if (checkReady()) console.log('[MPOS] ZXing yerel yüklendi');
                else loadCDN();
            }, 50);
        };
        s.onerror = loadCDN;
        document.head.appendChild(s);
    });
</script>
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>

<script>
// ============================================================
// GLOBAL STATE
// ============================================================
const MPOS = {
    seciliCari: null,        // {id, kod, ad} | null (peşin ise null)
    sepet: [],               // [{stok_id, kod, ad, barkod, miktar, birim_fiyat, kdv_orani}]
    kameraAktif: false,
    zxingReader: null,
    videoStream: null,
    sonBarkodZaman: 0,
    sonBarkod: '',
    csrf: '<?= csrfField() ?>'.match(/value="([^"]+)"/)[1],
    userId: <?= (int)($_SESSION['user_id'] ?? 0) ?>,
    // API URLs — PHP tarafında üret, JS'te split/replace hilesine gerek yok
    apiCariAra:  '<?= url('api_cari_ara') ?>',
    apiUrunAra:  '<?= url('api_urun_ara') ?>',
    apiSatisKaydet: '<?= url('api_satis_kaydet') ?>',
    urlFisGoruntule: '<?= url('satis_fis_goruntule') ?>'
};

// ============================================================
// EKRAN YÖNETİMİ
// ============================================================
function ekranGoster(ad) {
    document.querySelectorAll('.mpos-ekran').forEach(e => e.classList.remove('mpos-ekran-aktif'));
    document.getElementById('ekran' + ad).classList.add('mpos-ekran-aktif');

    if (ad === 'Cari') {
        // Cari ekranına dönerken kamerayı durdur
        kameraDurdur();
        setTimeout(() => document.getElementById('cariAramaInput').focus(), 300);
    } else if (ad === 'Okut') {
        // Ürün okut ekranına gelince kamera başlat
        setTimeout(kameraBaslat, 200);
        sepetGuncelle();
    } else if (ad === 'Odeme') {
        kameraDurdur();
        odemeEkranGuncelle();
    }
}

// ============================================================
// CARİ ARAMA (AJAX debounce'lu)
// ============================================================
let cariAramaTimer = null;
document.getElementById('cariAramaInput').addEventListener('input', function(e) {
    const q = e.target.value.trim();
    const temizle = document.getElementById('cariAramaTemizle');
    temizle.style.display = q ? 'block' : 'none';

    clearTimeout(cariAramaTimer);
    if (q.length < 2) {
        document.getElementById('cariSonucListe').innerHTML = '';
        document.getElementById('cariBosDurum').style.display = 'block';
        return;
    }
    cariAramaTimer = setTimeout(() => cariAra(q), 250);
});

document.getElementById('cariAramaTemizle').addEventListener('click', () => {
    const inp = document.getElementById('cariAramaInput');
    inp.value = '';
    inp.focus();
    document.getElementById('cariSonucListe').innerHTML = '';
    document.getElementById('cariBosDurum').style.display = 'block';
    document.getElementById('cariAramaTemizle').style.display = 'none';
});

function cariAra(q) {
    // URL'de zaten query string var mı kontrol et (pretty URL desteği için)
    const sep = MPOS.apiCariAra.includes('?') ? '&' : '?';
    const fullUrl = MPOS.apiCariAra + sep + 'q=' + encodeURIComponent(q);
    console.log('[MPOS] Cari arama URL:', fullUrl);
    fetch(fullUrl)
        .then(r => {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.text().then(t => {
                console.log('[MPOS] Cari arama ham yanıt:', t.substring(0, 200));
                try { return JSON.parse(t); }
                catch (e) { throw new Error('JSON hatası: ' + t.substring(0, 100)); }
            });
        })
        .then(data => {
            console.log('[MPOS] Cari arama sonuç:', data);
            const liste = document.getElementById('cariSonucListe');
            document.getElementById('cariBosDurum').style.display = 'none';
            if (!data.ok || !data.cariler || data.cariler.length === 0) {
                let sebep = 'Sonuç bulunamadı';
                if (data.debug && data.debug.bulunan_sayi === 0) {
                    sebep = `"${q}" için sonuç yok`;
                }
                liste.innerHTML = `<div class="mpos-bos-liste"><i class="fas fa-search"></i> ${sebep}</div>`;
                return;
            }
            liste.innerHTML = data.cariler.map(c => `
                <div class="mpos-cari-satir" onclick="cariSec(${c.id}, '${escapeAttr(c.kod)}', '${escapeAttr(c.ad)}')">
                    <div class="mpos-cari-avatar">${(c.ad || 'C')[0].toUpperCase()}</div>
                    <div class="mpos-cari-icerik">
                        <div class="mpos-cari-ad">${escapeHtml(c.ad || 'İsimsiz')}</div>
                        <div class="mpos-cari-alt">
                            <span>${escapeHtml(c.kod || '')}</span>
                            ${c.telefon ? `<span>· ${escapeHtml(c.telefon)}</span>` : ''}
                        </div>
                    </div>
                    <div class="mpos-cari-bakiye ${c.bakiye > 0 ? 'text-danger' : (c.bakiye < 0 ? 'text-success' : 'text-muted')}">
                        ${paraFormat(c.bakiye)} ₺
                    </div>
                </div>
            `).join('');
        })
        .catch(e => {
            console.error('[MPOS] Cari arama hatası:', e);
            document.getElementById('cariBosDurum').style.display = 'none';
            // Kullanıcı dostu mesaj — HTML/JSON hatası gibi teknik jargonu göstermeden
            let dostuMesaj = 'Sonuç bulunamadı';
            if (e.message && e.message.includes('JSON')) {
                dostuMesaj = 'Sunucuya erişilemedi — internet bağlantısını kontrol et';
            } else if (e.message && e.message.includes('HTTP')) {
                dostuMesaj = 'Sunucu geçici olarak yanıt vermiyor';
            }
            document.getElementById('cariSonucListe').innerHTML =
                `<div class="mpos-bos-liste"><i class="fas fa-search"></i> ${escapeHtml(dostuMesaj)}</div>`;
        });
}

function cariSec(id, kod, ad) {
    MPOS.seciliCari = { id, kod, ad };
    document.getElementById('seciliCariAd').textContent = ad;
    // Açık hesap butonu aktif
    document.getElementById('odemeAcikBtn').disabled = false;
    ekranGoster('Okut');
    toastGoster('Cari seçildi: ' + ad, 'success');
}

function pesinSatisSec() {
    MPOS.seciliCari = null;
    document.getElementById('seciliCariAd').textContent = '🛒 Peşin Satış';
    // Açık hesap butonu KAPALI (peşinde açık hesap olmaz)
    document.getElementById('odemeAcikBtn').disabled = true;
    ekranGoster('Okut');
    toastGoster('Peşin satış modu', 'info');
}

// ============================================================
// KAMERA + BARKOD OKUMA (ZXing)
// ============================================================
function kameraBaslat() {
    if (MPOS.kameraAktif) return;

    const durumEl = document.getElementById('kameraDurum');
    if (durumEl) durumEl.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Kütüphane yükleniyor...';

    // ZXing hazır olana kadar bekle
    (window.MPOS_ZXingReady || Promise.reject(new Error('ZXing Promise yok')))
        .then(function() {
            if (typeof ZXingBrowser === 'undefined') {
                throw new Error('ZXingBrowser global tanımlı değil');
            }
            if (durumEl) durumEl.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Kamera açılıyor...';
            return kameraBaslatInternal();
        })
        .catch(function(err) {
            console.error('[MPOS] Kamera başlatma hatası:', err);
            durumGoster('Hata: ' + err.message);
            var btn = document.getElementById('kameraBaslatBtn');
            if (btn) btn.style.display = 'block';
        });
}

function kameraBaslatInternal() {
    try {
        const codeReader = new ZXingBrowser.BrowserMultiFormatReader();
        MPOS.zxingReader = codeReader;

        // Arka kamera tercih et
        const constraints = {
            video: {
                facingMode: { ideal: 'environment' },
                width:  { ideal: 1280 },
                height: { ideal: 720 }
            }
        };

        return codeReader.decodeFromConstraints(constraints, 'kameraVideo', (result, err) => {
            if (result) {
                const barkod = result.getText();
                barkodOkundu(barkod);
            }
            // err varsa görmezden gel (her karede kontrol ediyor)
        }).then(controls => {
            MPOS.videoStream = controls;
            MPOS.kameraAktif = true;
            const durumEl = document.getElementById('kameraDurum');
            if (durumEl) durumEl.innerHTML = '<i class="fas fa-camera"></i> Hedefe tut';
            document.getElementById('kameraAlani').classList.add('kamera-aktif');
            const flasBtn = document.getElementById('flasBtn');
            if (flasBtn) flasBtn.style.display = 'flex';
            const baslatBtn = document.getElementById('kameraBaslatBtn');
            if (baslatBtn) baslatBtn.style.display = 'none';
        });
    } catch (e) {
        console.error('[MPOS] Kamera try/catch:', e);
        throw e;
    }
}

function kameraDurdur() {
    if (MPOS.videoStream) {
        try { MPOS.videoStream.stop(); } catch (e) {}
        MPOS.videoStream = null;
    }
    if (MPOS.zxingReader) {
        try { MPOS.zxingReader.reset(); } catch (e) {}
        MPOS.zxingReader = null;
    }
    MPOS.kameraAktif = false;
    document.getElementById('kameraAlani').classList.remove('kamera-aktif');
    const flasBtn = document.getElementById('flasBtn');
    if (flasBtn) flasBtn.style.display = 'none';
}

function flasToggle() {
    try {
        const video = document.getElementById('kameraVideo');
        const track = video.srcObject && video.srcObject.getVideoTracks()[0];
        if (!track) return;
        const caps = track.getCapabilities ? track.getCapabilities() : {};
        if (!caps.torch) {
            toastGoster('Bu kamerada flaş yok', 'info');
            return;
        }
        const settings = track.getSettings();
        track.applyConstraints({ advanced: [{ torch: !settings.torch }] });
    } catch (e) {
        toastGoster('Flaş kullanılamıyor', 'error');
    }
}

function durumGoster(msg) {
    const durumEl = document.getElementById('kameraDurum');
    if (durumEl) durumEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> ' + msg;
}

function barkodOkundu(barkod) {
    // Barkodu temizle - görünmez karakterler, boşluklar
    // (Bazı barkod okuyucular \n, \r, tab veya zero-width chars ekleyebilir)
    barkod = String(barkod)
        .replace(/[\u0000-\u001F\u007F-\u009F\u200B-\u200F\u2028-\u202F\uFEFF]/g, '')
        .trim();

    console.log('[MPOS] Barkod okundu:', JSON.stringify(barkod), 'uzunluk:', barkod.length);

    if (!barkod) return;

    // Debounce: aynı barkod 2 saniye içinde tekrar okunmasın
    const simdi = Date.now();
    if (barkod === MPOS.sonBarkod && (simdi - MPOS.sonBarkodZaman) < 2000) return;
    MPOS.sonBarkod = barkod;
    MPOS.sonBarkodZaman = simdi;

    bip();
    urunAraVeEkle(barkod);
}

function manuelEkle() {
    const inp = document.getElementById('manuelBarkod');
    const barkod = inp.value.trim();
    if (barkod.length < 1) {
        toastGoster('Barkod boş olamaz', 'error');
        return;
    }
    urunAraVeEkle(barkod);
    inp.value = '';
    inp.focus();
}

document.getElementById('manuelBarkod').addEventListener('keypress', e => {
    if (e.key === 'Enter') { e.preventDefault(); manuelEkle(); }
});

// ============================================================
// ÜRÜN ARA VE SEPETE EKLE
// ============================================================
function urunAraVeEkle(barkod) {
    const sep = MPOS.apiUrunAra.includes('?') ? '&' : '?';
    const fullUrl = MPOS.apiUrunAra + sep + 'barkod=' + encodeURIComponent(barkod);
    console.log('[MPOS] Ürün arama URL:', fullUrl);

    fetch(fullUrl)
        .then(r => {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.text().then(t => {
                console.log('[MPOS] Ürün arama ham yanıt:', t.substring(0, 500));
                try { return JSON.parse(t); }
                catch (e) { throw new Error('JSON hatası: ' + t.substring(0, 100)); }
            });
        })
        .then(data => {
            console.log('[MPOS] Ürün arama sonuç:', data);
            if (data.debug) console.log('[MPOS] DEBUG:', data.debug);

            if (!data.ok || !data.urun) {
                // Detaylı hata mesajı - debug'dan yardımcı bilgi
                let mesaj = data.hata || 'Ürün bulunamadı';
                if (data.debug && data.debug.benzer_urunler && data.debug.benzer_urunler.length) {
                    const ipuclari = data.debug.benzer_urunler.slice(0, 3).map(u => u.kod).join(', ');
                    mesaj += ' | Benzerler: ' + ipuclari;
                }
                if (data.debug && data.debug.temiz_barkod !== data.debug.ham_girdi) {
                    console.warn('[MPOS] Barkod temizlendi:', data.debug.ham_girdi, '→', data.debug.temiz_barkod);
                }
                toastGoster('❌ ' + mesaj, 'error');
                bip(true);
                return;
            }
            sepeteEkle(data.urun);
        })
        .catch(e => {
            console.error('[MPOS] Ürün arama hatası:', e);
            toastGoster('Sunucu hatası: ' + e.message, 'error');
            bip(true);
        });
}

function sepeteEkle(urun) {
    // Aynı ürün varsa miktarı artır
    const mevcut = MPOS.sepet.find(k => k.stok_id === urun.id);
    if (mevcut) {
        mevcut.miktar += 1;
        toastGoster(`✓ ${urun.ad} — adet ${mevcut.miktar}`, 'success');
    } else {
        MPOS.sepet.push({
            stok_id: urun.id,
            kod: urun.kod,
            ad: urun.ad,
            barkod: urun.barkod,
            birim: urun.birim || 'Adet',
            miktar: 1,
            birim_fiyat: parseFloat(urun.satis_fiyat) || 0,
            kdv_orani: parseFloat(urun.kdv_orani) || 0
        });
        toastGoster(`✓ Eklendi: ${urun.ad}`, 'success');
    }
    sepetGuncelle();
}

function sepetGuncelle() {
    const liste = document.getElementById('sepetListe');
    const bosDurum = document.getElementById('sepetBosDurum');
    const devamBtn = document.getElementById('devamBtn');

    if (MPOS.sepet.length === 0) {
        liste.innerHTML = '';
        bosDurum.style.display = 'block';
        devamBtn.disabled = true;
        document.getElementById('devamToplam').textContent = '';
    } else {
        bosDurum.style.display = 'none';
        devamBtn.disabled = false;
        liste.innerHTML = MPOS.sepet.map((k, i) => `
            <div class="mpos-sepet-satir">
                <div class="mpos-sepet-ana">
                    <div class="mpos-sepet-ad">${escapeHtml(k.ad)}</div>
                    <div class="mpos-sepet-alt">${escapeHtml(k.kod)} · ${paraFormat(k.birim_fiyat)} ₺/${escapeHtml(k.birim)}</div>
                </div>
                <div class="mpos-sepet-miktar">
                    <button onclick="miktarDegistir(${i}, -1)" class="mpos-miktar-btn">−</button>
                    <span class="mpos-miktar-deger">${k.miktar}</span>
                    <button onclick="miktarDegistir(${i}, 1)" class="mpos-miktar-btn">+</button>
                </div>
                <div class="mpos-sepet-tutar">
                    ${paraFormat(k.miktar * k.birim_fiyat)} ₺
                    <button onclick="satirSil(${i})" class="mpos-sil-btn"><i class="fas fa-times"></i></button>
                </div>
            </div>
        `).join('');
    }

    const toplam = MPOS.sepet.reduce((s, k) => s + (k.miktar * k.birim_fiyat), 0);
    const sayi = MPOS.sepet.reduce((s, k) => s + k.miktar, 0);
    document.getElementById('sepetSayi').textContent = `(${sayi})`;
    document.getElementById('sepetToplam').textContent = paraFormat(toplam) + ' ₺';
    document.getElementById('devamToplam').textContent = paraFormat(toplam) + ' ₺';
}

function miktarDegistir(idx, delta) {
    MPOS.sepet[idx].miktar += delta;
    if (MPOS.sepet[idx].miktar <= 0) {
        MPOS.sepet.splice(idx, 1);
    }
    sepetGuncelle();
}

function satirSil(idx) {
    MPOS.sepet.splice(idx, 1);
    sepetGuncelle();
}

// ============================================================
// ÖDEME EKRANI
// ============================================================
function odemeEkranGuncelle() {
    const toplam = MPOS.sepet.reduce((s, k) => s + (k.miktar * k.birim_fiyat), 0);
    const sayi = MPOS.sepet.reduce((s, k) => s + k.miktar, 0);
    document.getElementById('odemeToplam').textContent = paraFormat(toplam) + ' ₺';
    document.getElementById('odemeCariAd').textContent = MPOS.seciliCari ? MPOS.seciliCari.ad : 'Peşin Satış';
    document.getElementById('odemeUrunSayi').textContent = sayi + ' ürün';
}

function odemeSec(tip) {
    if (MPOS.sepet.length === 0) {
        toastGoster('Sepet boş!', 'error');
        return;
    }
    if (tip === 'acik_hesap' && !MPOS.seciliCari) {
        toastGoster('Açık hesap için cari seçmelisin', 'error');
        return;
    }
    satisKaydet(tip);
}

// ============================================================
// SATIŞ KAYDET (AJAX)
// ============================================================
function satisKaydet(odemeTipi) {
    yukleniyorGoster('Fiş oluşturuluyor...');

    const payload = {
        cari_id: MPOS.seciliCari ? MPOS.seciliCari.id : null,
        odeme_tipi: odemeTipi,
        kalemler: MPOS.sepet.map(k => ({
            stok_id: k.stok_id,
            urun_ad: k.ad,
            miktar: k.miktar,
            birim: k.birim,
            birim_fiyat: k.birim_fiyat,
            kdv_orani: k.kdv_orani
        })),
        csrf_token: MPOS.csrf,
        // Idempotency: aynı istek 2 kez gitse bile 1 fiş oluşur
        idempotency_key: 'mpos_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10)
    };

    fetch(MPOS.apiSatisKaydet, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(payload)
    })
        .then(r => r.json())
        .then(data => {
            yukleniyorGizle();
            if (!data.ok) {
                toastGoster('❌ ' + (data.hata || 'Bilinmeyen hata'), 'error');
                return;
            }
            basariGoster(data);
        })
        .catch(e => {
            yukleniyorGizle();
            console.error(e);
            toastGoster('Sunucu hatası: ' + e.message, 'error');
        });
}

function basariGoster(data) {
    document.getElementById('basariFisNo').textContent = data.fis_no;
    document.getElementById('basariTutar').textContent = paraFormat(data.tutar) + ' ₺';
    document.getElementById('basariCariAd').textContent = data.cari_ad || 'Peşin Satış';
    const fisSep = MPOS.urlFisGoruntule.includes('?') ? '&' : '?';
    document.getElementById('basariFisLink').href = MPOS.urlFisGoruntule + fisSep + 'id=' + data.fis_id;
    document.getElementById('basariYazdirLink').href = MPOS.urlFisGoruntule + fisSep + 'id=' + data.fis_id + '&format=80mm';
    ekranBasariAc();
    bipBasari();
}

function ekranBasariAc() {
    document.querySelectorAll('.mpos-ekran').forEach(e => e.classList.remove('mpos-ekran-aktif'));
    document.getElementById('ekranBasarili').classList.add('mpos-ekran-aktif');
}

function yeniSatis() {
    MPOS.seciliCari = null;
    MPOS.sepet = [];
    document.getElementById('cariAramaInput').value = '';
    document.getElementById('cariSonucListe').innerHTML = '';
    document.getElementById('cariAramaTemizle').style.display = 'none';
    document.getElementById('cariBosDurum').style.display = 'block';
    ekranGoster('Cari');
}

// ============================================================
// YARDIMCILAR
// ============================================================
function paraFormat(n) {
    return (parseFloat(n) || 0).toLocaleString('tr-TR', {
        minimumFractionDigits: 2, maximumFractionDigits: 2
    });
}
function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m =>
        ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}
function escapeAttr(s) {
    return String(s ?? '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

function bip(hata = false) {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.connect(gain); gain.connect(ctx.destination);
        osc.frequency.value = hata ? 200 : 900;
        gain.gain.value = 0.15;
        osc.start();
        setTimeout(() => { osc.stop(); ctx.close(); }, hata ? 300 : 120);
    } catch (e) {}
    if (navigator.vibrate) navigator.vibrate(hata ? [50, 30, 50] : 40);
}
function bipBasari() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        [700, 900, 1100].forEach((f, i) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.connect(gain); gain.connect(ctx.destination);
            osc.frequency.value = f; gain.gain.value = 0.15;
            osc.start(ctx.currentTime + i * 0.08);
            osc.stop(ctx.currentTime + i * 0.08 + 0.08);
        });
        setTimeout(() => ctx.close(), 500);
    } catch (e) {}
    if (navigator.vibrate) navigator.vibrate([80, 40, 80, 40, 80]);
}

function toastGoster(msg, tip = 'info') {
    const el = document.getElementById('mposToast');
    el.textContent = msg;
    el.className = 'mpos-toast mpos-toast-' + tip + ' mpos-toast-goster';
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.remove('mpos-toast-goster'), 2500);
}

function yukleniyorGoster(msg) {
    document.getElementById('yukleniyorMetin').textContent = msg;
    document.getElementById('yukleniyorOverlay').style.display = 'flex';
}
function yukleniyorGizle() {
    document.getElementById('yukleniyorOverlay').style.display = 'none';
}

// ============================================================
// BAŞLANGIÇ
// ============================================================
window.addEventListener('load', () => {
    document.getElementById('cariAramaInput').focus();
});

// Service worker (PWA)
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('mobile/sw.js').catch(() => {});
}
</script>
</body>
</html>
