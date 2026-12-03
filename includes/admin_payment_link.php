<?php
$paymentRowsForShare = booking_payment_message_rows($paymentLinkBooking, $paymentLinkBalance, $paymentLinkDueDate);
if ($paymentLinkFirstDue > 0 && $paymentLinkFirstDue < $paymentLinkBalance) {
    $paymentRowsForShare['First instalment outstanding'] = 'Rs ' . number_format($paymentLinkFirstDue / 100, 2);
}
$paymentShareHeading = 'Anantha Event Lawns booking payment';
$paymentShareWhatsApp = booking_whatsapp_url((string) $paymentLinkBooking['whatsapp_number'], $paymentShareHeading, $paymentRowsForShare)
    ?: booking_whatsapp_url((string) $paymentLinkBooking['phone'], $paymentShareHeading, $paymentRowsForShare);
$paymentShareEmail = (string) $paymentLinkBooking['email'];
?>
<details class="payment-share">
  <summary>Share payment link</summary>
  <label>Customer payment link
    <input type="url" readonly value="<?= h($paymentRowsForShare['Payment link']) ?>" onclick="this.select()">
  </label>
  <?php if ($paymentShareWhatsApp): ?>
    <a class="btn" target="_blank" rel="noopener" href="<?= h($paymentShareWhatsApp) ?>">WhatsApp</a>
  <?php endif; ?>
  <?php if (filter_var($paymentShareEmail, FILTER_VALIDATE_EMAIL)): ?>
    <?php $paymentEmailBody = implode("\r\n", array_map(static fn($label, $value) => $label . ': ' . $value, array_keys($paymentRowsForShare), $paymentRowsForShare)); ?>
    <a class="btn" href="<?= h('mailto:' . str_replace('%40', '@', rawurlencode($paymentShareEmail)) . '?subject=' . rawurlencode($paymentShareHeading) . '&body=' . rawurlencode($paymentEmailBody)) ?>">Email</a>
  <?php endif; ?>
</details>
