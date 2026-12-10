<?php
require_once 'includes/config.php';

// Output buffering — PRG pattern için kritik:
// Sayfa dosyaları (header.php include edildikten sonra) header() çağırabilsin diye
// çıkışı buffer'a alıyoruz. redirectTo() çağırıldığında buffer temizlenip
// Location header'ı düzgün gönderilebilir.
if (!ob_get_level()) ob_start();

requireLogin();

if (!defined('APP_LOADED')) define('APP_LOADED', true);

$page = $_GET['page'] ?? 'dashboard';

$allowedPages = [
    'dashboard',
    'cariler', 'cari_ekle', 'cari_duzenle', 'cari_karti',
    'hareketler', 'hareket_ekle', 'ekstre',
    'toplu_whatsapp',
    'faturalar', 'fatura_olustur', 'fatura_goruntule', 'fatura_duzenle',
    'alis_fatura_ice_aktar', 'alis_fatura_ice_aktar_onay',
    'stok', 'stok_ekle', 'stok_duzenle', 'stok_hareketleri', 'stok_kategoriler',
    'teklifler', 'teklif_olustur', 'teklif_goruntule',
    'sevkler', 'sevk_olustur', 'sevk_goruntule',
    'satis_fisleri', 'satis_fis_olustur', 'satis_fis_duzenle', 'satis_fis_goruntule',
    'arac_gecmisi', 'ciro_raporu',
    'kasalar', 'kasa_ekle', 'kasa_duzenle', 'kasa_ekstre',
    'kasa_tahsilat', 'kasa_tediye', 'kasa_virman', 'kasa_gelir', 'kasa_gider',
    'kasa_hareket_goruntule', 'kasa_hareket_duzenle', 'kasa_hareket_sil',
    'stok_rapor', 'siparis_onerisi', 'stok_sayim', 'stok_sayim_olustur', 'stok_sayim_duzenle', 'stok_sayim_goruntule',
    'export_envanter', 'export_stok_hareket', 'export_cari_ekstre', 'export_kasa_ekstre', 'export_cariler',
    'diag', 'yedekleme', 'mukerrer_temizlik', 'pos_teshis', 'arac_markalari',
    'urun_markalari', 'fiyat_kademeleri', 'toplu_fiyat_guncelle',
    'plasiyerler', 'plasiyer_rapor', 'plasiyer_odemeleri',
    'kredi_kartlari', 'kredi_karti_detay',
    'kk_harcama_ekle', 'kk_harcama_duzenle', 'kk_harcamalar', 'kk_ekstre_goruntule', 'kk_rapor', 'kk_odeme_ekle', 'kk_odemeler',
    'kullanicilar', 'kullanici_ekle', 'kullanici_duzenle',
    'profil', 'sifre_degistir', 'firma_ayarlari',
    'etiket_yazdir', 'urun_xml',
    'kar_analiz',
    'mobil_pos', 'fiyat_sorgula', 'api_cari_ara', 'api_urun_ara', 'api_satis_kaydet', 'api_sayim_satir_kaydet', 'api_urun_hizli_ekle', 'mpos_diag', 'barkod_test', 'db_tamir',
    'bakiye_senkronizasyon',
];

if (!in_array($page, $allowedPages, true)) {
    $page = 'dashboard';
}
$currentPage = $page;

