<?php
if (!defined('APP_LOADED')) { http_response_code(403); die('Doğrudan erişim yasak.'); }
// İnce sarmalayıcı: /kk_harcama_duzenle/5  →  kk_harcama_ekle (duzenle modu)
$_GET['duzenle'] = safeInt($_GET['id'] ?? $_GET['duzenle'] ?? 0);
require __DIR__ . '/kk_harcama_ekle.php';
