<?php
require_once __DIR__ . '/_bootstrap.php';
api_require_db();
api_require_admin('bookings');
ensure_package_schema();
ensure_payment_verification_schema();

$filter = $_GET['filter'] ?? 'active';
$where = "WHERE booking_status <> 'cancelled'";
if ($filter === 'pending') {
    $where = "WHERE booking_status = 'pending'";
} elseif ($filter === 'upcoming') {
    $where = "WHERE event_date >= CURDATE() AND booking_status <> 'event_over' AND booking_status <> 'cancelled'";
} elseif ($filter === 'over') {
    $where = "WHERE booking_status = 'event_over' OR event_date < CURDATE()";
}
$bookings = db()->query("SELECT b.*, p.price AS package_price FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id $where ORDER BY b.event_date ASC, b.id DESC")->fetchAll();
foreach ($bookings as &$booking) {
    $booking['venue_amount'] = booking_venue_amount($booking);
}
unset($booking);
json_response(['ok' => true, 'filter' => $filter, 'bookings' => $bookings]);
