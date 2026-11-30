<?php /* footerscript.php – all scripts with correct relative paths. */ ?>
<script src="<?= versioned_asset('assets/vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<?php if (!empty($needsCharts)): ?>
<script src="<?= versioned_asset('assets/vendor/chartjs/chart.umd.js') ?>"></script>
<?php endif; ?>
<?php if (!empty($needsQR)): ?>
<script src="<?= versioned_asset('assets/vendor/qr/qrcode.js') ?>"></script>
<?php endif; ?>
<script src="<?= versioned_asset('assets/vendor/sweetalert2/sweetalert2.all.min.js') ?>"></script>
<script src="<?= versioned_asset('assets/js/app.js') ?>"></script>
<?php if (!empty($needsItems)): ?>
<script src="<?= versioned_asset('assets/js/items.js') ?>"></script>
<?php endif; ?>
<?= $extraScripts ?? '' ?>
<script>
function openMaterialPdf(url, mode, printCount) {
  mode = (mode || 'print').toLowerCase();
  printCount = parseInt(printCount, 10) || 0;
  var targetUrl = url;
  var sep = targetUrl.indexOf('?') !== -1 ? '&' : '?';
  if (!/[?&]mode=/.test(targetUrl)) {
    targetUrl += sep + 'mode=' + encodeURIComponent(mode);
  }
  if (mode === 'print' && printCount >= 1) {
    var reason = window.prompt('Please enter a reason for reprinting this pass (Copy #' + (printCount + 1) + '):');
    if (reason === null) return false;
    var trimmed = reason.trim();
    if (trimmed === '') {
      alert('A reason is required to reprint a pass.');
      return false;
    }
    var sep2 = targetUrl.indexOf('?') !== -1 ? '&' : '?';
    targetUrl += sep2 + 'reason=' + encodeURIComponent(trimmed);
  }
  if (mode === 'download') {
    window.location.href = targetUrl;
  } else {
    window.open(targetUrl, '_blank');
  }
  return false;
}
</script>
</body>
</html>
