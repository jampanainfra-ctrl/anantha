<?php
declare(strict_types=1);
require_once __DIR__ . '/routes.php';
require_once __DIR__ . '/validation.php';
date_default_timezone_set('Asia/Kolkata');

// Load local development settings without overriding values provided by the host.
$localEnvPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
if (is_file($localEnvPath) && is_readable($localEnvPath)) {
    foreach (file($localEnvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $envLine) {
        $envLine = trim($envLine);
        if ($envLine === '' || str_starts_with($envLine, '#') || !str_contains($envLine, '=')) continue;
        [$envName, $envValue] = explode('=', $envLine, 2);
        $envName = trim($envName);
        $envValue = trim($envValue);
        if ($envName === '' || getenv($envName) !== false) continue;
        if (strlen($envValue) >= 2 && (($envValue[0] === '"' && str_ends_with($envValue, '"')) || ($envValue[0] === "'" && str_ends_with($envValue, "'")))) {
            $envValue = substr($envValue, 1, -1);
        }
        putenv($envName . '=' . $envValue);
        $_ENV[$envName] = $envValue;
    }
}

// Local XAMPP defaults; set these environment variables on hosted deployments.
define('DB_HOST', getenv('ANANTHA_DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('ANANTHA_DB_NAME') ?: 'anantha');
define('DB_USER', getenv('ANANTHA_DB_USER') ?: 'root');
define('DB_PASS', getenv('ANANTHA_DB_PASS') ?: '');
define('RAZORPAY_KEY_ID', trim((string) getenv('RAZORPAY_KEY_ID')));
define('RAZORPAY_KEY_SECRET', trim((string) getenv('RAZORPAY_KEY_SECRET')));
define('MSG91_AUTH_KEY', getenv('MSG91_AUTH_KEY') ?: '');
define('MSG91_OTP_TEMPLATE_ID', getenv('MSG91_OTP_TEMPLATE_ID') ?: '');
define('MSG91_COUNTRY_CODE', preg_replace('/\D+/', '', getenv('MSG91_COUNTRY_CODE') ?: '91'));

define('WHATSAPP_NUMBER', '917995011199');
define('CONTACT_EMAIL', 'ananthaeventlawns@gmail.com');
define('SITE_NAME', 'Anantha Event Lawns');
require_once __DIR__.'/google_reviews_settings.php';
$googleConnection=google_reviews_settings();
define('GOOGLE_REVIEW_URL', getenv('GOOGLE_REVIEW_URL') ?: $googleConnection['review_url']);
define('GOOGLE_PLACES_API_KEY', trim((string) getenv('GOOGLE_PLACES_API_KEY')) ?: $googleConnection['api_key']);
define('GOOGLE_PLACE_ID', trim((string) getenv('GOOGLE_PLACE_ID')) ?: $googleConnection['place_id']);
unset($googleConnection);
define('GOOGLE_PLACE_QUERY', 'Anantha Event Lawns, DRK Raju Township, Plot 61, Kommadi Rd, Gandhi Nagar, Madhurawada, Andhra Pradesh 530045, India');

// First login after importing database.sql:
// Email: admin@anantha.local
// Password: admin123

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+05:30'",
    ]);
    return $pdo;
}

