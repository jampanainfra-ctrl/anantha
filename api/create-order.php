<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/razorpay.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['ok' => false, 'error' => 'POST is required.'], 405);
}
$input = razorpay_request_data();
$clientPhone = razorpay_authorize_request($input);

$amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_INT);
$expectedDue = array_key_exists('expected_due', $input) ? filter_var($input['expected_due'], FILTER_VALIDATE_INT) : null;
$expectedFee = filter_var($input['expected_fee'] ?? 0, FILTER_VALIDATE_INT);
$bookingId = filter_var($input['booking_id'] ?? null, FILTER_VALIDATE_INT);
$checkOnly = ($input['check_only'] ?? false) === true;
if (!$checkOnly && ((!is_int($input['amount'] ?? null) && !is_string($input['amount'] ?? null))
    || $amount === false || $amount < 100 || $amount > 999999999999)) {
    json_response(['ok' => false, 'error' => 'Enter a Razorpay amount of at least Rs 1.00 and within the supported booking limit.'], 400);
}
if ($bookingId === false || $bookingId < 1) {
    json_response(['ok' => false, 'error' => 'A valid booking is required.'], 400);
}
api_require_db();
if (!razorpay_configured()) {
    razorpay_unavailable($clientPhone);
}

$pdo = db();
$step = 'prepare booking tables';
try {
    ensure_package_schema();
    ensure_payment_verification_schema();
    ensure_event_inspection_schema();
    ensure_referral_schema();
    ensure_customer_wallet_schema();
    ensure_razorpay_order_schema();
    ensure_rate_card_schema();
    $step = 'load booking balance';
    $pdo->beginTransaction();
    $booking = razorpay_booking($pdo, $bookingId, $clientPhone);
    if (!$booking) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_response(['ok' => false, 'error' => 'Booking not found.'], 404);
    }
    $api = razorpay_client();
    $order = null;
    [$due, $penalties, $paid] = razorpay_booking_balance($pdo, $booking);
    $step = 'check saved orders';
    $stmt = $pdo->prepare('SELECT order_id, amount_paise, convenience_fee_paise FROM client_razorpay_orders
        WHERE booking_id=? AND recorded_at IS NULL');
    $stmt->execute([$bookingId]);
    $paymentPending = false;
    $fee = $checkOnly ? 0 : booking_convenience_fee_paise($amount, $due, booking_convenience_fee_basis_points());
    $chargeAmount = $checkOnly ? 0 : $amount + $fee;
    foreach ($stmt->fetchAll() as $pending) {
        $previous = $api->order->fetch($pending['order_id']);
        if (($previous['id'] ?? '') !== $pending['order_id'] || ($previous['currency'] ?? '') !== 'INR'
            || (int) ($previous['amount'] ?? 0) !== (int) $pending['amount_paise']) {
            throw new DomainException('A Razorpay order could not be matched to the saved amount. Review Payment history before trying again.');
        }
        $previousStatus = $previous['status'] ?? '';
        if ($previousStatus !== 'created') {
            foreach ($previous->payments()->toArray()['items'] ?? [] as $payment) {
                if (($payment['status'] ?? '') === 'authorized') {
                    $paymentPending = true;
                }
                if (($payment['status'] ?? '') === 'captured' && ($payment['currency'] ?? '') === 'INR'
                    && ($payment['order_id'] ?? '') === $pending['order_id'] && (int) ($payment['amount'] ?? 0) === (int) $pending['amount_paise']) {
                    $recordId = razorpay_record_payment($pdo, $bookingId, $pending['order_id'], $payment['id'],
                        (int) $pending['amount_paise'], true, (int) $pending['convenience_fee_paise']);
                    $pdo->commit();
                    razorpay_send_receipt($bookingId, $recordId);
                    json_response(['ok' => true, 'payment_recorded' => true]);
                }
            }
        }
        if ($previousStatus === 'paid') {
            $paymentPending = true;
        } elseif (in_array($previousStatus, ['created', 'attempted'], true)
            && (int) $pending['amount_paise'] === $chargeAmount && (int) $pending['convenience_fee_paise'] === $fee) {
            $order = $previous;
        }
    }
    if ($paymentPending) {
        $pdo->rollBack();
        json_response(['ok' => false, 'payment_pending' => true, 'error' => 'A Razorpay payment is awaiting confirmation. Check payment before trying again.'], 409);
    }
    if ($checkOnly) {
        $pdo->rollBack();
        json_response(['ok' => true, 'payment_recorded' => false]);
    }
    $step = 'validate checkout amount';
    $canPay = booking_has_payable_balance($booking, $penalties, $due);
    $clientAmount = $clientPhone === null ? null
        : booking_payment_schedule($booking, booking_price_summary($booking), $due, $paid)['checkout_amount'];
    if (!$canPay || ($expectedDue !== null && $expectedDue !== $due)
        || $amount > $due || ($clientAmount !== null && $amount !== $clientAmount && $amount !== $due)) {
        $pdo->rollBack();
        $message = $booking['booking_status'] === 'cancelled' ? 'This booking is cancelled and cannot be paid online.'
            : (!$canPay
                ? 'This booking has no saved balance eligible for Razorpay.'
                : 'The current balance is Rs ' . number_format($due / 100, 2) . '. Refresh the booking and check the amount.');
        json_response(['ok' => false, 'error' => $message], 409);
    }
    if ($expectedFee !== $fee) {
        $pdo->rollBack();
        json_response(['ok' => false, 'error' => 'The convenience fee has changed. Refresh the booking to review the total.'], 409);
    }
    if ($order === null) {
        $step = 'create order at Razorpay';
        $order = $api->order->create([
            'amount' => $chargeAmount,
            'currency' => 'INR',
            'receipt' => 'AN-' . $bookingId . '-' . bin2hex(random_bytes(8)),
            'partial_payment' => false,
            'notes' => [
                'booking_id' => (string) $bookingId,
                'booking_reference' => (string) ($booking['booking_reference'] ?: $bookingId),
                'checkout' => $clientPhone === null ? 'admin' : 'client',
                'tracked' => '1',
            ],
        ]);
        if ((int) ($order['amount'] ?? 0) !== $chargeAmount || ($order['currency'] ?? '') !== 'INR') {
            throw new RuntimeException('Razorpay returned an unexpected order amount or currency.');
        }
        $step = 'save new order';
        $pdo->prepare('INSERT INTO client_razorpay_orders (order_id, booking_id, amount_paise, convenience_fee_paise) VALUES (?, ?, ?, ?)')
            ->execute([(string) $order['id'], $bookingId, $chargeAmount, $fee]);
    }
    $step = 'finalize checkout';
    if ($booking['proposal_amount'] === null && $booking['package_price'] !== null) {
        $pdo->prepare('UPDATE event_bookings SET proposal_amount=? WHERE id=? AND proposal_amount IS NULL')
            ->execute([$booking['package_price'], $bookingId]);
    }
    if ($pdo->inTransaction()) $pdo->commit();
    json_response([
        'ok' => true,
        'order_id' => (string) $order['id'],
        'amount' => (int) $order['amount'],
        'currency' => (string) $order['currency'],
        'key_id' => RAZORPAY_KEY_ID,
        'customer' => [
            'name' => (string) $booking['client_name'],
            'contact' => (string) ($booking['phone'] ?? ''),
            'email' => (string) ($booking['email'] ?? ''),
        ],
    ]);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $reference = bin2hex(random_bytes(6));
    if (razorpay_authentication_failed($e)) {
        error_log("Razorpay checkout [$reference], $step: gateway authentication rejected.");
        razorpay_unavailable($clientPhone, status: 401);
    }
    $detail = str_replace([RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, "\r", "\n"], ['[redacted]', '[redacted]', ' ', ' '], $e->getMessage());
    $code = $e instanceof \Razorpay\Api\Errors\Error ? $e->getHttpStatusCode() : $e->getCode();
    error_log("Razorpay checkout [$reference], $step: " . get_class($e) . " ($code) " . substr($detail, 0, 500));

    if ($step === 'create order at Razorpay' && razorpay_order_amount_exceeds_limit($e)) {
        $message = $clientPhone === null
            ? 'This amount exceeds the Razorpay transaction limit. Enter a smaller amount or use another payment method.'
            : 'This amount exceeds the Razorpay transaction limit. Contact booking support for payment options.';
        json_response(['ok' => false, 'code' => 'razorpay_amount_limit', 'error' => $message, 'reference' => $reference], 422);
    }
    $message = $checkOnly ? 'Could not check the Razorpay payment.' : 'Could not create a Razorpay order.';
    json_response(['ok' => false, 'error' => "$message Contact booking support if the problem continues. Reference $reference.", 'reference' => $reference], 500);
}
