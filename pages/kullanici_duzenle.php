<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

requireAdmin();
checkCSRF();
$db = getDB();
$mesaj = '';
$hata = '';
$id = safeInt($_GET['id'] ?? 0);

$stmt = $db->prepare("SELECT * FROM `users` WHERE `id`=?");
$stmt->execute([$id]);
$kullanici = $stmt->fetch();

if (!$kullanici) { echo '<div class="alert alert-danger">Kullanıcı bulunamadı!</div>'; return; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = clean(trim($_POST['full_name'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $telefon = clean(trim($_POST['telefon'] ?? ''));
    $role = clean($_POST['role'] ?? 'user');

    // Manuel şifre değiştirme (opsiyonel)
    // ÖNEMLİ: Tarayıcı auto-fill koruması için hem alanlar dolu hem eşit olmalı
    $yeni_sifre = trim($_POST['yeni_sifre'] ?? '');
    $yeni_sifre_tekrar = trim($_POST['yeni_sifre_tekrar'] ?? '');
    $sifreDegistirecek = ($yeni_sifre !== '' && $yeni_sifre_tekrar !== '' && $yeni_sifre === $yeni_sifre_tekrar);

    if (!$full_name) {
        $hata = 'Ad Soyad zorunludur!';
    } elseif ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $hata = 'Geçerli bir e-posta girin!';
    } elseif (!in_array($role, ['user', 'admin'])) {
        $hata = 'Geçersiz yetki!';
    } elseif ($id == $_SESSION['user_id'] && $role !== 'admin') {
        $hata = 'Kendi yetkinizi düşüremezsiniz!';
    } elseif (($yeni_sifre !== '' || $yeni_sifre_tekrar !== '') && !$sifreDegistirecek) {
        $hata = 'Şifre alanları eşleşmiyor veya biri boş!';
    } elseif ($sifreDegistirecek && mb_strlen($yeni_sifre) < 6) {
        $hata = 'Yeni şifre en az 6 karakter olmalı!';
    } else {
        $db->prepare("UPDATE `users` SET `full_name`=?, `email`=?, `telefon`=?, `role`=? WHERE `id`=?")
            ->execute([$full_name, $email, $telefon, $role, $id]);
        logActivity('kullanici_duzenle', "Kullanıcı düzenlendi: {$kullanici['username']}");

        // Şifre değiştirme
        if ($sifreDegistirecek) {
            $hash = password_hash($yeni_sifre, PASSWORD_DEFAULT);
            $db->prepare("UPDATE `users` SET `password`=? WHERE `id`=?")->execute([$hash, $id]);
            logActivity('sifre_degistir_admin', "Yönetici şifre değiştirdi: {$kullanici['username']}");
            // Login denemelerini de sıfırla ki kilit varsa açılsın
            try {
                $db->prepare("DELETE FROM login_attempts WHERE username=?")->execute([$kullanici['username']]);
            } catch (Exception $e) {}
            $mesaj = 'Kullanıcı güncellendi ve şifre değiştirildi! Yeni şifre: <code>'
                   . htmlspecialchars($yeni_sifre) . '</code> (kullanıcı adı: <code>'
                   . htmlspecialchars($kullanici['username']) . '</code>)';
        } else {
            $mesaj = 'Kullanıcı güncellendi!';
        }

        setFlash('success', '<i class="fas fa-check-circle"></i> ' . $mesaj);
        redirectTo('kullanicilar');

        $stmt = $db->prepare("SELECT * FROM `users` WHERE `id`=?");
        $stmt->execute([$id]);
        $kullanici = $stmt->fetch();

        if ($id == $_SESSION['user_id']) {
            $_SESSION['full_name'] = $full_name;
            $_SESSION['role'] = $role;
            $_SESSION['email'] = $email;
        }
    }
}
?>

<?php if ($mesaj): ?><div class="alert alert-success"><?= $mesaj ?></div><?php endif; ?>
<?php if ($hata): ?><div class="alert alert-danger"><?= $hata ?></div><?php endif; ?>

<div class="card">
    <div class="card-header bg-white">
        <h5><i class="fas fa-user-edit"></i> <?= htmlspecialchars($kullanici['username']) ?></h5>
    </div>
    <div class="card-body">
        <form method="POST">
            <?= csrfField() ?>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">Kullanıcı Adı</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($kullanici['username']) ?>" disabled>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-bold">Ad Soyad *</label>
                    <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($kullanici['full_name']) ?>" required maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Yetki</label>
                    <select name="role" class="form-select">
                        <option value="user" <?= $kullanici['role'] === 'user' ? 'selected' : '' ?>>👤 Kullanıcı</option>
                        <option value="admin" <?= $kullanici['role'] === 'admin' ? 'selected' : '' ?>>👑 Yönetici</option>
                    </select>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">E-posta</label>
                    <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($kullanici['email'] ?? '') ?>" maxlength="100">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Telefon</label>
                    <input type="text" name="telefon" class="form-control" value="<?= htmlspecialchars($kullanici['telefon'] ?? '') ?>" maxlength="30">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">Son Giriş</label>
                    <input type="text" class="form-control" value="<?= $kullanici['last_login'] ? date('d.m.Y H:i', strtotime($kullanici['last_login'])) : 'Hiç giriş yapmadı' ?>" disabled>
                </div>
            </div>
            <hr>

            <h6 class="text-warning"><i class="fas fa-key"></i> Şifre Ayarları</h6>
            <p class="text-muted small mb-3">
                <strong>ÖNEMLİ:</strong> Şifreyi değiştirmek için aşağıdaki
                <span class="badge bg-warning text-dark">Şifre Değiştir</span>
                butonuna basıp iki alanı doldur. Buton basılı değilse şifre <strong>DEĞİŞMEZ</strong>.
            </p>

            <div class="mb-2">
                <button type="button" class="btn btn-outline-warning" id="sifreDegistirTogle" onclick="sifreAlaniAcKapat()">
                    <i class="fas fa-lock"></i> Şifre Değiştir
                </button>
                <span id="sifreDurum" class="ms-2 text-muted small">Şifre değişmeyecek (butona bas)</span>
            </div>

            <div class="row" id="sifreAlani" style="display:none;">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Yeni Şifre <small class="text-muted">(en az 6 karakter)</small></label>
                    <div class="input-group">
                        <input type="text" name="yeni_sifre" id="yeniSifre" class="form-control" placeholder="Yeni şifreyi yaz"
                               autocomplete="off" data-lpignore="true" spellcheck="false"
                               style="font-family:monospace; font-weight:bold; letter-spacing:1px;">
                        <button type="button" class="btn btn-outline-secondary" onclick="sifreGoster('yeniSifre', this)"><i class="fas fa-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Yeni Şifre (Tekrar)</label>
                    <div class="input-group">
                        <input type="text" name="yeni_sifre_tekrar" id="yeniSifreTekrar" class="form-control" placeholder="Aynı şifreyi tekrar yaz"
                               autocomplete="off" data-lpignore="true" spellcheck="false"
                               style="font-family:monospace; font-weight:bold; letter-spacing:1px;">
                        <button type="button" class="btn btn-outline-secondary" onclick="sifreGoster('yeniSifreTekrar', this)"><i class="fas fa-eye-slash"></i></button>
                    </div>
                </div>
                <div class="col-12">
                    <div id="sifreEslesme" class="small"></div>
                </div>
            </div>
            <hr>

            <button type="submit" class="btn btn-warning"><i class="fas fa-save"></i> Güncelle</button>
            <a href="<?= url('kullanicilar', ['sifre_sifirla' => $kullanici['id']]) ?>" class="btn btn-info" onclick="return confirm('Otomatik rastgele şifre üretilecek. Emin misiniz?')"><i class="fas fa-random"></i> Rastgele Şifre Üret</a>
            <a href="<?= url('kullanicilar') ?>" class="btn btn-secondary">Geri Dön</a>
        </form>
    </div>
</div>

<script>
function sifreGoster(inputId, btn) {
    const inp = document.getElementById(inputId);
    if (inp.type === 'text') {
        inp.type = 'password';
        btn.innerHTML = '<i class="fas fa-eye"></i>';
    } else {
        inp.type = 'text';
        btn.innerHTML = '<i class="fas fa-eye-slash"></i>';
    }
}

let sifreAlaniAcik = false;
function sifreAlaniAcKapat() {
    sifreAlaniAcik = !sifreAlaniAcik;
    const alan = document.getElementById('sifreAlani');
    const btn = document.getElementById('sifreDegistirTogle');
    const durum = document.getElementById('sifreDurum');

    if (sifreAlaniAcik) {
        alan.style.display = 'flex';
        btn.classList.remove('btn-outline-warning');
        btn.classList.add('btn-warning');
        btn.innerHTML = '<i class="fas fa-lock-open"></i> Şifre Değişecek (iptal et)';
        durum.innerHTML = '<span class="text-warning fw-bold">⚠️ Şifre değişecek!</span>';
        setTimeout(() => document.getElementById('yeniSifre').focus(), 100);
    } else {
        alan.style.display = 'none';
        btn.classList.remove('btn-warning');
        btn.classList.add('btn-outline-warning');
        btn.innerHTML = '<i class="fas fa-lock"></i> Şifre Değiştir';
        durum.innerHTML = 'Şifre değişmeyecek (butona bas)';
        document.getElementById('yeniSifre').value = '';
        document.getElementById('yeniSifreTekrar').value = '';
    }
}

// Şifre eşleşme canlı kontrolü
function sifreEslesmeKontrol() {
    const s1 = document.getElementById('yeniSifre').value;
    const s2 = document.getElementById('yeniSifreTekrar').value;
    const el = document.getElementById('sifreEslesme');

    if (!s1 && !s2) { el.innerHTML = ''; return; }

    if (s1.length < 6) {
        el.innerHTML = '<span class="text-danger">❌ En az 6 karakter olmalı (' + s1.length + '/6)</span>';
    } else if (!s2) {
        el.innerHTML = '<span class="text-warning">⚠️ Tekrar alanını doldur</span>';
    } else if (s1 === s2) {
        el.innerHTML = '<span class="text-success">✅ Şifreler eşleşiyor</span>';
    } else {
        el.innerHTML = '<span class="text-danger">❌ Şifreler eşleşmiyor</span>';
    }
}
document.addEventListener('DOMContentLoaded', function() {
    document.getElementById('yeniSifre').addEventListener('input', sifreEslesmeKontrol);
    document.getElementById('yeniSifreTekrar').addEventListener('input', sifreEslesmeKontrol);
});
</script>