function db_ready(): bool
{
    try {
        db()->query('SELECT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function razorpay_configured(): bool
{
    return RAZORPAY_KEY_ID !== '' && RAZORPAY_KEY_SECRET !== '' && is_file(__DIR__ . '/../vendor/autoload.php');
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function google_reviews_configured(): bool
{
    return trim((string) GOOGLE_PLACES_API_KEY) !== '';
}

function google_api_failure_message(array $payload, int $statusCode): string
{
    foreach (($payload['error']['details'] ?? []) as $detail) {
        if (is_array($detail) && ($detail['reason'] ?? '') === 'API_KEY_SERVICE_BLOCKED') {
            return 'The API key restrictions block Places API (New). In Google Cloud Console, open APIs & Services > Credentials, edit this key, and include Places API (New) under API restrictions. Save, wait a few minutes, then select Test connection.';
        }
        if (is_array($detail) && ($detail['reason'] ?? '') === 'SERVICE_DISABLED') {
            return 'Places API (New) is disabled in the Google Cloud project for this key. Enable Places API (New), confirm billing is linked, wait a few minutes, then select Test connection.';
        }
    }
    $message = trim((string) ($payload['error']['message'] ?? ''));
    if ($message !== '') {
        $key = (string) GOOGLE_PLACES_API_KEY;
        if ($key !== '') {
            $message = str_replace($key, '[private key]', $message);
        }
        return 'Google rejected the request (HTTP ' . $statusCode . '). ' . $message;
    }
    return 'Google rejected the request (HTTP ' . $statusCode . '). Check the API key, Places API access, billing and server IP restrictions.';
}

function google_maps_api_json(string $url, array $headers = []): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is not available.'];
    }

    $requestHeaders = array_merge(['Accept: application/json'], $headers);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_USERAGENT => SITE_NAME . '/1.0',
    ]);

    $body = curl_exec($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($body === false || $statusCode >= 400) {
        $errorPayload = $body !== false ? json_decode((string) $body, true) : [];
        return ['ok' => false, 'error' => $statusCode >= 400 ? google_api_failure_message(is_array($errorPayload) ? $errorPayload : [], $statusCode) : 'Google could not be reached securely. Check the server connection and CA certificates.'];
    }

    $payload = json_decode((string) $body, true);
    if (!is_array($payload)) {
        return ['ok' => false, 'error' => 'Google reviews response was not valid JSON.'];
    }

    return ['ok' => true, 'payload' => $payload];
}

function google_review_text(array $localizedText): string
{
    return trim((string) ($localizedText['text'] ?? ''));
}

function google_places_new_reviews(string $placeId): array
{
    $url = 'https://places.googleapis.com/v1/places/' . rawurlencode($placeId);
    $response = google_maps_api_json($url, [
        'X-Goog-Api-Key: ' . GOOGLE_PLACES_API_KEY,
        'X-Goog-FieldMask: rating,userRatingCount,reviews,googleMapsUri,googleMapsLinks.reviewsUri,googleMapsLinks.writeAReviewUri',
    ]);
    if (!$response['ok']) {
        return $response;
    }

    $payload = $response['payload'];
    if (isset($payload['error'])) {
        $message = $payload['error']['message'] ?? 'Google Places reviews unavailable.';
        return ['ok' => false, 'error' => (string) $message];
    }

    return google_places_reviews_payload($payload);
}

function google_places_reviews_payload(array $payload): array
{
    $reviews = [];
    foreach (($payload['reviews'] ?? []) as $review) {
        if (!is_array($review)) {
            continue;
        }
        $text = google_review_text((array) ($review['text'] ?? []));
        if ($text === '') {
            $text = google_review_text((array) ($review['originalText'] ?? []));
        }
        if ($text === '') {
            continue;
        }
        $reviews[] = [
            'client_name' => trim((string) ($review['authorAttribution']['displayName'] ?? 'Google user')) ?: 'Google user',
            'event_type' => 'Google Maps review',
            'rating' => max(1, min(5, (int) round((float) ($review['rating'] ?? 5)))),
            'review_text' => $text,
            'created_at' => isset($review['publishTime']) ? date('Y-m-d H:i:s', strtotime((string) $review['publishTime'])) : null,
            'source' => 'google',
            'url' => google_review_safe_url((string) ($review['googleMapsUri'] ?? '')),
            'author_url' => google_review_safe_url((string) ($review['authorAttribution']['uri'] ?? '')),
            'author_photo' => google_review_safe_url((string) ($review['authorAttribution']['photoUri'] ?? '')),
        ];
    }

    return [
        'ok' => true,
        'reviews' => $reviews,
        'rating' => (float) ($payload['rating'] ?? 0),
        'total' => (int) ($payload['userRatingCount'] ?? 0),
        'url' => google_review_safe_url((string) ($payload['googleMapsUri'] ?? '')),
        'reviews_url' => google_review_safe_url((string) ($payload['googleMapsLinks']['reviewsUri'] ?? '')),
        'write_review_url' => google_review_safe_url((string) ($payload['googleMapsLinks']['writeAReviewUri'] ?? '')),
    ];
}

function google_place_id(): string
{
    return trim((string) GOOGLE_PLACE_ID);
}

function google_write_review_url(array $reviewData): string
{
    $link = google_review_safe_url((string) ($reviewData['write_review_url'] ?? ''));
    if ($link !== '') return $link;
    $placeId = google_place_id();
    return $placeId !== '' ? 'https://search.google.com/local/writereview?placeid=' . rawurlencode($placeId) : '';
}

function google_reviews_data(): array
{
    $empty = [
        'configured' => google_reviews_configured(),
        'reviews' => [],
        'rating' => 0,
        'total' => 0,
        'url' => '',
        'reviews_url' => '',
        'write_review_url' => '',
        'error' => '',
    ];

    if (!$empty['configured']) {
        return $empty;
    }

    $placeId = google_place_id();
    if ($placeId === '') {
        return array_merge($empty, ['error' => 'Google Place ID was not found.']);
    }

    $reviewResponse = google_places_new_reviews($placeId);
    if (!$reviewResponse['ok']) {
        return array_merge($empty, ['error' => $reviewResponse['error'] ?? 'Google reviews request failed.']);
    }

    $data = [
        'configured' => true,
        'reviews' => $reviewResponse['reviews'] ?? [],
        'rating' => (float) ($reviewResponse['rating'] ?? 0),
        'total' => (int) ($reviewResponse['total'] ?? 0),
        'url' => (string) ($reviewResponse['url'] ?? ''),
        'reviews_url' => (string) ($reviewResponse['reviews_url'] ?? ''),
        'write_review_url' => (string) ($reviewResponse['write_review_url'] ?? ''),
        'error' => '',
    ];

    return $data;
}

function redirect(string $url): never
{
    header('Location: ' . app_url($url,'admin'));
    exit;
}

function status_label(string $status): string
{
    if ($status === 'confirmed') {
        return 'Booked';
    }
    if ($status === 'proposal_sent') {
        return 'Proposal Sent';
    }
    if ($status === 'event_happening') {
        return 'Event Happening';
    }
    if ($status === 'event_over') {
        return 'Completed';
    }
    if ($status === 'partial_paid') {
        return 'Advance Paid';
    }
    if ($status === 'paid') {
        return 'Full Paid';
    }
    if ($status === 'cancelled') {
        return 'Canceled';
    }
    return ucwords(str_replace('_', ' ', $status));
}

function booking_statuses(): array
{
    return [
        'pending' => 'Pending',
        'confirmed' => 'Booked',
        'event_over' => 'Completed',
        'cancelled' => 'Canceled',
    ];
}

function payment_statuses(): array
{
    return [
        'pending' => 'Payment Pending',
        'advance_paid' => 'Advance Paid',
        'paid' => 'Full Paid',
    ];
}

function booking_calendar_status(string $bookingStatus, string $paymentStatus): string
{
    return $bookingStatus === 'confirmed' && in_array($paymentStatus, ['advance_paid', 'partial_paid', 'paid'], true)
        ? 'booked'
        : 'hold';
}

function payment_modes(): array
{
    return [
        'cash' => 'Cash',
        'upi' => 'UPI',
        'bank_transfer' => 'Bank Transfer',
        'card' => 'Card',
        'other' => 'Other',
        'razorpay' => 'Razorpay',
    ];
}

function payment_verification_statuses(): array
{
    return [
        'pending' => 'Not Checked Yet',
        'verified' => 'Checked / Verified',
        'rejected' => 'Rejected',
    ];
}

function booking_reference_name_part(string $name): string
{
    $letters = strtoupper(preg_replace('/[^A-Z]/i', '', $name));
    return str_pad(substr($letters ?: 'MEM', 0, 3), 3, 'X');
}

function booking_financial_year_suffix(?DateTimeInterface $date = null): string
{
    $date = $date ?: new DateTimeImmutable('now');
    return $date->format('y');
}

function normalize_booking_reference(string $reference): string
{
    return strtoupper(trim(preg_replace('/\s+/', '', $reference)));
}

function booking_contact_digits_sql(string $column): string
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$column}, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', ''), '.', '')";
}

