<?php
declare(strict_types=1);

function razorpay_client(): \Razorpay\Api\Api
{
    if (!razorpay_configured()) {
        throw new RuntimeException('Razorpay is not configured on this server.');
    }
    require_once __DIR__ . '/../vendor/autoload.php';
    return new \Razorpay\Api\Api(RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET);
}

function razorpay_authentication_failed(Throwable $error): bool
{
    if (!($error instanceof \Razorpay\Api\Errors\Error)) return false;
    $status = $error->getHttpStatusCode();
    return $status === 401 || ($status === 400
        && preg_match('/authentication failed|invalid (?:api key|credentials)|api (?:key|credentials).*(?:invalid|expired)/i', $error->getMessage()) === 1);
}

function razorpay_order_amount_exceeds_limit(Throwable $error): bool
{
    return $error instanceof \Razorpay\Api\Errors\Error
        && $error->getHttpStatusCode() === 400
        && preg_match('/amount exceeds (?:the )?maximum amount allowed/i', $error->getMessage()) === 1;
}

function razorpay_unavailable(?string $clientPhone, bool $verification = false, int $status = 503): never
{
    $error = $clientPhone === null
        ? 'Razorpay could not authenticate this server. Check that its Key ID and Key Secret are active and from the same mode.'
        : ($verification
            ? 'Payment verification is temporarily unavailable. Check again later or contact booking support.'
            : 'Online payment is temporarily unavailable. Contact booking support for help.');
    json_response(['ok' => false, 'code' => 'razorpay_unavailable', 'error' => $error], $status);
}

function razorpay_request_data(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    return is_array($data) ? $data : $_POST;
}

function razorpay_require_csrf(array $data): void
{
    $provided = (string) ($data['csrf_token'] ?? '');
    $expected = function_exists('referral_csrf_token') ? referral_csrf_token() : '';
    if ($provided === '' || $expected === '' || !hash_equals($expected, $provided)) {
        json_response(['ok' => false, 'error' => 'Your session expired. Refresh this page and try again.'], 403);
    }
}

function razorpay_authorize_request(array $data): ?string
{
    header('Cache-Control: no-store, private');
    if (($data['checkout'] ?? '') !== 'client') {
        api_require_admin('bookings', 'add');
        razorpay_require_csrf($data);
        return null;
    }
    require_once __DIR__ . '/client_auth.php';
    $phone = client_current_phone();
    if ($phone === '') {
        json_response(['ok' => false, 'error' => 'Please sign in to the client portal again.'], 401);
    }
    $token = $data['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(client_csrf_token(), $token)) {
        json_response(['ok' => false, 'error' => 'Your session changed. Refresh this page and try again.'], 403);
    }
    return $phone;
}

function ensure_razorpay_order_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS client_razorpay_orders (
        order_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        booking_id INT NOT NULL,
        amount_paise BIGINT UNSIGNED NOT NULL,
        convenience_fee_paise BIGINT UNSIGNED NOT NULL DEFAULT 0,
        recorded_at DATETIME DEFAULT NULL,
        KEY idx_client_razorpay_booking (booking_id, recorded_at),
        FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    if (!db()->query("SHOW COLUMNS FROM client_razorpay_orders LIKE 'convenience_fee_paise'")->fetch()) {
        try {
            db()->exec('ALTER TABLE client_razorpay_orders ADD convenience_fee_paise BIGINT UNSIGNED NOT NULL DEFAULT 0');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
        }
    }
}

function razorpay_booking(PDO $pdo, int $bookingId, ?string $phone): array|false
{
    $sql = 'SELECT b.id, b.booking_reference, b.client_name, b.phone, b.email, b.booking_status, b.event_date,
        b.proposal_amount, b.discount_type, b.discount_value, b.rate_card_snapshot, b.package_id
        FROM event_bookings b WHERE b.id=?';
    $params = [$bookingId];
    if ($phone !== null) {
        $sql .= ' AND ' . booking_contact_digits_sql('b.phone') . ' IN (?, ?, ?)';
        $params = array_merge($params, client_booking_phone_values($phone));
    }
    $stmt = $pdo->prepare($sql . ' FOR UPDATE');
    $stmt->execute($params);
    $booking = $stmt->fetch();
    if ($booking) {
        $booking['package_price'] = $booking['proposal_amount'] === null ? booking_package_price((int) $booking['package_id']) : null;
    }
    return $booking;
}

function razorpay_booking_balance(PDO $pdo, array $booking): array
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END),0)
        FROM payments WHERE booking_id=? AND verification_status='verified'");
    $stmt->execute([$booking['id']]);
    $paid = booking_paid_cents($stmt->fetchColumn());
    $penalties = booking_penalty_cents((int) $booking['id']);
    $pricing = booking_price_summary($booking);
    return [booking_balance_cents($pricing['net_cents'], $penalties, $paid), $penalties, $paid];
}

function razorpay_record_payment(PDO $pdo, int $bookingId, string $orderId, string $paymentId, int $amount, bool $trackedOrder, int $fee = 0): int
{
    $bookingAmount = $amount - $fee;
    if ($fee < 0 || $bookingAmount < 100) {
        throw new DomainException('The saved Razorpay convenience fee does not match the payment amount.');
    }
    $stmt = $pdo->prepare("SELECT id, booking_id, amount, convenience_fee_paise, verification_status, payment_mode FROM payments
        WHERE transaction_id=BINARY ? AND entry_type='payment' LIMIT 1");
    $stmt->execute([$paymentId]);
    $existing = $stmt->fetch();
    if ($existing && (int) $existing['booking_id'] !== $bookingId) {
        throw new DomainException('This Razorpay payment is already linked to another booking.');
    }
    if ($existing) {
        $recordId = (int) $existing['id'];
        if (pricing_money_cents($existing['amount']) !== $bookingAmount || (int) $existing['convenience_fee_paise'] !== $fee) {
            throw new DomainException('This Razorpay payment has a different amount in Payment history. Review the existing entry.');
        }
        if ($existing['verification_status'] !== 'verified' || $existing['payment_mode'] !== 'razorpay') {
            $pdo->prepare("UPDATE payments SET payment_mode='razorpay', verification_status='verified', verified_at=NOW() WHERE id=?")
                ->execute([$recordId]);
        }
    } else {
        $pdo->prepare('INSERT INTO payments (booking_id, amount, convenience_fee_paise, payment_mode, transaction_id, paid_on, note, verification_status, verified_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$bookingId, number_format($bookingAmount / 100, 2, '.', ''), $fee, 'razorpay', $paymentId, date('Y-m-d'), 'Razorpay order ' . $orderId, 'verified', date('Y-m-d H:i:s')]);
        $recordId = (int) $pdo->lastInsertId();
    }
    if ($trackedOrder) {
        $pdo->prepare('UPDATE client_razorpay_orders SET recorded_at=COALESCE(recorded_at,NOW()) WHERE order_id=? AND booking_id=?')
            ->execute([$orderId, $bookingId]);
    }
    sync_booking_payment($bookingId);
    return $recordId;
}

function razorpay_send_receipt(int $bookingId, int $recordId): void
{
    try {
        notify_razorpay_payment($bookingId, $recordId);
    } catch (Throwable $e) {
        error_log('Anantha mail: Razorpay receipt could not be queued.');
    }
}
