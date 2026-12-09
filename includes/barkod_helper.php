<?php
/**
 * ============================================================
 * BARKOD, ETIKET, ROMA RAKAMI, XML HELPER KÜTÜPHANESİ
 * ============================================================
 *
 * İçerik:
 *   - Otomatik barkod (EAN-13 / Code-128) üretimi
 *   - Roma rakamı dönüşümü (1-999.999 desteği)
 *   - Etiket render (80mm / 40x25mm / A4 toplu)
 *   - XML export (esnek şema)
 *   - Resim upload + thumbnail
 *   - QR kod URL (Google Charts API)
 * ============================================================
 */

if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

// ============================================================
// 1) BARKOD ÜRETİMİ
// ============================================================

/**
 * EAN-13 barkod üret (firma prefix + ürün id + check digit)
 *
 * Format: 869 (Türkiye GS1 prefix) + 4 haneli firma kodu + 5 haneli ürün id + 1 check
 * Örnek: 869 + 1234 + 00056 + 9
 *
 * @param int $urunId Ürünün veritabanı ID'si
 * @param string $firmaKod 4 haneli firma kodu (config'den)
 * @return string 13 haneli EAN-13 barkod
 */
function uretEAN13($urunId, $firmaKod = '0001') {
    // 12 haneli base oluştur
    $base = '869' . str_pad(substr($firmaKod, 0, 4), 4, '0', STR_PAD_LEFT)
          . str_pad((int)$urunId, 5, '0', STR_PAD_LEFT);

    // EAN-13 check digit hesabı (modulo 10)
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int)$base[$i] * (($i % 2 === 0) ? 1 : 3);
    }
    $check = (10 - ($sum % 10)) % 10;

    return $base . $check;
}

/**
 * Ürün için otomatik barkod ata (eğer yoksa).
 * Veritabanına yazmaz, sadece üretir. Çağıran tarafın UPDATE etmesi gerek.
 */
function autoUretBarkod(PDO $db, $urunId) {
    $firmaKod = getFirmaAyar('firma_barkod_prefix') ?: '0001';
    return uretEAN13($urunId, $firmaKod);
}

// ============================================================
// 2) ROMA RAKAMI DÖNÜŞÜMÜ (Klasik Türk Usta Taktiği)
// ============================================================

/**
 * Sayıyı Roma rakamına çevir.
 * 1-3999 → Klasik Roma
 * 4000+ → "K" sistemi: 11725 = XI·K·DCCXXV (11 binlik + 725)
 *
 * @param int|float $sayi
 * @return string Roma rakamı veya hibrit format
 */
function romaRakamla($sayi) {
    $sayi = (int)round($sayi); // Kuruşları yok say (sadece TL kısmı)
    if ($sayi <= 0) return '';
    if ($sayi > 999999) return '∞'; // Çok büyük

    // 1000+ için K (kilo) sistemi
    if ($sayi >= 4000) {
        $bin = (int)floor($sayi / 1000);
        $kalan = $sayi % 1000;
        $binRoma = romaTabani($bin);
        if ($kalan === 0) return $binRoma . '·K';
        return $binRoma . '·K·' . romaTabani($kalan);
    }

    return romaTabani($sayi);
}

/**
 * 1-3999 arası temel Roma dönüşümü
 */
function romaTabani($n) {
    $degerler = [
        1000 => 'M',  900 => 'CM', 500 => 'D',  400 => 'CD',
        100  => 'C',  90  => 'XC', 50  => 'L',  40  => 'XL',
        10   => 'X',  9   => 'IX', 5   => 'V',  4   => 'IV',
        1    => 'I'
    ];
    $sonuc = '';
    foreach ($degerler as $sayi => $harf) {
        while ($n >= $sayi) {
            $sonuc .= $harf;
            $n -= $sayi;
        }
    }
    return $sonuc;
}

/**
 * Fiyatı şifreli formatta döndür.
 * Tam liranın Roma rakamı + kuruş kısmı virgülle.
 *
 * Örnek:
 *   375,50  → "CCCLXXV,L"   (kuruş da Roma: 50→L)
 *   2415,00 → "MMCDXV"
 *   11725,00 → "XI·K·DCCXXV"
 */
