# Cari Takip Sistemi — Güncelleme Notları

**Tarih:** 26 Mayıs 2026
**Yapılan İyileştirmeler:** 4 ana sorun çözüldü

---

## 🔧 Yapılan Değişiklikler Özeti

### ✅ Sorun 1 — Satış Fişinde Cari Bakiye Gösterimi
Fişin altında müşterinin **güncel toplam borcu** gösteriliyor.

- **80mm termal**: Fişin en altına "BORCU / ALACAĞI" satırı eklendi
- **A4**: Toplam tablosunun altına "GÜNCEL BORÇ / GÜNCEL ALACAK" satırı eklendi (renkli, vurgulu)
- Bakiye `cariler.bakiye` tablosundan çekiliyor (anlık güncel değer)

**Dosya:** `pages/satis_fis_goruntule.php`

---

### ✅ Sorun 2 — Plaka & Marka Alanları (Araç Takibi)
Satış fişine plaka ve marka bilgisi eklendi.

**Veritabanı:**
- `satis_fisleri` tablosuna `plaka VARCHAR(20)` ve `marka VARCHAR(50)` sütunları eklendi
- `plaka` üzerine index eklendi (arama performansı için)
- Sistem ilk açıldığında otomatik `ALTER TABLE` çalışıyor — manuel müdahale gerekmez

**Form (oluşturma + düzenleme):**
- Plaka: Büyük harfle yazılır, monospace font (`34 ABC 123` formatı)
- Marka/Model: Serbest metin (`Ford Transit` vb.)

**Görüntüleme:**
- 80mm fişte plaka ve araç satırları
- A4 fişte plaka badge (siyah arka plan) ve marka satırı

**Liste sayfası:**
- Yeni "Plaka / Marka" kolonu
- Arama kutusu artık plaka/marka ile de arıyor
- Açıklama varsa satırda **sticky-note ikonu** ve **hover tooltip** ile gösteriliyor

**Dosyalar:**
- `includes/config.php` (migration)
- `pages/satis_fis_olustur.php`
- `pages/satis_fis_duzenle.php`
- `pages/satis_fis_goruntule.php`
- `pages/satis_fisleri.php`

---

### ✅ Sorun 3 — Hesap Ekstresinde Modal Popup
Ekstre listesindeki fatura/fiş/kasa hareketleri **modal popup'ta** açılıyor. Cari seçimi sıfırlanmıyor.

