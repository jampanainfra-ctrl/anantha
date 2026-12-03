<?php
require_once __DIR__ . '/_bootstrap.php';
api_require_db();
require_once __DIR__.'/../includes/admin_auth.php';
$isAdmin=staff_for_screen('bookings')!==null;
header('Cache-Control: no-store, private');
foreach(['date','month','exclude_booking_id'] as $key)if(isset($_GET[$key])&&!is_scalar($_GET[$key]))json_response(['ok'=>false,'error'=>'Please enter a valid date or month.'],422);

$date = trim((string) ($_GET['date'] ?? ''));
$excludeBookingId = $isAdmin ? max(0, (int) ($_GET['exclude_booking_id'] ?? 0)) : 0;

if ($date !== '') {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        json_response(['ok' => false, 'error' => 'Use date format YYYY-MM-DD.'], 422);
    }

    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        json_response(['ok' => false, 'error' => 'Use a valid date.'], 422);
    }

    $params = [$date];
    $excludeSql = '';
    if ($excludeBookingId > 0) {
        $excludeSql = ' AND id <> ?';
        $params[] = $excludeBookingId;
    }
    $stmt = db()->prepare("SELECT event_date, client_name, event_type, booking_status, payment_status FROM event_bookings WHERE event_date=? AND booking_status <> 'cancelled'{$excludeSql} ORDER BY id DESC LIMIT 1");
    $stmt->execute($params);
    $booking = $stmt->fetch() ?: null;
    $calendarStatus = $booking ? booking_calendar_status($booking['booking_status'], $booking['payment_status']) : null;
    if($booking && !$isAdmin)$booking=array_intersect_key($booking,array_flip(['event_date','booking_status']));
    $isPast = $dateObject < new DateTimeImmutable('today');

    json_response([
        'ok' => true,
        'date' => $date,
        'available' => !$isPast && !$booking,
        'status' => $isPast ? 'past' : ($calendarStatus ?? 'available'),
        'booking' => $booking,
    ]);
}

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    json_response(['ok' => false, 'error' => 'Use month format YYYY-MM.'], 422);
}

$start = $month . '-01';
$monthObject=DateTimeImmutable::createFromFormat('!Y-m',$month);
if(!$monthObject||$monthObject->format('Y-m')!==$month)json_response(['ok'=>false,'error'=>'Please enter a valid calendar month.'],422);
$end = date('Y-m-t', strtotime($start));
$params = [$start, $end];
$excludeSql = '';
if ($excludeBookingId > 0) {
    $excludeSql = ' AND id <> ?';
    $params[] = $excludeBookingId;
}
$stmt = db()->prepare("SELECT event_date, client_name, event_type, booking_status, payment_status FROM event_bookings WHERE event_date BETWEEN ? AND ? AND booking_status <> 'cancelled'{$excludeSql} ORDER BY event_date");
$stmt->execute($params);
$booked = $stmt->fetchAll();
foreach($booked as &$row)$row['calendar_status']=booking_calendar_status($row['booking_status'],$row['payment_status']);
unset($row);
if(!$isAdmin)$booked=array_map(static fn(array $row):array=>array_intersect_key($row,array_flip(['event_date','booking_status','calendar_status'])),$booked);
json_response(['ok' => true, 'month' => $month, 'booked_dates' => $booked]);
