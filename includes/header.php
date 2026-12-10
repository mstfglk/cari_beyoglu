<?php
if (!defined('APP_LOADED')) {
    http_response_code(403);
    die('Doğrudan erişim yasak.');
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= SITE_NAME ?></title>
    <?php
    // BASE_HREF — pretty URL'lerle bile asset'ler doğru yüklensin
    $_basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/';
    ?>
    <base href="<?= htmlspecialchars($_basePath) ?>">
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/fontawesome/all.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; font-size: 14px; }
        .sidebar {
            min-height: 100vh;
            background: linear-gradient(135deg, #1e3a5f, #2c5f8a);
            color: white;
            position: fixed;
            width: 250px;
            top: 0; left: 0;
            z-index: 100;
            overflow-y: auto;
            padding-bottom: 30px;
        }
        .sidebar .nav-link {
            color: rgba(255,255,255,0.85);
            padding: 9px 18px;
            border-radius: 8px;
            margin: 2px 10px;
            transition: all 0.2s;
            font-size: 13px;
            display: flex;
            align-items: center;
        }
        .sidebar .nav-link:hover, .sidebar .nav-link.active {
            background: rgba(255,255,255,0.15);
            color: white;
        }
        .sidebar .nav-link i { width: 22px; text-align: center; margin-right: 5px; }

        .menu-group { margin: 4px 0; }
        .menu-toggle {
            color: rgba(255,255,255,0.55);
            font-size: 11px;
            text-transform: uppercase;
            padding: 10px 20px 6px 20px;
            letter-spacing: 1px;
            cursor: pointer;
            user-select: none;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-top: 1px solid rgba(255,255,255,0.05);
        }
        .menu-toggle:hover { color: rgba(255,255,255,0.8); }
        .menu-toggle .fa-chevron-down {
            font-size: 9px;
            transition: transform 0.25s;
        }
        .menu-toggle.collapsed .fa-chevron-down { transform: rotate(-90deg); }
        .menu-items {
            max-height: 600px;
            overflow: hidden;
            transition: max-height 0.3s ease-out;
        }
        .menu-items.collapsed { max-height: 0 !important; }

        .main-content { margin-left: 250px; padding: 20px; }
        .brand-title {
            padding: 15px;
            font-size: 16px;
            font-weight: bold;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            text-align: center;
        }
        .stat-card { border: none; border-radius: 12px; transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); }
        .top-bar {
            background: white;
            padding: 15px 25px;
            margin: -20px -20px 20px -20px;
            border-bottom: 1px solid #e0e0e0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .user-menu .dropdown-toggle::after { display: none; }
        .user-avatar {
            width: 35px; height: 35px;
            border-radius: 50%;
            background: linear-gradient(135deg, #1e3a5f, #2c5f8a);
            color: white;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 14px;
        }
        @media print {
            .sidebar, .top-bar, .no-print { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; }
        }
        @media (max-width: 768px) {
            .sidebar { width: 100%; min-height: auto; position: relative; }
            .main-content { margin-left: 0; }
        }
    </style>
</head>
<body>

<?php
$cp = $currentPage ?? '';
$menuGroups = [
    'cari' => [
        'baslik' => 'Cari Yönetimi',
        'icon'   => 'fa-users',
        'sayfalar' => ['cariler','cari_ekle','cari_duzenle','cari_karti','hareketler','hareket_ekle','ekstre','toplu_whatsapp'],
        'links' => [
            ['cariler',      'fa-users',          'Cariler'],
            ['cari_ekle',    'fa-user-plus',      'Cari Ekle'],
            ['hareketler',   'fa-exchange-alt',   'Hareketler'],
            ['hareket_ekle', 'fa-plus-circle',    'Hareket Ekle'],
            ['ekstre',       'fa-file-alt',       'Ekstre'],
            ['toplu_whatsapp', 'fa-comment-dots',  'Toplu WhatsApp'],
        ],
    ],
    'fatura' => [
        'baslik' => 'Fatura & Satış',
        'icon'   => 'fa-file-invoice',
        'sayfalar' => ['faturalar','fatura_olustur','fatura_duzenle','fatura_goruntule','alis_fatura_ice_aktar','alis_fatura_ice_aktar_onay','satis_fisleri','satis_fis_olustur','satis_fis_goruntule','arac_gecmisi','ciro_raporu','kar_analiz','mobil_pos','fiyat_sorgula'],
        'links' => array_values(array_filter([
            ['faturalar',          'fa-file-invoice',     'Faturalar'],
            ['fatura_olustur',     'fa-file-medical',     'Fatura Oluştur'],
            isAdmin() ? ['alis_fatura_ice_aktar', 'fa-file-import', 'Alış Faturası İçe Aktar (XML)'] : null,
            ['satis_fisleri',      'fa-receipt',          'Satış Fişleri'],
            ['satis_fis_olustur',  'fa-cash-register',    'Satış Fişi Oluştur'],
            ['mobil_pos',          'fa-mobile-alt',       '📱 Mobil POS'],
            ['fiyat_sorgula',      'fa-search-dollar',    '🔍 Fiyat Sorgula'],
            ['arac_gecmisi',       'fa-car',              'Araç Servis Geçmişi'],
            ['ciro_raporu',        'fa-chart-line',       'Ciro Raporu'],
            ['kar_analiz',         'fa-chart-pie',        'Kâr Analizi 📊'],
        ])),
    ],
    'kasa' => [
        'baslik' => 'Kasa & Banka',
        'icon'   => 'fa-wallet',
        'sayfalar' => ['kasalar','kasa_ekle','kasa_duzenle','kasa_ekstre','kasa_tahsilat','kasa_tediye','kasa_virman','kasa_gelir','kasa_gider','kasa_hareket_goruntule'],
        'links' => [
            ['kasalar',        'fa-wallet',              'Kasalar'],
            ['kasa_tahsilat',  'fa-hand-holding-usd',    'Tahsilat'],
            ['kasa_tediye',    'fa-money-bill-wave',     'Tediye / Ödeme'],
            ['kasa_virman',    'fa-exchange-alt',        'Virman'],
            ['kasa_gelir',     'fa-arrow-down',          'Gelir Girişi'],
            ['kasa_gider',     'fa-arrow-up',            'Gider Çıkışı'],
        ],
    ],
    'teklif' => [
        'baslik' => 'Teklif & Sevk',
        'icon'   => 'fa-truck',
        'sayfalar' => ['teklifler','teklif_olustur','teklif_goruntule','sevkler','sevk_olustur','sevk_goruntule'],
        'links' => [
            ['teklifler',      'fa-file-signature',  'Teklifler'],
            ['teklif_olustur', 'fa-file-circle-plus','Teklif Oluştur'],
            ['sevkler',        'fa-truck',           'Sevk Fişleri'],
            ['sevk_olustur',   'fa-truck-loading',   'Sevk Fişi Oluştur'],
        ],
    ],
    'stok' => [
        'baslik' => 'Stok Yönetimi',
        'icon'   => 'fa-boxes-stacked',
        'sayfalar' => ['stok','stok_ekle','stok_duzenle','stok_hareketleri','stok_kategoriler','stok_rapor','siparis_onerisi','stok_sayim','stok_sayim_olustur','stok_sayim_duzenle','stok_sayim_goruntule','etiket_yazdir','urun_xml','toplu_fiyat_guncelle'],
        'links' => [
            ['stok',             'fa-boxes-stacked', 'Stok Listesi'],
            ['stok_ekle',        'fa-box-open',      'Ürün Ekle'],
            ['stok_kategoriler', 'fa-tags',          'Kategoriler'],
            ['stok_hareketleri', 'fa-dolly',         'Stok Hareketleri'],
            ['stok_rapor',       'fa-chart-line',    'Stok Raporu'],
            ['siparis_onerisi',  'fa-cart-plus',     'Sipariş Önerisi'],
            ['stok_sayim',       'fa-clipboard-check','Stok Sayımı'],
            ['toplu_fiyat_guncelle','fa-percent',     'Toplu Fiyat Güncelleme'],
            ['etiket_yazdir',    'fa-tags',          'Etiket Yazdır'],
            ['urun_xml',         'fa-file-code',     'XML Dışa Aktar'],
        ],
    ],
];

if (isAdmin()) {
    $menuGroups['kredi_karti'] = [
        'baslik' => 'Kredi Kartları',
        'icon'   => 'fa-credit-card',
        'sayfalar' => ['kredi_kartlari','kredi_karti_detay','kk_harcama_ekle','kk_harcama_duzenle','kk_harcamalar','kk_ekstre_goruntule','kk_rapor','kk_odeme_ekle','kk_odemeler'],
        'links' => [
            ['kredi_kartlari',  'fa-credit-card',    'Kartlar'],
            ['kk_harcama_ekle', 'fa-plus-circle',    'Harcama Ekle'],
            ['kk_harcamalar',   'fa-list',           'Harcamalar'],
            ['kk_odeme_ekle',   'fa-money-bill-wave','Ödeme Yap'],
            ['kk_odemeler',     'fa-money-check-alt','Ödemeler'],
            ['kk_rapor',        'fa-chart-pie',      'Kart Raporu'],
        ],
    ];

    $menuGroups['yonetim'] = [
        'baslik' => 'Yönetim',
        'icon'   => 'fa-users-cog',
        'sayfalar' => ['kullanicilar','kullanici_ekle','kullanici_duzenle','firma_ayarlari','arac_markalari','urun_markalari','fiyat_kademeleri','plasiyerler','plasiyer_rapor','plasiyer_odemeleri','diag','yedekleme','mukerrer_temizlik','pos_teshis'],
        'links' => [
            ['kullanicilar',    'fa-users-cog',      'Kullanıcılar'],
            ['kullanici_ekle',  'fa-user-plus',      'Kullanıcı Ekle'],
            ['firma_ayarlari',  'fa-building',       'Firma Ayarları'],
            ['arac_markalari',  'fa-car',            'Araç Markaları'],
            ['urun_markalari',  'fa-tag',            'Ürün Markaları'],
            ['fiyat_kademeleri','fa-layer-group',    'Fiyat Kademeleri'],
            ['plasiyerler',     'fa-user-tie',       'Plasiyerler'],
            ['plasiyer_rapor',  'fa-chart-line',     'Plasiyer Prim Raporu'],
            ['plasiyer_odemeleri','fa-receipt',      'Prim Ödemeleri'],
            ['diag',            'fa-stethoscope',    'Sistem Tanı'],
            ['yedekleme',       'fa-database',       'Yedekleme'],
            ['mukerrer_temizlik','fa-broom',        'Mükerrer Temizlik'],
            ['pos_teshis',      'fa-tools',          'POS/Tahsilat Teşhisi 🔧'],
        ],
    ];
}

$menuGroups['hesap'] = [
    'baslik' => 'Hesabım',
    'icon'   => 'fa-user-circle',
    'sayfalar' => ['profil','sifre_degistir'],
    'links' => [
        ['profil',          'fa-user-circle', 'Profilim'],
        ['sifre_degistir',  'fa-key',         'Şifre Değiştir'],
    ],
];
?>

<div class="sidebar d-none d-md-block">
    <div class="brand-title">
        <i class="fas fa-calculator"></i> <?= SITE_NAME ?>
    </div>
    <nav class="nav flex-column mt-2">
        <a class="nav-link <?= $cp === 'dashboard' ? 'active' : '' ?>" href="<?= url('dashboard') ?>">
            <i class="fas fa-home"></i> Ana Sayfa
        </a>

        <?php foreach ($menuGroups as $groupKey => $grup):
            $aktifGrup = in_array($cp, $grup['sayfalar'], true);
        ?>
        <div class="menu-group">
            <div class="menu-toggle <?= $aktifGrup ? '' : 'collapsed' ?>" data-target="grp-<?= $groupKey ?>">
                <span><i class="fas <?= $grup['icon'] ?> me-2"></i><?= $grup['baslik'] ?></span>
                <i class="fas fa-chevron-down"></i>
            </div>
            <div class="menu-items <?= $aktifGrup ? '' : 'collapsed' ?>" id="grp-<?= $groupKey ?>">
                <?php foreach ($grup['links'] as $lnk):
                    [$slug, $ico, $ad] = $lnk;
                    $aktif = ($cp === $slug);
                ?>
                <a class="nav-link <?= $aktif ? 'active' : '' ?>" href="<?= url($slug) ?>">
                    <i class="fas <?= $ico ?>"></i> <?= $ad ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <hr style="border-color: rgba(255,255,255,0.2); margin: 10px 15px;">
        <a class="nav-link" href="<?= appUrl('logout.php') ?>">
            <i class="fas fa-sign-out-alt"></i> Çıkış Yap
        </a>
    </nav>
</div>

<script>
document.querySelectorAll('.menu-toggle').forEach(function(t) {
    t.addEventListener('click', function() {
        var id = this.getAttribute('data-target');
        var box = document.getElementById(id);
        if (!box) return;
        var aktif = !this.classList.contains('collapsed');
        document.querySelectorAll('.menu-toggle').forEach(function(o) {
            o.classList.add('collapsed');
            var b = document.getElementById(o.getAttribute('data-target'));
            if (b) b.classList.add('collapsed');
        });
        if (!aktif) {
            this.classList.remove('collapsed');
            box.classList.remove('collapsed');
        }
    });
});
</script>

<div class="main-content">
    <div class="top-bar no-print">
        <h5 class="mb-0"><?= htmlspecialchars($pageTitle ?? 'Ana Sayfa') ?></h5>

        <div class="d-flex align-items-center gap-3">
            <?php
            // === KRİTİK STOK + VADESİ GEÇMİŞ BİLDİRİMİ ===
            try {
                $_bildirimDB = getDB();
                $_kritikSayi = (int)$_bildirimDB->query("SELECT COUNT(*) FROM `stok` WHERE `is_active`=1 AND `miktar` <= `min_miktar` AND `min_miktar` > 0")->fetchColumn();
                $_vadeliSayi = 0;
                try {
                    // ÖNEMLİ: JOIN ile carinin gerçekten borçlu olduğunu kontrol et
                    $_vadeliSayi += (int)$_bildirimDB->query("
                        SELECT COUNT(*) FROM `satis_fisleri` sf
                        JOIN `cariler` c ON sf.cari_id = c.id
                        WHERE sf.`durum`='aktif' AND sf.`vade_tarihi` < CURDATE()
                          AND sf.`vade_tarihi` IS NOT NULL AND sf.`odeme_tipi`='acik_hesap'
                          AND c.`bakiye` > 0
                    ")->fetchColumn();
                } catch (Exception $e) {}
                try {
                    $_vadeliSayi += (int)$_bildirimDB->query("
                        SELECT COUNT(*) FROM `faturalar` f
                        JOIN `cariler` c ON f.cari_id = c.id
                        WHERE f.`durum`='aktif' AND f.`vade_tarihi` < CURDATE()
                          AND f.`vade_tarihi` IS NOT NULL
                          AND c.`bakiye` > 0
                    ")->fetchColumn();
                } catch (Exception $e) {}

                // Kredi kartı: vadesi geçmiş ödemesi olan aktif kart sayısı (hafif tahmini sorgu; admin)
                $_kkGecikmis = 0;
                if (isAdmin()) {
                    try {
                        $_kkGecikmis = (int)$_bildirimDB->query("
                            SELECT COUNT(*) FROM `kk_kartlar` k WHERE k.`is_active`=1 AND (
                                COALESCE((SELECT SUM(t.tutar) FROM `kk_taksitler` t WHERE t.kart_id=k.id AND t.son_odeme_tarihi < CURDATE()),0)
                              + CASE WHEN k.devir_son_odeme IS NOT NULL AND k.devir_son_odeme < CURDATE() THEN k.devir_bakiye ELSE 0 END
                              - COALESCE((SELECT SUM(o.tutar) FROM `kk_odemeler` o WHERE o.kart_id=k.id),0)
                            ) > 0.01
                        ")->fetchColumn();
                    } catch (Exception $e) {}
                }

                $_totBildirim = $_kritikSayi + $_vadeliSayi + $_kkGecikmis;
            } catch (Exception $e) {
                $_totBildirim = 0; $_kritikSayi = 0; $_vadeliSayi = 0; $_kkGecikmis = 0;
            }
            ?>
            <?php if ($_totBildirim > 0): ?>
            <div class="dropdown">
                <a class="text-decoration-none position-relative" href="#" data-bs-toggle="dropdown" title="Bildirimler">
                    <i class="fas fa-bell text-warning" style="font-size:22px;"></i>
                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:10px;">
                        <?= $_totBildirim ?>
                    </span>
                </a>
                <ul class="dropdown-menu dropdown-menu-end shadow" style="min-width:280px;">
                    <li><h6 class="dropdown-header"><i class="fas fa-bell"></i> Bildirimler</h6></li>
                    <?php if ($_kritikSayi > 0): ?>
                    <li>
                        <a class="dropdown-item d-flex justify-content-between align-items-center" href="<?= url('stok_rapor', ['tab'=>'kritik']) ?>">
                            <span><i class="fas fa-boxes text-danger"></i> Kritik Stok</span>
                            <span class="badge bg-danger rounded-pill"><?= $_kritikSayi ?></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <?php if ($_vadeliSayi > 0): ?>
                    <li>
                        <a class="dropdown-item d-flex justify-content-between align-items-center" href="<?= url('toplu_whatsapp') ?>">
                            <span><i class="fas fa-clock text-warning"></i> Vadesi Geçmiş</span>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $_vadeliSayi ?></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <?php if (!empty($_kkGecikmis) && $_kkGecikmis > 0): ?>
                    <li>
                        <a class="dropdown-item d-flex justify-content-between align-items-center" href="<?= url('kk_rapor') ?>">
                            <span><i class="fas fa-credit-card text-danger"></i> Geciken Kart Ödemesi</span>
                            <span class="badge bg-danger rounded-pill"><?= $_kkGecikmis ?></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item text-center small text-muted" href="<?= url('dashboard') ?>">Ana Sayfada Detayları Gör</a></li>
                </ul>
            </div>
            <?php endif; ?>

            <div class="dropdown user-menu">
                <a class="d-flex align-items-center text-decoration-none dropdown-toggle" href="#" data-bs-toggle="dropdown">
                    <span class="user-avatar me-2">
                        <?= strtoupper(substr($_SESSION['full_name'] ?? 'U', 0, 1)) ?>
                    </span>
                    <div class="d-none d-sm-block">
                        <strong><?= htmlspecialchars($_SESSION['full_name'] ?? 'Kullanıcı') ?></strong>
                        <small class="d-block text-muted">
                            <?= ($_SESSION['role'] ?? '') === 'admin' ? '👑 Yönetici' : '👤 Kullanıcı' ?>
                        </small>
                    </div>
                </a>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="<?= url('profil') ?>"><i class="fas fa-user-circle me-2"></i>Profilim</a></li>
                    <li><a class="dropdown-item" href="<?= url('sifre_degistir') ?>"><i class="fas fa-key me-2"></i>Şifre Değiştir</a></li>
                    <?php if (isAdmin()): ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="<?= url('firma_ayarlari') ?>"><i class="fas fa-building me-2"></i>Firma Ayarları</a></li>
                    <li><a class="dropdown-item" href="<?= url('kullanicilar') ?>"><i class="fas fa-users-cog me-2"></i>Kullanıcı Yönetimi</a></li>
                    <?php endif; ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item text-danger" href="<?= appUrl('logout.php') ?>"><i class="fas fa-sign-out-alt me-2"></i>Çıkış Yap</a></li>
                </ul>
            </div>
        </div>
    </div>

    <?php
    // Flash mesajları göster (PRG pattern — POST sonrası redirect ile gelen mesajlar)
    $_flashHtml = renderFlashes();
    if ($_flashHtml) echo '<div class="no-print">' . $_flashHtml . '</div>';
    ?>

<!-- ============================================ -->
<!-- EKRAN KORUYUCU (Privacy Screensaver)         -->
<!-- 15sn aktivite yoksa logo overlay ile kapla   -->
<!-- ============================================ -->
<?php
// Ekran koruyucuyu yazdırma sayfalarında ve fragment modda gösterme
$_ssExcluded = $isFragment || in_array($currentPage ?? '', ['login']);
if (!$_ssExcluded):
?>
<div id="screensaver" class="no-print" style="display:none; position:fixed; inset:0; z-index:99999; background:#f7f1e8; cursor:pointer; align-items:center; justify-content:center; flex-direction:column;">
    <img src="assets/img/beyoglu_logo.jpeg" alt="Beyoğlu Otomotiv" style="max-width:min(520px, 70vw); max-height:60vh; object-fit:contain; box-shadow:0 10px 40px rgba(0,0,0,0.15); border-radius:16px;">
    <div style="margin-top:30px; text-align:center; color:#5a3e1b;">
        <div id="ssClock" style="font-size:42px; font-weight:300; letter-spacing:2px; font-family:'Courier New',monospace;"></div>
        <div style="margin-top:12px; font-size:14px; opacity:0.6;">
            <i class="fas fa-lock"></i> Devam etmek için ekrana dokunun
        </div>
    </div>
</div>
<script>
(function() {
    var IDLE_MS = 15000; // 15 saniye
    var ss = document.getElementById('screensaver');
    if (!ss) return;
    var clk = document.getElementById('ssClock');
    var timer = null;
    var clockTimer = null;

    function updateClock() {
        var d = new Date();
        var hh = String(d.getHours()).padStart(2,'0');
        var mm = String(d.getMinutes()).padStart(2,'0');
        var ss2 = String(d.getSeconds()).padStart(2,'0');
        if (clk) clk.textContent = hh + ':' + mm + ':' + ss2;
    }

    function show() {
        ss.style.display = 'flex';
        updateClock();
        clockTimer = setInterval(updateClock, 1000);
    }

    function hide() {
        ss.style.display = 'none';
        if (clockTimer) { clearInterval(clockTimer); clockTimer = null; }
        resetIdle();
    }

    function resetIdle() {
        if (timer) clearTimeout(timer);
        timer = setTimeout(show, IDLE_MS);
    }

    // Kullanıcı aktivitesini izle
    ['mousemove','mousedown','keydown','scroll','touchstart','wheel'].forEach(function(ev) {
        document.addEventListener(ev, function() {
            if (ss.style.display === 'flex') return; // ekran açıkken sayma
            resetIdle();
        }, { passive: true });
    });

    // Ekran açıkken bir tıklamada kapansın
    ss.addEventListener('click', hide);
    ss.addEventListener('keydown', hide);

    resetIdle();
})();
</script>
<?php endif; ?>
