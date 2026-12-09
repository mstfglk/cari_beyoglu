<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

$kartId = safeInt($_GET['id'] ?? 0);
$k = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
$k->execute([$kartId]);
$kart = $k->fetch();
if (!$kart) { echo '<div class="alert alert-danger">Kredi kartı bulunamadı!</div>'; return; }

// --- POST işlemleri (harcama sil, ödeme) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'harcama_sil') {
            $hid = safeInt($_POST['harcama_id'] ?? 0);
            try {
                $db->beginTransaction();
                // Önce harcamayı sil (taksitler ON DELETE CASCADE ile gider), SONRA senkronize et —
                // senkronizasyon fonksiyonu harcama artık yoksa sadece eski cari etkisini geri alır,
                // yeniden oluşturmaz. Sıra ters olursa (harcama hâlâ varken çağrılırsa) etki
                // geri alınıp hemen yeniden uygulanır ve hareket kaydı silinmeden kalır.
                $db->prepare("DELETE FROM `kk_harcamalar` WHERE `id`=? AND `kart_id`=?")->execute([$hid, $kartId]);
                kkHarcamaCariSenkronize($db, $hid);
                $db->commit();
                logActivity('kk_harcama_sil', "KK harcama #$hid silindi (kart #$kartId)");
                setFlash('success', '<i class="fas fa-check-circle"></i> Harcama silindi.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                setFlash('danger', 'Silme hatası: ' . htmlspecialchars($e->getMessage()));
            }
            redirectTo('kredi_karti_detay', ['id' => $kartId]);

        } elseif ($action === 'harcama_iptal') {
            $hid = safeInt($_POST['harcama_id'] ?? 0);
            try {
                $db->beginTransaction();
                $st = $db->prepare("SELECT `durum` FROM `kk_harcamalar` WHERE `id`=? AND `kart_id`=?");
                $st->execute([$hid, $kartId]);
                $cur = $st->fetchColumn();
                $yeni = ($cur === 'iptal') ? 'aktif' : 'iptal';
                $db->prepare("UPDATE `kk_harcamalar` SET `durum`=? WHERE `id`=?")->execute([$yeni, $hid]);
                kkHarcamaTaksitleriYaz($db, $hid); // iptal → taksit silinir, aktif → yeniden üretilir
                kkHarcamaCariSenkronize($db, $hid); // iptal → cari etkisi geri alınır, aktif → yeniden uygulanır
                $db->commit();
                logActivity('kk_harcama_iptal', "KK harcama #$hid → $yeni");
                setFlash('success', '<i class="fas fa-check-circle"></i> Harcama ' . ($yeni === 'iptal' ? 'iptal edildi' : 'yeniden aktifleştirildi') . '.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                setFlash('danger', 'Hata: ' . htmlspecialchars($e->getMessage()));
            }
            redirectTo('kredi_karti_detay', ['id' => $kartId]);

        } elseif ($action === 'odeme_ekle') {
            $tarih  = clean($_POST['odeme_tarih'] ?? date('Y-m-d'));
            $tutar  = safeFloat($_POST['odeme_tutar'] ?? 0);
            $ekstreId = safeInt($_POST['ekstre_id'] ?? 0) ?: null;
            $kasaId = safeInt($_POST['odeme_kasa_id'] ?? 0) ?: null;
            $not    = clean(trim($_POST['odeme_aciklama'] ?? ''));
            $otip   = in_array($_POST['odeme_tip'] ?? '', ['tam','asgari','kismi','manuel'], true) ? $_POST['odeme_tip'] : 'manuel';

            if ($tutar <= 0) {
                setFlash('danger', 'Ödeme tutarı sıfırdan büyük olmalı.');
                redirectTo('kredi_karti_detay', ['id' => $kartId]);
            }
            try {
                $db->beginTransaction();
                $khId = null;
                if ($kasaId) {
                    $kc = $db->prepare("SELECT COUNT(*) FROM `kasalar` WHERE `id`=? AND `is_active`=1");
                    $kc->execute([$kasaId]);
                    if (!$kc->fetchColumn()) throw new Exception('Seçilen kasa geçersiz.');
                    $khId = kasaHareketYaz($db, [
                        'kasa_id'    => $kasaId,
                        'tarih'      => $tarih,
                        'tip'        => 'cikis',
                        'islem_tipi' => 'gider',
                        'tutar'      => $tutar,
                        'belge_no'   => $kart['kod'],
                        'aciklama'   => 'Kredi kartı ödemesi — ' . kkKartEtiket($kart) . ($not ? ' · ' . $not : ''),
                    ]);
                }
                $db->prepare("INSERT INTO `kk_odemeler` (`kart_id`,`ekstre_id`,`tarih`,`tutar`,`kasa_id`,`kasa_hareket_id`,`tip`,`aciklama`,`created_by`) VALUES (?,?,?,?,?,?,?,?,?)")
                   ->execute([$kartId, $ekstreId, $tarih, $tutar, $kasaId, $khId, $otip, $not, $_SESSION['user_id']]);
                if (function_exists('kkEkstreleriGuncelle')) kkEkstreleriGuncelle($db, $kartId);
                $db->commit();
                logActivity('kk_odeme_ekle', "KK ödeme: $tutar ₺ (kart #$kartId)");
                setFlash('success', '<i class="fas fa-check-circle"></i> Ödeme kaydedildi.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                setFlash('danger', 'Ödeme hatası: ' . htmlspecialchars($e->getMessage()));
            }
            redirectTo('kredi_karti_detay', ['id' => $kartId]);

        } elseif ($action === 'odeme_sil') {
            $oid = safeInt($_POST['odeme_id'] ?? 0);
            try {
                $db->beginTransaction();
                $o = $db->prepare("SELECT * FROM `kk_odemeler` WHERE `id`=? AND `kart_id`=?");
                $o->execute([$oid, $kartId]);
                $od = $o->fetch();
                if ($od) {
                    if (!empty($od['kasa_hareket_id'])) {
                        $kh = $db->prepare("SELECT `kasa_id` FROM `kasa_hareketler` WHERE `id`=?");
                        $kh->execute([$od['kasa_hareket_id']]);
                        $khKasa = $kh->fetchColumn();
                        $db->prepare("DELETE FROM `kasa_hareketler` WHERE `id`=?")->execute([$od['kasa_hareket_id']]);
                        if ($khKasa && function_exists('updateKasaBakiye')) updateKasaBakiye((int)$khKasa);
                    }
                    $db->prepare("DELETE FROM `kk_odemeler` WHERE `id`=?")->execute([$oid]);
                    if (function_exists('kkEkstreleriGuncelle')) kkEkstreleriGuncelle($db, $kartId);
                }
                $db->commit();
                logActivity('kk_odeme_sil', "KK ödeme #$oid silindi");
                setFlash('success', '<i class="fas fa-check-circle"></i> Ödeme silindi.');
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                setFlash('danger', 'Hata: ' . htmlspecialchars($e->getMessage()));
            }
            redirectTo('kredi_karti_detay', ['id' => $kartId]);
        }
    }
}

