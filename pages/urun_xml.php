<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
require_once __DIR__ . '/../includes/barkod_helper.php';

$db = getDB();

// İndir modu
if (($_GET['indir'] ?? '') === '1') {
    $filtre = [];
    if (!empty($_GET['kategori_id'])) $filtre['kategori_id'] = safeInt($_GET['kategori_id']);
    if (!empty($_GET['stok_var'])) $filtre['stok_var'] = 1;

    $xml = urunlerXMLExport($db, $filtre);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Disposition: attachment; filename="urunler_' . date('Y-m-d_His') . '.xml"');
    header('Content-Length: ' . strlen($xml));
    echo $xml;
    logActivity('xml_export', 'Ürün listesi XML olarak indirildi');
    exit;
}

// Önizleme modu
$kategoriler = $db->query("SELECT id, ad FROM `stok_kategoriler` ORDER BY ad")->fetchAll();
$toplamUrun = $db->query("SELECT COUNT(*) FROM `stok` WHERE is_active = 1")->fetchColumn();
$stokluUrun = $db->query("SELECT COUNT(*) FROM `stok` WHERE is_active = 1 AND miktar > 0")->fetchColumn();
?>

<h2 class="mb-3"><i class="fas fa-file-code"></i> Ürün XML Dışa Aktarma</h2>

<div class="alert alert-info">
    <h6><i class="fas fa-info-circle"></i> XML Nedir, Ne İçin Kullanılır?</h6>
    <p class="mb-1">XML, ürün listesini <strong>standart formatta</strong> bir dosyaya çıkarmak için kullanılır. Faydaları:</p>
    <ul class="mb-0">
        <li><strong>Tedarikçi/Bayi listesi:</strong> Stoklarını başka firmalara gönderebilirsin</li>
        <li><strong>E-Ticaret entegrasyonu:</strong> Trendyol, Hepsiburada, GittiGidiyor gibi platformlara aktarım</li>
        <li><strong>Yedekleme:</strong> Stok listesinin anlık fotoğrafı</li>
        <li><strong>Veri aktarımı:</strong> Başka bir yazılıma geçerken</li>
    </ul>
</div>

<div class="row mb-3">
    <div class="col-md-4">
        <div class="card border-primary">
            <div class="card-body text-center">
                <h6 class="text-muted">Toplam Ürün</h6>
                <h2 class="text-primary"><?= (int)$toplamUrun ?></h2>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-success">
            <div class="card-body text-center">
                <h6 class="text-muted">Stokta Olan</h6>
                <h2 class="text-success"><?= (int)$stokluUrun ?></h2>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-info">
            <div class="card-body text-center">
                <h6 class="text-muted">Kategori</h6>
                <h2 class="text-info"><?= count($kategoriler) ?></h2>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-filter"></i> Filtre + İndir</h6></div>
            <div class="card-body">
                <form method="GET" target="_blank">
                    <input type="hidden" name="page" value="urun_xml">
                    <input type="hidden" name="indir" value="1">

                    <div class="mb-3">
                        <label class="form-label">Kategori (Boş = tümü)</label>
                        <select name="kategori_id" class="form-select">
                            <option value="">— Tüm Kategoriler —</option>
                            <?php foreach ($kategoriler as $k): ?>
                                <option value="<?= $k['id'] ?>"><?= htmlspecialchars($k['ad']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-check mb-3">
                        <input type="checkbox" name="stok_var" value="1" class="form-check-input" id="stokVarChk">
                        <label class="form-check-label" for="stokVarChk">
                            <strong>Sadece stokta olan ürünleri dahil et</strong>
                        </label>
                    </div>

                    <button type="submit" class="btn btn-success btn-lg w-100">
                        <i class="fas fa-download"></i> XML Olarak İndir
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card">
            <div class="card-header bg-secondary text-white"><h6 class="mb-0"><i class="fas fa-code"></i> XML Şeması Örneği</h6></div>
            <div class="card-body p-0">
                <pre style="margin:0;padding:15px;font-size:11px;background:#1e1e1e;color:#0f0;max-height:400px;overflow-y:auto;">&lt;?xml version="1.0" encoding="UTF-8"?&gt;
&lt;urunler firma="Beyoğlu Otomotiv"
  export_tarihi="2026-06-27"
  toplam_urun="247"&gt;

  &lt;urun id="56"&gt;
    &lt;kod&gt;407231&lt;/kod&gt;
    &lt;ad&gt;Bosch Yağ Filtresi&lt;/ad&gt;
    &lt;barkod&gt;8690001000563&lt;/barkod&gt;
    &lt;kategori&gt;Filtre&lt;/kategori&gt;
    &lt;birim&gt;Adet&lt;/birim&gt;
    &lt;raf_kodu&gt;A-12&lt;/raf_kodu&gt;
    &lt;fiyat&gt;
      &lt;alis&gt;250.00&lt;/alis&gt;
      &lt;satis&gt;375.00&lt;/satis&gt;
      &lt;kdv_orani&gt;20&lt;/kdv_orani&gt;
      &lt;para_birimi&gt;TRY&lt;/para_birimi&gt;
    &lt;/fiyat&gt;
    &lt;stok&gt;
      &lt;miktar&gt;15&lt;/miktar&gt;
      &lt;min_seviye&gt;5&lt;/min_seviye&gt;
    &lt;/stok&gt;
    &lt;resim_url&gt;https://.../uploads/urunler/...&lt;/resim_url&gt;
  &lt;/urun&gt;

&lt;/urunler&gt;</pre>
            </div>
        </div>
    </div>
</div>
