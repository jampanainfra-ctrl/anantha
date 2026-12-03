<?php
require_once __DIR__ . '/../includes/admin_layout.php';
admin_page_start('Bookings & Payments', 'bookings', 'View bookings, payment totals, and outstanding balances.');
$ready = db_ready();
if ($ready) {
    ensure_booking_enquiry_schema();
    ensure_payment_verification_schema();
    ensure_package_schema();
    ensure_event_inspection_schema();
    ensure_booking_review_schema();
}

$filter = $_GET['filter'] ?? 'active';
$search = trim($_GET['q'] ?? '');
$whereParts = ["b.booking_status <> 'cancelled'", "b.booking_status <> 'event_over'"];
$params = [];
if ($filter === 'pending') {
    $whereParts = ["b.booking_status = 'pending'"];
} elseif ($filter === 'review_pending') {
    $whereParts = [booking_pending_reviews_filter_sql()];
} elseif ($filter === 'upcoming') {
    $whereParts = ["b.event_date >= CURDATE()", "b.booking_status <> 'event_over'", "b.booking_status <> 'cancelled'"];
} elseif ($filter === 'over') {
    $whereParts = ["(b.booking_status = 'event_over' OR b.event_date < CURDATE())"];
}
if ($search !== '') {
    $whereParts[] = "(b.booking_reference LIKE ? OR b.client_name LIKE ? OR b.phone LIKE ? OR b.whatsapp_number LIKE ? OR b.event_type LIKE ? OR b.area_from LIKE ? OR b.city_district LIKE ?)";
    $searchTerm = '%' . $search . '%';
    $params = array_fill(0, 7, $searchTerm);
}
$where = 'WHERE ' . implode(' AND ', $whereParts);

$bookings = [];
if ($ready) {
    $requestStatusSql = booking_review_request_status_sql();
    $stmt = db()->prepare("SELECT b.*, p.package_name, p.guest_range, p.price AS package_price,
        CASE WHEN COALESCE(review_map.pending_review,0)=1 THEN 'pending' WHEN latest_review.id IS NOT NULL THEN latest_review.status ELSE ($requestStatusSql) END AS admin_review_status,
        latest_review.id AS admin_review_id, COALESCE(pay.verified_total,0) AS verified_total, COALESCE(pen.total,0) AS penalty_total
        FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id
        LEFT JOIN (SELECT booking_id,MAX(id) AS latest_id,MAX(CASE WHEN status='pending' THEN 1 ELSE 0 END) AS pending_review FROM reviews WHERE booking_id IS NOT NULL GROUP BY booking_id) review_map ON review_map.booking_id=b.id
        LEFT JOIN reviews latest_review ON latest_review.id=review_map.latest_id
        LEFT JOIN (SELECT booking_id,SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END) AS verified_total FROM payments WHERE verification_status='verified' GROUP BY booking_id) pay ON pay.booking_id=b.id
        LEFT JOIN (SELECT booking_id,SUM(amount) AS total FROM event_penalties GROUP BY booking_id) pen ON pen.booking_id=b.id
        $where ORDER BY b.event_date ASC, b.id DESC");
    $stmt->execute($params);
    $bookings = $stmt->fetchAll();
}
?>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql in phpMyAdmin first.</div><?php endif; ?>

