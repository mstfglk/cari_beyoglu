</div><!-- /main-content -->

<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script src="assets/js/kalem_mukerrer.js"></script>

<?php
// ============ GLOBAL JS KORUMA — TÜM POST FORMLARI İÇİN ============
// security.php yüklenmişse JS guard'ı otomatik enjekte et
if (function_exists('injectGlobalJSGuard')) {
    echo injectGlobalJSGuard();
}
?>

</body>
</html>
<?php
// Output buffer'ı düzgün flush et (PRG için açtığımız buffer'ı kapat ve gönder)
if (ob_get_level() > 0) {
    @ob_end_flush();
}
?>
