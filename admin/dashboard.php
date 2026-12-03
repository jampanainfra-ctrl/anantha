<?php
require_once __DIR__ . '/../includes/admin_layout.php';
$admin = admin_page_start('Dashboard', 'dashboard');
$ready = db_ready();
$stats = ['pending' => 0, 'upcoming' => 0, 'reviews' => 0];
$statusMetrics = [];
$monthRow = [];
$monthRevenueCents = 0;
$calendarBookings = [];
$yearlyMonths = [];
$dashboardLeads = [];
$balanceReminders = [];
$canViewBalanceReminders = false;
$canSharePaymentLinks = false;
$emptyAmounts = ['total' => 0, 'paid' => 0, 'balance' => 0];
$paymentOverviewCents = $emptyAmounts;
$monthlyPayments = [];
$nextEvent = null;
$today = new DateTimeImmutable('today');
$currentHour = (int) (new DateTimeImmutable())->format('G');
$greeting = $currentHour < 12 ? 'Good morning' : ($currentHour < 17 ? 'Good afternoon' : 'Good evening');
$selectedMonth = $_GET['month'] ?? $today->format('Y-m');
$monthDate = DateTimeImmutable::createFromFormat('!Y-m', $selectedMonth) ?: $today->modify('first day of this month');
$selectedMonth = $monthDate->format('Y-m');
$currentYear = (int) $today->format('Y');
$defaultFyStart = (int) $today->format('n') >= 4 ? $currentYear : $currentYear - 1;
$fyStart = (int) ($_GET['fy'] ?? $defaultFyStart);
if ($fyStart < 2020 || $fyStart > $currentYear + 2) {
    $fyStart = $defaultFyStart;
}
$fyEnd = $fyStart + 1;
$fyStartDate = sprintf('%04d-04-01', $fyStart);
$fyEndDate = sprintf('%04d-03-31', $fyEnd);
$monthStart = $monthDate->format('Y-m-01');
$monthEnd = $monthDate->format('Y-m-t');
for ($offset = 0; $offset < 12; $offset++) {
    $monthPoint = (new DateTimeImmutable($fyStartDate))->modify('+' . $offset . ' months');
    $yearlyMonths[$monthPoint->format('Y-m')] = [
        'label' => $monthPoint->format('M'),
        'total' => 0,
        'confirmed' => 0,
    ];
    $monthlyPayments[$monthPoint->format('Y-m')] = [
        'label' => $monthPoint->format('M'),
        'name' => $monthPoint->format('F Y'),
        'amounts' => $emptyAmounts,
    ];
}
if ($ready) {
    ensure_payment_verification_schema();
    ensure_booking_enquiry_schema();
    ensure_package_schema();
    ensure_event_inspection_schema();
    ensure_leads_schema();
    ensure_booking_review_schema();
    if (staff_for_screen('bookings')) {
        $canViewBalanceReminders = true;
        $balanceReminders = booking_balance_reminders(new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')));
        $canSharePaymentLinks = staff_control_available('bookings', 'add') || staff_control_available('bookings', 'edit');
    }
    $stats = [
        'pending' => (int) db()->query("SELECT COUNT(*) FROM event_bookings WHERE booking_status='pending'")->fetchColumn(),
        'upcoming' => (int) db()->query("SELECT COUNT(*) FROM event_bookings WHERE event_date >= CURDATE() AND booking_status <> 'event_over' AND booking_status <> 'cancelled'")->fetchColumn(),
        'reviews' => booking_pending_reviews_count(),
    ];
    $leadFollowUpCount = (int) db()->query("SELECT COUNT(*) FROM leads WHERE lead_status NOT IN ('converted','rejected') AND follow_up_stage<>'done' AND follow_up_due_at<=NOW()")->fetchColumn();
    $interestedLeadCount = (int) db()->query("SELECT COUNT(*) FROM leads WHERE lead_status='interested'")->fetchColumn();
    $dashboardLeads = db()->query("SELECT id, booking_reference, client_name, phone, event_date, event_type, guests, booking_status, payment_status, created_by, created_at FROM event_bookings WHERE booking_status NOT IN ('event_over','cancelled') ORDER BY created_at DESC LIMIT 10")->fetchAll();
    $paymentRows = db()->query("SELECT b.event_date,b.proposal_amount,b.discount_type,b.discount_value,b.rate_card_snapshot,
        pkg.price AS package_price,COALESCE(p.paid,0) AS paid,COALESCE(pen.total,0) AS penalty_total
        FROM event_bookings b LEFT JOIN event_packages pkg ON pkg.id=b.package_id
        LEFT JOIN (SELECT booking_id,SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END) AS paid FROM payments WHERE verification_status='verified' GROUP BY booking_id) p ON p.booking_id=b.id
        LEFT JOIN (SELECT booking_id,SUM(amount) AS total FROM event_penalties GROUP BY booking_id) pen ON pen.booking_id=b.id
        WHERE b.booking_status <> 'cancelled'");
    foreach ($paymentRows as $paymentRow) {
        $price = booking_price_summary($paymentRow);
        $paidCents = booking_paid_cents($paymentRow['paid']);
        $penaltyCents = pricing_money_cents($paymentRow['penalty_total'], 'penalty total', 15);
        $amounts = [
            'total' => $price['net_cents'] + $penaltyCents,
            'paid' => $paidCents,
            'balance' => booking_balance_cents($price['net_cents'], $penaltyCents, $paidCents),
        ];
        $eventMonth = substr($paymentRow['event_date'], 0, 7);
        foreach ($amounts as $key => $amount) {
            $paymentOverviewCents[$key] += $amount;
            if (isset($monthlyPayments[$eventMonth])) {
                $monthlyPayments[$eventMonth]['amounts'][$key] += $amount;
            }
        }
        if ($eventMonth === $selectedMonth) $monthRevenueCents += $paidCents;
    }
    $nextEvent = db()->query("SELECT id, booking_reference, client_name, event_date, event_type, guests, booking_status FROM event_bookings WHERE event_date >= CURDATE() AND booking_status NOT IN ('event_over','cancelled') ORDER BY event_date ASC, id ASC LIMIT 1")->fetch();
    $stmt = db()->prepare("SELECT booking_status, COUNT(*) AS total FROM event_bookings WHERE event_date BETWEEN ? AND ? GROUP BY booking_status");
    $stmt->execute([$fyStartDate, $fyEndDate]);
    foreach ($stmt->fetchAll() as $row) {
        $statusMetrics[$row['booking_status']] = (int) $row['total'];
    }
    $stmt = db()->prepare("SELECT DATE_FORMAT(event_date, '%Y-%m') AS month_key, COUNT(*) AS total, SUM(CASE WHEN booking_status IN ('confirmed','event_happening','event_over') THEN 1 ELSE 0 END) AS confirmed FROM event_bookings WHERE event_date BETWEEN ? AND ? AND booking_status <> 'cancelled' GROUP BY month_key ORDER BY month_key");
    $stmt->execute([$fyStartDate, $fyEndDate]);
    foreach ($stmt->fetchAll() as $row) {
        if (isset($yearlyMonths[$row['month_key']])) {
            $yearlyMonths[$row['month_key']]['total'] = (int) $row['total'];
            $yearlyMonths[$row['month_key']]['confirmed'] = (int) $row['confirmed'];
        }
    }
    $stmt = db()->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN booking_status IN ('confirmed','event_happening','event_over') THEN 1 ELSE 0 END) AS confirmed, SUM(CASE WHEN booking_status='pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN booking_status='cancelled' THEN 1 ELSE 0 END) AS cancelled FROM event_bookings WHERE event_date BETWEEN ? AND ?");
    $stmt->execute([$monthStart, $monthEnd]);
    $monthRow = $stmt->fetch() ?: [];
    $stmt = db()->prepare("SELECT id, client_name, event_date, booking_status, payment_status FROM event_bookings WHERE event_date BETWEEN ? AND ? AND booking_status <> 'cancelled' ORDER BY event_date ASC");
    $stmt->execute([$monthStart, $monthEnd]);
    foreach ($stmt->fetchAll() as $row) {
        $calendarBookings[$row['event_date']][] = $row;
    }
}
$paymentOverview = array_map(static fn(int $cents): float => $cents / 100, $paymentOverviewCents);
$paymentSeries = ['total' => 'Booking value', 'paid' => 'Net received', 'balance' => 'Outstanding'];
$paymentMax = $paymentMin = 0;
$lastMonthWithAmounts = null;
foreach ($monthlyPayments as $paymentMonthKey => $paymentMonth) {
    $amounts = $paymentMonth['amounts'];
    $paymentMax = max($paymentMax, ...array_values($amounts));
    $paymentMin = min($paymentMin, ...array_values($amounts));
    if ($amounts !== $emptyAmounts) $lastMonthWithAmounts = $paymentMonthKey;
}
$hasPaymentChartAmounts = $lastMonthWithAmounts !== null;
$chartMonth = isset($monthlyPayments[$selectedMonth]) ? $selectedMonth : array_key_first($monthlyPayments);
if ($hasPaymentChartAmounts && (!isset($monthlyPayments[$selectedMonth]) || (!isset($_GET['month']) && $monthlyPayments[$chartMonth]['amounts'] === $emptyAmounts))) {
    $chartMonth = $lastMonthWithAmounts;
}
$formatPaymentAmount = static fn(int $cents): string => ($cents < 0 ? '−' : '') . '₹' . number_format(abs($cents) / 100, 2);
$formatPaymentTick = static function (int $cents) use ($formatPaymentAmount): string {
    $absolute = abs($cents);
    foreach ([1000000000 => 'Cr', 10000000 => 'L', 100000 => 'k'] as $unit => $suffix) {
        if ($absolute >= $unit) {
            return ($cents < 0 ? '−' : '') . '₹' . rtrim(rtrim(number_format($absolute / $unit, 2, '.', ''), '0'), '.') . $suffix;
        }
    }
    return rtrim(rtrim($formatPaymentAmount($cents), '0'), '.');
};
$roughStep = max(1, ($paymentMax - $paymentMin) / 4);
$magnitude = 10 ** floor(log10($roughStep));
$step = min(array_filter([1, 2, 2.5, 5, 10], static fn($factor) => $factor * $magnitude >= $roughStep));
$paymentStep = max(1, (int) ceil($step * $magnitude));
$chartMax = (int) ceil($paymentMax / $paymentStep) * $paymentStep;
$chartMin = (int) floor($paymentMin / $paymentStep) * $paymentStep;
$chartRange = max(1, $chartMax - $chartMin);
$monthMetrics = [
    'enquiries' => ['Enquiries', (string) (int) ($monthRow['total'] ?? 0)],
    'booked' => ['Booked / active', (string) (int) ($monthRow['confirmed'] ?? 0)],
    'pending' => ['Pending follow-up', (string) (int) ($monthRow['pending'] ?? 0)],
    'cancelled' => ['Cancelled', (string) (int) ($monthRow['cancelled'] ?? 0)],
    'payments' => ['Net received', $formatPaymentAmount($monthRevenueCents)],
];
$yearGraphStep = max(1, (int) ceil(max(array_column($yearlyMonths, 'total')) / 4));
$yearGraphMax = $yearGraphStep * 4;
$fyBookingTotal = array_sum(array_column($yearlyMonths, 'total'));
$fyConfirmedTotal = array_sum(array_column($yearlyMonths, 'confirmed'));
$fyLabel = 'FY ' . $fyStart . '–' . substr((string) $fyEnd, -2);
$statusLabels = booking_statuses();
$statusLabels['pending'] = 'Pending / proposed';
$statusMetrics['pending'] = ($statusMetrics['pending'] ?? 0) + ($statusMetrics['proposal_sent'] ?? 0);
$statusMetrics['confirmed'] = ($statusMetrics['confirmed'] ?? 0) + ($statusMetrics['event_happening'] ?? 0);
$statusTotal = array_sum(array_intersect_key($statusMetrics, $statusLabels));
$statusSegments = [];
$statusOffset = 0;
foreach ($statusLabels as $key => $label) {
    $count = $statusMetrics[$key] ?? 0;
    if ($count === 0 || $statusTotal === 0) continue;
    $start = $statusOffset / $statusTotal * 100;
    $statusOffset += $count;
    $end = $statusOffset / $statusTotal * 100;
    $statusSegments[] = sprintf('var(--status-%s) %.4F%% %.4F%%', $key, $start, $end);
}
$followUpCount = (int) $stats['pending'] + (int) $stats['reviews'];
$paymentPaidPercent = $paymentOverview['total'] > 0 ? max(0, min(100, ($paymentOverview['paid'] / $paymentOverview['total']) * 100)) : 0;
$calendarFirstDay = $monthDate->modify('first day of this month');
$calendarDays = (int) $calendarFirstDay->format('t');
$calendarOffset = ((int) $calendarFirstDay->format('N')) - 1;
$calendarPrev = $monthDate->modify('-1 month');
$calendarNext = $monthDate->modify('+1 month');
?>
<header class="dashboard-page-heading">
  <div>
    <h1>Dashboard</h1>
    <time datetime="<?php echo h($today->format('Y-m-d')); ?>"><?php echo h($today->format('l, d F Y')); ?></time>
  </div>
  <div class="dashboard-workspace-actions">
    <a class="btn dashboard-download" href="<?php echo h(admin_export_url('dashboard', $_GET)); ?>"><i class="fa-solid fa-file-excel" aria-hidden="true"></i> Download Excel</a>
    <button class="btn dashboard-customize" type="button" data-dashboard-customize aria-pressed="false" aria-controls="dashboardWidgets" hidden>Customize</button>
    <button class="btn dashboard-add-block" type="button" data-dashboard-add hidden><i class="fa-solid fa-plus" aria-hidden="true"></i> Add block</button>
  </div>
</header>
<div class="dashboard-layout-status" data-dashboard-feedback hidden>
  <span role="status" data-dashboard-status></span>
  <button class="btn" type="button" data-dashboard-undo hidden>Undo</button>
  <button class="btn" type="button" data-dashboard-retry hidden>Retry</button>
</div>
<dialog class="dashboard-block-dialog" data-dashboard-dialog aria-labelledby="dashboardBlockTitle">
  <form data-dashboard-block-form>
    <div class="dashboard-dialog-heading">
      <h2 id="dashboardBlockTitle">Add block</h2>
      <button class="btn" type="button" data-dashboard-close aria-label="Close">×</button>
    </div>
    <div class="dashboard-block-form-fields">
      <label data-dashboard-catalog-field>Block<select name="block" required></select></label>
      <label>Place in<select name="destination" required></select></label>
      <label>Position<select name="position"></select></label>
      <div class="dashboard-block-dimensions" data-dashboard-dimensions hidden>
        <label>Width<select name="width"><option value="">Default</option><option value="quarter">Quarter</option><option value="third">Third</option><option value="half">Half</option><option value="wide">Two-thirds</option><option value="full">Full</option></select></label>
        <label>Height<select name="height"><option value="">Default</option><option value="short">Short</option><option value="normal">Normal</option><option value="tall">Tall</option></select></label>
        <label>Align<select name="align"><option value="">Default</option><option value="left">Left</option><option value="center">Center</option><option value="right">Right</option><option value="stretch">Fill</option></select></label>
      </div>
    </div>
    <div class="dashboard-dialog-actions">
      <button class="btn" type="button" data-dashboard-reset>Reset layout</button>
      <button class="btn" type="button" data-dashboard-remove hidden>Remove block</button>
      <button class="btn dashboard-add-block" type="submit" data-dashboard-apply>Add block</button>
    </div>
  </form>
</dialog>
<p class="dashboard-workspace-empty" data-dashboard-empty-message hidden>Your dashboard is empty. Use Add block to bring sections or cards back.</p>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql in phpMyAdmin first.</div><?php endif; ?>
<div class="dashboard-widgets" id="dashboardWidgets" data-admin-dashboard-items data-dashboard-group="workspace" data-dashboard-group-label="Main dashboard" data-preferences-url="<?php echo h(app_url('../api/dashboard-preferences.php?scope=admin', 'admin')); ?>" data-csrf="<?php echo h(referral_csrf_token()); ?>">
<section class="dashboard-top" data-dashboard-item="section.overview" data-dashboard-label="Today and availability" data-dashboard-group="top">
  <section class="dashboard-hero" data-dashboard-item="overview.hero" data-dashboard-label="Welcome and payments" data-dashboard-group="hero">
    <div data-dashboard-item="overview.greeting" data-dashboard-label="Welcome message">
      <h2><?php echo h($greeting); ?>, <?php echo h($admin['name']); ?></h2>
    </div>
    <div class="hero-pulse" data-dashboard-item="overview.pulse" data-dashboard-label="Follow-up and booking counts" data-dashboard-group="pulse">
        <span data-dashboard-item="pulse.followups" data-dashboard-label="Follow-ups"><strong><?php echo $followUpCount; ?></strong> Follow-ups</span>
        <span data-dashboard-item="pulse.fybookings" data-dashboard-label="Financial year bookings"><strong><?php echo $fyBookingTotal; ?></strong> FY bookings</span>
        <span data-dashboard-item="pulse.booked" data-dashboard-label="Booked"><strong><?php echo $fyConfirmedTotal; ?></strong> Booked</span>
    </div>
    <div class="hero-payment" data-dashboard-item="overview.payment" data-dashboard-label="Payment summary" aria-label="Payments: Rs <?php echo h(number_format($paymentOverview['paid'], 2)); ?> paid out of Rs <?php echo h(number_format($paymentOverview['total'], 2)); ?> total; Rs <?php echo h(number_format($paymentOverview['balance'], 2)); ?> balance">
      <div class="hero-payment-ring<?php echo $paymentOverview['total'] > 0 ? '' : ' is-empty'; ?>" aria-hidden="true" style="--paid-percent:<?php echo h(number_format($paymentPaidPercent, 2, '.', '')); ?>%"><div><strong><?php echo h(number_format($paymentPaidPercent)); ?>%</strong><span>paid</span></div></div>
      <div class="hero-payment-amounts"><span><i class="total"></i>Total <b>Rs <?php echo h(number_format($paymentOverview['total'],2)); ?></b></span><span><i class="paid"></i>Paid <b>Rs <?php echo h(number_format($paymentOverview['paid'],2)); ?></b></span><span><i class="balance"></i>Balance <b>Rs <?php echo h(number_format($paymentOverview['balance'],2)); ?></b></span></div>
    </div>
    <div class="hero-actions" data-dashboard-item="overview.actions" data-dashboard-label="Booking shortcuts">
      <a class="btn gold" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>"><span aria-hidden="true">+</span> New Booking</a>
      <a class="btn" href="<?php echo h(app_url('bookings.php', 'admin')); ?>">Bookings <span aria-hidden="true">&rarr;</span></a>
    </div>
  </section>

  <section class="card availability-widget" data-dashboard-item="overview.calendar" data-dashboard-label="Availability calendar" data-dashboard-group="calendar">
    <div class="calendar-title" data-dashboard-item="calendar.title" data-dashboard-label="Calendar month and navigation">
      <div><h2>Availability</h2><span class="calendar-month-label"><?php echo h($monthDate->format('F Y')); ?></span></div>
      <div class="calendar-arrows">
        <a class="dashboard-calendar-nav" href="<?php echo h(app_url('dashboard.php', 'admin')); ?>?fy=<?php echo (int) $fyStart; ?>&month=<?php echo h($calendarPrev->format('Y-m')); ?>" aria-label="Previous month">&lsaquo;</a>
        <a class="dashboard-calendar-nav" href="<?php echo h(app_url('dashboard.php', 'admin')); ?>?fy=<?php echo (int) $fyStart; ?>&month=<?php echo h($calendarNext->format('Y-m')); ?>" aria-label="Next month">&rsaquo;</a>
      </div>
    </div>
    <div class="mini-month compact-calendar" data-dashboard-item="calendar.days" data-dashboard-label="Calendar dates">
      <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dayName): ?><span class="mini-week"><?php echo h($dayName); ?></span><?php endforeach; ?>
      <?php for ($i = 0; $i < $calendarOffset; $i++): ?><span class="mini-day empty"></span><?php endfor; ?>
      <?php for ($day = 1; $day <= $calendarDays; $day++): ?>
        <?php
          $dateObject = $calendarFirstDay->setDate((int) $calendarFirstDay->format('Y'), (int) $calendarFirstDay->format('m'), $day);
          $dateValue = $dateObject->format('Y-m-d');
          $dayBookings = $calendarBookings[$dateValue] ?? [];
          $isPast = $dateObject < $today;
          $isToday = $dateObject == $today;
          $todayClass = $isToday ? ' is-today' : '';
          $dayLabel = $dateObject->format('D, d M Y');
        ?>
        <?php if ($dayBookings): ?>
          <?php
            $booking = $dayBookings[0];
            $isComplete = $booking['booking_status'] === 'event_over';
            $isBooked = $booking['booking_status'] === 'event_happening' || booking_calendar_status($booking['booking_status'], $booking['payment_status']) === 'booked';
            $dayBookingLabel = $isComplete ? 'Completed' : ($isBooked ? 'Booked' : 'On hold');
            $calendarClass = $isPast || $isComplete ? 'past' : ($isBooked ? 'confirmed' : 'pending');
            $bookingDayLabel = $dayLabel . ' · ' . $dayBookingLabel . ' · ' . $booking['client_name'];
          ?>
          <a class="mini-day booked <?php echo $calendarClass . $todayClass; ?>" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $booking['id']; ?>" title="<?php echo h($bookingDayLabel); ?>" aria-label="<?php echo h($bookingDayLabel); ?>"<?php if ($isToday): ?> aria-current="date"<?php endif; ?>><strong><?php echo $day; ?></strong><small><?php echo $isComplete ? 'C' : ($isBooked ? 'B' : 'H'); ?></small></a>
        <?php elseif ($isPast): ?>
          <span class="mini-day unavailable past"><strong><?php echo $day; ?></strong></span>
        <?php else: ?>
          <a class="mini-day available<?php echo $todayClass; ?>" href="<?php echo h(app_url('../availability.php', 'admin')); ?>?month=<?php echo h($selectedMonth); ?>&date=<?php echo h($dateValue); ?>" target="_blank" title="<?php echo h($dayLabel . ' · Available'); ?>" aria-label="<?php echo h($dayLabel . ' · Available'); ?>"<?php if ($isToday): ?> aria-current="date"<?php endif; ?>><strong><?php echo $day; ?></strong><small>A</small></a>
        <?php endif; ?>
      <?php endfor; ?>
    </div>
    <div class="calendar-legend" data-dashboard-item="calendar.legend" data-dashboard-label="Calendar legend"><span><i class="available"></i>Available</span><span><i class="pending"></i>On hold</span><span><i class="confirmed"></i>Booked</span><span><i class="over"></i>Past / over</span></div>
  </section>