function duplicate_booking_contact_message(string $phone, string $email = '', ?int $excludeBookingId = null, string $whatsappNumber = '', bool $lock = false, string $sameCustomerPhone = '', ?string $eventDate = null): string
{
    if (!db_ready()) {
        return '';
    }

    $numbers = array_values(array_unique(array_filter([
        preg_replace('/\D+/', '', $phone),
        preg_replace('/\D+/', '', $whatsappNumber),
    ])));
    foreach ($numbers as $number) {
        $phoneDigits = booking_contact_digits_sql('phone');
        $whatsappDigits = booking_contact_digits_sql('whatsapp_number');
        $sql = "SELECT booking_reference, client_name FROM event_bookings WHERE booking_status<>'cancelled' AND (({$phoneDigits}=? OR RIGHT({$phoneDigits}, 10)=?) OR ({$whatsappDigits}=? OR RIGHT({$whatsappDigits}, 10)=?))";
        $params = [$number, $number, $number, $number];
        if($sameCustomerPhone!==''){
            $sql.=' AND RIGHT('.$phoneDigits.',10)<>?';
            $params[]=$sameCustomerPhone;
        }
        if ($excludeBookingId) {
            $sql .= ' AND id<>?';
            $params[] = $excludeBookingId;
        }
        if ($eventDate !== null && $eventDate !== '') {
            $sql .= ' AND event_date=?';
            $params[] = $eventDate;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $match = $stmt->fetch();
        if ($match) {
            return 'This mobile / WhatsApp number is already used by ' . ($match['client_name'] ?: 'another booking') . ' (' . ($match['booking_reference'] ?: 'booking') . ').';
        }
    }

    $email = strtolower(trim($email));
    if ($email !== '') {
        $sql = "SELECT booking_reference, client_name FROM event_bookings WHERE booking_status<>'cancelled' AND LOWER(TRIM(email))=?";
        $params = [$email];
        if($sameCustomerPhone!==''){
            $sql.=' AND RIGHT('.booking_contact_digits_sql('phone').',10)<>?';
            $params[]=$sameCustomerPhone;
        }
        if ($excludeBookingId) {
            $sql .= ' AND id<>?';
            $params[] = $excludeBookingId;
        }
        if ($eventDate !== null && $eventDate !== '') {
            $sql .= ' AND event_date=?';
            $params[] = $eventDate;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $match = $stmt->fetch();
        if ($match) {
            return 'This email address is already used by ' . ($match['client_name'] ?: 'another booking') . ' (' . ($match['booking_reference'] ?: 'booking') . ').';
        }
    }

    return '';
}

function resolve_referral_reference(string $input, ?int $excludeBookingId = null): ?string
{
    if (trim($input) === '' || !db_ready()) return null;
    ensure_referral_schema();
    $code = find_referral_code($input, $excludeBookingId);
    return $code ? $code['code'] : null;
}

function referral_eligibility_days(): int
{
    return max(0, (int) rate_setting_value('referral_eligibility_days', 60));
}

function referral_referrer_bonus_for(string $reference): float
{
    ensure_referral_schema();
    $stmt = db()->prepare('SELECT booking_id FROM referral_codes WHERE code=?');
    $stmt->execute([normalize_booking_reference($reference)]);
    $id = $stmt->fetchColumn();
    return $id ? min(referral_completion_reward(), referral_bonus_available((int)$id)) : 0.0;
}

function referral_completion_reward(): float
{
    return max(0.0, rate_setting_value('referral_bonus_amount', 500));
}

function referral_new_member_bonus_default(): float
{
    return min(
        max(0.0, rate_setting_value('referral_bonus_cap', 5000)),
        max(0.0, rate_setting_value('referral_new_member_bonus', 2000))
    );
}

function referral_reference_is_eligible(array $booking, ?DateTimeInterface $today = null): bool
{
    $days = referral_eligibility_days();
    if ($days === 0) {
        return true;
    }

    $startValue = (string) ($booking['event_date'] ?? $booking['created_at'] ?? '');
    if ($startValue === '') {
        return false;
    }

    try {
        $start = new DateTimeImmutable($startValue);
    } catch (Throwable $e) {
        return false;
    }

    $today = $today ?: new DateTimeImmutable('today');
    return $start->modify('+' . $days . ' days') >= DateTimeImmutable::createFromInterface($today)->setTime(0, 0);
}

function generate_booking_reference_code(string $name = ''): string
{
    return reserve_reference_code('ANT', $name, 'booking');
}

function generate_unique_booking_reference(string $name = ''): string
{
    return generate_booking_reference_code($name);
}

function ensure_payment_verification_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $columns = db()->query('SHOW COLUMNS FROM payments')->fetchAll();
        $names = array_column($columns, 'Field');
        if (!in_array('verification_status', $names, true)) {
            db()->exec("ALTER TABLE payments ADD verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending' AFTER note");
        }
        if (!in_array('verified_at', $names, true)) {
            db()->exec('ALTER TABLE payments ADD verified_at TIMESTAMP NULL DEFAULT NULL AFTER verification_status');
        }
        if (!in_array('entry_type', $names, true)) {
            db()->exec("ALTER TABLE payments ADD entry_type ENUM('payment','refund') NOT NULL DEFAULT 'payment' AFTER amount");
        }
        if (!in_array('convenience_fee_paise', $names, true)) {
            try {
                db()->exec('ALTER TABLE payments ADD convenience_fee_paise BIGINT UNSIGNED NOT NULL DEFAULT 0');
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
            }
        }
        $paymentMode = db()->query("SHOW COLUMNS FROM payments LIKE 'payment_mode'")->fetch();
        if ($paymentMode && !str_contains((string) $paymentMode['Type'], "'razorpay'")) {
            db()->exec("ALTER TABLE payments MODIFY payment_mode ENUM('cash','upi','bank_transfer','card','other','razorpay') NOT NULL DEFAULT 'cash'");
        }
    } catch (Throwable $e) {
        // Older installs still work without the badge until database access is fixed.
    }
}

