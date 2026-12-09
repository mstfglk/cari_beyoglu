# 🚀 CARİ & STOK SİSTEMİ — TAM PAKET KURULUM

**Tarih:** 29 Haziran 2026
**Sürüm:** Barkod, Etiket, Roma Rakamı, Resim Upload — TAM ENTEGRE

---

## ✨ Bu Pakette Neler Var?

### 🆕 Yeni Özellikler
1. **Otomatik EAN-13 Barkod Üretimi** — Yeni eklenen veya barkodu olmayan ürünlere otomatik
2. **Ürün Resmi Upload** — Stok ekle/düzenle sayfalarına resim yükleme + thumbnail
3. **Barkod Okuyucu Entegrasyonu** — Satış fişi + Stok sayım sayfalarında aktif
4. **Etiket Yazdırma** — 3 format: 40×25mm termal / 80mm fiş / A4 (24'lü)
5. **Roma Rakamı Fiyat Şifreleme** — Klasik Türk usta taktiği (etiketlerde)
6. **XML Export** — Tedarikçi/bayi/e-ticaret için ürün listesi dışa aktarma
7. **Local Bootstrap** — İnternete bağımlı değil, kendi sunucundan yüklenir

### 🎯 Klasik Türk Usta Taktiği — Roma Rakamlı Şifre
| Fiyat | Roma Şifresi |
|-------|--------------|
| 1₺ | `I` |
| 50₺ | `L` |
| 375₺ | `CCCLXXV` |
| 2.415₺ | `MMCDXV` |
| 11.725₺ | `XI·K·DCCXXV` |
| 11.725,50₺ | `XI·K·DCCXXV,L` |

`K` = binlik çarpan. Müşteri çözemez, sen 2 saniyede çözersin 🥷

---

## 📦 Kurulum Adımları (3 ADIM)

### ADIM 1: Yedek Al!

Mevcut sistemi yedekle:
- **Dosyaları:** Tüm `stok_cari/` klasörünü kopyala başka bir yere
- **Veritabanını:** phpMyAdmin → Dışa Aktar → SQL formatında indir

### ADIM 2: Dosyaları Yükle

Bu zip'in **TÜM içeriğini** sunucuna kopyala (üzerine yaz):

```
stok_cari/
├── .htaccess
├── index.php                        ← Güncellendi (router)
├── login.php
├── logout.php
├── sifremi_unuttum.php
├── backup_db.php
├── migrate_barkod.php               ← YENİ (tek seferlik)
├── assets/
│   ├── img/                         ← Mevcut
│   └── vendor/                      ← YENİ (local Bootstrap)
│       ├── bootstrap/
│       │   ├── bootstrap.min.css
│       │   └── bootstrap.bundle.min.js
│       └── fontawesome/
│           ├── all.min.css
│           └── webfonts/
├── backups/                         ← Mevcut yedek klasörü
├── includes/
│   ├── config.php
│   ├── functions.php
│   ├── security.php
│   ├── header.php                   ← Güncellendi (local Bootstrap + base href + menü)
│   ├── footer.php                   ← Güncellendi (local Bootstrap)
│   └── barkod_helper.php            ← YENİ (Roma rakamı, EAN-13, etiket render, XML)
├── md/                              ← Mevcut
├── pages/
│   ├── ... mevcut 58 sayfa ...
│   ├── stok.php                     ← Güncellendi (resim + barkod sütunu + toplu etiket)
│   ├── stok_ekle.php                ← Güncellendi (resim upload + otomatik barkod)
│   ├── stok_duzenle.php             ← Güncellendi (resim sil/değiştir + etiket butonu)
│   ├── satis_fis_olustur.php        ← Güncellendi (BARKOD OKUYUCU - en kritik!)
│   ├── stok_sayim_duzenle.php       ← Güncellendi (barkod okuyucu sayım)
│   ├── etiket_yazdir.php            ← YENİ (3 format etiket)
│   └── urun_xml.php                 ← YENİ (XML export)
└── uploads/                         ← YENİ (resim klasörü)
    ├── .htaccess                    ← Güvenlik (PHP çalıştırma engeli)
    └── urunler/
        └── README.txt
```

### ADIM 3: Migration'ı Çalıştır

Tarayıcıdan aç (admin kullanıcı olarak giriş yapmış olmalısın):

**Local:**
```
http://localhost:8080/stok_cari/migrate_barkod.php
```

**Canlı:**
```
https://nuri.oyepsis.com/migrate_barkod.php
```

Bu işlem **TEK SEFERLİK**:
1. `stok` tablosuna `barkod` ve `resim` sütunları ekler
2. Index oluşturur (hızlı barkod arama)
3. `firma_ayarlar`'a `firma_barkod_prefix = 0001` ekler
4. **Mevcut tüm ürünlere otomatik EAN-13 barkod atar**

✅ "Migration tamamlandı!" mesajı görünce **dosyayı SUNUCUDAN SİL**:
```
migrate_barkod.php  ← bu dosyayı sil
```

---

## 🧪 Test Senaryoları

### Test 1: Ürün Resmi
1. Stok → Yeni Ürün
2. Bilgileri doldur, **resim seç** (JPG/PNG/WEBP, max 5MB)
3. Kaydet
4. Stok listesinde **thumbnail** görmelisin
5. Düzenle → Resmi sil veya değiştir

### Test 2: Otomatik Barkod
1. Stok → Yeni Ürün
2. Barkod alanını **boş bırak**
3. Kaydet
4. Stok listesinde otomatik üretilmiş **EAN-13 barkod** görünür (örn: `8690001000563`)

### Test 3: Etiket Yazdırma — Roma Rakamlı
1. **Stok Yönetimi → Etiket Yazdır**
2. Birkaç ürün seç
3. **"40×25mm"** veya **"A4 - 24 etiket"** formatı seç
4. **"🔐 Roma rakamı ile şifreli fiyat ekle"** işaretli kalsın
5. "Etiketleri Hazırla ve Yazdır" → yeni sekmede etiketler açılır
6. Sağ altta **küçük puntoyla Roma şifre** görmelisin

### Test 4: BARKOD OKUYUCU — Satış Fişi (EN KRİTİK!)
1. Yeni Satış Fişi oluştur
2. Cari seç
3. **Üstte mavi "Barkod" inputu** göreceksin — focus orada
4. Barkod okuyucu ile bir ürün okut → **otomatik kaleme eklenir** + bip sesi
5. **Aynı barkodu tekrar okut** → adet 1 artar (yeşil flash + farklı bip)
6. Bilinmeyen barkod okutursan → kırmızı uyarı + hata sesi

> 💡 USB barkod okuyucular **klavye gibi** çalışır. Input'a focus + okutma + Enter = otomatik

### Test 5: Stok Sayımında Barkod
1. **Stok → Stok Sayımı → Yeni Sayım Fişi**
2. Düzenleme sayfasında **mavi "Barkod Okuyucu"** kutusu var
3. Okuttukça:
   - **Yeni ürün** ise listeye eklenir
   - **Mevcut ürün** ise sayılan miktar artar
4. Miktar artış değerini sağdaki kutudan ayarlayabilirsin (varsayılan 1)

### Test 6: XML Export
1. **Stok Yönetimi → XML Dışa Aktar**
2. Kategori seç (veya tümü)
3. "Stokta olanlar" seçeneğini işaretle
4. **"XML Olarak İndir"** → ürünler XML dosyası olarak gelir

---

## 🎨 Etiket Örnek Görünüm

### 40×25mm (Profesyonel termal etiket)
```
┌─────────────────────────────┐
│  Beyoğlu Otomotiv          │
│  Bosch Yağ Filtresi         │
│  407231         RAF: A-12   │
│  ▓▓ ▓▓ ▓▓ ▓▓ ▓▓ ▓▓          │ ← Barkod
│  8690001000563              │
│  ──────────────────         │
│  375,00 ₺     CCCLXXV       │ ← Sağ alt küçük: Roma şifre
└─────────────────────────────┘
```

### A4 — 24 Etiket / Sayfa
3 sütun × 8 satır = **24 ürün / sayfa**. Toplu etiket basımı için ideal.

---

## ⚙️ Önemli Notlar

### Local'de Çalışırken
- URL: `http://localhost:8080/stok_cari/`
- `.htaccess`'te `RewriteBase` ayarı yapılmış olabilir (bk. mevcut .htaccess)

### Canlıya Alırken
- URL: `https://nuri.oyepsis.com/`
- `.htaccess`'teki `RewriteBase /stok_cari/` satırı **silinmeli/yorum yapılmalı**
- Veritabanı bilgileri canlı sunucunun ayarlarına göre `includes/config.php`'de güncel olmalı

### Resim Klasörü İzinleri
Eğer resim yüklenmiyorsa:
```bash
chmod 755 uploads/urunler/
chmod 644 uploads/.htaccess
```

### GD Eklentisi
Thumbnail oluşturma için PHP'de **GD eklentisi** aktif olmalı.
- XAMPP/MAMP: Genelde aktif gelir
- Canlı sunucu: cPanel → PHP Selector → GD aktif et

---

## 🛠️ Donanım Önerileri

### Barkod Okuyucu
- **Honeywell Voyager 1200g** (~₺550) — USB, plug & play
- **Datalogic QuickScan QD2131** (~₺650) — Hızlı + dayanıklı
- Sadece USB takıp test edebilirsin, sürücü gerekmez

### Etiket Yazıcısı (40×25mm için)
- **Argox CP-2140** (~₺2.500) — Türk pazarında popüler
- **Zebra ZD220** (~₺3.000) — Güvenilir marka
- Direct thermal etiket rulosu (~₺50-80 / rulo, 1000 etiket)

---

## 🐛 Sorun Giderme

### CSS yüklenmiyor (sayfa çıplak görünüyor)
- Migration sonrası **Ctrl+F5** ile hard refresh
- `assets/vendor/bootstrap/` klasörünün dolu olduğunu kontrol et
- `includes/header.php` içinde `<base href="...">` satırı olmalı

### Barkod okuyucu çalışmıyor
- Input alanında **focus** var mı kontrol et (turuncu çerçeve)
- USB okuyucunun **Enter** suffix'i aktif olmalı (kutudan çıktığı gibi gelir genelde)
- Okuyucu USB'ye takılı olmalı, başka uygulamayı kullanmıyor olmalı

### Resim yüklenmiyor
- PHP'de **GD eklentisi** aktif mi?
- `uploads/urunler/` klasörü **yazılabilir** (755) mi?
- Dosya 5MB'tan büyük mü?

### Migration çalışırken "Doğrudan erişim yasak" hatası
- Bu pakettekı `migrate_barkod.php` düzeltilmiş, çalışacak
- Eski versiyonu kullanmıyor olduğunu kontrol et

---

## 🎯 Sonraki Adımlar (Faz 3 önerileri)

1. **Mobil kamera barkod okuma** (ZXing-js entegrasyonu)
2. **Toplu fiyat güncelleme** (Excel'den import)
3. **Sevk barkod doğrulama** (yanlış paketleme önleme)
4. **Ürün karşılaştırma sayfası**
5. **Düşük stok otomatik tedarik önerisi**

Bunlar için söyle, sıraya alalım 💪

---

## ✅ Önemli: Yapılması Gerekenler Sırası

1. ✅ Yedek al
2. ✅ Bu zip'i sunucuya yükle (üzerine yaz)
3. ✅ Tarayıcıdan `migrate_barkod.php` çalıştır
4. ✅ Migration tamamlanınca **migrate_barkod.php'i sunucudan sil**
5. ✅ Sisteme giriş yap
6. ✅ **Ctrl+F5** ile sayfayı hard refresh
7. ✅ Yeni özellikleri test et

Hadi başla kral! 🚀

— Yazılım Mühendisi (Claude)
