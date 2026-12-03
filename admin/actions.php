<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/booking_occasions.php';
$staff = require_staff();
if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'){
    if (isset($staff['permissions'])) redirect('employee-profile.php');
    set_flash('error','Please use an admin form to make changes.');redirect('dashboard.php');
}
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if (isset($staff['permissions']) && !employee_can_submit($staff, $action, $_POST)) {
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['ok' => false, 'error' => 'You do not have permission for this change.']);
        exit;
    }
    staff_forbidden();
}

if (!db_ready()) {
    set_flash('error', 'Database is not ready. Import database.sql first.');
    redirect('dashboard.php');
}
ensure_payment_verification_schema();
ensure_booking_enquiry_schema();
ensure_package_schema();
ensure_gallery_category_schema();
ensure_blog_images_schema();
ensure_event_inspection_schema();
ensure_rate_card_schema();
ensure_referral_schema();
ensure_pricing_history_schema();
ensure_booking_review_schema();
ensure_customer_wallet_schema();

$back=is_string($_POST['back'] ?? null)?$_POST['back']:'dashboard.php';
$back=preg_match('/[\x00-\x1f\x7f]/',$back)?app_url('dashboard.php','admin'):app_url($back,'admin');
if(parse_url($back,PHP_URL_HOST)!==null||!str_starts_with($back,app_url('admin/','')))$back=app_url('dashboard.php','admin');
$mailContext = mail_capture_action((string)$action, $_POST);
$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$bulkJson = $action === 'save_packages_bulk' && $wantsJson;
$reviewRequestJson = $action === 'request_booking_review' && $wantsJson;
$actionError='';
$paymentOperation = match ($action) {
    'save_payment_tab' => ($_POST['save_pricing'] ?? '') === '1' ? 'save pricing' : 'record the payment',
    'add_payment' => 'record the payment',
    'update_payment' => 'update payment verification',
    'record_refund' => 'record the refund',
    'add_penalty' => 'add the charge',
    'update_penalty' => 'update the charge',
    'delete_penalty' => 'remove the charge',
    'add_consumed_item' => 'add the consumed item',
    'update_consumed_item' => 'update the consumed item',
    'delete_consumed_item' => 'remove the consumed item',
    'credit_customer_wallet' => 'credit the customer wallet',
    default => null,
};

