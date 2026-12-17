<?php
/**
 * Popup shipping estimator main page (zenX Shipping override).
 *
 * Same markup as core's template_default popup template, plus the
 * freight delivery-location picker injection after the estimator
 * module runs: this popup has no footer notifier and core's
 * estimator template does not print the quote's html_input key,
 * so without this the dropdown never shows on a stock store.
 * The injection script no-ops when the active template already
 * rendered the picker, so there is never a second copy.
 *
 * @license GNU General Public License v2.0
 */
?>
<body id="popupShippingEstimator">
<div class="shippingEstimatorWrapper biggerText">
<p><?php echo '<a href="javascript:window.close()">' . TEXT_CURRENT_CLOSE_WINDOW . '</a>'; ?></p>
      <?php require(DIR_WS_MODULES . zen_get_module_directory('shipping_estimator.php')); ?>
<?php
$zenxPicker = (string)($GLOBALS['zenx_freight_picker_html'] ?? '');
if ($zenxPicker !== '' && class_exists('zcObserverZenxFreightPicker')) {
    echo zcObserverZenxFreightPicker::injectionScript($zenxPicker);
}
?>
<p><?php echo '<a href="javascript:window.close()">' . TEXT_CURRENT_CLOSE_WINDOW . '</a>'; ?></p>
</div>
</body>