// Kesimi geçmiş dönemleri snapshot'la (Faz 2)
if (function_exists('kkEkstreleriGuncelle')) {
    try { kkEkstreleriGuncelle($db, $kartId); } catch (Throwable $e) {}
}

$ozet = kkKartOzet($db, $kart);
$projeksiyon = kkProjeksiyon($db, $kart, 12);
$kasaListesi = $db->query("SELECT `id`,`kod`,`ad`,`tip` FROM `kasalar` WHERE `is_active`=1 AND `tip` IN ('banka','nakit') ORDER BY `tip`,`ad`")->fetchAll();

// Ekstre dönemleri (kk_taksitler distinct + snapshot durumu)
$donemler = $db->prepare("
    SELECT t.ekstre_donem,
           MIN(t.son_odeme_tarihi) AS son_odeme,
           SUM(t.tutar) AS donem_toplam,
           COUNT(*) AS kalem,
           e.id AS ekstre_id, e.onceki_devir, e.toplam_borc, e.asgari_odeme, e.odenen, e.durum
    FROM kk_taksitler t
    LEFT JOIN kk_ekstreler e ON e.kart_id = t.kart_id AND e.kesim_tarihi = t.ekstre_donem
    JOIN kk_harcamalar h ON h.id = t.harcama_id AND h.durum='aktif'
    WHERE t.kart_id = ?
    GROUP BY t.ekstre_donem, e.id, e.onceki_devir, e.toplam_borc, e.asgari_odeme, e.odenen, e.durum
    ORDER BY t.ekstre_donem DESC
");
$donemler->execute([$kartId]);
$donemler = $donemler->fetchAll();

// Harcama listesi (filtre)
$fltDonem = clean($_GET['donem'] ?? '');
$fltKat   = clean($_GET['kategori'] ?? '');
$fltTip   = clean($_GET['tip'] ?? '');

$hSql = "SELECT h.*, c.kod AS cari_kod, c.ad AS cari_ad,
            (SELECT COUNT(*) FROM kk_taksitler tk WHERE tk.harcama_id = h.id) AS taksit_kalan
         FROM kk_harcamalar h
         LEFT JOIN cariler c ON c.id = h.cari_id
         WHERE h.kart_id = ?";
$hArgs = [$kartId];
if ($fltTip && array_key_exists($fltTip, KK_HARCAMA_TIPLERI)) { $hSql .= " AND h.tip = ?"; $hArgs[] = $fltTip; }
if ($fltKat)   { $hSql .= " AND h.kategori = ?"; $hArgs[] = $fltKat; }
if ($fltDonem && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fltDonem)) {
    $hSql .= " AND h.id IN (SELECT harcama_id FROM kk_taksitler WHERE kart_id = ? AND ekstre_donem = ?)";
    $hArgs[] = $kartId; $hArgs[] = $fltDonem;
}
$hSql .= " ORDER BY h.tarih DESC, h.id DESC";
$hs = $db->prepare($hSql);
$hs->execute($hArgs);
$harcamalar = $hs->fetchAll();