function ensure_booking_enquiry_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $columns = db()->query('SHOW COLUMNS FROM event_bookings')->fetchAll();
        $names = array_column($columns, 'Field');
        $additions = [
            'rate_card_snapshot' => "ALTER TABLE event_bookings ADD rate_card_snapshot LONGTEXT DEFAULT NULL AFTER discount_value",
            'discount_type' => "ALTER TABLE event_bookings ADD discount_type ENUM('none','percent','fixed') NOT NULL DEFAULT 'none' AFTER proposal_amount",
            'discount_value' => "ALTER TABLE event_bookings ADD discount_value DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER discount_type",
            'booking_reference' => "ALTER TABLE event_bookings ADD booking_reference VARCHAR(80) DEFAULT NULL AFTER id",
            'whatsapp_number' => "ALTER TABLE event_bookings ADD whatsapp_number VARCHAR(30) DEFAULT NULL AFTER phone",
            'returning_customer_booking_id' => "ALTER TABLE event_bookings ADD returning_customer_booking_id INT DEFAULT NULL AFTER phone",
            'email' => "ALTER TABLE event_bookings ADD email VARCHAR(160) DEFAULT NULL AFTER whatsapp_number",
            'date_of_birth' => "ALTER TABLE event_bookings ADD date_of_birth DATE DEFAULT NULL AFTER email",
            'occupation' => "ALTER TABLE event_bookings ADD occupation VARCHAR(160) DEFAULT NULL AFTER date_of_birth",
            'pin_code' => "ALTER TABLE event_bookings ADD pin_code VARCHAR(12) DEFAULT NULL AFTER email",
            'city_district' => "ALTER TABLE event_bookings ADD city_district VARCHAR(160) DEFAULT NULL AFTER area_from",
            'client_state' => "ALTER TABLE event_bookings ADD client_state VARCHAR(160) DEFAULT NULL AFTER city_district",
            'lead_source' => "ALTER TABLE event_bookings ADD lead_source VARCHAR(100) DEFAULT NULL AFTER client_state",
            'aadhaar_number' => "ALTER TABLE event_bookings ADD aadhaar_number VARCHAR(20) DEFAULT NULL AFTER client_state",
            'aadhaar_image' => "ALTER TABLE event_bookings ADD aadhaar_image VARCHAR(255) DEFAULT NULL AFTER aadhaar_number",
            'package_id' => "ALTER TABLE event_bookings ADD package_id INT DEFAULT NULL AFTER guests",
            'accepted_terms_snapshot' => "ALTER TABLE event_bookings ADD accepted_terms_snapshot TEXT DEFAULT NULL AFTER note",
            'referred_by_reference' => "ALTER TABLE event_bookings ADD referred_by_reference VARCHAR(80) DEFAULT NULL AFTER booking_reference",
            'referral_eligible' => "ALTER TABLE event_bookings ADD referral_eligible TINYINT(1) NOT NULL DEFAULT 0 AFTER proposal_note",
            'referral_referrer_bonus' => "ALTER TABLE event_bookings ADD referral_referrer_bonus DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER referral_eligible",
            'referral_referred_bonus' => "ALTER TABLE event_bookings ADD referral_referred_bonus DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER referral_referrer_bonus",
            'referral_note' => "ALTER TABLE event_bookings ADD referral_note TEXT DEFAULT NULL AFTER referral_referred_bonus",
        ];
        foreach ($additions as $column => $sql) {
            if (!in_array($column, $names, true)) {
                db()->exec($sql);
            }
        }
        if (!in_array('booking_reference', $names, true)) {
            $names[] = 'booking_reference';
        }
        $indexes = db()->query("SHOW INDEX FROM event_bookings WHERE Key_name = 'idx_booking_reference'")->fetchAll();
        if (!$indexes) {
            db()->exec('ALTER TABLE event_bookings ADD UNIQUE KEY idx_booking_reference (booking_reference)');
        }
        $stmt = db()->query("SELECT id FROM event_bookings WHERE booking_reference IS NULL OR booking_reference = '' ORDER BY id ASC");
        foreach ($stmt->fetchAll() as $row) {
            $nameStmt = db()->prepare('SELECT client_name FROM event_bookings WHERE id=?');
            $nameStmt->execute([(int) $row['id']]);
            $update = db()->prepare('UPDATE event_bookings SET booking_reference = ? WHERE id = ?');
            $update->execute([generate_unique_booking_reference((string) $nameStmt->fetchColumn()), (int) $row['id']]);
        }
    } catch (Throwable $e) {
        // Pages still render with older databases; saving will show the actual database error.
    }
}

function ensure_package_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS event_packages (
      id INT AUTO_INCREMENT PRIMARY KEY,
      package_name VARCHAR(160) NOT NULL,
      guest_range VARCHAR(120) NOT NULL,
      price DECIMAL(12,2) DEFAULT NULL,
      discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
      discount_reason VARCHAR(255) DEFAULT NULL,
      display_order INT NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $columns = db()->query('SHOW COLUMNS FROM event_packages')->fetchAll();
    $names = array_column($columns, 'Field');
    if (!in_array('discount_percent', $names, true)) {
        db()->exec("ALTER TABLE event_packages ADD discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER price");
    }
    if (!in_array('discount_reason', $names, true)) {
        db()->exec("ALTER TABLE event_packages ADD discount_reason VARCHAR(255) DEFAULT NULL AFTER discount_percent");
    }

    $count = (int) db()->query('SELECT COUNT(*) FROM event_packages')->fetchColumn();
    if ($count === 0) {
        $stmt = db()->prepare('INSERT INTO event_packages (package_name, guest_range, display_order, is_active) VALUES (?, ?, ?, 1)');
        $stmt->execute(['Friends Meetup', 'Up to 10 guests', 1]);
        $stmt->execute(['Family Celebration', '11 to 100 guests', 2]);
        $stmt->execute(['Wedding Gathering', '101 to 300 guests', 3]);
    }
}

