<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }

requireAdmin();
$db = getDB();

$mesaj = ''; $hata = '';

// Tüm yıkıcı işlemler POST + CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $hata = 'Güvenlik doğrulaması başarısız!';
    } else {
        $action = $_POST['action'] ?? '';
        $uid    = safeInt($_POST['id'] ?? 0);

        if ($action === 'toggle' && $uid) {
            if ($uid != $_SESSION['user_id']) {
                $u = $db->prepare("SELECT `is_active` FROM `users` WHERE `id`=?");
                $u->execute([$uid]);
                $current = $u->fetchColumn();
                $newStatus = $current ? 0 : 1;
                $db->prepare("UPDATE `users` SET `is_active`=? WHERE `id`=?")->execute([$newStatus, $uid]);
                logActivity('kullanici_toggle', "ID=$uid -> ".($newStatus?'aktif':'pasif'));
                $mesaj = 'Kullanıcı durumu güncellendi!';
            }
        } elseif ($action === 'sifre_sifirla' && $uid) {
            $yeniSifre = generatePassword(10);
            $hash = password_hash($yeniSifre, PASSWORD_DEFAULT);
            $db->prepare("UPDATE `users` SET `password`=? WHERE `id`=?")->execute([$hash, $uid]);

            $u = $db->prepare("SELECT * FROM `users` WHERE `id`=?");
            $u->execute([$uid]);
            $kullanici = $u->fetch();

            if (!empty($kullanici['email'])) {
                $mailBody = "
                    <h3>Şifreniz Sıfırlandı</h3>
                    <p>Merhaba <strong>".htmlspecialchars($kullanici['full_name'])."</strong>,</p>
                    <p>Şifreniz yönetici tarafından sıfırlanmıştır.</p>
                    <div style='background:#f8f9fa; padding:15px; border-radius:8px;'>
                        <p><strong>Kullanıcı Adı:</strong> ".htmlspecialchars($kullanici['username'])."</p>
                        <p><strong>Yeni Şifre:</strong> <code style='font-size:18px;'>".htmlspecialchars($yeniSifre)."</code></p>
                    </div>";
                sendMail($kullanici['email'], SITE_NAME . ' - Şifre Sıfırlandı', $mailBody);
            }
            logActivity('sifre_sifirla', "ID=$uid");
            $mesaj = "Şifre sıfırlandı! Yeni şifre: <strong><code>".htmlspecialchars($yeniSifre)."</code></strong>"
                  . (!empty($kullanici['email']) ? "<br><small>E-posta ile de gönderildi: ".htmlspecialchars($kullanici['email'])."</small>" : "");
        } elseif ($action === 'sil' && $uid) {
            if ($uid != $_SESSION['user_id']) {
                $db->prepare("DELETE FROM `users` WHERE `id`=?")->execute([$uid]);
                logActivity('kullanici_sil', "ID=$uid");
                $mesaj = 'Kullanıcı silindi!';
            } else {
                $hata = 'Kendinizi silemezsiniz!';
            }
        }
    }
}
if ($mesaj) echo '<div class="alert alert-success">'.$mesaj.'</div>';
if ($hata)  echo '<div class="alert alert-danger">'.htmlspecialchars($hata).'</div>';

$users = $db->query("SELECT * FROM `users` ORDER BY `id` ASC")->fetchAll();
?>