</section>

<section class="dashboard-brief" data-dashboard-item="section.brief" data-dashboard-label="Attention and next event" data-dashboard-group="brief">
  <a data-dashboard-item="brief.attention" data-dashboard-label="Needs attention" href="<?php echo h(app_url('bookings.php', 'admin')); ?>?filter=pending"><span>Needs attention</span><strong><?php echo h((string) $stats['pending']); ?> enquiries</strong></a>
  <?php if ($nextEvent): ?>
    <a data-dashboard-item="brief.next" data-dashboard-label="Next event" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $nextEvent['id']; ?>"><span>Next event</span><strong><?php echo h(date('d M', strtotime($nextEvent['event_date']))); ?> - <?php echo h($nextEvent['client_name']); ?></strong></a>
  <?php else: ?>
    <a data-dashboard-item="brief.next" data-dashboard-label="Next event" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>"><span>Next event</span><strong>Add upcoming booking</strong></a>
  <?php endif; ?>
  <a data-dashboard-item="brief.reviews" data-dashboard-label="Reviews queue" href="<?php echo h(app_url('bookings.php?filter=review_pending', 'admin')); ?>"><span>Reviews queue</span><strong><?php echo h((string) $stats['reviews']); ?> pending</strong></a>
</section>

<section class="prototype-header dashboard-toolbar" data-dashboard-item="section.filters" data-dashboard-label="Financial year filters" data-dashboard-group="filters">
  <div data-dashboard-item="filters.title" data-dashboard-label="Financial year heading">
    <h2>Reporting period</h2>
  </div>
  <form class="dashboard-filter" data-dashboard-item="filters.controls" data-dashboard-label="Financial year and month filters" method="GET" action="<?php echo h(app_url('dashboard.php', 'admin')); ?>">
    <label>Financial year
      <select name="fy">
        <?php for ($year = $defaultFyStart + 1; $year >= $defaultFyStart - 5; $year--): ?>
          <option value="<?php echo $year; ?>" <?php echo $fyStart === $year ? 'selected' : ''; ?>>FY <?php echo $year; ?>-<?php echo h(substr((string) ($year + 1), -2)); ?></option>
        <?php endfor; ?>
      </select>
    </label>
    <label>Calendar month<input type="month" name="month" value="<?php echo h($selectedMonth); ?>"></label>
    <button class="btn gold">Apply</button>
  </form>