<section class="card">
  <div class="booking-grid-toolbar">
    <?php admin_search_form('bookings.php', 'Search bookings', $search, ['filter' => $filter]); ?>
    <?php if (staff_control_available('bookings', 'add')): ?><a class="btn gold" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>">Add New Booking</a><?php endif; ?>
  </div>
  <div class="filters">
    <?php foreach (['active'=>'Current','pending'=>'Need follow up','review_pending'=>'Pending reviews','upcoming'=>'Today & future','over'=>'Past events'] as $key => $label): ?>
      <a class="<?php echo $filter === $key ? 'on' : ''; ?>" href="?filter=<?php echo h($key); ?><?php echo $search !== '' ? '&q=' . h(rawurlencode($search)) : ''; ?>"><?php echo h($label); ?></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap booking-table-wrap" role="region" aria-label="Bookings and payments table" tabindex="0">
    <table class="booking-table">
      <thead>
        <tr>
          <th class="admin-serial-heading" scope="col">Sl. No.</th>
          <th>Customer</th>
          <th>Aadhaar</th>
          <th>Event</th>
          <th>Place / Guests</th>
          <th>Original / Discount</th>
          <th>Paid amount</th>
          <th>Balance amount</th>
          <th>Status</th>
          <th>Review status</th>
          <th>Documents / Manage</th>
        </tr>
      </thead>
      <tbody>
    <?php foreach ($bookings as $index => $booking): ?>
      <?php
        $price = booking_price_summary($booking);
        $originalAmount = $price['gross'];
        $paidCents = booking_paid_cents($booking['verified_total']);
        $paidTotal = $paidCents / 100;
        $penaltyCents = pricing_money_cents($booking['penalty_total'], 'penalty total', 15);
        $balance = booking_balance_cents($price['net_cents'], $penaltyCents, $paidCents) / 100;
      ?>
      <tr>
        <td><span class="grid-row-number"><?php echo $index + 1; ?></span></td>
        <td>
          <div class="grid-client"><strong><?php echo h($booking['client_name']); ?></strong><small>Customer ID: <?php echo h($booking['phone'] ?: ('#' . (int) $booking['id'])); ?></small><small>Reference code: <?php echo h($booking['booking_reference'] ?? ('#' . (int) $booking['id'])); ?></small><small>Date: <?php echo h(date('d M Y', strtotime($booking['event_date']))); ?></small></div>
        </td>
        <td>
          <?php if (!empty($booking['aadhaar_image'])): ?>
            <?php document_preview_link(app_url('../api/client-document.php', 'admin') . '?booking_id=' . (int) $booking['id'], 'Aadhaar image for ' . $booking['client_name']); ?>
          <?php else: ?>
            <span class="muted-text">Not uploaded</span>
          <?php endif; ?>
          <?php if (!empty($booking['aadhaar_number'])): ?><small class="grid-detail">No: <?php echo h($booking['aadhaar_number']); ?></small><?php endif; ?>
        </td>
        <td>
          <div class="grid-event"><strong><?php echo h(date('d M Y', strtotime($booking['event_date']))); ?></strong><span><?php echo h($booking['event_type'] ?: 'Event'); ?></span><small><?php echo h($booking['package_name'] ? $booking['package_name'] . ' - ' . $booking['guest_range'] : 'No package'); ?></small><small>Guests: <?php echo h($booking['guests'] ?: 'Not added'); ?></small></div>
        </td>
        <td>
          <div class="grid-place"><span><?php echo h(trim(($booking['area_from'] ?? '') . ', ' . ($booking['city_district'] ?? ''), ', ') ?: 'Not added'); ?></span><?php if (!empty($booking['client_state'])): ?><small>State: <?php echo h($booking['client_state']); ?></small><?php endif; ?><?php if (!empty($booking['pin_code'])): ?><small>PIN: <?php echo h($booking['pin_code']); ?></small><?php endif; ?><?php if (!empty($booking['note'])): ?><small>Note: <?php echo h($booking['note']); ?></small><?php endif; ?></div>
        </td>
        <td><small>Original amount</small><br><strong class="money-value">Rs <?php echo h(number_format($originalAmount,2)); ?></strong><br><small>Discount amount</small><br><strong class="money-value">Rs <?php echo h(number_format($price['discount'],2)); ?></strong></td>
        <td>
          <small>Paid amount</small><br><strong class="money-value">Rs <?php echo h(number_format($paidTotal,2)); ?></strong>
        </td>
        <td><small>Balance amount</small><br><strong class="money-value <?php echo $balance > 0 ? 'due' : 'settled'; ?>">Rs <?php echo h(number_format($balance,2)); ?></strong></td>
        <td>
          <span class="badge <?php echo h($booking['booking_status']); ?>"><?php echo h(status_label($booking['booking_status'])); ?></span>
        </td>
        <td>
          <?php
          $reviewStatus = $booking['admin_review_status'];
          $reviewLabel = (booking_review_statuses() + booking_review_request_statuses())[$reviewStatus];
          $reviewClass = match ($reviewStatus) {
              'pending', 'awaiting_request', 'requested' => 'review-pending',
              'published', 'review_received' => 'confirmed',
              'hidden' => 'review-hidden',
              default => 'muted-text',
          };
          $reviewUrl = !empty($booking['admin_review_id'])
              ? app_url('reviews.php?status=' . rawurlencode($reviewStatus), 'admin')
              : app_url('booking-form.php', 'admin') . '?id=' . (int) $booking['id'] . '#booking-review';
          ?>
          <a href="<?= h($reviewUrl) ?>" class="<?= $reviewStatus === 'not_due' ? '' : 'badge ' ?><?= h($reviewClass) ?>"><?= h($reviewLabel) ?></a>
        </td>
        <td>
          <div class="booking-document-actions">
            <a class="btn booking-doc-action" target="_blank" rel="noopener" href="<?php echo h(app_url('booking-document.php', 'admin')); ?>?id=<?php echo (int) $booking['id']; ?>&amp;type=quotation">Quotation</a>
            <a class="btn booking-doc-action" target="_blank" rel="noopener" href="<?php echo h(app_url('booking-document.php', 'admin')); ?>?id=<?php echo (int) $booking['id']; ?>&amp;type=invoice">Invoice</a>
            <a class="btn gold grid-manage" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $booking['id']; ?>#payments">Manage</a>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$bookings): ?>
      <tr><td colspan="11">No bookings found. Use Add New Booking to create one.</td></tr>
    <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php admin_page_end(); ?>