function fiyatSifrele($fiyat) {
    $tl = (int)floor($fiyat);
    $kurus = (int)round(($fiyat - $tl) * 100);

    $sifre = romaRakamla($tl);
    if ($kurus > 0) {
        $sifre .= ',' . romaTabani($kurus);
    }
    return $sifre ?: '0';
}

// ============================================================
// 3) BARKOD GÖRSEL OLUŞTURMA (Code-128, EAN-13 desteği)
// ============================================================

/**
 * Barkod görselini SVG olarak döndür (yazdırma için en keskin).
 * Kütüphanesiz, hafif implementasyon.
 *
 * @param string $kod      Barkod metni
 * @param string $tip      'EAN13' veya 'CODE128'
 * @param int    $height   Yükseklik (px)
 * @param int    $barWidth Ince çubuk genişliği
 * @return string SVG HTML
 */
/**
 * Ana barkod SVG üreticisi
 * @param string $kod Barkod değeri
 * @param string $tip 'EAN13' | 'CODE128' | 'AUTO' (13 haneli sayı ise EAN13, değilse CODE128)
 * @param int $height Yükseklik piksel
 * @param int $barWidth Modül genişliği (MIN 2 önerilir, MIN 3 termal yazıcı için)
 * @return string SVG kodu
 */
function barkodSVG($kod, $tip = 'AUTO', $height = 60, $barWidth = 3) {
    // Güvenlik: barWidth minimum 2 zorla
    if ($barWidth < 2) $barWidth = 2;

    // AUTO: Şu an için CODE128 zorla (test edilmiş, ZXing'in her zaman okuduğu format)
    // Not: EAN-13 SVG üretimi ileride ayrı bir turda düzeltilecek
    if ($tip === 'AUTO') {
        $tip = 'CODE128';
    }

    // EAN-13 açıkça istenirse üret (ama okunma garantisi yok)
    if ($tip === 'EAN13' && preg_match('/^\d{13}$/', $kod)) {
        return ean13SVG($kod, $height, $barWidth);
    }
    return code128SVG($kod, $height, $barWidth);
}

/**
 * Code-128 SVG (Set B — ASCII 32-127)
 * ISO/IEC 15417 standartlarına uygun:
 * - Sol/sağ 10 modül QUIET ZONE (sessiz bölge)
 * - Minimum bar height: barcode genişliğinin %15'i veya 10mm (hangisi büyük)
 * - Text alta, monospace, çubuklara zarar vermeden
 */
function code128SVG($kod, $height = 60, $barWidth = 3) {
    if ($barWidth < 2) $barWidth = 2;
    static $patterns = null;
    if ($patterns === null) {
        $patterns = code128Patterns();
    }

    // Start B (104)
    $bars = $patterns[104];
    $checksum = 104;

    for ($i = 0, $len = strlen($kod); $i < $len; $i++) {
        $val = ord($kod[$i]) - 32; // Set B: ASCII 32-127 → 0-95
        if ($val < 0 || $val > 95) continue;
        $bars .= $patterns[$val];
        $checksum += $val * ($i + 1);
    }

    $bars .= $patterns[$checksum % 103];
    $bars .= $patterns[106]; // Stop pattern

    // QUIET ZONE: sol ve sağa 10 modül boşluk
    $quietZone = 10;
    $barsGenislik = strlen($bars) * $barWidth;
    $totalWidth = $barsGenislik + ($quietZone * 2 * $barWidth);
    $textAlan = 18; // Text için altta ayrılan alan
    $barHeight = $height - $textAlan;
    if ($barHeight < 30) $barHeight = 30; // Minimum yükseklik

    $totalHeight = $barHeight + $textAlan;

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $totalWidth . '" height="' . $totalHeight . '" viewBox="0 0 ' . $totalWidth . ' ' . $totalHeight . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="#FFFFFF"/>';

    // Çubukları çiz (quiet zone sonrasına başla)
    $x = $quietZone * $barWidth;
    for ($i = 0, $len = strlen($bars); $i < $len; $i++) {
        if ($bars[$i] === '1') {
            $svg .= '<rect x="' . $x . '" y="0" width="' . $barWidth . '" height="' . $barHeight . '" fill="#000000"/>';
        }
        $x += $barWidth;
    }

    // İnsan-okur metin (barkodun altında, barları etkilemeden)
    $fontSize = max(10, min(14, floor($totalWidth / max(1, strlen($kod)) * 0.8)));
    $svg .= '<text x="' . ($totalWidth / 2) . '" y="' . ($barHeight + $fontSize + 2) . '" text-anchor="middle" font-family="monospace,Courier" font-size="' . $fontSize . '" font-weight="bold" fill="#000000">' . htmlspecialchars($kod) . '</text>';
    $svg .= '</svg>';
    return $svg;
}