$odemeler = $db->prepare("SELECT o.*, ka.ad AS kasa_ad FROM kk_odemeler o LEFT JOIN kasalar ka ON ka.id = o.kasa_id WHERE o.kart_id=? ORDER BY o.tarih DESC, o.id DESC");
$odemeler->execute([$kartId]);
$odemeler = $odemeler->fetchAll();

$kategoriler = kkKategoriler();
$maxProj = max(1, max(array_map(fn($p) => abs($p['taksit_toplam']), $projeksiyon)));
$acikEkstreler = array_filter($donemler, fn($d) => in_array($d['durum'], ['acik','kismi','gecikmis'], true) || $d['ekstre_id'] === null);
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($hata) ?></div><?php endif; ?>

<style>
    .kkd-ozet .kutu { border-radius:10px; padding:10px 12px; background:#f8f9fa; border:1px solid #e9ecef; }
    .kkd-ozet .kutu .lbl { font-size:11px; color:#6c757d; }
    .kkd-ozet .kutu .val { font-size:17px; font-weight:700; }
    .proj-bar { width:26px; border-radius:3px 3px 0 0; background:linear-gradient(180deg,#4a90d9,#1e3a5f); min-height:2px; }
    .proj-col { display:flex; flex-direction:column; justify-content:flex-end; align-items:center; height:120px; }
    .proj-col.gecti { opacity:.45; }
    @media print { .no-print { display:none !important; } }
</style>

<div class="d-flex justify-content-between align-items-start mb-2">
    <div>
        <h4 class="mb-0"><i class="fas fa-credit-card" style="color:<?= htmlspecialchars($kart['renk'] ?: '#1e3a5f') ?>"></i>
            <?= htmlspecialchars(kkKartEtiket($kart)) ?>
            <?php if (!$kart['is_active']): ?><span class="badge bg-secondary">Pasif</span><?php endif; ?>
        </h4>
        <small class="text-muted">Kesim: her ayın <?= (int)$kart['kesim_gunu'] ?>'i · Son ödeme: kesim +<?= (int)$kart['son_odeme_gun_farki'] ?> gün · Taksit ilk ekstre: <?= KK_TAKSIT_ILK_EKSTRE[$kart['taksit_ilk_ekstre']] ?? $kart['taksit_ilk_ekstre'] ?></small>
    </div>
    <div class="no-print">
        <a href="<?= url('kk_harcama_ekle', ['kart' => $kartId]) ?>" class="btn btn-success btn-sm"><i class="fas fa-plus"></i> Harcama</a>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#odemeModal"><i class="fas fa-money-bill-wave"></i> Ödeme</button>
        <a href="<?= url('kredi_kartlari', ['duzenle' => $kartId]) ?>" class="btn btn-outline-warning btn-sm"><i class="fas fa-edit"></i></a>
        <a href="<?= url('kredi_kartlari') ?>" class="btn btn-outline-secondary btn-sm">← Kartlar</a>
    </div>
</div>

<div class="row g-2 kkd-ozet mb-3">
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Kart Limiti</div><div class="val"><?= formatMoney($kart['kart_limiti']) ?> ₺</div></div></div>
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Toplam Borç (bloke)</div><div class="val text-danger"><?= formatMoney($ozet['toplam_yukumluluk']) ?> ₺</div></div></div>
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Güncel Dönem Borcu</div><div class="val"><?= formatMoney($ozet['guncel_borc']) ?> ₺</div></div></div>
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Bu Dönem Biriken</div><div class="val"><?= formatMoney($ozet['donem_ici']) ?> ₺</div></div></div>
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Vadesi Geçmiş</div><div class="val <?= $ozet['vadesi_gecmis'] > 0 ? 'text-danger' : '' ?>"><?= formatMoney($ozet['vadesi_gecmis']) ?> ₺</div></div></div>
    <div class="col-6 col-md-2"><div class="kutu"><div class="lbl">Kullanılabilir Limit</div><div class="val text-success"><?= formatMoney($ozet['kullanilabilir_limit']) ?> ₺</div></div></div>
</div>

<div class="alert <?= $ozet['gecikmis'] ? 'alert-danger' : ($ozet['yaklasan'] ? 'alert-warning' : 'alert-info') ?> py-2">
    <i class="fas fa-calendar-day"></i>
    Sonraki kesim: <strong><?= date('d.m.Y', strtotime($ozet['sonraki_kesim'])) ?></strong> ·
    Sonraki son ödeme: <strong><?= date('d.m.Y', strtotime($ozet['sonraki_son_odeme'])) ?></strong>
    <?php if ($ozet['gecikmis']): ?> · <strong class="text-danger">Vadesi geçmiş <?= formatMoney($ozet['vadesi_gecmis']) ?> ₺ ödeme var!</strong><?php endif; ?>
</div>

<div class="row">
    <!-- SOL: Ekstreler + Projeksiyon -->
    <div class="col-lg-5">
        <div class="card mb-3">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-file-invoice-dollar"></i> Ekstreler</h6></div>
            <div class="table-responsive" style="max-height:360px; overflow:auto;">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light"><tr><th>Dönem</th><th>Son Ödeme</th><th class="text-end">Tutar</th><th class="text-center">Durum</th></tr></thead>
                    <tbody>
                    <?php if (!$donemler): ?><tr><td colspan="4" class="text-center text-muted py-3">Henüz kayıt yok</td></tr><?php endif; ?>
                    <?php foreach ($donemler as $d):
                        $gelecek = $d['ekstre_donem'] > $ozet['sonraki_kesim'];
                        $acik    = $d['ekstre_donem'] === $ozet['sonraki_kesim'];
                        $durumBadge = $gelecek ? '<span class="badge bg-light text-dark">Gelecek</span>'
                                    : ($acik ? '<span class="badge bg-primary">Açık dönem</span>'
                                    : ($d['durum'] === 'odendi' ? '<span class="badge bg-success">Ödendi</span>'
                                    : ($d['durum'] === 'kismi' ? '<span class="badge bg-warning text-dark">Kısmi</span>'
                                    : ($d['durum'] === 'gecikmis' || ($d['son_odeme'] < date('Y-m-d') && (float)$d['odenen'] < (float)$d['donem_toplam'])
                                        ? '<span class="badge bg-danger">Gecikmiş</span>'
                                        : '<span class="badge bg-secondary">Açık</span>'))));
                    ?>
                        <tr>
                            <td><a href="<?= url('kk_ekstre_goruntule', ['id' => $kartId, 'donem' => $d['ekstre_donem']]) ?>"><?= date('m.Y', strtotime($d['ekstre_donem'])) ?></a>
                                <small class="text-muted d-block"><?= date('d.m.Y', strtotime($d['ekstre_donem'])) ?></small></td>
                            <td><small><?= date('d.m.Y', strtotime($d['son_odeme'])) ?></small></td>
                            <td class="text-end"><?= formatMoney($d['donem_toplam']) ?> ₺
                                <?php if ($d['odenen'] > 0): ?><small class="text-success d-block">↓<?= formatMoney($d['odenen']) ?></small><?php endif; ?>
                            </td>
                            <td class="text-center"><?= $durumBadge ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-chart-bar"></i> 12 Aylık Ekstre Projeksiyonu</h6></div>
            <div class="card-body">
                <div class="d-flex gap-1 align-items-end" style="overflow-x:auto;">
                    <?php foreach ($projeksiyon as $p): $gecti = $p['ekstre_donem'] < $ozet['sonraki_kesim']; ?>
                        <div class="text-center" style="min-width:52px;">
                            <div class="small fw-bold" style="font-size:10px;"><?= $p['taksit_toplam'] > 0 ? formatMoney($p['taksit_toplam']) : '' ?></div>
                            <div class="proj-col <?= $gecti ? 'gecti' : '' ?>">
                                <div class="proj-bar" style="height:<?= round(abs($p['taksit_toplam']) / $maxProj * 100) ?>%" title="<?= $p['kalem'] ?> kalem"></div>
                            </div>
                            <div class="small text-muted" style="font-size:10px;"><?= date('m.y', strtotime($p['ekstre_donem'])) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <table class="table table-sm mt-2 mb-0" style="font-size:12px;">
                    <thead><tr><th>Dönem</th><th>Son Ödeme</th><th class="text-end">Tek Çekim</th><th class="text-end">Taksit</th><th class="text-end">Toplam</th></tr></thead>
                    <tbody>
                        <?php foreach ($projeksiyon as $p): if ($p['taksit_toplam'] == 0) continue; ?>
                            <tr>
                                <td><?= date('m.Y', strtotime($p['ekstre_donem'])) ?></td>
                                <td><?= date('d.m.Y', strtotime($p['son_odeme_tarihi'])) ?></td>
                                <td class="text-end"><?= formatMoney($p['tekcekim']) ?></td>
                                <td class="text-end"><?= formatMoney($p['taksitli']) ?></td>
                                <td class="text-end fw-bold"><?= formatMoney($p['taksit_toplam']) ?> ₺</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- SAĞ: Harcamalar -->
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="fas fa-list"></i> Harcamalar <span class="badge bg-secondary"><?= count($harcamalar) ?></span></h6>
            </div>
            <div class="card-body py-2 no-print">
                <form method="GET" class="row g-1">
                    <input type="hidden" name="page" value="kredi_karti_detay">
                    <input type="hidden" name="id" value="<?= $kartId ?>">
                    <div class="col-4"><select name="donem" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Tüm dönemler</option>
                        <?php foreach ($donemler as $d): ?><option value="<?= $d['ekstre_donem'] ?>" <?= $fltDonem === $d['ekstre_donem'] ? 'selected' : '' ?>><?= date('m.Y', strtotime($d['ekstre_donem'])) ?></option><?php endforeach; ?>
                    </select></div>
                    <div class="col-4"><select name="kategori" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Tüm kategoriler</option>
                        <?php foreach ($kategoriler as $kat): ?><option value="<?= htmlspecialchars($kat) ?>" <?= $fltKat === $kat ? 'selected' : '' ?>><?= htmlspecialchars($kat) ?></option><?php endforeach; ?>
                    </select></div>
                    <div class="col-4"><select name="tip" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Tüm tipler</option>
                        <?php foreach (KK_HARCAMA_TIPLERI as $tk => $tv): ?><option value="<?= $tk ?>" <?= $fltTip === $tk ? 'selected' : '' ?>><?= $tv ?></option><?php endforeach; ?>
                    </select></div>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light"><tr>
                        <th>Tarih</th><th>Açıklama</th><th class="text-center">Taksit</th><th class="text-end">Tutar</th><th class="text-center no-print">İşlem</th>
                    </tr></thead>
                    <tbody>
                    <?php if (!$harcamalar): ?><tr><td colspan="5" class="text-center text-muted py-4">Kayıt yok</td></tr><?php endif; ?>
                    <?php foreach ($harcamalar as $h): ?>
                        <tr class="<?= $h['durum'] === 'iptal' ? 'text-muted text-decoration-line-through' : '' ?>">
                            <td><small><?= date('d.m.Y', strtotime($h['tarih'])) ?></small></td>
                            <td>
                                <?= htmlspecialchars($h['aciklama']) ?>
                                <?php if ($h['tip'] !== 'harcama'): ?><span class="badge bg-<?= $h['tip'] === 'iade' ? 'success' : 'dark' ?> ms-1"><?= KK_HARCAMA_TIPLERI[$h['tip']] ?></span><?php endif; ?>
                                <small class="d-block text-muted">
                                    <?= $h['isyeri'] ? htmlspecialchars($h['isyeri']) . ' · ' : '' ?>
                                    <?= $h['kategori'] ? htmlspecialchars($h['kategori']) : '' ?>
                                    <?= $h['cari_ad'] ? ' · ' . htmlspecialchars($h['cari_ad']) : '' ?>
                                </small>
                            </td>
                            <td class="text-center"><?= $h['taksit_sayisi'] > 1 ? $h['taksit_sayisi'] . 'x' : '—' ?></td>
                            <td class="text-end fw-bold <?= $h['tip'] === 'iade' ? 'text-success' : '' ?>"><?= formatMoney($h['tutar']) ?> ₺</td>
                            <td class="text-center text-nowrap no-print">
                                <a href="<?= url('kk_harcama_ekle', ['duzenle' => $h['id']]) ?>" class="btn btn-sm btn-outline-warning" title="Düzenle"><i class="fas fa-edit"></i></a>
                                <button type="button" class="btn btn-sm btn-outline-secondary" title="<?= $h['durum'] === 'iptal' ? 'Aktifleştir' : 'İptal et' ?>" onclick="kkHarcamaIptal(<?= $h['id'] ?>)"><i class="fas fa-<?= $h['durum'] === 'iptal' ? 'rotate-left' : 'ban' ?>"></i></button>
                                <button type="button" class="btn btn-sm btn-outline-danger" title="Sil" onclick="kkHarcamaSil(<?= $h['id'] ?>)"><i class="fas fa-trash"></i></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mt-3">
            <div class="card-header bg-white py-2"><h6 class="mb-0"><i class="fas fa-money-check-alt"></i> Ödemeler <span class="badge bg-secondary"><?= count($odemeler) ?></span></h6></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>Tarih</th><th>Tip</th><th>Kasa</th><th>Not</th><th class="text-end">Tutar</th><th class="no-print"></th></tr></thead>
                    <tbody>
                    <?php if (!$odemeler): ?><tr><td colspan="6" class="text-center text-muted py-3">Ödeme yok</td></tr><?php endif; ?>
                    <?php foreach ($odemeler as $o): ?>
                        <tr>
                            <td><small><?= date('d.m.Y', strtotime($o['tarih'])) ?></small></td>
                            <td><small><?= ucfirst($o['tip']) ?></small></td>
                            <td><small><?= $o['kasa_ad'] ? htmlspecialchars($o['kasa_ad']) : '<span class="text-muted">—</span>' ?></small></td>
                            <td><small><?= htmlspecialchars($o['aciklama'] ?? '') ?></small></td>
                            <td class="text-end text-success fw-bold"><?= formatMoney($o['tutar']) ?> ₺</td>
                            <td class="no-print"><button type="button" class="btn btn-sm btn-outline-danger" onclick="kkOdemeSil(<?= $o['id'] ?>)"><i class="fas fa-trash"></i></button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Ödeme modalı -->
<div class="modal fade" id="odemeModal" tabindex="-1">
  <div class="modal-dialog"><div class="modal-content">
    <form method="POST">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="odeme_ekle">
      <div class="modal-header bg-primary text-white py-2"><h6 class="modal-title"><i class="fas fa-money-bill-wave"></i> Kredi Kartı Ödemesi</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-2">
          <div class="col-6"><label class="form-label small">Tarih</label><input type="date" name="odeme_tarih" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
          <div class="col-6"><label class="form-label small fw-bold">Tutar (₺)</label><input type="number" name="odeme_tutar" id="odemeTutar" class="form-control form-control-sm" step="0.01" min="0.01" required></div>
          <div class="col-12"><label class="form-label small">Hangi ekstre için?</label>
            <select name="ekstre_id" class="form-select form-select-sm">
              <option value="">Belirtme (genel ödeme)</option>
              <?php foreach ($donemler as $d): if ($d['ekstre_id'] === null) continue; ?>
                <option value="<?= $d['ekstre_id'] ?>"><?= date('m.Y', strtotime($d['ekstre_donem'])) ?> — <?= formatMoney($d['toplam_borc'] ?: $d['donem_toplam']) ?> ₺ (ödenen <?= formatMoney($d['odenen']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-6"><label class="form-label small">Ödeme Tipi</label>
            <select name="odeme_tip" class="form-select form-select-sm">
              <option value="manuel">Manuel</option><option value="tam">Tam ödeme</option><option value="asgari">Asgari</option><option value="kismi">Kısmi</option>
            </select>
          </div>
          <div class="col-6"><label class="form-label small">Kaynak Kasa (banka)</label>
            <select name="odeme_kasa_id" class="form-select form-select-sm">
              <option value="">— Kasaya yansıtma —</option>
              <?php foreach ($kasaListesi as $ka): ?><option value="<?= $ka['id'] ?>" <?= $kart['odeme_kasa_id'] == $ka['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ka['ad']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-12"><label class="form-label small">Not</label><input type="text" name="odeme_aciklama" class="form-control form-control-sm" maxlength="255"></div>
        </div>
        <div class="alert alert-light border mt-2 mb-0 small">
          Güncel dönem borcu: <strong><?= formatMoney($ozet['guncel_borc']) ?> ₺</strong> ·
          <a href="#" onclick="document.getElementById('odemeTutar').value='<?= number_format($ozet['guncel_borc'], 2, '.', '') ?>';return false;">tümünü öde</a>
        </div>
      </div>
      <div class="modal-footer py-2"><button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Vazgeç</button><button type="submit" class="btn btn-primary btn-sm">Ödemeyi Kaydet</button></div>
    </form>
  </div></div>
</div>

<form method="POST" id="hSilForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="harcama_sil"><input type="hidden" name="harcama_id" id="hSilId"></form>
<form method="POST" id="hIptalForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="harcama_iptal"><input type="hidden" name="harcama_id" id="hIptalId"></form>
<form method="POST" id="oSilForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="odeme_sil"><input type="hidden" name="odeme_id" id="oSilId"></form>

<script>
function kkHarcamaSil(id){ if(confirm('Bu harcama ve tüm taksit planı silinecek. Emin misiniz?')){ document.getElementById('hSilId').value=id; document.getElementById('hSilForm').submit(); } }
function kkHarcamaIptal(id){ document.getElementById('hIptalId').value=id; document.getElementById('hIptalForm').submit(); }
function kkOdemeSil(id){ if(confirm('Ödeme silinecek. Kasaya işlendiyse o hareket de geri alınır. Emin misiniz?')){ document.getElementById('oSilId').value=id; document.getElementById('oSilForm').submit(); } }
</script>
