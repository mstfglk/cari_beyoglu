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