</section>

<section class="dashboard-stats" data-dashboard-item="section.stats" data-dashboard-label="Key figures" data-dashboard-group="stats">
  <a data-dashboard-item="stats.lead_followups" data-dashboard-label="Lead follow-ups due" class="dash-stat warning" href="<?php echo h(app_url('leads.php?status=follow_up','admin')); ?>"><span>Lead follow-ups due</span><strong><?php echo h((string) ($leadFollowUpCount ?? 0)); ?></strong></a>
  <a data-dashboard-item="stats.interested" data-dashboard-label="Interested leads" class="dash-stat success" href="<?php echo h(app_url('leads.php?status=interested','admin')); ?>"><span>Interested leads</span><strong><?php echo h((string) ($interestedLeadCount ?? 0)); ?></strong></a>
  <a data-dashboard-item="stats.pending" data-dashboard-label="Pending bookings" class="dash-stat warning" href="<?php echo h(app_url('bookings.php', 'admin')); ?>?filter=pending"><span>Pending enquiries</span><strong><?php echo h((string) $stats['pending']); ?></strong></a>
  <a data-dashboard-item="stats.upcoming" data-dashboard-label="Upcoming events" class="dash-stat success" href="<?php echo h(app_url('bookings.php', 'admin')); ?>?filter=upcoming"><span>Upcoming events</span><strong><?php echo h((string) $stats['upcoming']); ?></strong></a>
  <a data-dashboard-item="stats.payments" data-dashboard-label="Net received" class="dash-stat money" href="<?php echo h(app_url('bookings.php', 'admin')); ?>"><span>Net received</span><strong><?= h($formatPaymentAmount($paymentOverviewCents['paid'])) ?></strong></a>
  <a data-dashboard-item="stats.reviews" data-dashboard-label="Reviews waiting" class="dash-stat danger" href="<?php echo h(app_url('bookings.php?filter=review_pending', 'admin')); ?>"><span>Reviews waiting</span><strong><?php echo h((string) $stats['reviews']); ?></strong></a>
  <a data-dashboard-item="stats.balance" data-dashboard-label="Outstanding balance" data-dashboard-optional hidden class="dash-stat money" href="<?php echo h(app_url('bookings.php', 'admin')); ?>"><span>Outstanding balance</span><strong>Rs <?php echo h(number_format($paymentOverview['balance'],2)); ?></strong></a>
