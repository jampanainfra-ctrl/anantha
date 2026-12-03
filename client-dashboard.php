<?php
require_once __DIR__ . '/includes/client_auth.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$paymentId = max(0, filter_var($_GET['payment'] ?? '', FILTER_VALIDATE_INT) ?: 0);
$paymentQuery = $paymentId > 0 ? '?payment=' . $paymentId : '';
$phone = client_require_login('client-login.php' . $paymentQuery);
if (!db_ready()) {
    http_response_code(503);
    exit('Client dashboard is temporarily unavailable. Please try again later.');
}

$securityView = ($_GET['security'] ?? '') === '1';
$securityError = '';
$passwordChanged = !empty($_SESSION['client_password_changed']);
unset($_SESSION['client_password_changed']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    $securityView = true;
    $provided = $_POST['csrf_token'] ?? null;
    if (!is_string($provided) || !hash_equals(client_csrf_token(), $provided)) {
        http_response_code(403);
        $securityError = 'Your session expired. Reload this page and try again.';
    } else {
        try {
            if (!client_auth_attempt_allowed('change', $phone, (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
                http_response_code(429);
                $securityError = 'Too many attempts. Please try again in 15 minutes.';
            } else {
                $passwordField = static fn(string $field): string => is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
                client_change_password($phone, $passwordField('current_password'), $passwordField('new_password'), $passwordField('confirm_password'));
                $_SESSION['client_password_changed'] = true;
                client_redirect(client_payment_path($paymentId), 303);
            }
        } catch (InvalidArgumentException $e) {
            http_response_code(400);
            $securityError = $e->getMessage();
        } catch (Throwable $e) {
            http_response_code(503);
            $securityError = 'Your password could not be changed right now. Please try again shortly.';
            error_log('Client password change could not be completed.');
        }
    }
}

if (!$securityView) {
    ensure_payment_verification_schema();
    ensure_referral_schema();
    ensure_package_schema();
    ensure_event_inspection_schema();
    ensure_customer_wallet_schema();
    $packages = active_packages();
    $bookingFormUrl = 'availability.php?portal=1';
    $bookingNotice = $_SESSION['client_booking_notice'] ?? null;
    unset($_SESSION['client_booking_notice']);
    $walletBalance = wallet_customer_balance($phone);
    $walletEntries = wallet_customer_entries($phone);
    $digits = booking_contact_digits_sql('b.phone');
    $phoneValues = client_booking_phone_values($phone);
    $stmt = db()->prepare("SELECT b.id, b.booking_reference, b.created_at, b.event_date, b.event_type,
        b.guests, b.booking_status, b.payment_status, b.proposal_amount, b.discount_type, b.discount_value,
        b.rate_card_snapshot, pkg.package_name, pkg.price AS package_price, r.code, r.status, r.usage_count,
        r.usage_limit, r.expires_on
        FROM event_bookings b
        LEFT JOIN event_packages pkg ON pkg.id = b.package_id
        LEFT JOIN referral_codes r ON r.booking_id = b.id AND r.active_booking_id = b.id
        WHERE {$digits} IN (?, ?, ?)
        ORDER BY b.event_date DESC, b.id DESC");
    $stmt->execute($phoneValues);
    $bookings = $stmt->fetchAll();

    $payments = $charges = [];
    if ($bookings) {
        $stmt = db()->prepare("SELECT p.booking_id, p.amount, p.entry_type, p.payment_mode, p.paid_on,
            p.verification_status, p.transaction_id, p.convenience_fee_paise
            FROM payments p JOIN event_bookings b ON b.id = p.booking_id
            WHERE {$digits} IN (?, ?, ?)
            ORDER BY p.paid_on DESC, p.id DESC");
        $stmt->execute($phoneValues);
        foreach ($stmt->fetchAll() as $payment) {
            $payments[$payment['booking_id']][] = $payment;
        }

        $stmt = db()->prepare("SELECT p.booking_id, p.penalty_title, p.amount, p.consumed_unit_price, p.consumed_quantity
            FROM event_penalties p JOIN event_bookings b ON b.id = p.booking_id
            WHERE {$digits} IN (?, ?, ?) ORDER BY p.id");
        $stmt->execute($phoneValues);
        foreach ($stmt->fetchAll() as $charge) {
            $charges[$charge['booking_id']][] = $charge;
        }
    }

    $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $upcoming = [];
    $outstanding = 0;
    $pendingQuotes = 0;
    $razorpayConfigured = razorpay_configured();
    foreach ($bookings as &$booking) {
        $id = $booking['id'];
        $booking['pricing'] = booking_price_summary($booking);
        $booking['verified_receipts_cents'] = $booking['verified_refunds_cents'] = 0;
        foreach ($payments[$id] ?? [] as $payment) {
            if ($payment['verification_status'] !== 'verified') continue;
            $bucket = $payment['entry_type'] === 'refund' ? 'verified_refunds_cents' : 'verified_receipts_cents';
            $booking[$bucket] += pricing_money_cents($payment['amount']);
        }
        $booking['paid_cents'] = $booking['verified_receipts_cents'] - $booking['verified_refunds_cents'];
        $penaltyCents = 0;
        foreach ($charges[$id] ?? [] as $charge) {
            $penaltyCents += pricing_money_cents($charge['amount']);
        }
        $booking['penalty_cents'] = $penaltyCents;
        $booking['has_price'] = $booking['pricing']['has_total'] || $booking['pricing']['charges_cents'] > 0;
        $booking['quote_pending'] = !$booking['has_price'] && $penaltyCents === 0;
        $booking['due_cents'] = booking_balance_cents($booking['pricing']['net_cents'], $penaltyCents, $booking['paid_cents']);
        $booking['payment_schedule'] = booking_payment_schedule($booking, $booking['pricing'], $booking['due_cents'], $booking['paid_cents']);
        $booking['payable'] = booking_has_payable_balance($booking, $penaltyCents, $booking['due_cents']);
        $booking['can_pay'] = $razorpayConfigured && $booking['payable'];
        if ($booking['booking_status'] !== 'cancelled') {
            $outstanding += $booking['due_cents'];
            if ($booking['quote_pending']) $pendingQuotes++;
        }
        if ($booking['event_date'] >= $today && $booking['booking_status'] !== 'cancelled') {
            $upcoming[] = $booking;
        }
    }
    unset($booking);
    // Upcoming events start with the soonest date. History stays newest first.
    $upcoming = array_reverse($upcoming);
    $paymentStatuses = payment_statuses();
    $paymentModes = payment_modes();
    $verificationStatuses = ['verified' => 'Verified', 'pending' => 'Awaiting verification', 'rejected' => 'Verification declined'];
    $money = static fn(int $cents): string => ($cents < 0 ? '-' : '') . '&#8377;' . number_format(abs($cents) / 100, 2);
}
$csrf = client_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= $securityView ? 'Change Password' : 'My Bookings' ?> | Anantha Event Lawns</title>
    <?php include __DIR__ . '/includes/brand_icons.php'; ?>
    <link rel="stylesheet" href="<?= h(app_url('assets/client-dashboard.css')) ?>">
    <?php if ($securityView): ?>
        <?php require __DIR__ . '/includes/password_visibility_assets.php'; ?>
    <?php else: ?>
        <script src="<?= h(app_url('assets/client-dashboard.js')) ?>" defer></script>
    <?php endif; ?>
</head>
<body>
<a class="client-skip-link" href="#client-main">Skip to main content</a>
<header class="client-header">
    <div class="client-shell client-header-inner">
        <a class="client-brand" href="<?= h(app_url('')) ?>">
            <span class="client-brand-mark"><img src="<?= h(app_url('assets/anantha-lotus.png')) ?>" alt="" width="32" height="32"></span>
            <span>Anantha Event Lawns</span>
        </a>
        <nav class="client-nav" aria-label="Client portal">
            <?php if ($securityView): ?>
            <a href="<?= h(app_url('client-dashboard.php')) ?>">My bookings</a>
            <?php else: ?>
            <a href="#upcoming-events">Upcoming</a>
            <a href="#book-event">Packages</a>
            <a href="#booking-history">History</a>
            <a href="<?= h(app_url('client-dashboard.php') . '?security=1#security') ?>">Change password</a>
            <?php endif; ?>
        </nav>
        <form method="post" action="<?= h(app_url('client-logout.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <button class="client-signout" type="submit">Sign out <span aria-hidden="true">&rarr;</span></button>
        </form>
    </div>
</header>
<main class="client-shell client-main" id="client-main" tabindex="-1">
    <?php if ($securityView): ?>
        <section class="client-panel client-security" id="security" aria-labelledby="client-security-title">
            <h1 id="client-security-title">Change password</h1>
            <p>Changing your password signs out your other devices.</p>
            <?php if ($securityError !== ''): ?><p class="client-security-error" role="alert"><?= h($securityError) ?></p><?php endif; ?>
            <form method="post" action="<?= h(app_url('client-dashboard.php?security=1' . ($paymentId > 0 ? '&payment=' . $paymentId : '') . '#security')) ?>">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="change_password">
                <?php foreach (['current' => 'Current password', 'new' => 'New password', 'confirm' => 'Confirm new password'] as $field => $label):
                    $inputId = 'client-' . $field . '-password';
                    $isCurrent = $field === 'current';
                ?>
                <label for="<?= h($inputId) ?>"><?= h($label) ?></label>
                <input id="<?= h($inputId) ?>" name="<?= h($field) ?>_password" type="password"
                    autocomplete="<?= $isCurrent ? 'current-password' : 'new-password' ?>" maxlength="72"
                    <?php if (!$isCurrent): ?>minlength="12"<?php endif; ?>
                    <?php if ($field === 'new'): ?>aria-describedby="client-password-hint"<?php endif; ?> required>
                <?php if ($field === 'new'): ?><p class="client-security-hint" id="client-password-hint">Use at least 12 characters.</p><?php endif; ?>
                <?php endforeach; ?>
                <button class="client-signout client-security-submit" type="submit">Save password</button>
            </form>
        </section>
    <?php else: ?>
    <?php if ($passwordChanged): ?><p class="client-panel client-security-notice" role="status">Your password was updated.</p><?php endif; ?>
    <div class="client-hero">
        <div>
            <span class="client-portal">Client portal</span>
            <h1>My bookings</h1>
            <p>Signed in with mobile ending <strong><?= h(substr($phone, -4)) ?></strong></p>
        </div>
        <a class="client-next-booking" href="#book-event">Book your next event <span aria-hidden="true">&rarr;</span></a>
    </div>

    <dl class="client-summary" aria-label="Booking summary">
        <div><dt>Total bookings</dt><dd><?= count($bookings) ?></dd></div>
        <div><dt>Upcoming events</dt><dd><?= count($upcoming) ?></dd></div>
        <div class="client-summary-balance">
            <dt>Outstanding balance</dt>
            <dd><?= $money($outstanding) ?></dd>
            <?php if ($pendingQuotes): ?>
                <dd class="client-summary-note"><?= $pendingQuotes ?> <?= $pendingQuotes === 1 ? 'quote pending' : 'quotes pending' ?></dd>
            <?php endif; ?>
        </div>
    </dl>

    <div class="client-columns">
        <section class="client-panel" id="upcoming-events" aria-labelledby="upcoming-heading">
            <h2 id="upcoming-heading">Upcoming events</h2>
            <?php if (!$upcoming): ?>
                <p class="client-empty">You have no upcoming events.</p>
            <?php else: ?>
                <ul class="client-events" role="list">
                    <?php foreach ($upcoming as $index => $booking): ?>
                        <?php $eventDate = strtotime($booking['event_date']); ?>
                        <li class="client-event<?= $index === 0 ? ' client-event-next' : '' ?>">
                            <time class="client-date" datetime="<?= h($booking['event_date']) ?>" aria-label="<?= h(date('j F Y', $eventDate)) ?>">
                                <span><?= h(date('d', $eventDate)) ?></span>
                                <span><?= h(date('M Y', $eventDate)) ?></span>
                            </time>
                            <div class="client-event-name">
                                <h3><?= h($booking['event_type'] ?: 'Event') ?></h3>
                                <p><?= h($booking['booking_reference'] ?: ('#' . $booking['id'])) ?><?php if ($booking['guests']): ?> <span aria-hidden="true">&middot;</span> <?= (int) $booking['guests'] ?> guests<?php endif; ?></p>
                            </div>
                            <div class="client-event-status">
                                <span class="client-status" data-status="<?= h($booking['booking_status']) ?>"><?= h(status_label($booking['booking_status'])) ?></span>
                            </div>
                            <div class="client-event-links">
                                <a class="client-booking-link client-event-link" href="#booking-<?= (int) $booking['id'] ?>" aria-label="View booking details for <?= h($booking['event_type'] ?: 'event') ?> on <?= h(date('j F Y', $eventDate)) ?>">View details <span aria-hidden="true">&rarr;</span></a>
                                <a class="client-booking-link client-event-link" href="#payment-<?= (int) $booking['id'] ?>" aria-label="Payment details for <?= h($booking['event_type'] ?: 'event') ?> on <?= h(date('j F Y', $eventDate)) ?>">Payments</a>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="client-panel client-wallet" aria-labelledby="wallet-heading">
            <h2 id="wallet-heading">My wallet</h2>
            <dl class="client-wallet-summary">
                <div><dt>Available balance</dt><dd>&#8377;<?= h(number_format($walletBalance, 2)) ?></dd></div>
                <div><dt>Rewards</dt><dd><?= count($walletEntries) ?></dd></div>
            </dl>
            <?php if ($walletEntries): ?>
                <ul class="client-rewards" role="list" aria-label="Wallet activity">
                    <?php foreach ($walletEntries as $entry): ?>
                        <?php $createdAt = strtotime($entry['created_at']); ?>
                        <li class="client-reward">
                            <div>
                                <h3><?= h(ucfirst($entry['reward_type'])) ?> reward</h3>
                                <time datetime="<?= h(date('Y-m-d', $createdAt)) ?>"><?= h(date('d M Y', $createdAt)) ?></time>
                                <?php if (!empty($entry['note'])): ?>
                                    <p><?= h($entry['note']) ?></p>
                                <?php endif; ?>
                            </div>
                            <strong>+&#8377;<?= h(number_format((float) $entry['amount'], 2)) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="client-wallet-note">Eligible referral rewards appear here after the referred event is completed and paid in full with verified payments. Review and gift rewards also appear here.</p>
            <?php endif; ?>
        </section>
    </div>

    <section class="client-section" id="book-event" aria-labelledby="book-event-heading">
        <div class="client-section-header">
            <h2 id="book-event-heading">Book your next event</h2>
            <?php if ($packages): ?>
                <a class="client-booking-link" href="<?= h(app_url($bookingFormUrl . '#enquiry')) ?>">Start with your event date <span aria-hidden="true">&rarr;</span></a>
            <?php endif; ?>
        </div>
        <?php if ($packages): ?>
            <ul class="client-packages" role="list">
                <?php foreach ($packages as $package): ?>
                    <li>
                        <p class="client-package-range"><?= h($package['guest_range']) ?></p>
                        <h3><?= h($package['package_name']) ?></h3>
                        <?php if ($package['price'] !== null): ?>
                            <p class="client-package-price">Venue price <strong><?= $money(pricing_money_cents($package['price'])) ?></strong></p>
                        <?php else: ?>
                            <p class="client-package-price">Quote on request</p>
                        <?php endif; ?>
                        <a class="client-package-link" href="<?= h(app_url($bookingFormUrl . '&package=' . (int) $package['id'] . '#enquiry')) ?>" aria-label="Choose <?= h($package['package_name']) ?>">Choose package <span aria-hidden="true">&rarr;</span></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="client-empty">There are no packages available to book online right now.</p>
        <?php endif; ?>
    </section>

    <section class="client-section" id="booking-history" aria-labelledby="history-heading">
        <div class="client-section-header"><h2 id="history-heading">Booking history</h2></div>
        <?php if (!$bookings): ?>
            <p class="client-empty">No bookings were found for this mobile number.</p>
        <?php else: ?>
            <ul class="client-history-list" role="list">
                <?php foreach ($bookings as $booking): ?>
                    <?php
                    $id = $booking['id'];
                    $pricing = $booking['pricing'];
                    $hasPrice = $booking['has_price'];
                    $isCancelled = $booking['booking_status'] === 'cancelled';
                    $hasNotice = $bookingNotice && (int) $bookingNotice['id'] === (int) $id;
                    $referralState = null;
                    if ($booking['code']) {
                        $referralState = $booking['booking_status'] === 'cancelled'
                            ? 'unavailable'
                            : referral_code_state($booking);
                    }
                    ?>
                    <li class="client-history-card" id="booking-<?= (int) $id ?>">
                        <?php if ($hasNotice): ?>
                            <p class="client-notice" role="status">Booking request <?= h($bookingNotice['reference']) ?> received.</p>
                        <?php endif; ?>
                        <details class="client-booking-details"<?= $hasNotice || count($bookings) === 1 ? ' open' : '' ?>>
                            <summary class="client-history-header">
                                <span class="client-history-title">
                                    <strong><?= h($booking['event_type'] ?: 'Event') ?></strong>
                                    <span><?= h(date('d M Y', strtotime($booking['event_date']))) ?> <span aria-hidden="true">&middot;</span> <?= h($booking['booking_reference'] ?: ('#' . $id)) ?></span>
                                </span>
                                <span class="client-status" data-status="<?= h($booking['booking_status']) ?>"><?= h(status_label($booking['booking_status'])) ?></span>
                                <span class="client-history-balance">
                                    <?php if (!$isCancelled): ?>
                                        <?php if ($booking['quote_pending']): ?>
                                            <span>Awaiting quote</span>
                                        <?php else: ?>
                                            <span>Amount due</span>
                                            <strong><?= $money($booking['due_cents']) ?></strong>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </span>
                                <span class="client-chevron" aria-hidden="true"></span>
                            </summary>
                            <div class="client-history-body">
                                <div class="client-history-information">
                                    <div class="client-event-details">
                                        <h4>Event details</h4>
                                        <dl class="client-booking-fields">
                                            <div><dt>Event date</dt><dd><time datetime="<?= h($booking['event_date']) ?>"><?= h(date('d M Y', strtotime($booking['event_date']))) ?></time></dd></div>
                                            <div><dt>Guests</dt><dd><?= h((string) ($booking['guests'] ?: 'To be confirmed')) ?></dd></div>
                                            <div><dt>Package</dt><dd><?= h($booking['package_name'] ?: 'To be confirmed') ?></dd></div>
                                            <div><dt>Booking created</dt><dd><?= h(date('d M Y', strtotime($booking['created_at']))) ?></dd></div>
                                        </dl>
                                    </div>
                                    <div class="client-referral">
                                        <h4>My referral code</h4>
                                        <?php if ($referralState !== null): ?>
                                            <div class="client-referral-code">
                                                <code><?= h($booking['code']) ?></code>
                                                <span class="client-status" data-status="<?= h($referralState) ?>"><?= h(ucfirst($referralState)) ?></span>
                                                <?php if ($referralState === 'active'): ?>
                                                    <button class="client-copy" type="button" data-copy-referral hidden>Copy code</button>
                                                    <a class="client-copy client-referral-share" href="<?= h(referral_whatsapp_share_link($booking['code'])) ?>" target="_blank" rel="noopener">Share on WhatsApp</a>
                                                    <span class="client-copy-status" data-copy-status role="status"></span>
                                                <?php endif; ?>
                                            </div>
                                            <dl class="client-booking-fields">
                                                <div><dt>Uses remaining</dt><dd><?= $referralState === 'active' ? max(0, (int) $booking['usage_limit'] - (int) $booking['usage_count']) : 0 ?></dd></div>
                                                <div><dt>Expiry date</dt><dd><?= $booking['expires_on'] ? h(date('d M Y', strtotime($booking['expires_on']))) : 'No expiry' ?></dd></div>
                                            </dl>
                                        <?php else: ?>
                                            <p class="client-payment">A referral code has yet to be issued for this booking.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php include __DIR__ . '/includes/client_booking_payments.php'; ?>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <footer class="client-footer">
        <span>Anantha Event Lawns</span>
        <a class="client-support" href="<?= h('https://wa.me/' . WHATSAPP_NUMBER) ?>">Booking support on WhatsApp <span aria-hidden="true">&nearr;</span></a>
    </footer>
</main>
<?php if (!$securityView && in_array(true, array_column($bookings, 'can_pay'), true)): ?>
    <div hidden id="razorpay-checkout-config" data-checkout="client" data-csrf="<?= h($csrf) ?>"
         data-create-url="<?= h(app_url('api/create-order.php')) ?>"
         data-verify-url="<?= h(app_url('api/verify-payment.php')) ?>"></div>
    <script src="https://checkout.razorpay.com/v1/checkout.js" defer></script>
    <script src="<?= h(app_url('assets/razorpay-checkout.js')) ?>" defer></script>
<?php endif; ?>
</body>
</html>
