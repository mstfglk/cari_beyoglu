# Güncelleme Notları — v3.2

**Tarih:** 30 Ağustos 2026

Bu sürüm işletmenin **stoklu satışa** geçişini destekler + plasiyer prim modülü.

## Bu sürümde neler var
1. Manuel kalem (stoksuz) kontrolü — panelden aç/kapa
2. Araç markası zorunluluğu — satış fişinde
3. Ağırlıklı ortalama maliyet + satır bazlı kâr (müşteri görmez)
4. Hızlı ürün ekleme (fiş içinde stok kartı oluştur)
5. Satış fişi varsayılan yazdırma formatı ayarı
6. 4 hata düzeltmesi (mobil POS stok hareketi, mükerrer temizlik, logActivity, firma_ayarları)
7. Sipariş önerisi & envanter analizi
8. **Plasiyer prim modülü** (hak ediş + kasa entegrasyonu)
9. Stok hareketleri sayfası — cari adı + satış fişi linki

## Deploy
Yeni/değişen dosyaları sunucuya yükle → şema `initDB()` ile **otomatik** kurulur (ayrı migration şart değil).
Opsiyonel: `php migrations/2026_08_30_v3_2_yukseltme.php --apply` → maliyetleri geçmiş hareketlerden yeniden hesaplar + rapor verir.

## Durum (30 Ağu 2026)
- Tüm modüller canlıda kullanımda.
- Plasiyer modülü: 4 plasiyer kayıtlı, kasa entegrasyonu aktif (nakit/banka kasadan gider çıkışı).
- Sırada: **D — peşin satış** (cari seçmeden hızlı satış).

---

## 1) Manuel Kalem (Stoksuz) Kontrolü

- Satış fişindeki **"Manuel Kalem (Stoksuz)"** butonu artık kapatılabilir.
- **Yönetim > Firma Ayarları > Satış Fişi Ayarları** (sadece admin) — switch ile aç/kapa.
- Kapalıyken: buton gizlenir + sunucu tarafında stoksuz satır reddedilir. Eski fişlerdeki mevcut manuel kalemler korunur.
- Ayar: `firma_ayarlar.manuel_kalem_aktif` (`'1'`/`'0'`). Helper: `manuelKalemAktifMi()`. Ayar yoksa **açık** (mevcut davranış korunur).

**Dosyalar:** `includes/config.php`, `pages/firma_ayarlari.php`, `pages/satis_fis_olustur.php`, `pages/satis_fis_duzenle.php`

---

## 2) Araç Markası Zorunluluğu

- Satış fişi oluştururken **araç markası seçimi zorunlu**. Marka seçilmeden ürün eklenemez (JS kilidi + sunucu doğrulaması).
- **Yönetim > Araç Markaları** (sadece admin) — ekle / düzenle / sil / aktif-pasif.
- `GENEL / MARKASIZ` kaydı korumalı (araçsız satışlar için; silinemez/pasife alınamaz).
- İlk kurulumda ~30 yaygın marka otomatik yüklenir.
- Marka fişte **metin** olarak saklanır → markayı silmek/düzenlemek geçmiş fişleri bozmaz.
- "Marka / Model" serbest metin alanı → **açılır liste** oldu. Eski fişlerdeki serbest metin değer düzenleme ekranında listeye eklenir.

**Yeni tablo:** `arac_markalari`
**Dosyalar:** `pages/arac_markalari.php` (yeni), `includes/config.php`, `includes/header.php`, `index.php`, `pages/satis_fis_olustur.php`, `pages/satis_fis_duzenle.php`

---

## 3) Maliyet & Kâr Altyapısı

### Sorun
- Alış faturası stok miktarını artırıyordu ama **`stok.alis_fiyat`'ı güncellemiyordu** → güncel maliyet yanlış.
- Kâr analizi maliyeti **güncel** kart fiyatından hesaplıyordu → `alis_fiyat` değişince geçmiş raporlar kayıyordu.
- Manuel satır maliyeti hiç yoktu.

