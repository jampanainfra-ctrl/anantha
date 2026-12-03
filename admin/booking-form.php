<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/booking_occasions.php';
$staff = require_staff('bookings');
$canAddBooking = staff_control_available('bookings', 'add');
$canEditBooking = staff_control_available('bookings', 'edit');
$canRemoveConsumedItems = staff_control_available('bookings', 'delete');
$bookingId = (int) ($_GET['id'] ?? 0);
if ($bookingId < 1 && !$canAddBooking) staff_forbidden();
admin_page_start('Booking Details', 'bookings');
$ready = db_ready();
if ($ready) {
    ensure_booking_enquiry_schema();
    ensure_payment_verification_schema();
    ensure_package_schema();
    ensure_event_inspection_schema();
    ensure_referral_schema();
    ensure_pricing_history_schema();
    ensure_booking_review_schema();
    ensure_customer_wallet_schema();
}

$booking = null;
$payments = [];
$inspection = null;
$penalties = [];
$consumedItems = [];
$referrals = [];
$referrerBooking = null;
$packages = $ready ? active_packages() : [];
$packageRules = [];
foreach ($packages as $package) {
    [$minGuests, $maxGuests] = package_guest_bounds((string) $package['guest_range'], (int) rate_setting_value('maximum_capacity', 300));
    $packageRules[(int) $package['id']] = ['min' => $minGuests, 'max' => $maxGuests];
}
$referralEligibilityDays = $ready ? referral_eligibility_days() : 60;
$defaultReferralBonus = referral_completion_reward();
$defaultNewMemberBonus = $ready ? rate_setting_value('referral_new_member_bonus', 2000) : 2000;
$referralBonusCap = $ready ? rate_setting_value('referral_bonus_cap', 5000) : 5000;
$referralMaxCount = $ready ? (int) rate_setting_value('referral_max_count', 5) : 5;
$paidCents = 0;
$paymentHistoryTotal = 0.0;
$penaltyCents = 0;
$consumedCents = 0;
$acceptedTerms = [];
$today = new DateTimeImmutable('today');

if ($ready && $bookingId > 0) {
    $stmt = db()->prepare("SELECT b.*, p.package_name, p.guest_range, p.price AS package_price FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=?");
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch() ?: null;
    if (!$booking) {
        set_flash('error', 'Booking not found.');
        redirect('bookings.php');
    }

    $stmt = db()->prepare("SELECT * FROM payments WHERE booking_id=? ORDER BY paid_on DESC, id DESC");
    $stmt->execute([$bookingId]);
    $payments = $stmt->fetchAll();
    foreach ($payments as $payment) {
        if (($payment['verification_status'] ?? '') !== 'rejected') {
            $paymentHistoryTotal += (float) $payment['amount'] * ($payment['entry_type'] === 'refund' ? -1 : 1);
        }
    }

    $stmt = db()->prepare("SELECT COALESCE(SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END),0) FROM payments WHERE booking_id=? AND verification_status='verified'");
    $stmt->execute([$bookingId]);
    $paidCents = booking_paid_cents($stmt->fetchColumn());

    $stmt = db()->prepare("SELECT * FROM event_inspections WHERE booking_id=?");
    $stmt->execute([$bookingId]);
    $inspection = $stmt->fetch() ?: null;

    $stmt = db()->prepare("SELECT * FROM event_penalties WHERE booking_id=? ORDER BY created_at DESC, id DESC");
    $stmt->execute([$bookingId]);
    $attachmentStmt = db()->prepare('SELECT * FROM event_penalty_attachments WHERE penalty_id=? ORDER BY id');
    foreach ($stmt->fetchAll() as $charge) {
        $amount = pricing_money_cents($charge['amount']);
        if ($charge['consumed_unit_price'] !== null) {
            $consumedItems[] = $charge;
            $consumedCents += $amount;
            continue;
        }
        $attachmentStmt->execute([(int) $charge['id']]);
        $charge['attachments'] = $attachmentStmt->fetchAll();
        $penalties[] = $charge;
        $penaltyCents += $amount;
    }

    $acceptedTerms = json_decode((string) ($booking['accepted_terms_snapshot'] ?? ''), true);
    if (!is_array($acceptedTerms)) {
        $acceptedTerms = [];
    }

    if (!empty($booking['booking_reference'])) {
        $stmt = db()->prepare('SELECT b.id,b.booking_reference,b.client_name,b.event_date,b.event_type,b.referral_eligible,b.referral_referrer_bonus,b.referral_referred_bonus FROM event_bookings b JOIN referral_uses u ON u.referred_booking_id=b.id WHERE u.referrer_booking_id=? AND u.status="applied" ORDER BY b.created_at DESC,b.id DESC');
        $stmt->execute([$bookingId]);
        $referrals = $stmt->fetchAll();
    }
    if (!empty($booking['referred_by_reference'])) {
        $stmt = db()->prepare('SELECT b.id,b.booking_reference,b.client_name,b.event_date,b.event_type FROM referral_codes c JOIN event_bookings b ON b.id=c.booking_id WHERE c.code=? LIMIT 1');
        $stmt->execute([$booking['referred_by_reference']]);
        $referrerBooking = $stmt->fetch() ?: null;
    }
}

$memberReferralCode = null;
if ($ready && $bookingId > 0) {
    if (!isset($staff['permissions'])) {
        $memberReferralCode = member_referral_code($bookingId);
    } else {
        $codeStmt = db()->prepare('SELECT * FROM referral_codes WHERE active_booking_id=?');
        $codeStmt->execute([$bookingId]);
        $memberReferralCode = $codeStmt->fetch() ?: null;
    }
}
$reviewWorkflow = $ready && $bookingId > 0 ? booking_review_workflow($bookingId) : null;
$moderationReview = $booking ? booking_review_for_moderation($bookingId) : null;
$isEdit = (bool) $booking;
$selectedOccasion = $booking['event_type'] ?? '';
$occasionOptions = booking_occasion_options($ready, $selectedOccasion);
$walletBalance = $ready && $isEdit ? wallet_customer_balance((string) $booking['phone']) : 0.0;
$walletEntries = $ready && $isEdit ? wallet_customer_entries((string) $booking['phone']) : [];
$selectedBookingStatus = $booking['booking_status'] ?? 'pending';
if (in_array($selectedBookingStatus, ['proposal_sent', 'event_happening'], true)) {
    $selectedBookingStatus = 'confirmed';
}
$reviewRequested = !empty($reviewWorkflow['requested_at']);
$reviewSubmitted = !empty($reviewWorkflow['submitted_at']);
$canRequestReview = $isEdit && $canAddBooking && !$moderationReview && !$reviewSubmitted;
$reviewRequestStatus = $reviewSubmitted ? 'Review received' : ($reviewRequested ? 'Requested' : ($selectedBookingStatus === 'event_over' ? 'Awaiting request' : 'Not due'));
$reviewRequestOverride = $reviewSubmitted ? '' : ($booking['review_request_status'] ?? '');
$selectedPaymentStatus = $booking['payment_status'] ?? 'pending';
if ($selectedPaymentStatus === 'partial_paid') {
    $selectedPaymentStatus = 'advance_paid';
}
$pricing = booking_price_summary($booking);
$proposalInputAmount = booking_venue_amount($booking) ?? '';
$savedRateSnapshot=$pricing['rate_snapshot'];
$currentRateCatalog=$ready?booking_rate_catalog():[];
$previewRateCatalog=$savedRateSnapshot['catalog']??$currentRateCatalog;
$extraRateChoices=array_replace($currentRateCatalog['extras']??[],$savedRateSnapshot['catalog']['extras']??[]);
$selectedExtraCharges=[];$savedExtraQuantities=[];
foreach($savedRateSnapshot['items']??[]as$item){if(!in_array($item['key'],['cleaning','security_deposit','electricity'],true)){$selectedExtraCharges[]=$item['key'];$savedExtraQuantities[$item['key']]=$item['quantity'];}}
$pricingHistory=[];
if($ready&&$bookingId>0){$historyStmt=db()->prepare('SELECT * FROM booking_pricing_history WHERE booking_id=? ORDER BY id DESC LIMIT 10');$historyStmt->execute([$bookingId]);$pricingHistory=$historyStmt->fetchAll();}
$paidTotal = $paidCents / 100;
$penaltyTotal = $penaltyCents / 100;
$chargeCents = $penaltyCents + $consumedCents;
$balance = booking_balance_cents($pricing['net_cents'], 0, $paidCents) / 100;
$dueCents = booking_balance_cents($pricing['net_cents'], $chargeCents, $paidCents);
$clientDue = $dueCents / 100;
$paymentSchedule = $isEdit ? booking_payment_schedule($booking, $pricing, $dueCents, $paidCents) : null;
$razorpayConfigured = razorpay_configured();
$canUseRazorpay = $isEdit && $canAddBooking && $razorpayConfigured && booking_has_payable_balance($booking, $chargeCents, $dueCents);
$pageTitle = $isEdit ? ($booking['client_name'] . ' Booking') : 'Add New Booking';
$penaltyMessage = '';
$clientWhatsappDigits = '';
if ($isEdit) {
    $clientWhatsappDigits = preg_replace('/\D+/', '', $booking['whatsapp_number'] ?: $booking['phone']);
    if (strlen($clientWhatsappDigits) === 10) {
        $clientWhatsappDigits = '91' . $clientWhatsappDigits;
    }
    $lines = [];
    foreach ($penalties as $penalty) {
        $lines[] = '- ' . $penalty['penalty_title'] . ': Rs ' . number_format((float) $penalty['amount']) . ' - ' . $penalty['penalty_reason'];
    }
    foreach ($consumedItems as $item) {
        $lines[] = '- Consumed item: ' . $item['penalty_title'] . ' - Rs ' . number_format((float) $item['amount'], 2);
    }
    $penaltyMessage = "Hi {$booking['client_name']}, after the event inspection for {$booking['event_type']} on " . date('d M Y', strtotime($booking['event_date'])) . ", these recoverable charges were recorded:\n"
        . ($lines ? implode("\n", $lines) . "\n" : "No penalty items added yet.\n")
        . "Penalty total: Rs " . number_format($penaltyTotal) . "\n"
        . ($consumedItems ? "Consumed items total: Rs " . number_format($consumedCents / 100, 2) . "\n" : '')
        . "Pending booking balance: Rs " . number_format($balance,2) . "\n"
        . "Total amount due: Rs " . number_format($clientDue,2) . "\n"
        . "Refundable security deposit is settled after inspection as per venue terms.";
}
?>
<style>
  .top{margin-bottom:14px!important;gap:14px!important}
  .top h1{font-size:2rem!important;line-height:1.1!important;margin-bottom:5px!important}
  .top>div>p{font-size:.82rem!important;margin:4px 0!important}
  .booking-heading-details{gap:5px!important;margin-top:6px!important}
  .booking-heading-details span{padding:5px 8px!important;font-size:.72rem!important}
  .booking-heading-details strong{font-size:.63rem!important}
  .card.tab-screen{padding:14px!important}
  .tab-label{padding:10px 16px!important;font-size:.82rem!important}
