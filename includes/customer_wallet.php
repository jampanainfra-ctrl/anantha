<?php
function ensure_customer_wallet_schema(): void
{
    static $ready = false;
    if ($ready) return;
    db()->exec("CREATE TABLE IF NOT EXISTS customer_wallet_entries (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_phone CHAR(10) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        reward_type ENUM('referral','review','gift','adjustment') NOT NULL,
        note VARCHAR(255) DEFAULT NULL,
        booking_id INT DEFAULT NULL,
        event_key VARCHAR(120) DEFAULT NULL,
        created_by VARCHAR(100) NOT NULL DEFAULT 'system',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_wallet_event_key (event_key),
        KEY idx_wallet_customer (customer_phone, id),
        KEY idx_wallet_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function wallet_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    return substr((string) $digits, -10);
}

function wallet_customer_balance(string $phone): float
{
    ensure_customer_wallet_schema();
    wallet_reconcile_completed_referrals($phone);
    $stmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM customer_wallet_entries WHERE customer_phone=?');
    $stmt->execute([wallet_phone($phone)]);
    return (float) $stmt->fetchColumn();
}

function wallet_customer_entries(string $phone, int $limit = 50): array
{
    ensure_customer_wallet_schema();
    $stmt = db()->prepare('SELECT amount,reward_type,note,created_at FROM customer_wallet_entries WHERE customer_phone=? ORDER BY id DESC LIMIT ?');
    $stmt->bindValue(1, wallet_phone($phone));
    $stmt->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function wallet_credit(string $phone, float $amount, string $type, string $note = '', ?int $bookingId = null, ?string $eventKey = null): void
{
    ensure_customer_wallet_schema();
    $phone = wallet_phone($phone);
    if (!preg_match('/^\d{10}$/D', $phone)) throw new RuntimeException('A valid customer mobile number is required for wallet credit.');
    if (!in_array($type, ['referral','review','gift','adjustment'], true)) throw new RuntimeException('Select a valid wallet reward type.');
    if (!is_finite($amount) || $amount <= 0 || $amount > 9999999999.99) throw new RuntimeException('Wallet credit must be a positive amount.');
    $stmt = db()->prepare('INSERT IGNORE INTO customer_wallet_entries(customer_phone,amount,reward_type,note,booking_id,event_key,created_by) VALUES(?,?,?,?,?,?,?)');
    $stmt->execute([$phone, number_format($amount, 2, '.', ''), $type, trim($note) ?: null, $bookingId, $eventKey, function_exists('referral_actor') ? referral_actor() : 'admin']);
}

function wallet_award_completed_referral(int $bookingId): void
{
    ensure_customer_wallet_schema();
    referral_atomic(static function () use ($bookingId): void {
        $lock = db()->prepare("SELECT id FROM event_bookings WHERE id=? AND referral_eligible=1
            AND booking_status<>'cancelled' AND (booking_status='event_over' OR event_date<CURDATE()) FOR UPDATE");
        $lock->execute([$bookingId]);
        if (!$lock->fetchColumn()) return;

        $stmt = db()->prepare("SELECT b.*, pkg.price AS package_price, u.referrer_booking_id, owner.phone AS referrer_phone,
            (SELECT COALESCE(SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END),0)
                FROM payments WHERE booking_id=b.id AND verification_status='verified') AS verified_total
            FROM event_bookings b
            JOIN referral_uses u ON u.referred_booking_id=b.id AND u.status='applied'
            JOIN event_bookings owner ON owner.id=u.referrer_booking_id AND owner.booking_status<>'cancelled'
            LEFT JOIN event_packages pkg ON pkg.id=b.package_id WHERE b.id=?");
        $stmt->execute([$bookingId]);
        $row = $stmt->fetch();
        if (!$row) return;

        $paid = booking_paid_cents($row['verified_total']);
        if ($paid <= 0) return;
        $price = booking_price_summary($row);
        $penalties = booking_penalty_cents($bookingId);
        if ($price['net_cents'] + $penalties <= 0 || booking_balance_cents($price['net_cents'], $penalties, $paid) > 0) return;

        $reference = $row['booking_reference'] ?: '#' . $bookingId;
        $referrerBonus = (float) $row['referral_referrer_bonus'];
        $memberBonus = (float) $row['referral_referred_bonus'];
        if ($referrerBonus > 0 && preg_match('/^\d{10}$/D', wallet_phone((string) $row['referrer_phone']))) {
            wallet_credit($row['referrer_phone'], $referrerBonus, 'referral', 'Referral reward for ' . $reference, (int) $row['referrer_booking_id'], 'referral-referrer-' . $bookingId);
        }
        if ($memberBonus > 0 && preg_match('/^\d{10}$/D', wallet_phone((string) $row['phone']))) {
            wallet_credit($row['phone'], $memberBonus, 'referral', 'New member referral reward for ' . $reference, $bookingId, 'referral-member-' . $bookingId);
        }
    });
}

function wallet_reconcile_completed_referrals(string $phone): void
{
    $phone = wallet_phone($phone);
    if ($phone === '') return;
    $referredPhone = booking_contact_digits_sql('b.phone');
    $referrerPhone = booking_contact_digits_sql('owner.phone');
    $stmt = db()->prepare("SELECT b.id FROM referral_uses u
        JOIN event_bookings b ON b.id=u.referred_booking_id
        JOIN event_bookings owner ON owner.id=u.referrer_booking_id AND owner.booking_status<>'cancelled'
        WHERE u.status='applied' AND b.referral_eligible=1 AND b.booking_status<>'cancelled'
        AND (b.booking_status='event_over' OR b.event_date<CURDATE())
        AND EXISTS (SELECT 1 FROM payments p WHERE p.booking_id=b.id AND p.verification_status='verified')
        AND (
            (RIGHT($referredPhone,10)=? AND b.referral_referred_bonus>0
                AND NOT EXISTS (SELECT 1 FROM customer_wallet_entries w WHERE w.event_key=CONCAT('referral-member-',b.id)))
            OR
            (RIGHT($referrerPhone,10)=? AND b.referral_referrer_bonus>0
                AND NOT EXISTS (SELECT 1 FROM customer_wallet_entries w WHERE w.event_key=CONCAT('referral-referrer-',b.id)))
        ) ORDER BY b.id");
    $stmt->execute([$phone, $phone]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) wallet_award_completed_referral((int) $id);
}
