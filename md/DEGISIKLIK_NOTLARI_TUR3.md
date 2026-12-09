# Cari Takip — 3. Tur (FİNAL)

**Tarih:** 26 Mayıs 2026
**İçerik:** PDF kart, E-posta bildirim, WhatsApp toplu mesaj

Tüm 6 gelecek iyileştirme önerisi tamamlandı! 🎉

---

## ✨ Bu Turdaki Yenilikler

### 4️⃣ + 6️⃣ Cari Kartı (PDF + E-posta + WhatsApp tek sayfada)

Yeni sayfa: **Cariler → Cari Kartı butonu (mavi ID kart ikonu)**

Tek sayfada bir carinin tüm "müşteri ilişkileri" bilgisi:

**Özet kartlar:**
- 💰 Güncel Bakiye (Borçlu / Alacaklı / Sıfır — renkli)
- ⚠️ Vadesi Geçmiş Borç
- 📊 Toplam İşlem Sayısı
- 💵 Toplam Ciro (seçili dönemde)

**3 dağıtım kanalı:**
- 🖨️ **PDF / Yazdır** — Browser'ın "PDF olarak Kaydet" özelliği ile (kütüphane gerekmez). Profesyonel A4 format, firma başlığı, vergi no, müşteri bilgileri, son işlemler tablosu.
- 📧 **E-posta Gönder** — Modal'da alıcı e-posta sor, HTML formatlı özet maili gönder. Cari kartındaki email otomatik gelir.
- 📱 **WhatsApp ile Gönder** — Telefon varsa direkt `wa.me` link'i ile WhatsApp'ı aç, mesaj hazır (cari adı, bakiye, vade uyarısı).

**Dönem filtresi:** Tümü / Bu Ay / Son 30 Gün / Son 90 Gün

**Diğer kısayollar:** Detaylı Ekstre, Düzenle, Telefon Ara (`tel:` link)

**Dosya:** `pages/cari_karti.php` (yeni)

---

### 5️⃣ Toplu WhatsApp Bildirim (En sevdiğim özellik!)

Yeni sayfa: **Cari Yönetimi → Toplu WhatsApp**

Mevcut sistemde yapamayan bir özellik: **Tek tıkla, vadesi geçmiş tüm carilere hazır mesaj gönder!**

**Nasıl çalışır:**
1. Cari filtresi seç (vadesi geçmiş / borçlu / limit aşan / tümü)
2. Mesaj şablonunu düzenle (otomatik güncellenir, 1.5 sn sonra)
3. Her satırda "WhatsApp Aç" butonu — tıklayınca WhatsApp Web/uygulama açılır, **mesaj hazır**, sadece "Gönder"e bas

**Şablon değişkenleri:**
- `{ad}` → Cari adı
- `{kod}` → Cari kodu
- `{firma}` → Senin firma adın
- `{firma_tel}` → Firma telefonun
- `{bakiye}` → Müşteri bakiyesi
- `{vade_uyari}` → Otomatik vade uyarı satırı (sadece vadesi geçmişlerde dolu)

**Önizleme:** Her satırdaki "Gör" butonunu üzerine getirince mesajın nasıl gözükeceğini hover'da gösterir.

**Avantajları:**
- ❌ WhatsApp Business API gerekmez (ücretli, karmaşık)
- ❌ Ücretsiz, sınırsız
- ✅ Resmi `wa.me` linkleri — WhatsApp'ın resmi yöntemi
- ✅ Mesaj göndermeden önce kontrol edip değiştirebilirsin

**Dashboard kısayolu:** "Vadesi Geçmiş Alacaklar" kartının üst sağında "🗯️ Tümüne Bildir" butonu — direkt buraya götürür.

**Dosya:** `pages/toplu_whatsapp.php` (yeni)

---

## 📋 6 Önerinin Tamamı (Yapıldı/Mevcut)

| # | Öneri | Durum | Yer |
|---|-------|-------|-----|
| 1 | Borç limiti uyarısı | ✅ Tur 2 | Cari kartı + Satış fişi |
| 2 | Vadesi geçmiş dashboard | ✅ Tur 2 | Ana sayfa |
| 3 | Plaka servis geçmişi | ✅ Tur 2 | Yeni sayfa |
| 4 | Otomatik PDF ekstre | ✅ Tur 3 | Cari kartı (browser PDF) |
| 5 | WhatsApp bildirim | ✅ Tur 3 | Toplu + bireysel |
| 6 | Cari kartı PDF | ✅ Tur 3 | Yeni sayfa |

---

## 📦 Kurulum

Bu zip'i mevcut sistemin üzerine yaz:

