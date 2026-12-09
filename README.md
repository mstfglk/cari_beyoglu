# CARİ YÖNETİM SİSTEMİ - Kurulum Kılavuzu

## Gereksinimler
- PHP 7.4+ (PDO ve SQLite desteği ile)
- Web sunucusu (Apache, Nginx veya PHP built-in server)
- SQLite3 (PHP ile birlikte gelir, ek kurulum gerekmez)

## Kurulum (5 Dakikada)

### 1. Dosyaları Sunucuya Yükleyin
```
/var/www/html/cari/         ← tüm dosyalar buraya
    ├── index.php
    ├── login.php
    ├── logout.php
    ├── includes/
    │   ├── db.php
    │   ├── functions.php
    │   ├── header.php
    │   └── footer.php
    └── pages/
        ├── cariler.php
        ├── cari_ekle.php
        ├── cari_detay.php
        ├── hareket_ekle.php
        ├── hareket_sil.php
        ├── hareketler.php
        ├── ekstre.php
        ├── raporlar.php
        └── kullanicilar.php
```

### 2. PHP Built-in Server ile Test (Geliştirme)
```bash
cd /path/to/cari-sistem
php -S localhost:8080
# Tarayıcıda: http://localhost:8080
```

### 3. Apache (XAMPP/WAMP/Linux)
```bash
cp -r cari-sistem/ /var/www/html/
# Tarayıcıda: http://localhost/cari-sistem
```

### 4. İzinler (Linux)
```bash
chmod 755 /var/www/html/cari-sistem/
chmod 664 /var/www/html/cari-sistem/database.db  # İlk çalıştırmadan sonra
```

## İlk Giriş
- **Kullanıcı:** `admin`
- **Şifre:** `admin123`
- ⚠️ Giriş yaptıktan sonra şifreyi değiştirin!

## MySQL Kullanmak İsterseniz
`includes/db.php` dosyasında:
```php
define('DB_TYPE', 'mysql');  // 'sqlite' yerine 'mysql'
define('DB_HOST', 'localhost');
define('DB_NAME', 'cari_db');
define('DB_USER', 'root');
define('DB_PASS', 'sifre');
```

MySQL veritabanı oluşturun:
```sql
CREATE DATABASE cari_db CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci;
```

## Sürüm Notları

### Alış Faturası XML İçe Aktarma (yalnızca admin)

Tedarikçiden gelen e-Fatura/e-Arşiv (UBL-TR) **XML**'ini (TÜRMOB veya entegratör portalından
indirilen `.xml` ya da toplu `.zip`) okuyup **taslak** alış faturası oluşturur — OCR yok,
kapalı devre (dosya hiçbir yere gönderilmez), satır satır manuel giriş yerine gözden geçir + onayla.

- **Menü:** Fatura & Satış → *Alış Faturası İçe Aktar (XML)*.
- **Yükleme:** Birden fazla `.xml` ya da tek bir `.zip` (içinde çok sayıda `.xml`) kabul eder.
  Her fatura, XML'deki **ETTN** (UUID) ile mükerrer kontrolünden geçer — aynı fatura iki kez
  yüklenirse otomatik atlanır (reddedilmiş olsa bile — aşağıya bakın).
- **Reddedilen taslaklar:** "Son İşlenenler" listesinde reddedilen bir taslak için iki seçenek var:
  **Tekrar Aktarıma Al** (dosyayı yeniden yüklemeden taslağı "Onay Bekleyen Taslaklar"a geri alır) ve
  **Sil** (taslağı kalıcı olarak siler — ETTN kilidi kalkar, aynı XML dosyası sıfırdan tekrar yüklenebilir).
  Bu işlemler yalnızca **reddedilmiş** taslaklar için geçerli; onaylanıp faturaya dönüşmüş kayıtlara dokunmaz.
- **Otomatik eşleştirme:**
  - **Cari** — tedarikçinin VKN/TCKN'si `cariler.vergi_no` ile eşleştirilir.
  - **Ürün** — önce "tedarikçi ürün eşleştirme hafızası" (daha önce onayladığınız
    kod/ad → stok kartı), sonra stok kodu tam eşleşmesi, sonra ad benzerliği (≥ %75 otomatik önerilir).
    Hiçbiri tutmazsa satır kırmızı "Eşleşmedi" rozetiyle işaretlenir, siz seçersiniz.