</section>

<section class="dashboard-analysis" data-dashboard-item="section.analysis" data-dashboard-label="Booking and monthly analysis" data-dashboard-group="analysis">
  <section class="card payment-chart-card" data-dashboard-item="analysis.payments" data-dashboard-label="Payment amounts chart" aria-labelledby="paymentChartTitle">
    <div class="section-head payment-chart-heading">
      <div><h2 id="paymentChartTitle">Payment amounts</h2><p><?= h($fyLabel) ?> &middot; By event month</p></div>
      <?php if ($hasPaymentChartAmounts): ?><p>Select a month for exact amounts</p><?php endif; ?>
    </div>
    <?php if ($hasPaymentChartAmounts): ?>
      <div class="payment-chart-selection" aria-live="polite" aria-atomic="true">
        <h3 data-payment-chart-month><?= h($monthlyPayments[$chartMonth]['name']) ?></h3>
        <dl class="payment-chart-amounts">
          <?php foreach ($paymentSeries as $key => $label): ?>
            <div class="payment-series-<?= $key ?>">
              <dt><?= h($label) ?></dt>
              <dd data-payment-chart-value="<?= $key ?>"><?= h($formatPaymentAmount($monthlyPayments[$chartMonth]['amounts'][$key])) ?></dd>
            </div>
          <?php endforeach; ?>
        </dl>
      </div>
      <div class="payment-chart" role="group" aria-label="Payment amounts by month. Choose a month to see exact amounts.">
        <div class="payment-chart-axis" aria-hidden="true">
          <?php for ($tick = $chartMax; $tick >= $chartMin; $tick -= $paymentStep): ?>
            <span style="--tick:<?= sprintf('%.4F', ($chartMax - $tick) / $chartRange * 100) ?>%"><?= h($formatPaymentTick($tick)) ?></span>
          <?php endfor; ?>
        </div>
        <div class="payment-chart-scroll">
          <div class="payment-chart-plot">
            <div class="payment-chart-grid" aria-hidden="true">
              <?php for ($tick = $chartMax; $tick >= $chartMin; $tick -= $paymentStep): ?>
                <i class="<?= $tick === 0 ? 'is-zero' : '' ?>" style="--tick:<?= sprintf('%.4F', ($chartMax - $tick) / $chartRange * 100) ?>%"></i>
              <?php endfor; ?>
            </div>
            <?php foreach ($monthlyPayments as $key => $month): ?>
              <button type="button" class="payment-chart-button" data-payment-month="<?= h($key) ?>" data-month-name="<?= h($month['name']) ?>"
                      aria-label="<?= h($month['name']) ?>" aria-pressed="<?= $key === $chartMonth ? 'true' : 'false' ?>"
                      <?php foreach ($month['amounts'] as $series => $value): ?>data-<?= $series ?>="<?= h($formatPaymentAmount($value)) ?>" <?php endforeach; ?>>
                <span class="payment-chart-bars" aria-hidden="true">
                  <?php foreach ($month['amounts'] as $series => $value): ?>
                    <span><i class="payment-series-<?= $series ?>" style="--start:<?= sprintf('%.4F', (min(0, $value) - $chartMin) / $chartRange * 100) ?>%;--height:<?= sprintf('%.4F', abs($value) / $chartRange * 100) ?>%"></i></span>
                  <?php endforeach; ?>
                </span>
                <span class="payment-chart-label" aria-hidden="true"><?= h($month['label']) ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <p class="payment-chart-note">Net received is verified payments less refunds. Cancelled bookings are excluded.</p>
      <details class="payment-chart-details">
        <summary>View monthly amounts as a table</summary>
        <div class="table-wrap">
          <table>
            <thead><tr><th scope="col">Event month</th><?php foreach ($paymentSeries as $label): ?><th scope="col"><?= h($label) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
              <?php foreach ($monthlyPayments as $month): ?>
                <tr><th scope="row"><?= h($month['name']) ?></th>
                  <?php foreach ($month['amounts'] as $value): ?><td><?= h($formatPaymentAmount($value)) ?></td><?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
    <?php else: ?>
      <div class="chart-empty"><strong><?= $ready ? 'No booking amounts recorded for ' . h($fyLabel) : 'Payment amounts are temporarily unavailable.' ?></strong></div>
    <?php endif; ?>
  </section>
  <div class="card year-graph-card" data-dashboard-item="analysis.chart" data-dashboard-label="Booking activity chart">
    <div class="section-head graph-heading">
      <div><h2>Booking activity</h2><p><?php echo h($fyLabel); ?> · By event month</p></div>
      <div class="graph-legend"><span><i class="total" aria-hidden="true"></i>Enquiries</span><span><i class="confirmed" aria-hidden="true"></i>Booked</span></div>
    </div>
    <?php if ($fyBookingTotal > 0): ?>
      <div class="booking-graph" role="group" aria-label="Monthly enquiry and booking counts">
        <div class="chart-scale" aria-hidden="true"><?php for ($tick = 4; $tick >= 0; $tick--): ?><span><?php echo $tick * $yearGraphStep; ?></span><?php endfor; ?></div>
        <div class="year-chart">
          <?php foreach ($yearlyMonths as $yearMonth): ?>
            <?php
              $totalHeight = $yearMonth['total'] / $yearGraphMax * 100;
              $confirmedHeight = $yearMonth['confirmed'] / $yearGraphMax * 100;
              $caption = $yearMonth['label'] . ': ' . $yearMonth['total'] . ' enquiries, ' . $yearMonth['confirmed'] . ' booked';
            ?>
            <div class="chart-month" tabindex="0" role="img" aria-label="<?php echo h($caption); ?>">
              <div class="chart-bars" aria-hidden="true">
                <span class="bar total" style="height:<?php echo sprintf('%.4F', $totalHeight); ?>%"></span>
                <span class="bar confirmed" style="height:<?php echo sprintf('%.4F', $confirmedHeight); ?>%"></span>
              </div>
              <strong aria-hidden="true"><?php echo h($yearMonth['label']); ?></strong>
              <span class="chart-tooltip" aria-hidden="true"><?php echo h($caption); ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php else: ?>
      <div class="chart-empty"><strong>No booking activity for <?php echo h($fyLabel); ?></strong></div>
    <?php endif; ?>
  </div>

  <div class="card summary-card" data-dashboard-item="analysis.month" data-dashboard-label="Monthly and financial year summary">
    <div class="section-head"><div><h2>Booking status</h2><p><?php echo h($fyLabel); ?></p></div></div>
    <div class="booking-status-chart">
      <div class="booking-status-ring" role="img" aria-label="<?php echo h(number_format($statusTotal)); ?> total enquiries"<?php if ($statusSegments): ?> style="--status-segments:<?php echo h(implode(', ', $statusSegments)); ?>"<?php endif; ?>>
        <div><strong><?php echo h(number_format($statusTotal)); ?></strong><span>Total</span></div>
      </div>
      <div class="status-breakdown" data-dashboard-group="fy_status">
        <?php foreach ($statusLabels as $key => $label): ?>
          <div data-dashboard-item="fy_status.<?php echo h($key); ?>" data-dashboard-label="<?php echo h($label); ?>">
            <span><i aria-hidden="true" style="--legend-color:var(--status-<?php echo h($key); ?>)"></i><?php echo h($label); ?></span>
            <strong><?php echo h(number_format($statusMetrics[$key] ?? 0)); ?></strong>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <h3 class="status-title" id="dashboardMonthSummary"><?php echo h($monthDate->format('F Y')); ?> summary</h3>
    <div class="metric-list compact" data-dashboard-group="month">
      <?php foreach ($monthMetrics as $key => [$label, $value]): ?>
        <div data-dashboard-item="month.<?php echo h($key); ?>" data-dashboard-label="<?php echo h($label); ?>"><span><?php echo h($label); ?></span><strong><?php echo h($value); ?></strong></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<section class="dashboard-actions" data-dashboard-item="section.actions" data-dashboard-label="Quick actions" data-dashboard-group="actions">
  <a data-dashboard-item="actions.create" data-dashboard-label="Create booking" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg></span><strong>Create booking</strong><small>Add customer, event, quote, and package details.</small></a>
  <a data-dashboard-item="actions.upcoming" data-dashboard-label="Check upcoming" href="<?php echo h(app_url('bookings.php', 'admin')); ?>?filter=upcoming"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></span><strong>Check upcoming</strong><small>Review active events and balances before the day.</small></a>
  <a data-dashboard-item="actions.calendar" data-dashboard-label="Public calendar" href="<?php echo h(app_url('../availability.php', 'admin')); ?>" target="_blank"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 11h18m-12 4h2"/></svg></span><strong>Public calendar</strong><small>Open the customer-facing availability view.</small></a>
  <a data-dashboard-item="actions.gallery" data-dashboard-label="Update gallery" href="<?php echo h(app_url('gallery.php', 'admin')); ?>"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1"/><path d="m3 17 5-5 4 4 3-3 6 6"/></svg></span><strong>Update gallery</strong><small>Keep venue photos and categories fresh.</small></a>
  <a data-dashboard-item="actions.packages" data-dashboard-label="Manage packages" data-dashboard-optional hidden href="<?php echo h(app_url('packages.php', 'admin')); ?>"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3 9 5-9 5-9-5 9-5Zm9 5v8l-9 5-9-5V8m9 5v8"/></svg></span><strong>Manage packages</strong><small>Open package pricing and inclusions.</small></a>
  <a data-dashboard-item="actions.enquiry" data-dashboard-label="Public enquiry form" data-dashboard-optional hidden href="<?php echo h(app_url('../availability.php', 'admin') . '#enquiry'); ?>"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 5h14v11H9l-4 4V5Zm4 4h6m-6 3h4"/></svg></span><strong>Public enquiry form</strong><small>Open the booking enquiry form customers use.</small></a>
