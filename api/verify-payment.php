<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/razorpay.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['ok' => false, 'error' => 'POST is required.'], 405);
}
$input = razorpay_request_data();
$clientPhone = razorpay_authorize_request($input);

$paymentId = is_string($input['razorpay_payment_id'] ?? null) ? trim($input['razorpay_payment_id']) : '';
$orderId = is_string($input['razorpay_order_id'] ?? null) ? trim($input['razorpay_order_id']) : '';
$signature = is_string($input['razorpay_signature'] ?? null) ? trim($input['razorpay_signature']) : '';
if ($paymentId === '' || $orderId === '' || $signature === '') {
    json_response(['ok' => false, 'error' => 'Payment ID, order ID and signature are required.'], 400);
}
if (!preg_match('/^pay_[A-Za-z0-9]+$/D', $paymentId) || !preg_match('/^order_[A-Za-z0-9]+$/D', $orderId) || !preg_match('/^[a-fA-F0-9]{64}$/D', $signature)) {
    json_response(['ok' => false, 'error' => 'The supplied Razorpay payment details are invalid.'], 400);
}
if (!razorpay_configured()) {
    razorpay_unavailable($clientPhone, true);
}
api_require_db();

$pdo = null;
try {
    ensure_razorpay_order_schema();
    $sql = 'SELECT o.order_id, o.booking_id, o.amount_paise, o.convenience_fee_paise FROM client_razorpay_orders o
        JOIN event_bookings b ON b.id=o.booking_id WHERE o.order_id=?';
    $params = [$orderId];
    if ($clientPhone !== null) {
        $sql .= ' AND ' . booking_contact_digits_sql('b.phone') . ' IN (?, ?, ?)';
        $params = array_merge($params, client_booking_phone_values($clientPhone));
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $savedOrder = $stmt->fetch();
    if (!$savedOrder && $clientPhone !== null) {
        json_response(['ok' => false, 'error' => 'Booking payment order not found.'], 404);
    }

    $api = razorpay_client();
    // Older admin orders were created before local order tracking.
    $order = $savedOrder ? null : $api->order->fetch($orderId)->toArray();
    $serverOrderId = $savedOrder['order_id'] ?? $order['id'] ?? '';
    if ($serverOrderId !== $orderId) {
        json_response(['ok' => false, 'error' => 'The Razorpay order does not match this checkout.'], 400);
    }
    $expectedSignature = hash_hmac('sha256', $serverOrderId . '|' . $paymentId, RAZORPAY_KEY_SECRET);
    if (!hash_equals($expectedSignature, strtolower($signature))) {
        json_response(['ok' => false, 'error' => 'Payment signature verification failed.'], 400);
    }

    $order ??= $api->order->fetch($serverOrderId)->toArray();
    $bookingId = (int) ($order['notes']['booking_id'] ?? 0);
    $orderAmount = (int) ($order['amount'] ?? 0);
    if ($bookingId < 1 || ($order['id'] ?? '') !== $orderId || ($order['currency'] ?? '') !== 'INR' || $orderAmount < 100) {
        json_response(['ok' => false, 'error' => 'The payment order is not linked to a valid booking.'], 400);
    }
    $payment = $api->payment->fetch($paymentId)->toArray();
    if (($payment['id'] ?? '') !== $paymentId || ($payment['order_id'] ?? '') !== $orderId
        || ($payment['currency'] ?? '') !== 'INR' || (int) ($payment['amount'] ?? 0) !== $orderAmount) {
        json_response(['ok' => false, 'error' => 'The payment does not match this Razorpay order.'], 400);
    }
    if (($payment['status'] ?? '') !== 'captured') {
        json_response(['ok' => false, 'payment_pending' => true, 'error' => 'Razorpay is still confirming this payment. Use Check payment before trying again.'], 409);
    }

    $trackedOrder = ($order['notes']['tracked'] ?? '') === '1' || ($order['notes']['checkout'] ?? '') === 'client';
    if (($trackedOrder || $savedOrder) && (!$savedOrder
        || (int) $savedOrder['booking_id'] !== $bookingId || (int) $savedOrder['amount_paise'] !== $orderAmount)) {
        json_response(['ok' => false, 'error' => 'The payment does not match this booking order.'], 400);
    }
    ensure_payment_verification_schema();
    ensure_package_schema();
    ensure_event_inspection_schema();
    ensure_referral_schema();
    ensure_customer_wallet_schema();
    $pdo = db();
    $pdo->beginTransaction();
    $sql = 'SELECT id FROM event_bookings WHERE id=?';
    $params = [$bookingId];
    if ($clientPhone !== null) {
        $sql .= ' AND ' . booking_contact_digits_sql('phone') . ' IN (?, ?, ?)';
        $params = array_merge($params, client_booking_phone_values($clientPhone));
    }
    $bookingStmt = $pdo->prepare($sql . ' FOR UPDATE');
    $bookingStmt->execute($params);
    if (!$bookingStmt->fetchColumn()) {
        $pdo->rollBack();
        json_response(['ok' => false, 'error' => 'Booking not found.'], 404);
    }
    $recordId = razorpay_record_payment($pdo, $bookingId, $orderId, $paymentId, $orderAmount, (bool) $savedOrder,
        (int) ($savedOrder['convenience_fee_paise'] ?? 0));
    $pdo->commit();
    razorpay_send_receipt($bookingId, $recordId);
    json_response(['ok' => true, 'message' => 'Payment verified and recorded.', 'booking_id' => $bookingId]);
} catch (DomainException $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if (razorpay_authentication_failed($e)) {
        error_log('Razorpay payment verification failed: gateway authentication rejected.');
        razorpay_unavailable($clientPhone, true, 401);
    }
    error_log('Razorpay payment verification failed: ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'Could not confirm this payment with Razorpay. Please check the payment history before retrying.'], 500);
}