.booking-information-statuses{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.booking-review-status-label{display:block;color:#56645d;font-size:12px;font-weight:700}
.booking-review-status-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:6px;min-height:38px}
.booking-review-status-row select{flex:1 1 180px;width:auto;margin-top:0}
#bookingReviewRequestError:not([hidden]){display:block}
.admin-bookings .main .booking-review-status-row .booking-review-send{min-height:34px;padding:6px 12px;border-color:#295d46;border-radius:7px;background:#295d46;color:#fff}
.admin-bookings .main .booking-review-status-row .booking-review-send:hover{background:#194532;border-color:#194532;transform:none}
.admin-bookings .main .booking-review-status-row .booking-review-send:focus-visible{outline:2px solid #295d46;outline-offset:3px;transform:none}
@media (max-width: 640px) {
  .booking-information-statuses { grid-template-columns: minmax(0, 1fr); }
  .admin-bookings .main .booking-review-status-row .booking-review-send { min-height: 44px; }
  .tab-screen > .tab-buttons { flex-flow: row wrap; padding: 10px 0; }
  .admin-bookings .main .tab-screen > .tab-buttons > label {
    display: grid;
    flex: 1 1 calc((100% - 8px) / 2);
    min-height: 44px;
    place-items: center;
    padding: 8px;
    text-align: center;
  }
}
#tab-info:focus-visible ~ .tab-buttons [for="tab-info"],
#tab-payments:focus-visible ~ .tab-buttons [for="tab-payments"],
#tab-inspection:focus-visible ~ .tab-buttons [for="tab-inspection"],
#tab-terms:focus-visible ~ .tab-buttons [for="tab-terms"],
#tab-referrals:focus-visible ~ .tab-buttons [for="tab-referrals"] {
  outline: 2px solid #a56b22;
  outline-offset: 2px;
}
.booking-aadhaar-field { grid-column: span 2; }
@media (max-width: 820px) { .booking-aadhaar-field { grid-column: 1 / -1; } }
</style>
<div class="top">
  <div><h1><?php echo h($pageTitle); ?></h1><?php if ($isEdit): ?><p class="booking-heading-details"><span><strong>Customer ID</strong> <?php echo h($booking['phone'] ?? ''); ?></span><span><strong>Reference code</strong> <?php echo h($booking['booking_reference'] ?? ('#' . (int) $bookingId)); ?></span><span><strong>Event Date</strong> <?php echo h(date('d M Y', strtotime($booking['event_date']))); ?></span></p><?php else: ?><p><?php echo 'First save the booking information, then add payment details.'; ?></p><?php endif; ?><?php if(!empty($booking['returning_customer_booking_id'])): ?><p>Returning customer &middot; <a href="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo (int)$booking['returning_customer_booking_id']; ?>">View previous booking</a></p><?php endif; ?></div>
  <a class="btn" href="<?php echo h(app_url('bookings.php', 'admin')); ?>">Back to Grid</a>
</div>
<?php
$paymentFlash = $isEdit && ($_SESSION['flash']['section'] ?? '') === 'payments';
$paymentHistoryFlash = $isEdit && ($_SESSION['flash']['section'] ?? '') === 'payment-history';
$paymentTabActive = $paymentFlash || $paymentHistoryFlash;
?>
<?php if (!$paymentTabActive) show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql in phpMyAdmin first.</div><?php endif; ?>

<?php if ($isEdit): ?>
<dl class="booking-overview" aria-label="Saved booking and payment summary">
  <div class="booking-overview__item"><dt>Venue before discount</dt><dd>&#8377;<?= h(number_format($pricing['gross'], 2)) ?></dd></div>
  <div class="booking-overview__item booking-overview__discount"><dt>Discount</dt><dd>&#8377;<?= h(number_format($pricing['discount'], 2)) ?></dd></div>
  <div class="booking-overview__item booking-overview__paid"><dt>Verified payments</dt><dd>&#8377;<?= h(number_format($paidTotal, 2)) ?></dd></div>
  <div class="booking-overview__item booking-overview__due"><dt>Balance due</dt><dd>&#8377;<?= h(number_format($clientDue, 2)) ?></dd></div>
</dl>
<?php endif; ?>

<section class="card tab-screen">
  <input class="tab-input" type="radio" name="booking_tabs" id="tab-info" <?= $paymentTabActive ? '' : 'checked' ?>>
  <input class="tab-input" type="radio" name="booking_tabs" id="tab-payments" <?= $paymentTabActive ? 'checked' : '' ?>>
	  <input class="tab-input" type="radio" name="booking_tabs" id="tab-inspection">
	  <input class="tab-input" type="radio" name="booking_tabs" id="tab-terms">
	  <input class="tab-input" type="radio" name="booking_tabs" id="tab-referrals">
	  <div class="tab-buttons">
	    <label for="tab-info">Information</label>
	    <label for="tab-payments">Payments</label>
	    <label for="tab-inspection">Inspection</label>
	    <label for="tab-terms">Terms</label>
	    <label for="tab-referrals">Referrals</label>
	  </div>

  <div class="tab-panel info-panel">
    <div class="section-head"><div><h2>Event Details</h2><p>Enter the occasion details first. These details appear in the booking grid.</p></div></div>
    <form class="form-grid friendly-form" method="POST" enctype="multipart/form-data" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
      <input type="hidden" name="action" value="save_booking_details">
      <input type="hidden" name="booking_id" value="<?php echo (int) $bookingId; ?>">
      <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin') . ($isEdit ? '?id=' . $bookingId : '')); ?>">
      <label>Event date<input type="date" name="event_date" id="bookingEventDate" value="<?php echo h($booking['event_date'] ?? ''); ?>" required aria-describedby="bookingDateHint bookingEventDateError"><span class="field-warning err" id="bookingEventDateError" aria-live="polite"></span></label>
      <label>Occasion
        <select name="event_type_choice" id="bookingOccasion">
          <option value="">Select occasion</option>
          <?php foreach ($occasionOptions as $occasion): ?>
            <option value="<?php echo h($occasion); ?>" <?php echo $selectedOccasion === $occasion ? 'selected' : ''; ?>><?php echo h($occasion); ?></option>
          <?php endforeach; ?>
          <option value="__other__">Other (enter a new occasion)</option>
        </select>
        <input id="bookingCustomOccasion" name="event_type_custom" type="text" maxlength="120" aria-label="Custom occasion" placeholder="Enter occasion" style="display:none;margin-top:8px">
        <span class="form-note">New occasions you save appear on the website and in admin.</span>
      </label>
      <label>Guests<input type="number" name="guests" id="adminGuestInput" min="1" value="<?php echo h($booking['guests'] ?? ''); ?>"></label>
      <label>Package<select name="package_id" id="adminPackageSelect"><option value="">Select package</option><?php foreach ($packages as $package): ?><?php $rule = $packageRules[(int) $package['id']]; ?><option value="<?php echo (int) $package['id']; ?>" data-min="<?php echo (int) $rule['min']; ?>" data-max="<?php echo (int) $rule['max']; ?>" <?php echo (int) ($booking['package_id'] ?? 0) === (int) $package['id'] ? 'selected' : ''; ?>><?php echo h($package['package_name'] . ' - ' . $package['guest_range']); ?></option><?php endforeach; ?></select><span class="form-note" id="adminPackageHint">Package updates automatically from guests.</span></label>
      <div class="section-head full"><div><h2>Contact Details</h2><p>Customer contact and address information.</p></div></div>
      <label>Customer name<input name="client_name" value="<?php echo h($booking['client_name'] ?? ''); ?>" required></label>
		      <label>Phone number<input name="phone" id="adminPhoneNumber" value="<?php echo h($booking['phone'] ?? ''); ?>" required><span class="field-warning err" id="adminContactWarning"></span></label>
			      <label>WhatsApp number<input name="whatsapp_number" id="adminWhatsappNumber" value="<?php echo h($booking['whatsapp_number'] ?? ''); ?>"><span class="same-number"><input type="checkbox" id="adminSameAsPhone"> Same as phone number</span><span class="field-warning err" id="adminWhatsappWarning"></span></label>
			      <label>Email<input name="email" type="email" id="adminEmailAddress" value="<?php echo h($booking['email'] ?? ''); ?>"><span class="field-warning err" id="adminEmailWarning"></span></label>
      <label>Date of birth (optional)<input type="date" name="date_of_birth" autocomplete="off" max="<?= h(latest_date_of_birth()) ?>" value="<?= h($booking['date_of_birth'] ?? '') ?>"></label>
      <label>Aadhaar number<input name="aadhaar_number" value="<?php echo h($booking['aadhaar_number'] ?? ''); ?>"></label>
        <label>Where did you hear about us?
          <?php
          $savedLeadSource = (string) ($booking['lead_source'] ?? '');
          $leadSources = ['Friend or family','Instagram','Google Maps','Google Search','Facebook','Website','Other'];
          if ($savedLeadSource !== '' && !in_array($savedLeadSource, $leadSources, true)) $leadSources[] = $savedLeadSource;
          ?>
          <select name="lead_source">
            <option value="">Please select</option>
            <?php foreach ($leadSources as $source): ?>
              <option value="<?= h($source) ?>" <?= $savedLeadSource === $source ? 'selected' : '' ?>><?= h($source) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
			      <label>Referred by<input name="referred_by_reference" id="adminReferredBy" value="<?php echo h($booking['referred_by_reference'] ?? ''); ?>" placeholder="Please enter current referral code or member phone"><span class="form-note">Optional. Eligible for <?php echo $referralEligibilityDays > 0 ? (int) $referralEligibilityDays . ' days after the referrer event' : 'unlimited days'; ?>.</span><span class="field-warning" id="adminReferredByResult"></span></label>
	      <div class="pin-code-field">
	        <label>PIN code<input name="pin_code" id="adminPinCode" data-pin-lookup="<?php echo h(app_url('api/pincode.php')); ?>" aria-describedby="adminPinHint" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" value="<?php echo h($booking['pin_code'] ?? ''); ?>"></label>
	        <span class="form-note" id="adminPinHint" role="status">Enter 6 digits to look up the area.</span>
	        <button type="button" class="pin-area-link" data-choose-pin-area aria-haspopup="dialog" aria-controls="pinAreaPicker" hidden>Choose an area</button>
	      </div>
      <label>Area / village<input name="area_from" id="adminAreaFrom" value="<?php echo h($booking['area_from'] ?? ''); ?>"></label>
      <label>City / district<input name="city_district" id="adminCityDistrict" value="<?php echo h($booking['city_district'] ?? ''); ?>"></label>
      <label>State<input name="client_state" id="adminClientState" value="<?php echo h($booking['client_state'] ?? ''); ?>"></label>
      <?php $savedAadhaarUrl = empty($booking['aadhaar_image']) ? '' : app_url('../api/client-document.php', 'admin') . '?booking_id=' . $bookingId; ?>
      <div class="booking-aadhaar-field">
        <?php document_preview_upload('aadhaar_image', 'Aadhaar image (PNG)', 'image/png,.png', 5, $savedAadhaarUrl, 'PNG only, up to 5 MB.'); ?>
      </div>
      <div class="booking-information-statuses full" id="booking-review">
        <label>Booking status<select name="booking_status"><?php foreach (booking_statuses() as $key => $label): ?><option value="<?php echo h($key); ?>" <?php echo $selectedBookingStatus === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option><?php endforeach; ?></select></label>
        <?php if ($moderationReview): ?>
          <input type="hidden" name="booking_review_id" value="<?php echo (int) $moderationReview['id']; ?>">
          <input type="hidden" name="previous_review_status" value="<?php echo h($moderationReview['status']); ?>">
          <label>Review status
            <select name="review_status" <?= staff_control_available('reviews', 'edit') ? '' : 'disabled' ?>>
              <?php foreach (booking_review_statuses() as $key => $label): ?>
                <option value="<?php echo h($key); ?>" <?php echo $moderationReview['status'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php else: ?>
          <div>
            <label class="booking-review-status-label" for="bookingReviewStatus">Review status</label>
            <input type="hidden" id="previousReviewRequestStatus" name="previous_review_request_override" value="<?= h($reviewRequestOverride) ?>">
            <div class="booking-review-status-row">
              <select name="review_request_override" id="bookingReviewStatus" aria-describedby="bookingReviewStatusHint"
                <?= $reviewSubmitted || !staff_control_available('reviews', 'edit') ? 'disabled' : '' ?>>
                <option value="" <?= $reviewRequestOverride === '' ? 'selected' : '' ?>><?= h($reviewRequestStatus) ?> (automatic)</option>
                <?php foreach (booking_review_request_statuses() as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $reviewRequestOverride === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
              <?php if ($canRequestReview): ?>
                <button class="btn booking-review-send" type="submit" form="bookingReviewRequestForm" aria-label="<?php echo $reviewRequested ? 'Resend' : 'Send'; ?> review request" aria-describedby="bookingReviewStatusHint"><?php echo $reviewRequested ? 'Resend' : 'Send'; ?></button>
              <?php endif; ?>
            </div>
            <span class="form-note" id="bookingReviewStatusHint"><?php
              if (!$isEdit) echo 'Save the booking before requesting a review.';
              elseif ($reviewSubmitted) echo 'The customer has submitted their review.';
              elseif ($selectedBookingStatus !== 'event_over') echo 'Save the booking as Completed before sending a review request.';
              elseif ($reviewRequested) echo 'The request was queued for email delivery. Awaiting the customer’s review.';
              elseif (!filter_var($booking['email'] ?? '', FILTER_VALIDATE_EMAIL)) echo 'Save a valid customer email before sending.';
              else echo 'Send a review link to the customer’s saved email.';
            ?></span>
            <span class="field-warning err" id="bookingReviewRequestError" role="alert" hidden></span>
          </div>
        <?php endif; ?>
      </div>
      <label class="full">Extra notes<textarea name="note" rows="4"><?php echo h($booking['note'] ?? ''); ?></textarea></label>
      <div class="booking-date-picker full" id="bookingDatePicker" data-initial-date="<?php echo h($booking['event_date'] ?? ''); ?>">
        <div class="booking-date-head">
          <div>
            <span class="eyebrow-text">Availability calendar</span>
            <h3 id="bookingCalendarTitle"><?php echo h(date('F Y', strtotime($booking['event_date'] ?? 'today'))); ?></h3>
          </div>
          <div class="booking-date-actions">
            <button type="button" id="bookingPrevMonth" aria-label="Previous month">&lsaquo;</button>
            <button type="button" id="bookingNextMonth" aria-label="Next month">&rsaquo;</button>
          </div>
        </div>
        <div class="booking-date-week">
          <span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span>
        </div>
        <div class="booking-date-grid" id="bookingDateGrid"></div>
        <div class="booking-date-legend"><span><i class="available"></i>Available</span><span><i class="booked"></i>Booked</span></div>
        <p class="form-note" id="bookingDateHint" aria-live="polite">Choose any available date, including a previous date. Dates already booked or on hold cannot be selected.</p>
      </div>
      <button class="btn gold" <?php echo !$ready ? 'disabled' : ''; ?>>Save Information</button>
    </form>
    <?php if ($canRequestReview): ?>
      <form id="bookingReviewRequestForm" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
        <input type="hidden" name="action" value="request_booking_review">
        <input type="hidden" name="booking_id" value="<?php echo (int) $bookingId; ?>">
        <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin') . '?id=' . $bookingId . '#booking-review'); ?>">
        <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
      </form>
    <?php endif; ?>
  </div>

  <div class="tab-panel payment-panel" id="payments">
    <div class="payment-screen-heading"><div><h2>Payments</h2><?php if($isEdit): ?><div class="booking-document-links"><a class="btn" target="_blank" href="<?php echo h(app_url('booking-document.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>&amp;type=quotation"><i class="fa-solid fa-file-lines" aria-hidden="true"></i> Quotation</a><a class="btn" target="_blank" href="<?php echo h(app_url('booking-document.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>&amp;type=invoice"><i class="fa-solid fa-file-invoice" aria-hidden="true"></i> Invoice</a></div><?php endif; ?></div><?php if($isEdit): ?><div class="payment-status-display"><span>Current payment status</span><span class="badge <?php echo h($selectedPaymentStatus); ?>"><?php echo h(payment_statuses()[$selectedPaymentStatus]??'Payment Pending'); ?></span></div><?php endif; ?></div>
    <?php if ($paymentFlash) show_flash(); ?>
    <?php if (!$isEdit): ?>
      <div class="empty-state">Save the booking information first to set pricing and record payments.</div>
    <?php else: ?>
    <?php foreach ($penalties as $penalty): ?>
      <form id="paymentPenaltyForm<?php echo (int)$penalty['id']; ?>" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
        <input type="hidden" name="action" value="update_penalty">
        <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int)$bookingId; ?>#payments">
        <input type="hidden" name="penalty_id" value="<?php echo (int)$penalty['id']; ?>">
      </form>
    <?php endforeach; ?>
    <div class="booking-payment-layout">
      <div class="booking-payment-left">
        <form id="paymentEntryForm" class="booking-payment-form" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
          <input type="hidden" name="action" value="save_payment_tab">
          <input type="hidden" name="apply_rate_card" value="1">
          <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
          <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int)$bookingId; ?>#payments">
          <input type="hidden" name="booking_id" value="<?php echo (int)$bookingId; ?>">
          <input type="hidden" name="pricing_overrides" id="pricingOverrides" value="">
        <section class="payment-card" aria-labelledby="paymentPricingTitle" data-pricing-fields>
            <div class="payment-card-heading">
                <span class="payment-step" aria-hidden="true">01</span>
                <div>
                    <h3 id="paymentPricingTitle">Venue &amp; Discount</h3>
                    <p>Set the venue fee and any agreed discount.</p>
                </div>
                <a class="payment-text-link" href="#paymentTotalPreview">Pricing preview</a>
            </div>

            <div class="payment-fields payment-fields--pricing">
                <label>
                    Venue amount before discount
                    <input type="number" min="0" max="9999999999.99"
                        step="0.01" name="proposal_amount"
                        id="paymentTotalAmount"
                        value="<?php echo h($proposalInputAmount); ?>">
                </label>

                <label>
                    Discount type
                    <select name="discount_type" id="paymentDiscountType">
                        <option value="none" <?php echo ($booking['discount_type'] ?? 'none') === 'none' ? 'selected' : ''; ?>>No discount</option>
                        <option value="percent" <?php echo ($booking['discount_type'] ?? '') === 'percent' ? 'selected' : ''; ?>>Percentage (%)</option>
                        <option value="fixed" <?php echo ($booking['discount_type'] ?? '') === 'fixed' ? 'selected' : ''; ?>>Amount (Rs)</option>
                    </select>
                </label>

                <label>
                    <span id="paymentDiscountLabel">Discount value</span>
                    <span class="required-mark" id="paymentDiscountRequired" aria-hidden="true">*</span>
                    <input type="number" min="0" step="0.01"
                        name="discount_value" id="paymentDiscountValue"
                        value="<?php echo h($booking['discount_value'] ?? '0'); ?>"
                        placeholder="Please enter discount value">
                </label>
            </div>
        </section>


        <section class="payment-card payment-record-card" aria-labelledby="paymentRecordTitle">
          <div class="payment-card-heading">
            <span class="payment-step" aria-hidden="true">02</span>
            <div>
              <h3 id="paymentRecordTitle">Record payment</h3>
              <p>Enter only the amount received in this transaction.</p>
            </div>
            <button class="payment-history-trigger" type="button" id="openPaymentHistory" aria-haspopup="dialog" aria-controls="paymentHistoryDialog">
              <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Payment history
            </button>
          </div>
          <div class="payment-fields payment-fields--transaction">
            <label>Amount received (Rs)
              <input name="amount" id="paymentAmountPaid" type="number" step="0.01" min="0.01" max="9999999999.99" required aria-describedby="paymentAmountWarning">
              <span class="field-warning err" id="paymentAmountWarning"></span>
            </label>
            <label>Payment type
              <select name="payment_mode">
                <?php foreach (payment_modes() as $key => $label): ?>
                  <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Transaction ID<input name="transaction_id"></label>
            <label>Paid on<input name="paid_on" type="date" value="<?= date('Y-m-d') ?>"></label>
            <label>Verification status
              <select name="verification_status" id="paymentVerificationStatus">
                <?php foreach (payment_verification_statuses() as $key => $label): ?>
                  <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="full">Payment note (optional)<textarea name="payment_note" rows="2"><?= h($booking['proposal_note'] ?? '') ?></textarea></label>
          </div>
          <div class="payment-record-footer">
            <p><?= $canAddBooking && $canEditBooking ? 'Records the payment and saves pricing. Only verified payments reduce the balance.' : 'Recording a payment here also saves pricing, so it requires Add and Edit access.' ?></p>
            <?php if ($canAddBooking && $canEditBooking): ?><button class="btn gold" type="submit">Record payment</button><?php endif; ?>
          </div>
        </section>
        <!-- VENUE CHARGES -->
        <section class="payment-card rate-charge-controls"
            aria-labelledby="paymentChargesTitle" data-pricing-fields>

            <div class="payment-card-heading">
                <span class="payment-step" aria-hidden="true">03</span>
                <div>
                    <h3 id="paymentChargesTitle">Venue Charges</h3>
                    <p id="paymentRateBasis"></p>
                </div>

                <a class="payment-text-link"
                    href="<?php echo h(app_url('rate-card.php', 'admin')); ?>"
                    target="_blank" rel="noopener">
                    <i class="fa-solid fa-table-list"></i> Rate Card
                </a>
            </div>

            <div class="payment-charge-context">
                <div class="payment-guests">
                    <label>
                        Guests used for cleaning
                        <input type="number" id="paymentCleaningGuests" readonly
                            value="<?php echo (int)($booking['guests']??0); ?>"
                            aria-label="Guests used for cleaning">
                    </label>

                    <button type="button" class="payment-text-button"
                        id="editPaymentGuests">
                        Edit booking guests →
                    </button>
                </div>

                <div class="payment-rate-choice">
                    <label class="rate-refresh">
                        <input type="checkbox" name="refresh_rate_card"
                            id="paymentRefreshRates" value="1">
                        Use latest Rate Card for this save
                    </label>
                </div>
            </div>

            <!-- ELECTRICITY -->
            <div class="payment-meter">
                <div class="payment-subheading">
                    <h4>Electricity Meter</h4>
                    <span>Units calculate automatically</span>
                </div>

                <div class="payment-fields payment-fields--meter">
                    <label>
                        Starting meter reading
                        <span class="required-mark" id="electricityStartRequired">*</span>
                        <input type="number" name="electricity_meter_start"
                            id="paymentElectricityStart" min="0"
                            max="9999999999.99" step="0.01"
                            value="<?php echo h($savedRateSnapshot['electricity_meter_start']??''); ?>"
                            placeholder="Starting reading">
                    </label>

                    <label>
                        Ending meter reading
                        <span class="required-mark" id="electricityEndRequired">*</span>
                        <input type="number" name="electricity_meter_end"
                            id="paymentElectricityEnd" min="0"
                            max="9999999999.99" step="0.01"
                            value="<?php echo h($savedRateSnapshot['electricity_meter_end']??''); ?>"
                            placeholder="Ending reading">
                    </label>

                    <label>
                        Electricity units (automatic)
                        <input type="number" name="electricity_units"
                            id="paymentElectricityUnits" min="0"
                            step="0.01" readonly
                            value="<?php echo h($savedRateSnapshot['electricity_units']??'0'); ?>">
                        <span class="form-note" id="paymentElectricityRate"></span>
                    </label>
                </div>
            </div>

            <!-- ADDITIONAL CHARGES -->
            <?php if($extraRateChoices): ?>
            <div class="extra-charge-grid">
                <?php foreach($extraRateChoices as $key=>$extra): ?>
                <div class="extra-charge-item">
                    <label class="rate-refresh">
                        <input type="checkbox" class="extra-charge-choice"
                            name="extra_charge_keys[]"
                            data-key="<?php echo h($key); ?>"
                            value="<?php echo h($key); ?>"
                            <?php echo in_array($key,$selectedExtraCharges,true)?'checked':''; ?>>

                        <?php echo h($extra['label']); ?>

                        <span class="extra-unit-rate"
                            data-key="<?php echo h($key); ?>"></span>
                    </label>

                    <label>
                        Quantity
                        <input type="number" class="extra-charge-quantity"
                            data-key="<?php echo h($key); ?>"
                            name="extra_charge_qty[<?php echo h($key); ?>]"
                            min="0.01" step="0.01"
                            max="9999999999.99"
                            value="<?php echo h($savedExtraQuantities[$key]??'1'); ?>"
                            placeholder="Quantity">
                    </label>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="field-warning err payment-inline-warning"
                id="paymentRateWarning" role="status"></div>

            <details class="payment-breakdown">
                <summary>Itemised price breakdown</summary>
                <div class="table-wrap">
                    <table class="rate-charge-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Calculation</th>
                                <th>Amount</th>
                            </tr>
                        </thead>
                        <tbody id="paymentChargeBreakdown"></tbody>
                    </table>
                </div>
            </details>

            <details class="payment-explainer">
                <summary>How charges are calculated</summary>
                <p>Cleaning is the greater of the per-guest charge and the minimum charge. The security deposit is refundable. Electricity units equal the ending reading minus the starting reading.</p>
                <p>The first instalment uses the first payment percentage from the Rate Card.</p>
            </details>

        </section>

        </form>
        <section class="payment-card refund-card" aria-labelledby="refundTitle">
          <div class="payment-card-heading"><span class="payment-step" aria-hidden="true">04</span><div><h3 id="refundTitle">Return money to customer</h3><p>Record the amount returned to the customer. It reduces paid amount and increases the balance.</p></div></div>
          <form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>">
            <input type="hidden" name="action" value="record_refund"><input type="hidden" name="booking_id" value="<?php echo (int)$bookingId; ?>"><input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>#payments"><input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
            <div class="payment-fields payment-fields--transaction">
              <label>Refund amount (Rs)<input name="amount" type="number" min="0.01" step="0.01" required></label>
              <label>Refund method<select name="payment_mode"><?php foreach(payment_modes() as $key=>$label): ?><option value="<?php echo h($key); ?>"><?php echo h($label); ?></option><?php endforeach; ?></select></label>
              <label>Refund date<input name="paid_on" type="date" value="<?php echo date('Y-m-d'); ?>"></label>
              <label>Transaction ID<input name="transaction_id" aria-describedby="refundReferenceHint"></label>
              <label class="full">Refund reason<textarea name="payment_note" rows="2" aria-describedby="refundReferenceHint"></textarea></label>
            </div>
            <div class="payment-record-footer">
              <p id="refundReferenceHint">Enter a reason or a transaction ID.</p>
              <button class="btn red" type="submit"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Record refund</button>
            </div>
          </form>
        </section>
      </div>
      <div class="booking-payment-right">
            <aside class="payment-total-card" id="paymentTotalPreview" aria-labelledby="paymentPreviewTitle" tabindex="-1">

                <div class="payment-total-hero">
                    <h3 class="payment-preview-label" id="paymentPreviewTitle">Booking total preview</h3>

                    <strong id="paymentNetPreview">
                        Rs <?php echo h(number_format($pricing['net'],2)); ?>
                    </strong>

                    <p>Calculated from the editable amounts below.</p>
                </div>

                <div class="payment-total-body">

                    <dl class="payment-total-lines">

                        <div>
                            <dt>Venue fee</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentVenuePreview" type="text" aria-label="Venue fee"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['gross'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div>
                            <dt>Discount</dt>
                            <dd class="payment-saving">
                                <input class="payment-breakdown-input"
                                    id="paymentDiscountPreview" type="text" aria-label="Discount"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['discount'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div>
                            <dt>Cleaning</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentCleaningPreview" type="text" aria-label="Cleaning"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['cleaning'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div>
                            <dt>Electricity</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentElectricityPreview" type="text" aria-label="Electricity"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['electricity'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div id="paymentExtrasRow">
                            <dt>Additional charges</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentExtrasPreview" type="text" aria-label="Additional charges"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['extras'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div>
                            <dt>Refundable deposit</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentDepositPreview" type="text" aria-label="Refundable deposit"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($pricing['deposit'],2,'.','')); ?>">
                            </dd>
                        </div>

                        <div class="payment-total-paid">
                            <dt>Verified payments</dt>
                            <dd>
                                <input class="payment-breakdown-input"
                                    id="paymentVerifiedPreview" type="text" readonly aria-label="Verified payments"
                                    inputmode="decimal"
                                    value="<?php echo h(number_format($paidTotal,2,'.','')); ?>">
                            </dd>
                        </div>

                    </dl>
                    <p id="paymentPricingError" class="field-warning err" role="alert"></p>

                    <div class="payment-balance">
                        <span>Balance after saving pricing</span>
                        <strong id="paymentBalancePreview">
                            Rs <?php echo h(number_format($clientDue,2)); ?>
                        </strong>
                        <?php if ($penaltyCents > 0): ?><small>Includes Rs <?= h(number_format($penaltyTotal, 2)) ?> in post-event charges.</small><?php endif; ?>
                        <?php if ($consumedCents > 0): ?><small>Includes Rs <?= h(number_format($consumedCents / 100, 2)) ?> in consumed items.</small><?php endif; ?>
                    </div>

                    <p class="payment-advance" id="paymentAdvancePreview"></p>

                    <button class="btn payment-save-pricing" id="paymentSavePricing"
                        type="submit" form="paymentEntryForm" name="save_pricing" value="1"
                        formnovalidate>
                        <i class="fa-solid fa-floppy-disk"></i>
                        Save Pricing
                    </button>

                    <span class="sr-only"
                        id="paymentPreviewAnnouncement"
                        role="status"></span>

                </div>
            </aside>

            <section class="payment-razorpay" aria-labelledby="razorpayHeading">
                <div class="payment-razorpay-heading">
                    <h3 id="razorpayHeading">Pay with Razorpay<?php if ($razorpayConfigured && str_starts_with(RAZORPAY_KEY_ID, 'rzp_test_')): ?> <span class="badge pending">Test mode</span><?php endif; ?></h3>
                    <span>Saved balance <strong>&#8377;<?= h(number_format($clientDue, 2)) ?></strong></span>
                </div>
                <?php if (!$canAddBooking): ?>
                    <p class="form-note">Add access is required to collect an online payment.</p>
                <?php elseif ($canUseRazorpay): ?>
                    <?php $fullPaymentFee = booking_convenience_fee_paise($dueCents, $dueCents, booking_convenience_fee_basis_points()); ?>
                    <div class="payment-razorpay-controls" data-razorpay-checkout>
                        <label>Amount to collect (Rs)
                            <input form="razorpayAmountForm" data-razorpay-amount type="number" min="1.00" max="<?= h(number_format(min($clientDue, 9999999999.99), 2, '.', '')) ?>" step="0.01"
                                   value="<?= h(number_format(min($paymentSchedule['checkout_amount'] / 100, 9999999999.99), 2, '.', '')) ?>" required>
                        </label>
                        <button class="btn gold" type="button" data-pay-booking="<?= $bookingId ?>" data-amount="<?= $dueCents ?>" data-full-payment-fee="<?= $fullPaymentFee ?>">Open Razorpay</button>
                        <p class="form-note" data-razorpay-status role="status"></p>
                    </div>
                    <?php if ($fullPaymentFee > 0): ?>
                        <p class="form-note">Paying the full balance through Razorpay adds a convenience fee of Rs <?= h(number_format($fullPaymentFee / 100, 2)) ?>. The full checkout total is Rs <?= h(number_format(($dueCents + $fullPaymentFee) / 100, 2)) ?>.</p>
                    <?php endif; ?>
                    <p class="form-note">Save Pricing to apply your latest edits before checkout.</p>
                <?php elseif ($selectedBookingStatus === 'cancelled'): ?>
                    <p class="form-note">This booking is cancelled. Online payment is unavailable.</p>
                <?php elseif (!$razorpayConfigured): ?>
                    <p class="form-note">Razorpay is unavailable. Check the server’s Razorpay configuration.</p>
                <?php elseif (!$pricing['has_total'] && $chargeCents === 0): ?>
                    <p class="form-note">Save the booking price before collecting payment online.</p>
                <?php else: ?>
                    <p class="form-note"><?= $dueCents > 0 ? 'Razorpay requires a payment of at least Rs 1.00.' : 'There is no outstanding balance.' ?></p>
                <?php endif; ?>
            </section>

      </div>
    </div>
    <?php if ($canUseRazorpay): ?><form id="razorpayAmountForm" hidden></form><?php endif; ?>
    <?php if ($dueCents > 0 && $selectedBookingStatus !== 'cancelled'): ?>
      <section class="payment-history-card" aria-labelledby="paymentScheduleTitle">
        <div class="payment-history-heading">
          <div>
            <h3 id="paymentScheduleTitle">Payment schedule</h3>
            <?php if ($paymentSchedule['first_payment_due'] > 0): ?>
              <p>First instalment outstanding <strong>Rs <?= h(number_format($paymentSchedule['first_payment_due'] / 100, 2)) ?></strong></p>
            <?php endif; ?>
            <p>Balance due by <strong><?= h($paymentSchedule['due_date']->format('j F Y')) ?></strong></p>
          </div>
          <strong>Rs <?= h(number_format($clientDue, 2)) ?> due</strong>
        </div>
        <?php if ($canAddBooking || $canEditBooking): ?>
          <?php $paymentLinkBooking = $booking; $paymentLinkBalance = $dueCents; $paymentLinkDueDate = $paymentSchedule['due_date']; $paymentLinkFirstDue = $paymentSchedule['first_payment_due']; ?>
          <div class="payment-consumed-items"><?php include __DIR__ . '/../includes/admin_payment_link.php'; ?></div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php
      $consumedItemBack = app_url('booking-form.php', 'admin') . '?id=' . $bookingId . '#payments';
      include __DIR__ . '/../includes/admin_consumed_items.php';
    ?>
        <!-- PENALTY HISTORY -->
        <?php if ($penalties): ?>

        <section class="payment-history-card"
            aria-labelledby="paymentPenaltyTitle">

            <div class="payment-history-heading">
                <div>
                    <h3 id="paymentPenaltyTitle">Penalties included in due</h3>
                    <p>Edit penalty details here; the due amount refreshes after saving.</p>
                </div>

                <strong>
                    Rs <?php echo h(number_format($penaltyTotal, 2)); ?>
                </strong>
            </div>

            <div class="table-wrap payment-history">
                <table>
                    <thead>
                        <tr>
                            <th>Penalty</th>
                            <th>Remark</th>
                            <th>Amount</th>
                            <th>Update</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($penalties as $penalty): ?>
                        <tr>
                            <td colspan="4">
                                <div class="mini-form payment-penalty-edit">
                                    <label>Penalty<input form="paymentPenaltyForm<?php echo (int)$penalty['id']; ?>" name="penalty_title" value="<?php echo h($penalty['penalty_title']); ?>" required aria-label="Penalty item"></label>
                                    <label>Remark<textarea form="paymentPenaltyForm<?php echo (int)$penalty['id']; ?>" name="penalty_reason" rows="2" required aria-label="Penalty remark"><?php echo h($penalty['penalty_reason']); ?></textarea></label>
                                    <label>Amount<input form="paymentPenaltyForm<?php echo (int)$penalty['id']; ?>" name="amount" type="number" min="1" step="0.01" value="<?php echo h($penalty['amount']); ?>" required aria-label="Penalty amount"></label>
                                    <button class="btn gold" type="submit" form="paymentPenaltyForm<?php echo (int)$penalty['id']; ?>">Update</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php endif; ?>

    <dialog class="payment-history-dialog" id="paymentHistoryDialog" aria-labelledby="paymentHistoryTitle">
      <div class="payment-history-dialog-header">
        <span class="payment-history-icon" aria-hidden="true"><i class="fa-solid fa-clock-rotate-left"></i></span>
        <div><h3 id="paymentHistoryTitle">Payment history</h3><p><?= count($payments) ?> transaction<?= count($payments) === 1 ? '' : 's' ?></p></div>
        <form method="dialog" class="payment-history-close">
          <button type="submit" aria-label="Close payment history" autofocus><span aria-hidden="true">&times;</span></button>
        </form>
      </div>
      <div class="payment-history-dialog-body">
        <?php if ($paymentHistoryFlash): ?>
          <div class="payment-history-feedback" role="<?= ($_SESSION['flash']['type'] ?? '') === 'error' ? 'alert' : 'status' ?>"><?php show_flash(); ?></div>
        <?php endif; ?>
        <?php if ($payments): ?>
        <div class="table-wrap payment-history" tabindex="0" aria-label="Payment transactions" role="region">
        <table class="payment-history-table" role="table">
          <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col">Paid on</th><th role="columnheader" scope="col">Amount</th><th role="columnheader" scope="col">Method &amp; reference</th><th role="columnheader" scope="col">Verification</th><th role="columnheader" scope="col">Receipt</th></tr></thead>
          <tbody role="rowgroup">
          <?php $verificationLabels = payment_verification_statuses(); $historyModes = payment_modes(); ?>
          <?php foreach ($payments as $payment): ?>
            <?php
            $paymentId = (int) $payment['id'];
            $historyVerification = isset($verificationLabels[$payment['verification_status']]) ? $payment['verification_status'] : 'pending';
            $isRefund = $payment['entry_type'] === 'refund';
            $formattedAmount = number_format((float) $payment['amount'], 2);
            ?>
            <tr role="row">
              <td role="cell"><?= h(date('d M Y', strtotime($payment['paid_on']))) ?></td>
              <td class="payment-history-value" role="cell">
                <strong class="payment-history-amount<?= $isRefund ? ' payment-history-refund' : '' ?>"><?= $isRefund ? '&minus;' : '' ?>&#8377;<?= h($formattedAmount) ?></strong>
                <?php if ($isRefund): ?><small class="payment-reference">Refund</small><?php endif; ?>
              </td>
              <td role="cell">
                <span class="payment-history-method"><?= h($historyModes[$payment['payment_mode']] ?? status_label($payment['payment_mode'])) ?></span>
                <small class="payment-reference"><?= h($payment['transaction_id'] ?: 'No transaction reference') ?></small>
                <?php if (!empty($payment['note'])): ?><small class="payment-reference"><?= h($payment['note']) ?></small><?php endif; ?>
                <?php if (!empty($payment['convenience_fee_paise'])): ?><small class="payment-reference">Convenience fee Rs <?= h(number_format($payment['convenience_fee_paise'] / 100, 2)) ?></small><?php endif; ?>
              </td>
              <td role="cell">
                <span class="badge <?= h($historyVerification) ?>"><?= h($verificationLabels[$historyVerification]) ?></span>
                <form class="payment-status-form" method="POST" action="<?= h(app_url('actions.php', 'admin')) ?>">
                  <input type="hidden" name="action" value="update_payment">
                  <input type="hidden" name="back" value="<?= h(app_url('booking-form.php', 'admin')) ?>?id=<?= $bookingId ?>#paymentHistoryDialog">
                  <input type="hidden" name="payment_id" value="<?= $paymentId ?>">
                  <label class="sr-only" for="verify-payment-<?= $paymentId ?>">Verification status</label>
                  <select id="verify-payment-<?= $paymentId ?>" name="verification_status">
                    <?php foreach ($verificationLabels as $key => $label): ?>
                      <option value="<?= h($key) ?>" <?= $historyVerification === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button class="btn" type="submit">Update</button>
                </form>
              </td>
              <td class="payment-receipt-cell" role="cell">
                <?php if ($historyVerification === 'verified'): ?>
                  <a class="payment-receipt-link" target="_blank" rel="noopener"
                     href="<?= h(app_url('booking-document.php', 'admin')) ?>?id=<?= $bookingId ?>&amp;type=receipt&amp;payment_id=<?= $paymentId ?>">
                    <?= $isRefund ? 'Refund receipt' : 'Receipt' ?> <?= h(booking_payment_receipt_number($paymentId, $payment['paid_on'])) ?>
                    <small><?= h($booking['client_name']) ?> &middot; &#8377;<?= h($formattedAmount) ?></small>
                  </a>
                <?php else: ?>
                  <span class="muted-text"><?= $historyVerification === 'pending' ? 'Available after verification' : 'No receipt' ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php else: ?>
          <div class="payment-empty"><strong>No payments recorded yet</strong><span>Use Record payment to add the first transaction.</span></div>
        <?php endif; ?>
      </div>
    </dialog>
    <?php if (($booking['booking_status'] ?? '') === 'event_over'): ?>
      <section class="payment-history-card booking-review-admin" aria-labelledby="bookingReviewTitle"><div class="payment-history-heading"><div><h3 id="bookingReviewTitle">Post-event review &amp; reward</h3><p>Review requests become available after the event is marked complete.</p></div><?php if(!empty($reviewWorkflow['submitted_at'])): ?><span class="badge verified">Review received</span><?php endif; ?></div>
        <?php if ($canRequestReview): ?><form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>"><input type="hidden" name="action" value="request_booking_review"><input type="hidden" name="booking_id" value="<?php echo (int)$bookingId; ?>"><input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>#payments"><button class="btn gold">Send review request</button><?php if($reviewRequested): ?><span class="muted-text">Last requested <?php echo h(date('d M Y, H:i',strtotime($reviewWorkflow['requested_at']))); ?></span><?php endif; ?></form>
        <?php elseif (!$reviewSubmitted): ?><p>A review is already linked to this booking. Its status can be changed on the Information tab.</p>
        <?php elseif (empty($reviewWorkflow['reward_sent_at'])): ?><p>The customer submitted a review on <?php echo h(date('d M Y, H:i',strtotime($reviewWorkflow['submitted_at']))); ?>. You can now issue a wallet reward. <a href="<?php echo h(app_url('reviews.php','admin')); ?>?status=pending">Open Reviews to moderate it</a>.</p><form class="booking-reward-form" method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>"><input type="hidden" name="action" value="issue_review_reward"><input type="hidden" name="booking_id" value="<?php echo (int)$bookingId; ?>"><input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>#payments"><label>Reward<select name="reward_type"><option value="amount">Wallet credit</option><option value="referral">Referral code</option></select></label><label>Wallet credit (Rs)<input type="number" name="reward_amount" min="1" step="0.01" value="<?php echo h((string)rate_setting_value('wallet_review_amount',500)); ?>"></label><button class="btn gold">Issue reward</button></form>
        <?php else: ?><p>Reward queued for the customer: <strong><?php echo $reviewWorkflow['reward_type']==='referral'?'Referral code '.h((string)$reviewWorkflow['reward_code']):'Rs '.h(number_format((float)$reviewWorkflow['reward_amount'],2)).' reward'; ?></strong> on <?php echo h(date('d M Y',strtotime($reviewWorkflow['reward_sent_at']))); ?>.</p><a class="btn" target="_blank" rel="noopener" href="<?php echo h(app_url('booking-document.php','admin')); ?>?id=<?php echo (int)$bookingId; ?>&amp;type=reward">Print reward card</a><?php endif; ?>
      </section>
    <?php endif; ?>
    <?php if ($isEdit): ?>
      <section class="payment-history-card" aria-labelledby="paymentWalletTitle">
        <div class="payment-history-heading">
          <div>
            <h3 id="paymentWalletTitle">Customer wallet</h3>
            <p>Referral and review rewards are credited automatically when earned. Add a gift credit here.</p>
          </div>
          <strong class="payment-wallet-balance">Balance: Rs <?= h(number_format($walletBalance, 2)) ?></strong>
        </div>
        <form class="payment-wallet-form" method="POST" action="<?= h(app_url('actions.php', 'admin')) ?>">
          <input type="hidden" name="action" value="credit_customer_wallet">
          <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
          <input type="hidden" name="back" value="<?= h(app_url('booking-form.php', 'admin')) ?>?id=<?= $bookingId ?>#payments">
          <label>Gift amount (Rs)
            <input type="number" name="amount" min="0.01" step="0.01" value="<?= h((string) rate_setting_value('wallet_gift_amount', 500)) ?>" required>
          </label>
          <label>Note
            <input type="text" name="note" maxlength="255" placeholder="Optional gift note">
          </label>
          <button class="btn gold" type="submit">Add gift to wallet</button>
        </form>
        <?php if ($walletEntries): ?>
          <div class="table-wrap payment-history">
            <table class="payment-history-table">
              <thead><tr><th scope="col">Credited</th><th scope="col">Type</th><th scope="col">Amount</th><th scope="col">Details</th></tr></thead>
              <tbody>
                <?php foreach ($walletEntries as $entry): ?>
                  <tr>
                    <td><?= h(date('d M Y, H:i', strtotime($entry['created_at']))) ?></td>
                    <td><?= h(ucfirst($entry['reward_type'])) ?></td>
                    <td>Rs <?= h(number_format((float) $entry['amount'], 2)) ?></td>
                    <td><?= h($entry['note'] ?: '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="form-note payment-wallet-empty">No wallet credits recorded yet.</p>
        <?php endif; ?>
      </section>
    <?php endif; ?>
          <details class="pricing-history"><summary>Saved pricing history (latest 10)</summary><p class="form-note">Each change stores the rates, quantities, line items, discount, note and calculated totals. Repeated payments with unchanged pricing reuse the saved rates.</p><div class="table-wrap"><table><thead><tr><th>Saved</th><th>Venue amount</th><th>Discount</th><th>Rate charges</th><th>Refundable deposit included</th><th>Grand total</th><th>By</th></tr></thead><tbody><?php foreach($pricingHistory as$entry):$data=json_decode($entry['snapshot'],true);$totals=$data['totals']??[]; ?><tr><td><?php echo h($entry['created_at']); ?></td><td>Rs <?php echo h(number_format((float)($totals['gross']??0),2)); ?></td><td>Rs <?php echo h(number_format((float)($totals['discount']??0),2)); ?></td><td>Rs <?php echo h(number_format((float)($totals['charges']??0),2)); ?></td><td>Rs <?php echo h(number_format((float)($totals['deposit']??0),2)); ?></td><td>Rs <?php echo h(number_format((float)($totals['net']??0),2)); ?></td><td><?php echo h($entry['actor']); ?></td></tr><?php endforeach; ?><?php if(!$pricingHistory): ?><tr><td colspan="7">No pricing changes saved yet.</td></tr><?php endif; ?></tbody></table></div></details>
    <?php endif; ?>
  </div>

  <div class="tab-panel inspection-panel" id="inspection">
    <div class="section-head"><div><h2>After Event Inspection</h2><p>Check the venue after the event, add any penalties, then send the summary to the client.</p></div></div>
    <?php if (!$isEdit): ?>
      <div class="empty-state">Save the booking first. After saving, the inspection checklist will be ready.</div>
    <?php else: ?>
      <?php if (($booking['booking_status'] ?? '') !== 'event_over'): ?>
        <div class="inspection-reminder">Use this after the event is completed. For best tracking, set booking status to Completed in the Information tab before sending final penalties.</div>
      <?php endif; ?>
      <form class="inspection-checklist" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
        <input type="hidden" name="action" value="save_event_inspection">
        <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $bookingId; ?>#inspection">
        <input type="hidden" name="booking_id" value="<?php echo (int) $bookingId; ?>">
        <?php
          $checks = [
              'lights_ok' => 'Lights checked',
              'rooms_ok' => 'Rooms and beds checked',
              'lawn_ok' => 'Grass and lawn checked',
              'hall_ok' => 'Mini hall and glass checked',
              'washrooms_ok' => 'Washrooms checked',
              'cleanup_ok' => 'Vendor clean-up checked',
          ];
        ?>
        <?php foreach ($checks as $field => $label): ?>
          <label class="check-tile"><input type="checkbox" name="<?php echo h($field); ?>" <?php echo !empty($inspection[$field]) ? 'checked' : ''; ?>><span><?php echo h($label); ?></span></label>
        <?php endforeach; ?>
        <label class="full">Inspection note<textarea name="inspection_note" rows="3" placeholder="Any general note after checking the property"><?php echo h($inspection['inspection_note'] ?? ''); ?></textarea></label>
        <button class="btn gold">Save Checklist</button>
      </form>

      <style>
        .penalty-table{border-collapse:separate;border-spacing:0;overflow:hidden;border:1px solid #dfe6dc;border-radius:10px;background:#fff;box-shadow:0 8px 24px rgba(31,67,52,.06)}
        .penalty-table th{background:#eef4ed;color:#315847;font-size:.78rem;text-transform:uppercase;letter-spacing:.06em;padding:12px;text-align:left}
        .penalty-table td{padding:13px 12px;border-top:1px solid #edf1eb;vertical-align:top;color:#405047}
        .penalty-table tbody tr:hover{background:#fbfdf9}.penalty-table .penalty-actions{position:relative;min-width:170px;padding-bottom:48px}
        .penalty-actions form{display:block!important;margin:0!important}.penalty-actions .btn{padding:6px 10px;font-size:.76rem;line-height:1;border-radius:5px}
        .penalty-actions form.mini-form button{position:absolute;left:12px;bottom:12px}.penalty-actions form:not(.mini-form) button{position:absolute;left:88px;bottom:12px}
        .penalty-actions .btn.red{background:#fff0ee;color:#a33b2e;border:1px solid #edc5bf}.penalty-actions .btn.red:hover{background:#a33b2e;color:#fff}
      </style>
      <div class="penalty-layout">
        <div>
          <h2>Add Penalty</h2>
          <form class="form-grid friendly-form" method="POST" enctype="multipart/form-data" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
            <input type="hidden" name="action" value="add_penalty">
            <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $bookingId; ?>#inspection">
            <input type="hidden" name="booking_id" value="<?php echo (int) $bookingId; ?>">
            <label>Penalty item<input name="penalty_title" required placeholder="3 lights damaged"></label>
            <label>Amount<input name="amount" type="number" min="1" step="0.01" required placeholder="3000"></label>
            <label class="full">Remark<textarea name="penalty_reason" rows="3" required placeholder="Example: Three decorative lights were damaged during vendor removal."></textarea></label>
            <div class="full">
              <?php document_preview_upload('penalty_attachments[]', 'Attachments', 'application/pdf,.pdf,image/jpeg,image/png,image/webp', 10, hint: 'Optional. PDF, JPG, PNG or WEBP, up to 10 MB each.', multiple: true); ?>
            </div>
            <button class="btn gold">Add Penalty</button>
          </form>
        </div>
        <div class="penalty-summary">
          <h2>Charges to Client</h2>
          <div class="charge-total penalty-highlight"><span>Penalty total</span><strong>Rs <?php echo h(number_format($penaltyTotal,2)); ?></strong></div>
          <div class="charge-total"><span>Total due including balance</span><strong>Rs <?php echo h(number_format($clientDue,2)); ?></strong></div>
          <a class="btn gold full" href="https://wa.me/<?php echo h($clientWhatsappDigits); ?>?text=<?php echo h(rawurlencode($penaltyMessage)); ?>" target="_blank" rel="noopener">Send to Client</a>
        </div>
      </div>

      <div class="table-wrap payment-history"><table class="penalty-table"><thead><tr><th>Penalty</th><th>Remark &amp; attachments</th><th>Amount</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($penalties as $penalty): ?>
          <tr>
            <td><strong><?php echo h($penalty['penalty_title']); ?></strong></td>
            <td>
              <?= h($penalty['penalty_reason']) ?>
              <?php
              $allAttachments = $penalty['attachments'] ?? [];
              if (!empty($penalty['attachment_path'])) array_unshift($allAttachments, $penalty);
              ?>
              <?php if ($allAttachments): ?>
                <div class="document-preview-list">
                  <?php foreach ($allAttachments as $attachment): ?>
                    <?php
                    $attachmentFile = basename($attachment['attachment_path']);
                    $attachmentLabel = $attachment['attachment_name'] ?: $attachmentFile;
                    $attachmentUrl = app_url('../api/client-document.php', 'admin') . '?' . http_build_query(['penalty_id' => (int) $penalty['id'], 'file' => $attachmentFile]);
                    ?>
                    <div class="document-preview-item">
                      <?php document_preview_link($attachmentUrl, $attachmentLabel, strtolower(pathinfo($attachmentFile, PATHINFO_EXTENSION)) === 'pdf'); ?>
                      <small><?= h($attachmentLabel) ?></small>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </td>
            <td><strong>Rs <?php echo h(number_format((float) $penalty['amount'])); ?></strong></td>
            <td class="penalty-actions">
              <form method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>" class="mini-form">
                <input type="hidden" name="action" value="update_penalty">
                <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $bookingId; ?>#inspection">
                <input type="hidden" name="penalty_id" value="<?php echo (int) $penalty['id']; ?>">
                <input name="penalty_title" value="<?php echo h($penalty['penalty_title']); ?>" required aria-label="Penalty item">
                <input name="amount" type="number" min="1" step="0.01" value="<?php echo h($penalty['amount']); ?>" required aria-label="Penalty amount">
                <textarea name="penalty_reason" rows="2" required aria-label="Penalty remark"><?php echo h($penalty['penalty_reason']); ?></textarea>
                <button class="btn gold">Update</button>
              </form>
              <form method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>" onsubmit="return confirm('Delete this penalty?');">
                <input type="hidden" name="action" value="delete_penalty">
                <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $bookingId; ?>#inspection">
                <input type="hidden" name="penalty_id" value="<?php echo (int) $penalty['id']; ?>">
                <button class="btn red">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$penalties): ?><tr><td colspan="4">No penalties added. Add only if there is damage or recoverable charge.</td></tr><?php endif; ?>
      </tbody></table></div>
    <?php endif; ?>
  </div>
  <script>
  </script>

	  <div class="tab-panel terms-panel" id="terms">
    <div class="section-head"><div><h2>Client Accepted Terms</h2><p>Booking terms checked by this client on the public enquiry form.</p></div></div>
    <?php if (!$isEdit): ?>
      <div class="empty-state">Save the booking first. Public enquiry terms appear here for client enquiries.</div>
    <?php elseif (!$acceptedTerms): ?>
      <div class="empty-state">No accepted booking terms were saved for this booking. This usually means the booking was added manually from admin.</div>
    <?php else: ?>
      <div class="accepted-terms-list">
        <?php foreach ($acceptedTerms as $term): ?>
          <div class="accepted-term">
            <span class="term-check" aria-hidden="true">&#10003;</span>
            <div>
              <strong><?php echo h($term['title'] ?? 'Booking term'); ?></strong>
              <p><?php echo h($term['term_text'] ?? ''); ?></p>
              <?php if (!empty($term['accepted_at'])): ?><small>Accepted on <?php echo h(date('d M Y, h:i A', strtotime((string) $term['accepted_at']))); ?></small><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
	  </div>
	
	  <div class="tab-panel referrals-panel" id="referrals">
	    <div class="section-head"><div><h2>Referral Details</h2><p>Track who referred this booking and how many bookings this member has referred.</p></div></div>
	    <?php if (!$isEdit): ?>
	      <div class="empty-state">Save the booking first. Referral details will appear here.</div>
	    <?php else: ?>
	      <form class="form-grid friendly-form" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
	        <input type="hidden" name="action" value="save_referral">
            <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
	        <input type="hidden" name="back" value="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $bookingId; ?>#referrals">
	        <input type="hidden" name="booking_id" value="<?php echo (int) $bookingId; ?>">
	        <label>Referred by reference / phone<input name="referred_by_reference" id="referralTabReferredBy" value="<?php echo h($booking['referred_by_reference'] ?? ''); ?>" placeholder="Please enter current referral code or member phone"><span class="form-note">Window: <?php echo $referralEligibilityDays > 0 ? (int) $referralEligibilityDays . ' days after the referrer event' : 'No expiry'; ?>.</span><span class="field-warning" id="referralTabReferredByResult"></span></label>
            <?php $hasSavedReferral = !empty($booking['referred_by_reference']); ?>
            <label>Referrer’s wallet reward (Rs)
              <input type="number" min="0" max="<?= h((string) $referralBonusCap) ?>" step="0.01" name="referral_referrer_bonus" value="<?= h((string) ($hasSavedReferral ? $booking['referral_referrer_bonus'] : min($defaultReferralBonus, $referralBonusCap))) ?>">
              <span class="form-note">Rate Card default Rs <?= h(number_format($defaultReferralBonus, 2)) ?>. Maximum Rs <?= h(number_format($referralBonusCap, 2)) ?>.</span>
            </label>
            <label>New member bonus amount (Rs)
              <input type="number" min="0" max="<?= h((string) $referralBonusCap) ?>" step="0.01" name="referral_referred_bonus" value="<?= h((string) ($hasSavedReferral ? $booking['referral_referred_bonus'] : $defaultNewMemberBonus)) ?>">
              <span class="form-note">Rate Card default Rs <?= h(number_format($defaultNewMemberBonus, 2)) ?>.</span>
            </label>
	        <label class="check-label"><input type="checkbox" name="referral_eligible" value="1" <?php echo !empty($booking['referral_eligible']) ? 'checked' : ''; ?>> Eligible for referral bonus</label>
	        <label class="full">Referral note<textarea name="referral_note" rows="3" placeholder="Eligibility reason, payout note or approval details"><?php echo h($booking['referral_note'] ?? ''); ?></textarea></label>
	        <button class="btn gold">Save Referral</button>
	      </form>
	      <div class="summary-strip" style="margin-top:20px">
	        <div>
            <span>Current referral code</span><strong><?php echo h($memberReferralCode['code'] ?? ''); ?></strong>
            <?php if ($memberReferralCode && $selectedBookingStatus !== 'cancelled' && referral_code_state($memberReferralCode) === 'active'): ?>
              <a href="<?= h(referral_whatsapp_share_link($memberReferralCode['code'])) ?>" target="_blank" rel="noopener">Share on WhatsApp</a>
            <?php endif; ?>
            <a href="<?php echo h(app_url('referrals.php', 'admin')); ?>?member=<?php echo (int)$bookingId; ?>">Manage code &amp; view logs</a>
          </div>
		        <div><span>Current code uses</span><strong><?php echo (int)($memberReferralCode['usage_count'] ?? 0); ?> / <?php echo (int)($memberReferralCode['usage_limit'] ?? 0); ?></strong><span><?php echo h($memberReferralCode ? ucfirst(referral_code_state($memberReferralCode)) : ''); ?></span></div>
	        <div><span>Eligibility</span><strong><?php echo !empty($booking['referral_eligible']) ? 'Eligible' : 'Not eligible'; ?></strong></div>
	      </div>
	      <?php if ($referrerBooking): ?>
	        <div class="accepted-term">
	          <span class="term-check" aria-hidden="true">&#8592;</span>
	          <div><strong>Referred by <?php echo h($referrerBooking['client_name']); ?></strong><p><?php echo h($referrerBooking['booking_reference']); ?> - <?php echo h($referrerBooking['event_type'] ?: 'Event'); ?> on <?php echo h($referrerBooking['event_date']); ?></p><small><a href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $referrerBooking['id']; ?>">Open referrer booking</a></small></div>
	        </div>
	      <?php endif; ?>
	      <div class="table-wrap payment-history"><table><thead><tr><th>Referred member</th><th>Event</th><th>Eligibility</th><th>Bonuses</th><th>Manage</th></tr></thead><tbody>
	        <?php foreach ($referrals as $referral): ?>
	          <tr>
	            <td><strong><?php echo h($referral['client_name']); ?></strong><br><?php echo h($referral['booking_reference']); ?></td>
	            <td><?php echo h($referral['event_type'] ?: 'Event'); ?><br><?php echo h($referral['event_date']); ?></td>
	            <td><?php echo !empty($referral['referral_eligible']) ? 'Eligible' : 'Not eligible'; ?></td>
	            <td>Referrer: Rs <?php echo h(number_format((float) $referral['referral_referrer_bonus'])); ?><br>New member: Rs <?php echo h(number_format((float) $referral['referral_referred_bonus'])); ?></td>
	            <td><a class="btn" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $referral['id']; ?>#referrals">Open</a></td>
	          </tr>
	        <?php endforeach; ?>
	        <?php if (!$referrals): ?><tr><td colspan="5">No bookings have used this member's reference yet.</td></tr><?php endif; ?>
	      </tbody></table></div>
	    <?php endif; ?>
	  </div>
	</section>
<script>
  const bookingReviewRequest = document.getElementById('bookingReviewRequestForm');
  if (bookingReviewRequest) {
    const button = document.querySelector('[form="bookingReviewRequestForm"]');
    const error = document.getElementById('bookingReviewRequestError');
    bookingReviewRequest.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (button.disabled) return;
      button.disabled = true;
      error.hidden = true;
      try {
        const response = await fetch(bookingReviewRequest.getAttribute('action'), {
          method: 'POST',
          headers: {Accept: 'application/json'},
          body: new FormData(bookingReviewRequest),
        });
        const result = await response.json();
        if (!response.ok || !result.ok) {
          error.textContent = result.error || 'The review request could not be queued.';
          error.hidden = false;
          return;
        }
        const status = document.getElementById('bookingReviewStatus');
        const previous = document.getElementById('previousReviewRequestStatus');
        status.options[0].textContent = 'Requested (automatic)';
        if (status.value === previous.value) status.value = '';
        previous.value = '';
        document.getElementById('bookingReviewStatusHint').textContent = 'The request was queued for email delivery. Awaiting the customer’s review.';
        button.textContent = 'Resend';
        button.setAttribute('aria-label', 'Resend review request');
      } catch {
        error.textContent = 'Could not confirm the request. Refresh the booking to check its status.';
        error.hidden = false;
      } finally {
        button.disabled = false;
      }
    });
  }
  const paymentHistoryHashes = ['#paymentHistoryDialog', '#paymentHistoryTitle'];
  if (['#payments', '#paymentTotalPreview', ...paymentHistoryHashes].includes(window.location.hash)) {
    const paymentTab = document.getElementById('tab-payments');
    if (paymentTab) paymentTab.checked = true;
  }
  const paymentHistoryDialog = document.getElementById('paymentHistoryDialog');
  const openPaymentHistory = document.getElementById('openPaymentHistory');
  if (paymentHistoryDialog && openPaymentHistory) {
    openPaymentHistory.addEventListener('click', () => paymentHistoryDialog.showModal());
    paymentHistoryDialog.addEventListener('click', (event) => {
      if (event.target === paymentHistoryDialog) paymentHistoryDialog.close();
    });
    paymentHistoryDialog.addEventListener('close', () => {
      if (paymentHistoryHashes.includes(window.location.hash)) {
        window.history.replaceState(null, '', '#payments');
      }
      openPaymentHistory.focus({ preventScroll: true });
    });
    if (paymentHistoryHashes.includes(window.location.hash)) {
      window.addEventListener('load', () => {
        requestAnimationFrame(() => {
          if (!paymentHistoryDialog.open && paymentHistoryHashes.includes(window.location.hash)) {
            openPaymentHistory.focus({ preventScroll: true });
            paymentHistoryDialog.showModal();
          }
        });
      }, { once: true });
    }
  }
  if (window.location.hash === '#inspection') {
    const inspectionTab = document.getElementById('tab-inspection');
    if (inspectionTab) inspectionTab.checked = true;
  }
	  if (window.location.hash === '#terms') {
	    const termsTab = document.getElementById('tab-terms');
	    if (termsTab) termsTab.checked = true;
	  }
  if (window.location.hash === '#referrals') {
    const referralsTab = document.getElementById('tab-referrals');
    if (referralsTab) referralsTab.checked = true;
  }

		  const currentBookingId = <?php echo (int) $bookingId; ?>;
		  const adminPhoneNumber = document.getElementById('adminPhoneNumber');
		  const adminWhatsappNumber = document.getElementById('adminWhatsappNumber');
		  const adminEmailAddress = document.getElementById('adminEmailAddress');
		  const adminContactWarning = document.getElementById('adminContactWarning');
		  const adminWhatsappWarning = document.getElementById('adminWhatsappWarning');
		  const adminEmailWarning = document.getElementById('adminEmailWarning');
		  const adminSameAsPhone = document.getElementById('adminSameAsPhone');
		  if (adminPhoneNumber && adminWhatsappNumber && adminSameAsPhone) {
		    const digitsOnly = (input) => {
		      input.value = input.value.replace(/\D+/g, '').slice(0, 10);
		    };
		    const syncWhatsapp = () => {
		      digitsOnly(adminPhoneNumber);
		      if (adminSameAsPhone.checked) {
		        adminWhatsappNumber.value = adminPhoneNumber.value;
		      }
		    };
		    digitsOnly(adminPhoneNumber);
		    digitsOnly(adminWhatsappNumber);
		    adminSameAsPhone.checked = adminWhatsappNumber.value !== '' && adminWhatsappNumber.value === adminPhoneNumber.value;
		    adminSameAsPhone.addEventListener('change', syncWhatsapp);
		    adminPhoneNumber.addEventListener('input', syncWhatsapp);
		    const bookingInfoForm = adminSameAsPhone.closest('form');
		    if (bookingInfoForm) bookingInfoForm.addEventListener('submit', syncWhatsapp);
		    adminWhatsappNumber.addEventListener('input', () => {
		      digitsOnly(adminWhatsappNumber);
		      if (adminWhatsappNumber.value !== adminPhoneNumber.value) {
		        adminSameAsPhone.checked = false;
		      }
		    });
		  }
			  if (adminPhoneNumber && adminWhatsappNumber && adminEmailAddress && adminContactWarning && adminWhatsappWarning && adminEmailWarning) {
			    let contactCheckTimer = 0;
			    let contactCheckRun = 0;
			    const setFieldWarning = (element, input, message = '') => {
			      element.textContent = message;
			      element.classList.toggle('show', Boolean(message));
			      input.setCustomValidity(message);
			    };
			    const setContactWarnings = (fields = {}) => {
			      setFieldWarning(adminContactWarning, adminPhoneNumber, fields.phone || '');
			      setFieldWarning(adminWhatsappWarning, adminWhatsappNumber, fields.whatsapp_number || '');
			      setFieldWarning(adminEmailWarning, adminEmailAddress, fields.email || '');
			    };
			    const checkDuplicateContact = async () => {
		      const phone = adminPhoneNumber.value.trim();
		      const whatsapp = adminWhatsappNumber.value.trim();
			      const email = adminEmailAddress.value.trim();
			      if (phone.length < 10 && whatsapp.length < 10 && !email.includes('@')) {
			        setContactWarnings();
			        return;
			      }
		      const run = ++contactCheckRun;
		      const params = new URLSearchParams({
		        phone,
		        whatsapp_number: whatsapp,
		        email,
		        event_date: document.getElementById('bookingEventDate').value,
		        exclude_booking_id: String(currentBookingId || 0),
		        details: '1'
		      });
		      try {
		        const response = await fetch('<?php echo app_url('../api/contact-check.php', 'admin'); ?>?' + params.toString(), {
		          headers: { 'X-Requested-With': 'fetch' }
		        });
			        const data = await response.json();
			        if (run !== contactCheckRun) return;
			        setContactWarnings(data.fields || {});
			      } catch (error) {
			        if (run === contactCheckRun) setContactWarnings();
			      }
		    };
		    const scheduleContactCheck = () => {
		      clearTimeout(contactCheckTimer);
		      contactCheckTimer = setTimeout(checkDuplicateContact, 260);
		    };
		    adminPhoneNumber.addEventListener('input', scheduleContactCheck);
		    adminWhatsappNumber.addEventListener('input', scheduleContactCheck);
		    adminEmailAddress.addEventListener('input', scheduleContactCheck);
		    adminEmailAddress.addEventListener('change', scheduleContactCheck);
		    scheduleContactCheck();
		  }
		  const adminGuestInput = document.getElementById('adminGuestInput');
	  const adminPackageSelect = document.getElementById('adminPackageSelect');
	  const adminPackageHint = document.getElementById('adminPackageHint');
	  if (adminGuestInput && adminPackageSelect) {
	    const chooseAdminPackageByGuests = () => {
	      const guests = Number(adminGuestInput.value || 0);
	      if (!guests) {
	        if (adminPackageHint) adminPackageHint.textContent = 'Package updates automatically from guests.';
	        return;
	      }
	      let matched = null;
	      Array.from(adminPackageSelect.options).forEach((option) => {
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
	        adminPackageSelect.value = matched.value;
	        if (adminPackageHint) adminPackageHint.textContent = 'Package selected for ' + guests + ' guests.';
	      } else if (adminPackageHint) {
	        adminPackageHint.textContent = 'No package found for this guest count.';
	      }
	    };
	    adminGuestInput.addEventListener('input', chooseAdminPackageByGuests);
	    chooseAdminPackageByGuests();
	  }
	  const bindReferralLookup = (inputId, resultId) => {
    const input = document.getElementById(inputId);
    const result = document.getElementById(resultId);
    if (!input || !result) return;
    let lookupTimer = null;
    const render = (message = '', type = '') => {
      result.textContent = message;
      result.classList.toggle('show', message !== '');
      result.classList.toggle('ok', type === 'ok');
      result.classList.toggle('err', type === 'err');
    };
    const lookup = async () => {
      const value = input.value.trim();
      const initialReferralValue = input.defaultValue.trim();
      if (!value) {
        render('');
        return;
      }
      render('Checking referral member...');
      try {
        const response = await fetch('<?php echo app_url('../api/referral-lookup.php', 'admin'); ?>?q=' + encodeURIComponent(value) + '&exclude_id=' + encodeURIComponent(currentBookingId), {
          headers: { Accept: 'application/json' },
          cache: 'no-store'
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'Lookup failed');
        if (!data.found) {
          render(data.message || 'No eligible member found for this reference or phone number.', 'err');
          return;
        }
        const booking = data.booking;
        if (!initialReferralValue || initialReferralValue !== value) input.value = booking.booking_reference || value;
        render('Matched: ' + booking.client_name + ' (' + booking.booking_reference + ')', 'ok');
      } catch (error) {
        render(error.message || 'Could not check referral member.', 'err');
      }
    };
    input.addEventListener('input', () => {
      clearTimeout(lookupTimer);
      lookupTimer = setTimeout(lookup, 450);
    });
    input.addEventListener('blur', lookup);
    if (input.value.trim()) lookup();
  };
  bindReferralLookup('adminReferredBy', 'adminReferredByResult');
  bindReferralLookup('referralTabReferredBy', 'referralTabReferredByResult');

  const paymentTotalAmount = document.getElementById('paymentTotalAmount');
  const paymentAmountPaid = document.getElementById('paymentAmountPaid');
  const paymentAmountWarning = document.getElementById('paymentAmountWarning');
  const paymentVerificationStatus = document.getElementById('paymentVerificationStatus');
  const discountType = document.getElementById('paymentDiscountType');
  const discountValue = document.getElementById('paymentDiscountValue');
  const electricityUnits=document.getElementById('paymentElectricityUnits');
  const meterStart=document.getElementById('paymentElectricityStart');
  const meterEnd=document.getElementById('paymentElectricityEnd');
  const legacyElectricityUnits=<?php echo json_encode(!isset($savedRateSnapshot['electricity_meter_start'],$savedRateSnapshot['electricity_meter_end'])?(float)($savedRateSnapshot['electricity_units']??0):0); ?>;
  const refreshRates=document.getElementById('paymentRefreshRates');
  const savedRates=<?php echo json_encode($savedRateSnapshot['catalog']??null,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>;
  const latestRates=<?php echo json_encode($currentRateCatalog,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>;
  const cleaningGuestsInput=document.getElementById('paymentCleaningGuests');
  const existingPaymentTotal = <?php echo json_encode((float)$paymentHistoryTotal); ?>;
  const verifiedPaymentCents = <?= $paidCents ?>;
  const additionalChargeCents = <?= $chargeCents ?>;
  if (paymentTotalAmount && paymentAmountPaid && discountType && discountValue) {
    const paymentForm = document.getElementById('paymentEntryForm');
    const breakdownInputs = {
      venue: document.getElementById('paymentVenuePreview'),
      discount: document.getElementById('paymentDiscountPreview'),
      cleaning: document.getElementById('paymentCleaningPreview'),
      electricity: document.getElementById('paymentElectricityPreview'),
      extras: document.getElementById('paymentExtrasPreview'),
      security_deposit: document.getElementById('paymentDepositPreview'),
    };
    const breakdownLabels = {
      venue: 'venue amount', discount: 'discount amount', cleaning: 'cleaning charge',
      electricity: 'electricity charge', extras: 'additional charges', security_deposit: 'refundable deposit',
    };
    const editedBreakdown = new Set();
    const pricingError = document.getElementById('paymentPricingError');
    const setPricingError = (message = '') => {
      pricingError.textContent = message;
      pricingError.classList.toggle('show', Boolean(message));
    };
    const rupees = value => new Intl.NumberFormat('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2}).format(Math.max(0,value));
    const updateBreakdownTotals = () => {
      const amount = key => Math.round((Number(breakdownInputs[key].value) || 0) * 100);
      const totalCents = amount('venue') - amount('discount') + amount('cleaning') + amount('electricity')
        + amount('extras') + amount('security_deposit');
      const total = totalCents / 100;
      const balance = (totalCents + additionalChargeCents - verifiedPaymentCents) / 100;
      document.getElementById('paymentNetPreview').textContent = 'Rs ' + rupees(total);
      document.getElementById('paymentBalancePreview').textContent = 'Rs ' + rupees(balance);
      document.getElementById('paymentPreviewAnnouncement').textContent = 'Booking total preview Rs ' + rupees(total)
        + '. Balance after saving pricing Rs ' + rupees(balance) + '.';
      return (totalCents + additionalChargeCents) / 100;
    };
    const updatePaymentWarning = () => {
      const venueField = editedBreakdown.has('venue') ? breakdownInputs.venue : paymentTotalAmount;
      const gross = Math.max(0, Math.round((Number(venueField.value) || 0) * 100));
      const value = Math.round(Number(discountValue.value || 0)*100);
      const type = discountType.value;
      discountValue.disabled = type === 'none';
      discountValue.required = type !== 'none';
      discountValue.max = type === 'percent' ? '100' : String(gross/100);
      document.getElementById('paymentDiscountLabel').textContent = type === 'percent' ? 'Discount (%)' : type === 'fixed' ? 'Discount amount (Rs)' : 'Discount value';
      document.getElementById('paymentDiscountRequired').style.setProperty('display',type === 'none' ? 'none' : 'inline','important');
      discountValue.setCustomValidity(type === 'percent' && value > 10000 ? 'Enter a discount percentage from 0% to 100%.' : type === 'fixed' && value > gross ? 'The discount amount cannot be greater than the venue amount.' : '');
      const discount = Math.min(gross,Math.max(0,type === 'percent' ? Math.round(gross*value/10000) : type === 'fixed' ? value : 0));
      const rates=savedRates&&!refreshRates.checked?savedRates:latestRates;
      const cents=value=>Math.round(Number(value||0)*100);
      const perGuest=cents(rates.cleaning_per_guest),minimum=cents(rates.cleaning_minimum),deposit=cents(rates.security_deposit),unitRate=cents(rates.electricity_per_unit);
      const startText=meterStart.value.trim(),endText=meterEnd.value.trim(),hasReading=startText!==''||endText!=='';
      meterStart.required=hasReading;meterEnd.required=hasReading;
      document.getElementById('electricityStartRequired').style.setProperty('display',hasReading?'inline':'none','important');
      document.getElementById('electricityEndRequired').style.setProperty('display',hasReading?'inline':'none','important');
      const start100=Math.round(Number(startText||0)*100),end100=Math.round(Number(endText||0)*100);
      const meterError=hasReading&&(startText===''||endText==='')?'Please enter both starting and ending meter readings.':hasReading&&end100<start100?'Ending reading must be greater than or equal to the starting reading.':'';
      meterStart.setCustomValidity(startText===''&&hasReading?meterError:'');meterEnd.setCustomValidity(meterError);
      const units=hasReading?(meterError?0:end100-start100):Math.round(legacyElectricityUnits*100);
      electricityUnits.value=(units/100).toFixed(2);
      const cleaningGuests=Math.max(0,Math.round(Number(cleaningGuestsInput.value||0))),cleaning=Math.max(minimum,perGuest*cleaningGuests),electricity=Math.round(unitRate*units/100);
      const lines=[['Venue amount before discount','',gross],['Venue discount',type==='none'?'No discount':type==='percent'?Number(discountValue.value||0)+'%':'Fixed amount',-discount],['Cleaning',cleaningGuests+' guests × Rs '+rupees(perGuest/100)+'; minimum Rs '+rupees(minimum/100),cleaning],['Refundable security deposit','Collected in full',deposit],['Electricity',(units/100)+' units × Rs '+rupees(unitRate/100),electricity]];
      let extraTotal=0,unavailable=false;
      document.querySelectorAll('.extra-charge-choice').forEach(choice=>{
        const key=choice.dataset.key,rate=rates.extras[key];
        const quantity=Array.from(document.querySelectorAll('.extra-charge-quantity')).find(field=>field.dataset.key===key);
        const display=Array.from(document.querySelectorAll('.extra-unit-rate')).find(field=>field.dataset.key===key);
        quantity.disabled=!choice.checked;quantity.required=choice.checked;
        display.textContent=rate?'(Rs '+rupees(Number(rate.rate))+' each)':'(Unavailable in latest Rate Card)';
        if(!choice.checked)return;
        if(!rate){unavailable=true;return;}
        const quantity100=Math.round(Number(quantity.value||0)*100),unit=cents(rate.rate),amount=Math.round(unit*quantity100/100);
        extraTotal+=amount;lines.push([rate.label,(quantity100/100)+' × Rs '+rupees(unit/100),amount]);
      });
      refreshRates.setCustomValidity(unavailable?'Deselect extra charges unavailable in the latest Rate Card, or keep the saved rates.':'');
      const warning=document.getElementById('paymentRateWarning');
      warning.textContent=meterError|| (cleaningGuests<1?'Choose Edit booking guests, enter the guest count, and save Information before saving pricing.':unavailable?'An extra charge is unavailable in the latest Rate Card. Deselect it or keep the saved rates.':'');
      warning.classList.toggle('show',!!warning.textContent);
      const grand=gross-discount+cleaning+electricity+deposit+extraTotal;
      lines.push(['Grand total including deposit','',grand]);
      const tbody=document.getElementById('paymentChargeBreakdown');tbody.replaceChildren();
      lines.forEach(([label,calculation,amount])=>{const row=document.createElement('tr');[label,calculation,(amount<0?'− ':'')+'Rs '+rupees(Math.abs(amount)/100)].forEach(text=>{const cell=document.createElement('td');cell.textContent=text;row.appendChild(cell)});tbody.appendChild(row)});
      document.getElementById('paymentElectricityRate').textContent=(hasReading&&!meterError?endText+' − '+startText+' = '+(units/100)+' units. ':!hasReading&&legacyElectricityUnits>0?'Saved units retained until readings are entered. ':'')+'Rs '+rupees(unitRate/100)+' per unit';
      document.getElementById('paymentRateBasis').textContent=savedRates&&!refreshRates.checked?'Saved booking rates are selected.':'Current Rate Card is selected for this quote.';
      const advance = Math.round(grand * cents(rates.advance_percent) / 10000);
      document.getElementById('paymentAdvancePreview').textContent = 'First instalment after saving pricing: Rs ' + rupees(advance / 100) + ' (' + Number(rates.advance_percent) + '% of booking total).';
      const rateAmounts = { venue: gross, discount, cleaning, electricity, extras: extraTotal, security_deposit: deposit };
      for (const [key, amount] of Object.entries(rateAmounts)) {
        if (!editedBreakdown.has(key)) breakdownInputs[key].value = (amount / 100).toFixed(2);
      }
      document.getElementById('paymentExtrasRow').hidden=extraTotal===0 && !editedBreakdown.has('extras');
      const net = updateBreakdownTotals();
      const nextPayment = Number(paymentAmountPaid.value || 0);
      const finalPaid = existingPaymentTotal + (paymentVerificationStatus.value !== 'rejected' ? nextPayment : 0);
      const excess = paymentTotalAmount.value !== '' && nextPayment > 0 && finalPaid > net + .001;
      paymentAmountWarning.textContent = excess ? 'Warning: paid total will exceed the grand total by Rs ' + rupees(finalPaid-net) + '.' : '';
      paymentAmountWarning.classList.toggle('show',excess);
    };
    paymentTotalAmount.addEventListener('input', () => { editedBreakdown.delete('venue'); updatePaymentWarning(); });
    const updateDiscount = () => { editedBreakdown.delete('discount'); updatePaymentWarning(); };
    discountValue.addEventListener('input', updateDiscount);
    discountType.addEventListener('change', updateDiscount);
    paymentAmountPaid.addEventListener('input', updatePaymentWarning);
    [paymentVerificationStatus,refreshRates].forEach(field=>field.addEventListener('change',updatePaymentWarning));
    [meterStart,meterEnd].forEach(field=>field.addEventListener('input',updatePaymentWarning));
    document.querySelectorAll('.extra-charge-choice,.extra-charge-quantity').forEach(field=>field.addEventListener('input',updatePaymentWarning));
    for (const [key, field] of Object.entries(breakdownInputs)) {
      field.addEventListener('input', () => {
        editedBreakdown.add(key);
        setPricingError();
        if (key === 'venue') updatePaymentWarning();
        else updateBreakdownTotals();
      });
    }
    paymentForm.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.isComposing || !event.target.matches('[data-pricing-fields] input[type="number"]:not([readonly])')) return;
      event.preventDefault();
      if (!event.repeat) paymentForm.requestSubmit(document.getElementById('paymentSavePricing'));
    });
    paymentForm.addEventListener('submit', (event) => {
      for (const key of editedBreakdown) {
        const field = breakdownInputs[key];
        if (!/^\d{1,10}(?:\.\d{1,2})?$/.test(field.value.trim())) {
          event.preventDefault();
          setPricingError('Enter a valid ' + breakdownLabels[key] + ' with up to two decimal places.');
          field.focus();
          return;
        }
      }
      if (editedBreakdown.has('venue')) paymentTotalAmount.value = breakdownInputs.venue.value.trim();
      if (editedBreakdown.has('discount')) {
        discountType.value = 'fixed';
        discountValue.disabled = false;
        discountValue.value = breakdownInputs.discount.value.trim();
      }
      if (editedBreakdown.has('venue') || editedBreakdown.has('discount')) updatePaymentWarning();
      if (event.submitter?.name === 'save_pricing') {
        for (const control of paymentForm.querySelectorAll('[data-pricing-fields] :is(input, select)')) {
          if (control.form === paymentForm && !control.reportValidity()) {
            event.preventDefault();
            return;
          }
        }
      }
      const overrides = {};
      for (const key of ['cleaning', 'electricity', 'extras', 'security_deposit']) {
        if (editedBreakdown.has(key)) overrides[key] = breakdownInputs[key].value.trim();
      }
      document.getElementById('pricingOverrides').value = JSON.stringify(overrides);
    });
    document.getElementById('editPaymentGuests').addEventListener('click',()=>{document.getElementById('tab-info').checked=true;const field=document.getElementById('adminGuestInput');field.scrollIntoView({behavior:'smooth',block:'center'});field.focus({preventScroll:true});});
    updatePaymentWarning();
  }

  const occasionSelect = document.getElementById('bookingOccasion');
  const customOccasion = document.getElementById('bookingCustomOccasion');
  const updateCustomOccasion = () => {
    if (!occasionSelect || !customOccasion) return;
    const showCustom = occasionSelect.value === '__other__';
    customOccasion.style.display = showCustom ? '' : 'none';
    customOccasion.required = showCustom;
    if (!showCustom) customOccasion.value = '';
  };
  if (occasionSelect) { occasionSelect.addEventListener('change', updateCustomOccasion); updateCustomOccasion(); }

  const bookingEventDate = document.getElementById('bookingEventDate');
  const bookingDatePicker = document.getElementById('bookingDatePicker');
  const bookingDateGrid = document.getElementById('bookingDateGrid');
  const bookingCalendarTitle = document.getElementById('bookingCalendarTitle');
  const bookingDateHint = document.getElementById('bookingDateHint');
  const bookingEventDateError = document.getElementById('bookingEventDateError');
  const bookingPrevMonth = document.getElementById('bookingPrevMonth');
  const bookingNextMonth = document.getElementById('bookingNextMonth');

  if (bookingEventDate && bookingDatePicker && bookingDateGrid) {
    const todayValue = '<?php echo h($today->format('Y-m-d')); ?>';
    const currentBookingId = <?php echo (int) $bookingId; ?>;
    const monthNames = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const chooseDateHint = bookingDateHint.textContent;
    const monthFromDate = (value) => new Date(value.slice(0, 7) + '-01T00:00:00');
    let visibleMonth = monthFromDate(bookingEventDate.value || todayValue);
    let calendarRequest;

    const setEventDateError = (message = '') => {
      if (!bookingEventDateError) return;
      bookingEventDateError.textContent = message;
      bookingEventDateError.classList.toggle('show', Boolean(message));
      bookingEventDate.setCustomValidity(message);
    };

    const renderBookingCalendar = async () => {
      calendarRequest?.abort();
      const request = new AbortController();
      calendarRequest = request;
      const month = visibleMonth;
      const currentMonthKey = `${String(month.getFullYear()).padStart(4, '0')}-${String(month.getMonth() + 1).padStart(2, '0')}`;
      bookingCalendarTitle.textContent = `${monthNames[month.getMonth()]} ${month.getFullYear()}`;
      bookingDateGrid.innerHTML = '<div class="booking-date-loading">Loading availability...</div>';
      bookingDateHint.textContent = 'Checking availability…';

      const booked = new Map();
      try {
        const availabilityUrl = '<?php echo app_url('../api/availability.php', 'admin'); ?>?month=' + encodeURIComponent(currentMonthKey)
          + (currentBookingId ? '&exclude_booking_id=' + encodeURIComponent(currentBookingId) : '');
        const response = await fetch(availabilityUrl, {
          headers: { 'X-Requested-With': 'fetch' }, signal: request.signal
        });
        const data = await response.json();
        if (!response.ok || !data.ok || !Array.isArray(data.booked_dates)) throw new Error('Calendar could not be loaded');
        if (request.signal.aborted) return;
        data.booked_dates.forEach(row => booked.set(row.event_date, row));
      } catch (error) {
        if (request.signal.aborted) return;
        bookingDateGrid.innerHTML = '';
        bookingDateHint.textContent = 'Could not load availability. Press Enter in the event date field to try again.';
        return;
      } finally {
        if (calendarRequest === request) calendarRequest = null;
      }

      bookingDateGrid.innerHTML = '';
      bookingDateHint.textContent = chooseDateHint;
      const lastDay = new Date(month);
      lastDay.setMonth(month.getMonth() + 1, 0);
      const offset = (month.getDay() + 6) % 7;
      for (let i = 0; i < offset; i++) {
        bookingDateGrid.appendChild(document.createElement('span'));
      }

      for (let day = 1; day <= lastDay.getDate(); day++) {
        const value = `${currentMonthKey}-${String(day).padStart(2, '0')}`;
        const bookedInfo = booked.get(value);
        const cell = document.createElement('button');
        cell.className = 'booking-date-cell';
        cell.type = 'button';
        cell.dataset.date = value;
        cell.innerHTML = `<strong>${day}</strong>`;

        if (bookedInfo) {
          const isConfirmedBooking = bookedInfo.calendar_status === 'booked';
          cell.classList.add('booked');
          cell.title = `${bookedInfo.client_name || 'Booking'} - ${isConfirmedBooking ? 'Booked' : 'On hold'}`;
          cell.innerHTML += `<small>${isConfirmedBooking ? 'Booked' : 'On hold'}</small>`;
          cell.disabled = true;
          cell.addEventListener('click', () => {
            setEventDateError('This date is booked or on hold. Please choose a green available date.');
            bookingDateHint.textContent = 'Choose another available date. Previous dates are allowed.';
          });
        } else {
          cell.classList.add('available');
          cell.innerHTML += '<small>Available</small>';
          cell.addEventListener('click', () => {
            bookingEventDate.value = value;
            setEventDateError('');
            bookingDateGrid.querySelectorAll('.selected').forEach((selected) => selected.classList.remove('selected'));
            cell.classList.add('selected');
            bookingDateHint.textContent = 'Selected date is available.';
          });
        }

        if (bookingEventDate.value === value) {
          cell.classList.add('selected');
          if (bookedInfo) {
            setEventDateError('This date is booked or on hold. Please choose a green available date.');
            bookingDateHint.textContent = 'Choose another available date. Previous dates are allowed.';
          } else {
            setEventDateError('');
            bookingDateHint.textContent = 'Selected date is available.';
          }
        }
        bookingDateGrid.appendChild(cell);
      }
    };

    const moveBookingMonth = (offset) => {
      const next = new Date(visibleMonth);
      next.setMonth(next.getMonth() + offset);
      visibleMonth = next;
      renderBookingCalendar();
    };
    bookingPrevMonth.addEventListener('click', () => moveBookingMonth(-1));
    bookingNextMonth.addEventListener('click', () => moveBookingMonth(1));
    const checkTypedBookingDate = (keyboard = false) => {
      const value = bookingEventDate.value;
      setEventDateError('');
      if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        bookingDateGrid.querySelectorAll('.selected').forEach(cell => cell.classList.remove('selected'));
        if (keyboard || value) setEventDateError('Please enter a complete event date.');
        return;
      }
      visibleMonth = monthFromDate(value);
      renderBookingCalendar();
    };
    bookingEventDate.addEventListener('change', () => checkTypedBookingDate());
    bookingEventDate.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.isComposing) return;
      event.preventDefault();
      if (!event.repeat) checkTypedBookingDate(true);
    });
    renderBookingCalendar();
  }

</script>
<?php include __DIR__ . '/../includes/pin-area-picker.php'; ?>
<?php if ($canUseRazorpay): ?>
<div hidden id="razorpay-checkout-config" data-checkout="admin" data-csrf="<?= h(referral_csrf_token()) ?>"
     data-create-url="<?= h(app_url('api/create-order.php')) ?>" data-verify-url="<?= h(app_url('api/verify-payment.php')) ?>"></div>
<script src="https://checkout.razorpay.com/v1/checkout.js" defer></script>
<script src="<?= h(app_url('assets/razorpay-checkout.js')) ?>" defer></script>
<?php endif; ?>
<?php admin_page_end(); ?>