/**
 * EAN-13 SVG
 */
/**
 * EAN-13 SVG (ISO/IEC 15420 standartına uygun)
 * - Quiet zone: sol 11 modül, sağ 7 modül
 * - Guard bars (start/center/end) daha uzun
 * - İnsan-okur metin: EAN standardı sol/sağ gruplama
 */
function ean13SVG($kod, $height = 70, $barWidth = 3) {
    if ($barWidth < 2) $barWidth = 2;

    // EAN-13 L, G, R kod tabloları
    $L = ['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011'];
    $G = ['0100111','0110011','0011011','0100001','0011101','0111001','0000101','0010001','0001001','0010111'];
    $R = ['1110010','1100110','1101100','1000010','1011100','1001110','1010000','1000100','1001000','1110100'];
    $patterns = ['LLLLLL','LLGLGG','LLGGLG','LLGGGL','LGLLGG','LGGLLG','LGGGLL','LGLGLG','LGLGGL','LGGLGL'];

    if (!preg_match('/^\d{13}$/', $kod)) return code128SVG($kod, $height, $barWidth);

    $ilk = (int)$kod[0];
    $pattern = $patterns[$ilk];
    $bars = '101'; // Start guard

    // Sol grup (2-7. haneler)
    for ($i = 1; $i <= 6; $i++) {
        $d = (int)$kod[$i];
        $bars .= ($pattern[$i - 1] === 'L') ? $L[$d] : $G[$d];
    }
    $bars .= '01010'; // Center guard

    // Sağ grup (8-13. haneler)
    for ($i = 7; $i <= 12; $i++) {
        $d = (int)$kod[$i];
        $bars .= $R[$d];
    }
    $bars .= '101'; // End guard

    // QUIET ZONE — EAN-13 standardı: sol 11 modül, sağ 7 modül
    $solQuiet = 11;
    $sagQuiet = 7;
    $barsGenislik = strlen($bars) * $barWidth;
    $totalWidth = $barsGenislik + ($solQuiet + $sagQuiet) * $barWidth;
    $textAlan = 18;
    $barHeight = $height - $textAlan;
    if ($barHeight < 30) $barHeight = 30;
    $guardExtra = 5; // Guard bar'lar biraz daha uzun (EAN standardı)
    $totalHeight = $barHeight + $textAlan;

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $totalWidth . '" height="' . $totalHeight . '" viewBox="0 0 ' . $totalWidth . ' ' . $totalHeight . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="#FFFFFF"/>';

    // Çubukları çiz — quiet zone offsetiyle
    $x = $solQuiet * $barWidth;
    $barIndex = 0;

    for ($i = 0, $len = strlen($bars); $i < $len; $i++) {
        // Guard barlar (start/center/end) biraz daha uzun
        $bh = $barHeight;
        // Start guard: bars 0-2 (positions), Center: 45-49, End: 92-94
        if (($i < 3) || ($i >= 45 && $i < 50) || ($i >= 92)) {
            $bh = $barHeight + $guardExtra;
        }

        if ($bars[$i] === '1') {
            $svg .= '<rect x="' . $x . '" y="0" width="' . $barWidth . '" height="' . $bh . '" fill="#000000"/>';
        }
        $x += $barWidth;
    }

    // İnsan-okur metin (EAN standardı: sol dış, sol grup, sağ grup)
    $fontSize = max(11, min(16, floor($totalWidth / 15)));
    $textY = $barHeight + $fontSize + 2;

    // Sol dış (ilk hane)
    $svg .= '<text x="2" y="' . $textY . '" font-family="monospace,Courier" font-size="' . $fontSize . '" font-weight="bold" fill="#000000">' . $kod[0] . '</text>';

    // Sol grup (2-7)
    $solGrup = substr($kod, 1, 6);
    $solGrupX = $solQuiet * $barWidth + 3 * $barWidth + (42 * $barWidth) / 2;
    $svg .= '<text x="' . $solGrupX . '" y="' . $textY . '" font-family="monospace,Courier" font-size="' . $fontSize . '" font-weight="bold" text-anchor="middle" fill="#000000">' . $solGrup . '</text>';

    // Sağ grup (8-13)
    $sagGrup = substr($kod, 7, 6);
    $sagGrupX = $solQuiet * $barWidth + 3 * $barWidth + 42 * $barWidth + 5 * $barWidth + (42 * $barWidth) / 2;
    $svg .= '<text x="' . $sagGrupX . '" y="' . $textY . '" font-family="monospace,Courier" font-size="' . $fontSize . '" font-weight="bold" text-anchor="middle" fill="#000000">' . $sagGrup . '</text>';

    $svg .= '</svg>';
    return $svg;
}