function ensure_terms_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS site_terms (
      id INT AUTO_INCREMENT PRIMARY KEY,
      title VARCHAR(180) NOT NULL,
      term_text TEXT NOT NULL,
      display_order INT NOT NULL DEFAULT 0,
      is_booking_required TINYINT(1) NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $columns = db()->query('SHOW COLUMNS FROM site_terms')->fetchAll();
    $names = array_column($columns, 'Field');
    if (!in_array('is_booking_required', $names, true)) {
        db()->exec('ALTER TABLE site_terms ADD is_booking_required TINYINT(1) NOT NULL DEFAULT 0 AFTER display_order');
    }

    $count = (int) db()->query('SELECT COUNT(*) FROM site_terms')->fetchColumn();
    if ($count === 0) {
        $stmt = db()->prepare('INSERT INTO site_terms (title, term_text, display_order, is_active) VALUES (?, ?, ?, 1)');
        $stmt->execute(['Date hold', 'A requested date is held for 48 hours. Confirmation follows an advance of 50% of the booking amount.', 1]);
        $stmt->execute(['Capacity', 'Maximum venue capacity is 300 guests. Only one event is held per day.', 2]);
        $stmt->execute(['Check-in and check-out', 'Check-in is 11:00 AM. Check-out is 10:00 AM the following day. Late checkout is Rs. 5,000 per hour or part thereof, subject to availability.', 3]);
        $stmt->execute(['Payments', 'Any payment submitted online or by transaction ID is pending until verified by the admin team.', 4]);
        $stmt->execute(['Security deposit', 'A refundable deposit of Rs. 10,000 applies to every booking and is refunded within 48 hours after inspection, subject to damages or recoverable charges.', 5]);
        $stmt->execute(['Cancellation', 'More than 30 days before the event: full advance refund. Between 30 and 15 days: 50% advance refund. Within 15 days: advance is not refundable. One reschedule is permitted, subject to availability.', 6]);
        $stmt->execute(['Property rules', 'The host is responsible for guests and vendors. Lawn protection, sound, alcohol permit, fire safety and vendor clearance rules must be followed.', 7]);
    }

    $bookingRequiredCount = (int) db()->query('SELECT COUNT(*) FROM site_terms WHERE is_booking_required=1')->fetchColumn();
    if ($bookingRequiredCount === 0) {
        db()->exec("UPDATE site_terms SET is_booking_required=1 WHERE title IN ('Date hold','Capacity','Payments')");
        $bookingRequiredCount = (int) db()->query('SELECT COUNT(*) FROM site_terms WHERE is_booking_required=1')->fetchColumn();
        if ($bookingRequiredCount === 0) {
            $ids = db()->query('SELECT id FROM site_terms WHERE is_active=1 ORDER BY display_order ASC, id ASC LIMIT 3')->fetchAll();
            foreach ($ids as $row) {
                $stmt = db()->prepare('UPDATE site_terms SET is_booking_required=1 WHERE id=?');
                $stmt->execute([(int) $row['id']]);
            }
        }
    }
}

function published_site_terms(): array
{
    if (!db_ready()) {
        return [];
    }

    try {
        ensure_terms_schema();
        return db()->query('SELECT id, title, term_text FROM site_terms WHERE is_active=1 ORDER BY display_order ASC, id ASC')->fetchAll();
    } catch (PDOException $e) {
        error_log('Unable to load published site terms: ' . $e->getMessage());
        return [];
    }
}

function booking_required_terms(int $limit = 3): array
{
    if (!db_ready()) {
        return [];
    }

    ensure_terms_schema();
    $limit = max(1, $limit);
    $stmt = db()->prepare('SELECT id, title, term_text FROM site_terms WHERE is_active=1 AND is_booking_required=1 ORDER BY display_order ASC, id ASC LIMIT ' . (int) $limit);
    $stmt->execute();
    $terms = $stmt->fetchAll();

    if (count($terms) < $limit) {
        $ids = array_map(static fn ($term) => (int) $term['id'], $terms);
        $sql = 'SELECT id, title, term_text FROM site_terms WHERE is_active=1';
        if ($ids) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        }
        $sql .= ' ORDER BY display_order ASC, id ASC LIMIT ' . (int) ($limit - count($terms));
        $fallback = db()->prepare($sql);
        $fallback->execute($ids);
        $terms = array_merge($terms, $fallback->fetchAll());
    }

    return $terms;
}

function ensure_gallery_category_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS gallery_categories (
      id INT AUTO_INCREMENT PRIMARY KEY,
      category_name VARCHAR(120) NOT NULL UNIQUE,
      display_order INT NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $count = (int) db()->query('SELECT COUNT(*) FROM gallery_categories')->fetchColumn();
    if ($count === 0) {
        $stmt = db()->prepare('INSERT IGNORE INTO gallery_categories (category_name, display_order, is_active) VALUES (?, ?, 1)');
        foreach (['Events', 'Venue', 'Rooms'] as $index => $category) {
            $stmt->execute([$category, $index + 1]);
        }

        $existing = db()->query("SELECT DISTINCT category FROM gallery_images WHERE category IS NOT NULL AND category <> '' ORDER BY category")->fetchAll();
        foreach ($existing as $row) {
            $stmt->execute([$row['category'], 20]);
        }
    }
}

function seo_blog_pages(): array
{
    return [
        'reception-venue-visakhapatnam' => 'Reception Venue',
        'wedding-venue-visakhapatnam' => 'Wedding Venue',
        'engagement-venue-visakhapatnam' => 'Engagement Venue',
        'haldi-venue-visakhapatnam' => 'Haldi Venue',
        'mehendi-venue-visakhapatnam' => 'Mehendi Venue',
        'sangeet-venue-visakhapatnam' => 'Sangeet Venue',
        'birthday-party-venue-visakhapatnam' => 'Birthday Party Venue',
        'anniversary-venue-visakhapatnam' => 'Anniversary Venue',
        'family-celebration-venue-visakhapatnam' => 'Family Celebration Venue',
        'corporate-event-venue-visakhapatnam' => 'Corporate Event Venue',
        '300-guest-event-venue' => '300 Guest Event Venue',
        'event-venue-kommadi' => 'Event Venue Kommadi',
        'event-lawns-visakhapatnam' => 'Event Lawns Visakhapatnam',
        'function-hall-madhurawada' => 'Function Hall Madhurawada',
        'haldi-mehendi-venue-visakhapatnam' => 'Haldi Mehendi Venue',
        'outdoor-event-venue-visakhapatnam' => 'Outdoor Event Venue',
        'party-venue-madhurawada' => 'Party Venue Madhurawada',
        'private-event-venue-visakhapatnam' => 'Private Event Venue',
        'venues-near-madhurawada' => 'Venues Near Madhurawada',
        'venues-near-rushikonda' => 'Venues Near Rushikonda',
        'wedding-lawns-madhurawada' => 'Wedding Lawns Madhurawada',
    ];
}

function default_blog_images(): array
{
    require_once __DIR__ . '/blog_image_catalog.php';
    return supplied_blog_image_catalog();
}
function ensure_blog_images_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS blog_images (
      id INT AUTO_INCREMENT PRIMARY KEY,
      page_slug VARCHAR(160) NOT NULL,
      title VARCHAR(180) NOT NULL,
      alt_text VARCHAR(255) NOT NULL,
      image_path VARCHAR(255) NOT NULL,
      display_order INT NOT NULL DEFAULT 0,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_blog_images_page (page_slug, is_active, display_order)
    )");

    $stmt = db()->prepare('INSERT INTO blog_images (page_slug, title, image_path, alt_text, display_order, is_active) SELECT ?, ?, ?, ?, ?, 1 WHERE NOT EXISTS (SELECT 1 FROM blog_images WHERE page_slug=? AND image_path=?)');
    foreach (default_blog_images() as $slug => $images) {
        foreach ($images as $image) {
            $stmt->execute([$slug, $image[0], $image[1], $image[2], $image[3], $slug, $image[1]]);
        }
    }
}

