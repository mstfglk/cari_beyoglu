<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

$db = getDB();

$totalCari = $db->query("SELECT COUNT(*) FROM `cariler` WHERE `is_active`=1")->fetchColumn();
$totalHareket = $db->query("SELECT COUNT(*) FROM `hareketler`")->fetchColumn();

// ============================================================
// DOĞRU FİNANSAL METRİKLER (2026-07 düzeltme)
// ============================================================
// Eski (HATALI): SUM(borc), SUM(alacak) → çift kayıtlar yüzünden şişkin
// Yeni (DOĞRU): belge_tipi'ye göre AYRIŞTIRILMIŞ

// 1) TOPLAM SATIŞ = Gerçek ciro
//    Kaynak: Satış Fişi + Satış Faturası (aktif olanlar)
//    Not: 'Tahsilat' kaydını hariç tutuyoruz (o bir ödeme kaydı, satış değil)
$totalSatis = 0;
try {
    // Aktif satış fişleri
    $satisFisleri = (float)$db->query("
        SELECT COALESCE(SUM(genel_toplam), 0)
        FROM `satis_fisleri`
        WHERE durum='aktif'
    ")->fetchColumn();
    // Aktif satış faturaları (iade değil, sadece satış)
    $satisFaturalari = (float)$db->query("
        SELECT COALESCE(SUM(genel_toplam), 0)
        FROM `faturalar`
        WHERE durum='aktif' AND fatura_tipi='satis'
    ")->fetchColumn();
    // Satış iadeleri (çıkarılacak)
    $satisIadeleri = 0;
    try {
        $satisIadeleri = (float)$db->query("
            SELECT COALESCE(SUM(genel_toplam), 0)
            FROM `faturalar`
            WHERE durum='aktif' AND fatura_tipi='iade_satis'
        ")->fetchColumn();
    } catch (Exception $e) {}
    $totalSatis = $satisFisleri + $satisFaturalari - $satisIadeleri;
} catch (Exception $e) {}

// 2) TOPLAM TAHSİLAT = Müşteriden gelen para (nakit + banka + POS)
//    Kaynak: kasa_hareketler'de islem_tipi='tahsilat' olan girişler
//    KASA TİPİ BAZLI kırılım: nakit / banka / pos
$totalTahsilat = 0;
$tahsilatKirilim = ['nakit'=>0, 'banka'=>0, 'pos'=>0];
try {
    // Genel toplam
    $totalTahsilat = (float)$db->query("
        SELECT COALESCE(SUM(kh.tutar), 0)
        FROM `kasa_hareketler` kh
        WHERE kh.islem_tipi='tahsilat'
    ")->fetchColumn();

    // Kasa tipi bazlı kırılım
    $krSt = $db->query("
        SELECT k.tip, COALESCE(SUM(kh.tutar), 0) as toplam
        FROM `kasa_hareketler` kh
        JOIN `kasalar` k ON kh.kasa_id = k.id
        WHERE kh.islem_tipi='tahsilat'
        GROUP BY k.tip
    ");
    foreach ($krSt->fetchAll() as $r) {
        if (isset($tahsilatKirilim[$r['tip']])) {
            $tahsilatKirilim[$r['tip']] = (float)$r['toplam'];
        }
    }
} catch (Exception $e) {
    // Fallback: hareketler tablosundan
    try {
        $totalTahsilat = (float)$db->query("
            SELECT COALESCE(SUM(alacak), 0)
            FROM `hareketler`
            WHERE belge_tipi='Tahsilat'
        ")->fetchColumn();
    } catch (Exception $e2) {}
}

// 3) TOPLAM ÖDEME = İşletmeden çıkan para (tediye)
$totalOdeme = 0;
try {
    $totalOdeme = (float)$db->query("
        SELECT COALESCE(SUM(tutar), 0)
        FROM `kasa_hareketler`
        WHERE islem_tipi='tediye'
    ")->fetchColumn();
} catch (Exception $e) {}

// 4) PİYASA ALACAĞI = Cari bakiye toplamı (Sen müşterilerden ne kadar alacaksın?)
//    Doğru kaynak: cariler.bakiye (canlı bakiye kolonu)
//    Pozitif = müşteri sana borçlu (alacağın), Negatif = sen müşteriye borçlusun
$piyasaAlacagi = 0;
$sanaBorcluCariler = 0;  // pozitif bakiye toplamı (alacağın)
$sanaAlacakliCariler = 0; // negatif bakiye toplamı (borcunuz)
try {
    $r = $db->query("
        SELECT
            COALESCE(SUM(CASE WHEN bakiye > 0 THEN bakiye ELSE 0 END), 0) as sana_borclu,
            COALESCE(SUM(CASE WHEN bakiye < 0 THEN ABS(bakiye) ELSE 0 END), 0) as sana_alacakli
        FROM `cariler`
        WHERE is_active=1
    ")->fetch();
    $sanaBorcluCariler = (float)($r['sana_borclu'] ?? 0);
    $sanaAlacakliCariler = (float)($r['sana_alacakli'] ?? 0);
    $piyasaAlacagi = $sanaBorcluCariler - $sanaAlacakliCariler;
} catch (Exception $e) {}

// Eski değişken adları uyumluluğu için (aşağıda kullanılıyorsa kırılmasın)
$totalBorc = $totalSatis;
$totalAlacak = $totalTahsilat;
$genelBakiye = $piyasaAlacagi;

$totalUrun = $db->query("SELECT COUNT(*) FROM `stok` WHERE `is_active`=1")->fetchColumn();
$totalFatura = $db->query("SELECT COUNT(*) FROM `faturalar`")->fetchColumn();
$stokDeger = $db->query("SELECT COALESCE(SUM(`miktar` * `satis_fiyat`),0) FROM `stok` WHERE `is_active`=1")->fetchColumn();
// Stok maliyet toplamı ve potansiyel kâr
$stokMaliyet = $db->query("SELECT COALESCE(SUM(`miktar` * `alis_fiyat`),0) FROM `stok` WHERE `is_active`=1")->fetchColumn();
$stokPotansiyelKar = $stokDeger - $stokMaliyet;
$stokKarYuzde = $stokMaliyet > 0 ? ($stokPotansiyelKar / $stokMaliyet) * 100 : 0;

$kritikStok = $db->query("SELECT COUNT(*) FROM `stok` WHERE `is_active`=1 AND `miktar` <= `min_miktar`")->fetchColumn();

// YENİ: Gerçekleşen satışların maliyeti + kar (aktif satış fişlerinden)
$gercekSatis = 0; $gercekMaliyet = 0; $gercekKar = 0;
try {
    // Aktif satış fişi kalemlerini stok maliyeti ile eşleştir
    $r = $db->query("
        SELECT
            COALESCE(SUM(sk.toplam), 0) as satis,
            COALESCE(SUM(sk.miktar * sk.alis_fiyat), 0) as maliyet
        FROM `satis_fis_kalemler` sk
        JOIN `satis_fisleri` sf ON sk.fis_id = sf.id
        WHERE sf.durum = 'aktif' AND sk.stok_id IS NOT NULL
    ")->fetch();
    $gercekSatis = (float)($r['satis'] ?? 0);
    $gercekMaliyet = (float)($r['maliyet'] ?? 0);
    $gercekKar = $gercekSatis - $gercekMaliyet;
} catch (Exception $e) {}
$gercekKarYuzde = $gercekSatis > 0 ? ($gercekKar / $gercekSatis) * 100 : 0;

// Kasa toplamları
$kasaToplam = ['nakit'=>0,'banka'=>0,'pos'=>0,'all'=>0];
try {
    $rows = $db->query("SELECT `tip`, COALESCE(SUM(`bakiye`),0) AS top FROM `kasalar` WHERE `is_active`=1 GROUP BY `tip`")->fetchAll();
    foreach ($rows as $r) {
        $kasaToplam[$r['tip']] = (float)$r['top'];
        $kasaToplam['all'] += (float)$r['top'];
    }
} catch (Exception $e) {}

$sonHareketler = $db->query("
    SELECT h.*, c.ad as cari_ad, c.kod as cari_kod 
    FROM `hareketler` h 
    JOIN `cariler` c ON h.cari_id = c.id 
    ORDER BY h.tarih DESC, h.id DESC 
    LIMIT 5
")->fetchAll();

$sonFaturalar = $db->query("
    SELECT f.*, c.ad as cari_ad, c.kod as cari_kod 
    FROM `faturalar` f 
    JOIN `cariler` c ON f.cari_id = c.id 
    ORDER BY f.created_at DESC 
    LIMIT 5
")->fetchAll();

$kritikUrunler = $db->query("
    SELECT s.*, sk.ad as kategori_ad 
    FROM `stok` s 
    LEFT JOIN `stok_kategoriler` sk ON s.kategori_id = sk.id 
    WHERE s.is_active=1 AND s.miktar <= s.min_miktar 
    ORDER BY s.miktar ASC 
    LIMIT 10
")->fetchAll();

// Vadesi geçmiş alacaklar (satış fişleri + faturalar)
$vadesiGecmis = [];
$vadesiGecmisToplam = 0;
try {
    $bugun = date('Y-m-d');

    /**
     * MANTIK DÜZELTMESİ:
     * Eski hata: Fiş vadesi geçmiş VE cari bakiye > 0 → listele
     * Sorun: Cari eski borcunu ödemiş olabilir ama yeni satıştan bakiye > 0.
     *        Eski ödenmiş fişler yine listeleniyordu.
     *
     * Yeni mantık (cari bazlı):
     * 1. Her cari için toplam vadesi geçmiş fiş tutarı bul
     * 2. Cari'nin toplam gerçek bakiyesini al
     * 3. Eğer bakiye < vadesi geçmiş toplamı ise fark ödenmiş demek
     * 4. Ödenmiş cariler listelenmez (cari bakiye <= 0 olanları filtrele)
     * 5. Kısmi ödeme yapmış cariler için gerçek borç kadar göster
     */

    // Satış fişleri — vade tarihi geçmiş açık hesap
    $st1 = $db->prepare("
        SELECT 'satis_fis' AS tur, f.id, f.fis_no AS belge_no, f.tarih, f.vade_tarihi, f.genel_toplam,
               c.id AS cari_id, c.kod AS cari_kod, c.ad AS cari_ad, c.telefon AS cari_tel,
               c.bakiye AS cari_bakiye,
               DATEDIFF(?, f.vade_tarihi) AS gecikme_gun
        FROM `satis_fisleri` f
        JOIN `cariler` c ON f.cari_id = c.id
        WHERE f.durum = 'aktif'
          AND f.odeme_tipi = 'acik_hesap'
          AND f.vade_tarihi IS NOT NULL
          AND f.vade_tarihi < ?
          AND c.bakiye > 0
        ORDER BY f.vade_tarihi ASC
    ");
    $st1->execute([$bugun, $bugun]);
    $tumFisler = $st1->fetchAll();

    // Faturalar — vade tarihi geçmiş
    $st2 = $db->prepare("
        SELECT 'fatura' AS tur, f.id, f.fatura_no AS belge_no, f.tarih, f.vade_tarihi, f.genel_toplam,
               c.id AS cari_id, c.kod AS cari_kod, c.ad AS cari_ad, c.telefon AS cari_tel,
               c.bakiye AS cari_bakiye,
               DATEDIFF(?, f.vade_tarihi) AS gecikme_gun
        FROM `faturalar` f
        JOIN `cariler` c ON f.cari_id = c.id
        WHERE f.durum = 'aktif'
          AND f.vade_tarihi IS NOT NULL
          AND f.vade_tarihi < ?
          AND f.fatura_tipi = 'satis'
          AND c.bakiye > 0
        ORDER BY f.vade_tarihi ASC
    ");
    $st2->execute([$bugun, $bugun]);
    $tumFisler = array_merge($tumFisler, $st2->fetchAll());

    // Cari bazlı gruplama: her carinin toplam vadesi geçmiş tutarı
    $cariBazliGrup = [];
    foreach ($tumFisler as $f) {
        $cid = $f['cari_id'];
        if (!isset($cariBazliGrup[$cid])) {
            $cariBazliGrup[$cid] = [
                'bakiye' => (float)$f['cari_bakiye'],
                'toplam_vadesi_gecmis' => 0,
                'fisler' => [],
            ];
        }
        $cariBazliGrup[$cid]['toplam_vadesi_gecmis'] += (float)$f['genel_toplam'];
        $cariBazliGrup[$cid]['fisler'][] = $f;
    }

    // Her cari için:
    // - Eğer bakiye <= 0 → hepsi ödenmiş → listeleme
    // - Eğer bakiye >= vadesi geçmiş toplamı → hepsi hala borçlu → hepsini göster
    // - Eğer bakiye < vadesi geçmiş toplamı → kısmen ödenmiş → sadece bakiye tutarı kadar göster
    foreach ($cariBazliGrup as $cid => $grup) {
        $bakiye = $grup['bakiye'];
        $toplam = $grup['toplam_vadesi_gecmis'];

        if ($bakiye <= 0) continue; // Tamamen ödenmiş — atla

        // Fişleri en eskiden yeniye sırala (FIFO: en eski borç önce kapatılmış varsayılır)
        usort($grup['fisler'], function($a, $b) {
            return strtotime($a['vade_tarihi']) - strtotime($b['vade_tarihi']);
        });

        if ($bakiye >= $toplam) {
            // Hepsi borçlu
            $vadesiGecmis = array_merge($vadesiGecmis, $grup['fisler']);
            $vadesiGecmisToplam += $toplam;
        } else {
            // Kısmen ödenmiş — bakiye kadar olan (en yeni) fişleri göster
            // Yani en eski fişler ödenmiş kabul edilir, yenilerini göster
            $kalan = $bakiye;
            $gosterilecek = [];
            // Sondan (en yeni) başlayarak bakiye kadar topla
            $fislerTers = array_reverse($grup['fisler']);
            foreach ($fislerTers as $f) {
                if ($kalan <= 0) break;
                $tutar = (float)$f['genel_toplam'];
                if ($tutar <= $kalan) {
                    $gosterilecek[] = $f;
                    $kalan -= $tutar;
                } else {
                    // Bu fişin sadece bir kısmı borçlu
                    $f['genel_toplam'] = $kalan;
                    $f['kismi'] = true;
                    $gosterilecek[] = $f;
                    $kalan = 0;
                }
            }
            $vadesiGecmis = array_merge($vadesiGecmis, $gosterilecek);
            $vadesiGecmisToplam += $bakiye;
        }
    }

    // Gecikme gününe göre büyükten küçüğe sırala + max 50 kayıt
    usort($vadesiGecmis, function($a, $b) { return $b['gecikme_gun'] - $a['gecikme_gun']; });
    if (count($vadesiGecmis) > 50) {
        $vadesiGecmis = array_slice($vadesiGecmis, 0, 50);
    }
} catch (Exception $e) {
    $vadesiGecmis = [];
}

// Borç limiti aşan cariler
$limitAsanCariler = [];
try {
    $limitAsanCariler = $db->query("
        SELECT id, kod, ad, telefon, bakiye, borc_limiti,
               (bakiye - borc_limiti) AS asim
        FROM `cariler`
        WHERE is_active = 1
          AND borc_limiti > 0
          AND bakiye > borc_limiti
        ORDER BY (bakiye - borc_limiti) DESC
        LIMIT 10
    ")->fetchAll();
} catch (Exception $e) {
    $limitAsanCariler = [];
}
?>

<!-- HIZLI ERİŞİM BARI -->
<style>
    .quick-actions-grid {
        display: grid;
        grid-template-columns: repeat(8, 1fr);
        gap: 8px;
    }
    .quick-tile {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 10px 4px;
        border-radius: 10px;
        text-decoration: none;
        color: #fff;
        transition: background .15s, transform .15s;
    }
    .quick-tile:hover, .quick-tile:focus {
        background: rgba(255,255,255,.14);
        color: #fff;
        transform: translateY(-2px);
    }
    .quick-tile-icon {
        width: 38px;
        height: 38px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 15px;
        box-shadow: 0 2px 6px rgba(0,0,0,.25);
    }
    .quick-tile-label {
        font-size: 12px;
        font-weight: 600;
        text-align: center;
        line-height: 1.15;
    }
    @media (max-width: 768px) {
        .quick-actions-grid { grid-template-columns: repeat(4, 1fr); gap: 6px; }
        .quick-tile { padding: 8px 2px; }
        .quick-tile-icon { width: 34px; height: 34px; font-size: 14px; }
        .quick-tile-label { font-size: 10.5px; }
    }
    @media (max-width: 420px) {
        .quick-actions-grid { grid-template-columns: repeat(3, 1fr); }
    }
</style>
<div class="card mb-4 shadow-sm border-0" style="background:linear-gradient(135deg, #1e3a5f 0%, #2c5282 100%);">
    <div class="card-body py-3">
        <div class="text-white mb-2">
            <h5 class="mb-0"><i class="fas fa-bolt"></i> Hızlı İşlemler</h5>
        </div>
        <div class="quick-actions-grid">
            <a href="<?= url('satis_fis_olustur') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#198754;"><i class="fas fa-cash-register"></i></span>
                <span class="quick-tile-label">Satış Fişi</span>
            </a>
            <a href="<?= url('mobil_pos') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#0d6efd;"><i class="fas fa-mobile-alt"></i></span>
                <span class="quick-tile-label">Mobil POS</span>
            </a>
            <a href="<?= url('fiyat_sorgula') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#17a2b8;"><i class="fas fa-search-dollar"></i></span>
                <span class="quick-tile-label">Fiyat Sorgula</span>
            </a>
            <a href="<?= url('fatura_olustur') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#6f42c1;"><i class="fas fa-file-invoice"></i></span>
                <span class="quick-tile-label">Fatura</span>
            </a>
            <a href="<?= url('kasa_tahsilat') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#fd7e14;"><i class="fas fa-hand-holding-usd"></i></span>
                <span class="quick-tile-label">Tahsilat</span>
            </a>
            <a href="<?= url('kasa_tediye') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#dc3545;"><i class="fas fa-money-bill-wave"></i></span>
                <span class="quick-tile-label">Ödeme</span>
            </a>
            <a href="<?= url('ekstre') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#20c997;"><i class="fas fa-file-alt"></i></span>
                <span class="quick-tile-label">Ekstre</span>
            </a>
            <a href="<?= url('ciro_raporu') ?>" class="quick-tile">
                <span class="quick-tile-icon" style="background:#495057;"><i class="fas fa-chart-line"></i></span>
                <span class="quick-tile-label">Ciro</span>
            </a>
        </div>
    </div>
</div>

<!-- İstatistik Kartları -->
<div class="row mb-4">
    <div class="col-md-3 mb-3">
        <div class="card stat-card bg-primary text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6>Toplam Cari</h6>
                        <h2><?= $totalCari ?></h2>
                    </div>
                    <i class="fas fa-users fa-2x opacity-50 align-self-center"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <div class="card stat-card bg-success text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6>Toplam Ürün</h6>
                        <h2><?= $totalUrun ?></h2>
                    </div>
                    <i class="fas fa-boxes-stacked fa-2x opacity-50 align-self-center"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <div class="card stat-card bg-info text-white">
            <div class="card-body">
                <div class="d-flex justify-content-between">
                    <div>
                        <h6>Toplam Fatura</h6>
                        <h2><?= $totalFatura ?></h2>
                    </div>
                    <i class="fas fa-file-invoice fa-2x opacity-50 align-self-center"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-3 mb-3">
        <a href="<?= url('stok_rapor', ['tab'=>'kritik']) ?>" class="text-decoration-none">
            <div class="card stat-card <?= $kritikStok > 0 ? 'bg-danger' : 'bg-secondary' ?> text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h6>Kritik Stok</h6>
                            <h2><?= $kritikStok ?></h2>
                        </div>
                        <i class="fas fa-exclamation-triangle fa-2x opacity-50 align-self-center"></i>
                    </div>
                </div>
            </div>
        </a>
    </div>
</div>

<?php
// === KREDİ KARTI ÖZET (yalnızca admin) ===
if (isAdmin() && function_exists('kkKartlarOzet')):
    try {
        $kkKartlar = kkKartlarOzet($db, true);
    } catch (Throwable $e) { $kkKartlar = []; }
    if ($kkKartlar):
        $kkTopBorc = 0; $kkGecikmis = 0; $kkYaklasan = 0; $kkDonemIci = 0;
        foreach ($kkKartlar as $kk) {
            $kkTopBorc   += max(0, $kk['ozet']['toplam_yukumluluk']);
            $kkDonemIci  += max(0, $kk['ozet']['guncel_borc']);
            if ($kk['ozet']['gecikmis']) $kkGecikmis++;
            elseif ($kk['ozet']['yaklasan']) $kkYaklasan++;
        }
?>
<div class="row mb-4">
    <div class="col-md-3 mb-3">
        <a href="<?= url('kredi_kartlari') ?>" class="text-decoration-none">
            <div class="card stat-card bg-dark text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div><h6>💳 Kredi Kartı Borcu</h6><h3><?= formatMoney($kkTopBorc) ?> ₺</h3>
                            <small style="opacity:.8;">Güncel dönem: <?= formatMoney($kkDonemIci) ?> ₺</small></div>
                        <i class="fas fa-credit-card fa-2x opacity-50 align-self-center"></i>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <?php if ($kkGecikmis > 0): ?>
    <div class="col-md-3 mb-3">
        <a href="<?= url('kk_rapor') ?>" class="text-decoration-none">
            <div class="card stat-card bg-danger text-white"><div class="card-body"><div class="d-flex justify-content-between">
                <div><h6>Geciken Kart Ödemesi</h6><h2><?= $kkGecikmis ?></h2></div>
                <i class="fas fa-exclamation-circle fa-2x opacity-50 align-self-center"></i>
            </div></div></div>
        </a>
    </div>
    <?php endif; ?>
    <?php if ($kkYaklasan > 0): ?>
    <div class="col-md-3 mb-3">
        <a href="<?= url('kk_rapor') ?>" class="text-decoration-none">
            <div class="card stat-card bg-warning text-dark"><div class="card-body"><div class="d-flex justify-content-between">
                <div><h6>Son Ödemesi Yaklaşan</h6><h2><?= $kkYaklasan ?></h2></div>
                <i class="fas fa-clock fa-2x opacity-50 align-self-center"></i>
            </div></div></div>
        </a>
    </div>
    <?php endif; ?>
</div>
<?php endif; endif; ?>

<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="card stat-card bg-danger text-white">
            <div class="card-body text-center">
                <h6>💰 Toplam Satış (Ciro)</h6>
                <h3><?= formatMoney($totalSatis) ?> ₺</h3>
                <small class="d-block mt-1" style="opacity:0.85;">
                    <i class="fas fa-info-circle"></i> Satış Fişi + Fatura (iade hariç)
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <div class="card stat-card bg-success text-white">
            <div class="card-body text-center">
                <h6>💵 Toplam Tahsilat</h6>
                <h3><?= formatMoney($totalTahsilat) ?> ₺</h3>
                <small class="d-block mt-1" style="opacity:0.85;">
                    <i class="fas fa-info-circle"></i> Kasa/banka giren para
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <?php
        $piyasaRenk = $piyasaAlacagi >= 0 ? 'success' : 'danger';
        $piyasaIkon = $piyasaAlacagi >= 0 ? 'hand-holding-usd' : 'exclamation-triangle';
        ?>
        <div class="card stat-card bg-<?= $piyasaRenk ?> text-white">
            <div class="card-body text-center">
                <h6><i class="fas fa-<?= $piyasaIkon ?>"></i> Piyasa Alacağı</h6>
                <h3><?= formatMoney(abs($piyasaAlacagi)) ?> ₺</h3>
                <small class="d-block mt-1" style="opacity:0.9;">
                    <?php if ($piyasaAlacagi > 0): ?>
                        Müşterilerden alacağın var
                    <?php elseif ($piyasaAlacagi < 0): ?>
                        <strong>⚠️ Müşterilere borçlusun!</strong>
                    <?php else: ?>
                        Sıfır bakiye
                    <?php endif; ?>
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <div class="card stat-card bg-warning text-dark">
            <div class="card-body text-center">
                <h6>Stok Değeri (Satış)</h6>
                <h3><?= formatMoney($stokDeger) ?> ₺</h3>
                <small class="text-muted d-block mt-1">
                    <i class="fas fa-shopping-basket"></i> Depodaki ürünler tam satılırsa
                </small>
            </div>
        </div>
    </div>
</div>

<!-- FİNANSAL ŞEFFAFLIK PANELİ (sadece admin, tıklayınca açılır) -->
<?php if (isAdmin() && ($totalSatis > 0 || $totalTahsilat > 0)): ?>
<div class="row mb-3">
    <div class="col-md-12">
        <div class="card border-info">
            <div class="card-header bg-info text-white py-2 d-flex justify-content-between align-items-center" style="cursor:pointer;" onclick="var d=document.getElementById('finansalDetay'); d.classList.toggle('d-none'); this.querySelector('.fa-chevron-down').classList.toggle('rotated');">
                <h6 class="mb-0"><i class="fas fa-calculator"></i> Finansal Rakamların Detayı — Şeffaflık Paneli (tıkla)</h6>
                <i class="fas fa-chevron-down" style="transition:transform 0.3s;"></i>
            </div>
            <div class="card-body d-none" id="finansalDetay">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="p-3 rounded border-start border-4 border-danger" style="background:#fff5f5;">
                            <h6 class="text-danger mb-2"><i class="fas fa-cash-register"></i> Satış (Ciro) — <?= formatMoney($totalSatis) ?> ₺</h6>
                            <table class="table table-sm mb-0" style="font-size:13px;">
                                <tr>
                                    <td>Satış Fişleri (aktif)</td>
                                    <td class="text-end fw-bold"><?= formatMoney($satisFisleri ?? 0) ?> ₺</td>
                                </tr>
                                <tr>
                                    <td>Satış Faturaları (aktif)</td>
                                    <td class="text-end fw-bold"><?= formatMoney($satisFaturalari ?? 0) ?> ₺</td>
                                </tr>
                                <?php if (($satisIadeleri ?? 0) > 0): ?>
                                <tr class="text-muted">
                                    <td>− Satış İadeleri</td>
                                    <td class="text-end fw-bold">-<?= formatMoney($satisIadeleri) ?> ₺</td>
                                </tr>
                                <?php endif; ?>
                                <tr class="table-danger">
                                    <td><strong>Net Ciro</strong></td>
                                    <td class="text-end fw-bold"><?= formatMoney($totalSatis) ?> ₺</td>
                                </tr>
                            </table>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 rounded border-start border-4 border-success" style="background:#f0fdf4;">
                            <h6 class="text-success mb-2"><i class="fas fa-piggy-bank"></i> Tahsilat — <?= formatMoney($totalTahsilat) ?> ₺</h6>
                            <table class="table table-sm mb-0" style="font-size:13px;">
                                <tr>
                                    <td>💵 Nakit Kasa</td>
                                    <td class="text-end fw-bold text-success"><?= formatMoney($tahsilatKirilim['nakit']) ?> ₺</td>
                                </tr>
                                <tr>
                                    <td>🏦 Banka Havale</td>
                                    <td class="text-end fw-bold text-primary"><?= formatMoney($tahsilatKirilim['banka']) ?> ₺</td>
                                </tr>
                                <tr>
                                    <td>💳 POS / Kart</td>
                                    <td class="text-end fw-bold text-warning"><?= formatMoney($tahsilatKirilim['pos']) ?> ₺</td>
                                </tr>
                                <tr class="table-success">
                                    <td><strong>Toplam Tahsilat</strong></td>
                                    <td class="text-end fw-bold"><?= formatMoney($totalTahsilat) ?> ₺</td>
                                </tr>
                                <tr class="text-muted">
                                    <td>Ödemeler (çıkan para)</td>
                                    <td class="text-end fw-bold text-danger">-<?= formatMoney($totalOdeme) ?> ₺</td>
                                </tr>
                                <tr class="table-secondary">
                                    <td><strong>Net Nakit Akışı</strong></td>
                                    <td class="text-end fw-bold"><?= formatMoney($totalTahsilat - $totalOdeme) ?> ₺</td>
                                </tr>
                            </table>
                        </div>
                    </div>
                    <div class="col-md-12">
                        <div class="p-3 rounded border-start border-4 border-<?= $piyasaAlacagi >= 0 ? 'success' : 'danger' ?>" style="background:#f8f9fa;">
                            <h6 class="mb-2"><i class="fas fa-balance-scale"></i> Piyasa Bakiye Durumu</h6>
                            <div class="row text-center">
                                <div class="col-md-4">
                                    <small class="text-muted d-block">Sana Borçlu Cariler</small>
                                    <h5 class="text-success"><?= formatMoney($sanaBorcluCariler) ?> ₺</h5>
                                </div>
                                <div class="col-md-4">
                                    <small class="text-muted d-block">Sen Borçlu Olduğun Cariler</small>
                                    <h5 class="text-danger"><?= formatMoney($sanaAlacakliCariler) ?> ₺</h5>
                                </div>
                                <div class="col-md-4">
                                    <small class="text-muted d-block">Net Durum</small>
                                    <h5 class="<?= $piyasaAlacagi >= 0 ? 'text-success' : 'text-danger' ?>">
                                        <?= ($piyasaAlacagi >= 0 ? '+' : '') . formatMoney($piyasaAlacagi) ?> ₺
                                    </h5>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="alert alert-info mt-3 mb-0" style="font-size:12px;">
                    <i class="fas fa-lightbulb"></i>
                    <strong>Formül Açıklaması:</strong>
                    <strong>Toplam Satış</strong> = Aktif Satış Fişleri + Aktif Satış Faturaları − İadeler.
                    <strong>Toplam Tahsilat</strong> = Kasa'ya giren "Tahsilat" tipi işlemler.
                    <strong>Piyasa Alacağı</strong> = Aktif carilerin bakiye toplamı (pozitif=alacak, negatif=borç).
                    <br><i class="fas fa-check-circle text-success"></i>
                    <strong>Eski hatalı yöntem:</strong> hareketler tablosundan SUM(borc)/SUM(alacak) alıyordu → nakit satışlar hem borç hem alacak olarak yazıldığından rakam ~2 kat şişiyordu.
                    <strong>Yeni yöntem:</strong> her belge tipi kendi kaynağından okunur → gerçek rakam.
                </div>
            </div>
        </div>
    </div>
</div>
<style>.rotated { transform: rotate(180deg); }</style>
<?php endif; ?>

<!-- ============ KAR ANALIZI ============ -->
<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="card stat-card border-warning" style="background:#fff8e1;">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-coins"></i> Stok Maliyeti</h6>
                <h3 class="text-warning"><?= formatMoney($stokMaliyet) ?> ₺</h3>
                <small class="text-muted d-block mt-1">
                    Depodaki ürünlerin alış tutarı
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <div class="card stat-card border-success" style="background:#e8f5e9;">
            <div class="card-body text-center">
                <h6 class="text-muted"><i class="fas fa-chart-line"></i> Potansiyel Kâr</h6>
                <h3 class="text-success"><?= formatMoney($stokPotansiyelKar) ?> ₺</h3>
                <small class="text-muted d-block mt-1">
                    <span class="badge bg-success">%<?= number_format($stokKarYuzde, 1) ?></span>
                    marj (depoda tam satış varsayımı)
                </small>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <a href="<?= url('ciro_raporu') ?>" class="text-decoration-none">
            <div class="card stat-card border-info" style="background:#e3f2fd;">
                <div class="card-body text-center">
                    <h6 class="text-muted"><i class="fas fa-hand-holding-usd"></i> Gerçekleşen Kâr</h6>
                    <h3 class="text-info"><?= formatMoney($gercekKar) ?> ₺</h3>
                    <small class="text-muted d-block mt-1">
                        <span class="badge bg-info">%<?= number_format($gercekKarYuzde, 1) ?></span>
                        satılan ürünlerin toplam kârı
                    </small>
                </div>
            </div>
        </a>
    </div>

<!-- Kasa Toplamları -->
<div class="row mb-4">
    <div class="col-md-3 col-6 mb-3">
        <a href="<?= url('kasalar') ?>" class="text-decoration-none">
            <div class="card stat-card text-bg-success">
                <div class="card-body text-center">
                    <h6><i class="fas fa-money-bill-wave"></i> Nakit Kasa</h6>
                    <h4 class="mb-0"><?= formatMoney($kasaToplam['nakit']) ?> ₺</h4>
                </div>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6 mb-3">
        <a href="<?= url('kasalar') ?>" class="text-decoration-none">
            <div class="card stat-card text-bg-primary">
                <div class="card-body text-center">
                    <h6><i class="fas fa-university"></i> Banka Hesapları</h6>
                    <h4 class="mb-0"><?= formatMoney($kasaToplam['banka']) ?> ₺</h4>
                </div>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6 mb-3">
        <a href="<?= url('kasalar') ?>" class="text-decoration-none">
            <div class="card stat-card text-bg-warning">
                <div class="card-body text-center">
                    <h6><i class="fas fa-credit-card"></i> POS</h6>
                    <h4 class="mb-0"><?= formatMoney($kasaToplam['pos']) ?> ₺</h4>
                </div>
            </div>
        </a>
    </div>
    <div class="col-md-3 col-6 mb-3">
        <a href="<?= url('kasalar') ?>" class="text-decoration-none">
            <div class="card stat-card text-bg-dark">
                <div class="card-body text-center">
                    <h6><i class="fas fa-wallet"></i> KASA TOPLAM</h6>
                    <h4 class="mb-0"><?= formatMoney($kasaToplam['all']) ?> ₺</h4>
                </div>
            </div>
        </a>
    </div>
</div>

<div class="row">
    <!-- Son Faturalar -->
    <div class="col-md-6 mb-4">
        <div class="card">
            <div class="card-header bg-white d-flex justify-content-between">
                <h6 class="mb-0"><i class="fas fa-file-invoice"></i> Son Faturalar</h6>
                <a href="<?= url('faturalar') ?>" class="btn btn-sm btn-outline-primary">Tümü</a>
            </div>
            <div class="card-body p-0">
                <?php if ($sonFaturalar): ?>
                <table class="table table-sm mb-0">
                    <?php foreach ($sonFaturalar as $f): ?>
                    <tr>
                        <td>
                            <a href="<?= url('fatura_goruntule', ['id' => $f['id']]) ?>"><?= $f['fatura_no'] ?></a>
                        </td>
                        <td><?= htmlspecialchars($f['cari_ad']) ?></td>
                        <td class="text-end"><strong><?= formatMoney($f['genel_toplam']) ?> ₺</strong></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php else: ?>
                <p class="text-muted text-center py-3">Fatura yok</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Kritik Stok Uyarıları -->
    <div class="col-md-6 mb-4">
        <div class="card">
            <div class="card-header bg-white d-flex justify-content-between">
                <h6 class="mb-0"><i class="fas fa-exclamation-triangle text-danger"></i> Kritik Stok</h6>
                <a href="<?= url('stok') ?>" class="btn btn-sm btn-outline-danger">Tümü</a>
            </div>
            <div class="card-body p-0">
                <?php if ($kritikUrunler): ?>
                <table class="table table-sm mb-0">
                    <?php foreach ($kritikUrunler as $u): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($u['kod']) ?></strong></td>
                        <td><?= htmlspecialchars($u['ad']) ?></td>
                        <td class="text-end text-danger"><strong><?= $u['miktar'] ?> / <?= $u['min_miktar'] ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php else: ?>
                <p class="text-success text-center py-3"><i class="fas fa-check-circle"></i> Kritik stok yok</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Son Hareketler -->
<div class="card">
    <div class="card-header bg-white">
        <h6 class="mb-0"><i class="fas fa-clock"></i> Son Hareketler</h6>
    </div>
    <div class="card-body">
        <?php if ($sonHareketler): ?>
        <table class="table table-hover table-sm">
            <thead class="table-light">
                <tr><th>Tarih</th><th>Cari</th><th>Belge</th><th>Açıklama</th><th class="text-end">Borç</th><th class="text-end">Alacak</th></tr>
            </thead>
            <tbody>
                <?php foreach ($sonHareketler as $h): ?>
                <tr>
                    <td><?= date('d.m.Y', strtotime($h['tarih'])) ?></td>
                    <td><?= htmlspecialchars($h['cari_kod'] . ' - ' . $h['cari_ad']) ?></td>
                    <td><span class="badge bg-secondary"><?= $h['belge_tipi'] ?></span></td>
                    <td><?= htmlspecialchars($h['aciklama'] ?? '-') ?></td>
                    <td class="text-end text-danger"><?= $h['borc'] > 0 ? formatMoney($h['borc']) : '-' ?></td>
                    <td class="text-end text-success"><?= $h['alacak'] > 0 ? formatMoney($h['alacak']) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p class="text-muted text-center">Henüz hareket yok</p>
        <?php endif; ?>
    </div>
</div>

<!-- ============================================ -->
<!-- ALACAK TAKİP UYARILARI                       -->
<!-- ============================================ -->
<?php if (!empty($vadesiGecmis) || !empty($limitAsanCariler)): ?>
<div class="row mt-4">
    <?php if (!empty($vadesiGecmis)): ?>
    <div class="col-lg-7 mb-3">
        <div class="card border-danger">
            <div class="card-header bg-danger text-white d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="fas fa-exclamation-triangle"></i> Vadesi Geçmiş Alacaklar</h6>
                <div>
                    <a href="<?= url('toplu_whatsapp', ['tip' => 'vadesi_gecmis']) ?>" class="btn btn-sm btn-light me-2" title="Toplu WhatsApp bildirim">
                        <i class="fas fa-comment-dots"></i> Tümüne Bildir
                    </a>
                    <span class="badge bg-light text-danger fw-bold">
                        <?= count($vadesiGecmis) ?> belge — <?= formatMoney($vadesiGecmisToplam) ?> ₺
                    </span>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 350px; overflow-y: auto;">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Cari</th>
                                <th>Belge</th>
                                <th>Vade</th>
                                <th class="text-center">Gecikme</th>
                                <th class="text-end">Tutar</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($vadesiGecmis as $vg): ?>
                            <?php
                            $belgeUrl = $vg['tur'] === 'satis_fis'
                                ? url('satis_fis_goruntule', ['id' => $vg['id']])
                                : url('fatura_goruntule', ['id' => $vg['id']]);
                            $gecikme = (int)$vg['gecikme_gun'];
                            // Renk: 30+ kırmızı, 15+ turuncu, 1-14 sarı (mavi kaldırıldı - hepsi vadesi geçmiş!)
                            $gecikmeRenk = $gecikme >= 30 ? 'danger' : ($gecikme >= 15 ? 'warning' : 'warning text-dark');
                            $kismiFis = !empty($vg['kismi']);
                            ?>
                            <tr>
                                <td>
                                    <a href="<?= url('ekstre', ['cari_id' => $vg['cari_id']]) ?>" class="text-decoration-none">
                                        <strong><?= htmlspecialchars($vg['cari_ad']) ?></strong>
                                    </a>
                                    <?php if (!empty($vg['cari_tel'])): ?>
                                        <small class="d-block text-muted"><i class="fas fa-phone"></i> <?= htmlspecialchars($vg['cari_tel']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= $belgeUrl ?>" class="text-decoration-none" title="Belgeyi aç">
                                        <?= htmlspecialchars($vg['belge_no']) ?>
                                    </a>
                                    <?php if ($kismiFis): ?>
                                        <small class="badge bg-info text-white ms-1" title="Bu fişin bir kısmı ödenmiş, kalan borç">Kısmi</small>
                                    <?php endif; ?>
                                </td>
                                <td><?= date('d.m.Y', strtotime($vg['vade_tarihi'])) ?></td>
                                <td class="text-center">
                                    <span class="badge bg-<?= $gecikmeRenk ?>"><?= $gecikme ?> gün</span>
                                </td>
                                <td class="text-end text-danger fw-bold"><?= formatMoney($vg['genel_toplam']) ?> ₺</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($limitAsanCariler)): ?>
    <div class="col-lg-5 mb-3">
        <div class="card border-warning">
            <div class="card-header bg-warning text-dark d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="fas fa-credit-card"></i> Borç Limiti Aşan Cariler</h6>
                <span class="badge bg-dark"><?= count($limitAsanCariler) ?> cari</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 350px; overflow-y: auto;">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Cari</th>
                                <th class="text-end">Bakiye / Limit</th>
                                <th class="text-end">Aşım</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($limitAsanCariler as $la): ?>
                            <tr>
                                <td>
                                    <a href="<?= url('ekstre', ['cari_id' => $la['id']]) ?>" class="text-decoration-none">
                                        <strong><?= htmlspecialchars($la['ad']) ?></strong>
                                    </a>
                                    <?php if (!empty($la['telefon'])): ?>
                                        <small class="d-block text-muted"><i class="fas fa-phone"></i> <?= htmlspecialchars($la['telefon']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <strong><?= formatMoney($la['bakiye']) ?></strong>
                                    <small class="d-block text-muted">/ <?= formatMoney($la['borc_limiti']) ?> ₺</small>
                                </td>
                                <td class="text-end text-danger fw-bold">+<?= formatMoney($la['asim']) ?> ₺</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>