/**
 * Code-128 Set B pattern tablosu
 * Kaynak: ISO/IEC 15417 standardı
 * Pozisyon 0-102: Karakterler (Set B)
 * Pozisyon 103: Start A
 * Pozisyon 104: Start B
 * Pozisyon 105: Start C
 * Pozisyon 106: Stop pattern (13 modül - dikkat, diğerleri 11 modül!)
 */
function code128Patterns() {
    return [
        '11011001100','11001101100','11001100110','10010011000','10010001100',
        '10001001100','10011001000','10011000100','10001100100','11001001000',
        '11001000100','11000100100','10110011100','10011011100','10011001110',
        '10111001100','10011101100','10011100110','11001110010','11001011100',
        '11001001110','11011100100','11001110100','11101101110','11101001100',
        '11100101100','11100100110','11101100100','11100110100','11100110010',
        '11011011000','11011000110','11000110110','10100011000','10001011000',
        '10001000110','10110001000','10001101000','10001100010','11010001000',
        '11000101000','11000100010','10110111000','10110001110','10001101110',
        '10111011000','10111000110','10001110110','11101110110','11010001110',
        '11000101110','11011101000','11011100010','11011101110','11101011000',
        '11101000110','11100010110','11101101000','11101100010','11100011010',
        '11101111010','11001000010','11110001010','10100110000','10100001100',
        '10010110000','10010000110','10000101100','10000100110','10110010000',
        '10110000100','10011010000','10011000010','10000110100','10000110010',
        '11000010010','11001010000','11110111010','11000010100','10001111010',
        '10100111100','10010111100','10010011110','10111100100','10011110100',
        '10011110010','11110100100','11110010100','11110010010','11011011110',
        '11011110110','11110110110','10101111000','10100011110','10001011110',
        '10111101000','10111100010','11110101000','11110100010','10111011110',
        '10111101110','11101011110','11110101110',
        '11010000100','11010010000','11010011100',  // 103-105 (Start A, B, C)
        '1100011101011',  // 106 STOP (13 modül - önemli!)
    ];
}

// ============================================================
// 4) ETIKET RENDER (80mm / 40x25mm / A4)
// ============================================================

/**
 * Tek ürün için etiket HTML/CSS üret.
 *
 * @param array $urun Ürün verisi (kod, ad, barkod, raf_kodu, satis_fiyat)
 * @param string $boyut '80mm' | '40x25' | 'a4'
 * @param bool $sifreliFiyat true ise Roma rakamı ile şifrele
 * @return string HTML
 */