</section>
<section class="card dashboard-leads" data-dashboard-item="section.bookings" data-dashboard-label="Bookings and payments" data-dashboard-group="bookings">
  <div class="section-head" data-dashboard-item="bookings.heading" data-dashboard-label="Bookings section heading">
    <div><h2>Bookings and Payments</h2><p>Upcoming bookings and outstanding payments requiring attention.</p></div>
    <a class="btn" href="<?php echo h(app_url('bookings.php', 'admin')); ?>">View all bookings</a>
  </div>
  <div class="dashboard-bookings-table" data-dashboard-item="bookings.table" data-dashboard-label="Bookings and payments table">
    <div class="table-wrap" role="region" aria-label="Bookings and payment records" tabindex="0">
      <table class="leads-table" data-admin-hide-single-page-pagination>
        <thead><tr><th>Client</th><th>Event</th><th>Guests</th><th>Booking</th><th>Payment</th><th>Received</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($dashboardLeads as $lead): ?>
            <tr>
              <td><strong><?php echo h($lead['client_name']); ?></strong><br><span class="muted-text"><?php echo h($lead['booking_reference'] ?? ('#' . (int) $lead['id'])); ?></span><br><a href="tel:<?php echo h($lead['phone']); ?>"><?php echo h($lead['phone']); ?></a></td>
              <td><strong><?php echo h($lead['event_type'] ?: 'Event'); ?></strong><br><time class="muted-text" datetime="<?= h($lead['event_date']) ?>"><?= h(date('d M Y', strtotime($lead['event_date']))) ?></time></td>
              <td><?php echo $lead['guests'] ? h((string) $lead['guests']) : '-'; ?></td>
              <td><span class="badge <?php echo h($lead['booking_status']); ?>"><?php echo h(status_label($lead['booking_status'])); ?></span></td>
              <td><span class="badge <?php echo h($lead['payment_status']); ?>"><?php echo h(payment_statuses()[$lead['payment_status']] ?? status_label($lead['payment_status'])); ?></span></td>
              <td><time datetime="<?= h(date('Y-m-d', strtotime($lead['created_at']))) ?>"><?= h(date('d M Y', strtotime($lead['created_at']))) ?></time><br><span class="muted-text"><?php echo h(ucfirst($lead['created_by'])); ?></span></td>
              <td><a class="btn gold" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int) $lead['id']; ?>">Open</a></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$dashboardLeads): ?><tr><td colspan="7">No active leads found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
 </div>
