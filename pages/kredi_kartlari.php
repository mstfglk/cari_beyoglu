<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
requireAdmin();
$db = getDB();
$mesaj = ''; $hata = '';

// Tablo yoksa oluştur
try { $db->query("SELECT 1 FROM `kk_kartlar` LIMIT 1"); }
catch (PDOException $e) {
    if (function_exists('initDB')) { try { initDB($db); } catch (Exception $ee) {} }
    try { $db->query("SELECT 1 FROM `kk_kartlar` LIMIT 1"); }
    catch (PDOException $e2) {
        echo '<div class="alert alert-danger"><h5>⚠ Veritabanı Eksik</h5><p><code>kk_kartlar</code> tablosu bulunamadı. <code>includes/config.php</code> güncel değil.</p></div>';
        return;
    }
}

$kasaListesi = $db->query("SELECT `id`,`kod`,`ad`,`tip` FROM `kasalar` WHERE `is_active`=1 AND `tip` IN ('banka','nakit') ORDER BY `tip`,`ad`")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'ekle' || $action === 'duzenle') {
            $kid        = safeInt($_POST['id'] ?? 0);
            $banka_ad   = clean(trim($_POST['banka_ad'] ?? ''));
            $kart_adi   = clean(trim($_POST['kart_adi'] ?? ''));
            $son_dort   = preg_replace('/\D/', '', $_POST['son_dort'] ?? '');
            $son_dort   = $son_dort !== '' ? substr($son_dort, -4) : null;
            $limit      = safeFloat($_POST['kart_limiti'] ?? 0);
            $kesim      = max(1, min(31, safeInt($_POST['kesim_gunu'] ?? 1)));
            $gunFarki   = max(0, min(60, safeInt($_POST['son_odeme_gun_farki'] ?? 10)));
            $asgari     = round((float)str_replace(',', '.', $_POST['asgari_oran'] ?? '20'), 2);
            $ilkEkstre  = ($_POST['taksit_ilk_ekstre'] ?? 'sonraki') === 'ayni' ? 'ayni' : 'sonraki';
            $kasaId     = safeInt($_POST['odeme_kasa_id'] ?? 0) ?: null;
            $devir      = safeFloat($_POST['devir_bakiye'] ?? 0);
            $devirSonOd = (!empty($_POST['devir_son_odeme']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['devir_son_odeme'])) ? $_POST['devir_son_odeme'] : null;
            $sahip      = clean(trim($_POST['kart_sahibi'] ?? ''));
            $renk       = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['renk'] ?? '') ? $_POST['renk'] : '#1e3a5f';
            $aciklama   = clean(trim($_POST['aciklama'] ?? ''));

            if (!$banka_ad || !$kart_adi) {
                $hata = 'Banka adı ve kart adı zorunludur!';
            } elseif ($limit < 0) {
                $hata = 'Kart limiti negatif olamaz!';
            } elseif ($asgari < 0 || $asgari > 100) {
                $hata = 'Asgari ödeme oranı 0–100 arası olmalı!';
            } elseif ($kasaId !== null && !in_array($kasaId, array_column($kasaListesi, 'id'))) {
                $hata = 'Geçersiz ödeme kasası!';
            } elseif ($action === 'duzenle' && !$kid) {
                $hata = 'Geçersiz kayıt!';
            } else {
                if ($action === 'ekle') {
                    $kod = kkKartKodUret($db);
                    $db->prepare("INSERT INTO `kk_kartlar`
                        (`kod`,`banka_ad`,`kart_adi`,`son_dort`,`kart_limiti`,`kesim_gunu`,`son_odeme_gun_farki`,`asgari_oran`,`taksit_ilk_ekstre`,`odeme_kasa_id`,`devir_bakiye`,`devir_son_odeme`,`kart_sahibi`,`renk`,`aciklama`,`created_by`)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                       ->execute([$kod,$banka_ad,$kart_adi,$son_dort,$limit,$kesim,$gunFarki,$asgari,$ilkEkstre,$kasaId,$devir,$devirSonOd,$sahip,$renk,$aciklama,$_SESSION['user_id']]);
                    $yeniId = (int)$db->lastInsertId();
                    logActivity('kk_kart_ekle', "Kredi kartı: $kod $banka_ad $kart_adi");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Kredi kartı eklendi.');
                    redirectTo('kredi_karti_detay', ['id' => $yeniId]);
                } else {
                    $db->prepare("UPDATE `kk_kartlar` SET
                        `banka_ad`=?,`kart_adi`=?,`son_dort`=?,`kart_limiti`=?,`kesim_gunu`=?,`son_odeme_gun_farki`=?,`asgari_oran`=?,`taksit_ilk_ekstre`=?,`odeme_kasa_id`=?,`devir_bakiye`=?,`devir_son_odeme`=?,`kart_sahibi`=?,`renk`=?,`aciklama`=?
                        WHERE `id`=?")
                       ->execute([$banka_ad,$kart_adi,$son_dort,$limit,$kesim,$gunFarki,$asgari,$ilkEkstre,$kasaId,$devir,$devirSonOd,$sahip,$renk,$aciklama,$kid]);
                    // Kesim günü / taksit kuralı değişmişse mevcut harcamaların taksit planını tazele
                    if (!empty($_POST['plan_tazele'])) {
                        try {
                            $db->beginTransaction();
                            $hs = $db->query("SELECT id FROM `kk_harcamalar` WHERE `kart_id`=" . (int)$kid . " AND `durum`='aktif'");
                            foreach ($hs->fetchAll(PDO::FETCH_COLUMN) as $hid) {
                                kkHarcamaTaksitleriYaz($db, (int)$hid);
                            }
                            $db->commit();
                        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); }
                    }
                    logActivity('kk_kart_duzenle', "Kredi kartı #$kid güncellendi");
                    setFlash('success', '<i class="fas fa-check-circle"></i> Kart güncellendi.');
                    redirectTo('kredi_kartlari');
                }
            }
        } elseif ($action === 'durum') {
            $kid = safeInt($_POST['id'] ?? 0);
            $db->prepare("UPDATE `kk_kartlar` SET `is_active` = 1 - `is_active` WHERE `id`=?")->execute([$kid]);
            logActivity('kk_kart_durum', "Kredi kartı #$kid durum değişti");
            setFlash('success', '<i class="fas fa-check-circle"></i> Durum güncellendi.');
            redirectTo('kredi_kartlari');
        } elseif ($action === 'sil') {
            $kid = safeInt($_POST['id'] ?? 0);
            $harcamaVar = (int)$db->query("SELECT COUNT(*) FROM `kk_harcamalar` WHERE `kart_id`=" . (int)$kid)->fetchColumn();
            $odemeVar   = (int)$db->query("SELECT COUNT(*) FROM `kk_odemeler` WHERE `kart_id`=" . (int)$kid)->fetchColumn();
            if ($harcamaVar > 0 || $odemeVar > 0) {
                $hata = "Bu kartın $harcamaVar harcaması, $odemeVar ödemesi var — silinemez. <strong>Pasife</strong> alın.";
            } else {
                $db->prepare("DELETE FROM `kk_kartlar` WHERE `id`=?")->execute([$kid]);
                logActivity('kk_kart_sil', "Kredi kartı #$kid silindi");
                setFlash('success', '<i class="fas fa-check-circle"></i> Kart silindi.');
                redirectTo('kredi_kartlari');
            }
        }
    }
}