**Nasıl çalışıyor:**
- Ekstre tablosundaki belge ikonuna (fatura/fiş/cüzdan) tıklayınca modal açılıyor
- AJAX ile içerik yükleniyor (header/footer'sız "fragment" mode)
- "Tam Sayfa Aç" linki ile gerekirse yeni sekmede de açılabilir
- Modal kapatıldığında ekstre olduğu gibi kalıyor

**Yeni özellik:** Fragment mode (`?fragment=1`)
- `index.php` artık `?fragment=1` parametresi varsa header/footer'ı atlıyor
- Tüm görüntüleme sayfaları (fatura_goruntule, satis_fis_goruntule, kasa_hareket_goruntule) modal'da çalışıyor

**Dosyalar:**
- `index.php` (fragment mode desteği)
- `pages/ekstre.php` (modal HTML + JS)

---

### ✅ Sorun 4 — Geri Tuşu Hatası (ERR_CACHE_MISS) — TAM ÇÖZÜLDÜ
"Yeniden Form Gönderme İşlemini Onayla" hatası artık çıkmıyor.

**Çözüm: PRG (Post-Redirect-Get) Pattern**

Form POST işlendikten sonra:
1. Mesaj `$_SESSION['_flash']`'a yazılır
2. Tarayıcı GET sayfasına redirect edilir
3. Hedef sayfa flash mesajı okur ve session'dan temizler
4. Geri tuşuna basıldığında POST tekrar gönderilmez

**Yeni helper fonksiyonlar** (`includes/config.php`):
- `setFlash($type, $message)` — Flash mesaj ayarla
- `getFlashes()` — Mesajları al ve temizle
- `renderFlashes()` — HTML olarak yazdır
- `redirectTo($page, $params)` — PRG redirect

**Diğer değişiklikler:**
- `index.php`: `ob_start()` eklendi (header() çağrısı sorun çıkarmasın diye)
- `includes/header.php`: Flash mesajları otomatik üstte gösteriyor

**Güncellenmiş dosyalar (PRG uygulananlar):**
- cari_ekle, cari_duzenle, cariler (silme)
- fatura_olustur, fatura_duzenle, faturalar (iptal)
- satis_fis_olustur, satis_fis_duzenle, satis_fisleri (iptal)
- stok_ekle, stok_duzenle, stok (silme)
- teklif_olustur, teklifler (sil/durum/faturalaştır)
- sevk_olustur, sevkler (sil/durum)
- hareket_ekle
- kasa_tahsilat, kasa_tediye, kasa_virman, kasa_gelir, kasa_gider, kasa_duzenle
- profil, sifre_degistir, firma_ayarlari
- kullanici_ekle, kullanici_duzenle

---

## 📦 Kurulum

### 1. Yedek Al!
Önce mevcut dosyaların ve veritabanının yedeğini al.

### 2. Dosyaları Yükle
Bu zip içindeki dosyaları sunucudaki ilgili konumlarla **üzerine yaz**:

```
proje_kok/
├── index.php                       ← yeni
├── includes/
│   ├── config.php                  ← yeni (migration otomatik)
│   └── header.php                  ← yeni
└── pages/
    ├── satis_fis_olustur.php       ← yeni
    ├── satis_fis_duzenle.php       ← yeni
    ├── satis_fis_goruntule.php     ← yeni
    ├── satis_fisleri.php           ← yeni
    ├── ekstre.php                  ← yeni
    └── ... (diğer 27 dosya)        ← yeni
```

### 3. İlk Sayfa Açılışında
Sistem ilk açıldığında `initDB()` otomatik çalışıyor ve `satis_fisleri` tablosuna `plaka` + `marka` sütunlarını ekliyor. **Manuel SQL çalıştırmana gerek yok.**

### 4. Test Et
- ✅ Bir satış fişi oluştur → plaka/marka gir → kaydet → geri tuşuna bas (hata olmamalı)
- ✅ Aynı fişi aç → A4 ve 80mm'de bakiyenin altta göründüğünü doğrula
- ✅ Hesap Ekstresi'nde bir fatura ikonuna tıkla → modal'da açılmalı
- ✅ Liste sayfasında plaka/açıklama hover tooltip'i test et

---

## ⚠️ Bilinmesi Gereken

1. **Mevcut fişler:** Plaka/Marka sütunları yeni eklendiği için **eski fişlerde bu alanlar boş olacak**. Düzenleme sayfasından eklenebilir.

2. **Modal genişliği:** Geniş ekranlarda iyi görünür. Çok küçük ekranlarda (telefon) modal otomatik tam ekran olur.

3. **Plaka formatı:** Sistem otomatik büyük harfe çevirir. Türkiye plaka formatı zorunlu değil (her şey kabul edilir).

4. **Fragment mode güvenliği:** Sadece login olmuş kullanıcılar erişebilir (`requireLogin()` çalışıyor).

---

## 🔮 Gelecek İyileştirme Önerileri

Senin "cari takibi çok iyi olsun" hedefin için sırada şunlar olabilir:

1. **Cari bazında borç limiti** — limit aşılınca satış fişi kesilirken uyarı
2. **Vadesi geçmiş alacaklar dashboard'u** — ana sayfada uyarı kartı
3. **Aylık/haftalık otomatik PDF ekstre** — e-posta ile gönderim
4. **WhatsApp Business API** — bakiye bildirim mesajı
5. **Plaka bazlı geçmiş** — Bir plaka için tüm geçmiş satışlar (araç servisi geçmişi)
6. **Cari kartı PDF** — Müşteriye verilecek özet kart

Hangisinden devam etmek istersen söyle.