<?php if ($canViewBalanceReminders): ?>
<section class="card dashboard-leads" aria-labelledby="balanceRemindersTitle">
  <div class="section-head"><div><h2 id="balanceRemindersTitle">Booking balances due</h2></div></div>
  <div class="table-wrap" role="region" aria-label="Booking balances due" tabindex="0">
    <table class="leads-table">
      <thead><tr><th>Customer</th><th>Event date</th><th>Due date</th><th>Balance</th><th>Payment link</th></tr></thead>
      <tbody>
        <?php foreach ($balanceReminders as $reminder): ?>
          <tr>
            <td><a href="<?= h(app_url('booking-form.php?id=' . (int) $reminder['id'] . '#payments', 'admin')) ?>"><?= h($reminder['client_name']) ?></a></td>
            <td><?= h(date('j M Y', strtotime($reminder['event_date']))) ?></td>
            <td><?= h($reminder['due_date']->format('j M Y')) ?></td>
            <td><strong><?= h($formatPaymentAmount($reminder['balance'])) ?></strong></td>
            <td>
              <?php if ($canSharePaymentLinks): ?>
                <?php $paymentLinkBooking = $reminder; $paymentLinkBalance = $reminder['balance']; $paymentLinkDueDate = $reminder['due_date']; $paymentLinkFirstDue = $reminder['first_payment_due']; ?>
                <?php include __DIR__ . '/../includes/admin_payment_link.php'; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$balanceReminders): ?><tr><td colspan="5">No booking balances are due.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