$tumKartlar = kkKartlarOzet($db, false);
$aktifSayi  = count(array_filter($tumKartlar, fn($k) => $k['is_active']));

$duzenleId = safeInt($_GET['duzenle'] ?? 0);
$duzenle = null;
if ($duzenleId) {
    $s = $db->prepare("SELECT * FROM `kk_kartlar` WHERE `id`=?");
    $s->execute([$duzenleId]);
    $duzenle = $s->fetch();
}

// Toplamlar
$topLimit = 0; $topBorc = 0; $topKullanilabilir = 0;
foreach ($tumKartlar as $k) {
    if (!$k['is_active']) continue;
    $topLimit += (float)$k['kart_limiti'];
    $topBorc  += max(0, $k['ozet']['toplam_yukumluluk']);
    $topKullanilabilir += max(0, $k['ozet']['kullanilabilir_limit']);
}
?>

<?php if ($hata): ?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= $hata ?></div><?php endif; ?>

<style>
    .kk-kart {
        border-radius: 14px; color: #fff; padding: 16px 18px; position: relative;
        min-height: 150px; box-shadow: 0 3px 10px rgba(0,0,0,.15); overflow: hidden;
    }
    .kk-kart::after { content:''; position:absolute; right:-40px; top:-40px; width:140px; height:140px; background:rgba(255,255,255,.08); border-radius:50%; }
    .kk-kart .kk-chip { width:34px; height:24px; border-radius:5px; background:linear-gradient(135deg,#e9c46a,#d4a017); margin-bottom:8px; }
    .kk-kart .kk-num { font-family:'Courier New',monospace; letter-spacing:2px; font-size:15px; }
    .kk-doluluk { height:7px; background:rgba(255,255,255,.25); border-radius:4px; overflow:hidden; }
    .kk-doluluk > span { display:block; height:100%; background:#fff; }
    .kk-pasif { opacity:.5; }
    @media print { .no-print { display:none !important; } }
</style>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0"><i class="fas fa-credit-card text-primary"></i> Kredi Kartları <span class="badge bg-secondary"><?= $aktifSayi ?> aktif</span></h4>
</div>

<div class="row g-2 mb-3">
    <div class="col-md-4"><div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="text-muted small">Toplam Limit</div><div class="h5 mb-0"><?= formatMoney($topLimit) ?> ₺</div>
    </div></div></div>
    <div class="col-md-4"><div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="text-muted small">Toplam Borç (bloke)</div><div class="h5 mb-0 text-danger"><?= formatMoney($topBorc) ?> ₺</div>
    </div></div></div>
    <div class="col-md-4"><div class="card border-0 shadow-sm"><div class="card-body py-2">
        <div class="text-muted small">Toplam Kullanılabilir</div><div class="h5 mb-0 text-success"><?= formatMoney($topKullanilabilir) ?> ₺</div>
    </div></div></div>
</div>

<div class="row">
    <div class="col-lg-4 no-print">
        <div class="card">
            <div class="card-header bg-<?= $duzenle ? 'warning' : 'success' ?> text-<?= $duzenle ? 'dark' : 'white' ?> py-2">
                <h6 class="mb-0"><i class="fas fa-<?= $duzenle ? 'edit' : 'plus' ?>"></i> <?= $duzenle ? 'Kart Düzenle' : 'Yeni Kredi Kartı' ?></h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $duzenle ? 'duzenle' : 'ekle' ?>">
                    <?php if ($duzenle): ?><input type="hidden" name="id" value="<?= $duzenle['id'] ?>"><?php endif; ?>

                    <div class="row g-2">
                        <div class="col-7 mb-2">
                            <label class="form-label small fw-bold">Banka *</label>
                            <input type="text" name="banka_ad" class="form-control form-control-sm" required maxlength="100" list="bankaListe" value="<?= htmlspecialchars($duzenle['banka_ad'] ?? '') ?>" autofocus>
                            <datalist id="bankaListe">
                                <?php foreach (['Garanti BBVA','Yapı Kredi','İş Bankası','Akbank','QNB Finansbank','Denizbank','TEB','Halkbank','Ziraat Bankası','Vakıfbank','ING','HSBC','Enpara','Papara'] as $b): ?><option value="<?= $b ?>"><?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="col-5 mb-2">
                            <label class="form-label small">Son 4 Hane</label>
                            <input type="text" name="son_dort" class="form-control form-control-sm text-center" maxlength="4" inputmode="numeric" placeholder="1234" value="<?= htmlspecialchars($duzenle['son_dort'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Kart Adı *</label>
                        <input type="text" name="kart_adi" class="form-control form-control-sm" required maxlength="100" placeholder="Bonus Ticari, Maximum…" value="<?= htmlspecialchars($duzenle['kart_adi'] ?? '') ?>">
                    </div>
                    <div class="row g-2">
                        <div class="col-6 mb-2">
                            <label class="form-label small fw-bold">Kart Limiti (₺)</label>
                            <input type="number" name="kart_limiti" class="form-control form-control-sm" step="0.01" min="0" value="<?= htmlspecialchars($duzenle['kart_limiti'] ?? '0') ?>">
                        </div>
                        <div class="col-6 mb-2">
                            <label class="form-label small">Devir Borç (₺) <i class="fas fa-question-circle text-muted" title="Modüle geçişte kartın mevcut borcu"></i></label>
                            <input type="number" name="devir_bakiye" class="form-control form-control-sm" step="0.01" value="<?= htmlspecialchars($duzenle['devir_bakiye'] ?? '0') ?>">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Devir Borcun Son Ödeme Tarihi <span class="text-muted">(opsiyonel — geçmişse "vadesi geçmiş" sayılır)</span></label>
                        <input type="date" name="devir_son_odeme" class="form-control form-control-sm" value="<?= htmlspecialchars($duzenle['devir_son_odeme'] ?? '') ?>">
                    </div>
                    <div class="row g-2">
                        <div class="col-4 mb-2">
                            <label class="form-label small fw-bold">Hesap Kesim Günü</label>
                            <input type="number" name="kesim_gunu" class="form-control form-control-sm" min="1" max="31" required value="<?= htmlspecialchars($duzenle['kesim_gunu'] ?? '1') ?>">
                        </div>
                        <div class="col-4 mb-2">
                            <label class="form-label small">Son Ödeme +Gün</label>
                            <input type="number" name="son_odeme_gun_farki" class="form-control form-control-sm" min="0" max="60" value="<?= htmlspecialchars($duzenle['son_odeme_gun_farki'] ?? '10') ?>">
                        </div>
                        <div class="col-4 mb-2">
                            <label class="form-label small">Asgari %</label>
                            <input type="number" name="asgari_oran" class="form-control form-control-sm" step="0.01" min="0" max="100" value="<?= htmlspecialchars($duzenle['asgari_oran'] ?? '20') ?>">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Taksitli alışverişin 1. taksiti</label>
                        <select name="taksit_ilk_ekstre" class="form-select form-select-sm">
                            <?php foreach (KK_TAKSIT_ILK_EKSTRE as $k => $v): ?>
                                <option value="<?= $k ?>" <?= ($duzenle['taksit_ilk_ekstre'] ?? 'sonraki') === $k ? 'selected' : '' ?>><?= $v ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Ödeme Kasası (banka) <span class="text-muted">— ekstre ödemesi buradan çıkar</span></label>
                        <select name="odeme_kasa_id" class="form-select form-select-sm">
                            <option value="">— Seçilmedi (kasaya yansımaz) —</option>
                            <?php foreach ($kasaListesi as $ka): ?>
                                <option value="<?= $ka['id'] ?>" <?= ($duzenle['odeme_kasa_id'] ?? '') == $ka['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ka['ad']) ?> (<?= htmlspecialchars(kasaTipiAd($ka['tip'])) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2">
                        <div class="col-8 mb-2">
                            <label class="form-label small">Kart Sahibi</label>
                            <input type="text" name="kart_sahibi" class="form-control form-control-sm" maxlength="100" value="<?= htmlspecialchars($duzenle['kart_sahibi'] ?? '') ?>">
                        </div>
                        <div class="col-4 mb-2">
                            <label class="form-label small">Renk</label>
                            <input type="color" name="renk" class="form-control form-control-sm form-control-color w-100" value="<?= htmlspecialchars($duzenle['renk'] ?? '#1e3a5f') ?>">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Açıklama</label>
                        <textarea name="aciklama" class="form-control form-control-sm" rows="2" maxlength="500"><?= htmlspecialchars($duzenle['aciklama'] ?? '') ?></textarea>
                    </div>
                    <?php if ($duzenle): ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="plan_tazele" value="1" id="planTazele">
                            <label class="form-check-label small" for="planTazele">Kesim günü / taksit kuralı değişti — mevcut harcamaların taksit planını yeniden hesapla</label>
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-<?= $duzenle ? 'warning' : 'success' ?> w-100">
                        <i class="fas fa-save"></i> <?= $duzenle ? 'Güncelle' : 'Kaydet' ?>
                    </button>
                    <?php if ($duzenle): ?><a href="<?= url('kredi_kartlari') ?>" class="btn btn-secondary w-100 mt-2">İptal</a><?php endif; ?>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <?php if (!$tumKartlar): ?>
            <div class="alert alert-info"><i class="fas fa-info-circle"></i> Henüz kredi kartı tanımlanmadı. Soldaki formdan ekleyin.</div>
        <?php endif; ?>
        <div class="row g-3">
            <?php foreach ($tumKartlar as $k): $o = $k['ozet']; ?>
                <div class="col-md-6">
                    <div class="kk-kart <?= $k['is_active'] ? '' : 'kk-pasif' ?>" style="background:linear-gradient(135deg, <?= htmlspecialchars($k['renk'] ?: '#1e3a5f') ?>, <?= htmlspecialchars($k['renk'] ?: '#1e3a5f') ?>dd);">
                        <div class="d-flex justify-content-between">
                            <div>
                                <div class="kk-chip"></div>
                                <div class="fw-bold"><?= htmlspecialchars($k['banka_ad']) ?></div>
                                <div class="small opacity-75"><?= htmlspecialchars($k['kart_adi']) ?></div>
                            </div>
                            <div class="text-end">
                                <?php if (!$k['is_active']): ?><span class="badge bg-light text-dark">Pasif</span><?php endif; ?>
                                <?php if ($o['gecikmis']): ?><span class="badge bg-danger d-block mt-1">Gecikmiş!</span>
                                <?php elseif ($o['yaklasan']): ?><span class="badge bg-warning text-dark d-block mt-1">Son ödeme yakın</span><?php endif; ?>
                            </div>
                        </div>
                        <div class="kk-num mt-2">**** **** **** <?= htmlspecialchars($k['son_dort'] ?: '????') ?></div>
                        <div class="d-flex justify-content-between small mt-2">
                            <span>Borç: <strong><?= formatMoney($o['toplam_yukumluluk']) ?> ₺</strong></span>
                            <span>Kullanılabilir: <strong><?= formatMoney($o['kullanilabilir_limit']) ?> ₺</strong></span>
                        </div>
                        <div class="kk-doluluk mt-1"><span style="width:<?= min(100, $o['doluluk_yuzde']) ?>%"></span></div>
                        <div class="d-flex justify-content-between small mt-1 opacity-75">
                            <span>Kesim: her ayın <?= (int)$k['kesim_gunu'] ?>'i</span>
                            <span>Sonraki son ödeme: <?= date('d.m.Y', strtotime($o['sonraki_son_odeme'])) ?></span>
                        </div>
                    </div>
                    <div class="d-flex gap-1 mt-1 no-print">
                        <a href="<?= url('kredi_karti_detay', ['id' => $k['id']]) ?>" class="btn btn-sm btn-primary flex-grow-1"><i class="fas fa-eye"></i> Detay / Ekstre</a>
                        <a href="<?= url('kk_harcama_ekle', ['kart' => $k['id']]) ?>" class="btn btn-sm btn-outline-success" title="Harcama ekle"><i class="fas fa-plus"></i></a>
                        <a href="<?= url('kk_odeme_ekle', ['kart' => $k['id']]) ?>" class="btn btn-sm btn-outline-primary" title="Ödeme yap"><i class="fas fa-money-bill-wave"></i> Öde</a>
                        <a href="<?= url('kredi_kartlari', ['duzenle' => $k['id']]) ?>" class="btn btn-sm btn-outline-warning"><i class="fas fa-edit"></i></a>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="kkDurum(<?= $k['id'] ?>)" title="<?= $k['is_active'] ? 'Pasife al' : 'Aktifleştir' ?>"><i class="fas fa-<?= $k['is_active'] ? 'eye-slash' : 'eye' ?>"></i></button>
                        <?php if (($k['ozet']['toplam_yukumluluk'] ?? 0) == 0): ?>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="kkSil(<?= $k['id'] ?>, '<?= htmlspecialchars(kkKartEtiket($k), ENT_QUOTES) ?>')"><i class="fas fa-trash"></i></button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<form method="POST" id="kkDurumForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="durum"><input type="hidden" name="id" id="kkDurumId"></form>
<form method="POST" id="kkSilForm" class="d-none"><?= csrfField() ?><input type="hidden" name="action" value="sil"><input type="hidden" name="id" id="kkSilId"></form>

<script>
function kkDurum(id){ document.getElementById('kkDurumId').value=id; document.getElementById('kkDurumForm').submit(); }
function kkSil(id, ad){ if(confirm('"'+ad+'" kartı silinecek. Emin misiniz?')){ document.getElementById('kkSilId').value=id; document.getElementById('kkSilForm').submit(); } }
</script>
