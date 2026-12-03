<?php
$bookingPayments = $payments[$id] ?? [];
$bookingCharges = $charges[$id] ?? [];
$invoiceCents = $pricing['net_cents'] + $booking['penalty_cents'];
$amountDue = $isCancelled ? 'Cancelled' : ($booking['quote_pending'] ? 'Awaiting quote' : $money($booking['due_cents']));
$totalLabel = $bookingCharges ? 'Total including charges' : 'Booking total';
$schedule = $booking['payment_schedule'];
$firstPaymentDue = $schedule['first_payment_due'];
$checkoutAmount = $schedule['checkout_amount'];
$isFirstInstalment = $checkoutAmount < $booking['due_cents'];
$fullBalance = $booking['due_cents'];
$feeBasisPoints = $booking['can_pay'] ? booking_convenience_fee_basis_points() : 0;
$fullPaymentFee = booking_convenience_fee_paise($fullBalance, $fullBalance, $feeBasisPoints);
?>
<section class="client-history-pricing" id="payment-<?= (int) $id ?>" aria-labelledby="payment-heading-<?= (int) $id ?>" tabindex="-1">
    <div class="client-finance-heading">
        <h4 id="payment-heading-<?= (int) $id ?>">Pricing and payments</h4>
        <?php if (!$isCancelled && !$booking['quote_pending']): ?>
            <span class="client-status" data-payment-status="<?= h($booking['payment_status']) ?>"><?= h($paymentStatuses[$booking['payment_status']] ?? status_label($booking['payment_status'])) ?></span>
        <?php endif; ?>
    </div>
    <dl class="client-finance-summary">
        <div><dt><?= h($totalLabel) ?></dt><dd><?= $booking['quote_pending'] ? ($isCancelled ? 'Unavailable' : 'Awaiting quote') : $money($invoiceCents) ?></dd></div>
        <div><dt>Verified payments, less refunds</dt><dd><?= $money($booking['paid_cents']) ?></dd></div>
        <div class="client-finance-due"><dt>Amount due</dt><dd><?= $amountDue ?></dd></div>
    </dl>
    <?php if (!$isCancelled && !$booking['quote_pending'] && $booking['due_cents'] > 0): ?>
        <p class="client-finance-note">
            <?php if ($isFirstInstalment): ?>
                First payment outstanding <strong><?= $money($firstPaymentDue) ?></strong>.
                Remaining <?= $money($booking['due_cents'] - $firstPaymentDue) ?> due by <strong><?= h($schedule['due_date']->format('j F Y')) ?></strong>.
            <?php else: ?>
                Balance due by <strong><?= h($schedule['due_date']->format('j F Y')) ?></strong>.
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($booking['can_pay']): ?>
        <div class="client-checkout" data-razorpay-checkout>
            <?php $testModeLabel = str_starts_with(RAZORPAY_KEY_ID, 'rzp_test_') ? ' (Test Mode)' : ''; ?>
            <?php if ($isFirstInstalment): ?>
                <button class="client-pay-button" type="button" data-pay-booking="<?= (int) $id ?>" data-amount="<?= $fullBalance ?>" data-payment-amount="<?= $checkoutAmount ?>">Pay first instalment <?= $money($checkoutAmount) ?> with Razorpay<?= $testModeLabel ?></button>
            <?php endif; ?>
            <button class="client-pay-button" type="button" data-pay-booking="<?= (int) $id ?>" data-amount="<?= $fullBalance ?>" data-full-payment-fee="<?= $fullPaymentFee ?>"<?= $fullPaymentFee > 0 ? ' aria-describedby="full-payment-fee-' . (int) $id . '"' : '' ?>>Pay full balance <?= $money($fullBalance + $fullPaymentFee) ?> with Razorpay<?= $testModeLabel ?></button>
            <p class="client-payment" data-razorpay-status role="status"></p>
            <a class="client-booking-link" href="<?= h('https://wa.me/' . WHATSAPP_NUMBER) ?>" data-razorpay-support hidden>Contact booking support</a>
        </div>
        <?php if ($fullPaymentFee > 0): ?>
            <p class="client-finance-note" id="full-payment-fee-<?= (int) $id ?>">Full payment includes a <?= h(rtrim(rtrim(number_format($feeBasisPoints / 100, 2, '.', ''), '0'), '.')) ?>% convenience fee of <?= $money($fullPaymentFee) ?>.</p>
        <?php endif; ?>
    <?php elseif ($booking['payable']): ?>
        <p class="client-finance-note">Online payment is temporarily unavailable. Contact booking support for help.</p>
    <?php endif; ?>
    <div class="client-finance-details<?= $bookingPayments ? '' : ' client-finance-details--no-history' ?>">
        <div class="client-finance-panel">
            <h5>Itemised pricing</h5>
            <?php if ($hasPrice || $bookingCharges): ?>
                <dl class="client-booking-amounts">
                    <?php if ($pricing['has_total']): ?>
                        <div><dt>Venue price</dt><dd><?= $money($pricing['gross_cents']) ?></dd></div>
                    <?php endif; ?>
                    <?php if ($pricing['discount_cents'] > 0): ?>
                        <div><dt>Discount<?= $booking['discount_type'] === 'percent' ? ' (' . h(rtrim(rtrim(number_format((float) $booking['discount_value'], 2, '.', ''), '0'), '.')) . '%)' : '' ?></dt><dd><?= $money(-$pricing['discount_cents']) ?></dd></div>
                    <?php endif; ?>
                    <?php foreach ($pricing['rate_snapshot']['items'] ?? [] as $item): ?>
                        <?php $refundable = !empty($item['refundable']); ?>
                        <div>
                            <dt>
                                <?= h($item['label']) ?>
                                <?php if ($refundable): ?>
                                    <small>Refundable after post-event inspection</small>
                                <?php elseif (isset($item['quantity'], $item['unit_cents'])): ?>
                                    <?php $unit = match ($item['key']) { 'cleaning' => 'guest', 'electricity' => 'unit', default => 'item' }; ?>
                                    <small>Quantity <?= h((string) $item['quantity']) ?> &middot; Rate <?= $money((int) $item['unit_cents']) ?> per <?= h($unit) ?></small>
                                <?php endif; ?>
                            </dt>
                            <dd><?= $money((int) $item['amount_cents']) ?></dd>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($hasPrice): ?>
                        <div class="client-amount-emphasis"><dt>Booking total</dt><dd><?= $money($pricing['net_cents']) ?></dd></div>
                    <?php endif; ?>
                    <?php foreach ($bookingCharges as $charge): ?>
                        <div>
                            <dt>
                                <?= $charge['consumed_unit_price'] !== null ? 'Consumed item' : 'Post-event charge' ?> &middot; <?= h($charge['penalty_title']) ?>
                                <?php if ($charge['consumed_quantity'] !== null): ?>
                                    <small>Quantity <?= (int) $charge['consumed_quantity'] ?> &middot; <?= $money(pricing_money_cents($charge['consumed_unit_price'])) ?> per item</small>
                                <?php endif; ?>
                            </dt>
                            <dd><?= $money(pricing_money_cents($charge['amount'])) ?></dd>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($bookingCharges): ?>
                        <div class="client-amount-emphasis"><dt><?= h($totalLabel) ?></dt><dd><?= $money($invoiceCents) ?></dd></div>
                    <?php endif; ?>
                </dl>
            <?php else: ?>
                <p class="client-empty"><?= $isCancelled ? 'No pricing is available for this booking.' : 'Your itemised quote will appear here once it is ready.' ?></p>
            <?php endif; ?>
        </div>
        <div class="client-finance-panel<?= $bookingPayments ? '' : ' client-finance-panel--empty' ?>">
            <h5>Payment history</h5>
            <?php if ($bookingPayments): ?>
                <dl class="client-booking-amounts client-payment-totals">
                    <div><dt>Verified payments</dt><dd><?= $money($booking['verified_receipts_cents']) ?></dd></div>
                    <div><dt>Verified refunds</dt><dd><?= $money(-$booking['verified_refunds_cents']) ?></dd></div>
                </dl>
                <ul class="client-transactions" role="list">
                    <?php foreach ($bookingPayments as $payment): ?>
                        <?php
                        $isRefund = $payment['entry_type'] === 'refund';
                        $verification = $payment['verification_status'];
                        $reference = trim((string) $payment['transaction_id']);
                        $paymentFee = (int) $payment['convenience_fee_paise'];
                        $paymentAmount = pricing_money_cents($payment['amount']);
                        ?>
                        <li>
                            <div>
                                <strong><?= $isRefund ? 'Refund' : 'Payment' ?> &middot; <?= h($paymentModes[$payment['payment_mode']] ?? status_label($payment['payment_mode'])) ?></strong>
                                <time datetime="<?= h($payment['paid_on']) ?>"><?= h(date('d M Y', strtotime($payment['paid_on']))) ?></time>
                                <?php if (preg_match('/.{1,6}$/us', $reference, $referenceEnding)): ?>
                                    <span class="client-transaction-reference">Reference ending in <?= h($referenceEnding[0]) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="client-transaction-amount">
                                <strong><?= $money(($isRefund ? -1 : 1) * ($paymentAmount + $paymentFee)) ?></strong>
                                <?php if ($paymentFee > 0): ?><small>Includes <?= $money($paymentFee) ?> convenience fee</small><?php endif; ?>
                                <span class="client-status" data-status="<?= h($verification) ?>"><?= h($verificationStatuses[$verification] ?? status_label($verification)) ?></span>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="client-finance-note">Only verified payments and refunds affect the balance.</p>
            <?php else: ?>
                <p class="client-empty">No payments or refunds have been recorded for this booking.</p>
            <?php endif; ?>
        </div>
    </div>
</section>