<script>
  const paymentChart = document.querySelector('.payment-chart-card');
  const paymentMonths = [...paymentChart.querySelectorAll('[data-payment-month]')];
  const paymentValues = [...paymentChart.querySelectorAll('[data-payment-chart-value]')];
  const paymentHeading = paymentChart.querySelector('[data-payment-chart-month]');
  const paymentScroller = paymentChart.querySelector('.payment-chart-scroll');
  const selectPaymentMonth = (button, focus = false) => {
    if (!button) return;
    for (const month of paymentMonths) {
      month.setAttribute('aria-pressed', String(month === button));
      month.tabIndex = month === button ? 0 : -1;
    }
    paymentHeading.textContent = button.dataset.monthName;
    for (const value of paymentValues) {
      value.textContent = button.dataset[value.dataset.paymentChartValue];
    }
    if (focus) button.focus({ preventScroll: true });
    const monthBounds = button.getBoundingClientRect();
    const scrollBounds = paymentScroller.getBoundingClientRect();
    if (monthBounds.left < scrollBounds.left || monthBounds.right > scrollBounds.right) {
      paymentScroller.scrollLeft += monthBounds.left - scrollBounds.left - (scrollBounds.width - monthBounds.width) / 2;
    }
  };
  for (const [index, button] of paymentMonths.entries()) {
    button.addEventListener('click', () => selectPaymentMonth(button));
    button.addEventListener('keydown', (event) => {
      const target = {
        ArrowLeft: paymentMonths[Math.max(0, index - 1)],
        ArrowRight: paymentMonths[Math.min(paymentMonths.length - 1, index + 1)],
        Home: paymentMonths[0],
        End: paymentMonths.at(-1),
      }[event.key];
      if (!target) return;
      event.preventDefault();
      selectPaymentMonth(target, true);
    });
  }
  selectPaymentMonth(paymentMonths.find(button => button.getAttribute('aria-pressed') === 'true'));

  let calendarRequest;
  const loadDashboardCalendar = async (link) => {
    calendarRequest?.abort();
    const request = new AbortController();
    calendarRequest = request;
    try {
      const response = await fetch(link.href, { signal: request.signal });
      if (!response.ok) throw new Error('Calendar unavailable');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (request.signal.aborted) return;
      const updates = [
        '[data-dashboard-item="calendar.title"]', '[data-dashboard-item="calendar.days"]',
        '#dashboardMonthSummary', '[data-dashboard-item^="month."]',
        '.dashboard-filter input[name="month"]'
      ].flatMap(selector => Array.from(document.querySelectorAll(selector), current => {
        const key = current.dataset.dashboardItem;
        const next = page.querySelector(key ? '[data-dashboard-item="' + key + '"]' : selector);
        return [current, next];
      }));
      if (updates.some(([current, next]) => !current || !next)) throw new Error('Calendar markup missing');
      for (const [current, next] of updates) {
        if (current instanceof HTMLInputElement) {
          current.value = next.value;
        } else if (current.contains(link) && document.activeElement === link) {
          const label = link.getAttribute('aria-label');
          current.replaceChildren(...next.childNodes);
          Array.from(current.querySelectorAll('.dashboard-calendar-nav')).find(button => button.getAttribute('aria-label') === label)?.focus();
        } else {
          current.replaceChildren(...next.childNodes);
        }
      }
      history.replaceState(null, '', link.href);
      const month = new URL(link.href).searchParams.get('month');
      selectPaymentMonth(paymentMonths.find(button => button.dataset.paymentMonth === month));
    } catch (error) {
      if (!request.signal.aborted) window.location.href = link.href;
    }
  };
  document.addEventListener('click', (event) => {
    const link = event.target.closest('.dashboard-calendar-nav');
    if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
      event.preventDefault();
      loadDashboardCalendar(link);
    }
  });
</script>
<script src="<?php echo h(app_url('../assets/admin-dashboard-items.js', 'admin')); ?>" defer></script>
<?php admin_page_end(); ?>