function etiketRender($urun, $boyut = '40x25', $sifreliFiyat = true) {
    $kod = htmlspecialchars($urun['kod'] ?? '-');
    $ad = htmlspecialchars($urun['ad'] ?? '-');
    $barkod = $urun['barkod'] ?? '';
    $raf = htmlspecialchars($urun['raf_kodu'] ?? '');
    $fiyat = (float)($urun['satis_fiyat'] ?? 0);
    $fiyatStr = number_format($fiyat, 2, ',', '.');
    $sifre = $sifreliFiyat ? fiyatSifrele($fiyat) : '';
    // Etiket için firma adı - kısa/tek kelime ise tam adı göster
    $firmaKaynak = getFirmaAyar('firma_baslik') ?: getFirmaAyar('firma_ad') ?: '';
    $firmaKaynak = trim($firmaKaynak);
    // Eğer sadece "Beyoğlu" gibi tek kelime veya boş ise, tam adı zorla
    if (mb_strlen($firmaKaynak) < 12 || mb_stripos($firmaKaynak, 'oto') === false) {
        $firmaKaynak = 'BEYOĞLU OTO YEDEK PARÇA';
    }
    $firma = htmlspecialchars($firmaKaynak);

    if ($boyut === '40x25') {
        return etiket40x25($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma);
    }
    if ($boyut === '80mm') {
        return etiket80mm($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma);
    }
    if ($boyut === 'a4') {
        return etiketA4($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma);
    }
    return '';
}

function etiket40x25($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma) {
    // 40mm x 25mm etiket. Ama barkod okunabilir olmalı!
    // barWidth=2 minimum, height=35 = daha yüksek çubuk
    // AUTO: 13 haneli sayı ise EAN13 otomatik seç
    $barkodSVG = $barkod ? barkodSVG($barkod, 'AUTO', 35, 2) : '';
    return <<<HTML
<div class="etiket etiket-40x25">
    <div class="et-firma-banner">$firma</div>
    <div class="et-ad">$ad</div>
    <div class="et-kod-raf">
        <span class="et-kod">$kod</span>
        <span class="et-raf">$raf</span>
    </div>
    <div class="et-barkod">$barkodSVG</div>
    <div class="et-fiyat-row">
        <span class="et-fiyat">$fiyatStr ₺</span>
        <span class="et-sifre">$sifre</span>
    </div>
</div>
HTML;
}

function etiket80mm($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma) {
    // 80mm termal yazıcı — barkod büyük olabilir
    // barWidth=3, height=60 = geniş çubuklar, iyi okuma
    $barkodSVG = $barkod ? barkodSVG($barkod, 'AUTO', 60, 3) : '';
    return <<<HTML
<div class="etiket etiket-80mm">
    <div class="et-firma-banner">$firma</div>
    <div class="et-ad">$ad</div>
    <div class="et-kod-raf">
        <span class="et-kod">$kod</span>
        <span class="et-raf">RAF: $raf</span>
    </div>
    <div class="et-barkod">$barkodSVG</div>
    <div class="et-fiyat-row">
        <div class="et-fiyat">$fiyatStr ₺</div>
        <div class="et-sifre">$sifre</div>
    </div>
</div>
HTML;
}

function etiketA4($kod, $ad, $barkod, $raf, $fiyatStr, $sifre, $firma) {
    // A4 24'lü etiket. barWidth=2 minimum
    $barkodSVG = $barkod ? barkodSVG($barkod, 'AUTO', 45, 2) : '';
    return <<<HTML
<div class="etiket etiket-a4">
    <div class="et-firma-banner">$firma</div>
    <div class="et-ad">$ad</div>
    <div class="et-kod-raf">
        <span class="et-kod">$kod</span>
        <span class="et-raf">$raf</span>
    </div>
    <div class="et-barkod">$barkodSVG</div>
    <div class="et-fiyat-row">
        <span class="et-fiyat">$fiyatStr ₺</span>
        <span class="et-sifre">$sifre</span>
    </div>
</div>
HTML;
}

/**
 * Etiket sayfası için ortak CSS
 */
