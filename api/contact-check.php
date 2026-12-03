<?php
require_once __DIR__ . '/_bootstrap.php';
api_require_db();
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/client_auth.php';

header('Cache-Control: no-store, private');
$genericMessage = 'This contact is already used.';
if (($_POST['check'] ?? '') === 'client-account') {
    $token = $_POST['customer_token'] ?? '';
    if (!is_string($token) || !hash_equals(referral_csrf_token(), $token)) {
        json_response(['ok' => false], 403);
    }
    $phone = is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '';
    $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
    $whatsapp = client_normalize_phone($_POST['whatsapp_number'] ?? null);
    $eventDate = $_POST['event_date'] ?? '';
    $whatsappMessage = $whatsapp !== '' && is_string($eventDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $eventDate)
        ? duplicate_booking_contact_message('', '', null, $whatsapp, false, '', $eventDate)
        : '';
    json_response([
        'ok' => true,
        'account_matches' => client_booking_contact_matches($phone, $email),
        'fields' => ['whatsapp_number' => $whatsappMessage !== '' ? $genericMessage : ''],
    ]);
}

$phone = (string) ($_GET['phone'] ?? '');
$whatsapp = (string) ($_GET['whatsapp_number'] ?? '');
$email = (string) ($_GET['email'] ?? '');
$eventDate = (string) ($_GET['event_date'] ?? '');
$adminUser = staff_for_screen('bookings');
$showDetails = $adminUser && (string) ($_GET['details'] ?? '') === '1';
$excludeId = $adminUser ? max(0, (int) ($_GET['exclude_booking_id'] ?? 0)) : 0;

$excludeBookingId = $excludeId > 0 ? $excludeId : null;
$returningCustomer=$phone!=='' ? returning_customer_context($phone) : null;
$sameCustomerPhone=$returningCustomer['phone'] ?? '';
if ($phone !== '' && client_normalize_phone($phone) === client_current_phone()) {
    $sameCustomerPhone = client_current_phone();
}
if($adminUser && $excludeBookingId){
    $original=db()->prepare('SELECT phone FROM event_bookings WHERE id=?');$original->execute([$excludeBookingId]);
    $originalPhone=$original->fetchColumn();
    if($originalPhone && customer_phone($originalPhone)===customer_phone($phone))$sameCustomerPhone=customer_phone($phone);
}
$phoneMessage = preg_replace('/\D+/', '', $phone) !== ''
    ? duplicate_booking_contact_message($phone, '', $excludeBookingId, '', false, $sameCustomerPhone, $eventDate)
    : '';
$whatsappMessage = preg_replace('/\D+/', '', $whatsapp) !== ''
    ? duplicate_booking_contact_message('', '', $excludeBookingId, $whatsapp, false, $sameCustomerPhone, $eventDate)
    : '';
$emailMessage = trim($email) !== ''
    ? duplicate_booking_contact_message('', $email, $excludeBookingId, '', false, $sameCustomerPhone, $eventDate)
    : '';
$message = $phoneMessage ?: ($whatsappMessage ?: $emailMessage);
$returningCustomer = $returningCustomer ?: ($whatsapp !== '' ? returning_customer_context($whatsapp) : null);
$formatMessage = static function (string $fieldMessage) use ($showDetails, $genericMessage): string {
    if ($fieldMessage === '') {
        return '';
    }
    return $showDetails ? $fieldMessage : $genericMessage;
};

json_response([
    'ok' => true,
    'duplicate' => $message !== '',
    'returning_verified' => $returningCustomer!==null,
    'message' => $formatMessage($message),
    'fields' => [
        'phone' => $formatMessage($phoneMessage),
        'whatsapp_number' => $formatMessage($whatsappMessage),
        'email' => $formatMessage($emailMessage),
    ],
]);
