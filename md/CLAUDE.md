# CLAUDE.md — Stok & Cari Yönetim Sistemi Geliştirici Rehberi

Bu dosya AI/insan geliştiriciler için referanstır. Kodu değiştirirken **önce buraya bak**.

## Genel Bakış

PHP + MySQL tabanlı, küçük-orta ölçekli işletmeler için stok, cari hesap, fatura, sevk fişi ve satış fişi yönetim sistemi. Bootstrap 5 + jQuery + Select2 ile arayüz, PDO ile DB.

- **Veritabanı:** MySQL (utf8mb4)
- **PHP:** 7.4+ (PDO, password_hash, openssl_random_pseudo_bytes)
- **Bağımlılık:** Yok — tüm CSS/JS CDN'den (Bootstrap, FontAwesome, jQuery, Select2)
- **Çoklu kullanıcı:** Evet (admin / muhasebe / kullanici rolleri)

## Dizin Yapısı

```
stok_cari/
├── index.php             # Tek giriş noktası (router)
├── login.php             # Giriş
├── logout.php            # Çıkış
├── sifremi_unuttum.php   # Şifre sıfırlama e-postası
├── includes/
│   ├── config.php        # DB bağlantısı, schema (initDB), helper fonksiyonlar — sonda diğer helper'ları require eder
│   ├── security.php      # bootSecurityLayer, idempotency, CSRF katmanı
│   ├── nav_helper.php    # navBackUrl (akıllı geri dön)
│   ├── barkod_helper.php # EAN-13 üretimi, etiket render, resim upload, XML export
│   ├── stok_helper.php   # (v3.2) ağırlıklı ort. maliyet, urunOlustur, stokSiparisAnaliz
│   ├── plasiyer_helper.php # (v3.2) plasiyer prim modülü tüm iş mantığı
│   ├── header.php        # Üst menü (accordion sidebar) + $menuGroups
│   └── footer.php        # Alt
├── migrations/           # CLI migration scriptleri (dry-run + --apply)
├── pages/                # Tüm iç sayfalar buraya
│   ├── dashboard.php
│   ├── cariler.php / cari_ekle.php / cari_duzenle.php
│   ├── stok.php / stok_ekle.php / stok_duzenle.php / stok_hareketleri.php
│   ├── faturalar.php / fatura_olustur.php / fatura_duzenle.php / fatura_goruntule.php
│   ├── hareketler.php / hareket_ekle.php / ekstre.php
│   ├── sevkler.php / sevk_olustur.php / sevk_goruntule.php
│   ├── satis_fisleri.php / satis_fis_olustur.php / satis_fis_goruntule.php
│   ├── teklifler.php / teklif_olustur.php / teklif_goruntule.php
│   ├── kullanicilar.php / kullanici_ekle.php / kullanici_duzenle.php
│   ├── profil.php / sifre_degistir.php / firma_ayarlari.php
│   └── ...
└── cari_sistem.sql       # Veritabanı şeması (yedek)
```

## Güvenlik Modeli

### 1) Tek Giriş Noktası
- Tüm istekler `index.php` üzerinden gider.
- `index.php` `APP_LOADED` sabitini tanımlar.
- `pages/*.php` her dosyanın **ilk satırı**:
  ```php
  if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
  ```
- Bu sayede sayfalar doğrudan URL ile erişilemez.

### 2) Whitelist Router
- `index.php` içindeki `$allowedPages` dizisinde olmayan sayfa kabul edilmez.
- **Yeni sayfa eklerken hem `$allowedPages` hem de `$pageTitles` güncellenmelidir.**

### 3) CSRF Koruması
- Tüm POST işlemleri CSRF token gerektirir.
- `config.php` içinde:
  - `getCSRFToken()` — session'da yoksa üretir, döndürür.
  - `csrfField()` — `<input type="hidden" name="csrf_token" value="...">` üretir.
  - `verifyCSRFToken($token)` — `hash_equals` ile karşılaştırır.
  - `checkCSRF()` — POST ise token doğrular, başarısızsa 403.
- **Form içinde kullanım:**
  ```php
  <form method="POST">
      <?= csrfField() ?>
      ...
  </form>
  ```
- **Sayfanın başında (POST işliyorsa):**
  ```php
  checkCSRF(); // veya manuel: if ($_SERVER['REQUEST_METHOD']==='POST') { if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) { ... } }
  ```

### 4) Sıkı Kural: Yıkıcı İşlemler Asla GET ile Olmaz
- Sil/iptal/durum değiştir vb. **HER ZAMAN POST** olmalı + CSRF token.
- Buton stili: gizli form + JS submit:
  ```html
  <form method="POST" id="silForm" style="display:none">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="sil">
      <input type="hidden" name="id" id="silId">
  </form>
  <button onclick="silForm(...)">Sil</button>
  ```

### 5) Yetkilendirme
- `requireLogin()` — oturum yoksa login'e atar.
- `requireAdmin()` — admin değilse 403.
- `isAdmin()` — bool döner.
- Admin'e özel sayfalar: `kullanicilar.php`, `firma_ayarlari.php`.

### 6) Diğer
- Session cookie: `httponly`, `samesite=Strict`, secure (HTTPS varsa).
- DEBUG_MODE sabiti — production'da false. `display_errors` kapalı.
- Tüm SQL prepared statement.
- Input temizleme: `clean()`, `safeInt()`, `safeFloat()`.
- Output kaçışı: `htmlspecialchars()`.

## Veritabanı Şeması (Önemli Tablolar)

### `users`
Sistem kullanıcıları. `role` = `admin` | `muhasebe` | `kullanici`.

### `cariler`
Müşteri/tedarikçi listesi. `tip` = `musteri` | `tedarikci` | `musteri_tedarikci`. `bakiye` pozitifse müşteri bize borçlu, negatifse biz müşteriye borçluyuz.