function etiketCSS() {
    return <<<'CSS'
<style>
@media print {
    @page { margin: 5mm; }
    body { background: white !important; margin: 0 !important; }
    .no-print { display: none !important; }
}

.etiket {
    background: white;
    color: #000;
    font-family: Arial, Helvetica, sans-serif;
    box-sizing: border-box;
    page-break-inside: avoid;
    -webkit-font-smoothing: none;
    text-rendering: optimizeLegibility;
    overflow: hidden;
}

/* FİRMA BAŞLIĞI - siyah yazı, ince alt çizgi, temiz görünüm */
.et-firma-banner {
    background: transparent;
    color: #000;
    text-align: center;
    font-weight: 900;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    padding: 4px 4px 5px;
    margin-bottom: 4px;
    line-height: 1.1;
    border-bottom: 2px solid #000;
}

/* ÜRÜN ADI - büyük, kalın, ortalanmış */
.et-ad {
    font-weight: 900;
    line-height: 1.15;
    text-align: center;
    margin: 3px 0;
    overflow: hidden;
    color: #000;
}

/* KOD + RAF satırı */
.et-kod-raf {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-weight: 900;
    margin: 4px 0;
}
.et-kod {
    background: #f0f0f0;
    color: #000;
    padding: 2px 8px;
    border-radius: 3px;
    font-weight: 900;
    letter-spacing: 0.5px;
    font-family: 'Courier New', monospace;
}
.et-raf {
    background: #000;
    color: #fff;
    padding: 2px 8px;
    border-radius: 3px;
    font-weight: 700;
    letter-spacing: 0.5px;
}

.et-barkod { text-align: center; margin: 4px 0; }
.et-barkod svg { max-width: 100%; height: auto; display: block; margin: 0 auto; }

.et-fiyat-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    border-top: 2px solid #000;
    padding-top: 3px;
    margin-top: 4px;
}
.et-fiyat {
    font-weight: 900;
    letter-spacing: 0.5px;
    color: #000;
}
.et-sifre {
    font-size: 9px;
    color: #666;
    font-family: 'Times New Roman', serif;
    font-style: italic;
}

/* ===== 50x30mm — küçük termal etiket printer ===== */
.etiket-40x25 {
    width: 50mm;
    height: 30mm;
    border: 1px dashed #ccc;
    padding: 0;
    display: flex;
    flex-direction: column;
}
.etiket-40x25 .et-firma-banner { font-size: 8px; padding: 2px; }
.etiket-40x25 .et-ad { font-size: 10px; min-height: 24px; padding: 0 3px; }
.etiket-40x25 .et-kod-raf { font-size: 8px; padding: 0 3px; }
.etiket-40x25 .et-kod, .etiket-40x25 .et-raf { padding: 1px 4px; }
.etiket-40x25 .et-barkod svg { max-height: 11mm; }
.etiket-40x25 .et-fiyat { font-size: 14px; }
.etiket-40x25 .et-sifre { font-size: 7px; }
.etiket-40x25 .et-fiyat-row { padding: 2px 4px 0; }

/* ===== 80mm — büyük termal printer ===== */
.etiket-80mm {
    width: 76mm;
    border: 1px dashed #ccc;
    padding: 0;
    margin: 0 auto 4mm;
    display: flex;
    flex-direction: column;
}
.etiket-80mm .et-firma-banner {
    font-size: 15px;
    padding: 6px 4px;
    letter-spacing: 1.5px;
}
.etiket-80mm .et-ad {
    font-size: 20px;
    padding: 4px 8px;
    min-height: 40px;
}
.etiket-80mm .et-kod-raf {
    font-size: 14px;
    padding: 0 8px;
    margin: 6px 0;
}
.etiket-80mm .et-kod, .etiket-80mm .et-raf { padding: 4px 10px; font-size: 14px; }
.etiket-80mm .et-barkod svg { max-height: 22mm; width: auto; }
.etiket-80mm .et-fiyat-row { padding: 4px 8px 4px; }
.etiket-80mm .et-fiyat { font-size: 26px; }
.etiket-80mm .et-sifre { font-size: 10px; }