### Çözüm

**a) Ağırlıklı ortalama maliyet** — `stok.alis_fiyat` artık hareketli ağırlıklı ortalama.
- Yeni: `includes/stok_helper.php` → `stokMaliyetYenidenHesapla($db, $stok_id)` / `...Coklu(...)`.
- Sadece gerçek alış girişleri (açılış stoğu + `alis` faturaları) ortalamayı etkiler. İade / sayım / çıkış maliyeti değiştirmez.
- **Tersine çevirme yok:** alış faturası düzenlenince/iptal edilince maliyet, hareket geçmişinden **baştan** hesaplanır.
- Çağrı noktaları: `fatura_olustur.php` (alış), `fatura_duzenle.php`, `faturalar.php` (iptal), `stok_duzenle.php` ("Maliyeti yeniden hesapla" butonu).
- Alış giriş hareketine artık **indirimli net birim fiyat** yazılıyor (gerçek birim maliyet).

**b) Satır bazlı maliyet fotoğrafı** — yeni sütun `satis_fis_kalemler.alis_fiyat`.
- Satış anındaki birim maliyet satıra sabitlenir → kâr raporu geçmişe dönük değişmez.
- Satış fişi oluştur/düzenle: satır bazında **görünür + düzenlenebilir "Maliyet"** alanı, boş bırakılırsa ürünün güncel kart maliyeti kullanılır.
- Anlık **kâr / marj** göstergesi (satır + toplam). Mobil POS da (`api_satis_kaydet.php`) maliyeti fotoğraflar.

**c) `kar_analiz.php`** artık maliyeti `satis_fis_kalemler.alis_fiyat`'tan hesaplıyor (eskiden `stok.alis_fiyat`).

### ⚠️ Müşteri maliyeti GÖRMEZ
Satış fişi çıktısında (`satis_fis_goruntule.php`) maliyet/kâr paneli ve satır kâr göstergeleri **`no-print`** — sadece ekranda, personele.

**Yeni tablo:** yok (sütun eklendi) · **Yeni sütun:** `satis_fis_kalemler.alis_fiyat`
**Dosyalar:** `includes/stok_helper.php` (yeni), `includes/config.php`, `pages/fatura_olustur.php`, `pages/fatura_duzenle.php`, `pages/faturalar.php`, `pages/stok_duzenle.php`, `pages/satis_fis_olustur.php`, `pages/satis_fis_duzenle.php`, `pages/satis_fis_goruntule.php`, `pages/api_satis_kaydet.php`, `pages/kar_analiz.php`

---

## Sunucuya Alma (Yükseltme Paketi)

1. **Yedek al** (`backup_db.php` veya Yönetim > Yedekleme).
2. Yeni kodu sunucuya yükle. İlk sayfa açılışında `initDB()` otomatik olarak:
   - `arac_markalari`, `satis_fis_kalemler.alis_fiyat`, `firma_ayarlar.manuel_kalem_aktif` ekler + araç markalarını seed'ler + geçmiş satış satırlarını mevcut kart maliyetiyle doldurur.
3. **Maliyetleri geçmişten yeniden hesaplamak için** (opsiyonel ama önerilir):
   ```bash
   php migrations/2026_08_30_maliyet_altyapisi.php            # rapor (dry-run)
   php migrations/2026_08_30_maliyet_altyapisi.php --apply     # uygula
   ```
   Denetim: `maliyet_migration_log` tablosu. İşiniz bitince migration dosyasını silebilirsiniz.

---

## 4) Hızlı Ürün Ekleme (Faz 2)

Satış fişi oluştururken stokta olmayan ürünü anında kart olarak açıp fişe ekleme.