function save_admin_list_order(string $list, array $submittedKeys): void
{
    [$table, $keyColumn, $sort] = match ($list) {
        'terms' => ['site_terms', 'id', 'display_order, id'],
        'rates' => ['rate_card_settings', 'setting_key', 'display_order, label, setting_key'],
    };

    $currentKeys = db()->query("SELECT $keyColumn FROM $table ORDER BY $sort FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
    $selected = array_fill_keys($submittedKeys, true);
    if (count(array_intersect_key(array_fill_keys($currentKeys, true), $selected)) !== count($submittedKeys)) {
        throw new RuntimeException('This list has changed. Refresh the page and reorder the rows again.');
    }

    // Replace only the slots occupied by submitted rows, including when the list is filtered.
    $update = db()->prepare("UPDATE $table SET display_order=? WHERE $keyColumn=?");
    $next = 0;
    foreach ($currentKeys as $position => $key) {
        $update->execute([$position + 1, isset($selected[$key]) ? $submittedKeys[$next++] : $key]);
    }
}

function validate_payment_schedule_rate(string $key, float $value): void
{
    if ($key === 'advance_percent' && $value > 100) {
        throw new RuntimeException('First payment must be between 0% and 100%.');
    }
    if ($key === 'convenience_fee_percent' && $value > 100) {
        throw new RuntimeException('Full payment convenience fee must be between 0% and 100%.');
    }
    if ($key === 'balance_due_days' && (floor($value) !== $value || $value > 365)) {
        throw new RuntimeException('Remaining payment days must be a whole number from 0 to 365.');
    }
}

try {
    require_referral_csrf();
    validate_admin_required_spacing((string)$action, $_POST);
    if (in_array($action, ['save_booking_details', 'add_booking'], true)) {
        $dateOfBirth = normalize_date_of_birth($_POST['date_of_birth'] ?? null);
    }
    if (in_array($action, ['save_lead', 'delete_lead', 'import_leads', 'update_lead_status', 'update_lead_followup', 'convert_lead_to_booking'], true)) ensure_leads_schema();
    if (in_array($action, ['save_term', 'save_terms_bulk', 'delete_term'], true)) ensure_terms_schema();
    if (in_array($action, ['save_booking_details', 'save_lead'], true) && ($_POST['event_type_choice'] ?? '') === '__other__') {
        ensure_booking_occasion_schema();
    }
    $referralTransaction = in_array($action, ['save_booking_details','save_referral','add_booking','quick_update_booking_status','update_booking','replace_referral_code','save_referral_settings','save_rate_setting','save_rate_settings_bulk','delete_rate_setting','save_terms_bulk','import_leads','convert_lead_to_booking'], true);
    $leadTransaction = in_array($action, ['save_lead','delete_lead','update_lead_status','update_lead_followup'], true);
    if ($referralTransaction || $leadTransaction) {
        db()->beginTransaction();
        if ($referralTransaction) db()->query("SELECT setting_key FROM rate_card_settings WHERE setting_key='referral_code_usage_limit' FOR UPDATE")->fetch();
    }
    if(in_array($action,['save_booking_details','add_booking','quick_update_booking_status','update_booking'],true))validate_admin_booking_request($_POST);
    $chargeActions = ['add_penalty', 'update_penalty', 'delete_penalty',
        'add_consumed_item', 'update_consumed_item', 'delete_consumed_item'];
    if (in_array($action, ['save_payment_tab','add_payment','update_payment','record_refund'], true)
        || in_array($action, $chargeActions, true)) {
        db()->beginTransaction();
        $paymentBookingId=(int)($_POST['booking_id'] ?? 0);
        if ($action==='update_payment') {
            $lookup=db()->prepare('SELECT booking_id FROM payments WHERE id=?');$lookup->execute([(int)($_POST['payment_id'] ?? 0)]);
            $paymentBookingId=(int)$lookup->fetchColumn();
            if ($paymentBookingId <= 0) throw new RuntimeException('This payment could not be found. Refresh Payment history and try again.');
        }
        if (in_array($action, ['update_penalty', 'delete_penalty'], true)) {
            $lookup = db()->prepare('SELECT booking_id FROM event_penalties WHERE id=? AND consumed_unit_price IS NULL');
            $lookup->execute([(int) ($_POST['penalty_id'] ?? 0)]);
            $paymentBookingId = (int) $lookup->fetchColumn();
            if ($paymentBookingId <= 0) throw new RuntimeException('This charge could not be found. Refresh the booking and try again.');
        }
        $lock=db()->prepare('SELECT id FROM event_bookings WHERE id=? FOR UPDATE');$lock->execute([$paymentBookingId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('This booking could not be found. Open it from the bookings list and try again.');
    }
    if ($action === 'save_booking_details') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        save_booking_review_status($bookingId, $_POST);
        $occasionChoice = (string) ($_POST['event_type_choice'] ?? '');
        $eventType = $occasionChoice === '__other__'
            ? save_custom_booking_occasion($_POST['event_type_custom'] ?? '')
            : $occasionChoice;
        if (!array_key_exists('event_type_choice', $_POST) && $bookingId > 0) {
            $occasionStmt = db()->prepare('SELECT event_type FROM event_bookings WHERE id=?');
            $occasionStmt->execute([$bookingId]);
            $eventType = (string) ($occasionStmt->fetchColumn() ?: '');
        }
        $createdBooking = false;
        $image = upload_png_image('aadhaar_image', 'uploads/clients');
        $bookingStatus = $_POST['booking_status'] ?? 'pending';
        $clientName = trim($_POST['client_name'] ?? '');
        if ($clientName === '') throw new RuntimeException('Please enter full name.');
        $phone = preg_replace('/\D+/', '', trim($_POST['phone'] ?? ''));
        $whatsappNumber = preg_replace('/\D+/', '', trim($_POST['whatsapp_number'] ?? '')) ?: null;
        $email = strtolower(trim($_POST['email'] ?? ''));
        $referralInput = trim($_POST['referred_by_reference'] ?? '');
        $referredBy = '';
        if ($phone === '') {
            throw new RuntimeException('Phone number is required.');
        }
        if (!preg_match('/^\d{10}$/', $phone)) {
            throw new RuntimeException('Please enter a valid 10-digit phone number.');
        }
        if ($whatsappNumber !== null && !preg_match('/^\d{10}$/', $whatsappNumber)) {
            throw new RuntimeException('Please enter a valid 10-digit WhatsApp number.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please enter a valid email address.');
        }
        $sameCustomerPhone='';
        if($bookingId>0){
            $original=db()->prepare('SELECT phone FROM event_bookings WHERE id=?');$original->execute([$bookingId]);
            $originalPhone=$original->fetchColumn();
            if($originalPhone && customer_phone($originalPhone)===$phone)$sameCustomerPhone=$phone;
        }
        $duplicateContactMessage = duplicate_booking_contact_message($phone, $email, $bookingId > 0 ? $bookingId : null, $whatsappNumber ?? '', false, $sameCustomerPhone, (string) ($_POST['event_date'] ?? ''));
        if ($duplicateContactMessage !== '') {
            throw new RuntimeException($duplicateContactMessage);
        }

        if ($bookingId > 0) {
            $stmt = db()->prepare("SELECT * FROM event_bookings WHERE id=? FOR UPDATE");
            $stmt->execute([$bookingId]);
            $currentBooking = $stmt->fetch() ?: [];
            if ($referralInput !== '') {
                $referredBy = resolve_referral_reference($referralInput, $bookingId) ?? '';
                if ($referredBy === normalize_booking_reference((string) ($currentBooking['booking_reference'] ?? ''))) {
                    throw new RuntimeException('A booking cannot refer itself.');
                }
                if ($referredBy === '') {
                    throw new RuntimeException('Referred by reference or phone number was not found or is no longer eligible.');
                }
            }
            $image = $image ?: (($currentBooking['aadhaar_image'] ?? '') ?: null);
            $paymentStatus = $_POST['payment_status'] ?? ($currentBooking['payment_status'] ?? 'pending');
            $proposalAmount = array_key_exists('proposal_amount', $_POST) ? trim((string) $_POST['proposal_amount']) : ($currentBooking['proposal_amount'] ?? null);
            // Selecting a package on the Information tab should seed the venue amount.
            // Keep an existing manually agreed amount unchanged.
            if ($proposalAmount === null || $proposalAmount === '') {
                $proposalAmount = booking_package_price((int) ($_POST['package_id'] ?? 0));
            }
            $proposalNote = array_key_exists('proposal_note', $_POST) ? trim($_POST['proposal_note'] ?? '') : ($currentBooking['proposal_note'] ?? '');

            $referrerBonus = $referredBy !== '' ? referral_referrer_bonus_for($referredBy) : 0;
            $newMemberBonus = $referredBy !== '' ? referral_new_member_bonus_default() : 0;
            $stmt = db()->prepare("UPDATE event_bookings SET client_name=?, phone=?, whatsapp_number=?, email=?, date_of_birth=?, pin_code=?, area_from=?, city_district=?, client_state=?, lead_source=?, aadhaar_number=?, aadhaar_image=?, event_date=?, event_type=?, guests=?, package_id=?, note=?, booking_status=?, payment_status=?, proposal_amount=?, proposal_note=? WHERE id=?");
            $stmt->execute([
                $clientName,
                $phone,
                $whatsappNumber,
                $email ?: null,
                array_key_exists('date_of_birth', $_POST) ? $dateOfBirth : ($currentBooking['date_of_birth'] ?? null),
                trim($_POST['pin_code'] ?? '') ?: null,
                trim($_POST['area_from'] ?? ''),
                trim($_POST['city_district'] ?? '') ?: null,
                trim($_POST['client_state'] ?? '') ?: null,
                trim($_POST['lead_source'] ?? '') ?: null,
                trim($_POST['aadhaar_number'] ?? ''),
                $image,
                $_POST['event_date'] ?? '',
                $eventType,
                ($_POST['guests'] ?? '') ?: null,
                ($_POST['package_id'] ?? '') ?: null,
                trim($_POST['note'] ?? ''),
                $bookingStatus,
                $paymentStatus,
                $proposalAmount,
                $proposalNote,
                $bookingId,
            ]);
            set_flash('ok', 'Booking information saved.');
		        } else {
			            if ($referralInput !== '') {
			                $referredBy = resolve_referral_reference($referralInput) ?? '';
			                if ($referredBy === '') {
				                    throw new RuntimeException('Referred by reference or phone number was not found or is no longer eligible.');
			                }
			            }
            $bookingReference = generate_unique_booking_reference($clientName);
            $proposalAmountInput = trim((string) ($_POST['proposal_amount'] ?? ''));
            $proposalAmount = $proposalAmountInput === '' ? booking_package_price((int) ($_POST['package_id'] ?? 0)) : $proposalAmountInput;
				            $referrerBonus = $referredBy !== '' ? referral_referrer_bonus_for($referredBy) : 0;
				            $newMemberBonus = $referredBy !== '' ? referral_new_member_bonus_default() : 0;
			            $stmt = db()->prepare("INSERT INTO event_bookings
			                (booking_reference, referred_by_reference, client_name, phone, whatsapp_number, email, date_of_birth, occupation, pin_code, area_from, city_district, client_state, lead_source, aadhaar_number, aadhaar_image, event_date, event_type, guests, package_id, note, booking_status, payment_status, proposal_amount, proposal_note, referral_eligible, referral_referrer_bonus, referral_referred_bonus, created_by)
			                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'admin')");
			            $stmt->execute([
			                $bookingReference,
				                $referredBy ?: null,
			                $clientName,
			                $phone,
		                $whatsappNumber,
	                $email ?: null,
	                $dateOfBirth,
	                null,
                trim($_POST['pin_code'] ?? '') ?: null,
                trim($_POST['area_from'] ?? ''),
                trim($_POST['city_district'] ?? '') ?: null,
                trim($_POST['client_state'] ?? '') ?: null,
                trim($_POST['lead_source'] ?? '') ?: null,
                trim($_POST['aadhaar_number'] ?? ''),
                $image,
                $_POST['event_date'] ?? '',
                $eventType,
                ($_POST['guests'] ?? '') ?: null,
                ($_POST['package_id'] ?? '') ?: null,
                trim($_POST['note'] ?? ''),
                $bookingStatus,
	                $_POST['payment_status'] ?? 'pending',
                $proposalAmount,
	                trim($_POST['proposal_note'] ?? ''),
	                $referredBy !== '' ? 1 : 0,
	                $referrerBonus,
	                $newMemberBonus,
	            ]);
            $bookingId = (int) db()->lastInsertId();
            $createdBooking = true;
            set_flash('ok', 'Booking added. You can add payment now.');
        }

        if ($action === 'save_booking_details') {
            save_booking_review_request_status($bookingId, $_POST);
            member_referral_code($bookingId);
            $sameReferral = !empty($currentBooking['referred_by_reference']) && $currentBooking['referred_by_reference'] === $referredBy;
            save_booking_referral($bookingId, $referralInput,
                $sameReferral ? !empty($currentBooking['referral_eligible']) : true,
                $sameReferral ? (float)$currentBooking['referral_referrer_bonus'] : null,
                $sameReferral ? (float)$currentBooking['referral_referred_bonus'] : null,
                $currentBooking['referral_note'] ?? null);
        }

        sync_cancelled_referrals();
        wallet_award_completed_referral($bookingId);
        db()->commit();
        notify_admin_action((string)$action, $_POST, $mailContext, (int)$bookingId);
        redirect('booking-form.php?id=' . $bookingId . ($createdBooking ? '#payments' : ''));
    } elseif ($action === 'quick_update_booking_status') {
        $bookingId = (int) $_POST['booking_id'];
        $bookingStatus = $_POST['booking_status'] ?? 'pending';
        $paymentStatus = $_POST['payment_status'] ?? 'pending';

        if (!array_key_exists($bookingStatus, booking_statuses())) {
            $bookingStatus = 'pending';
        }
        if (!array_key_exists($paymentStatus, payment_statuses())) {
            $paymentStatus = 'pending';
        }

        db()->prepare("UPDATE event_bookings SET booking_status=?, payment_status=? WHERE id=?")->execute([
            $bookingStatus,
            $paymentStatus,
            $bookingId,
        ]);

        wallet_award_completed_referral($bookingId);
        set_flash('ok', 'Status updated.');
    } elseif ($action === 'save_referral') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        if ($bookingId <= 0) {
            throw new RuntimeException('Booking is required.');
        }
        require_referral_csrf();
        save_booking_referral($bookingId, trim($_POST['referred_by_reference'] ?? ''), isset($_POST['referral_eligible']),
            isset($_POST['referral_referrer_bonus']) && $_POST['referral_referrer_bonus'] !== '' ? (float)$_POST['referral_referrer_bonus'] : null,
            isset($_POST['referral_referred_bonus']) && $_POST['referral_referred_bonus'] !== '' ? (float)$_POST['referral_referred_bonus'] : null,
            trim($_POST['referral_note'] ?? '') ?: null);
        wallet_award_completed_referral($bookingId);
        set_flash('ok', 'Referral details saved.');
    } elseif ($action === 'add_booking') {
		        $image = upload_png_image('aadhaar_image', 'uploads/clients');
		        $clientName = trim($_POST['client_name'] ?? '');
        if ($clientName === '') throw new RuntimeException('Please enter full name.');
		        $phone = preg_replace('/\D+/', '', trim($_POST['phone'] ?? ''));
		        $whatsappNumber = preg_replace('/\D+/', '', trim($_POST['whatsapp_number'] ?? '')) ?: null;
		        $email = strtolower(trim($_POST['email'] ?? ''));
			        if ($phone === '') {
			            throw new RuntimeException('Phone number is required.');
			        }
			        if (!preg_match('/^\d{10}$/', $phone)) {
			            throw new RuntimeException('Please enter a valid 10-digit phone number.');
			        }
			        if ($whatsappNumber !== null && !preg_match('/^\d{10}$/', $whatsappNumber)) {
			            throw new RuntimeException('Please enter a valid 10-digit WhatsApp number.');
			        }
			        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			            throw new RuntimeException('Please enter a valid email address.');
			        }
		        $duplicateContactMessage = duplicate_booking_contact_message($phone, $email, null, $whatsappNumber ?? '', false, '', (string) ($_POST['event_date'] ?? ''));
		        if ($duplicateContactMessage !== '') {
		            throw new RuntimeException($duplicateContactMessage);
		        }
			        $bookingReference = generate_unique_booking_reference($clientName);
                    $proposalAmountInput = trim((string) ($_POST['proposal_amount'] ?? ''));
                    $proposalAmount = $proposalAmountInput === '' ? booking_package_price((int) ($_POST['package_id'] ?? 0)) : $proposalAmountInput;
			        $referrerBonus = 0;
			        $newMemberBonus = 0;
	            $stmt = db()->prepare("INSERT INTO event_bookings
	            (booking_reference, client_name, phone, whatsapp_number, email, date_of_birth, occupation, pin_code, area_from, city_district, client_state, lead_source, aadhaar_number, aadhaar_image, event_date, event_type, guests, package_id, note, booking_status, payment_status, proposal_amount, proposal_note, referral_eligible, referral_referrer_bonus, referral_referred_bonus, created_by)
		            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'admin')");
		        $stmt->execute([
		            $bookingReference,
		            trim($_POST['client_name'] ?? ''),
		            $phone,
	            $whatsappNumber,
	            $email ?: null,
                $dateOfBirth,
                null,
            trim($_POST['pin_code'] ?? '') ?: null,
            trim($_POST['area_from'] ?? ''),
            trim($_POST['city_district'] ?? '') ?: null,
            trim($_POST['client_state'] ?? '') ?: null,
            trim($_POST['lead_source'] ?? '') ?: null,
            trim($_POST['aadhaar_number'] ?? ''),
            $image,
            $_POST['event_date'] ?? '',
            trim($_POST['event_type'] ?? ''),
            ($_POST['guests'] ?? '') ?: null,
            ($_POST['package_id'] ?? '') ?: null,
            trim($_POST['note'] ?? ''),
            $_POST['booking_status'] ?? 'pending',
	            $_POST['payment_status'] ?? 'pending',
	            $proposalAmount,
	            trim($_POST['proposal_note'] ?? ''),
	            $referrerBonus,
	            $newMemberBonus,
	        ]);
        $bookingId = (int) db()->lastInsertId();
        member_referral_code($bookingId);
        save_booking_referral($bookingId,'');
        set_flash('ok', 'Client booking added.');
    } elseif ($action === 'update_booking') {
        $bookingId = (int) $_POST['booking_id'];
        $bookingStatus = $_POST['booking_status'] ?? 'pending';
        $paymentStatus = $_POST['payment_status'] ?? 'pending';
        $proposalAmount = trim((string) ($_POST['proposal_amount'] ?? ''));
        $proposalAmount = $proposalAmount === '' ? null : $proposalAmount;
        $proposalNote = trim($_POST['proposal_note'] ?? '');

        $stmt = db()->prepare("UPDATE event_bookings SET booking_status=?, payment_status=?, proposal_amount=?, proposal_note=? WHERE id=?");
        $stmt->execute([
            $bookingStatus,
            $paymentStatus,
            $proposalAmount,
            $proposalNote,
            $bookingId,
        ]);

        wallet_award_completed_referral($bookingId);
        set_flash('ok', 'Booking updated.');
    } elseif ($action === 'add_payment') {
        $bookingId = (int) $_POST['booking_id'];
        $verificationStatus = $_POST['verification_status'] ?? 'pending';
        if (!array_key_exists($verificationStatus, payment_verification_statuses())) {
            $verificationStatus = 'pending';
        }
        $stmt = db()->prepare("INSERT INTO payments (booking_id, amount, payment_mode, transaction_id, paid_on, note, verification_status, verified_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $bookingId,
            $_POST['amount'],
            $_POST['payment_mode'],
            trim($_POST['transaction_id'] ?? ''),
            $_POST['paid_on'] ?: date('Y-m-d'),
            trim($_POST['payment_note'] ?? ''),
            $verificationStatus,
            $verificationStatus === 'verified' ? date('Y-m-d H:i:s') : null,
        ]);
        sync_booking_payment($bookingId);
        set_flash('ok', 'Payment recorded. Check it, then inform the customer.');
    } elseif ($action === 'save_payment_tab') {
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $pricingOnly = ($_POST['save_pricing'] ?? '') === '1';
        if (!$pricingOnly) {
            if (trim((string) ($_POST['amount'] ?? '')) === '') throw new RuntimeException('Enter the amount received to record a payment.');
            $amount = pricing_money_cents($_POST['amount'] ?? '', 'amount received');
            if ($amount <= 0) throw new RuntimeException('Enter an amount received greater than zero.');
            $mode = $_POST['payment_mode'] ?? 'cash';
            if (!is_string($mode) || !array_key_exists($mode, payment_modes())) throw new RuntimeException('Select a valid payment type.');
            $paidOn = trim((string)($_POST['paid_on'] ?? '')) ?: date('Y-m-d');
            $paidDate = DateTimeImmutable::createFromFormat('!Y-m-d',$paidOn);
            if (!$paidDate || $paidDate->format('Y-m-d') !== $paidOn) throw new RuntimeException('Enter a valid date in Paid on.');
            $verificationStatus = $_POST['verification_status'] ?? 'pending';
            if (!is_string($verificationStatus) || !array_key_exists($verificationStatus, payment_verification_statuses())) {
                throw new RuntimeException('Select a valid verification status for this payment.');
            }
        }
        save_booking_pricing($bookingId,$_POST);
        if (!$pricingOnly) {
            db()->prepare('INSERT INTO payments(booking_id,amount,payment_mode,transaction_id,paid_on,note,verification_status,verified_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$bookingId,number_format($amount/100,2,'.',''),$mode,trim($_POST['transaction_id'] ?? ''),$paidOn,trim($_POST['payment_note'] ?? ''),$verificationStatus,$verificationStatus==='verified' ? date('Y-m-d H:i:s') : null]);
        }
        sync_booking_payment($bookingId);
        set_flash('ok', $pricingOnly ? 'Pricing saved. Use Record payment to enter a transaction.' : 'Payment and pricing saved.');
    } elseif ($action === 'update_payment') {
        $paymentId = (int) $_POST['payment_id'];
        $verificationStatus = $_POST['verification_status'] ?? '';
        if (!is_string($verificationStatus) || !array_key_exists($verificationStatus, payment_verification_statuses())) {
            throw new RuntimeException('Select a valid verification status for this payment.');
        }
        $stmt = db()->prepare("SELECT booking_id FROM payments WHERE id=?");
        $stmt->execute([$paymentId]);
        $bookingId = (int) $stmt->fetchColumn();
        db()->prepare("UPDATE payments SET verification_status=?, verified_at=? WHERE id=?")->execute([
            $verificationStatus,
            $verificationStatus === 'verified' ? date('Y-m-d H:i:s') : null,
            $paymentId,
        ]);
        if ($bookingId > 0) {
            sync_booking_payment($bookingId);
        }
        set_flash('ok', 'Payment status updated.');
    } elseif ($action === 'record_refund') {
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $refund = pricing_money_cents($_POST['amount'] ?? '', 'refund amount');
        if ($refund <= 0) throw new RuntimeException('Enter a refund amount greater than zero.');
        $mode = $_POST['payment_mode'] ?? 'other';
        if (!is_string($mode) || !array_key_exists($mode, payment_modes())) throw new RuntimeException('Select a valid refund method.');
        $paidOn = trim((string) ($_POST['paid_on'] ?? '')) ?: date('Y-m-d');
        $refundDate = DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (!$refundDate || $refundDate->format('Y-m-d') !== $paidOn) throw new RuntimeException('Enter a valid refund date.');
        $reason = trim((string) ($_POST['payment_note'] ?? ''));
        $transactionId = trim((string) ($_POST['transaction_id'] ?? ''));
        if ($reason === '' && $transactionId === '') throw new RuntimeException('Enter a reason or transaction ID for the refund.');
        $stmt = db()->prepare("SELECT COALESCE(SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END),0) FROM payments WHERE booking_id=? AND verification_status='verified'");
        $stmt->execute([$bookingId]);
        $paidCents = booking_paid_cents($stmt->fetchColumn());
        if ($refund > $paidCents) throw new RuntimeException('Refund cannot exceed the verified paid amount.');
        $fullyRefunded = $refund === $paidCents;
        db()->prepare("INSERT INTO payments (booking_id,amount,entry_type,payment_mode,transaction_id,paid_on,note,verification_status,verified_at) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$bookingId, number_format($refund / 100, 2, '.', ''), 'refund', $mode, $transactionId, $paidOn, $reason, 'verified', date('Y-m-d H:i:s')]);
        sync_booking_payment($bookingId);
        if ($fullyRefunded) {
            db()->prepare("UPDATE event_bookings SET booking_status='cancelled' WHERE id=?")->execute([$bookingId]);
        }
        set_flash('ok', 'Refund recorded and booking balance updated.');
    } elseif ($action === 'request_booking_review') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        request_booking_review($bookingId);
        if (!$reviewRequestJson) set_flash('ok', 'Review request queued for email delivery.');
    } elseif ($action === 'issue_review_reward') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $workflow = booking_review_workflow($bookingId);
        if (!$workflow || empty($workflow['submitted_at'])) throw new RuntimeException('A customer review must be submitted before issuing a reward.');
        if (!empty($workflow['reward_sent_at'])) throw new RuntimeException('A reward has already been issued for this review.');
        $reviewCheck = db()->prepare('SELECT id FROM reviews WHERE id=? AND booking_id=?');
        $reviewCheck->execute([(int)$workflow['review_id'], $bookingId]);
        if (!$reviewCheck->fetchColumn()) throw new RuntimeException('The customer review is no longer available.');
        $stmt = db()->prepare("SELECT b.client_name,b.phone,b.email,b.event_date,b.booking_status,b.booking_reference FROM event_bookings b WHERE b.id=?");
        $stmt->execute([$bookingId]);
        $rewardBooking = $stmt->fetch();
        if (!$rewardBooking || $rewardBooking['booking_status'] !== 'event_over') throw new RuntimeException('Rewards can only be issued after the event is complete.');
        $rewardType = (string)($_POST['reward_type'] ?? 'amount');
        if (!in_array($rewardType, ['amount','referral'], true)) throw new RuntimeException('Select a valid reward type.');
        $rewardAmount = $rewardType === 'amount' ? pricing_money_cents($_POST['reward_amount'] ?? '', 'reward amount') / 100 : 0;
        if ($rewardType === 'amount' && $rewardAmount <= 0) throw new RuntimeException('Reward amount must be greater than zero.');
        $rewardEmail = filter_var((string)$rewardBooking['email'], FILTER_VALIDATE_EMAIL) ? (string)$rewardBooking['email'] : '';
        if ($rewardType === 'referral' && $rewardEmail === '') throw new RuntimeException('Add a valid customer email before issuing a referral-code reward.');
        $rewardCode = null;
        if ($rewardType === 'referral') {
            $currentReferral = member_referral_code($bookingId);
            $rewardCode = (string)member_referral_code($bookingId, true, (int)$currentReferral['id'])['code'];
        }
        $rewardLabel = $rewardType === 'referral' ? 'Your referral reward code' : 'Your Anantha reward amount';
        $rewardValue = $rewardType === 'referral' ? $rewardCode : 'Rs ' . number_format($rewardAmount, 2);
        $queued = !$rewardEmail || queue_mail('review-reward:'.$bookingId, 'review_reward', $rewardEmail, 'customer', 'Thank you for reviewing Anantha', 'Thank you for sharing your experience. As a thank you, Anantha has prepared this reward for you.', [
            'Customer' => $rewardBooking['client_name'],
            'Booking reference' => $rewardBooking['booking_reference'] ?: ('#'.$bookingId),
            'Reward' => $rewardLabel,
            'Reward details' => $rewardValue,
        ], $bookingId);
        if (!$queued) throw new RuntimeException('The reward email could not be queued. Check the customer email and try again.');
        db()->prepare('UPDATE booking_review_workflows SET reward_type=?,reward_amount=?,reward_code=?,reward_sent_at=NOW() WHERE booking_id=? AND reward_sent_at IS NULL')->execute([$rewardType, $rewardAmount, $rewardCode, $bookingId]);
        if ($rewardType === 'amount') wallet_credit((string)$rewardBooking['phone'], $rewardAmount, 'review', 'Review reward for booking ' . ($rewardBooking['booking_reference'] ?: ('#' . $bookingId)), $bookingId, 'review-' . $bookingId);
        if ($rewardEmail !== '') mail_schedule_dispatch();
        set_flash('ok', $rewardEmail !== '' ? 'Wallet reward issued and email queued.' : 'Wallet reward issued. Add an email address to send a notification.');
    } elseif ($action === 'credit_customer_wallet') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $stmt = db()->prepare('SELECT phone,booking_reference FROM event_bookings WHERE id=?');
        $stmt->execute([$bookingId]);
        $walletBooking = $stmt->fetch();
        if (!$walletBooking) throw new RuntimeException('Booking was not found.');
        $amount = pricing_money_cents($_POST['amount'] ?? '', 'wallet gift amount') / 100;
        wallet_credit((string)$walletBooking['phone'], $amount, 'gift', trim((string)($_POST['note'] ?? '')) ?: 'Gift from Anantha', $bookingId, 'gift-' . bin2hex(random_bytes(16)));
        set_flash('ok', 'Gift credit added to the customer wallet.');
    } elseif ($action === 'save_event_inspection') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        if ($bookingId <= 0) {
            throw new RuntimeException('Booking is required.');
        }

        $payload = [
            $bookingId,
            isset($_POST['lights_ok']) ? 1 : 0,
            isset($_POST['rooms_ok']) ? 1 : 0,
            isset($_POST['lawn_ok']) ? 1 : 0,
            isset($_POST['hall_ok']) ? 1 : 0,
            isset($_POST['washrooms_ok']) ? 1 : 0,
            isset($_POST['cleanup_ok']) ? 1 : 0,
            trim($_POST['inspection_note'] ?? '') ?: null,
            date('Y-m-d H:i:s'),
        ];

        $stmt = db()->prepare("INSERT INTO event_inspections
            (booking_id, lights_ok, rooms_ok, lawn_ok, hall_ok, washrooms_ok, cleanup_ok, inspection_note, inspected_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
              lights_ok=VALUES(lights_ok),
              rooms_ok=VALUES(rooms_ok),
              lawn_ok=VALUES(lawn_ok),
              hall_ok=VALUES(hall_ok),
              washrooms_ok=VALUES(washrooms_ok),
              cleanup_ok=VALUES(cleanup_ok),
              inspection_note=VALUES(inspection_note),
              inspected_at=VALUES(inspected_at)");
        $stmt->execute($payload);
        set_flash('ok', 'Inspection checklist saved.');
    } elseif (in_array($action, ['add_consumed_item', 'update_consumed_item', 'delete_consumed_item'], true)) {
        if ($action === 'add_consumed_item') {
            [$name, $price, $quantity, $amount] = booking_consumed_item_values($_POST);
            $stmt = db()->prepare("INSERT INTO event_penalties
                (booking_id, penalty_title, penalty_reason, consumed_unit_price, consumed_quantity, amount)
                VALUES (?, ?, '', ?, ?, ?)");
            $stmt->execute([$paymentBookingId, $name, $price, $quantity, $amount]);
            set_flash('ok', 'Consumed item added.');
        } else {
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $itemWhere = 'id=? AND booking_id=? AND consumed_unit_price IS NOT NULL';
            $stmt = db()->prepare("SELECT id FROM event_penalties WHERE $itemWhere FOR UPDATE");
            $stmt->execute([$itemId, $paymentBookingId]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('This consumed item could not be found. Refresh the booking and try again.');
            }
            if ($action === 'delete_consumed_item') {
                db()->prepare("DELETE FROM event_penalties WHERE $itemWhere")->execute([$itemId, $paymentBookingId]);
                set_flash('ok', 'Consumed item removed.');
            } else {
                [$name, $price, $quantity, $amount] = booking_consumed_item_values($_POST);
                $stmt = db()->prepare("UPDATE event_penalties
                    SET penalty_title=?, consumed_unit_price=?, consumed_quantity=?, amount=? WHERE $itemWhere");
                $stmt->execute([$name, $price, $quantity, $amount, $itemId, $paymentBookingId]);
                set_flash('ok', 'Consumed item updated.');
            }
        }
    } elseif ($action === 'add_penalty') {
        $bookingId = (int) ($_POST['booking_id'] ?? 0);
        $title = trim($_POST['penalty_title'] ?? '');
        $reason = trim($_POST['penalty_reason'] ?? '');
        $amount = (float) ($_POST['amount'] ?? 0);
        if ($bookingId <= 0 || $title === '' || $reason === '' || $amount <= 0) {
            throw new RuntimeException('Penalty item, remark and valid amount are required.');
        }
        $attachments = upload_penalty_attachments();
        $stmt = db()->prepare('INSERT INTO event_penalties (booking_id, penalty_title, penalty_reason, amount, attachment_path, attachment_name) VALUES (?, ?, ?, ?, ?, ?)');
        $firstAttachment = $attachments[0] ?? null;
        $stmt->execute([$bookingId, $title, $reason, $amount, $firstAttachment['path'] ?? null, $firstAttachment['name'] ?? null]);
        $penaltyId = (int) db()->lastInsertId();
        if (count($attachments) > 1) {
            $attachmentStmt = db()->prepare('INSERT INTO event_penalty_attachments (penalty_id, attachment_path, attachment_name) VALUES (?, ?, ?)');
            foreach (array_slice($attachments, 1) as $attachment) $attachmentStmt->execute([$penaltyId, $attachment['path'], $attachment['name']]);
        }
        set_flash('ok', 'Penalty added.');
    } elseif ($action === 'delete_penalty') {
        $penaltyId = (int) ($_POST['penalty_id'] ?? 0);
        if ($penaltyId <= 0) {
            throw new RuntimeException('Penalty is required.');
        }
        $stmt = db()->prepare('DELETE FROM event_penalties WHERE id=? AND consumed_unit_price IS NULL');
        $stmt->execute([$penaltyId]);
        set_flash('ok', 'Penalty deleted.');
    } elseif ($action === 'update_penalty') {
        $penaltyId = (int) ($_POST['penalty_id'] ?? 0);
        $title = trim($_POST['penalty_title'] ?? '');
        $reason = trim($_POST['penalty_reason'] ?? '');
        $amount = (float) ($_POST['amount'] ?? 0);
        if ($penaltyId <= 0 || $title === '' || $reason === '' || $amount <= 0) throw new RuntimeException('Penalty item, remark and valid amount are required.');
        db()->prepare('UPDATE event_penalties SET penalty_title=?, penalty_reason=?, amount=? WHERE id=? AND consumed_unit_price IS NULL')->execute([$title, $reason, $amount, $penaltyId]);
        set_flash('ok', 'Penalty updated.');
    } elseif ($action === 'save_review') {
        $reviewId = (int) ($_POST['review_id'] ?? 0);
        $name = trim($_POST['client_name'] ?? '');
        $text = trim($_POST['review_text'] ?? '');
        $status = $_POST['status'] ?? 'published';
        if ($name === '' || $text === '') {
            throw new RuntimeException('Client name and review text are required.');
        }
        if (!in_array($status, ['pending', 'published', 'hidden'], true)) {
            $status = 'published';
        }
        $payload = [
            $name,
            trim($_POST['event_type'] ?? '') ?: null,
            max(1, min(5, (int) ($_POST['rating'] ?? 5))),
            $text,
            $status,
        ];
        if ($reviewId > 0) {
            $stmt = db()->prepare('UPDATE reviews SET client_name=?, event_type=?, rating=?, review_text=?, status=? WHERE id=?');
            $stmt->execute([...$payload, $reviewId]);
            set_flash('ok', 'Review updated.');
        } else {
            $stmt = db()->prepare('INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by) VALUES (?, ?, ?, ?, ?, "admin")');
            $stmt->execute($payload);
            set_flash('ok', 'Review added.');
        }
    } elseif ($action === 'delete_review') {
        $stmt = db()->prepare('DELETE FROM reviews WHERE id=?');
        $stmt->execute([(int) $_POST['review_id']]);
        set_flash('ok', 'Review deleted.');
    } elseif ($action === 'save_reviews_bulk') {
        $reviews = $_POST['reviews'] ?? null;
        if (!is_array($reviews) || !$reviews) throw new RuntimeException('No reviews were provided.');
        $stmt = db()->prepare('UPDATE reviews SET client_name=?, event_type=?, rating=?, review_text=?, status=? WHERE id=?');
        foreach ($reviews as $reviewId => $review) {
            if (!ctype_digit((string) $reviewId) || !is_array($review)) throw new RuntimeException('One of the reviews is invalid.');
            $name = trim((string) ($review['client_name'] ?? ''));
            $text = trim((string) ($review['review_text'] ?? ''));
            if ($name === '' || $text === '') throw new RuntimeException('Client name and review text are required.');
            $status = (string) ($review['status'] ?? 'published');
            if (!in_array($status, ['pending','published','hidden'], true)) $status = 'published';
            $stmt->execute([$name, trim((string) ($review['event_type'] ?? '')) ?: null, max(1, min(5, (int) ($review['rating'] ?? 5))), $text, $status, (int) $reviewId]);
        }
        set_flash('ok', 'All reviews updated.');
    } elseif ($action === 'review_status') {
        $stmt = db()->prepare("UPDATE reviews SET status=? WHERE id=?");
        $stmt->execute([$_POST['status'], (int) $_POST['review_id']]);
        set_flash('ok', 'Review updated.');
    } elseif ($action === 'add_review') {
        $stmt = db()->prepare("INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by) VALUES (?, ?, ?, ?, 'published', 'admin')");
        $stmt->execute([trim($_POST['client_name']), trim($_POST['event_type']), (int) $_POST['rating'], trim($_POST['review_text'])]);
        set_flash('ok', 'Review added.');
    } elseif ($action === 'add_gallery') {
        $category = trim($_POST['new_category'] ?? '');
        if ($category === '') {
            $category = trim($_POST['category'] ?? '');
        }
        if ($category === '') {
            throw new RuntimeException('Please select or add a category.');
        }
        $title=trim((string)($_POST['title'] ?? ''));
        if($title===''||mb_strlen($title)>180||mb_strlen($category)>120)throw new RuntimeException('Please enter a valid image title and category.');
        $image=upload_image('gallery_image','uploads/gallery');
        if(!$image)throw new RuntimeException('Please upload a JPG, PNG or WEBP image.');
        if(trim($_POST['new_category'] ?? '')!==''){
            $categorySql = 'INSERT INTO gallery_categories(category_name,display_order,is_active) VALUES (?,10,1)';
            $categorySql .= isset($staff['permissions']) && !employee_can_access($staff, 'gallery', 'edit')
                ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON DUPLICATE KEY UPDATE is_active=1';
            db()->prepare($categorySql)->execute([$category]);
        }
        $stmt = db()->prepare("INSERT INTO gallery_images (title, category, image_path, display_order, is_active) VALUES (?, ?, ?, ?, 1)");
        $stmt->execute([trim($_POST['title']), $category, $image, (int) $_POST['display_order']]);
        set_flash('ok', 'Gallery image added.');
    } elseif ($action === 'save_gallery_image') {
        reject_required_leading_spaces($_POST,['title'=>'Image title','category'=>'Category']);
        $title=trim((string)($_POST['title'] ?? ''));$category=trim((string)($_POST['category'] ?? ''));
        if($title===''||mb_strlen($title)>180||$category===''||mb_strlen($category)>120)throw new RuntimeException('Please enter an image title and category within their length limits.');
        $order=filter_var($_POST['display_order'] ?? '',FILTER_VALIDATE_INT);
        if($order===false)throw new RuntimeException('Please enter a whole number for image sequence.');
        $stmt=db()->prepare('UPDATE gallery_images SET title=?,category=?,display_order=?,is_active=? WHERE id=?');
        $stmt->execute([$title,$category,$order,isset($_POST['is_active'])?1:0,(int)($_POST['image_id'] ?? 0)]);
        set_flash('ok','Gallery image updated.');
    } elseif ($action === 'save_gallery_category') {
        $categoryName = trim($_POST['category_name'] ?? '');
        if ($categoryName === '') {
            throw new RuntimeException('Category name is required.');
        }
        $stmt = db()->prepare('INSERT INTO gallery_categories (category_name, display_order, is_active) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE display_order=VALUES(display_order), is_active=VALUES(is_active)');
        $stmt->execute([
            $categoryName,
            (int) ($_POST['display_order'] ?? 0),
            (int) ($_POST['is_active'] ?? 1),
        ]);
        set_flash('ok', 'Gallery category saved. You can select it now.');
    } elseif ($action === 'delete_gallery') {
        $stmt = db()->prepare("DELETE FROM gallery_images WHERE id=?");
        $stmt->execute([(int) $_POST['image_id']]);
        set_flash('ok', 'Gallery image deleted.');
    } elseif ($action === 'add_blog_image') {
        $pageSlug = trim($_POST['page_slug'] ?? '');
        if (!array_key_exists($pageSlug, seo_blog_pages())) {
            throw new RuntimeException('Please select a valid blog page.');
        }
        $image = upload_image('blog_image', 'uploads/blogs');
        if (!$image) {
            throw new RuntimeException('Please upload JPG, PNG or WEBP image.');
        }
        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            throw new RuntimeException('Image title is required.');
        }
        $altText = trim($_POST['alt_text'] ?? '') ?: $title;
	        $stmt = db()->prepare("INSERT INTO blog_images (page_slug, title, alt_text, image_path, display_order, is_active) VALUES (?, ?, ?, ?, ?, 1)");
	        $stmt->execute([$pageSlug, $title, $altText, $image, (int) ($_POST['display_order'] ?? 10)]);
	        set_flash('ok', 'Blog image added.');
	    } elseif ($action === 'save_blog_image') {
	        $imageId = (int) ($_POST['image_id'] ?? 0);
	        $title = trim($_POST['title'] ?? '');
	        if ($imageId <= 0 || $title === '') {
	            throw new RuntimeException('Blog image and title are required.');
	        }
	        $altText = trim($_POST['alt_text'] ?? '') ?: $title;
	        $stmt = db()->prepare('UPDATE blog_images SET title=?, alt_text=?, display_order=? WHERE id=?');
	        $stmt->execute([$title, $altText, (int) ($_POST['display_order'] ?? 10), $imageId]);
	        set_flash('ok', 'Blog image updated.');
	    } elseif ($action === 'delete_blog_image') {
        $imageId = (int) ($_POST['image_id'] ?? 0);
        if ($imageId <= 0) {
            throw new RuntimeException('Blog image is required.');
        }
        $stmt = db()->prepare('UPDATE blog_images SET is_active=0 WHERE id=?');
        $stmt->execute([$imageId]);
        set_flash('ok', 'Blog image removed from the public page.');
    } elseif ($action === 'save_packages_bulk') {
        require_referral_csrf();
        if(($_POST['submission_complete'] ?? '')!=='1')throw new RuntimeException('The package changes were incomplete. Please save fewer rows at once.');
        if(!is_array($_POST['packages'] ?? [])||!is_array($_POST['deleted_packages'] ?? []))throw new RuntimeException('Please enter valid package changes.');
        $bulkResult=save_packages_bulk($_POST['packages'] ?? [],$_POST['deleted_packages'] ?? []);
        set_flash('ok','Package changes saved. '.$bulkResult['added'].' added, '.$bulkResult['updated'].' updated, '.$bulkResult['removed'].' removed.');
    } elseif ($action === 'save_package') {
        $packageId = (int) ($_POST['package_id'] ?? 0);
        $name = trim($_POST['package_name'] ?? '');
        $guestMin = (int) ($_POST['guest_min'] ?? 0);
        $guestMax = (int) ($_POST['guest_max'] ?? 0);
        if ($name === '') {
            throw new RuntimeException('Package name is required.');
        }
        if ($guestMin < 0 || $guestMax < 0 || $guestMax < $guestMin) {
            throw new RuntimeException('Please enter a valid guest range.');
        }
        $range = $guestMin . ' to ' . $guestMax . ' guests';
        $payload = [
            $name,
            $range,
            $_POST['price'] !== '' ? $_POST['price'] : null,
            min(100, max(0, (float) ($_POST['discount_percent'] ?? 0))),
            trim($_POST['discount_reason'] ?? '') ?: null,
            (int) ($_POST['display_order'] ?? 0),
            isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($packageId > 0) {
            $stmt = db()->prepare('UPDATE event_packages SET package_name=?, guest_range=?, price=?, discount_percent=?, discount_reason=?, display_order=?, is_active=? WHERE id=?');
            $stmt->execute([...$payload, $packageId]);
            set_flash('ok', 'Package updated.');
        } else {
            $stmt = db()->prepare('INSERT INTO event_packages (package_name, guest_range, price, discount_percent, discount_reason, display_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute($payload);
            set_flash('ok', 'Package added.');
        }
    } elseif ($action === 'delete_package') {
        $stmt = db()->prepare('DELETE FROM event_packages WHERE id=?');
        $stmt->execute([(int) $_POST['package_id']]);
        set_flash('ok', 'Package deleted.');
    } elseif ($action === 'replace_referral_code') {
        require_referral_csrf();
        $code = member_referral_code((int)($_POST['booking_id'] ?? 0), true, (int)($_POST['expected_code_id'] ?? 0));
        set_flash('ok', 'New referral code: ' . $code['code'] . '. The previous code is retired.');
    } elseif ($action === 'save_referral_settings') {
        require_referral_csrf();
        $limit = filter_var($_POST['usage_limit'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]);
        if ($limit === false) throw new RuntimeException('Please enter a whole-number usage limit from 1 to 100000.');
        $days = filter_var($_POST['eligibility_days'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>36500]]);
        if ($days === false) throw new RuntimeException('Please enter a valid expiry period (0 means no expiry).');
        db()->prepare("SELECT setting_key FROM rate_card_settings WHERE setting_key='referral_code_usage_limit' FOR UPDATE")->execute();
        $previous = ['usage_limit'=>referral_code_usage_limit(),'eligibility_days'=>referral_eligibility_days()];
        foreach (['referral_code_usage_limit'=>$limit,'referral_eligibility_days'=>$days] as $key=>$value) {
            db()->prepare('UPDATE rate_card_settings SET setting_value=? WHERE setting_key=?')->execute([$value,$key]);
        }
        if (isset($_POST['apply_current'])) {
            db()->prepare("UPDATE referral_codes SET usage_limit=?,status=IF(usage_count>=?,'exhausted','active') WHERE active_booking_id IS NOT NULL")->execute([$limit,$limit]);
        }
        referral_log('settings_updated',null,null,null,json_encode(['previous'=>$previous,'usage_limit'=>$limit,'eligibility_days'=>$days,'apply_current'=>isset($_POST['apply_current'])]));
        set_flash('ok','Referral settings saved. Codes are replaced only by admin. Existing expiry dates are retained; replacement codes use the new expiry period.');
    } elseif ($action === 'save_rate_setting') {
        $key = trim($_POST['setting_key'] ?? '');
        $existingKey = $key !== '';
        $label = trim($_POST['label'] ?? '');
        if ($label === '') {
            throw new RuntimeException('Rule name is required.');
        }
        if ($key === '') {
            $key = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $label));
            $key = trim($key, '_') ?: 'custom_rate';
            $key .= '_' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        if (str_starts_with($key,'referral_')) require_referral_csrf();
        $rawValue = trim((string) ($_POST['setting_value'] ?? ''));
        if ($rawValue === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $rawValue)) throw new RuntimeException('Amount must be a valid positive number.');
        $value = (float) $rawValue;
        validate_payment_schedule_rate($key, $value);
        if ($key === 'referral_code_usage_limit' && ($value < 1 || $value > 100000 || floor($value) !== $value)) throw new RuntimeException('Referral code usage limit must be a whole number from 1 to 100000.');
        $suffix = trim($_POST['suffix'] ?? '') ?: null;
        $displayOrder = isset($_POST['display_order']) ? (int) $_POST['display_order'] : null;
        $insertRate = 'INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
            SELECT ?, ?, ?, ?, COALESCE(?, MAX(display_order) + 1, 1) FROM rate_card_settings';
        if ($existingKey && isset($staff['permissions'])) {
            db()->prepare('UPDATE rate_card_settings SET label=?,setting_value=?,suffix=?,display_order=COALESCE(?,display_order) WHERE setting_key=?')
                ->execute([$label, $value, $suffix, $displayOrder, $key]);
        } elseif (isset($staff['permissions'])) {
            db()->prepare($insertRate)->execute([$key, $label, $value, $suffix, $displayOrder]);
        } else {
            db()->prepare($insertRate . ' ON DUPLICATE KEY UPDATE label=VALUES(label), setting_value=VALUES(setting_value), suffix=VALUES(suffix), display_order=COALESCE(?, rate_card_settings.display_order)')
                ->execute([$key, $label, $value, $suffix, $displayOrder, $displayOrder]);
        }
        if (str_starts_with($key,'referral_')) referral_log('settings_updated',null,null,null,json_encode(['key'=>$key,'value'=>$value,'source'=>'rate_card']));
        set_flash('ok', 'Rate setting updated.');
    } elseif ($action === 'save_rate_settings_bulk') {
        $settings = $_POST['settings'] ?? null;
        if (!is_array($settings) || !$settings) throw new RuntimeException('No rate settings were provided.');
        if (($_POST['list_reordered'] ?? '') === '1') save_admin_list_order('rates', array_keys($settings));
        $stmt = db()->prepare('UPDATE rate_card_settings SET label=?, setting_value=?, suffix=?, display_order=COALESCE(?, display_order) WHERE setting_key=?');
        foreach ($settings as $key => $setting) {
            if (!is_string($key) || !preg_match('/^[a-z0-9_]+$/', $key) || !is_array($setting)) throw new RuntimeException('One of the rate settings is invalid.');
            $label = trim((string) ($setting['label'] ?? ''));
            if ($label === '') throw new RuntimeException('Rule name is required.');
            $rawValue = trim((string) ($setting['setting_value'] ?? ''));
            if ($rawValue === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $rawValue)) throw new RuntimeException('Amount must be a valid positive number.');
            $value = (float) $rawValue;
            validate_payment_schedule_rate($key, $value);
            if ($key === 'referral_code_usage_limit' && ($value < 1 || $value > 100000 || floor($value) !== $value)) throw new RuntimeException('Referral code usage limit must be a whole number from 1 to 100000.');
            $stmt->execute([$label, $value, trim((string) ($setting['suffix'] ?? '')) ?: null, isset($setting['display_order']) ? (int) $setting['display_order'] : null, $key]);
            if (str_starts_with($key, 'referral_')) {
                require_referral_csrf();
                referral_log('settings_updated', null, null, null, json_encode(['key' => $key, 'value' => $value, 'source' => 'rate_card']));
            }
        }
        set_flash('ok', 'All rate settings updated.');
    } elseif ($action === 'delete_rate_setting') {
        $key = trim($_POST['setting_key'] ?? '');
        if ($key === '') {
            throw new RuntimeException('Rate setting is required.');
        }
        if (str_starts_with($key,'referral_')) { require_referral_csrf(); referral_log('settings_deleted',null,null,null,json_encode(['key'=>$key,'source'=>'rate_card','note'=>'Built-in defaults are restored on the next request.'])); }
        $stmt = db()->prepare('DELETE FROM rate_card_settings WHERE setting_key=?');
        $stmt->execute([$key]);
        set_flash('ok', 'Rate setting deleted.');
    } elseif ($action === 'save_term') {
	        $termId = (int) ($_POST['term_id'] ?? 0);
	        $title = trim($_POST['title'] ?? '');
	        $text = trim($_POST['term_text'] ?? '');
	        $isActive = isset($_POST['is_active']) ? 1 : 0;
	        $isBookingRequired = $isActive && isset($_POST['is_booking_required']) ? 1 : 0;
	        if ($title === '' || $text === '') {
	            throw new RuntimeException('Title and terms text are required.');
	        }
	        if ($isBookingRequired) {
	            $stmt = db()->prepare('SELECT COUNT(*) FROM site_terms WHERE is_booking_required=1 AND id<>?');
	            $stmt->execute([$termId]);
	            if ((int) $stmt->fetchColumn() >= 3) {
	                throw new RuntimeException('Only three terms can be marked as Booking check.');
	            }
	        }
	        $payload = [
	            $title,
	            $text,
	            isset($_POST['display_order']) ? (int) $_POST['display_order'] : null,
	            $isBookingRequired,
	            $isActive,
	        ];
	        if ($termId > 0) {
	            $stmt = db()->prepare('UPDATE site_terms SET title=?, term_text=?, display_order=COALESCE(?, display_order), is_booking_required=?, is_active=? WHERE id=?');
	            $stmt->execute([...$payload, $termId]);
	            set_flash('ok', 'Terms updated.');
	        } else {
	            $stmt = db()->prepare('INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active) SELECT ?, ?, COALESCE(?, MAX(display_order) + 1, 1), ?, ? FROM site_terms');
	            $stmt->execute($payload);
            set_flash('ok', 'Terms added.');
        }
    } elseif ($action === 'save_lead') {
        $leadId = (int) ($_POST['lead_id'] ?? 0);
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $phone = preg_replace('/\D+/', '', (string) ($_POST['phone_number'] ?? ''));
        if ($name === '') throw new RuntimeException('Please enter the lead name.');
        if (strlen($phone) < 10) throw new RuntimeException('Please enter a valid mobile number with at least 10 digits.');
        $phone = substr($phone, -10);
        $email = trim((string) ($_POST['email'] ?? ''));
        if ($email !== '' && (strlen($email) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new RuntimeException('Please enter a valid email address for the lead.');
        }
        $source = trim((string) ($_POST['lead_source'] ?? ''));
        if (mb_strlen($source) > 100) throw new RuntimeException('The lead source must be 100 characters or fewer.');
        $eventDateInput = trim((string) ($_POST['preferred_event_date'] ?? ''));
        $eventDate = lead_date_value($eventDateInput);
        if ($eventDateInput !== '' && $eventDate === null) throw new RuntimeException('Please enter a valid preferred event date.');
        $eventChoice = (string) ($_POST['event_type_choice'] ?? '');
        $eventType = $eventChoice === '__other__'
            ? save_custom_booking_occasion($_POST['event_type_custom'] ?? '')
            : ($eventChoice === '' ? null : $eventChoice);
        $allowedLeadStatuses = ['new','contacted','interested','booking_ready','rejected'];
        $leadStatus = (string) ($_POST['lead_status'] ?? 'new');
        if (!in_array($leadStatus, $allowedLeadStatuses, true)) throw new RuntimeException('Please select a valid lead status.');
        $followUpStage = (string) ($_POST['follow_up_stage'] ?? '24h');
        $followUpHours = ['24h'=>24,'48h'=>48,'1week'=>168];
        if ($followUpStage !== 'done' && !isset($followUpHours[$followUpStage])) throw new RuntimeException('Please select a valid follow-up schedule.');
        $followUpDueAt = $followUpStage === 'done' ? null : (new DateTimeImmutable())->modify('+' . $followUpHours[$followUpStage] . ' hours')->format('Y-m-d H:i:s');
        if ($leadId > 0) {
            $existingStmt = db()->prepare('SELECT id,lead_status,follow_up_stage,follow_up_due_at FROM leads WHERE id=? FOR UPDATE');
            $existingStmt->execute([$leadId]);
            $existingLead = $existingStmt->fetch();
            if (!$existingLead) throw new RuntimeException('Lead not found.');
            $leadStatus = $existingLead['lead_status'] === 'converted' ? 'converted' : $leadStatus;
            if ($existingLead['lead_status'] === 'converted') { $followUpStage = $existingLead['follow_up_stage']; $followUpDueAt = $existingLead['follow_up_due_at']; }
            db()->prepare('UPDATE leads SET full_name=?,phone_number=?,email=?,lead_source=?,event_type=?,preferred_event_date=?,lead_status=?,follow_up_stage=?,follow_up_due_at=? WHERE id=?')
                ->execute([$name,$phone,$email ?: null,$source !== '' ? $source : null,$eventType,$eventDate,$leadStatus,$followUpStage,$followUpDueAt,$leadId]);
            set_flash('ok', 'Lead details updated.');
        } else {
            $importKey = hash('sha256', 'manual|' . bin2hex(random_bytes(24)));
            db()->prepare('INSERT INTO leads(import_key,event_type,preferred_event_date,full_name,phone_number,email,lead_source,lead_status,follow_up_stage,follow_up_due_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$importKey,$eventType,$eventDate,$name,$phone,$email ?: null,$source !== '' ? $source : null,$leadStatus,$followUpStage,$followUpDueAt]);
            set_flash('ok', 'Lead added.');
        }
    } elseif ($action === 'delete_lead') {
        ensure_leads_schema();
        $leadId = (int) ($_POST['lead_id'] ?? 0);
        $stmt = db()->prepare('SELECT lead_status FROM leads WHERE id=? FOR UPDATE');
        $stmt->execute([$leadId]);
        $leadStatus = $stmt->fetchColumn();
        if ($leadStatus === false) throw new RuntimeException('Lead not found.');
        if ($leadStatus === 'converted') throw new RuntimeException('A lead linked to a booking cannot be deleted.');
        db()->prepare('DELETE FROM leads WHERE id=?')->execute([$leadId]);
        set_flash('ok', 'Lead deleted.');
    } elseif ($action === 'import_leads') {
        ensure_leads_schema();
        $rows = lead_import_rows();
        if (count($rows) < 2) throw new RuntimeException('The lead file has no data rows.');
        $headers = array_map(static fn ($value) => lead_normalize_header((string) $value), $rows[0]);
        $aliases = ['type_of_event'=>['type_of_event','event_type'],'preferred_event_date'=>['preferred_event_date','event_date'],'full_name'=>['full_name','name'],'phone_number'=>['phone_number','phone']];
        $headerIndex = [];
        foreach ($aliases as $canonical => $names) {
            foreach ($names as $name) if (in_array($name, $headers, true)) { $headerIndex[$canonical] = array_search($name, $headers, true); break; }
            if (!array_key_exists($canonical, $headerIndex)) throw new RuntimeException('The import file is missing the ' . str_replace('_', ' ', $canonical) . ' column.');
        }
        $index = array_flip($headers);
        $headerIndex['lead_source'] = $index['lead_source'] ?? $index['source'] ?? $index['where_did_you_hear_about_us'] ?? -1;
        $headerIndex['email'] = $index['email'] ?? $index['email_address'] ?? -1;
        $columns = ['id','created_time','ad_id','ad_name','adset_id','adset_name','campaign_id','campaign_name','form_id','form_name','is_organic','platform','lead_source','type_of_event','preferred_event_date','full_name','phone_number','email'];
        $sql = 'INSERT INTO leads (import_key,source_lead_id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,form_name,is_organic,platform,lead_source,event_type,preferred_event_date,full_name,phone_number,email)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE created_time=VALUES(created_time),ad_id=VALUES(ad_id),ad_name=VALUES(ad_name),adset_id=VALUES(adset_id),adset_name=VALUES(adset_name),
                campaign_id=COALESCE(VALUES(campaign_id),campaign_id),campaign_name=COALESCE(VALUES(campaign_name),campaign_name),form_id=VALUES(form_id),
                form_name=VALUES(form_name),is_organic=VALUES(is_organic),platform=COALESCE(VALUES(platform),platform),lead_source=COALESCE(VALUES(lead_source),lead_source),
                event_type=VALUES(event_type),preferred_event_date=VALUES(preferred_event_date),full_name=VALUES(full_name),phone_number=VALUES(phone_number),email=COALESCE(VALUES(email),email)';
        $stmt = db()->prepare($sql); $imported = $skipped = 0;
        foreach (array_slice($rows, 1) as $row) {
            $data = [];
            foreach ($columns as $column) {
                $sourceIndex = $headerIndex[$column] ?? ($index[$column] ?? -1);
                $data[$column] = trim((string) ($row[$sourceIndex] ?? ''));
            }
            if ($data['full_name'] === '' && $data['phone_number'] === '') continue;
            $phone = preg_replace('/\D+/', '', $data['phone_number']);
            if ($data['full_name'] === '' || strlen($phone) < 10) { $skipped++; continue; }
            $phone = substr($phone, -10); $date = lead_date_value($data['preferred_event_date']);
            // Keep existing import keys stable so older files can be reimported without duplicating leads.
            $key = hash('sha256', ($data['id'] ?: $phone . '|' . $data['created_time']) . '|' . $data['campaign_id']);
            $email = strlen($data['email']) <= 160 && filter_var($data['email'], FILTER_VALIDATE_EMAIL) ? $data['email'] : null;
            $stmt->execute([$key,$data['id'] ?: null,$data['created_time'] ?: null,$data['ad_id'] ?: null,$data['ad_name'] ?: null,$data['adset_id'] ?: null,$data['adset_name'] ?: null,$data['campaign_id'] ?: null,$data['campaign_name'] ?: null,$data['form_id'] ?: null,$data['form_name'] ?: null,$data['is_organic'] ?: null,mb_substr($data['platform'],0,80) ?: null,mb_substr($data['lead_source'],0,100) ?: null,$data['type_of_event'] ?: null,$date,$data['full_name'],$phone,$email]);
            $imported++;
        }
        set_flash('ok', $imported . ' leads imported.' . ($skipped ? ' ' . $skipped . ' rows skipped because name or phone was invalid.' : ''));
    } elseif ($action === 'update_lead_status') {
        ensure_leads_schema(); $leadId = (int) ($_POST['lead_id'] ?? 0); $status = (string) ($_POST['lead_status'] ?? 'new');
        if (!in_array($status, ['new','contacted','interested','booking_ready','rejected'], true)) throw new RuntimeException('Please select a valid lead status.');
        db()->prepare('UPDATE leads SET lead_status=? WHERE id=? AND lead_status<>"converted"')->execute([$status, $leadId]);
        $check = db()->prepare('SELECT lead_status FROM leads WHERE id=?'); $check->execute([$leadId]);
        if ($check->fetchColumn() === false) throw new RuntimeException('Lead not found.');
        set_flash('ok', 'Lead status updated.');
    } elseif ($action === 'update_lead_followup') {
        ensure_leads_schema(); $leadId = (int) ($_POST['lead_id'] ?? 0); $stage = (string) ($_POST['follow_up_stage'] ?? '24h');
        $hours = ['24h'=>24,'48h'=>48,'1week'=>168];
        if ($stage !== 'done' && !isset($hours[$stage])) throw new RuntimeException('Please select a valid follow-up schedule.');
        $stmt = db()->prepare("UPDATE leads SET follow_up_stage=?,follow_up_due_at=? WHERE id=? AND lead_status NOT IN ('converted','rejected')");
        $dueAt = $stage === 'done' ? null : (new DateTimeImmutable())->modify('+' . $hours[$stage] . ' hours')->format('Y-m-d H:i:s');
        $stmt->execute([$stage,$dueAt,$leadId]);
        $check = db()->prepare('SELECT id FROM leads WHERE id=?'); $check->execute([$leadId]);
        if (!$check->fetchColumn()) throw new RuntimeException('Lead not found.');
        set_flash('ok', $stage === 'done' ? 'Follow-up marked complete.' : 'Next follow-up scheduled.');
    } elseif ($action === 'convert_lead_to_booking') {
        ensure_leads_schema(); ensure_package_schema(); $leadId = (int) ($_POST['lead_id'] ?? 0); $packageId = (int) ($_POST['package_id'] ?? 0);
        $stmt = db()->prepare('SELECT * FROM leads WHERE id=? FOR UPDATE'); $stmt->execute([$leadId]); $lead = $stmt->fetch();
        if (!$lead || $lead['lead_status'] === 'converted') throw new RuntimeException('This lead is not available for booking conversion.');
        if (!$lead['preferred_event_date'] || new DateTimeImmutable($lead['preferred_event_date']) < new DateTimeImmutable('today')) throw new RuntimeException('This lead needs a future preferred event date before it can be moved to bookings.');
        $package = db()->prepare('SELECT id,price FROM event_packages WHERE id=? AND is_active=1'); $package->execute([$packageId]); $packageRow = $package->fetch(); if (!$packageRow) throw new RuntimeException('Please select an active package.');
        $dateCheck = db()->prepare("SELECT id FROM event_bookings WHERE event_date=? AND booking_status<>'cancelled' FOR UPDATE"); $dateCheck->execute([$lead['preferred_event_date']]); if ($dateCheck->fetchColumn()) throw new RuntimeException('This preferred event date is already on hold or booked.');
        $reference = generate_unique_booking_reference((string) $lead['full_name']);
        db()->prepare("INSERT INTO event_bookings (booking_reference,client_name,phone,email,lead_source,event_date,event_type,package_id,booking_status,payment_status,proposal_amount,created_by,note) VALUES (?,?,?,?,?,?,?,?, 'pending','pending',?,'admin',?)")
            ->execute([$reference,$lead['full_name'],$lead['phone_number'],$lead['email'],mb_substr(lead_source_label($lead),0,100) ?: null,$lead['preferred_event_date'],$lead['event_type'] ?: null,$packageId,$packageRow['price'],($lead['note'] ?? '') ?: ('Converted from lead #' . $leadId)]);
        $bookingId = (int) db()->lastInsertId(); member_referral_code($bookingId); db()->prepare("UPDATE leads SET lead_status='converted',booking_id=? WHERE id=?")->execute([$bookingId,$leadId]); set_flash('ok', 'Lead moved to booking ' . $reference . '.');
        if (!isset($staff['permissions']) || employee_can_access($staff, 'bookings')) {
            $back = app_url('booking-form.php', 'admin') . '?id=' . $bookingId . '#payments';
        }
    } elseif ($action === 'save_terms_bulk') {
        $terms = $_POST['terms'] ?? null;
        if (!is_array($terms) || !$terms) throw new RuntimeException('No terms were provided.');
        if (($_POST['list_reordered'] ?? '') === '1') save_admin_list_order('terms', array_keys($terms));
        $stmt = db()->prepare('UPDATE site_terms SET title=?, term_text=?, display_order=COALESCE(?, display_order), is_booking_required=?, is_active=? WHERE id=?');
        foreach ($terms as $termId => $term) {
            if (!ctype_digit((string) $termId) || !is_array($term)) throw new RuntimeException('One of the terms is invalid.');
            $title = trim((string) ($term['title'] ?? ''));
            $text = trim((string) ($term['term_text'] ?? ''));
            if ($title === '' || $text === '') throw new RuntimeException('Title and terms text are required.');
            $active = isset($term['is_active']) ? 1 : 0;
            $bookingRequired = $active && isset($term['is_booking_required']) ? 1 : 0;
            $stmt->execute([$title, $text, isset($term['display_order']) ? (int) $term['display_order'] : null, $bookingRequired, $active, (int) $termId]);
        }
        if ((int) db()->query('SELECT COUNT(*) FROM site_terms WHERE is_active=1 AND is_booking_required=1')->fetchColumn() > 3) {
            throw new RuntimeException('Only three terms can be marked as Booking check.');
        }
        set_flash('ok', 'All terms updated.');
    } elseif ($action === 'delete_term') {
        $stmt = db()->prepare('DELETE FROM site_terms WHERE id=?');
        $stmt->execute([(int) $_POST['term_id']]);
        set_flash('ok', 'Terms deleted.');
    } else throw new RuntimeException('This admin action is not supported. Please refresh the page and try again.');
    if (in_array($action, $chargeActions, true)) {
        sync_booking_payment($paymentBookingId);
    }
    if (db()->inTransaction()) {
        if ($referralTransaction) sync_cancelled_referrals();
        db()->commit();
    }
    notify_admin_action((string)$action, $_POST, $mailContext, (int)($bookingId ?? 0));
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    $actionError = $reviewRequestJson && (!($e instanceof RuntimeException) || $e instanceof PDOException)
        ? 'The review request could not be queued. Please try again.'
        : $e->getMessage();
    if ($paymentOperation !== null && (!($e instanceof RuntimeException) || $e instanceof PDOException)) {
        error_log('Anantha Payments (' . $action . '): ' . $e->getMessage());
        $actionError = 'Could not ' . $paymentOperation . '. Please try again.';
    }
    if (!$reviewRequestJson) set_flash('error', $actionError);
}

if ($reviewRequestJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($actionError !== '') http_response_code(422);
    echo json_encode(['ok' => $actionError === '', 'error' => $actionError]);
    exit;
}
if($bulkJson){
    header('Content-Type: application/json');header('Cache-Control: no-store');
    if($actionError!==''){http_response_code(422);unset($_SESSION['flash']);}
    echo json_encode(['ok'=>$actionError==='','error'=>$actionError,'counts'=>$bulkResult ?? null]);exit;
}
if (isset($_SESSION['flash'])) {
    $backFragment = parse_url($back, PHP_URL_FRAGMENT);
    if ($backFragment === 'payments') {
        $_SESSION['flash']['section'] = 'payments';
    } elseif ($action === 'update_payment' && $backFragment === 'paymentHistoryDialog') {
        $_SESSION['flash']['section'] = 'payment-history';
    }
}
redirect($back);