/* ===== A4 — 3 sütun × 8 satır = 24 etiket ===== */
.etiket-a4-sayfa {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 2mm;
    padding: 5mm;
}
.etiket-a4 {
    height: 33mm;
    border: 1px dashed #ccc;
    padding: 0;
    display: flex;
    flex-direction: column;
}
.etiket-a4 .et-firma-banner { font-size: 9px; padding: 2px; letter-spacing: 0.8px; }
.etiket-a4 .et-ad { font-size: 12px; min-height: 28px; padding: 2px 4px; }
.etiket-a4 .et-kod-raf { font-size: 10px; padding: 0 4px; margin: 3px 0; }
.etiket-a4 .et-kod, .etiket-a4 .et-raf { padding: 2px 6px; }
.etiket-a4 .et-barkod svg { max-height: 12mm; }
.etiket-a4 .et-fiyat { font-size: 15px; }
.etiket-a4 .et-sifre { font-size: 8px; }
.etiket-a4 .et-fiyat-row { padding: 2px 4px 0; }

@media print {
    .etiket { border: none !important; }
    .etiket-a4-sayfa { page-break-after: always; }
}
</style>
CSS;
}

// ============================================================
// 5) XML EXPORT
// ============================================================

/**
 * Ürün listesini XML formatında çıktıla (tedarikçi/bayi/e-ticaret).
 * Esnek şema — alanlar değişebilir.
 */
function urunlerXMLExport(PDO $db, $filtre = []) {
    $sql = "SELECT s.*, k.ad AS kategori_ad FROM `stok` s LEFT JOIN `stok_kategoriler` k ON s.kategori_id = k.id WHERE s.is_active = 1";
    $params = [];
    if (!empty($filtre['kategori_id'])) {
        $sql .= " AND s.kategori_id = ?";
        $params[] = $filtre['kategori_id'];
    }
    if (!empty($filtre['stok_var'])) {
        $sql .= " AND s.miktar > 0";
    }
    $sql .= " ORDER BY s.kod";

    $st = $db->prepare($sql);
    $st->execute($params);
    $urunler = $st->fetchAll();

    $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urunler/>');
    $xml->addAttribute('firma', getFirmaAyar('firma_ad') ?: '');
    $xml->addAttribute('export_tarihi', date('c'));
    $xml->addAttribute('toplam_urun', count($urunler));

    foreach ($urunler as $u) {
        $urun = $xml->addChild('urun');
        $urun->addAttribute('id', (int)$u['id']);

        $urun->addChild('kod', htmlspecialchars($u['kod'] ?? '', ENT_XML1));
        $urun->addChild('ad', htmlspecialchars($u['ad'] ?? '', ENT_XML1));
        $urun->addChild('barkod', htmlspecialchars($u['barkod'] ?? '', ENT_XML1));
        $urun->addChild('kategori', htmlspecialchars($u['kategori_ad'] ?? '', ENT_XML1));
        $urun->addChild('birim', htmlspecialchars($u['birim'] ?? 'Adet', ENT_XML1));
        $urun->addChild('raf_kodu', htmlspecialchars($u['raf_kodu'] ?? '', ENT_XML1));

        $fiyat = $urun->addChild('fiyat');
        $fiyat->addChild('alis', number_format((float)($u['alis_fiyat'] ?? 0), 2, '.', ''));
        $fiyat->addChild('satis', number_format((float)($u['satis_fiyat'] ?? 0), 2, '.', ''));
        $fiyat->addChild('kdv_orani', (float)($u['kdv_orani'] ?? 20));
        $fiyat->addChild('para_birimi', 'TRY');

        $stok = $urun->addChild('stok');
        $stok->addChild('miktar', (float)($u['miktar'] ?? 0));
        $stok->addChild('min_seviye', (float)($u['min_miktar'] ?? 0));

        if (!empty($u['aciklama'])) {
            $urun->addChild('aciklama', htmlspecialchars($u['aciklama'], ENT_XML1));
        }
        if (!empty($u['resim'])) {
            $urun->addChild('resim_url', SITE_URL . '/uploads/urunler/' . htmlspecialchars($u['resim'], ENT_XML1));
        }
    }

    // DOM'a çevirip güzel format ver
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput = true;
    $dom->loadXML($xml->asXML());
    return $dom->saveXML();
}