- **"Hızlı Ürün Ekle" butonu** (satış fişi oluştur) — modal: ad, kod (boş=oto), barkod (boş=oto EAN-13), kategori, birim, raf, **alış fiyatı**, **kâr oranı %** (opsiyonel — maliyet üzeri, satış fiyatını otomatik hesaplar), **satış fiyatı**, KDV, eldeki miktar (varsayılan 0).
- Barkod okutulup **bulunamayınca** → uyarıda "Yeni ürün olarak ekle" kısayolu (barkod modal'a taşınır).
- Oluşturulan ürün fişe 1 adet olarak eklenir; **satır maliyeti = girilen alış fiyatı** (snapshot).
- Ürün stok kartı olarak kaydedilir → sonraki aramalarda/barkodda çıkar. Açılış stoğu 0 ise satışta stok eksiye düşer (sonra alış faturasıyla düzeltilir).
- **Yalnızca yeni ürün** — mevcut ürünün fiyatını/maliyetini değiştirmez.

**Ortak altyapı:** `includes/stok_helper.php` → `urunOlustur()` / `yeniStokKodu()`. Hem `stok_ekle.php` hem yeni endpoint bunu kullanır → ürün oluşturma mantığı tek yerde.

> ⚠️ `logActivity()` transaction içinde çağrılmaz (`CREATE TABLE IF NOT EXISTS` → implicit commit). `urunOlustur()` loglamaz; çağıran commit'ten sonra loglar.

**Yeni dosya:** `pages/api_urun_hizli_ekle.php` (JSON endpoint, `api_` prefix → standalone)
**Değişen:** `includes/stok_helper.php`, `pages/stok_ekle.php` (urunOlustur'a refactor), `pages/satis_fis_olustur.php` (modal + JS), `index.php`

---

## 5) Satış Fişi Varsayılan Yazdırma Formatı

- Yeni ayar `firma_ayarlar.satis_fis_default_format` (`a4` / `80mm`) — **Yönetim > Firma Ayarları > Satış Fişi Ayarları**.
- `satis_fis_goruntule.php` artık `?format=` yoksa bu ayarla açılır. Ayar boşsa `sevk_default_format`'a, o da yoksa `a4`'e düşer → mevcut kurulumlarda sevk için seçilmiş 80mm satış fişine de otomatik yansır.

**Dosyalar:** `includes/config.php`, `pages/firma_ayarlari.php`, `pages/satis_fis_goruntule.php`

---

## 6) Sistem Denetimi — Bulunan & Düzeltilen Hatalar

1. **Mobil POS satışları stok hareketi yazmıyordu** — `api_satis_kaydet.php`, `stok_hareketler` INSERT'inde yanlış kolon (`fis_id` → doğrusu `satis_fis_id`). `try/catch` ile sessizce yutuluyordu: satış `stok.miktar`'ı düşürüyor ama hareket kaydı bırakmıyordu. Düzeltildi + artık hata olursa tüm satış rollback olur.
2. **Mükerrer FATURA temizliği hep hata veriyordu** — `mukerrer_temizlik.php`, `DELETE FROM fatura_kalemler WHERE fis_id` (fatura_kalemler'de `fis_id` yok). Dinamik `$kalemFk` ile düzeltildi; yetim `stok_hareketler` satırları da temizleniyor.
3. **`logActivity()` her çağrıda `CREATE TABLE IF NOT EXISTS`** → MySQL'de implicit commit → açık transaction'lar erken kapanıyordu (yarım yazma riski). Tablo oluşturma `initDB()`'ye taşındı; `logActivity` artık sadece INSERT. `mukerrer_temizlik` toplu silme artık gerçekten atomik.
4. **`firma_ayarlari.php`** — `logActivity()` `redirectTo()`'dan sonra yazılmıştı (ölü kod), firma ayar değişiklikleri loglanmıyordu. Sıra düzeltildi.

**Not (düzeltilmedi):** Mobil POS `marka` (araç markası) yazmıyor · geçmiş mobil POS satışları için `stok_hareketleri` "kalan miktar" running total kayık (fix ileriye dönük).

---

## 7) Sipariş Önerisi & Envanter Analizi (Faz 3)

Yeni sayfa **Stok Yönetimi > Sipariş Önerisi** (`pages/siparis_onerisi.php`).

- **Sipariş önerisi** — satış hızına göre: `(günlük ort. satış × stok kapsama günü) + min stok − mevcut`. Aciliyet sıralı (kritik/yüksek/orta/düşük), "kaç gün stok kaldı" gösterimi, tahmini maliyet.
- **Envanter değeri** — Σ (miktar × ağırlıklı ort. maliyet).
- **Ölü stok** — N gündür (30/60/90/180/365) hiç satılmayan, stokta duran ürünler + bağlı sermaye.
- **Negatif stoklu ürünler** — ayrı bölüm, "sayım / eksik alış girişi" uyarısı.
- Filtreler: satış dönemi, stok kapsama, ölü stok eşiği, kategori.

Tüm hesap `includes/stok_helper.php → stokSiparisAnaliz()` içinde — sayfa sadece sunum. Satış hızı `stok_hareketler` çıkışlarından (satış fişi + mobil POS + satış faturası; tedarikçi iadesi ve sayım hariç).

**+ Negatif stok uyarısı (A):** `satis_fis_olustur.php` satırlarında, istenen miktar (aynı ürünün tüm satırları toplamı) eldeki stoğu aşınca kırmızı **"⚠ Stok yetersiz"**. Engelleme yok.

**Dosyalar:** `includes/stok_helper.php`, `pages/siparis_onerisi.php` (yeni), `index.php`, `includes/header.php`, `pages/satis_fis_olustur.php`. **DB şeması değişmedi.**

---

## 8) Plasiyer Prim Modülü (Faz 4)

Faturalı müşterilere plasiyer atanır; plasiyer o müşteriden **tahsil edilen** tutar üzerinden % prim kazanır.

- **Yönetim menüsü → sadece admin:** Plasiyerler (CRUD) · Plasiyer Prim Raporu · Prim Ödemeleri.
- Cari kartında (yalnızca admin görür): "Plasiyer" seçimi + "Faturalı müşteri" anahtarı.
- **Prim oranı plasiyere göre** ayarlanır. Ödeme periyodu: haftalık / 15 günlük / aylık.
- **Milat: kurulum günü** — geriye dönük hesap yok (`firma_ayarlar.plasiyer_baslangic`).
- **Hak ediş** = her tahsilat için 1 satır (`plasiyer_hakedis`), `hareketler` tablosundan **senkronize edilir** — satış/tahsilat akışlarına hiç dokunulmaz. Oran satıra snapshot'lanır.
- **"Transfer edildi"** = `plasiyer_odeme` kaydı. Ödeme yapılınca kapsanan hak edişler "ödendi" olur; iptal edilince geri döner.
- **Rapor:** hangi müşteriden ne kazanıldığı; 45+ gündür alış yapmayan müşteriler **"İLGİ BEKLİYOR"** işaretiyle üste sıralanır.
- Kaynak tahsilat silinirse ödenmemiş hak ediş `iptal`; ödenmişse uyarı verilir.

**Kasa entegrasyonu (Faz 1b):** Prim ödemesi seçilen kasadan (**nakit / banka** — POS hariç) **gider çıkışı** olarak işlenir → kasa bakiyesi düşer. Ödeme iptal edilince kasa çıkışı da geri alınır. Cari bakiyeyi etkilemez.

**Kapsam dışı:** satış iadesi otomatik prim geri alması yok, cari bazlı farklı oran yok.

**Yeni dosyalar:** `includes/plasiyer_helper.php`, `pages/plasiyerler.php`, `pages/plasiyer_rapor.php`, `pages/plasiyer_odemeleri.php`
**Değişen:** `includes/config.php` (`plasiyerler` / `plasiyer_hakedis` / `plasiyer_odeme` tabloları — sonuncusu `kasa_id`+`kasa_hareket_id` ile; `cariler.plasiyer_id`/`faturali`; `hareketler` index; `plasiyer_baslangic` ayarı), `index.php`, `includes/header.php`, `pages/cari_ekle.php`, `pages/cari_duzenle.php`

**Not:** Kasa entegrasyonundan önce yapılan prim ödemeleri (`kasa_id` NULL) sorunsuz görüntülenir; iptal edilirse kasa adımı atlanır. Kasaya işlenmesi için o ödemeyi iptal edip yeniden yapmak yeterli.

## 9) Stok Hareketleri — küçük iyileştirme

`stok_hareketleri.php`: "Cari" sütunu artık **satış fişi** hareketlerinde de cari adını gösteriyor (eskiden sadece faturalarda). "Fatura" sütunu **"Belge"** oldu — satış fişi hareketlerinde fişe link, sayım hareketlerinde "Sayım" rozeti. Cari adı → cari kartına link.

---

## 10) Mükerrer Ürün Koruması

Kalem giren tüm ekranlarda (**alış/satış faturası, satış fişi, teklif, sevk fişi** oluşturma + düzenleme) aynı ürün artık birden fazla satıra eklenemez.

- **Ekranda:** Listede zaten olan ürün yeniden eklenmek istenince onay çıkar — "Bu ürün zaten kalem listesinde var (satır N, mevcut miktar: X). Miktarını artıralım mı?". **Tamam** → yeni satır açılmaz, mevcut satırın miktarı artar (satır yeşil vurgu + ekrana kaydırma). **İptal** → hiçbir şey eklenmez. Barkod okutma zaten aynı davranışta.
- **Sunucuda (güvenlik ağı):** `mergeMukerrerKalemler()` — kayıt anında aynı stok kartına ait satırlar tek kaleme birleşir. Miktar toplanır; birim fiyat ve indirim, **satır tutarı korunacak şekilde** ağırlıklı ortalamayla hesaplanır (ara toplam / KDV / indirim değişmez). Eski sekme, çift tık veya JS kapalı senaryolarını da kapsar.
- **Stoksuz manuel kalemler** kapsam dışı (güvenilir eşleştirme yok).
- Mobil POS (`api_satis_kaydet.php`) da sunucu tarafında `stok_id`'ye göre kalem birleştirir.

**Yeni dosya:** `assets/js/kalem_mukerrer.js` (vanilla `mukerrerKalemKontrol()`, `footer.php` ile global yüklenir).
**Değişen:** `config.php` (`mergeMukerrerKalemler()`), `includes/footer.php`, `pages/fatura_olustur.php`, `pages/fatura_duzenle.php`, `pages/satis_fis_olustur.php`, `pages/satis_fis_duzenle.php`, `pages/teklif_olustur.php`, `pages/sevk_olustur.php`, `pages/api_satis_kaydet.php`. **DB şeması değişmedi.**

---

## 12) Alış Faturası XML İçe Aktarma

Yüksek hacimli alış faturası girişindeki manuel yük için OCR **değil**, tedarikçilerin zaten kestiği
e-Fatura/e-Arşiv **UBL-TR XML**'ini (TÜRMOB'dan indirilen `.xml`/`.zip`) okuyan bir içe aktarma modülü.
Kapalı devre — dosya hiçbir yere gönderilmez, tamamen yerel PHP ile ayrıştırılır.

- **Yükle:** çoklu `.xml` veya toplu `.zip`. Aynı fatura (ETTN/UUID) tekrar yüklenirse otomatik atlanır.
- **Otomatik eşleştirme:** tedarikçi VKN'si → cari; ürün kodu/adı → önce öğrenilmiş eşleşme hafızası,
  sonra stok kodu, sonra ad benzerliği (≥%75 otomatik öner). Onayladıkça sistem öğrenir — aynı
  tedarikçinin bir sonraki faturasında kalemler otomatik tanınır.
- **Onay ekranı:** düzenlenebilir kalem tablosu, canlı toplam hesaplama + XML'in kendi toplamıyla
  uyuşmazlık uyarısı, "Hızlı Ürün Ekle" ile eşleşmeyen ürün için anında yeni stok kartı.
  Eşleşmemiş satır varken fatura oluşturulamaz (güvenlik kuralı).
- **Faturaya dönüşüm** mevcut `fatura_olustur.php`'nin alış/alış-iade mantığıyla birebir aynı — stok
  girişi, ağırlıklı ortalama maliyet, cari borç/alacak yönü.

**Yeni dosyalar:** `includes/ice_aktar_helper.php`, `pages/alis_fatura_ice_aktar.php`,
`pages/alis_fatura_ice_aktar_onay.php`.
**Değişen:** `includes/config.php` (3 tablo: `xml_ice_aktar`, `xml_ice_aktar_kalem`,
`tedarikci_urun_eslesme` + helper require), `index.php` (yönlendirme), `includes/header.php`
(menü — yalnızca admin görür).
**Test:** 47 ayrıştırıcı birim testi (8 farklı XML varyasyonu: standart/iskontolu/TCKN'li/iade/
Türkçe karakter/bozuk/kalemsiz), 37 DB entegrasyon testi (VKN eşleşme, mükerrer engeli, ZIP toplu
işleme, hafıza öğrenme, güvenlik reddi), 21 canlı tarayıcı testi (yükleme→onay→fatura→liste akışı,
hafızadan otomatik eşleşme, reddet, bozuk dosya hata gösterimi) — hepsi geçti. Test sırasında 2 gerçek
hata bulunup düzeltildi: (1) bireysel tedarikçi adında boşluk kayboluyordu, (2) eşleşmemiş satır
sessizce atlanıp sıfır tutarlı fatura oluşabiliyordu → artık işlem baştan reddediliyor.

### 12.1) KDV Dahil Fiyat Dönüşümü (firma özel işleyiş)

Kullanıcı, stok kartlarına maliyet/satış fiyatının **KDV dahil** tek fiyat olarak girildiğini ve
KDV oranının bilinçli olarak **0** bırakıldığını bildirdi (yedek parça perakende sektöründe yaygın bir
pratik — çalışan KDV'yi ayrıca eklerse zararına satar). XML içe aktarma bu kurala uyacak şekilde
genişletildi:

- Taslak yazılırken (varsayılan açık, `firma_ayarlar.ice_aktar_kdv_dahil` ile kapatılabilir) her
  kalemin net fiyatına kendi KDV oranı eklenip **brüt tek fiyata** çevrilir, kalemin KDV oranı **0**
  yazılır. Fatura toplamı değişmez, yalnızca KDV'nin göründüğü yer değişir.
  XML'in gerçek KDV oranı denetim izi için yeni `xml_ice_aktar_kalem.orijinal_kdv_orani` kolonunda
  saklanır ve onay ekranında bilgi notu olarak gösterilir ("XML KDV: %20 — fiyata dahil edildi").
- `ModelName` (XML'de varsa) ürün adının sonuna eklenir (örn. "MESNET (PEUGEOT)") — taslak satırının
  görünen adını zenginleştirir, mevcut stok kartını değiştirmez.
- Gerçek bir üretim faturasıyla (PSA Otomotiv, kullanıcının kendi verdiği XML) uçtan uca doğrulandı:
  XML'in `PayableAmount` toplamı 2436,30 → taslakta birim fiyat 2436,30 (KDV dahil) + KDV %0 olarak
  yazıldı, oluşan faturada `ara_toplam=genel_toplam=2436,30`, `kdv_toplam=0,00` — XML ile birebir örtüştü.

**Yeni:** `includes/config.php` (`xml_ice_aktar_kalem.orijinal_kdv_orani` kolonu + ALTER guard,
`firma_ayarlar.ice_aktar_kdv_dahil` varsayılanı `'1'`), `includes/ice_aktar_helper.php`
(`iceAktarKdvDahilAktifMi()`, `iceAktarDosyaIsle()` dönüşüm mantığı, `ModelName` yakalama),
`pages/alis_fatura_ice_aktar_onay.php` (bilgi notu).
**Test:** 47 ayrıştırıcı testi (etkilenmedi, geçti), 42 DB entegrasyon testi (5 yeni + eski 2'si
KDV-dahil beklentisine göre güncellendi — hepsi geçti), toggle kapalıyken eski (net+gerçek KDV)
davranışın korunduğu ayrı bir işlemde doğrulandı, gerçek fatura yapısını taklit eden yeni bir fixture
ile 7 adımlık canlı tarayıcı testi (ürün adı zenginleştirme, KDV dahil fiyat, KDV %0, bilgi notu,
toplam uyuşumu, fatura oluşumu) — hepsi geçti.

---

## 11) Kredi Kartı Takip Modülü

Yeni menü grubu **Kredi Kartları** (yalnızca admin). Cari hesaplardan bağımsız kart defteri:
kart tanımı, harcama + taksit planı, ekstre dönemleri, ödemeler.

- **Kartlar:** limit, hesap kesim günü, son ödeme (+gün), asgari %, taksitli ilk ekstre kuralı,
  ödeme kasası, devir borç. Kart görselleri + doluluk çubuğu + gecikmiş/yaklaşan rozetleri.
- **Harcama:** tarih, tutar, açıklama, işyeri, kategori, taksit sayısı, tip (harcama/iade/faiz/aidat/nakit avans).
  Canlı **taksit planı önizlemesi**. Kuruş farkı ilk taksite. `kk_taksitler` snapshot.
- **Kart Detayı:** özet + ekstre listesi + **12 aylık projeksiyon** (grafik) + filtreli harcama listesi + ödemeler.
- **Ekstre Görüntüle:** kart + dönem bazında **yazdırılabilir hesap ekstresi** (devir, dönem borcu, asgari, son ödeme).
- **Harcamalar** (tüm kartlar birleşik, çok filtreli) + **Kart Raporu** (kart/kategori/aylık trend, yaklaşan ödemeler).
- **Ekstre dönemi:** işlem günü ≤ kesim ise bu ayın kesimi, değilse gelecek ay. 29–31 kısa ayda ayın sonu.
  Snapshot'lar (`kk_ekstreler`) kesim geçince lazy oluşur; devreden bakiye zincirlenir; ödeme mahsubu
  işaretli ekstreye doğrudan, işaretsiz genel ödeme en eskiden FIFO.
- **Kasa entegrasyonu (opsiyonel):** ekstre ödemesi kartın ödeme kasasından gider çıkışı; ödeme silinince geri alınır.
- **Dashboard:** "Kredi Kartı Borcu" stat kartı + geciken/yaklaşan sayaçları; bildirim çanında geciken kart uyarısı.

**Yeni dosyalar:** `includes/kredi_karti_helper.php`, `pages/kredi_kartlari.php`, `pages/kredi_karti_detay.php`,
`pages/kk_harcama_ekle.php`, `pages/kk_harcama_duzenle.php`, `pages/kk_ekstre_goruntule.php`,
`pages/kk_harcamalar.php`, `pages/kk_rapor.php`, `assets/js/kalem_mukerrer.js` (ayrı özellik).
**Değişen:** `includes/config.php` (5 `kk_*` tablosu + `kk_kategoriler` ayarı + helper require),
`index.php` (yönlendirme), `includes/header.php` (menü + bildirim), `pages/dashboard.php` (stat kartı).
**DB:** yeni tablolar `kk_kartlar`, `kk_harcamalar`, `kk_taksitler`, `kk_ekstreler`, `kk_odemeler` —
`initDB()` otomatik oluşturur, mevcut veriye dokunmaz.

---

## Sırada

- **D — Peşin satış** (cari seçmeden hızlı satış, "PEŞİN MÜŞTERİ" carisi web satış fişinde).