function blog_page_images(string $slug): ?array
{
    if (!db_ready()) {
        return null;
    }

    ensure_blog_images_schema();
    $countStmt = db()->prepare('SELECT COUNT(*) FROM blog_images WHERE page_slug=?');
    $countStmt->execute([$slug]);
    if ((int) $countStmt->fetchColumn() === 0) {
        return null;
    }

    $stmt = db()->prepare('SELECT title, image_path, alt_text FROM blog_images WHERE page_slug=? AND is_active=1 ORDER BY display_order ASC, id ASC');
    $stmt->execute([$slug]);
    $images = [];
    foreach ($stmt->fetchAll() as $row) {
        $images[] = [$row['image_path'], $row['alt_text'] ?: $row['title']];
    }
    return $images;
}

function ensure_event_inspection_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS event_inspections (
      id INT AUTO_INCREMENT PRIMARY KEY,
      booking_id INT NOT NULL UNIQUE,
      lights_ok TINYINT(1) NOT NULL DEFAULT 0,
      rooms_ok TINYINT(1) NOT NULL DEFAULT 0,
      lawn_ok TINYINT(1) NOT NULL DEFAULT 0,
      hall_ok TINYINT(1) NOT NULL DEFAULT 0,
      washrooms_ok TINYINT(1) NOT NULL DEFAULT 0,
      cleanup_ok TINYINT(1) NOT NULL DEFAULT 0,
      inspection_note TEXT DEFAULT NULL,
      inspected_at TIMESTAMP NULL DEFAULT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      CONSTRAINT fk_event_inspections_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
    )");

    db()->exec("CREATE TABLE IF NOT EXISTS event_penalties (
      id INT AUTO_INCREMENT PRIMARY KEY,
      booking_id INT NOT NULL,
      penalty_title VARCHAR(160) NOT NULL,
      penalty_reason TEXT NOT NULL,
      amount DECIMAL(12,2) NOT NULL,
      consumed_unit_price DECIMAL(12,2) DEFAULT NULL,
      consumed_quantity INT UNSIGNED DEFAULT NULL,
      attachment_path VARCHAR(255) DEFAULT NULL,
      attachment_name VARCHAR(255) DEFAULT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      CONSTRAINT fk_event_penalties_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
    )");
    try { db()->exec("ALTER TABLE event_penalties ADD COLUMN attachment_path VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
    try { db()->exec("ALTER TABLE event_penalties ADD COLUMN attachment_name VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
    $chargeColumns = array_column(db()->query('SHOW COLUMNS FROM event_penalties')->fetchAll(), 'Field');
    foreach ([
        'consumed_unit_price' => 'DECIMAL(12,2) DEFAULT NULL',
        'consumed_quantity' => 'INT UNSIGNED DEFAULT NULL',
    ] as $column => $definition) {
        if (!in_array($column, $chargeColumns, true)) {
            try {
                db()->exec("ALTER TABLE event_penalties ADD COLUMN $column $definition");
            } catch (PDOException $e) {
                // Another request may have added the column after SHOW COLUMNS.
                if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e;
            }
        }
    }
    db()->exec("CREATE TABLE IF NOT EXISTS event_penalty_attachments (
      id INT AUTO_INCREMENT PRIMARY KEY,
      penalty_id INT NOT NULL,
      attachment_path VARCHAR(255) NOT NULL,
      attachment_name VARCHAR(255) NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      CONSTRAINT fk_penalty_attachments_penalty FOREIGN KEY (penalty_id) REFERENCES event_penalties(id) ON DELETE CASCADE
    )");
}

function ensure_leads_schema(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    db()->exec("CREATE TABLE IF NOT EXISTS leads (
      id INT AUTO_INCREMENT PRIMARY KEY,
      import_key CHAR(64) NOT NULL UNIQUE,
      source_lead_id VARCHAR(100) DEFAULT NULL,
      created_time VARCHAR(100) DEFAULT NULL,
      ad_id VARCHAR(100) DEFAULT NULL,
      ad_name VARCHAR(255) DEFAULT NULL,
      adset_id VARCHAR(100) DEFAULT NULL,
      adset_name VARCHAR(255) DEFAULT NULL,
      campaign_id VARCHAR(100) DEFAULT NULL,
      campaign_name VARCHAR(255) DEFAULT NULL,
      form_id VARCHAR(100) DEFAULT NULL,
      form_name VARCHAR(255) DEFAULT NULL,
      is_organic VARCHAR(40) DEFAULT NULL,
      platform VARCHAR(80) DEFAULT NULL,
      lead_source VARCHAR(100) DEFAULT NULL,
      event_type VARCHAR(160) DEFAULT NULL,
      preferred_event_date DATE DEFAULT NULL,
      full_name VARCHAR(160) DEFAULT NULL,
      phone_number VARCHAR(30) DEFAULT NULL,
      email VARCHAR(160) DEFAULT NULL,
      imported_status VARCHAR(120) DEFAULT NULL,
      lead_status ENUM('new','contacted','interested','booking_ready','converted','rejected') NOT NULL DEFAULT 'new',
      follow_up_stage ENUM('24h','48h','1week','done') NOT NULL DEFAULT '24h',
      follow_up_due_at DATETIME DEFAULT NULL,
      booking_id INT DEFAULT NULL,
      imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_leads_status (lead_status),
      INDEX idx_leads_phone (phone_number),
      CONSTRAINT fk_leads_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE SET NULL
    )");
    $columns = db()->query('SHOW COLUMNS FROM leads')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('interested', $columns, true)) db()->exec("ALTER TABLE leads MODIFY lead_status ENUM('new','contacted','interested','booking_ready','converted','rejected') NOT NULL DEFAULT 'new'");
    if (!in_array('follow_up_stage', $columns, true)) db()->exec("ALTER TABLE leads ADD follow_up_stage ENUM('24h','48h','1week','done') NOT NULL DEFAULT '24h' AFTER lead_status");
    if (!in_array('follow_up_due_at', $columns, true)) db()->exec('ALTER TABLE leads ADD follow_up_due_at DATETIME DEFAULT NULL AFTER follow_up_stage');
    if (!in_array('lead_source', $columns, true)) db()->exec('ALTER TABLE leads ADD lead_source VARCHAR(100) DEFAULT NULL AFTER platform');
    if (!in_array('email', $columns, true)) db()->exec('ALTER TABLE leads ADD email VARCHAR(160) DEFAULT NULL AFTER phone_number');
    db()->exec("UPDATE leads SET follow_up_due_at=DATE_ADD(imported_at, INTERVAL 24 HOUR) WHERE follow_up_due_at IS NULL AND lead_status NOT IN ('converted','rejected') AND follow_up_stage='24h'");
}

function lead_source_label(array $lead): string
{
    foreach (['lead_source', 'platform', 'campaign_name', 'form_name', 'ad_name'] as $field) {
        $value = trim((string) ($lead[$field] ?? ''));
        if ($value === '') continue;
        return match (strtolower($value)) {
            'fb' => 'Facebook',
            'ig' => 'Instagram',
            default => $value,
        };
    }
    return '';
}

function lead_search_filter(string $search): array
{
    $condition = "(l.full_name LIKE ? OR l.phone_number LIKE ? OR l.email LIKE ? OR l.event_type LIKE ? OR l.lead_source LIKE ?
        OR CASE l.platform WHEN 'fb' THEN 'Facebook' WHEN 'ig' THEN 'Instagram' ELSE l.platform END LIKE ?
        OR l.campaign_name LIKE ? OR l.form_name LIKE ? OR l.ad_name LIKE ?)";
    return [$condition, array_fill(0, 9, '%' . $search . '%')];
}

function lead_normalize_header(string $value): string
{
    return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $value), '_'));
}