- **Onay ekranı:** Her satır düzenlenebilir (miktar/birim/fiyat/KDV); toplam canlı hesaplanır ve
  XML'in kendi beyan ettiği toplamla karşılaştırılıp uyuşmazlıkta uyarır. Eşleşmeyen ürün için
  ekrandan **Hızlı Ürün Ekle** ile yeni stok kartı açılıp satıra direkt atanabilir (ürün adı **ve**
  tedarikçi ürün kodu otomatik ön-doldurulur; kod alanı boş bırakılırsa otomatik stok kodu üretilir).
  **Hiçbir satır eşleştirilmeden fatura oluşturulamaz** — yarım/eksik veri stoğa yansımaz.
  Onayladığınız her eşleştirme hafızaya yazılır; aynı tedarikçiden gelen bir sonraki faturada o
  kalemler otomatik tanınır.
- **Faturaya dönüşüm:** `fatura_olustur.php`'nin alış/alış-iade dallarıyla birebir aynı mantık
  (stok girişi, ağırlıklı ortalama maliyet yeniden hesabı, cari borç/alacak yönü) — ayrı bir
  hesaplama yolu icat edilmedi.
- **Satır tutarı** her zaman XML'in `LineExtensionAmount` (KDV hariç, iskonto sonrası net) alanından
  türetilir; entegratörün iskontoyu nasıl temsil ettiğinden bağımsız olarak toplam XML ile birebir tutar.