$pageTitles = [
    'dashboard'          => 'Ana Sayfa',
    'cariler'            => 'Cari Listesi',
    'cari_ekle'          => 'Yeni Cari Ekle',
    'cari_duzenle'       => 'Cari Düzenle',
    'cari_karti'         => 'Cari Kartı',
    'hareketler'         => 'Hareket Listesi',
    'hareket_ekle'       => 'Yeni Hareket Ekle',
    'ekstre'             => 'Cari Ekstre',
    'toplu_whatsapp'     => 'Toplu WhatsApp Bildirim',
    'faturalar'          => 'Fatura Listesi',
    'bakiye_senkronizasyon' => 'Bakiye Senkronizasyonu',
    'fatura_olustur'     => 'Fatura Oluştur',
    'fatura_duzenle'     => 'Fatura Düzenle',
    'fatura_goruntule'   => 'Fatura Detay',
    'alis_fatura_ice_aktar'      => 'Alış Faturası İçe Aktar',
    'alis_fatura_ice_aktar_onay' => 'İçe Aktarım Onayı',
    'stok'               => 'Stok Listesi',
    'stok_ekle'          => 'Yeni Ürün Ekle',
    'stok_duzenle'       => 'Ürün Düzenle',
    'stok_hareketleri'   => 'Stok Hareketleri',
    'stok_kategoriler'   => 'Stok Kategorileri',
    'teklifler'          => 'Teklif Listesi',
    'teklif_olustur'     => 'Teklif Oluştur',
    'teklif_goruntule'   => 'Teklif Detay',
    'sevkler'            => 'Sevk Fişleri',
    'sevk_olustur'       => 'Sevk Fişi Oluştur',
    'sevk_goruntule'     => 'Sevk Fişi',
    'satis_fisleri'      => 'Satış Fişleri',
    'satis_fis_olustur'  => 'Satış Fişi Oluştur',
    'satis_fis_duzenle'  => 'Satış Fişi Düzenle',
    'satis_fis_goruntule'=> 'Satış Fişi Detay',
    'arac_gecmisi'       => 'Araç Servis Geçmişi',
    'ciro_raporu'        => 'Ciro Raporu',
    'kasalar'            => 'Kasa & Banka',
    'kasa_ekle'          => 'Yeni Kasa Ekle',
    'kasa_duzenle'       => 'Kasa Düzenle',
    'kasa_ekstre'        => 'Kasa Ekstresi',
    'kasa_tahsilat'      => 'Tahsilat (Para Girişi)',
    'kasa_tediye'        => 'Tediye (Para Çıkışı)',
    'kasa_virman'        => 'Virman (Kasalar Arası)',
    'kasa_gelir'         => 'Kasa Gelir',
    'kasa_gider'         => 'Kasa Gider',
    'kasa_hareket_goruntule' => 'Kasa Hareketi Detay',
    'kasa_hareket_duzenle' => 'Kasa Hareketi Düzenle',
    'kasa_hareket_sil'   => 'Kasa Hareketi Sil',
    'stok_rapor'         => 'Stok Raporu',
    'siparis_onerisi'    => 'Sipariş Önerisi & Envanter',
    'stok_sayim'         => 'Stok Sayım Fişleri',
    'stok_sayim_olustur' => 'Yeni Sayım Fişi',
    'stok_sayim_duzenle' => 'Sayım Fişi Düzenle',
    'stok_sayim_goruntule' => 'Sayım Fişi Detay',
    'export_envanter'    => 'Envanter Excel İndir',
    'export_stok_hareket'=> 'Stok Hareket Excel İndir',
    'export_cari_ekstre' => 'Cari Ekstre Excel İndir',
    'export_kasa_ekstre' => 'Kasa Ekstre Excel İndir',
    'export_cariler'     => 'Cariler Excel İndir',
    'diag'               => 'Sistem Tanı',
    'yedekleme'          => 'Veritabanı Yedekleme',
    'mukerrer_temizlik'  => 'Mükerrer Kayıt Temizliği',
    'pos_teshis'         => '🔧 POS/Tahsilat Teşhisi',
    'arac_markalari'     => 'Araç Markaları',
    'urun_markalari'     => 'Ürün Markaları',
    'fiyat_kademeleri'   => 'Fiyat Kademeleri',
    'toplu_fiyat_guncelle' => 'Marka Bazlı Toplu Fiyat Güncelleme',
    'plasiyerler'        => 'Plasiyerler',
    'plasiyer_rapor'     => 'Plasiyer Prim Raporu',
    'plasiyer_odemeleri' => 'Prim Ödemeleri',
    'kredi_kartlari'     => 'Kredi Kartları',
    'kredi_karti_detay'  => 'Kredi Kartı Detayı',
    'kk_harcama_ekle'    => 'Kredi Kartı Harcaması Ekle',
    'kk_harcama_duzenle' => 'Harcama Düzenle',
    'kk_harcamalar'      => 'Kredi Kartı Harcamaları',
    'kk_ekstre_goruntule'=> 'Kredi Kartı Ekstresi',
    'kk_rapor'           => 'Kredi Kartı Raporu',
    'kk_odeme_ekle'      => 'Kredi Kartı Ödemesi',
    'kk_odemeler'        => 'Kredi Kartı Ödemeleri',
    'kullanicilar'       => 'Kullanıcı Yönetimi',
    'kullanici_ekle'     => 'Yeni Kullanıcı Ekle',
    'kullanici_duzenle'  => 'Kullanıcı Düzenle',
    'profil'             => 'Profilim',
    'sifre_degistir'     => 'Şifre Değiştir',
    'firma_ayarlari'     => 'Firma Ayarları',
    'etiket_yazdir'      => 'Etiket Yazdırma',
    'urun_xml'           => 'Ürün XML Dışa Aktarma',
    'kar_analiz'         => '📊 Kâr Analiz Dashboardu',
];

$pageTitle = $pageTitles[$page] ?? 'Sayfa';

// Fragment mode: AJAX ile modal/popup içinde gösterilecek sayfa
// ?fragment=1 parametresi varsa header/footer atlanır, sadece sayfa içeriği döner
$isFragment = !empty($_GET['fragment']);

// Export sayfaları header'dan ÖNCE çalışmalı (CSV/XML/yedek download için)
$isDownload = (strpos($page, 'export_') === 0) ||
              ($page === 'urun_xml' && ($_GET['indir'] ?? '') === '1') ||
              ($page === 'yedekleme' && !empty($_GET['indir']));
if ($isDownload) {
    $pageFile = __DIR__ . '/pages/' . $page . '.php';
    if (file_exists($pageFile)) {
        include $pageFile;
        exit;
    }
}

// Mobil POS ve API sayfaları: header/footer YOK, kendi tam HTML/JSON döner
$isStandalone = ($page === 'mobil_pos') || ($page === 'fiyat_sorgula') || (strpos($page, 'api_') === 0);
if ($isStandalone) {
    $pageFile = __DIR__ . '/pages/' . $page . '.php';
    if (file_exists($pageFile)) {
        include $pageFile;
        exit;
    }
}

if (!$isFragment) {
    include 'includes/header.php';
}

$pageFile = __DIR__ . '/pages/' . $page . '.php';
if (file_exists($pageFile)) {
    include $pageFile;
} else {
    echo '<div class="alert alert-danger">
        <h5><i class="fas fa-exclamation-triangle"></i> Sayfa bulunamadı!</h5>
        <p>Aranan: <code>' . htmlspecialchars($page) . '.php</code></p>
    </div>';
}

if (!$isFragment) {
    include 'includes/footer.php';
}
?>