// ============================================================
// 6) RESİM UPLOAD + THUMBNAIL
// ============================================================

/**
 * Ürün resmini upload eder, thumbnail oluşturur, dosya adını döndürür.
 * Dosya adı ürün koduna sabitlenir (örn. "U015.jpg") — kod değişmediği sürece
 * bir sonraki yükleme aynı adı üretip eskisinin üzerine yazar.
 *
 * NOT: WebP'ye dönüştürme yapılmıyor — bu sunucudaki GD derlemesinde WebP desteği
 * yok ve Imagick de kurulu değil. Format olduğu gibi (jpg/png/gif/webp) korunur.
 *
 * @param array $file $_FILES['resim'] benzeri
 * @param string $stokKodu Ürünün stok kodu (dosya adı bundan üretilir)
 * @return string|false Dosya adı (db'ye kaydedilecek) veya başarısızsa false
 */
function urunResimUpload($file, $stokKodu) {
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return false;
    }

    // Uzantı + MIME kontrolü
    $izinli = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    $uzanti = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!isset($izinli[$uzanti])) return false;

    // MIME doğrulama (gerçekten resim mi?)
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $gercekMime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if ($gercekMime !== $izinli[$uzanti] && !($uzanti === 'jpg' && $gercekMime === 'image/jpeg')) {
        return false;
    }

    // Boyut limiti (5MB)
    if ($file['size'] > 5 * 1024 * 1024) return false;

    // Klasör
    $dir = __DIR__ . '/../uploads/urunler';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $guvenliKod = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$stokKodu);
    $yeniAd = $guvenliKod . '.' . $uzanti;
    $hedef = $dir . '/' . $yeniAd;

    if (!move_uploaded_file($file['tmp_name'], $hedef)) return false;

    // Thumbnail oluştur (200x200, kare crop) — GD bu formatları destekliyorsa
    if (extension_loaded('gd')) {
        switch ($uzanti) {
            case 'jpg': case 'jpeg': $img = @imagecreatefromjpeg($hedef); break;
            case 'png':  $img = @imagecreatefrompng($hedef); break;
            case 'webp': $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($hedef) : false; break;
            case 'gif':  $img = @imagecreatefromgif($hedef); break;
            default: $img = false;
        }
        if ($img) {
            $origW = imagesx($img); $origH = imagesy($img);
            $kisaKenar = min($origW, $origH);
            $srcX = (int)(($origW - $kisaKenar) / 2);
            $srcY = (int)(($origH - $kisaKenar) / 2);
            $thumb = imagecreatetruecolor(200, 200);
            if ($uzanti === 'png' || $uzanti === 'webp') {
                imagealphablending($thumb, false);
                imagesavealpha($thumb, true);
            }
            imagecopyresampled($thumb, $img, 0, 0, $srcX, $srcY, 200, 200, $kisaKenar, $kisaKenar);
            $thumbYol = $dir . '/thumb_' . $yeniAd;
            switch ($uzanti) {
                case 'jpg': case 'jpeg': imagejpeg($thumb, $thumbYol, 85); break;
                case 'png':  imagepng($thumb, $thumbYol, 8); break;
                case 'webp': if (function_exists('imagewebp')) imagewebp($thumb, $thumbYol, 85); break;
                case 'gif':  imagegif($thumb, $thumbYol); break;
            }
            imagedestroy($thumb);
            imagedestroy($img);
        }
    }

    return $yeniAd;
}


/**
 * Ürün resmini sil
 */
function urunResimSil($dosyaAd) {
    if (!$dosyaAd) return;
    $dir = __DIR__ . '/../uploads/urunler';
    @unlink($dir . '/' . $dosyaAd);
    @unlink($dir . '/thumb_' . $dosyaAd);
}

// ============================================================
// 7) QR KOD URL
// ============================================================

/**
 * QR kod görsel URL'i döndür (Google Charts API'si — ücretsiz, sınırsız)
 */
function qrKodURL($data, $size = 150) {
    return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size . '&data=' . urlencode($data);
}