function lead_import_rows(string $field = 'lead_file'): array
{
    $file = $_FILES[$field] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Please choose a CSV or XLSX lead file.');
    $tmp = (string) ($file['tmp_name'] ?? '');
    $name = strtolower((string) ($file['name'] ?? ''));
    if ($tmp === '' || !is_file($tmp) || filesize($tmp) > 10 * 1024 * 1024) throw new RuntimeException('Please choose a valid lead file smaller than 10 MB.');
    if (str_ends_with($name, '.csv')) {
        $handle = fopen($tmp, 'rb');
        if (!$handle) throw new RuntimeException('The CSV file could not be read.');
        $rows = [];
        while (($row = fgetcsv($handle)) !== false) $rows[] = $row;
        fclose($handle);
        return $rows;
    }
    if (!str_ends_with($name, '.xlsx') || !class_exists('ZipArchive')) throw new RuntimeException('Please upload a CSV or XLSX file.');
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) throw new RuntimeException('The XLSX file could not be opened.');
    try {
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $sharedDoc = simplexml_load_string($sharedXml);
            foreach ($sharedDoc->si as $item) $shared[] = (string) $item->asXML() ? trim(strip_tags($item->asXML())) : '';
        }
        $bestRows = [];
        for ($fileIndex = 0; $fileIndex < $zip->numFiles; $fileIndex++) {
            $entry = $zip->getNameIndex($fileIndex);
            if (!is_string($entry) || !preg_match('#^xl/worksheets/sheet\d+\.xml$#', $entry)) continue;
            $sheet = simplexml_load_string($zip->getFromName($entry));
            $sheet->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $rows = [];
            foreach ($sheet->xpath('//x:sheetData/x:row') as $row) {
                $values = [];
                foreach ($row->c as $cell) {
                    $ref = (string) $cell['r'];
                    preg_match('/^[A-Z]+/', $ref, $match);
                    $column = 0;
                    foreach (str_split($match[0] ?? 'A') as $letter) $column = $column * 26 + (ord($letter) - 64);
                    $value = (string) $cell->v;
                    if ((string) $cell['t'] === 's') $value = $shared[(int) $value] ?? '';
                    if ((string) $cell['t'] === 'inlineStr') $value = (string) $cell->is->t;
                    $values[$column - 1] = trim($value);
                }
                if ($values) { ksort($values); $rows[] = $values; }
            }
            if (count($rows) > count($bestRows)) $bestRows = $rows;
        }
        if (!$bestRows) throw new RuntimeException('The XLSX file has no readable worksheet.');
        return $bestRows;
    } finally { $zip->close(); }
}

function lead_date_value(string $value): ?string
{
    $value = trim($value);
    if ($value === '') return null;
    if (preg_match('/^\d+(?:\.\d+)?$/', $value)) {
        $date = (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) $value . ' days');
        return $date->format('Y-m-d');
    }
    $date = date_create_immutable($value);
    return $date ? $date->format('Y-m-d') : null;
}

function default_rate_settings(): array
{
    return [
        'cleaning_per_guest' => ['Cleaning per guest', '10', 'Rs', 1],
        'cleaning_minimum' => ['Cleaning minimum - up to 50', '500', 'Rs', 2],
        'security_deposit' => ['Security deposit', '10000', 'Rs', 3],
        'electricity_per_unit' => ['Electricity per unit', '19', 'Rs', 4],
        'maximum_capacity' => ['Maximum capacity', '300', 'guests', 5],
        'advance_percent' => ['First payment', '50', '% of booking total', 6],
        'balance_due_days' => ['Remaining payment due', '15', 'days before event', 7],
        'hold_duration_hours' => ['Hold duration', '48', 'hours', 7],
        'referral_eligibility_days' => ['Referral eligibility window', '60', 'days', 8],
        'referral_bonus_amount' => ['Referral completion reward', '500', 'Rs', 9],
        'referral_new_member_bonus' => ['New member referral bonus', '2000', 'Rs', 10],
        'referral_bonus_cap' => ['Referral bonus maximum', '5000', 'Rs', 11],
        'referral_max_count' => ['Maximum paid referrals', '5', 'referrals', 12],
        'referral_code_usage_limit' => ['Uses allowed per referral code', '5', 'uses', 13],
        'wallet_review_amount' => ['Wallet reward for a review', '500', 'Rs', 14],
        'wallet_gift_amount' => ['Default customer wallet gift', '500', 'Rs', 15],
        'convenience_fee_percent' => ['Full payment convenience fee', '0', '%', 16],
    ];
}

