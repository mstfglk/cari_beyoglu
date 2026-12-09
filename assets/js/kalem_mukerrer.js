/* ============================================================
 * kalem_mukerrer.js — Mükerrer ürün (kalem) kontrolü
 * ------------------------------------------------------------
 * Fatura / satış fişi / teklif / sevk gibi kalem giren tüm
 * ekranlarda ortak kullanılır. Bir ürün zaten kalem listesinde
 * ise yeni satır AÇMAZ; kullanıcıya sorar ve onaylarsa mevcut
 * satırın miktarını artırır.
 *
 * Kullanım (ürün ekleme fonksiyonunun içinde, kalemEkle() çağrısından ÖNCE):
 *
 *   if (mukerrerKalemKontrol(opt.value, miktar, { recalc: hesaplaToplamlar })) {
 *       // temizlik (arama kutusunu sıfırla vb.)
 *       return;
 *   }
 *
 * Dönüş: true  => mükerrer bulundu, çağıran YENİ SATIR EKLEMEMELİ
 *        false => bu ürün listede yok, normal ekleme akışına devam
 *
 * Not: urun_id boş/0 olan satırlar (stoksuz manuel kalem) güvenilir
 *      şekilde eşleştirilemez; bunlarda kontrol yapılmaz.
 * ============================================================ */
(function (global) {
    'use strict';

    function num(v) {
        return parseFloat(String(v == null ? 0 : v).replace(',', '.')) || 0;
    }

    /**
     * @param {string|number} urunId          Eklenmek istenen stok kartı id'si
     * @param {number}         eklenecekMiktar
     * @param {Object}         [opts]
     * @param {string}   [opts.rowSelector='.kalem-card']              Kalem satırı seçicisi
     * @param {string}   [opts.qtySelector='input[name="miktar[]"]']   Miktar input seçicisi
     * @param {Function} [opts.recalc]                                 Toplamları yeniden hesaplayan fonksiyon
     * @param {string}   [opts.birim]                                  Onay mesajında gösterilecek birim
     * @returns {boolean}
     */
    function mukerrerKalemKontrol(urunId, eklenecekMiktar, opts) {
        opts = opts || {};
        var uid = String(urunId == null ? '' : urunId).trim();
        if (uid === '' || uid === '0') return false; // manuel kalem — kontrol yok

        var rowSelector = opts.rowSelector || '.kalem-card';
        var qtySelector = opts.qtySelector || 'input[name="miktar[]"]';
        var rows = document.querySelectorAll(rowSelector);

        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var idEl = row.querySelector('input[name="urun_id[]"]');
            if (!idEl || String(idEl.value).trim() !== uid) continue;

            var qtyEl = row.querySelector(qtySelector);
            var mevcut = qtyEl ? num(qtyEl.value) : 0;
            var eklen = num(eklenecekMiktar) || 1;
            var yeni = Math.round((mevcut + eklen) * 1000) / 1000;

            var adEl = row.querySelector('input[name="urun_ad[]"]');
            var ad = adEl ? (adEl.value || '').trim() : '';
            var birim = opts.birim ? (' ' + opts.birim) : '';
            var siraNo = i + 1;

            var mesaj =
                (ad ? '"' + ad + '"' : 'Bu ürün') + ' zaten kalem listesinde var ' +
                '(satır ' + siraNo + ', mevcut miktar: ' + mevcut + birim + ').\n\n' +
                'Yeni satır açmak yerine bu satırın miktarını ' + yeni + birim + ' yapalım mı?\n\n' +
                'Tamam  →  miktarı artır\n' +
                'İptal  →  hiçbir şey ekleme';

            if (global.confirm(mesaj) && qtyEl) {
                qtyEl.value = yeni;
                qtyEl.dispatchEvent(new Event('input', { bubbles: true }));
                qtyEl.dispatchEvent(new Event('change', { bubbles: true }));
                if (typeof opts.recalc === 'function') {
                    try { opts.recalc(); } catch (e) { /* yoksay */ }
                }
                try { row.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) {}
                var onceki = row.style.backgroundColor;
                row.style.transition = 'background-color .3s ease';
                row.style.backgroundColor = '#d1e7dd';
                setTimeout(function () { row.style.backgroundColor = onceki; }, 1400);
            }
            return true; // mükerrer bulundu — çağıran yeni satır EKLEMEZ
        }
        return false;
    }

    global.mukerrerKalemKontrol = mukerrerKalemKontrol;
})(window);