<div class="card mb-3">
    <div class="card-body d-flex justify-content-between align-items-center">
        <span>Toplam <strong><?= count($users) ?></strong> kullanıcı</span>
        <a href="<?= url('kullanici_ekle') ?>" class="btn btn-success">
            <i class="fas fa-user-plus"></i> Yeni Kullanıcı Ekle
        </a>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover">
                <thead class="table-dark">
                    <tr>
                        <th>ID</th>
                        <th>Kullanıcı Adı</th>
                        <th>Ad Soyad</th>
                        <th>E-posta</th>
                        <th>Telefon</th>
                        <th>Yetki</th>
                        <th>Son Giriş</th>
                        <th>Durum</th>
                        <th class="text-center">İşlemler</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                    <tr class="<?= !$u['is_active'] ? 'table-secondary' : '' ?>">
                        <td><?= $u['id'] ?></td>
                        <td><strong><?= htmlspecialchars($u['username']) ?></strong></td>
                        <td><?= htmlspecialchars($u['full_name']) ?></td>
                        <td><?= htmlspecialchars($u['email'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($u['telefon'] ?? '-') ?></td>
                        <td>
                            <?php if ($u['role'] === 'admin'): ?>
                                <span class="badge bg-danger"><i class="fas fa-crown"></i> Yönetici</span>
                            <?php else: ?>
                                <span class="badge bg-info"><i class="fas fa-user"></i> Kullanıcı</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $u['last_login'] ? date('d.m.Y H:i', strtotime($u['last_login'])) : '<span class="text-muted">Hiç giriş yapmadı</span>' ?>
                        </td>
                        <td>
                            <?php if ($u['is_active']): ?>
                                <span class="badge bg-success">Aktif</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Pasif</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <div class="btn-group btn-group-sm">
                                <a href="<?= url('kullanici_duzenle', ['id' => $u['id']]) ?>" class="btn btn-warning" title="Düzenle">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <button type="button" class="btn btn-info" title="Şifre Sıfırla" onclick="kullaniciAction('sifre_sifirla', <?= $u['id'] ?>, 'Bu kullanıcının şifresini sıfırlamak istediğinize emin misiniz?')">
                                    <i class="fas fa-key"></i>
                                </button>
                                <?php if ($u['id'] != $_SESSION['user_id']): ?>
                                <button type="button" class="btn btn-<?= $u['is_active'] ? 'secondary' : 'success' ?>" title="<?= $u['is_active'] ? 'Pasif Yap' : 'Aktif Yap' ?>" onclick="kullaniciAction('toggle', <?= $u['id'] ?>, '<?= $u['is_active'] ? 'Pasif yapılacak. Emin misiniz?' : 'Aktif edilecek. Emin misiniz?' ?>')">
                                    <i class="fas fa-<?= $u['is_active'] ? 'ban' : 'check' ?>"></i>
                                </button>
                                <button type="button" class="btn btn-danger" title="Sil" onclick="kullaniciAction('sil', <?= $u['id'] ?>, 'Bu kullanıcıyı kalıcı olarak silmek istediğinize emin misiniz?')">
                                    <i class="fas fa-trash"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-header bg-info text-white">
        <h6 class="mb-0"><i class="fas fa-info-circle"></i> Yetki Açıklamaları</h6>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <h6><span class="badge bg-danger"><i class="fas fa-crown"></i> Yönetici</span></h6>
                <ul class="small">
                    <li>Tüm modüllere tam erişim</li>
                    <li>Kullanıcı ekleme, düzenleme, silme</li>
                    <li>Şifre sıfırlama</li>
                    <li>Yetki değiştirme</li>
                </ul>
            </div>
            <div class="col-md-6">
                <h6><span class="badge bg-info"><i class="fas fa-user"></i> Kullanıcı</span></h6>
                <ul class="small">
                    <li>Cari, Stok, Fatura modüllerine erişim</li>
                    <li>Kendi profilini düzenleme</li>
                    <li>Kendi şifresini değiştirme</li>
                    <li>Kullanıcı yönetimine erişemez</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<form method="POST" id="actionForm" style="display:none">
    <?= csrfField() ?>
    <input type="hidden" name="action" id="actionType">
    <input type="hidden" name="id" id="actionId">
</form>

<script>
function kullaniciAction(type, id, msg) {
    if (confirm(msg)) {
        document.getElementById('actionType').value = type;
        document.getElementById('actionId').value = id;
        document.getElementById('actionForm').submit();
    }
}
</script>