function ensure_rate_card_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    db()->exec("CREATE TABLE IF NOT EXISTS rate_card_settings (
      setting_key VARCHAR(80) PRIMARY KEY,
      label VARCHAR(160) NOT NULL,
      setting_value DECIMAL(12,2) NOT NULL DEFAULT 0,
      suffix VARCHAR(80) DEFAULT NULL,
      display_order INT NOT NULL DEFAULT 0,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    $stmt = db()->prepare('INSERT IGNORE INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order) VALUES (?, ?, ?, ?, ?)');
    foreach (default_rate_settings() as $key => $setting) {
        $stmt->execute([$key, $setting[0], $setting[1], $setting[2], $setting[3]]);
    }
    db()->exec("UPDATE rate_card_settings SET label='Referral completion reward'
        WHERE setting_key='referral_bonus_amount' AND label='Referral bonus amount'");
    db()->exec("UPDATE rate_card_settings SET label='First payment', suffix='% of booking total'
        WHERE setting_key='advance_percent' AND label='Advance' AND suffix='% of booking amount'");
}

function rate_card_settings(): array
{
    if (!db_ready()) {
        return default_rate_settings();
    }
    ensure_rate_card_schema();
    $settings = [];
    foreach (db()->query('SELECT * FROM rate_card_settings ORDER BY display_order ASC')->fetchAll() as $row) {
        $settings[$row['setting_key']] = $row;
    }
    return $settings;
}

function rate_setting_value(string $key, float $fallback = 0): float
{
    $settings = rate_card_settings();
    if (!isset($settings[$key])) {
        return $fallback;
    }
    return (float) ($settings[$key]['setting_value'] ?? $fallback);
}

function active_packages(): array
{
    if (!db_ready()) {
        return [];
    }
    ensure_package_schema();
    return db()->query('SELECT * FROM event_packages WHERE is_active=1 ORDER BY display_order ASC, id ASC')->fetchAll();
}

function package_guest_bounds(string $range, int $fallbackMax = 300): array
{
    preg_match_all('/\d+/', $range, $matches);
    $numbers = array_map('intval', $matches[0] ?? []);
    $minGuests = count($numbers) >= 2 ? $numbers[0] : 0;
    $maxGuests = count($numbers) >= 2 ? $numbers[1] : ($numbers[0] ?? $fallbackMax);
    return [$minGuests, $maxGuests];
}

function package_discounted_price(?float $price, ?float $discountPercent): ?float
{
    if ($price === null || $price <= 0) {
        return null;
    }
    $discount = max(0.0, min(100.0, (float) $discountPercent));
    return round($price - ($price * $discount / 100), 2);
}

function upload_penalty_attachments(string $field = 'penalty_attachments'): array
{
    $file = $_FILES[$field] ?? [];
    if (!isset($file['tmp_name'])) return [];
    $tmpNames = is_array($file['tmp_name']) ? $file['tmp_name'] : [$file['tmp_name']];
    $errors = is_array($file['error'] ?? null) ? $file['error'] : [$file['error'] ?? UPLOAD_ERR_NO_FILE];
    $names = is_array($file['name'] ?? null) ? $file['name'] : [$file['name'] ?? 'attachment'];
    $extensions = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    $attachments = [];
    $directory = 'uploads/penalties';
    $absoluteDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . $directory;
    if (!is_dir($absoluteDirectory)) mkdir($absoluteDirectory, 0775, true);
    foreach ($tmpNames as $index => $tmp) {
        if (($errors[$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if (($errors[$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_file($tmp) || filesize($tmp) > 10 * 1024 * 1024) throw new RuntimeException('Each attachment must be smaller than 10 MB.');
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!isset($extensions[$mime])) throw new RuntimeException('Attachments must be PDF, JPG, PNG or WEBP files.');
        $name = basename((string)($names[$index] ?? 'attachment'));
        $stored = date('YmdHis') . '-' . bin2hex(random_bytes(5)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($tmp, $absoluteDirectory . DIRECTORY_SEPARATOR . $stored)) throw new RuntimeException('An attachment could not be stored.');
        $attachments[] = ['path' => $directory . '/' . $stored, 'name' => $name];
    }
    return $attachments;
}

function upload_image(string $field, string $directory, ?array $allowedImageTypes = null): ?string
{
    $file=$_FILES[$field] ?? [];
    $error=$file['error'] ?? UPLOAD_ERR_NO_FILE;
    if($error===UPLOAD_ERR_NO_FILE)return null;
    if($error!==UPLOAD_ERR_OK)throw new RuntimeException(in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)?'The image is too large. Please choose an image smaller than 5 MB.':'The image upload did not finish. Please choose the file again.');

    $tmp = $file['tmp_name'] ?? '';
    if(!is_string($tmp)||!is_file($tmp))throw new RuntimeException('Please choose a valid image file.');
    if(filesize($tmp)>5*1024*1024)throw new RuntimeException('The image is too large. Please choose an image smaller than 5 MB.');
    $info = @getimagesize($tmp);
    $allowedMessage = $allowedImageTypes === [IMAGETYPE_PNG] ? 'Please choose a PNG image.' : 'Please choose a JPG, PNG or WEBP image.';
    if (!$info) {
        throw new RuntimeException($allowedMessage);
    }

    $ext = match ($info[2]) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        default => null,
    };
    if (!$ext || ($allowedImageTypes !== null && !in_array($info[2], $allowedImageTypes, true))) {
        throw new RuntimeException($allowedMessage);
    }

    $safeDirectory = trim($directory, '/\\');
    $absoluteDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . $safeDirectory;
    if (!is_dir($absoluteDirectory)) {
        mkdir($absoluteDirectory, 0775, true);
    }

    $fileName = date('YmdHis') . '-' . bin2hex(random_bytes(5)) . '.' . $ext;
    $target = $absoluteDirectory . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($tmp, $target)) {
        throw new RuntimeException('The image could not be stored. Please check the upload folder permissions.');
    }

    return str_replace('\\', '/', $safeDirectory . '/' . $fileName);
}

function upload_png_image(string $field, string $directory): ?string
{
    return upload_image($field, $directory, [IMAGETYPE_PNG]);
}

require_once __DIR__ . '/referrals.php';
require_once __DIR__ . '/customer_wallet.php';
require_once __DIR__ . '/returning_customers.php';
require_once __DIR__ . '/package_editor.php';

require_once __DIR__ . '/booking_pricing.php';
require_once __DIR__ . '/booking_payment_schedule.php';

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/booking_reviews.php';