```
proje_kok/
├── index.php                     ← güncellendi
├── includes/
│   └── header.php                ← güncellendi
└── pages/
    ├── cariler.php               ← güncellendi (Cari Kartı butonu)
    ├── cari_karti.php            ← YENİ
    ├── dashboard.php             ← güncellendi (Toplu WhatsApp link)
    └── toplu_whatsapp.php        ← YENİ
```

---

## 🧪 Test Senaryoları

| Test | Adım | Beklenen |
|------|------|----------|
| Cari kartı aç | Cariler listesinde mavi 🆔 butonu | Cari özet sayfası açılır |
| PDF kaydet | Cari kartında "Yazdır / PDF Kaydet" | Yeni sekmede A4 görünüm, Yazdır > "PDF olarak Kaydet" |
| E-posta gönder | "E-posta Gönder" → modal → Gönder | Flash mesaj: gönderildi (loglar `/logs/` içinde) |
| WhatsApp (tekli) | Telefonu olan bir carinin kartında "WhatsApp ile Gönder" | wa.me linki açılır, mesaj hazır |
| Toplu WhatsApp | Menü → Toplu WhatsApp | Filtreye göre cari listesi |
| Şablon değişikliği | Şablonu düzenle, 2 sn bekle | Tüm linkler otomatik güncellenir |
| Önizleme | "Gör" butonu üzerine gel | Tooltip'te mesajın tam hâli |
| Dashboard'dan toplu | Vadesi geçmiş kartı → "Tümüne Bildir" | Toplu WhatsApp sayfası (vadesi geçmiş filtreli) |

---

## ⚠️ E-posta Yapılandırması

`sendMail()` fonksiyonu mevcut. Eğer sunucuda PHP `mail()` çalışmıyorsa loglar `/logs/mail_*.html` olarak diske yazılır.
Gerçek gönderim için sunucuda SMTP yapılandırması veya PHPMailer ile değişiklik gerekebilir.

---

## 💡 Ekstra İpuçları

**Mesaj şablonu örnekleri:**

**Kibar hatırlatma:**
```
Sayın {ad}, {firma} olarak hatırlatmak isteriz:
Güncel hesap durumunuz {bakiye} ₺'dir.
{vade_uyari}
Bilgi için: {firma_tel}
```

**Daha sert (vade uzun gecikmişler için):**
```
Sayın {ad},
Hesabınızda {bakiye} ₺ tutarında ödenmemiş borç bulunmaktadır.
{vade_uyari}
Lütfen en kısa sürede ödemenizi gerçekleştiriniz.
{firma}
```

**Bayram/Resmi tatil hatırlatması:**
```
Sayın {ad},
Bayram öncesi hesabınızı kapatmak ister misiniz?
Bakiye: {bakiye} ₺
{firma}
```

**WhatsApp'tan mesaj geldiğinde:** Müşteri sana yazınca otomatik konuşma başlar — sonrasında normal sohbet edebilirsin.

---

## 🎊 Sistemin Şu Anki Durumu

Senin "cari takibi çok iyi olsun" hedefin için sistemde artık:

- ✅ Anlık bakiye takibi (her belgede)
- ✅ Borç limiti + otomatik uyarı
- ✅ Vade takibi (her açık hesap satışta otomatik)
- ✅ Vadesi geçmiş alacaklar dashboard'u
- ✅ Plaka bazlı araç geçmişi (servis tipi işletmeler için)
- ✅ Cari kartı (özet sayfa + yazdırma + mail + WhatsApp)
- ✅ Toplu WhatsApp bildirim (vadesi geçmişlere)
- ✅ Hesap ekstresinde modal popup (sayfa değişmeden)
- ✅ Geri tuşu hatası yok (PRG pattern)
- ✅ Fiş üstünde güncel bakiye gösterimi

**Sırada ne var?** Sen söyle! Aklıma gelen birkaç fikir daha:

1. **Cari hareket grafiği** — Cari kartında bakiye/zaman çizgisi (son 6 ay)
2. **SMS bildirim** — WhatsApp olmayanlar için (Netgsm/İletimerkezi entegrasyonu)
3. **Otomatik vade hatırlatma** — Vade 3 gün kala otomatik WhatsApp link'i hazırla
4. **Cari segmentleri/etiketler** — VIP, Bayilik, Servis vb. gruplandırma
5. **Borçlu sıralama dashboard widget** — En çok borçlu 10 müşteri
6. **Müşteri sadakat raporu** — Kim ne kadar harcamış, ne sıklıkta geliyor
7. **Excel ekstre içeri aktarma** — Eski sistemden geçiş için

İstediğin oldukça devam ederiz. Bu zip'i yükle, test et, dön. 🚀