### `stok`
Ürünler. `kdv_orani` varsayılan **0** (önceki versiyon 18'di). `raf_kodu` ile depo konumu. `aciklama` arama dahil edilir.
`alis_fiyat` = **ağırlıklı ortalama maliyet** (v3.2). Elle de düzenlenebilir ama alış faturası kesildiğinde/düzenlendiğinde/iptal edildiğinde `stokMaliyetYenidenHesapla()` ile hareket geçmişinden yeniden hesaplanır. Bkz. [Maliyet & Kâr Modülü](#maliyet--kâr-modülü-v32).

### `cariler` — plasiyer kolonları (v3.2)
- `plasiyer_id INT NULL` — atanmış plasiyer (`plasiyerler.id`).
- `faturali TINYINT(1) DEFAULT 0` — "faturalı müşteri" işareti. Prim yalnızca `faturali=1 AND plasiyer_id IS NOT NULL` carilerden hesaplanır.
- Cari formunda bu iki alan **yalnızca admin'e** görünür/düzenlenebilir; non-admin kaydında mevcut değerler korunur.

### `plasiyerler` / `plasiyer_hakedis` / `plasiyer_odeme` (v3.2)
Plasiyer (saha satış temsilcisi) prim modülü. Bkz. [Plasiyer Prim Modülü](#plasiyer-prim-modülü-v32).

### `arac_markalari` (v3.2)
Satış fişinde zorunlu araç markası seçimi için. `ad` UNIQUE, `siralama`, `is_active`. `GENEL / MARKASIZ` korumalı kayıttır (silinemez/pasife alınamaz). Yönetim menüsünden (admin) CRUD: `pages/arac_markalari.php`. Marka, fişe **ad (metin)** olarak `satis_fisleri.marka`'da saklanır — FK yok.

### `faturalar`
- `fatura_tipi`: `satis` | `alis` | `iade_satis` | `iade_alis`
- `durum`: `aktif` | `iptal`
- `fatura_no`: tip prefix + tarih + sıra (SF-, AF-, SIF-, AIF-)

### `fatura_kalemler`
Faturaya bağlı satırlar.

### `hareketler`
Cari hareket defteri. Faturalar, satış fişleri ve manuel hareketler buraya yazılır. `fatura_id` veya `satis_fis_id` doluysa o belgeye bağlıdır (manuel silinemez).

### `stok_hareketler`
Stok giriş/çıkışları. Aynı şekilde belgeye bağlı.

### `sevkler` / `sevk_kalemler`
Sevk irsaliyesi. Faturasız da olabilir.

### `satis_fisleri` / `satis_fis_kalemler` (YENİ)
**Fatura olmadan satış.** Stoktan düşer, cariye borç yazar. `odeme_tipi` = `acik_hesap` | `nakit` | `kart` | `havale`.
- `satis_fisleri.plaka` (serbest metin) + `satis_fisleri.marka` (araç markası — `arac_markalari` listesinden **zorunlu** seçim, v3.2).
- `satis_fis_kalemler.alis_fiyat` (v3.2) = satır bazlı **maliyet fotoğrafı** (satış anındaki birim maliyet). Kâr analizi geçmişe dönük sabit kalsın diye; `kar_analiz.php` bu alanı kullanır.
- Satış fişi oluştur/düzenle ekranında satır bazında **görünür/düzenlenebilir "Maliyet"** alanı + anlık kâr (`no-print`).

### `teklifler` / `teklif_kalemler`
Müşteri teklifleri. Onaylanan teklif → fatura'ya dönüştürülebilir.

### `firma_ayarlar` (YENİ)
Anahtar-değer çiftleri. Firma adı, adres, telefon, web, vergi no, sevk varsayılan formatı (a4/80mm), sevk uyarı metni, vb.
- `manuel_kalem_aktif` (v3.2): `'1'`/`'0'`. Satış fişinde "Manuel Kalem (Stoksuz)" girişine izin verilsin mi. Yönetim > Firma Ayarları'ndan (admin) yönetilir. Helper: `manuelKalemAktifMi()`. Ayar yoksa varsayılan **açık** (geriye dönük uyum).
- `satis_fis_default_format` (v3.2): `a4` / `80mm`. `satis_fis_goruntule.php` bu formatla açılır. Ayar yoksa `sevk_default_format`'a, o da yoksa `a4`'e düşer.

## Fatura Tipi → Etki Tablosu

| Tip          | Türkçe Adı           | Stok       | Cari         | Belge Prefix |
|--------------|----------------------|------------|--------------|--------------|
| `satis`      | Satış Faturası       | **Çıkış**  | **Borç**     | `SF`         |
| `alis`       | Alış Faturası        | **Giriş**  | **Alacak**   | `AF`         |
| `iade_satis` | Satış İade Faturası  | **Giriş**  | **Alacak**   | `SIF`        |
| `iade_alis`  | Alış İade Faturası   | **Çıkış**  | **Borç**     | `AIF`        |

PHP'de gruplama:
```php
if (in_array($fatura_tipi, ['satis','iade_alis'], true)) {
    // stoktan çıkar, cariyi borçlandır
} else {
    // stoğa ekle, cariye alacak
}
```

## Yeni Sayfa Eklemek

1. `pages/yeni_sayfa.php` oluştur.
2. İlk satıra `if (!defined('APP_LOADED')) { http_response_code(403); die(...); }` ekle.
3. POST işliyorsa `checkCSRF();` ekle.
4. `index.php` içinde `$allowedPages[]` ve `$pageTitles[]` güncelle.
5. `includes/header.php` içindeki accordion menüsüne ilgili gruba ekle.

## Yeni Hareket/Belge Ekleme Mantığı

Bir cari/stok hareketi oluştururken **transaction kullan**:

```php
try {
    $db->beginTransaction();
    // 1. Belgeyi (fatura/fiş/sevk) oluştur, ID'sini al
    // 2. Kalemleri ekle
    // 3. Stok güncelle (varsa)
    // 4. stok_hareketler kaydı
    // 5. cari hareketler kaydı
    // 6. cariler.bakiye güncelle
    $db->commit();
} catch (Exception $e) {
    $db->rollBack();
    // hata göster
}
```

Bir belgeyi **iptal ederken** aynı işlemleri tersine yap (stoğu geri ekle, cari bakiyeyi geri al, hareketleri sil/iptal işaretle).

## Firma Bilgileri Kullanımı

Sevk fişi, satış fişi, fatura yazdırma şablonlarında firma bilgilerini **hardcode etme**. Bunun yerine:

```php
$firmaAd = getFirmaAyar('firma_ad');
$adres   = getFirmaAyar('firma_adres');
// vs.
```

Ayar admin tarafından `pages/firma_ayarlari.php` üzerinden değiştirilebilir.

Anahtarlar:
- `firma_ad`, `firma_baslik` (kısa marka adı)
- `firma_adres`, `firma_tel`
- `firma_web1`, `firma_web2`
- `firma_vergi_no`, `firma_vergi_dairesi`
- `sevk_uyari` (sevk fişi alt metni)
- `sevk_default_format` = `a4` veya `80mm`

## Yazdırma Formatları

- **A4 (default):** `@media print { @page { size: A4; ... } }`. Fatura ve sevk fişi 2 nüsha (firma + müşteri).
- **80mm Termal:** `@media print { @page { size: 80mm auto; ... } }`. Monospace font, dar kolon. Sevk ve satış fişi destekler.

Kullanıcı `?format=a4` veya `?format=80mm` query param ile seçer. Varsayılan `firma_ayarlar.sevk_default_format`'tan gelir.

## Helper Fonksiyonlar (config.php)

| Fonksiyon                     | Açıklama                                    |
|------------------------------|---------------------------------------------|
| `getDB()`                    | PDO bağlantısı döner                        |
| `clean($s)`                  | HTML/tag temizle, trim                      |
| `safeInt($v)`                | Güvenli int'e çevir                         |
| `safeFloat($v)`              | Güvenli float'a çevir                       |
| `formatMoney($v)`            | TR formatlı para (1.234,56)                 |
| `getCSRFToken()`             | Token üret/getir                            |
| `csrfField()`                | `<input type="hidden">` döner               |
| `verifyCSRFToken($t)`        | bool                                        |
| `checkCSRF()`                | POST ise doğrular, başarısızsa 403          |
| `requireLogin()`             | Giriş zorunlu                               |
| `requireAdmin()`             | Admin zorunlu                               |
| `isAdmin()`                  | bool                                        |
| `logActivity($eylem, $aciklama)` | activity_log tablosuna yazar           |
| `generateFaturaNo($db, $tip)` | Tip'e göre sıralı fatura no                |
| `generateSatisFisNo($db)`    | Satış fişi numarası (SAT-)                  |
| `faturaTipiAd($tip)`         | İnsan dilinde adı                           |
| `faturaIadeMi($tip)`         | İade tipi mi?                               |
| `getFirmaAyar($anahtar=null)` | Tek değer veya tüm ayarlar (cached)        |
| `setFirmaAyar($anahtar, $deger)` | Ayar kaydet                             |
| `manuelKalemAktifMi()`       | Satış fişinde stoksuz manuel kalem açık mı (v3.2) |
| `sendMail($to, $subject, $body)` | E-posta gönder                          |
| `generatePassword($len=10)`  | Rastgele şifre                              |

### `includes/stok_helper.php` (v3.2)
| Fonksiyon | Açıklama |
|-----------|----------|
| `stokMaliyetYenidenHesapla($db, $stok_id): ?float` | Ürünün ağırlıklı ortalama maliyetini stok hareket geçmişinden hesaplar, `stok.alis_fiyat`'a yazar. Alış hareketi yoksa `null` döner ve **dokunmaz**. |
| `stokMaliyetYenidenHesaplaCoklu($db, array $ids): int` | Toplu; güncellenen ürün sayısını döner. |
| `yeniStokKodu($db): string` | Sıradaki otomatik stok kodu (son kod +1). |
| `stokSiparisAnaliz($db, $satisGun, $kapsamaGun, $oluGun, $kategoriId): array` | Sipariş önerisi + envanter değeri + ölü stok + negatif stok — tek geçişte. `pages/siparis_onerisi.php` sadece bunu render eder. Satış hızı: `stok_hareketler` çıkış (satış fişi/mobil POS/satış faturası; iade_alis + sayım hariç). |
| `urunOlustur($db, array $v, int $userId): array` | **Yeni ürün oluşturmanın tek kaynağı.** `stok_ekle.php` + `api_urun_hizli_ekle.php` bunu kullanır. Transaction'ı ÇAĞIRAN yönetir. Barkod boşsa oto EAN-13, `miktar>0` ise açılış hareketi. Hata → `InvalidArgumentException`. **`logActivity` ÇAĞIRMAZ** (aşağıdaki uyarı). Döner: `[id,kod,barkod,ad,birim,alis_fiyat,satis_fiyat,kdv_orani,miktar]`. |

> **logActivity + transaction:** `activity_log` artık `initDB()`'de oluşuyor; `logActivity()` sadece INSERT (v3.2'de düzeltildi — eskiden her çağrıda `CREATE TABLE` → implicit commit → transaction erken kapanıyordu). Yine de konvansiyon: `logActivity()` **`$db->commit()`'ten SONRA** çağrılır (rollback olan işlem loglanmasın).

## Geliştirici İpuçları

1. **DEBUG_MODE:** Geliştirme için `config.php` içinde `define('DEBUG_MODE', true);` yap. Production'da kapat.
2. **Migration:** Schema değişiklikleri `initDB()` içinde `ALTER TABLE IF NOT EXISTS` benzeri yaklaşımla yapılıyor. Yeni sütun eklerken aynı pattern'i takip et.
3. **Cari bakiye doğrulama:** Hareket sonrası test etmek için cari ekstresinin toplam `borc - alacak` ile `cariler.bakiye` eşitliğini kontrol et.
4. **Yazdırma testi:** Chrome → Ctrl+P → Görünüm:Yazıcı → 80mm formatı için kağıt: "Custom" → Width: 80mm.
5. **Stok negatif olabilir mi?** Şu an evet (kontrol yok). İstersen `stok_olustur`/`fatura_olustur`'a `$miktar > stok.miktar` kontrolü eklenebilir.

## Gelecek: TURMOB API Entegrasyonu (Henüz Yok)

Sonraki sürümde TURMOB e-Fatura/e-Arşiv API'sinden:
- Gelen faturaları otomatik içe aktarma → `faturalar` (`alis` tipinde) + `fatura_kalemler` + stok hareketleri.
- Karşı tarafı `cariler`'e otomatik kayıt (vergi no varsa eşleştir).
- Cron job ile periyodik çekme.

İmplementasyon noktaları:
- Yeni dosya: `includes/turmob_api.php` (kimlik doğrulama, fetch).
- Yeni sayfa: `pages/turmob_import.php` (manuel tetik + otomatik log).
- Ayarlar: `firma_ayarlar` tablosuna `turmob_user`, `turmob_pass`, `turmob_endpoint`.
- Eşleştirme: Önce vergi_no ile cari ara, yoksa otomatik oluştur.
- Stok eşleştirme: Ürün kodu/barkod varsa eşle, yoksa "tanımsız ürünler" listesine düşür.

## Bilinen Eksikler / İyileştirme Fırsatları

- Stok seri/lot takibi yok.
- Çoklu para birimi yok (kasa kayıtlarında para birimi alanı var ama dönüşüm/raporlama tek-para-birimi).
- Raporlama (yaşlandırma, kar/zarar) yok.
- Excel export yok.
- E-Fatura/e-Arşiv XML export yok.
- POS komisyon oranı takibi yok (brüt tutar üzerinden).
- Fatura/satış fişi kesilirken kasa hareketi OTOMATİK oluşturulmuyor — manuel tahsilat/tediye/gelir/gider gerekiyor (tasarım kararı).

## Kasa & Banka Modülü (v3)

**Şema:**
- `kasalar` — nakit / banka / pos hesapları. Tek tablo, `tip` alanıyla ayrılır. `acilis_bakiye` ve `bakiye` ayrı tutulur (mevcut bakiye hareketlerle güncellenir).
- `kasa_hareketler` — kasaya giriş/çıkış. Alanlar: `tip` (giris|cikis), `islem_tipi` (tahsilat|tediye|virman|gelir|gider|acilis), `tutar`, `kasa_bakiye` (hareket sonrası), `cari_id`, `hareket_id` (cari hareketi bağı), `karsi_kasa_id`+`karsi_hareket_id` (virman için), `fis_no`.
- `hareketler.kasa_hareket_id` — cari hareketinden kasa hareketine geri-link.

**Fiş No Önekleri:**
- `TH` — Tahsilat, `TD` — Tediye, `VR` — Virman, `GL` — Gelir, `GD` — Gider, `AC` — Açılış.

**İşlem Tipi → Etki:**

| İşlem      | Kasa  | Cari Bakiyesi | Çift Kayıt |
|------------|-------|---------------|------------|
| Tahsilat   | Giriş | -tutar (alacak)| Cari hareketi (alacak) |
| Tediye     | Çıkış | +tutar (borç) | Cari hareketi (borç) |
| Virman     | Çıkış+Giriş | Etkilemez | 2 kasa hareketi (kaynak-hedef) |
| Gelir      | Giriş | Etkilemez | Yok |
| Gider      | Çıkış | Etkilemez | Yok |
| Açılış     | Giriş veya Çıkış | Etkilemez | Yok (kasa kaydı içinde) |

**Yardımcı Fonksiyonlar (config.php):**
- `kasaHareketYaz(PDO $db, array $h)` — transaction içinde çağrılır, kasa bakiyesini günceller, kasa hareketi yazar, ID döner. Negatif/sıfır tutar atarsa exception fırlatır. Kasa kilitlenir (`FOR UPDATE`).
- `generateKasaFisNo($pdo, $islem)` — Önekli fiş numarası üretir.
- `kasaTipiAd($tip)` / `kasaIslemAd($islem)` — Etiket çevirici.

**Silme Mantığı (kasa_hareket_sil.php):**
1. Kasa bakiyesini hareket tutarınca geri al.
2. `hareket_id` doluysa cari hareketini ve cari bakiyesini geri al.
3. `karsi_hareket_id` doluysa virman karşı tarafını da geri al.
4. Açılış hareketi silinemez — kasa düzenle'den 0 yapılır.

**Sayfa Listesi:**
- `kasalar.php` — liste + bakiye widgetları
- `kasa_ekle.php` / `kasa_duzenle.php` — kasa CRUD (açılış bakiyesi otomatik açılış hareketi yazar)
- `kasa_ekstre.php` — kasa hareket dökümü, tarih/işlem filtresi, yazdırma
- `kasa_tahsilat.php` — cariden tahsilat
- `kasa_tediye.php` — cariye/tedarikçiye ödeme
- `kasa_virman.php` — kasalar arası transfer (çift kayıt)
- `kasa_gelir.php` / `kasa_gider.php` — cari dışı gelir/gider
- `kasa_hareket_goruntule.php` — tek hareket detayı
- `kasa_hareket_sil.php` — admin-only, onay ekranı, tüm bağlantıları geri alır

---

**Son güncelleme:** v3.1 — Mayıs 2026 (kasa hareketi düzenleme + stok raporu (kritik/biten/hareket/tüm envanter) + stok sayım modülü (taslak/onayla → otomatik stok düzeltme) + CSV export (envanter, stok hareketleri, cari ekstre, kasa ekstre, cariler listesi) + birden fazla yer için Excel butonu + birkaç başarı mesajı linkindeki PHP escape bug fix).
**Önceki:** v3 — kasa & banka modülü (çoklu kasa, tahsilat/tediye/virman/gelir/gider, kasa ekstresi, dashboard'da kasa toplamları, kasa hareketi düzenle/sil).
**Önceki:** v2 — güvenlik sıkılaştırma + iade faturaları + satış fişleri + 80mm sevk + firma ayarları + accordion menü + raf kodu + KDV %0 varsayılan.

## Stok Sayım (v3.1)

**Akış:**
1. `stok_sayim_olustur` — başlık + opsiyonel ön-yükleme (tüm aktif ürünler veya seçili kategori ürünleri sistem miktarlarıyla otomatik eklenir)
2. `stok_sayim_duzenle` — kalemleri tek tek ekle/sil, sayılan miktarları gir, anlık fark hesaplaması (JS)
3. **Onayla** — taslak → onaylı. Sıfır olmayan fark için her kalem için `stok_hareketler` tablosuna `sayim_fazla` veya `sayim_eksik` hareketi yazılır, `stok.miktar` sayılan değere getirilir
4. **İptal** — taslak → iptal, stok dokunulmaz

**Şema:**
- `stok_sayim` — fis_no (SYM2026####), tarih, kategori_id (opsiyonel filtre), durum (taslak|onayli|iptal), toplam_fark_adet, toplam_fark_tutar, onaylayan, onay_tarih
- `stok_sayim_detay` — sistem_miktar (anlık snapshot), sayilan_miktar, fark, birim_fiyat (alış fiyatı), fark_tutar
- `stok_hareketler.sayim_id` — sayımdan gelen hareketin geri-linki

**Önemli:** sistem_miktar kaleme eklenirken o anki `stok.miktar` snapshot olarak yazılır, sonradan stok hareketi olursa snapshot bozulur. Onay öncesi sayım fişini olabildiğince hızlı kapatmak iyi pratiktir.

## CSV Export (v3.1)

Tüm export sayfaları `pages/export_*.php` altında. Router (`index.php`) bunları header.php'den ÖNCE handle eder ki "headers already sent" olmasın. UTF-8 BOM + noktalı virgül ayraç — Excel TR direkt açar. Yardımcı: `exportCSV($filename, $headers, $rows)`.

- `export_envanter` (tab: kritik|biten|hareket|tumu, kategori_id, bas/bit)
- `export_stok_hareket` (stok_id, tip, bas, bit)
- `export_cari_ekstre` (cari_id boşsa tüm cariler özet; doluysa ekstre)
- `export_kasa_ekstre` (id zorunlu, bas/bit ops)

## Araç Markası Zorunluluğu (v3.2)

- `arac_markalari` tablosu (`ad` UNIQUE, `siralama`, `is_active`). `initDB()` ilk kurulumda ~30 marka + `GENEL / MARKASIZ` seed'ler.
- **CRUD:** `pages/arac_markalari.php` — Yönetim menüsü, `requireAdmin()`. `GENEL / MARKASIZ` korumalı (sabit `ARAC_MARKA_KORUMALI`).
- **Zorunluluk:** `satis_fis_olustur.php` — marka seçilene kadar ürün ekleme alanı + barkod JS ile kilitli (`markaKilidiGuncelle`). Sunucu tarafı **beyaz liste** doğrulaması (POST'taki marka aktif listede yoksa reddet — çift HTML-kodlama sorununu da önler).
- `satis_fis_duzenle.php` — eski serbest-metin marka listede yoksa `array_unshift` ile eklenir ki fiş kaydedilebilsin.
- Marka fişte metin olarak saklandığı için markayı silmek/düzenlemek geçmiş fişleri bozmaz.

## Maliyet & Kâr Modülü (v3.2)

### Model: Hareketli ağırlıklı ortalama maliyet
`stok.alis_fiyat` = ürünün ağırlıklı ortalama alış maliyeti. **Sadece gerçek alış girişleri** ortalamayı etkiler:
- Açılış stoğu (`stok_hareketler.fatura_id IS NULL`, `hareket_tipi='giris'`)
- Aktif `alis` tipi faturaların giriş satırları

Müşteri iadesi (`iade_satis`) girişi, sayım fazlası, çıkışlar → yalnızca eldeki miktarı etkiler, **maliyeti değiştirmez**. `birim_fiyat=0` olan alış satırları harmanlanmaz.

### Tersine çevirme yok — her zaman geçmişten türet
Alış faturası **düzenlenince/iptal edilince** ortalamayı geri almaya çalışmayız; `stokMaliyetYenidenHesapla()` etkilenen ürünlerin maliyetini `stok_hareketler` geçmişinden **baştan** hesaplar. Çağrıldığı yerler:
- `fatura_olustur.php` — `alis` faturası sonrası (`$maliyetEtkilenen`)
- `fatura_duzenle.php` — eski + yeni kalemlerdeki tüm ürünler
- `faturalar.php` — fatura iptalinde
- `stok_duzenle.php` — "Maliyeti yeniden hesapla" butonu (`action=maliyet_hesapla`)

**Alış faturası giriş hareketine** artık indirimli net birim fiyat yazılır (`net_tutar/miktar`) — gerçek birim maliyet.

### Satır bazlı maliyet fotoğrafı
`satis_fis_kalemler.alis_fiyat` = satış anındaki birim maliyet. `satis_fis_olustur/duzenle` ve `api_satis_kaydet` doldurur (boşsa `stok.alis_fiyat`'tan). `kar_analiz.php` maliyeti artık `sk.alis_fiyat`'tan hesaplar (eskiden `s.alis_fiyat` — geriye dönük kayardı).

### Müşteri maliyeti GÖRMEZ
Satış fişi çıktısında (`satis_fis_goruntule.php`) maliyet/kâr paneli `no-print` sınıfıyla — sadece ekranda, personele. Satır bazlı kâr göstergeleri de `no-print`.

### Yükseltme paketi
`migrations/2026_08_30_maliyet_altyapisi.php` — CLI, dry-run varsayılan, `--apply` ile uygular. Sütun + backfill + tüm ürünlerin maliyetini geçmişten yeniden hesaplar. `maliyet_migration_log` denetim tablosu. (initDB zaten sütun+backfill'i otomatik yapar; paket asıl olarak toplu yeniden-hesap + rapor için.)

## Hızlı Ürün Ekleme (v3.2 — Faz 2)

Satış fişi oluştururken stokta olmayan ürünü anında kart olarak açıp fişe ekleme.

- **Buton:** `satis_fis_olustur.php` → "Hızlı Ürün Ekle" (araç markası seçili değilse kilitli). Barkod okutulup bulunamayınca çıkan uyarıda da "Yeni ürün olarak ekle" kısayolu (barkod modal'a taşınır).
- **Modal alanları:** ad*, kod (boş=oto), barkod (boş=oto), kategori, birim, raf, **alış fiyatı***, **kâr oranı %** (maliyet üzeri — opsiyonel yardımcı), **satış fiyatı***, KDV, eldeki miktar (varsayılan 0), min. miktar.
  - Canlı hesap: alış + marj% → satış; satış elle → marj alanı güncellenir; bilgi satırı "birim kâr + satıştan marj".
- **Endpoint:** `pages/api_urun_hizli_ekle.php` — JSON POST, CSRF (`api_satis_kaydet` ile aynı desen), `api_` prefix → standalone. `urunOlustur()` çağırır, JSON döner.
- **JS akışı:** başarıda ürün `#urunArama` select'ine `<option>` olarak eklenir (sonraki arama/barkod için) + `kalemEkle()` ile fişe 1 adet olarak düşer. Satır maliyeti = yeni ürünün alış fiyatı (snapshot).
- **Kapsam:** sadece YENİ ürün. Mevcut ürünün fiyatını değiştirmez. Açılış stoğu 0 bırakılırsa satışta stok eksiye düşer (sonra alış faturasıyla düzeltilir).
- Ürün oluşturma mantığı `stok_ekle.php` ile **ortak** (`urunOlustur()`) — iki yol asla ayrışmaz.

## Sipariş Önerisi & Envanter Analizi (v3.2 — Faz 3)

`pages/siparis_onerisi.php` — **Stok Yönetimi > Sipariş Önerisi**. Sunum katmanı; tüm hesap `stokSiparisAnaliz()`'te (includes/stok_helper.php).

- **Sipariş önerisi:** `önerilen = (günlük_ort_satış × kapsama_günü) + min_miktar − mevcut`. Yalnızca `önerilen > 0` ve (satış olmuş **veya** stok ≤ min) ürünler. Aciliyet: kritik (mevcut ≤ 0) / yüksek (≤7 gün kaldı) / orta (≤ kapsama) / düşük. Aciliyet + kalan gün sıralı. Adetli birimlerde `ceil()`.
- **Satış hızı kaynağı:** `stok_hareketler` `hareket_tipi='cikis'`, `iade_alis` ve iptal fatura hariç. (Not: mobil POS çıkış kaydı v3.2'de düzeltildi — öncesi eksik.)
- **Envanter değeri:** Σ (miktar × alis_fiyat), sadece miktar > 0.
- **Ölü stok:** miktar > 0 **ve** son çıkış ≥ N gün önce (veya hiç). "Bağlı sermaye" = Σ değer.
- **Negatif stok (A):** miktar < 0 olanlar ayrı bölümde — stok sayımı / eksik alış girişi işareti.
- Filtreler GET: `satis_gun` (15/30/60/90/180), `kapsama_gun`, `olu_gun`, `kategori_id`.

**Ayrıca (A):** `satis_fis_olustur.php` satırlarında stok yeterlilik uyarısı — istenen miktar (aynı ürünün tüm satırları toplamı) eldeki stoğu aşınca kırmızı "⚠ Stok yetersiz". Engelleme yok (negatif stoğa izin var).

## Mükerrer Ürün Koruması (kalem giren tüm ekranlar)

Aynı stok kartının bir belgede birden fazla satıra girmesini engeller.

- **İstemci (`assets/js/kalem_mukerrer.js` → `mukerrerKalemKontrol(urunId, miktar, opts)`):**
  `footer.php` ile tüm sayfalara yüklenir (vanilla JS, jQuery'siz). Ürün ekleme
  fonksiyonları (`stokUrunEkle` / `urunEkle`) `kalemEkle()` çağırmadan ÖNCE bunu
  çağırır: ürün zaten bir kalem satırındaysa `confirm()` sorar → onayda o satırın
  `miktar[]` inputu artırılır (input/change event + `opts.recalc()`), satır yeşil
  vurgulanır ve `scrollIntoView`. `true` dönerse çağıran yeni satır AÇMAZ.
  Çağrılar `window.mukerrerKalemKontrol && ...` ile korumalı (fragment modunda script
  yüklenmezse sessizce atlar). `opts`: `rowSelector` (varsayılan `.kalem-card`;
  teklif/sevk `#kalemContainer .card`), `qtySelector`, `recalc`, `birim`.
  urun_id boş/0 (stoksuz manuel kalem) → kontrol yok. Barkod akışı zaten kendi
  içinde adet artırıyor, dokunulmadı.
- **Sunucu (`config.php → mergeMukerrerKalemler(array $cols): array`):** güvenlik ağı.
  POST'taki paralel kalem dizilerinde aynı `urun_id` birden fazla satırdaysa tek
  kaleme birleştirir: miktar toplanır, `birim_fiyat` = Σ(miktar×fiyat)/Σmiktar,
  `indirim_orani` = tutara göre ağırlıklı ort. → **ara_toplam / kdv / indirim
  DEĞİŞMEZ**. `birim`/`kdv_orani`/`urun_ad` ilk satırdan. Manuel kalemler ve
  miktarsız satırlar dokunulmadan taşınır. `< 2` satır veya tekrar yoksa dizi
  aynen döner.
- **Çağrı yerleri:** `fatura_olustur/duzenle`, `satis_fis_olustur/duzenle`,
  `teklif_olustur`, `sevk_olustur` — POST dizileri okunduktan hemen sonra.
  `api_satis_kaydet.php` (mobil POS) kendi içinde `$kalem_verileri`'ni `stok_id`'ye
  göre birleştirir (aynı ağırlıklı ortalama mantığı). `mobil_pos.php` sepeti zaten
  `stok_id` ile birleştiriyor.

## Alış Faturası XML İçe Aktarma (admin — Fatura & Satış grubunda)

Sorun: alış faturalarını stok kartlarıyla eşleştirerek elle girmek çok zaman alıyordu (yüksek hacim,
50+ fatura/ay). Çözüm OCR **değil** — tedarikçiler zaten e-Fatura/e-Arşiv kestiği ve XML'e TÜRMOB
üzerinden erişilebildiği için, **UBL-TR XML'i doğrudan ayrıştırıp taslak fatura üretme** yoluna gidildi.
Kapalı devre (dosya yerelden yüklenir, hiçbir yere gönderilmez), OCR'dan çok daha güvenilir (metin
tahmini değil, yapılandırılmış veri).

### Tablolar
- `xml_ice_aktar` — taslak fatura başlığı: `ettn` (UNIQUE, mükerrer yükleme engeli), fatura no/tarih,
  tedarikçi VKN/unvan, eşleşen `cari_id`, XML'in kendi toplamı (`xml_genel_toplam`, doğrulama için),
  `durum` (bekliyor/onaylandi/reddedildi), onaylanınca `fatura_id`.
- `xml_ice_aktar_kalem` — XML satırları **bire bir** korunur (denetim izi): tedarikçi kod/ad, miktar,
  birim, birim_fiyat, kdv_orani, `xml_satir_toplam`, eşleşen `stok_id`, `eslesme_kaynagi`,
  `orijinal_kdv_orani` (KDV-dahil dönüşümü uygulanmışsa XML'in gerçek KDV oranı burada saklanır — bkz. aşağı).
- `tedarikci_urun_eslesme` — öğrenilen (cari_id, tedarikçi_kod) → stok_id eşleşmesi. `UNIQUE(cari_id, tedarikci_kod)`,
  `ON DUPLICATE KEY UPDATE` ile onaylandıkça güncellenir. Her onaydan sonra otomatik yazılır.

### Ayrıştırıcı (`includes/ice_aktar_helper.php` → `iceAktarUblOku()`)
- **DOMDocument + DOMXPath, `local-name()` tabanlı XPath** — entegratörler arası namespace URI/prefix
  farklılıklarına dayanıklı (Logo/Mikro/Foriba/Uyumsoft/İzibiz vb. hepsi farklı prefix kullanabilir).
- **Satır tutarı HER ZAMAN `LineExtensionAmount`'tan türetilir** (KDV hariç, iskonto sonrası net);
  `birim_fiyat = net/miktar`, `indirim_orani` her zaman 0. Entegratörün iskontoyu `AllowanceCharge` ile
  mi yoksa başka türlü mü temsil ettiği önemsiz — toplam XML ile bire bir tutar. Bu bilinçli bir
  basitleştirme: doğruluk kaynağı olarak tek bir alana güvenmek, çoklu senaryo ayrıştırmaktan güvenli.
- KDV oranı iki olası konumdan denenir (`ClassifiedTaxCategory` veya `TaxSubtotal/TaxCategory/Percent`);
  bulunamazsa satır `dikkat=1` işaretlenir (0 varsayılmaz, sessizce yanlış KDV'ye düşmesin diye).
- VKN/TCKN: `PartyIdentification/ID[@schemeID]` içinde VKN/TCKN şemalısı aranır, yoksa 10-11 haneli
  sayısal ID fallback. Bireysel tedarikçi (TCKN) → `Person/FirstName`+`FamilyName`.
- Birim kodu haritası (`iceAktarBirimCevir`): C62/NIU→Adet, KGM→Kg, LTR→Lt, MTR→Mt, MTK/MTQ, PA/PK→Paket, BX→Kutu.

### Eşleştirme (`iceAktarUrunEslestir()`) — öncelik sırası
1. Hafıza, tedarikçi kodu (`tedarikci_urun_eslesme`, cari_id+kod)
2. Hafıza, tedarikçi adı
3. Stok kodu tam eşleşmesi (tedarikçi bizim kodumuzu biliyorsa — `BuyersItemIdentification` varsa öncelik)
4. Ad benzerliği (`iceAktarBenzerlikSkoru` — `similar_text()` %60 + Jaccard kelime örtüşümü %40,
   ≥75 ise otomatik öner, 40-75 arası "öneriler" listesine düşer, altı hiç önerilmez)

### Faturaya dönüştürme (`iceAktarFaturayaDonustur()`)
`fatura_olustur.php`'nin `alis`/`iade_alis` dallarıyla **birebir aynı** stok yönü + cari borç/alacak
yönü + `stokMaliyetYenidenHesaplaCoklu()` çağrısı — ayrı bir hesap yolu icat edilmedi, kod tekrarı
bilinçli (fatura_olustur.php'yi bozma riskini almamak için).

**Güvenlik kuralı:** transaction açılmadan ÖNCE tüm kalemler doğrulanır (stok_id dolu, miktar>0, ad
boş değil) — tek bir eşleşmemiş satır bile varsa **hiçbir şey yazılmadan** reddedilir. (İlk sürümde
eşleşmemiş satırlar sessizce atlanıyordu ve bu, sıfır/eksik tutarlı bir fatura oluşturabiliyordu —
canlı testte yakalanıp düzeltildi.)

### KDV dahil fiyat dönüşümü (firma özel işleyiş)

Bu firmada stok kartlarına maliyet/satış fiyatı **KDV dahil** tek fiyat girilir, `stok.kdv_orani`
bilinçli olarak **0** bırakılır (KDV'nin çalışan tarafından tekrar eklenip zarar ettirmesini önlemek
için — kullanıcı onayıyla: "hemen hemen tüm ürünlerde" uygulanan bir kural, `fiyat_sorgula.php` de
bu varsayıma göre çalışır). XML içe aktarma taslak yazarken bunu taklit eder:

- `iceAktarKdvDahilAktifMi()` (`includes/ice_aktar_helper.php`) — `firma_ayarlar.ice_aktar_kdv_dahil`
  okur (varsayılan `'1'` = açık; `getFirmaAyar()`'ın process-içi statik cache'i nedeniyle değişiklik
  bir sonraki HTTP isteğinde etkili olur).
- `iceAktarDosyaIsle()` içinde, açıksa: her kalemin net birim fiyatına kendi KDV oranı eklenip
  **brüt tek fiyata** çevrilir, `xml_ice_aktar_kalem.kdv_orani` **0** yazılır, XML'in gerçek oranı
  `orijinal_kdv_orani`'na taşınır. Toplam (`xml_satir_toplam`/genel toplam) değişmez — sadece KDV'nin
  nerede göründüğü değişir (matematiksel olarak nötr).
- `iceAktarFaturayaDonustur()` bu dönüşüme **kayıtsızdır** (agnostik) — kalemdeki `kdv_orani` ne ise
  onu satıra yazar; dönüşüm sadece taslak yazma anında, tek bir izole adımda uygulanır.
- Onay ekranında (`alis_fatura_ice_aktar_onay.php`) `orijinal_kdv_orani` doluysa mavi bir bilgi notu
  gösterilir: *"XML KDV: %20 — fiyata dahil edildi"*.
- `iceAktarUblOku()` ayrıca `cac:Item/cbc:ModelName` varsa ürün adının sonuna parantezle ekler
  (örn. "MESNET (PEUGEOT)") — yalnızca taslak satırının görünen adında, mevcut stok kartını değiştirmez.
- Gerçek bir üretim faturasıyla (PSA Otomotiv, ETTN doğrulanmış) uçtan uca doğrulandı: XML'in kendi
  `PayableAmount` (brüt, KDV dahil) toplamı 2436,30 → dönüşüm sonrası taslakta birim fiyat 2436,30
  (KDV dahil) + KDV oranı 0 olarak yazıldı, fatura oluşturma sonrası `ara_toplam=genel_toplam=2436.30`,
  `kdv_toplam=0.00` — XML'in beyan ettiği toplamla birebir örtüştü.

### Reddedilen taslaklar — geri alma / silme
ETTN mükerrer kontrolü `durum`'dan bağımsız çalışır (`WHERE ettn=?`, `durum` filtresi yok) — yani
reddedilen bir fatura XML'i tekrar yüklenirse yine "mükerrer" diye atlanır. Kullanıcı talebiyle iki
işlem eklendi (`pages/alis_fatura_ice_aktar.php`, yalnızca `durum='reddedildi'` satırlara uygulanır,
`onaylandi` kayıtlara asla dokunmaz):
- **`action=geri_al`** — `UPDATE xml_ice_aktar SET durum='bekliyor'` — dosyayı yeniden yüklemeden
  taslağı tekrar "Onay Bekleyen Taslaklar" listesine döndürür.
- **`action=sil`** — önce `durum='reddedildi'` olduğunu `SELECT` ile doğrular, sonra
  `xml_ice_aktar_kalem` + `xml_ice_aktar` satırlarını siler — ETTN kilidi kalkar, aynı XML sıfırdan
  yüklenebilir. Silme öncesi durum kontrolü bilinçli: onaylanmış (faturaya dönüşmüş) bir kaydın
  yanlışlıkla silinmesini engeller.

### Sayfalar
`alis_fatura_ice_aktar` (yükleme — `.xml` çoklu veya `.zip`; `ZipArchive` ile açılır, `SplFileInfo`
uzantı kontrolü; bekleyen taslaklar + son işlenenler listesi — reddedilenler için geri al/sil butonları), `alis_fatura_ice_aktar_onay`
(tek taslak: cari/tip/tarih düzenlenebilir, kalem tablosu select2 ile stok eşleştirme, canlı toplam +
XML toplamıyla uyum uyarısı, "Hızlı Ürün Ekle" `api_urun_hizli_ekle.php`'yi AJAX ile yeniden kullanır —
ayrı bir ürün oluşturma yolu yazılmadı).

## Kredi Kartı Takip Modülü (admin — kendi menü grubu)

Cari hesaplardan **bağımsız** kart defteri. Felsefe: veriyi türet, kalıcı state minimum.

### Tablolar (`initDB`, `kk_` öneki)
- `kk_kartlar` — banka_ad, kart_adi, son_dort, kart_limiti, **kesim_gunu** (1–31), **son_odeme_gun_farki**, asgari_oran, **taksit_ilk_ekstre** (`ayni`/`sonraki`), odeme_kasa_id (FK kasalar), **devir_bakiye** + devir_son_odeme, renk, is_active.
- `kk_harcamalar` — kart_id, tarih, tutar, aciklama, isyeri, kategori, taksit_sayisi, **tip** (`harcama`/`iade`/`faiz`/`aidat`/`nakit_avans`), cari_id (bilgi), durum (`aktif`/`iptal`).
- `kk_taksitler` — harcama başına N satır (**tek çekim = 1 satır**). `ekstre_donem` (kesim tarihi) + `son_odeme_tarihi` + `tutar`. **Ekstre görünümünün tek kaynağı.** Harcama ekle/düzenle/iptal → `kkHarcamaTaksitleriYaz()` yeniden üretir. CASCADE.
- `kk_ekstreler` — kesimi geçmiş dönemlerin lazy snapshot'ı. `UNIQUE(kart_id, kesim_tarihi)`, UPSERT ile güncellenir (id korunur → `kk_odemeler.ekstre_id` kırılmaz). onceki_devir zincirlenir.
- `kk_odemeler` — kart_id, ekstre_id (opsiyonel), tarih, tutar, kasa_id + kasa_hareket_id, tip.

### Helper (`includes/kredi_karti_helper.php`, config.php sonunda require)
- `kkEkstreDonem($tarih, $kesimGunu)` — işlem günü ≤ o ayın (sıkıştırılmış) kesim günü ise bu ayın kesimi, değilse gelecek ay. `kkClampDay` 29–31 → ayın son günü.
- `kkTaksitPlaniUret($kart, $tarih, $tutar, $N, $tip)` — N>1 ve `taksit_ilk_ekstre=sonraki` ise ilk taksit +1 ay. Kuruş farkı 1. taksite. `iade` → eksi tutar, tek satır. `faiz`/`aidat`/`nakit_avans` → taksitsiz.
- `kkKartOzet($db, $kart)` — toplam_yukumluluk (devir + tüm taksit − ödeme), guncel_borc (kesilmiş+açık döneme kadar), donem_ici, vadesi_gecmis (devir yalnız ilk dönemin son ödemesi geçtiyse veya devir_son_odeme geçmişse), kullanilabilir_limit, gecikmis/yaklasan bayrakları.
- `kkProjeksiyon($db, $kart, $ay=12)` — açık dönemden itibaren dönem başına taksit toplamı (boş dönemler dahil kesintisiz seri).
- `kkEkstreleriGuncelle($db, $kartId)` — **idempotent**; ilk dönemden son kapanmış döneme kadar ay ay snapshot. Ödeme mahsubu: işaretli ekstreye doğrudan, işaretsiz genel ödemeler en eskiden FIFO. Devir → ilk snapshot'ın onceki_devir'i. `kkKartlarOzet` ve `kredi_karti_detay` açılışında çağrılır.
- `kkYaklasanOdemeler($db, $ufukGun)` — dashboard/rapor için gecikmiş + N gün içinde son ödemeli kartlar.

### Sayfalar (hepsi `requireAdmin()`)
`kredi_kartlari` (kart CRUD tek dosyada, `?duzenle=`), `kredi_karti_detay` (özet + ekstre listesi + projeksiyon + harcama/ödeme; POST action: harcama_sil/harcama_iptal/odeme_ekle/odeme_sil), `kk_harcama_ekle` (+ `kk_harcama_duzenle` sarmalayıcı; JS taksit önizleme server algoritmasını birebir kopyalar), `kk_ekstre_goruntule` (yazdırılabilir, kart+dönem), `kk_harcamalar` (birleşik filtreli liste), `kk_rapor`.

### Kasa entegrasyonu
Ekstre ödemesinde kasa seçildiyse `kasaHareketYaz(islem_tipi:'gider')` çıkış; ödeme silinince kasa hareketi silinip `updateKasaBakiye`. `logActivity` transaction dışında.

### Kategoriler
`firma_ayarlar.kk_kategoriler` — düzenlenebilir JSON dizi; `kkKategoriler()` okur, yoksa varsayılan liste.

## Plasiyer Prim Modülü (v3.2 — Faz 4)

Faturalı müşterilere plasiyer atanır; plasiyer o müşteriden **tahsil edilen** tutar üzerinden % prim kazanır.

### Tasarım — hak ediş `hareketler`'den TÜRETİLİR (hook yok)
`includes/plasiyer_helper.php → plasiyerHakedisSenkronize($db)` `hareketler` tablosunu tarar:
- Prim olayı = `belge_tipi='Tahsilat'` AND `alacak>0`
- Cari koşulu = `faturali=1` AND `plasiyer_id` atanmış
- Milat = `firma_ayarlar.plasiyer_baslangic` (ilk kurulumda **bugün** — geriye dönük hesap YOK)
- Her tahsilat için `plasiyer_hakedis` satırı; `prim_orani` **snapshot** (sonra oran değişse geçmiş sabit)
- `UNIQUE(hareket_id)` mükerrer engel; kaynak silinince ödenmemiş hak ediş `iptal`; ödenmiş + kaynak bozuk = `yetim_odenmis` uyarısı

Senkron çalışır: `plasiyer_rapor.php` her açılışta. Hiçbir satış/tahsilat/fatura akışına dokunulmaz.

### Tablolar
- `plasiyerler` — ad, `prim_orani` (%), `odeme_periyodu` (haftalik/on_bes_gunluk/aylik), is_active
- `plasiyer_hakedis` — plasiyer_id, cari_id, hareket_id (UNIQUE), tahsilat_tarih/tutar, prim_orani, prim_tutar, `durum` (bekliyor/odendi/iptal), odeme_id
- `plasiyer_odeme` — plasiyer_id, tutar, hakedis_adet, dönem, odeme_tarihi, yontem, `kasa_id`, `kasa_hareket_id` — "transfer edildi" kaydı

### Kasa entegrasyonu (prim ödemesi = kasa gider çıkışı)
`primOde()` seçilen kasadan (**nakit veya banka** — POS hariç, `primOdemeKasalari()`) `kasaHareketYaz()` ile `cikis/gider` hareketi yazar → kasa bakiyesi düşer. `plasiyer_odeme.kasa_hareket_id` ilişkiyi tutar. `primOdemeIptal()` bu kasa hareketini siler + `updateKasaBakiye()` çağırır. Cari bakiyeyi etkilemez.

### Sayfalar (Yönetim menüsü → `requireAdmin()`)
- `plasiyerler.php` — CRUD + özet (müşteri sayısı, toplam/ödenen/bekleyen hak ediş)
- `plasiyer_rapor.php` — plasiyer+dönem seç → özet kartlar + **müşteri bazlı tablo** (hangi müşteriden ne kazanıyor; 45+ gün alış yapmayan "İLGİ BEKLİYOR" işaretli, üste sıralı) + hak ediş dökümü + **Prim Öde modalı** (kasa seçimi zorunlu)
- `plasiyer_odemeleri.php` — tüm prim ödemeleri (kasa linkiyle), iptal (kapsadığı hak edişler tekrar `bekliyor`, kasa çıkışı geri alınır)

### Helper fonksiyonları (`includes/plasiyer_helper.php`)
`plasiyerHakedisSenkronize`, `plasiyerListesiOzet`, `plasiyerOzet`, `plasiyerMusteriRapor`, `plasiyerHakedisDokum`, `primOdemeKasalari`, `primOde` (öncesinde senkron çağıran sorumlu — nested tx yok; kasa çıkışı yazar), `primOdemeIptal` (kasa çıkışını da geri alır), `plasiyerSecenekleri`, `plasiyerBaslangicTarihi`.

### Kapsam dışı
Satış iadesi otomatik prim geri alması yok (admin manuel). Cari bazlı farklı oran yok (plasiyer bazında tek oran).
