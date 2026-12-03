<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/includes/client_auth.php';
require_once __DIR__ . '/includes/booking_occasions.php';

$portalBooking = ($_GET['portal'] ?? '') === '1';
$portalPhone = '';
$portalQuery = $portalBooking ? 'portal=1&' : '';
if ($portalBooking) {
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    $portalPhone = client_require_login();
}

$ready = db_ready();
if ($ready) {
    ensure_booking_enquiry_schema();
    ensure_payment_verification_schema();
    ensure_package_schema();
    ensure_rate_card_schema();
    ensure_terms_schema();
    ensure_referral_schema();
}

$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
$maxCapacity = $ready ? max(1, (int) rate_setting_value('maximum_capacity', 300)) : 300;
$referralEligibilityDays = $ready ? referral_eligibility_days() : 60;
$monthParam = $_GET['month'] ?? $today->format('Y-m');
$month = DateTimeImmutable::createFromFormat('!Y-m', $monthParam) ?: $today->modify('first day of this month');
$minMonth = $today->modify('first day of this month');
if ($month < $minMonth) {
    $month = $minMonth;
}

$selectedDate = trim(strip_tags($_POST['event_date'] ?? $_POST['event_date_visible'] ?? $_GET['date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = '';
}

$packages = $ready ? active_packages() : [];
$occasionOptions = booking_occasion_options($ready);
$leadSourceOptions = ['Friend or family', 'Instagram', 'Google Maps', 'Google Search', 'Facebook', 'Website', 'Other'];
$packageMap = [];
$packageRules = [];
foreach ($packages as $package) {
    $packageMap[(int) $package['id']] = $package;
    [$minGuests, $maxGuests] = package_guest_bounds((string) $package['guest_range'], $maxCapacity);
    $packageRules[(int) $package['id']] = ['min' => $minGuests, 'max' => $maxGuests];
}
$bookingRequiredTerms = $ready ? booking_required_terms(3) : [];

$name = $phone = $whatsapp = $email = $dateOfBirth = $occupation = $pin = $area = $city = $state = $eventType = $guests = $note = $referredBy = $leadSource = '';
$linkedReferral = referral_code_from_link($_GET['referral'] ?? null);
$referralField = $linkedReferral;
if ($linkedReferral !== '') {
    $portalQuery .= 'referral=' . rawurlencode($linkedReferral) . '&';
}
$packageId = 0;
$previousBooking = null;
if ($ready && $portalBooking) {
    $digits = booking_contact_digits_sql('phone');
    $stmt = db()->prepare("SELECT id, client_name, whatsapp_number, email, pin_code, area_from, city_district, client_state,
        date_of_birth, occupation, lead_source
        FROM event_bookings WHERE {$digits} IN (?, ?, ?) ORDER BY created_at DESC, id DESC");
    $stmt->execute(client_booking_phone_values($portalPhone));
    $previousBooking = $stmt->fetch() ?: null;
    $phone = $portalPhone;
    $name = (string) ($previousBooking['client_name'] ?? '');
    $whatsapp = client_normalize_phone($previousBooking['whatsapp_number'] ?? null);
    $email = (string) ($previousBooking['email'] ?? '');
    $pin = (string) ($previousBooking['pin_code'] ?? '');
    $area = (string) ($previousBooking['area_from'] ?? '');
    $city = (string) ($previousBooking['city_district'] ?? '');
    $state = (string) ($previousBooking['client_state'] ?? '');
    $savedDetails = $previousBooking;
    while ($savedDetails && ($dateOfBirth === '' || $occupation === '' || $leadSource === '')) {
        if ($dateOfBirth === '') {
            try {
                $dateOfBirth = normalize_date_of_birth($savedDetails['date_of_birth']) ?? '';
            } catch (RuntimeException $e) {
                // Older records can contain an invalid date. Continue looking for a saved date.
            }
        }
        if ($occupation === '') $occupation = trim((string) $savedDetails['occupation']);
        if ($leadSource === '') $leadSource = trim((string) $savedDetails['lead_source']);
        if ($dateOfBirth !== '' && $occupation !== '' && $leadSource !== '') break;
        $savedDetails = $stmt->fetch();
    }
    $stmt->closeCursor();
    if ($leadSource !== '' && !in_array($leadSource, $leadSourceOptions, true)) {
        $leadSourceOptions[] = $leadSource;
    }
    $requestedPackage = filter_var($_GET['package'] ?? '', FILTER_VALIDATE_INT);
    if (isset($packageMap[$requestedPackage])) {
        $packageId = $requestedPackage;
        $portalQuery .= 'package=' . $packageId . '&';
    }
}
$formError = $waLink = $savedReference = '';
$accountMatches = ['phone' => false, 'email' => false];
$bookingReference = '';
$savedSubmission = $_SESSION['availability_submission'] ?? null;
unset($_SESSION['availability_submission']);
$success = is_array($savedSubmission);
if ($success) {
    $savedReference = (string) ($savedSubmission['reference_id'] ?? '');
    if ($savedReference === '' && preg_match('/Reference ID: ([A-Z0-9-]+)/i', (string) ($savedSubmission['message'] ?? ''), $referenceMatch)) {
        $savedReference = $referenceMatch[1];
    }
    $waLink = (string) ($savedSubmission['whatsapp_link'] ?? '');
}
$referenceQuery = trim(strip_tags($_GET['ref'] ?? $_POST['booking_reference'] ?? ''));
$referenceResult = null;
$referenceError = '';
$acceptedTermIds = [];

if ($ready && $referenceQuery !== '') {
    $referenceQuery = normalize_booking_reference($referenceQuery);
    $stmt = db()->prepare("SELECT booking_reference, event_date, event_type, guests, booking_status, payment_status, created_at FROM event_bookings WHERE booking_reference = ? LIMIT 1");
    $stmt->execute([$referenceQuery]);
    $referenceResult = $stmt->fetch() ?: null;
    if (!$referenceResult) {
        $referenceError = 'No booking found for this reference code.';
    }
}

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enquire'])) {
    $name = trim(strip_tags($_POST['name'] ?? ''));
    $phone = $portalBooking ? $portalPhone : preg_replace('/\D+/', '', trim(strip_tags($_POST['phone'] ?? '')));
    $whatsapp = preg_replace('/\D+/', '', trim(strip_tags($_POST['whatsapp_number'] ?? '')));
    $email = trim(strip_tags($_POST['email'] ?? ''));
    $submittedBirthDate = $_POST['date_of_birth'] ?? null;
    $dateOfBirth = is_string($submittedBirthDate) ? trim($submittedBirthDate) : '';
    $birthDateForStorage = null;
    $birthDateError = '';
    try {
        $birthDateForStorage = normalize_date_of_birth($submittedBirthDate);
        $dateOfBirth = $birthDateForStorage ?? '';
    } catch (RuntimeException $e) {
        $birthDateError = $e->getMessage();
    }
    $leadSource = trim(strip_tags($_POST['lead_source'] ?? ''));
    $occupation = trim(strip_tags($_POST['occupation'] ?? ''));
    $pin = preg_replace('/\D+/', '', trim(strip_tags($_POST['pin_code'] ?? '')));
    $area = trim(strip_tags($_POST['area_from'] ?? ''));
    $city = trim(strip_tags($_POST['city_district'] ?? ''));
    $state = trim(strip_tags($_POST['client_state'] ?? ''));
    $eventType = is_string($_POST['event_type'] ?? null) ? trim($_POST['event_type']) : '';
    $guests = trim(strip_tags($_POST['guests'] ?? ''));
    $packageId = (int) ($_POST['package_id'] ?? 0);
    $note = trim(strip_tags($_POST['note'] ?? ''));
    $submittedReferral = $_POST['referred_by_reference'] ?? '';
    $referralInput = is_string($submittedReferral) ? trim(strip_tags($submittedReferral)) : '';
    $referredBy = $referralInput !== '' ? (resolve_referral_reference($referralInput) ?? '') : '';
    $referralField = $referredBy !== '' ? $referredBy : $referralInput;
    $acceptedTermIds = array_map('intval', (array) ($_POST['accept_terms'] ?? []));
    $requiredTermIds = array_map(static fn ($term) => (int) $term['id'], $bookingRequiredTerms);
    $acceptedRequiredIds = array_intersect($requiredTermIds, $acceptedTermIds);
    $acceptedTermsSnapshot = json_encode(array_map(static fn ($term) => [
        'id' => (int) $term['id'],
        'title' => (string) $term['title'],
        'term_text' => (string) $term['term_text'],
        'accepted_at' => date('c'),
    ], $bookingRequiredTerms), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $requestedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
    $guestCount = (int) $guests;
    $returningCustomer = $portalBooking
        ? ['phone' => $portalPhone, 'booking_id' => $previousBooking['id'] ?? null]
        : returning_customer_context($phone);
    if (!$portalBooking) {
        $accountMatches = client_booking_contact_matches($phone, $email);
    }
    $duplicateContactMessage = duplicate_booking_contact_message(
        $phone, $email, null, $whatsapp, false, $returningCustomer['phone'] ?? '', $portalBooking ? null : $selectedDate
    );

    $check = db()->prepare("SELECT COUNT(*) FROM event_bookings WHERE event_date = ? AND booking_status <> 'cancelled'");
    $check->execute([$selectedDate]);
    $referrerExists = $referralInput === '' || $referredBy !== '';

    $spacingError=required_leading_space_error($_POST,['name'=>'Full name','phone'=>'Mobile number','email'=>'Email','pin_code'=>'PIN code','guests'=>'Expected guests','event_date'=>'Event date','event_date_visible'=>'Event date','event_type'=>'Occasion','package_id'=>'Package']);
    if (in_array(true, $accountMatches, true)) {
        $formError = 'Your account already exists.';
    } elseif ($spacingError !== '') {
        $formError = $spacingError;
    } elseif (!is_string($_POST['customer_token'] ?? null)
        || !hash_equals($portalBooking ? client_csrf_token() : referral_csrf_token(), $_POST['customer_token'])) {
        $formError = 'Your booking form expired. Refresh the page and try again.';
    } elseif ($name === '' || $phone === '' || $email === '' || $pin === '' || $selectedDate === '' || $eventType === '' || $guests === '') {
        $formError = 'Please complete all required fields and select an available date.';
    } elseif (!in_array($eventType, $occasionOptions, true)) {
        $formError = 'Please select an occasion from the list.';
    } elseif (!preg_match('/^\d{10}$/', $phone)) {
        $formError = 'Please enter a valid 10-digit mobile number.';
    } elseif ($whatsapp !== '' && !preg_match('/^\d{10}$/', $whatsapp)) {
        $formError = 'Please enter a valid 10-digit WhatsApp number.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strpos($email, '@') === false) {
        $formError = 'Please enter a valid email address with @.';
    } elseif ($birthDateError !== '') {
        $formError = $birthDateError;
    } elseif ($duplicateContactMessage !== '') {
        $formError = $portalBooking ? 'This contact is already used by another customer.' : 'This contact is already used for the selected date.';
    } elseif (!preg_match('/^\d{6}$/', $pin)) {
        $formError = 'Please enter a valid 6-digit PIN code.';
    } elseif ($guestCount < 1) {
        $formError = 'Please enter the expected guest count.';
    } elseif ($guestCount > $maxCapacity) {
        $formError = 'Maximum allowed guest count is ' . $maxCapacity . '. Please reduce the guest count or contact us directly.';
    } elseif (!$requestedDate || $requestedDate->format('Y-m-d') !== $selectedDate || $requestedDate < $today) {
        $formError = 'Please choose a valid upcoming available date.';
    } elseif ((int) $check->fetchColumn() > 0) {
        $formError = 'This date is already on hold or booked. Please choose another available date.';
    } elseif ($packageId <= 0 || !isset($packageMap[$packageId])) {
        $formError = 'Please select a package.';
    } elseif ($guestCount < $packageRules[$packageId]['min'] || $guestCount > $packageRules[$packageId]['max']) {
        $formError = 'Your guest count is outside the selected package range. Please use the package suggested by guest count.';
    } elseif (!$referrerExists) {
        $formError = 'Please enter a valid eligible referral reference, or leave it blank.';
    } elseif ($returningCustomer && $referralInput!=='') {
        $formError = 'Returning customers can book again, but cannot claim a new-member referral. Please leave the referral field blank.';
    } elseif ($requiredTermIds && count($acceptedRequiredIds) !== count($requiredTermIds)) {
        $formError = 'Please accept all three booking terms.';
	    } else {
        try {
        db()->beginTransaction();
        db()->query("SELECT setting_key FROM rate_card_settings WHERE setting_key='referral_code_usage_limit' FOR UPDATE")->fetch();
        if (!$portalBooking) {
            $accountMatches = client_booking_contact_matches($phone, $email);
            if (in_array(true, $accountMatches, true)) {
                throw new RuntimeException('Your account already exists.');
            }
        } elseif (duplicate_booking_contact_message($phone, $email, null, $whatsapp, false, $portalPhone, null, true) !== '') {
            throw new RuntimeException('This contact is already used by another customer.');
        }
        $dateLock=db()->prepare("SELECT id FROM event_bookings WHERE event_date=? AND booking_status<>'cancelled' LIMIT 1 FOR UPDATE");
        $dateLock->execute([$selectedDate]);
        if($dateLock->fetchColumn())throw new RuntimeException('This date is already on hold or booked. Please choose another available date.');
	        $package = $packageMap[$packageId];
	        $bookingReference = generate_unique_booking_reference($name);
	        $referrerBonus = $referredBy !== '' ? referral_referrer_bonus_for($referredBy) : 0;
	        $newMemberBonus = $referredBy !== '' ? referral_new_member_bonus_default() : 0;
	        $stmt = db()->prepare("INSERT INTO event_bookings
            (booking_reference, referred_by_reference, client_name, phone, whatsapp_number, email, date_of_birth, occupation, pin_code, area_from, city_district, client_state, lead_source, event_date, event_type, guests, package_id, note, accepted_terms_snapshot, payment_status, proposal_amount, referral_eligible, referral_referrer_bonus, referral_referred_bonus, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'public')");
	        $stmt->execute([
	            $bookingReference,
	            $referredBy ?: null,
            $name,
            $phone,
            $whatsapp ?: null,
            $email ?: null,
            $birthDateForStorage,
            $occupation ?: null,
            $pin,
            $area ?: null,
            $city ?: null,
            $state ?: null,
            $leadSource ?: null,
            $selectedDate,
            $eventType,
            $guests ?: null,
            $packageId,
            $note ?: null,
	            $acceptedTermsSnapshot,
	            'pending',
	            $package['price'],
	            $referredBy !== '' ? 1 : 0,
	            $referrerBonus,
	            $newMemberBonus,
	        ]);
        $bookingId = (int) db()->lastInsertId();
        if (!empty($returningCustomer['booking_id'])) {
            db()->prepare('UPDATE event_bookings SET returning_customer_booking_id=? WHERE id=?')->execute([$returningCustomer['booking_id'],$bookingId]);
        }
        $ownReferralCode = member_referral_code($bookingId);
        save_booking_referral($bookingId, $referralInput);
        db()->commit();
        unset($_SESSION['returning_customer']);
        try {
            notify_public_booking($bookingId);
        } catch (Throwable $e) {
            error_log('Anantha mail: booking confirmation could not be queued.');
        }
        if ($portalBooking) {
            $_SESSION['client_booking_notice'] = ['id' => $bookingId, 'reference' => $bookingReference];
            client_redirect('client-dashboard.php#booking-' . $bookingId, 303);
        }
        $eventDateLabel = $requestedDate->format('d F Y');
        $amountLabel = $package['price'] !== null ? 'Rs ' . number_format((float) $package['price'], 2) : 'To be confirmed';
        $message = "Hello Anantha Event Lawns,\n\n"
                 . "I have submitted an enquiry.\n\n"
                 . "Name: {$name}\n"
                 . "Event type: {$eventType}\n"
                 . "Event date: {$eventDateLabel}\n"
                 . "No. of guests: {$guests}\n"
                 . "Amount: {$amountLabel}\n"
                 . "Reference ID: {$bookingReference}\n\n"
                 . "Please share the quotation.";
        $waLink = 'https://wa.me/' . WHATSAPP_NUMBER . '?text=' . rawurlencode($message);
        $_SESSION['availability_submission'] = [
            'reference_id' => $bookingReference,
            'whatsapp_link' => $waLink,
        ];
        redirect(app_url('availability.php') . '#enquiry');
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $bookingReference = '';
        $formError = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'We could not save your enquiry. Please check your details and try again.';
        }
    }
}

$bookedByDate = [];
if ($ready) {
    $start = $month->format('Y-m-01');
    $end = $month->format('Y-m-t');
    $stmt = db()->prepare("SELECT event_date, booking_status, payment_status FROM event_bookings WHERE event_date BETWEEN ? AND ? AND booking_status <> 'cancelled'");
    $stmt->execute([$start, $end]);
    foreach ($stmt->fetchAll() as $row) {
        $bookedByDate[$row['event_date']] = booking_calendar_status($row['booking_status'], $row['payment_status']) === 'booked' ? 'confirmed' : 'hold';
    }
}

$firstDay = $month->modify('first day of this month');
$daysInMonth = (int) $firstDay->format('t');
$startOffset = ((int) $firstDay->format('N')) - 1;
$prevMonth = $month->modify('-1 month');
$nextMonth = $month->modify('+1 month');
$selectedLabel = 'Select an available date';
if ($selectedDate) {
    $selectedObject = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
    if ($selectedObject) {
        $selectedLabel = $selectedObject->format('d M Y');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Check Availability | <?php echo h(SITE_NAME); ?></title>
<?php include __DIR__ . '/includes/brand_icons.php'; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?php if ($success || !$portalBooking): ?>
<link rel="stylesheet" href="<?php echo h(app_url('assets/enquiry-confirmation.css')); ?>">
<?php endif; ?>
<style>
:root{--deep:#142f28;--leaf:#2e6b58;--gold:#d9a050;--paper:#f8f3e8;--ink:#1b2a24;--muted:#65736c;--line:rgba(20,47,40,.14);--cream:#e4dac3;--green:#2e6b58;--yellow:#d9a050;--red:#bd453d;--gray:#918b80;--shadow:0 26px 64px -36px rgba(20,47,40,.62)}
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;font-family:'Inter',sans-serif;background:linear-gradient(180deg,#fffaf0 0,#f8f3e8 62%,#eef5ef 100%);color:var(--ink);overflow-x:hidden}a{text-decoration:none;color:inherit}.container,.wrap{width:min(1180px,calc(100% - 36px));margin:auto}
header{position:fixed;top:0;left:0;right:0;z-index:100;padding:18px 0;transition:background .4s ease,padding .4s ease,box-shadow .4s ease}header.scrolled{background:rgba(23,51,43,.92);backdrop-filter:blur(10px);padding:12px 0;box-shadow:0 10px 30px -20px rgba(0,0,0,.4)}.nav{display:flex;align-items:center;justify-content:space-between;gap:24px}.brand{display:flex;align-items:center;gap:10px}.brand img{height:44px;width:44px;border-radius:50%;object-fit:cover;box-shadow:0 0 0 2px rgba(228,218,195,.28)}.brand span{font-family:'Inter',sans-serif;letter-spacing:.04em;font-size:1.08rem;color:var(--cream)}.nav-links{display:flex;gap:24px;list-style:none;margin:0;padding:0}.nav-links a{color:var(--cream);font-size:.88rem;font-weight:500;position:relative;padding-bottom:4px}.nav-links a:after{content:"";position:absolute;left:0;bottom:0;width:0;height:1px;background:var(--gold);transition:width .3s ease}.nav-links a:hover:after,.nav-links a.active:after{width:100%}.menu-toggle{display:none;width:44px;height:44px;border-radius:50%;border:1px solid rgba(228,218,195,.32);background:rgba(23,51,43,.28);color:var(--cream);cursor:pointer;place-items:center}.menu-toggle span,.menu-toggle span:before,.menu-toggle span:after{display:block;width:19px;height:2px;border-radius:2px;background:currentColor;content:"";transition:transform .3s ease,opacity .3s ease}.menu-toggle span:before{transform:translateY(-7px)}.menu-toggle span:after{transform:translateY(5px)}.menu-toggle.is-open span{background:transparent}.menu-toggle.is-open span:before{transform:translateY(2px) rotate(45deg)}.menu-toggle.is-open span:after{transform:translateY(0) rotate(-45deg)}.menu-close-row{display:none}.menu-close{width:44px;height:44px;border-radius:50%;border:1px solid rgba(228,218,195,.32);background:rgba(255,255,255,.06);color:var(--cream);font-size:1.7rem;line-height:1;cursor:pointer}.nav-backdrop{position:fixed;inset:0;z-index:99;background:rgba(8,28,23,.54);opacity:0;pointer-events:none;transition:opacity .3s ease}.nav-backdrop.open{opacity:1;pointer-events:auto}
.hero{padding:120px 0 30px;background:linear-gradient(90deg,rgba(20,47,40,.9),rgba(20,47,40,.58)),url('<?php echo h(app_url('assets/hero-nature-event-optimized.jpg')); ?>') center/cover;color:#fff}.eyebrow{font-size:.78rem;letter-spacing:.13em;text-transform:uppercase;color:#f1cf8f;font-weight:800}.hero h1{font-family:'Inter',sans-serif;font-size:clamp(2.35rem,5vw,4.5rem);line-height:1;margin:8px 0 12px}.hero p{max-width:620px;color:rgba(255,255,255,.88);line-height:1.7}
.steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:26px;max-width:760px}.step{display:flex;gap:12px;align-items:center;border:1px solid rgba(255,255,255,.2);border-radius:8px;padding:14px;background:rgba(255,255,255,.1);color:#fff}.step strong{font-family:'Inter',sans-serif;color:#f1cf8f}.step span{display:block;font-weight:800}.step small{display:block;color:rgba(255,255,255,.68)}
.screen{padding:30px 0 74px}.flow{display:grid;grid-template-columns:1fr;gap:22px;align-items:start}.panel{background:rgba(255,255,255,.96);border:1px solid rgba(255,255,255,.84);border-radius:8px;box-shadow:var(--shadow);padding:24px}.panel h2{font-family:'Inter',sans-serif;color:var(--deep);font-size:1.7rem;margin:0}.panel p{color:var(--muted);line-height:1.65}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-top:20px}.field-group{grid-column:1/-1;border:1px solid var(--line);border-radius:8px;background:#fffdf8;padding:16px}.field-group-title{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:14px}.field-group-title strong{color:var(--deep);font-family:'Inter',sans-serif;font-size:1.1rem}.field-group-title span{color:var(--muted);font-size:.82rem}.field-group .form-grid{margin-top:0}.field-group label.full{grid-column:auto}.full{grid-column:1/-1}label{display:block;font-size:.78rem;font-weight:800;color:#4f5d56}input,select,textarea{width:100%;margin-top:7px;border:1px solid var(--line);border-radius:8px;background:#fff;color:var(--ink);padding:0 13px;font:inherit}input,select{height:48px}textarea{min-height:96px;padding:12px 13px;resize:vertical}.hint{display:block;font-size:.82rem;color:var(--muted);margin-top:6px}.same-number{display:flex;align-items:center;gap:7px;margin-top:7px;color:var(--muted);font-size:.82rem;font-weight:800}.same-number input{width:auto;height:auto;margin:0}.selected-date{display:flex;justify-content:space-between;gap:14px;align-items:center;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:14px;margin-top:16px}.selected-date strong{color:var(--deep)}.btn{border:0;border-radius:999px;background:var(--deep);color:#fff;padding:12px 18px;font-weight:800;cursor:pointer;display:inline-flex;justify-content:center;align-items:center;text-align:center}.btn.gold{background:var(--gold);color:#25190b}.btn.full{width:100%}.msg{padding:13px 14px;border-radius:8px;margin-top:14px;line-height:1.45}.err{background:#fae2de;color:#9a2f27}.ok{background:#e4f4ec;color:#176244}.terms-check{display:flex;gap:10px;align-items:flex-start}.terms-check input{width:auto;margin-top:4px}.terms-check a{text-decoration:underline;color:var(--deep)}
.side-card{position:sticky;top:96px}.price-box{margin-top:16px;border-radius:8px;background:var(--deep);color:var(--cream);padding:18px}.price-box strong{display:block;color:#fff;font-size:1.15rem}.price-box span{display:block;margin-top:6px;color:rgba(228,218,195,.76);line-height:1.5}.price-value{font-family:'Inter',sans-serif;font-size:2rem;color:#fff;margin-top:12px}.lock{margin-top:12px;color:#f1cf8f;font-weight:800}
.calendar{margin-top:20px;border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff}.cal-head{display:flex;justify-content:space-between;align-items:center;gap:14px;background:var(--deep);color:#fff;padding:18px}.cal-head h2{font-family:'Inter',sans-serif;margin:3px 0 0;font-size:1.9rem}.arrows{display:flex;gap:8px}.arrows a{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;background:rgba(255,255,255,.12);font-size:1.3rem}.cal-body{padding:14px}.week,.days{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:8px}.week{margin-bottom:8px}.week span{text-align:center;font-size:.76rem;font-weight:900;color:#68766f}.day{min-height:76px;border:1px solid var(--line);border-radius:8px;background:#fff;display:flex;flex-direction:column;justify-content:space-between;padding:9px;position:relative}.day.empty{background:transparent;border:0}.day.available{background:#eef8f1;border-color:rgba(46,107,88,.26)}.day.hold,.day.confirmed{background:#fff4d8;color:#6f4b00;border-color:#e6c879}.day.past{background:#f1e5d6;color:#8a7356;border-color:#ddc8ad}.day.selected{outline:4px solid var(--gold);box-shadow:0 0 0 5px rgba(217,160,80,.18),0 18px 30px -24px rgba(20,47,40,.85)}.day.available:hover{transform:translateY(-3px);box-shadow:0 14px 28px -22px rgba(46,107,88,.8)}.day .num{font-weight:900}.day .tag{font-size:.62rem;font-weight:900;text-transform:uppercase}.available .tag{color:var(--green)}.hold .tag,.confirmed .tag{color:#6f4b00}.past .tag{color:#8a7356}.legend{display:flex;flex-wrap:wrap;gap:14px;padding:0 14px 16px;color:#5e6d66;font-size:.9rem}.dot{width:12px;height:12px;border-radius:50%;display:inline-block;margin-right:7px}.green{background:var(--green)}.yellow{background:#d9a050}.red{background:var(--red)}.gray{background:#c9aa84}.calendar-note{padding:0 14px 16px;color:var(--muted);font-size:.9rem}
@media(max-width:980px){.flow{grid-template-columns:1fr}.side-card{position:static}.steps{grid-template-columns:1fr}}@media(max-width:860px){.nav-links{position:fixed;top:0;right:0;z-index:101;height:100vh;width:min(320px,86vw);background:#17332b;flex-direction:column;padding:100px 32px 32px;transform:translateX(100%);transition:transform .4s ease;gap:22px;box-shadow:-24px 0 50px -28px rgba(0,0,0,.65)}.nav-links.open{transform:translateX(0)}.menu-toggle{display:grid}.menu-close-row{display:flex;justify-content:flex-end;position:absolute;top:22px;right:24px}body.menu-open{overflow:hidden}}@media(max-width:640px){.container,.wrap{width:min(100% - 26px,1180px)}.form-grid{grid-template-columns:1fr}.full{grid-column:auto}.hero{padding-top:116px}.day{min-height:58px;padding:6px}.week,.days{gap:5px}.day .tag{display:none}.panel{padding:18px}.cal-head{align-items:flex-start;flex-direction:column}}
	.field-warning{display:none;margin-top:8px;border-radius:8px;padding:10px 12px;font-size:.88rem;line-height:1.45}.field-warning.show{display:block}.field-warning.err{background:#fae2de;color:#9a2f27}.field-warning.ok{background:#e4f4ec;color:#176244}.package-summary{grid-column:1/-1;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:14px;display:block}.package-summary strong{display:block;color:var(--deep)}.package-summary span{display:block;color:var(--muted);font-size:.9rem;margin-top:4px}.discount-line{display:none;color:#176244;font-weight:800;font-size:.88rem;line-height:1.45;margin-top:7px}.discount-line.show{display:block}.venue-facts{display:grid;gap:10px;margin-top:16px}.venue-facts div{border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:12px}.venue-facts strong{display:block;color:var(--deep)}.venue-facts span{display:block;color:var(--muted);font-size:.88rem;margin-top:3px}
		.booking-terms{border:1px solid var(--line);border-radius:8px;background:#fffdf8;padding:10px;display:grid;gap:7px}.booking-terms .field-group-title{margin-bottom:0}.booking-terms .terms-check{display:grid;grid-template-columns:14px minmax(0,1fr);gap:8px;align-items:start;border:1px solid rgba(20,47,40,.1);border-radius:8px;background:#fff;padding:8px 10px;min-height:42px}.booking-terms .terms-check input{width:14px;height:14px;margin:2px 0 0}.booking-terms .terms-check strong{display:block;color:var(--deep);font-size:.82rem;margin-bottom:0}.booking-terms .terms-check span{color:var(--muted);font-size:.82rem;line-height:1.35}.terms-link{width:max-content;color:var(--deep);font-size:.9rem;font-weight:800;text-decoration:underline}
	.reference-check{display:grid;gap:10px;margin-top:16px;border:1px solid var(--line);border-radius:8px;background:#fffdf8;padding:14px}.reference-check .btn{border-radius:8px}.reference-result{display:grid;gap:4px;margin-top:12px;border-radius:8px;padding:12px;line-height:1.45}.reference-result strong{color:var(--deep)}.reference-result span{color:inherit;font-size:.9rem}
	.nav-links a:hover,.nav-links a.active{color:var(--gold);font-weight:800}
/* Wide booking workspace */
.screen{width:min(1540px,calc(100% - 32px));max-width:none}
@media(min-width:1251px){
  .flow{grid-template-columns:1fr;gap:18px}
  .flow>.panel:first-child{padding:28px}
  .field-group:first-child>.form-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
  .field-group:nth-child(2)>.form-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
  .day{min-height:88px}
}
#submitEnquiry{min-height:54px;border-radius:4px;font-size:1rem;letter-spacing:0}
#submitEnquiry:not(:disabled):hover{background:#f1cf8f;transform:translateY(-1px)}
#submitEnquiry:disabled{cursor:not-allowed;opacity:.55}
#enquiry input[data-account-match] { border-color: #648570; box-shadow: 0 0 0 1px #648570; }
@media(max-width:980px){.screen{width:min(100% - 26px,900px)}}
.required-mark{color:var(--red)}
.returning-customer{margin:0 0 16px;padding:12px 14px;border:1px solid #dfdfcf;border-radius:8px;background:#fbfaf5}.returning-customer summary{cursor:pointer;color:var(--deep);font-size:14px;font-weight:600}.returning-customer p{font-size:13px;margin:10px 0;color:var(--muted)}.returning-lookup-row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:start}.returning-lookup-row .btn{margin-top:25px;min-height:48px}.returning-customer #returningStatus:empty{display:none}.returning-customer #returningStatus{color:#176244}.returning-customer input[aria-invalid=true]{border-color:#c44d43}@media(max-width:560px){.returning-lookup-row{grid-template-columns:1fr}.returning-lookup-row .btn{margin-top:0;width:100%}}
</style>
</head>
<body>
<?php $publicHeaderActive = 'availability'; $publicHeaderHome = false; include __DIR__ . '/includes/public_header.php'; ?>

<section class="hero">
  <div class="wrap">
    <div class="eyebrow">Enquire</div>
    <h1>Check availability</h1>
    <p><?= $portalBooking ? 'Choose your event date and package to request a booking.' : 'One form. Pricing appears once your mobile number is verified.' ?></p>
  </div>
</section>

<main class="wrap screen">
  <?php if (!$ready): ?><div class="msg err">Online bookings are temporarily unavailable. Please try again later.</div><?php endif; ?>
  <section class="flow">
    <div class="panel">
      <?php if ($portalBooking): ?><p><a href="<?= h(app_url('client-dashboard.php')) ?>">Back to my bookings</a></p><?php endif; ?>
      <h2>Your enquiry</h2>
      <?php if ($formError && !in_array(true, $accountMatches, true)): ?><div class="msg err"><?php echo h($formError); ?></div><?php endif; ?>
      <?php if ($success): ?>
        <button type="button" class="enquiry-confirmation-reopen" id="enquiryConfirmationReopen" aria-haspopup="dialog" aria-controls="enquiryConfirmation" hidden>View your enquiry confirmation</button>
        <dialog open class="enquiry-confirmation" id="enquiryConfirmation" aria-labelledby="enquiryConfirmationTitle"<?php if ($waLink): ?> aria-describedby="enquiryConfirmationDescription"<?php endif; ?>>
          <form method="dialog" class="enquiry-confirmation-card">
            <button type="submit" class="enquiry-confirmation-close" aria-label="Close enquiry confirmation"><span aria-hidden="true">&times;</span></button>
            <span class="enquiry-confirmation-check" aria-hidden="true"></span>
            <h2 id="enquiryConfirmationTitle" tabindex="-1">Enquiry submitted!</h2>
            <?php if ($savedReference !== ''): ?>
              <div class="enquiry-confirmation-reference">
                <span>Reference ID</span>
                <strong><?php echo h($savedReference); ?></strong>
              </div>
            <?php endif; ?>
            <?php if ($waLink): ?>
              <p id="enquiryConfirmationDescription">Share your reference on WhatsApp to receive your quotation.</p>
            <?php endif; ?>
            <div class="enquiry-confirmation-actions">
              <?php if ($waLink): ?>
                <a class="enquiry-confirmation-whatsapp" href="<?php echo h($waLink); ?>" target="_blank" rel="noopener">Share on WhatsApp</a>
              <?php endif; ?>
              <button type="submit" class="enquiry-confirmation-done">Done</button>
            </div>
          </form>
        </dialog>
        <script>
          (() => {
            const dialog = document.getElementById('enquiryConfirmation');
            if (typeof dialog.showModal !== 'function') return;
            const reopen = document.getElementById('enquiryConfirmationReopen');
            const title = document.getElementById('enquiryConfirmationTitle');
            const openConfirmation = () => {
              dialog.showModal();
              title.focus();
            };
            reopen.addEventListener('click', openConfirmation);
            dialog.addEventListener('close', () => reopen.focus());
            dialog.removeAttribute('open');
            reopen.hidden = false;
            openConfirmation();
          })();
        </script>
      <?php endif; ?>

      <form method="POST" action="#enquiry" id="enquiry" enctype="multipart/form-data">
	        <input type="hidden" name="customer_token" value="<?php echo h($portalBooking ? client_csrf_token() : referral_csrf_token()); ?>">
	        <input type="hidden" name="event_date" id="eventDate" value="<?php echo h($selectedDate); ?>">
	        <div class="form-grid">
	          <div class="field-group">
	            <div class="field-group-title"><strong>Event details</strong><span>Date, occasion, guests and package.</span></div>
	            <div class="form-grid">
			              <label class="full">Event date <span class="required-mark" aria-hidden="true">*</span><input type="date" name="event_date_visible" id="eventDateVisible" required min="<?php echo h($today->format('Y-m-d')); ?>" value="<?php echo h($selectedDate); ?>" aria-describedby="eventDateHint eventDateWarning"><span class="hint" id="eventDateHint">Choose a date, or pick one from the month below.</span><span class="field-warning err" id="eventDateWarning" aria-live="polite"></span></label>
	              <label>Occasion <span class="required-mark" aria-hidden="true">*</span><select name="event_type" required><option value="">Select an occasion</option><?php foreach ($occasionOptions as $type): ?><option value="<?php echo h($type); ?>" <?php echo $eventType === $type ? 'selected' : ''; ?>><?php echo h($type); ?></option><?php endforeach; ?></select></label>
		              <label>Expected guests <span class="required-mark" aria-hidden="true">*</span><input type="number" min="1" max="<?php echo (int) $maxCapacity; ?>" name="guests" id="guestInput" required value="<?php echo h($guests); ?>" placeholder="300"><span class="hint">Maximum <?php echo (int) $maxCapacity; ?> guests allowed.</span><span class="field-warning err" id="guestWarning"></span></label>
                  <label>Package <span class="required-mark" aria-hidden="true">*</span>
                    <select name="package_id" id="packageSelect" required>
                      <option value="">Auto selected by guests</option>
                      <?php foreach ($packages as $package): ?>
                        <?php
                          $rule = $packageRules[(int) $package['id']];
                          $label = $package['package_name'] . ' - ' . $package['guest_range'];
                          if ($portalBooking && $package['price'] !== null) {
                              $label .= ' - Rs ' . number_format((float) $package['price'], 2);
                          }
                        ?>
                        <option value="<?= (int) $package['id'] ?>" data-min="<?= (int) $rule['min'] ?>" data-max="<?= (int) $rule['max'] ?>" <?= $packageId === (int) $package['id'] ? 'selected' : '' ?>><?= h($label) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <span class="hint">This updates automatically from guest count.</span>
                    <span class="field-warning err" id="packageWarning"></span>
                  </label>
		            </div>
	          </div>
	          <div class="field-group">
	            <div class="field-group-title"><strong>Contact details</strong><span>We use this to call and verify on WhatsApp.</span></div>
	            <div class="form-grid">
		              <label>Mobile number <span class="required-mark" aria-hidden="true">*</span><input type="tel" name="phone" id="phoneInput" required inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="tel" value="<?php echo h($phone); ?>" placeholder="10-digit mobile" <?= $portalBooking ? 'readonly' : '' ?> <?= $accountMatches['phone'] ? 'data-account-match aria-invalid="true" aria-describedby="existingAccountTitle"' : '' ?>><span class="field-warning err" id="contactWarning"></span></label>
			              <label>Full name <span class="required-mark" aria-hidden="true">*</span><input name="name" required value="<?php echo h($name); ?>" placeholder="Please enter full name"></label>
					              <label>WhatsApp number (optional)<input type="tel" name="whatsapp_number" id="whatsappInput" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="tel" value="<?php echo h($whatsapp); ?>" placeholder="WhatsApp number"><span class="same-number"><input type="checkbox" id="sameAsMobile"> Same as mobile number</span><span class="field-warning err" id="whatsappWarning"></span></label>
              <label>Email <span class="required-mark" aria-hidden="true">*</span><input type="email" name="email" id="emailInput" required autocomplete="email" value="<?php echo h($email); ?>" placeholder="name@example.com" <?= $accountMatches['email'] ? 'data-account-match aria-invalid="true" aria-describedby="existingAccountTitle"' : '' ?>><span class="field-warning err" id="emailWarning"></span></label>
              <?php if (!$portalBooking): ?>
                <button type="button" class="enquiry-confirmation-reopen existing-account-reopen" id="existingAccountReopen" aria-haspopup="dialog" aria-controls="existingAccount" hidden>View login options</button>
              <?php endif; ?>
              <label>Date of birth (optional)<input type="date" name="date_of_birth" autocomplete="bday" max="<?= h(latest_date_of_birth()) ?>" value="<?= h($dateOfBirth) ?>"></label>
              <label>Occupation<input name="occupation" value="<?php echo h($occupation); ?>" placeholder="Occupation"></label>
              <label>Where did you hear about us?<select name="lead_source"><option value="">Please select</option><?php foreach ($leadSourceOptions as $source): ?><option value="<?php echo h($source); ?>" <?php echo $leadSource === $source ? 'selected' : ''; ?>><?php echo h($source); ?></option><?php endforeach; ?></select></label>
			              <div class="pin-code-field">
			                <label>PIN code <span class="required-mark" aria-hidden="true">*</span><input type="tel" name="pin_code" id="pinCode" data-pin-lookup="<?php echo h(app_url('api/pincode.php')); ?>" aria-describedby="pinHint" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" value="<?php echo h($pin); ?>" placeholder="Please enter PIN code"></label>
			                <span class="hint" id="pinHint" role="status">Enter 6 digits to look up your area.</span>
			                <button type="button" class="pin-area-link" data-choose-pin-area aria-haspopup="dialog" aria-controls="pinAreaPicker" hidden>Choose an area</button>
			              </div>
		              <label>Area<input name="area_from" id="areaFrom" value="<?php echo h($area); ?>" placeholder="Kommadi"></label>
			              <label>City / district<input name="city_district" id="cityDistrict" value="<?php echo h($city); ?>" placeholder="Visakhapatnam"></label>
			              <label>State<input name="client_state" id="clientState" value="<?php echo h($state); ?>" placeholder="Andhra Pradesh"></label>
                  <?php if (!$portalBooking): ?>
				              <label class="full">Referral code / member phone<input name="referred_by_reference" value="<?php echo h($referralField); ?>" placeholder="Please enter referral code or member phone"><span class="hint">Optional. Enter a current referral code or member phone<?php echo $referralEligibilityDays > 0 ? ' within ' . (int) $referralEligibilityDays . ' days of their event' : ''; ?>.</span></label>
                  <?php endif; ?>
		            </div>
	          </div>
	          <label class="full">Anything else we should know?<textarea name="note" rows="4" placeholder="Timing, rituals, food counters, decor notes"><?php echo h($note); ?></textarea></label>
			          <div class="full booking-terms">
			            <?php foreach ($bookingRequiredTerms as $term): ?>
		              <label class="terms-check">
		                <input type="checkbox" name="accept_terms[]" value="<?php echo (int) $term['id']; ?>" required <?php echo in_array((int) $term['id'], $acceptedTermIds, true) ? 'checked' : ''; ?>>
			                <span><?php echo h($term['term_text']); ?> <span class="required-mark" aria-hidden="true">*</span></span>
		              </label>
		            <?php endforeach; ?>
		            <a class="terms-link" href="<?php echo h(app_url('terms.php', '')); ?>" target="_blank" rel="noopener">View full terms and conditions</a>
		          </div>
		        </div>

        <div class="calendar">
          <div class="cal-head">
            <div><div class="eyebrow">Event date</div><h2><?php echo h($firstDay->format('F Y')); ?></h2></div>
            <div class="arrows">
              <?php if ($prevMonth >= $minMonth): ?><a href="?<?= h($portalQuery) ?>month=<?php echo h($prevMonth->format('Y-m')); ?>">&lsaquo;</a><?php endif; ?>
              <a href="?<?= h($portalQuery) ?>month=<?php echo h($nextMonth->format('Y-m')); ?>">&rsaquo;</a>
            </div>
          </div>
          <div class="cal-body">
            <div class="week"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>
            <div class="days">
              <?php for ($i = 0; $i < $startOffset; $i++): ?><span class="day empty"></span><?php endfor; ?>
              <?php for ($day = 1; $day <= $daysInMonth; $day++): ?>
                <?php
                  $date = $firstDay->setDate((int) $firstDay->format('Y'), (int) $firstDay->format('m'), $day);
                  $dateValue = $date->format('Y-m-d');
                  $isPast = $date < $today;
                  $bookedStatus = $bookedByDate[$dateValue] ?? '';
                  $class = $isPast ? 'past' : ($bookedStatus ?: 'available');
                  $label = $isPast ? 'Blocked' : ($bookedStatus === 'confirmed' ? 'Booked' : ($bookedStatus === 'hold' ? 'On hold' : 'Available'));
                ?>
                <?php if ($class === 'available'): ?>
                  <a class="day available<?php echo $selectedDate === $dateValue ? ' selected' : ''; ?>" data-date="<?php echo h($dateValue); ?>" href="?<?= h($portalQuery) ?>month=<?php echo h($month->format('Y-m')); ?>&date=<?php echo h($dateValue); ?>#enquiry"><span class="num"><?php echo $day; ?></span><span class="tag">Available</span></a>
                <?php else: ?>
                  <span class="day <?php echo h($class); ?>"><span class="num"><?php echo $day; ?></span><span class="tag"><?php echo h($label); ?></span></span>
                <?php endif; ?>
              <?php endfor; ?>
            </div>
          </div>
          <div class="legend"><span><i class="dot green"></i>Available</span><span><i class="dot yellow"></i>Booked</span><span><i class="dot yellow"></i>On hold</span><span><i class="dot gray"></i>Past / blocked</span></div>
          <div class="calendar-note">One event is held per day, so a booking holds the whole date.</div>
        </div>

        <div class="selected-date"><span id="selectedDateLabel"><?php echo h($selectedLabel); ?></span><strong id="selectedDateState"><?php echo $selectedDate ? 'Selected' : 'Select an available date to continue'; ?></strong></div>
        <p style="margin-top:18px"><button class="btn gold full" id="submitEnquiry" type="submit" name="enquire" value="1" <?php echo !$ready || !$selectedDate ? 'disabled' : ''; ?>><?= $portalBooking ? 'Request booking' : 'Submit Enquiry' ?></button></p>
      </form>
      <?php if (!$portalBooking): ?>
        <dialog class="enquiry-confirmation existing-account" id="existingAccount" aria-labelledby="existingAccountTitle" aria-describedby="existingAccountDescription">
          <form method="dialog">
            <button type="submit" class="enquiry-confirmation-close" aria-label="Close account notice"><span aria-hidden="true">&times;</span></button>
            <div class="existing-account-content">
              <span class="existing-account-icon" aria-hidden="true"></span>
              <h2 id="existingAccountTitle">Your account already exists</h2>
              <p id="existingAccountDescription">Sign in with the mobile number from your previous booking to book another event.</p>
            </div>
            <div class="existing-account-actions">
              <a class="existing-account-login" href="<?= h(app_url('client-login.php')) ?>" autofocus>Login <span aria-hidden="true">&rarr;</span></a>
              <button type="submit" class="enquiry-confirmation-done" value="edit">Edit contact details</button>
            </div>
          </form>
        </dialog>
        <?php if (in_array(true, $accountMatches, true)): ?>
          <noscript><p class="msg err">Your account already exists. <a href="<?= h(app_url('client-login.php')) ?>">Login</a> with the mobile number from your previous booking.</p></noscript>
        <?php endif; ?>
      <?php endif; ?>
    </div>
	  </section>
</main>
<?php include __DIR__ . '/includes/public_footer.php'; ?>
<?php include __DIR__ . '/includes/pin-area-picker.php'; ?>
<?php include __DIR__ . '/includes/chatbot.php'; ?>

<script>
  const header = document.getElementById('siteHeader');
  window.addEventListener('scroll', () => header.classList.toggle('scrolled', window.scrollY > 40));
  const menuToggle = document.getElementById('menuToggle');
  const menuClose = document.getElementById('menuClose');
  const navLinks = document.getElementById('navLinks');
  const navBackdrop = document.getElementById('navBackdrop');
  const setMenuOpen = (isOpen) => {
    navLinks.classList.toggle('open', isOpen);
    navBackdrop.classList.toggle('open', isOpen);
    menuToggle.classList.toggle('is-open', isOpen);
    menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    document.body.classList.toggle('menu-open', isOpen);
  };
  menuToggle.addEventListener('click', () => setMenuOpen(!navLinks.classList.contains('open')));
  menuClose.addEventListener('click', () => setMenuOpen(false));
  navBackdrop.addEventListener('click', () => setMenuOpen(false));
  navLinks.querySelectorAll('a').forEach(a => a.addEventListener('click', () => setMenuOpen(false)));

  const eventDate = document.getElementById('eventDate');
  const eventDateVisible = document.getElementById('eventDateVisible');
  const eventDateHint = document.getElementById('eventDateHint');
  const eventDateWarning = document.getElementById('eventDateWarning');
  const selectedDateLabel = document.getElementById('selectedDateLabel');
  const selectedDateState = document.getElementById('selectedDateState');
	  const submitEnquiry = document.getElementById('submitEnquiry');
  const existingAccount = document.getElementById('existingAccount');
  const existingAccountReopen = document.getElementById('existingAccountReopen');
  const hasAccountMatch = () => Boolean(document.querySelector('#enquiry [data-account-match]'));
	  const requiredTerms = Array.from(document.querySelectorAll('input[name="accept_terms[]"]'));
		  let displayedMonth = '<?php echo h($month->format('Y-m')); ?>';
	  const availabilityReady = <?php echo $ready ? 'true' : 'false'; ?>;
  const calendarQuery = <?= json_encode($portalQuery) ?>;
	  const termsAccepted = () => requiredTerms.length === 0 || requiredTerms.every(term => term.checked);
  const updateSubmitState = () => {
    submitEnquiry.disabled = !availabilityReady || !eventDate.value || !termsAccepted()
      || hasAccountMatch();
  };
  const setEventDateWarning = (message = '') => {
    eventDateWarning.textContent = message;
    eventDateWarning.classList.toggle('show', message !== '');
  };
  let calendarRequest;
  const clearSelectedDate = (message = 'Select an available date to continue', showWarning = false) => {
    eventDate.value = '';
    document.querySelectorAll('.day.available.selected').forEach(day => day.classList.remove('selected'));
	    selectedDateLabel.textContent = 'Select an available date';
	    selectedDateState.textContent = message;
	    setEventDateWarning(showWarning ? message : '');
		    updateSubmitState();
	  };
	  const selectEventDate = (value, updateUrl = true) => {
    const calendarDay = document.querySelector('.day.available[data-date="' + value + '"]');
	    if (!calendarDay) {
	      clearSelectedDate('This date is blocked, on hold or booked', true);
	      eventDateHint.textContent = 'Choose a green available date from the calendar.';
	      setEventDateWarning('Please choose an available date shown in the calendar.');
	      return false;
	    }
    eventDate.value = value;
    eventDateVisible.value = value;
    document.querySelectorAll('.day.available.selected').forEach(day => day.classList.remove('selected'));
    calendarDay.classList.add('selected');
    const date = new Date(value + 'T00:00:00');
    selectedDateLabel.textContent = date.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
	    selectedDateState.textContent = 'Selected';
	    eventDateHint.textContent = 'This date is selected in the calendar below.';
	    setEventDateWarning('');
		    updateSubmitState();
    if (updateUrl) history.replaceState(null, '', '?' + calendarQuery + 'month=' + displayedMonth + '&date=' + value + '#enquiry');
    return true;
	  };
  const loadAvailabilityCalendar = async (month, requestedDate = '') => {
    calendarRequest?.abort();
    const request = new AbortController();
    calendarRequest = request;
    const url = '?' + calendarQuery + 'month=' + encodeURIComponent(month) + '#enquiry';
    eventDateHint.textContent = 'Checking availability…';
    setEventDateWarning('');
    try {
      const response = await fetch(url, { cache: 'no-store', signal: request.signal, headers: { 'X-Requested-With': 'fetch' } });
      if (!response.ok) throw new Error('Calendar could not be loaded');
      const nextCalendar = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('.calendar');
      if (!nextCalendar) throw new Error('Calendar markup missing');
      if (request.signal.aborted || (requestedDate && requestedDate !== eventDateVisible.value)) return;

      document.querySelector('.calendar').replaceWith(nextCalendar);
      displayedMonth = month;
      history.replaceState(null, '', url);
      if (requestedDate) selectEventDate(requestedDate);
      else if (eventDate.value.slice(0, 7) === month) selectEventDate(eventDate.value);
      else {
        clearSelectedDate();
        eventDateHint.textContent = 'Choose a date, or pick one from the month below.';
      }
    } catch (error) {
      if (request.signal.aborted) return;
      eventDateHint.textContent = 'The calendar could not be loaded.';
      setEventDateWarning('Please try checking the date again.');
    } finally {
      if (calendarRequest === request) calendarRequest = null;
    }
  };
  document.addEventListener('click', (event) => {
    const day = event.target.closest('.day.available[data-date]');
    const monthLink = event.target.closest('.cal-head .arrows a');
    if (day) {
      event.preventDefault();
      calendarRequest?.abort();
      selectEventDate(day.dataset.date);
    } else if (monthLink) {
      event.preventDefault();
      loadAvailabilityCalendar(new URL(monthLink.href).searchParams.get('month'));
    }
  });
  requiredTerms.forEach(term => term.addEventListener('change', updateSubmitState));
  const checkTypedEventDate = (keyboard = false) => {
    calendarRequest?.abort();
    const value = eventDateVisible.value;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
      clearSelectedDate(keyboard || value ? 'Please enter a complete event date.' : undefined, keyboard || Boolean(value));
      eventDateHint.textContent = 'Choose a date, or pick one from the month below.';
      return;
    }
    if (value < eventDateVisible.min) {
      clearSelectedDate('Please choose today or a future date.', true);
      eventDateHint.textContent = 'Choose an upcoming date from the calendar.';
      return;
    }
    const chosenMonth = value.slice(0, 7);
    if (chosenMonth !== displayedMonth) {
      clearSelectedDate('Checking availability');
      loadAvailabilityCalendar(chosenMonth, value);
      return;
    }
    selectEventDate(value);
  };
  eventDateVisible.addEventListener('input', () => {
    if (eventDate.value && eventDateVisible.value !== eventDate.value) clearSelectedDate();
  });
  eventDateVisible.addEventListener('change', () => checkTypedEventDate());
  eventDateVisible.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || event.isComposing) return;
    event.preventDefault();
    if (!event.repeat) checkTypedEventDate(true);
  });
	  if (eventDate.value && eventDate.value.slice(0, 7) === displayedMonth) selectEventDate(eventDate.value, false);
	  updateSubmitState();

	  const packageSelect = document.getElementById('packageSelect');
	  const guestInput = document.getElementById('guestInput');
	  const maxCapacity = <?php echo (int) $maxCapacity; ?>;
  const guestWarning = document.getElementById('guestWarning');
	  const packageWarning = document.getElementById('packageWarning');
		  const paintPackage = () => {};
  const setWarning = (node, text, type = 'err') => {
    node.textContent = text;
    node.classList.remove('err', 'ok', 'show');
    if (text) node.classList.add(type, 'show');
  };
  const choosePackageByGuests = () => {
    const guests = Number(guestInput.value || 0);
    setWarning(guestWarning, '');
    setWarning(packageWarning, '');
    if (!guests) {
      if (!calendarQuery) packageSelect.value = '';
      paintPackage();
      return;
    }
	    if (guests > maxCapacity) {
	      packageSelect.value = '';
	      setWarning(guestWarning, 'Maximum capacity is ' + maxCapacity + ' guests. Please enter ' + maxCapacity + ' or less.');
      setWarning(packageWarning, 'You are out of the venue package limit.');
      paintPackage();
      return;
    }
    const selected = packageSelect.selectedOptions[0];
    if (calendarQuery && selected?.value && guests >= Number(selected.dataset.min) && guests <= Number(selected.dataset.max)) {
      validateManualPackage();
      return;
    }
    let matched = null;
    Array.from(packageSelect.options).forEach((option) => {
      if (!option.value) return;
      const min = Number(option.dataset.min || 0);
      const max = Number(option.dataset.max || 0);
      if (guests >= min && guests <= max) {
        const matchedMin = matched ? Number(matched.dataset.min || 0) : 0;
        const matchedMax = matched ? Number(matched.dataset.max || 0) : 0;
        if (!matched || (guests === min && min > matchedMin) || (guests !== min && max < matchedMax) || (max === matchedMax && min > matchedMin)) {
          matched = option;
        }
      }
    });
    if (matched) {
      packageSelect.value = matched.value;
      setWarning(packageWarning, 'Package selected for ' + guests + ' guests.', 'ok');
    } else {
      packageSelect.value = '';
      setWarning(packageWarning, 'No package found for this guest count. Please contact us.');
    }
    paintPackage();
  };
  const validateManualPackage = () => {
    const guests = Number(guestInput.value || 0);
    const option = packageSelect.options[packageSelect.selectedIndex];
    setWarning(packageWarning, '');
    if (!guests || !option || !option.value) {
      paintPackage();
      return;
    }
    const min = Number(option.dataset.min || 0);
    const max = Number(option.dataset.max || 0);
    if (guests < min || guests > max) {
      setWarning(packageWarning, 'This package is for ' + min + ' to ' + max + ' guests. Please select the suggested package.');
    } else {
      setWarning(packageWarning, 'Package selected for ' + guests + ' guests.', 'ok');
    }
    paintPackage();
  };
	  guestInput.addEventListener('input', choosePackageByGuests);
	  packageSelect.addEventListener('change', validateManualPackage);
	  choosePackageByGuests();

		  const phoneInput = document.getElementById('phoneInput');
		  const whatsappInput = document.getElementById('whatsappInput');
		  const emailInput = document.getElementById('emailInput');
		  const contactWarning = document.getElementById('contactWarning');
		  const whatsappWarning = document.getElementById('whatsappWarning');
		  const emailWarning = document.getElementById('emailWarning');
		  const sameAsMobile = document.getElementById('sameAsMobile');
	  const keepDigitsOnly = (input, maxLength = 10) => {
	    if (!input) return;
	    input.value = input.value.replace(/\D+/g, '').slice(0, maxLength);
	  };
	  const syncWhatsappFromMobile = () => {
	    keepDigitsOnly(phoneInput);
	    if (sameAsMobile && sameAsMobile.checked) {
	      whatsappInput.value = phoneInput.value;
	    }
	  };
	  phoneInput.addEventListener('input', syncWhatsappFromMobile);
	  whatsappInput.addEventListener('input', () => {
	    keepDigitsOnly(whatsappInput);
	    if (sameAsMobile && whatsappInput.value !== phoneInput.value) {
	      sameAsMobile.checked = false;
	    }
	  });
		  if (sameAsMobile) {
		    sameAsMobile.addEventListener('change', () => {
		      if (sameAsMobile.checked) {
		        keepDigitsOnly(phoneInput);
		        whatsappInput.value = phoneInput.value;
		      }
		    });
		  }
			  if (phoneInput && whatsappInput && emailInput && contactWarning && whatsappWarning && emailWarning) {
			    let contactCheckTimer = 0;
			    let contactCheckRun = 0;
			    const setFieldWarning = (element, input, message = '') => {
			      element.textContent = message;
			      element.classList.toggle('show', Boolean(message));
			      input.setCustomValidity(message);
			    };
			    const setContactWarnings = (fields = {}) => {
			      setFieldWarning(contactWarning, phoneInput, fields.phone || '');
			      setFieldWarning(whatsappWarning, whatsappInput, fields.whatsapp_number || '');
			      setFieldWarning(emailWarning, emailInput, fields.email || '');
			    };
			    const checkDuplicateContact = async () => {
		      const run = ++contactCheckRun;
		      const phone = phoneInput.value.trim();
		      const whatsapp = whatsappInput.value.trim();
			      const email = emailInput.value.trim();
              const completePhone = /^[0-9]{10}$/.test(phone);
              const completeEmail = /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email);
              const completeWhatsApp = /^[0-9]{10}$/.test(whatsapp);
              if ((!existingAccount && !eventDate.value) || (!completePhone && !completeEmail && !completeWhatsApp)) {
                setContactWarnings();
                return;
              }
              const params = new URLSearchParams({
                phone: completePhone ? phone : '',
                whatsapp_number: completeWhatsApp ? whatsapp : '',
                email: completeEmail ? email : '',
                event_date: eventDate.value
              });
              const endpoint = <?= json_encode(app_url('api/contact-check.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
              try {
                let response;
                if (existingAccount) {
                  params.set('check', 'client-account');
                  params.set('customer_token', document.querySelector('#enquiry [name="customer_token"]').value);
                  response = await fetch(endpoint, { method: 'POST', body: params });
                } else {
                  response = await fetch(endpoint + '?' + params.toString());
                }
                if (!response.ok) return;
                const data = await response.json();
                if (run !== contactCheckRun) return;
                setContactWarnings(data.fields || {});
                if (existingAccount) setAccountMatches(data.account_matches || {});
              } catch {
                // The server checks the contact again when the form is submitted.
              }
		    };
            const setAccountMatch = (input, matched) => {
                input.toggleAttribute('data-account-match', matched);
                if (matched) {
                    input.setAttribute('aria-invalid', 'true');
                    input.setAttribute('aria-describedby', 'existingAccountTitle');
                } else {
                    input.removeAttribute('aria-invalid');
                    input.removeAttribute('aria-describedby');
                }
            };
            const openAccountNotice = () => {
                if (existingAccount.open) return;
                existingAccount.returnValue = '';
                existingAccount.showModal();
            };
            const updateAccountNotice = (open = false) => {
                const matched = hasAccountMatch();
                existingAccountReopen.hidden = !matched;
                if (!matched && existingAccount.open) existingAccount.close();
                if (matched && open) openAccountNotice();
                updateSubmitState();
            };
            const setAccountMatches = (matches) => {
                const newMatch = (matches.phone && !phoneInput.hasAttribute('data-account-match'))
                    || (matches.email && !emailInput.hasAttribute('data-account-match'));
                setAccountMatch(phoneInput, Boolean(matches.phone));
                setAccountMatch(emailInput, Boolean(matches.email));
                updateAccountNotice(newMatch);
            };
		    const scheduleContactCheck = () => {
              contactCheckRun++;
		      clearTimeout(contactCheckTimer);
		      contactCheckTimer = setTimeout(checkDuplicateContact, 260);
		    };
            if (existingAccount) {
                existingAccountReopen.addEventListener('click', openAccountNotice);
                existingAccount.addEventListener('close', () => {
                    if (existingAccount.returnValue === 'edit') {
                        document.querySelector('#enquiry [data-account-match]')?.focus();
                    }
                });
                for (const input of [phoneInput, emailInput]) {
                    input.addEventListener('input', () => {
                        setAccountMatch(input, false);
                        updateAccountNotice();
                    });
                }
                updateAccountNotice(true);
            }
		    phoneInput.addEventListener('input', scheduleContactCheck);
		    whatsappInput.addEventListener('input', scheduleContactCheck);
		    emailInput.addEventListener('input', scheduleContactCheck);
		    emailInput.addEventListener('change', scheduleContactCheck);
            document.addEventListener('click', (event) => {
                if (event.target.closest('.day.available')) scheduleContactCheck();
            });
            sameAsMobile?.addEventListener('change', scheduleContactCheck);
            eventDateVisible.addEventListener('change', scheduleContactCheck);
		    scheduleContactCheck();
		  }
</script>
</body>
</html>



