<?php

function booking_balance_due_days($value): int
{
    if (!is_numeric($value)) return 15;
    $days = (float) $value;
    return $days >= 0 && $days <= 365 && floor($days) === $days ? (int) $days : 15;
}

function booking_convenience_fee_basis_points(): int
{
    static $basisPoints = null;
    return $basisPoints ??= (int) round(min(100, max(0, rate_setting_value('convenience_fee_percent'))) * 100);
}

function booking_convenience_fee_paise(int $amount, int $balance, int $basisPoints): int
{
    return $amount > 0 && $amount === $balance ? intdiv($amount * $basisPoints + 5000, 10000) : 0;
}

function booking_payment_schedule(array $booking, array $price, int $balance, int $paid, ?DateTimeImmutable $today = null): array
{
    static $defaults = null;
    $snapshot = $price['rate_snapshot'];
    if ($defaults === null && (!isset($snapshot['balance_due_days']) || !$snapshot)) {
        $rates = rate_card_settings();
        $defaults = [
            'advance_percent' => min(100, max(0, (float) ($rates['advance_percent']['setting_value'] ?? 50))),
            'balance_due_days' => booking_balance_due_days($rates['balance_due_days']['setting_value'] ?? 15),
        ];
    }

    $days = $snapshot['balance_due_days'] ?? $defaults['balance_due_days'];
    $timezone = new DateTimeZone('Asia/Kolkata');
    $event = new DateTimeImmutable($booking['event_date'], $timezone);
    $today ??= new DateTimeImmutable('today', $timezone);
    $dueDate = $event->modify('-' . $days . ' days');
    $advance = $snapshot ? $price['suggested_advance_cents']
        : intdiv($price['net_cents'] * (int) round($defaults['advance_percent'] * 100) + 5000, 10000);

    $advanceDue = min($balance, max(0, $advance - max(0, $paid)));
    $chargeAdvance = $advanceDue >= 100 && $advanceDue < $balance && $today < $dueDate;
    return [
        'days_before' => $days,
        'due_date' => $dueDate,
        'first_payment' => $advance,
        'first_payment_due' => $advanceDue,
        'checkout_amount' => $chargeAdvance ? $advanceDue : $balance,
    ];
}

function client_payment_path(int $bookingId): string
{
    return 'client-dashboard.php' . ($bookingId > 0 ? '?payment=' . $bookingId . '#payment-' . $bookingId : '');
}

function booking_payment_link(int $bookingId): string
{
    return app_public_url(client_payment_path($bookingId));
}

function booking_balance_reminders(DateTimeImmutable $today): array
{
    $stmt = db()->prepare("SELECT b.id, b.booking_reference, b.client_name, b.phone, b.whatsapp_number, b.email,
        b.event_date, b.event_type, b.proposal_amount, b.discount_type, b.discount_value, b.rate_card_snapshot,
        pkg.price AS package_price, COALESCE(p.paid, 0) AS paid, COALESCE(charges.total, 0) AS charges
        FROM event_bookings b LEFT JOIN event_packages pkg ON pkg.id=b.package_id
        LEFT JOIN (SELECT booking_id, SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END) AS paid
            FROM payments WHERE verification_status='verified' GROUP BY booking_id) p ON p.booking_id=b.id
        LEFT JOIN (SELECT booking_id, SUM(amount) AS total FROM event_penalties GROUP BY booking_id) charges ON charges.booking_id=b.id
        WHERE b.booking_status='confirmed' AND b.event_date BETWEEN ? AND ? ORDER BY b.event_date, b.id");
    $stmt->execute([$today->format('Y-m-d'), $today->modify('+365 days')->format('Y-m-d')]);
    $reminders = [];
    foreach ($stmt->fetchAll() as $booking) {
        $price = booking_price_summary($booking);
        $paid = booking_paid_cents($booking['paid']);
        $charges = pricing_money_cents($booking['charges'], 'charges', 15);
        $balance = booking_balance_cents($price['net_cents'], $charges, $paid);
        if (!$price['has_total'] || $balance < 100) continue;
        $schedule = booking_payment_schedule($booking, $price, $balance, $paid, $today);
        if ($schedule['due_date'] > $today) continue;
        $booking['balance'] = $balance;
        $booking['due_date'] = $schedule['due_date'];
        $booking['first_payment_due'] = $schedule['first_payment_due'];
        $reminders[] = $booking;
    }
    return $reminders;
}

function booking_payment_message_rows(array $booking, int $balance, DateTimeImmutable $dueDate): array
{
    return [
        'Booking reference' => $booking['booking_reference'] ?: '#' . $booking['id'],
        'Event date' => (new DateTimeImmutable($booking['event_date']))->format('d M Y'),
        'Amount due' => 'Rs ' . number_format($balance / 100, 2),
        'Balance due date' => $dueDate->format('d M Y'),
        'Payment link' => booking_payment_link((int) $booking['id']),
    ];
}

function queue_booking_balance_reminders(): int
{
    $settings = mail_settings();
    if (empty($settings['enabled']) || empty($settings['customer_emails'])) return 0;
    ensure_payment_verification_schema();
    ensure_booking_enquiry_schema();
    ensure_event_inspection_schema();
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
    $queued = 0;
    foreach (booking_balance_reminders($today) as $booking) {
        $key = 'booking-balance:' . $booking['id'] . ':' . $booking['event_date'];
        $queued += (int) queue_mail($key, 'booking_balance_due', (string) $booking['email'], 'customer',
            'Anantha Event Lawns payment reminder',
            'Your remaining booking payment is due. Sign in using the link to view the current balance and pay.',
            booking_payment_message_rows($booking, $booking['balance'], $booking['due_date']), (int) $booking['id']);
    }
    return $queued;
}