- **KDV dahil fiyat kuralı (firma özel işleyiş):** Bu firmada stok kartlarına maliyet ve satış fiyatı
  **KDV dahil** tek fiyat olarak girilir, kart üzerindeki KDV oranı bilinçli olarak **0** bırakılır
  (KDV'nin ayrıca bir daha eklenmemesi için — hemen hemen tüm ürünlerde uygulanan bir kural).
  XML içe aktarma bunu otomatik taklit eder: taslak oluşturulurken her kalemin net birim fiyatına
  kendi KDV oranı eklenip **brüt (KDV dahil) tek fiyat**a çevrilir ve satırın KDV oranı **0** yazılır;
  faturanın genel toplamı değişmez, sadece KDV'nin nerede göründüğü değişir. XML'in gerçek KDV oranı
  denetim izi için `orijinal_kdv_orani` alanında saklanır ve onay ekranında mavi bir bilgi notuyla
  gösterilir ("XML KDV: %20 — fiyata dahil edildi"). Bu davranış **Firma Ayarları**'ndaki
  `ice_aktar_kdv_dahil` anahtarıyla kapatılabilir (varsayılan: açık); kapatılırsa satırlar XML'deki
  gibi KDV hariç net fiyat + gerçek KDV oranıyla gelir.
- **Ürün adı zenginleştirme:** XML'de `ModelName` (örn. araç markası/modeli) varsa, ürün adının
  sonuna parantez içinde eklenir (örn. "MESNET (PEUGEOT)") — sadece taslak satırının görünen adında,
  mevcut stok kartının adını değiştirmez.

İlgili dosyalar: `includes/ice_aktar_helper.php` (UBL-TR ayrıştırıcı + eşleştirme + faturaya dönüştürme
+ KDV-dahil dönüşüm), `pages/alis_fatura_ice_aktar.php` (yükleme + taslak listesi),
`pages/alis_fatura_ice_aktar_onay.php` (gözden geçir/onayla/reddet), `includes/config.php`
(3 yeni tablo: `xml_ice_aktar`, `xml_ice_aktar_kalem` [+ `orijinal_kdv_orani` kolonu],
`tedarikci_urun_eslesme`; `firma_ayarlar` anahtarı: `ice_aktar_kdv_dahil`).

### Kredi Kartı Takip Modülü (yalnızca admin)

Menü: **Kredi Kartları**. Fiziki/sanal kartların limit, hesap kesim günü, son ödeme
tarihi, harcama, taksit planı, ekstre ve ödeme takibi. Cari hesaplardan bağımsız defter.

- **Kartlar** (`kredi_kartlari`): kart tanımı (banka, limit, kesim günü, son ödeme +gün,
  asgari %, taksitli alışverişin ilk ekstresi, ödeme kasası, devir borç). Kart görselleri
  + limit doluluk çubuğu + gecikmiş / yaklaşan rozetleri.
- **Harcama Ekle** (`kk_harcama_ekle`): tarih, tutar, açıklama, işyeri, kategori, taksit
  sayısı, tip (harcama / iade / faiz / aidat / nakit avans). Canlı **taksit planı önizlemesi**
  (hangi ekstreye kaç TL). Taksit planı `kk_taksitler`'e snapshot'lanır; kuruş farkı ilk taksite.
- **Kart Detayı** (`kredi_karti_detay`): özet (toplam borç / güncel dönem / vadesi geçmiş /
  kullanılabilir limit), ekstre listesi, **12 aylık ekstre projeksiyonu** (grafik + tablo),
  harcama listesi (dönem/kategori/tip filtreli), ödemeler. Harcama iptal/sil, ödeme ekle/sil.
- **Ekstre Görüntüle** (`kk_ekstre_goruntule`): kart + dönem bazında **yazdırılabilir hesap
  ekstresi** (önceki devir, dönem harcamaları, dönem borcu, asgari ödeme, son ödeme tarihi).
- **Harcamalar** (`kk_harcamalar`): tüm kartlar birleşik, çok filtreli liste.
- **Kart Raporu** (`kk_rapor`): kart bazında toplam, kategori dağılımı, aylık trend,
  yaklaşan/geciken ödemeler.
- **Ekstre dönemi hesabı:** işlem günü ≤ kesim günü ise bu ayın kesimi, değilse gelecek ayın.
  Kesim günü 29–31 kısa aylarda ayın son gününe sıkışır. Son ödeme = kesim + N gün.
- **Ekstre snapshot'ları** kesim tarihi geçince lazy oluşturulur (`kkEkstreleriGuncelle`),
  önceki dönemden devreden bakiye zincirlenir. Ödeme mahsubu: işaretli ekstreye doğrudan,
  işaretsiz "genel" ödemeler en eski açık ekstreden FIFO.
- **Kasa entegrasyonu (opsiyonel):** kartta ödeme kasası tanımlıysa, ekstre ödemesi o banka
  hesabından `kasaHareketYaz` ile gider çıkışı olur; ödeme silinince kasa hareketi geri alınır.
- **Dashboard:** "Kredi Kartı Borcu" stat kartı + geciken/yaklaşan sayaçları; bildirim
  çanında geciken kart ödemesi uyarısı.

İlgili dosyalar: `includes/kredi_karti_helper.php`, `includes/config.php` (5 `kk_*` tablosu,
`initDB`), `pages/kredi_kartlari.php` (kart CRUD tek dosyada), `pages/kk_harcama_ekle.php`
(+ `kk_harcama_duzenle.php` sarmalayıcı), `pages/kredi_karti_detay.php`,
`pages/kk_ekstre_goruntule.php`, `pages/kk_harcamalar.php`, `pages/kk_rapor.php`,
`includes/header.php` (menü + bildirim), `pages/dashboard.php`, `index.php` (yönlendirme).

### Mükerrer Ürün Koruması (kalem giren tüm ekranlar)

Alış/satış faturası, satış fişi, teklif ve sevk fişi oluşturma/düzenleme
ekranlarında **aynı ürün artık birden fazla satıra eklenemez.**

- **Ekranda:** Listede zaten bulunan bir ürün tekrar eklenmek istenirse
  "Bu ürün zaten kalem listesinde var (satır N, mevcut miktar: X). Miktarını
  artıralım mı?" onayı çıkar. Onaylanırsa yeni satır açılmaz, mevcut satırın
  miktarı artırılır (satır yeşil vurgulanır). İptal edilirse hiçbir şey eklenmez.
  Barkod okutma akışı zaten aynı ürünü otomatik olarak adet artırır.
- **Sunucuda (güvenlik ağı):** Kayıt sırasında aynı stok kartına ait satırlar
  tek kaleme birleştirilir (miktarlar toplanır; birim fiyat ve indirim, satır
  tutarı korunacak şekilde ağırlıklı ortalamayla hesaplanır). Böylece eski
  sekme / çift tık / JS devre dışı senaryolarında da mükerrer kalem oluşmaz.
- **Stoksuz manuel kalemler** bu kontrolün dışındadır (güvenilir eşleştirme yok).

İlgili dosyalar: `assets/js/kalem_mukerrer.js`, `includes/footer.php`,
`config.php` (`mergeMukerrerKalemler()`), `pages/{fatura,satis_fis}_{olustur,duzenle}.php`,
`pages/teklif_olustur.php`, `pages/sevk_olustur.php`, `pages/api_satis_kaydet.php`.

## Özellikler
✅ Çok kullanıcılı sistem (admin / kullanıcı rolleri)
✅ Sınırsız cari hesap (müşteri, tedarikçi, her ikisi)
✅ Tarih aralıklı ekstre (yazdırma desteği ile)
✅ Açılış bakiyeli dönemsel ekstre
✅ Borç/Alacak takibi
✅ İşlem türleri: Satış faturası, Alış faturası, Tahsilat, Ödeme, İade, Virman
✅ Otomatik belge numaralandırma
✅ Bakiye raporu (tüm cariler)
✅ Aylık hareket özeti
✅ Cari detay sayfası
✅ Responsive Bootstrap 5 tasarım
✅ Yazdırma desteği (ekstre, raporlar)

## Sistem Gereksinimleri
| Bileşen | Minimum | Önerilen |
|---------|---------|---------|
| PHP | 7.4 | 8.1+ |
| RAM | 128MB | 256MB |
| Disk | 50MB | 1GB+ |
| Veritabanı | SQLite 3 | MySQL 8 |
