<?php
function ensure_booking_review_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $ready = true;
    if (!db()->query("SHOW COLUMNS FROM event_bookings LIKE 'review_request_status'")->fetch()) {
        try {
            db()->exec("ALTER TABLE event_bookings ADD review_request_status ENUM('not_due','awaiting_request','requested','review_received') DEFAULT NULL");
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
        }
    }
    db()->exec("CREATE TABLE IF NOT EXISTS booking_review_workflows (
        booking_id INT NOT NULL PRIMARY KEY,
        review_token CHAR(64) NOT NULL UNIQUE,
        review_id INT DEFAULT NULL,
        requested_at DATETIME DEFAULT NULL,
        submitted_at DATETIME DEFAULT NULL,
        reward_type ENUM('amount','referral') DEFAULT NULL,
        reward_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        reward_code VARCHAR(80) DEFAULT NULL,
        reward_sent_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_booking_review_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE,
        KEY idx_booking_review_submitted (submitted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $columns = db()->query('SHOW COLUMNS FROM reviews')->fetchAll();
    if (!in_array('booking_id', array_column($columns, 'Field'), true)) {
        db()->exec('ALTER TABLE reviews ADD booking_id INT DEFAULT NULL AFTER id');
        db()->exec('ALTER TABLE reviews ADD INDEX idx_reviews_booking (booking_id)');
    }
}

function booking_review_workflow(int $bookingId): ?array
{
    ensure_booking_review_schema();
    $stmt = db()->prepare('SELECT * FROM booking_review_workflows WHERE booking_id=?');
    $stmt->execute([$bookingId]);
    return $stmt->fetch() ?: null;
}

function booking_review_statuses(): array
{
    return ['pending' => 'Pending', 'published' => 'Published', 'hidden' => 'Hidden'];
}

function booking_review_request_statuses(): array
{
    return ['not_due' => 'Not due', 'awaiting_request' => 'Awaiting request', 'requested' => 'Requested', 'review_received' => 'Review received'];
}

function booking_review_request_status_sql(): string
{
    return "CASE WHEN EXISTS (SELECT 1 FROM booking_review_workflows w WHERE w.booking_id=b.id AND w.submitted_at IS NOT NULL) THEN 'review_received'
        WHEN b.review_request_status IS NOT NULL THEN b.review_request_status
        WHEN EXISTS (SELECT 1 FROM booking_review_workflows w WHERE w.booking_id=b.id AND w.requested_at IS NOT NULL) THEN 'requested'
        WHEN b.booking_status='event_over' THEN 'awaiting_request' ELSE 'not_due' END";
}

function booking_review_follow_up_filter_sql(): string
{
    return "(NOT EXISTS (SELECT 1 FROM reviews r WHERE r.booking_id=b.id) AND "
        . booking_review_request_status_sql() . " IN ('awaiting_request','requested'))";
}

function booking_pending_reviews_filter_sql(): string
{
    return "(EXISTS (SELECT 1 FROM reviews r WHERE r.booking_id=b.id AND r.status='pending') OR "
        . booking_review_follow_up_filter_sql() . ')';
}

function booking_pending_reviews_count(): int
{
    return (int) db()->query("SELECT (SELECT COUNT(*) FROM reviews WHERE status='pending') +
        (SELECT COUNT(*) FROM event_bookings b WHERE " . booking_review_follow_up_filter_sql() . ')')->fetchColumn();
}

function save_booking_review_request_status(int $bookingId, array $input): void
{
    if (!array_key_exists('review_request_override', $input)) return;
    $status = $input['review_request_override'];
    $previous = $input['previous_review_request_override'] ?? null;
    $statuses = ['' => 'Automatic'] + booking_review_request_statuses();
    if (!is_string($status) || !is_string($previous) || !isset($statuses[$status], $statuses[$previous])) {
        throw new RuntimeException('Please select a valid review status.');
    }
    if ($status === $previous) return;

    $stmt = db()->prepare("UPDATE event_bookings SET review_request_status=NULLIF(?, '') WHERE id=?
        AND review_request_status <=> NULLIF(?, '')
        AND NOT EXISTS (SELECT 1 FROM reviews WHERE booking_id=?)
        AND NOT EXISTS (SELECT 1 FROM booking_review_workflows WHERE booking_id=? AND submitted_at IS NOT NULL)");
    $stmt->execute([$status, $bookingId, $previous, $bookingId, $bookingId]);
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException('The review status changed. Refresh the booking and try again.');
    }
}

function booking_review_for_moderation(int $bookingId): ?array
{
    $stmt = db()->prepare("SELECT id, status FROM reviews WHERE booking_id = ? ORDER BY (status = 'pending') DESC, id DESC LIMIT 1");
    $stmt->execute([$bookingId]);
    return $stmt->fetch() ?: null;
}

function save_booking_review_status(int $bookingId, array $input): void
{
    if (!array_key_exists('review_status', $input)) return;

    $status = $input['review_status'];
    $previous = $input['previous_review_status'] ?? null;
    $reviewId = filter_var($input['booking_review_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $statuses = booking_review_statuses();
    if ($bookingId <= 0 || !$reviewId || !is_string($status) || !is_string($previous) ||
        !isset($statuses[$status], $statuses[$previous])) {
        throw new RuntimeException('Please select a valid review status.');
    }
    if ($status === $previous) return;

    $stmt = db()->prepare('UPDATE reviews SET status = ? WHERE id = ? AND booking_id = ? AND status = ?');
    $stmt->execute([$status, $reviewId, $bookingId, $previous]);
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException('The review changed or is no longer linked to this booking. Check its current status before saving.');
    }
}

function booking_review_absolute_url(string $path): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-z0-9.-]+(?::\d{1,5})?$/i', $host)) $host = 'localhost';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host . app_url($path);
}

function request_booking_review(int $bookingId): string
{
    ensure_booking_review_schema();
    ensure_mail_schema();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT client_name,email,event_date,booking_status,booking_reference FROM event_bookings WHERE id=? FOR UPDATE');
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch();
        if (!$booking) throw new RuntimeException('Booking was not found.');
        if ($booking['booking_status'] !== 'event_over') throw new RuntimeException('Save the booking as Completed before sending a review request.');
        if (!filter_var((string) $booking['email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Save a valid customer email before sending a review request.');

        $stmt = $pdo->prepare('SELECT review_token,submitted_at FROM booking_review_workflows WHERE booking_id=? FOR UPDATE');
        $stmt->execute([$bookingId]);
        $workflow = $stmt->fetch();
        if (!empty($workflow['submitted_at']) || booking_review_for_moderation($bookingId)) {
            throw new RuntimeException('This booking already has a review.');
        }
        $token = $workflow['review_token'] ?? bin2hex(random_bytes(32));
        $url = booking_review_absolute_url('customer-review.php?token=' . rawurlencode($token));
        $queued = queue_mail('booking-review-request:' . $bookingId . ':' . bin2hex(random_bytes(6)), 'booking_review_request', (string) $booking['email'], 'customer', 'How was your celebration at Anantha?', 'Thank you for celebrating with us. Please share a review of your event using the secure link below.', [
            'Customer' => $booking['client_name'],
            'Booking reference' => $booking['booking_reference'] ?: ('#' . $bookingId),
            'Event date' => date('d M Y', strtotime($booking['event_date'])),
            'Review link' => $url,
        ], $bookingId);
        if (!$queued) throw new RuntimeException('The review email could not be queued. Check email settings and try again.');
        $pdo->prepare('INSERT INTO booking_review_workflows(booking_id,review_token,requested_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE requested_at=NOW()')->execute([$bookingId, $token]);
        $pdo->prepare('UPDATE event_bookings SET review_request_status=NULL WHERE id=? AND review_request_status IS NOT NULL')->execute([$bookingId]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    mail_schedule_dispatch();
    return $url;
}
