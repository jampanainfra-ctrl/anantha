<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_staff('bookings');
if (!db_ready()) { http_response_code(503); exit('Database unavailable.'); }
ensure_booking_enquiry_schema();
ensure_payment_verification_schema();
ensure_package_schema();
ensure_event_inspection_schema();
ensure_terms_schema();

db()->exec("CREATE TABLE IF NOT EXISTS booking_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    document_type ENUM('quotation','invoice') NOT NULL,
    document_number VARCHAR(40) NOT NULL,
    issued_at DATETIME NOT NULL,
    UNIQUE KEY uq_booking_document_type (booking_id, document_type),
    UNIQUE KEY uq_booking_document_number (document_number),
    CONSTRAINT fk_booking_documents_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function booking_document_number(int $bookingId, string $type): array
{
    $stmt = db()->prepare('SELECT document_number,issued_at FROM booking_documents WHERE booking_id=? AND document_type=?');
    $stmt->execute([$bookingId, $type]);
    $saved = $stmt->fetch();
    if ($saved) return $saved;

    $issuedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    $prefix = $type === 'quotation' ? 'ANQ' : 'ANINV';
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $number = $prefix . '/' . $issuedAt->format('Y') . '/' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        try {
            db()->prepare('INSERT INTO booking_documents(booking_id,document_type,document_number,issued_at) VALUES(?,?,?,?)')
                ->execute([$bookingId, $type, $number, $issuedAt->format('Y-m-d H:i:s')]);
            return ['document_number' => $number, 'issued_at' => $issuedAt->format('Y-m-d H:i:s')];
        } catch (PDOException $exception) {
            $stmt->execute([$bookingId, $type]);
            $saved = $stmt->fetch();
            if ($saved) return $saved;
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) throw $exception;
        }
    }
    throw new RuntimeException('A unique document number could not be generated. Please try again.');
}

function booking_document_words(int $amount): string
{
    if ($amount <= 0) return 'Rupees Zero only';
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $underThousand = static function (int $number) use ($ones, $tens): string {
        $words = [];
        if ($number >= 100) { $words[] = $ones[intdiv($number, 100)] . ' Hundred'; $number %= 100; }
        if ($number >= 20) { $words[] = $tens[intdiv($number, 10)]; $number %= 10; }
        if ($number > 0) $words[] = $ones[$number];
        return implode(' ', $words);
    };
    $parts = [];
    foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 1 => ''] as $unit => $label) {
        if ($amount >= $unit) {
            $count = intdiv($amount, $unit);
            $parts[] = $underThousand($count) . ($label !== '' ? ' ' . $label : '');
            $amount %= $unit;
        }
    }
    return 'Rupees ' . trim(implode(' ', $parts)) . ' only';
}

$bookingId = (int) ($_GET['id'] ?? 0);
$type = (string) ($_GET['type'] ?? 'invoice');
if (!in_array($type, ['quotation','invoice','receipt','reward'], true)) $type = 'invoice';
$emailRequested = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($emailRequested) {
    if ($type === 'reward') { http_response_code(405); exit; }
    require_staff('bookings', 'edit');
    require_referral_csrf();
}
$stmt = db()->prepare('SELECT b.*,p.package_name,p.price AS package_price FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();
if (!$booking) { http_response_code(404); exit('Booking not found.'); }

$pricing = booking_price_summary($booking);
$consumedItems = [];
$penaltyTotal = 0;
if ($type === 'invoice') {
    $chargeStmt = db()->prepare('SELECT penalty_title, amount, consumed_unit_price, consumed_quantity FROM event_penalties WHERE booking_id=? ORDER BY id');
    $chargeStmt->execute([$bookingId]);
    $penaltyCents = 0;
    $chargeCents = 0;
    foreach ($chargeStmt->fetchAll() as $charge) {
        $amount = pricing_money_cents($charge['amount']);
        $chargeCents += $amount;
        if ($charge['consumed_unit_price'] === null) {
            $penaltyCents += $amount;
        } else {
            $consumedItems[] = $charge;
        }
    }
    $penaltyTotal = $penaltyCents / 100;
} else {
    $chargeCents = booking_penalty_cents($bookingId);
}
$paymentsStmt = db()->prepare("SELECT * FROM payments WHERE booking_id=? AND verification_status='verified' ORDER BY paid_on ASC,id ASC");
$paymentsStmt->execute([$bookingId]);
$verifiedPayments = $paymentsStmt->fetchAll();
$paymentDelta = static fn(array $row): int => pricing_money_cents($row['amount']) * ($row['entry_type'] === 'refund' ? -1 : 1);
$paidCents = array_sum(array_map($paymentDelta, $verifiedPayments));
$paidTotal = $paidCents / 100;
$invoiceTotal = ($pricing['net_cents'] + $chargeCents) / 100;
$balance = booking_balance_cents($pricing['net_cents'], $chargeCents, $paidCents) / 100;
$eventDate = new DateTimeImmutable($booking['event_date'], new DateTimeZone('Asia/Kolkata'));
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
$logoUrl = app_url('assets/anantha-lotus.png');
$logoWordmarkUrl = app_url('assets/anantha-logo.png');
$bookingReference = $booking['booking_reference'] ?: ('#' . $bookingId);
$venueLabel = 'Main Lawn';
$eventDescription = trim(($booking['event_type'] ?: 'Event') . ', ' . $eventDate->format('d F Y'));
$issuedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
$documentNumber = '';
$quotationNumber = '';
$validUntil = null;
$schedule = booking_payment_schedule($booking, $pricing, (int) round($balance * 100), $paidCents);
$dueDate = $schedule['due_date'];
$payment = null;
$isRefund = false;
$workflow = null;

if (in_array($type, ['quotation','invoice'], true)) {
    $document = booking_document_number($bookingId, $type);
    $documentNumber = $document['document_number'];
    $issuedAt = new DateTimeImmutable($document['issued_at'], new DateTimeZone('Asia/Kolkata'));
    $quoteDocument = $type === 'quotation' ? $document : booking_document_number($bookingId, 'quotation');
    $quotationNumber = $quoteDocument['document_number'];
    if ($type === 'quotation') $validUntil = $issuedAt->modify('+30 days');
}
if ($type === 'receipt') {
    $paymentId = (int) ($_GET['payment_id'] ?? 0);
    foreach ($verifiedPayments as $row) if ((int) $row['id'] === $paymentId) { $payment = $row; break; }
    if (!$payment) { http_response_code(404); exit('Verified payment receipt not found.'); }
    $isRefund = $payment['entry_type'] === 'refund';
    $issuedAt = new DateTimeImmutable($payment['paid_on'], new DateTimeZone('Asia/Kolkata'));
    $documentNumber = booking_payment_receipt_number($paymentId, $payment['paid_on']);
    $quotationNumber = booking_document_number($bookingId, 'quotation')['document_number'];
    $document = booking_document_number($bookingId, 'invoice');
    $documentNumberInvoice = $document['document_number'];
    $paidBeforeCents = 0;
    foreach ($verifiedPayments as $row) {
        if ((int) $row['id'] === (int) $payment['id']) break;
        $paidBeforeCents += $paymentDelta($row);
    }
    $paidAfterCents = $paidBeforeCents + $paymentDelta($payment);
    $paidBefore = $paidBeforeCents / 100;
    $paidAfter = $paidAfterCents / 100;
    $balanceAfter = booking_balance_cents($pricing['net_cents'], $chargeCents, $paidAfterCents) / 100;
}
if ($type === 'reward') {
    ensure_booking_review_schema();
    ensure_referral_schema();
    $workflowStmt = db()->prepare('SELECT * FROM booking_review_workflows WHERE booking_id=?');
    $workflowStmt->execute([$bookingId]);
    $workflow = $workflowStmt->fetch();
    if (!$workflow || empty($workflow['reward_sent_at'])) { http_response_code(404); exit('Issued reward not found.'); }
    $codeStmt = db()->prepare("SELECT code FROM referral_codes WHERE active_booking_id=? AND status='active' ORDER BY id DESC LIMIT 1");
    $codeStmt->execute([$bookingId]);
    $memberCode = (string) ($codeStmt->fetchColumn() ?: '');
    $rewardCardCode = (string) ($workflow['reward_code'] ?: $memberCode);
    $documentNumber = $rewardCardCode ?: ('REWARD-' . $bookingReference);
}

$title = ['quotation'=>'Quotation','invoice'=>'Invoice','receipt'=>$isRefund ? 'Refund receipt' : 'Receipt','reward'=>'Referral Reward Card'][$type];
$canEmailCustomer = $type !== 'reward' && filter_var($booking['email'], FILTER_VALIDATE_EMAIL)
    && staff_for_screen('bookings', 'edit');
$shareUrl = '';
if ($type !== 'reward') {
    $shareTitle = $title . ' ' . $documentNumber;
    $shareRows = booking_notification_rows($booking);
    $emailIntro = 'Please review the details below. Reply to this email if you have any questions.';
    if ($type === 'receipt') {
        [$paymentTitle, $emailIntro, $shareRows] = payment_notification_details($booking, $payment);
        $shareTitle = $paymentTitle . ' ' . $documentNumber;
        if ($pricing['has_total'] && $booking['booking_status'] !== 'cancelled') {
            $shareRows['Balance after transaction'] = 'Rs '.number_format($balanceAfter, 2);
        }
    } elseif ($type === 'invoice' && $pricing['has_total']) {
        $shareRows['Invoice total'] = 'Rs '.number_format($invoiceTotal, 2);
        $shareRows['Amount due'] = 'Rs '.number_format($balance, 2);
        if ($balance > 0 && $booking['booking_status'] !== 'cancelled') {
            $shareRows['Balance due date'] = $dueDate->format('d M Y');
            $shareRows['Payment link'] = booking_payment_link($bookingId);
        }
    } elseif ($type === 'quotation' && $validUntil) {
        $shareRows['Quotation valid until'] = $validUntil->format('d M Y');
        if ($schedule['first_payment'] > 0) $shareRows['First payment'] = 'Rs '.number_format($schedule['first_payment'] / 100, 2);
    }
    $shareUrl = booking_whatsapp_url((string)$booking['whatsapp_number'], $shareTitle, $shareRows)
        ?: booking_whatsapp_url($booking['phone'], $shareTitle, $shareRows);
}
$address = implode(', ', array_filter([
    trim((string) ($booking['area_from'] ?? '')),
    trim((string) ($booking['city_district'] ?? '')),
    trim((string) ($booking['client_state'] ?? '')),
    trim((string) ($booking['pin_code'] ?? '')),
], static fn(string $part): bool => $part !== ''));
$rateItems = $pricing['rate_snapshot']['items'] ?? [];
$bankDetails = [
    'Account name' => 'ANANTHA EVENT LAWNS',
    'Bank' => 'HDFC Bank, Kommadi',
    'Account no.' => '5020 0210 4101 47',
    'Account type' => 'Current Account',
    'IFSC' => 'HDFC0005769',
    'UPI ID' => 'ypap.7750435764@hdfcbank',
    'Payment note' => 'Scan & Pay using the QR code below',
];
if ($emailRequested) {
    $returnUrl = app_url('booking-form.php', 'admin') . '?id=' . $bookingId . '#payments';
    if (!$canEmailCustomer) {
        set_flash('error', 'Add a valid customer email to this booking first.');
        redirect($returnUrl);
    }
    try {
        if ($pricing['has_total'] && ($type === 'quotation' || ($type === 'invoice' && $balance > 0))) {
            $shareRows += array_diff_key($bankDetails, ['Payment note'=>true]);
        }
        queue_mail('booking-document:' . bin2hex(random_bytes(16)), 'booking_document_' . $type, $booking['email'], 'customer', $shareTitle, $emailIntro, $shareRows, $bookingId);
        mail_schedule_dispatch();
        set_flash('ok', ucfirst($title) . ' email queued for ' . $booking['email'] . '.');
    } catch (Throwable $e) {
        error_log('Anantha mail: booking document could not be queued.');
        set_flash('error', 'Could not queue the document email.');
    }
    redirect($returnUrl);
}
$masterTerms = db()->query("SELECT title, term_text FROM site_terms WHERE is_active=1 ORDER BY display_order ASC, id ASC")->fetchAll();
$termText = implode(' ', array_map(static fn(array $term): string => trim((string) $term['title']) . ': ' . trim((string) $term['term_text']), $masterTerms));
if ($termText === '') $termText = 'A quotation is subject to final confirmation. The remaining balance is due by ' . $dueDate->format('d M Y') . '.';
$paymentQrUrl = app_url('../assets/payment-qr-hdfc.jpeg', 'admin');
if ($type === 'quotation') {
    ob_start(static function (string $html) use ($paymentQrUrl, $masterTerms, $pricing): string {
        $qr = '<div class="quotation-qr" style="margin-top:9px;padding-top:8px;border-top:1px solid #e4e0d4;text-align:center"><img style="display:block;width:24mm;height:24mm;margin:0 auto 5px;object-fit:contain" src="' . h($paymentQrUrl) . '" alt="Scan and pay QR code"><strong style="display:block;color:#20483d;font-size:9px">Scan &amp; Pay</strong><span style="color:#7b847c;font-size:6px">Use any UPI app to make your payment</span></div>';
        $html = str_replace('<div class="payment-box"><h2>Payment details</h2>', '<div class="payment-box"><h2>Payment details</h2>' . $qr, $html);
        $html = preg_replace('~<div class="signature">.*?</div>~s', '', $html);
        $html = preg_replace('~<footer class="footer"[^>]*>~', '<footer class="footer" style="position:absolute;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;text-align:center;gap:6px;border-top:0">', $html, 1);
        $html = str_replace('<div class="footer-address">', '<div class="footer-address" style="max-width:none;width:100%;text-align:center">', $html);
        $html = str_replace('position:absolute;left:50%;bottom:0;transform:translateX(-50%);min-width:58mm;', 'position:static;transform:none;min-width:0;', $html);
        $html = str_replace('</footer>', '<div style="width:100%;padding-top:6px;border-top:1px solid #879087;text-align:center;line-height:1.5">Signature not required<br><span>Generated electronically</span></div></footer>', $html);
        $html = preg_replace('~\s*<tr><td>Agreed discount.*?</tr>~s', '', $html, 1);
        $summaryLines = '<div class="total-line"><span>Subtotal</span><strong>₹ ' . h(number_format($pricing['gross'], 2)) . '</strong></div><div class="total-line"><span>Discount</span><strong>− ₹ ' . h(number_format($pricing['discount'], 2)) . '</strong></div><div class="total-grand"><span>Total amount</span><strong>₹ ' . h(number_format($pricing['net'], 2)) . '</strong></div><div class="total-line"><span>First payment</span><strong>₹ ' . h(number_format($schedule['first_payment'] / 100, 2)) . '</strong></div>';
        $html = preg_replace('~<div class="total-grand"><span>Total</span>.*?<div class="total-line"><span>Suggested advance</span>.*?</div>~s', $summaryLines, $html, 1);
        $points = '';
        foreach ($masterTerms as $term) {
            $points .= '<li><strong>' . h((string) $term['title']) . '</strong><span>' . h((string) $term['term_text']) . '</span></li>';
        }
        $terms = '<section class="terms" style="margin-top:14px;color:#72796f;font-size:8px;line-height:1.55"><h2 style="margin:0 0 6px;color:#b89a5d;font-size:8px;letter-spacing:.2em;text-transform:uppercase">Terms &amp; Conditions</h2><ol style="margin:0;padding-left:18px">' . $points . '</ol></section>';
        $html = preg_replace('~<p class="terms">.*?</p>~s', $terms, $html, 1);
        return $html;
    });
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo h($title . ' ' . $documentNumber . ' - ' . $bookingReference); ?></title><?php include __DIR__ . '/../includes/brand_icons.php'; ?>
<style>
@page{size:A4;margin:0}*{box-sizing:border-box}body{margin:0;background:#eceee8;color:#243a31;font:10px/1.55 Arial,Helvetica,sans-serif;-webkit-print-color-adjust:exact;print-color-adjust:exact}.toolbar{width:210mm;margin:12px auto;display:flex;justify-content:flex-end;gap:8px}.toolbar a,.toolbar button{border:1px solid #d6dfd5;border-radius:5px;background:#fff;color:#204638;padding:9px 13px;text-decoration:none;font-size:12px;font-weight:700;cursor:pointer}.toolbar button{background:#20483d;color:#fff}.sheet{--forest:#20483d;--gold:#b89a5d;--muted:#7a8176;position:relative;isolation:isolate;overflow:hidden;width:210mm;min-height:297mm;margin:0 auto 20px;padding:15mm 18mm 13mm;background:#fbfaf5;box-shadow:0 8px 30px #18362a24;border:1px solid #d7d8cf}.sheet:before{content:'';position:absolute;inset:0;z-index:0;background:url('<?php echo h($logoUrl); ?>') center 53%/112mm auto no-repeat;opacity:.065;pointer-events:none}.sheet>*{position:relative;z-index:1}.masthead{height:25mm;margin:-15mm -18mm 0;padding:5mm 15mm;display:flex;align-items:center;justify-content:space-between;background:var(--forest);color:#fff;border-bottom:1px solid var(--gold)}.brand-mark{height:19mm;width:44mm;object-fit:contain;object-position:left center}.masthead-kicker{text-align:right;color:#d3bc82;font-size:7px;letter-spacing:.28em;text-transform:uppercase}.masthead h1{margin:2px 0 0;font:28px/1 Georgia,'Times New Roman',serif;font-weight:400;letter-spacing:.04em;text-align:right}.doc-meta{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;padding:11px 0 10px;margin-bottom:14px;border-bottom:1px solid #e3d9bd}.doc-meta>div{min-width:0}.label{display:block;margin-bottom:3px;color:var(--gold);font-size:7px;font-weight:700;letter-spacing:.2em;text-transform:uppercase}.value{display:block;color:#29352e;font-size:9px;line-height:1.4;overflow-wrap:anywhere}.details-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin:12px 0 15px}.detail h2{margin:0 0 4px;color:var(--gold);font-size:7px;letter-spacing:.22em;text-transform:uppercase}.detail strong{display:block;font:16px/1.3 Georgia,'Times New Roman',serif;color:#294337}.detail p{margin:3px 0 0;color:#68736b;font-size:9px;line-height:1.5}.items{width:100%;border-collapse:collapse;margin:12px 0 15px;background:rgba(255,255,255,.5)}.items thead th{padding:6px 4px;border-bottom:1px solid #d9c99f;color:var(--gold);font-size:7px;letter-spacing:.16em;text-align:left;text-transform:uppercase}.items td{padding:6px 4px;border-bottom:1px solid #e8e5dc;font-size:9px}.items .qty,.items .amount{text-align:right;white-space:nowrap}.items .qty{width:56px}.items .amount{width:95px}.items .sub{display:block;color:#7b847c;font-size:8px}.lower-grid{display:grid;grid-template-columns:1.15fr .85fr;gap:15px;align-items:start;margin-top:14px}.payment-box{padding:10px 12px;border:1px solid #e3dbc8;background:rgba(255,255,255,.88)}.payment-box h2{margin:0 0 5px;color:var(--gold);font-size:7px;letter-spacing:.2em;text-transform:uppercase}.payment-line{display:grid;grid-template-columns:75px 1fr;gap:6px;padding:2px 0;font-size:8px}.payment-line span:first-child{color:#7c8177}.totals{padding-top:2px}.total-line{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px solid #e4e2d9;font-size:9px}.total-line strong{font-weight:600}.total-grand{margin-top:5px;padding:9px 11px;background:var(--forest);color:#fff;display:flex;align-items:center;justify-content:space-between;font:14px Georgia,serif}.total-grand span{font:7px Arial,sans-serif;letter-spacing:.22em;text-transform:uppercase}.terms{margin-top:14px;color:#72796f;font-size:8px;line-height:1.55}.footer{position:absolute;right:18mm;bottom:11mm;left:18mm;display:flex;align-items:flex-end;justify-content:space-between;gap:20px;padding-top:8px;border-top:1px solid #e4e0d4;color:#788076;font-size:7px}.footer-address{max-width:125mm}.signature{min-width:48mm;padding-top:8px;border-top:1px solid #879087;text-align:center;letter-spacing:.18em;font-size:6px;color:#616d64}.received-banner{margin:13mm 0 10mm;padding:12mm 8mm;text-align:center;border:1px solid #e4dcc9;background:rgba(255,255,255,.82)}.received-banner .amount{display:block;margin:7mm 0 2mm;color:var(--forest);font:34px Georgia,serif}.received-banner .words{color:#788076;font:italic 10px Georgia,serif}.receipt-lines{margin-top:10mm}.receipt-lines>div{display:grid;grid-template-columns:26mm 1fr;gap:8mm;padding:4mm 0;border-bottom:1px solid #e6e1d5}.receipt-lines span:first-child{color:var(--gold);font-size:7px;letter-spacing:.18em;text-transform:uppercase}.receipt-thanks{text-align:center;margin:12mm 0 0;color:var(--gold);font:italic 14px Georgia,serif}.reward-heading{text-align:center;margin:12mm auto 9mm}.reward-heading .eyebrow{color:var(--gold);font-size:8px;letter-spacing:.3em;text-transform:uppercase}.reward-heading h2{margin:4px 0;color:var(--forest);font:28px Georgia,serif}.reward-heading p{max-width:120mm;margin:0 auto;color:#68736b;font-size:9px}.reward-card{display:grid;grid-template-columns:1.5fr .65fr;min-height:48mm;margin:7mm 0;border:1px solid #d9c99f;background:#f5f2e8}.reward-card-main{padding:8mm}.reward-card-main .label{margin-bottom:5px}.reward-card-main h3{margin:0 0 5mm;color:#28483c;font:18px Georgia,serif}.reward-card-main strong{color:#a98948;font:25px Georgia,serif}.reward-card-main small{color:#657168}.reward-code{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:6mm;background:var(--forest);color:#d8c28b;text-align:center}.reward-code img{width:17mm;height:17mm;object-fit:contain}.reward-code b{margin:4px 0;color:#fff;font:12px ui-monospace,monospace}.reward-code span{font-size:7px;letter-spacing:.18em;text-transform:uppercase}.cutline{margin:6mm 0;border-top:1px dashed #cbb77d;text-align:center;color:#a28a53;font-size:7px;letter-spacing:.2em}.reward-terms{margin-top:9mm;color:#68736b;font-size:8px;line-height:1.6}.reward .footer{bottom:10mm}@media(max-width:700px){body{background:#fbfaf5}.toolbar{width:100%;padding:0 12px}.sheet{width:100%;min-height:0;padding:24px 20px 75px;border:0;box-shadow:none}.masthead{height:80px;margin:-24px -20px 0;padding:15px 20px}.brand-mark{width:120px;height:50px}.masthead h1{font-size:23px}.doc-meta{grid-template-columns:1fr 1fr}.details-grid{gap:12px}.lower-grid{grid-template-columns:1fr}.footer{right:20px;bottom:14px;left:20px}.payment-line{grid-template-columns:80px 1fr}.reward-heading h2{font-size:24px}.reward-card{grid-template-columns:1fr .55fr}.reward-card-main{padding:16px}.reward-card-main h3{font-size:15px;margin-bottom:12px}.reward-card-main strong{font-size:20px}.reward-code{padding:10px}.reward-code img{width:42px;height:42px}}
@media print{body{background:#fff}.toolbar{display:none}.sheet{width:210mm;height:297mm;min-height:297mm;margin:0;border:0;box-shadow:none;break-after:avoid-page}.sheet:before{opacity:.065}.footer{position:absolute}.items tr,.details-grid,.lower-grid,.payment-box,.totals,.received-banner,.receipt-lines,.reward-card{break-inside:avoid}}
.toolbar{flex-wrap:wrap}.toolbar form{margin:0}
.sheet:is(.quotation, .invoice, .receipt) {
    font-family: Arial, Helvetica, sans-serif;
}
.sheet:is(.quotation, .invoice, .receipt) :is(.masthead h1, .detail strong, .total-grand, .total-grand span, .received-banner .amount, .received-banner .words, .receipt-thanks) {
    font-family: inherit;
    font-style: normal;
}
.sheet:is(.quotation, .invoice, .receipt) :is(.masthead h1, .detail strong, .received-banner .amount) {
    font-weight: 700;
}
.sheet:is(.quotation, .invoice, .receipt) :is(.items .amount, .total-line strong, .total-grand strong, .received-banner .amount, .receipt-lines strong) {
    font-variant-numeric: tabular-nums;
}
@media screen {
    .toolbar, .sheet { max-width: calc(100% - 24px); }
}
@media screen and (max-width: 700px) {
    .toolbar, .sheet { max-width: 100%; }
    .sheet { padding-bottom: 24px; overflow-wrap: anywhere; }
    .footer { position: static; flex-wrap: wrap; margin-top: 20px; }
}
</style></head><body>
<div class="toolbar">
  <a href="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo $bookingId; ?>#payments">Back to booking</a>
  <?php if ($shareUrl !== ''): ?><a href="<?php echo h($shareUrl); ?>" target="_blank" rel="noopener noreferrer">Share on WhatsApp</a><?php endif; ?>
  <?php if ($canEmailCustomer): ?>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
      <button type="submit">Email customer</button>
    </form>
  <?php endif; ?>
  <button type="button" onclick="window.print()">Print / Save PDF</button>
</div>
<main class="sheet <?php echo h($type); ?>">
<?php if ($type === 'reward'): ?>
  <header class="masthead"><img class="brand-mark" src="<?php echo h($logoWordmarkUrl); ?>" alt="Anantha Event Lawns"><div><div class="masthead-kicker">Anantha Event Lawns</div><h1>Share the joy</h1></div></header>
  <section class="reward-heading"><div class="eyebrow">A thank-you from Anantha</div><h2>Share the lawn. Share the gift.</h2><p>Thank you for celebrating with us. Share your referral code with a friend planning an occasion.</p></section>
  <section class="reward-card"><div class="reward-card-main"><span class="label">Reward with our gratitude</span><h3><?php echo $workflow['reward_type']==='referral'?'Your referral reward':'Your review reward'; ?></h3><strong><?php echo $workflow['reward_type']==='referral'?'A reward on your next booking':'Rs '.h(number_format((float)$workflow['reward_amount'])); ?></strong><br><small>Issued to <?php echo h($booking['client_name']); ?> on <?php echo h(date('d F Y',strtotime($workflow['reward_sent_at']))); ?>.</small></div><div class="reward-code"><img src="<?php echo h($logoUrl); ?>" alt=""><span>Reward code</span><b><?php echo h($rewardCardCode ?: 'Issued by Anantha'); ?></b><span>Booking <?php echo h($bookingReference); ?></span></div></section>
  <div class="cutline">A GIFT FOR SOMEONE YOU KNOW</div>
  <section class="reward-card"><div class="reward-card-main"><span class="label">Referral for a friend</span><h3>An introduction, with our compliments.</h3><strong>Rs <?php echo h(number_format((float)($booking['referral_referred_bonus'] ?: rate_setting_value('referral_new_member_bonus',2000)))); ?></strong> <small>off their first booking</small><p>Referral code: <b><?php echo h($rewardCardCode); ?></b></p></div><div class="reward-code"><img src="<?php echo h($logoUrl); ?>" alt=""><span>Valid for bookings</span><b><?php echo h($rewardCardCode); ?></b><span>Ask our team for terms</span></div></section>
  <p class="reward-terms">One reward per eligible booking. Referral rewards are subject to Anantha Event Lawns terms and date availability. This card is not redeemable for cash.</p>
<?php elseif ($type === 'receipt'): ?>
  <header class="masthead"><img class="brand-mark" src="<?php echo h($logoWordmarkUrl); ?>" alt="Anantha Event Lawns"><div><div class="masthead-kicker"><?php echo $isRefund ? 'Refund issued' : 'Payment received'; ?></div><h1><?php echo h($title); ?></h1></div></header>
  <section class="doc-meta"><div><span class="label">Receipt no.</span><span class="value"><?php echo h($documentNumber); ?></span></div><div><span class="label">Date</span><span class="value"><?php echo h($issuedAt->format('d F Y')); ?></span></div><div><span class="label">Against invoice</span><span class="value"><?php echo h($documentNumberInvoice); ?></span></div><div><span class="label">Booking</span><span class="value"><?php echo h($bookingReference); ?></span></div></section>
  <section class="received-banner"><span class="label"><?php echo $isRefund ? 'Amount refunded' : 'Received with thanks'; ?></span><strong class="amount">₹ <?php echo h(number_format((float)$payment['amount'],2)); ?></strong><span class="words"><?php echo h(booking_document_words((int)floor((float)$payment['amount']))); ?></span></section>
  <section class="receipt-lines"><div><span><?php echo $isRefund ? 'Refunded to' : 'From'; ?></span><strong><?php echo h($booking['client_name']); ?></strong></div><div><span>Towards</span><strong><?php echo h(($payment['note'] ?: ($isRefund ? 'Refund' : 'Advance payment')) . ' for ' . ($booking['event_type'] ?: 'event') . ', ' . $eventDate->format('d F Y')); ?></strong></div><div><span>Mode</span><strong><?php echo h(payment_modes()[$payment['payment_mode']] ?? $payment['payment_mode']); ?><?php if (!empty($payment['transaction_id'])): ?> · Ref. <?php echo h($payment['transaction_id']); ?><?php endif; ?></strong></div><div><span>Invoice total</span><strong>₹ <?php echo h(number_format($invoiceTotal,2)); ?></strong></div><div><span><?php echo $isRefund ? 'Refund issued' : 'Payment received'; ?></span><strong><?php echo $isRefund ? '+' : '−'; ?> ₹ <?php echo h(number_format((float)$payment['amount'],2)); ?></strong></div><div><span>Balance due</span><strong>₹ <?php echo h(number_format($balanceAfter,2)); ?></strong></div></section>
  <p class="receipt-thanks">Thank you. We look forward to the occasion.</p>
<?php else: ?>
  <header class="masthead"><img class="brand-mark" src="<?php echo h($logoWordmarkUrl); ?>" alt="Anantha Event Lawns"><div><div class="masthead-kicker">Anantha Event Lawns</div><h1><?php echo h($title); ?></h1></div></header>
  <section class="doc-meta"><div><span class="label"><?php echo $type==='quotation'?'Quotation no.':'Invoice no.'; ?></span><span class="value"><?php echo h($documentNumber); ?></span></div><div><span class="label">Issued</span><span class="value"><?php echo h($issuedAt->format('d F Y')); ?></span></div><?php if($type==='quotation'): ?><div><span class="label">Valid until</span><span class="value"><?php echo h($validUntil->format('d F Y')); ?></span></div><div><span class="label">Booking ref.</span><span class="value"><?php echo h($bookingReference); ?></span></div><?php else: ?><div><span class="label">Due</span><span class="value"><?php echo h($dueDate->format('d F Y')); ?></span></div><div><span class="label">Ref. quotation</span><span class="value"><?php echo h($quotationNumber); ?></span></div><?php endif; ?></section>
  <section class="details-grid"><div class="detail"><h2><?php echo $type==='quotation'?'Prepared for':'Billed to'; ?></h2><strong><?php echo h($booking['client_name']); ?></strong><p><?php echo h($address ?: 'Address not provided'); ?><br><?php echo h($booking['phone']); ?><?php if($booking['email']): ?> · <?php echo h($booking['email']); ?><?php endif; ?></p></div><div class="detail"><h2>The occasion</h2><strong><?php echo h($booking['event_type'] ?: 'Event'); ?></strong><p><?php echo h($eventDate->format('l, d F Y')); ?> · <?php echo h($venueLabel); ?><br><?php echo h((string)($booking['guests'] ?: 'Guest count to be confirmed')); ?><?php echo !empty($booking['guests'])?' guests':''; ?> · Booking <?php echo h(status_label($booking['booking_status'])); ?></p></div></section>
  <table class="items"><thead><tr><th>Description</th><th>Qty</th><th class="amount">Amount (₹)</th></tr></thead><tbody>
    <tr><td><strong><?php echo h($venueLabel . ' — ' . ($booking['package_name'] ?: 'event reservation')); ?></strong><span class="sub"><?php echo h($eventDescription); ?></span></td><td class="qty">1</td><td class="amount"><?php echo h(number_format($pricing['gross'],2)); ?></td></tr>
    <?php foreach($rateItems as $line): $lineAmount=(int)($line['amount_cents']??0)/100; $lineLabel=(string)($line['label']??'Venue charge'); if(($line['key']??'')==='cleaning')$lineLabel='Cleaning & venue preparation'; elseif(($line['key']??'')==='electricity')$lineLabel='Lighting, sound & electricity'; elseif(($line['key']??'')==='security_deposit')$lineLabel='Refundable security deposit'; ?><tr><td><?php echo h($lineLabel); ?><?php if(!empty($line['refundable'])): ?><span class="sub">Refundable after post-event inspection</span><?php endif; ?></td><td class="qty"><?php echo h((string)($line['quantity']??'1')); ?></td><td class="amount"><?php echo h(number_format($lineAmount,2)); ?></td></tr><?php endforeach; ?>
    <?php if($penaltyTotal>0 && $type==='invoice'): ?><tr><td>Post-event charges<span class="sub">As recorded after inspection</span></td><td class="qty">1</td><td class="amount"><?php echo h(number_format($penaltyTotal,2)); ?></td></tr><?php endif; ?>
    <?php foreach ($consumedItems as $item): ?>
      <tr>
        <td><?= h($item['penalty_title']) ?><span class="sub">Consumed item<?php if ($item['consumed_quantity'] !== null): ?> &middot; Rs <?= h(number_format((float) $item['consumed_unit_price'], 2)) ?> per item<?php endif; ?></span></td>
        <td class="qty"><?= $item['consumed_quantity'] === null ? '&mdash;' : (int) $item['consumed_quantity'] ?></td>
        <td class="amount"><?= h(number_format((float) $item['amount'], 2)) ?></td>
      </tr>
    <?php endforeach; ?>
  </tbody></table>
  <section class="lower-grid"><div class="payment-box"><h2>Payment details</h2><?php foreach($bankDetails as $label=>$value): ?><div class="payment-line"><span><?php echo h($label); ?></span><strong><?php echo h($value); ?></strong></div><?php endforeach; ?></div><div class="totals"><?php if($type==='invoice'): ?><div class="total-line"><span>Invoice total</span><strong>₹ <?php echo h(number_format($invoiceTotal,2)); ?></strong></div><div class="total-line"><span>Advance received</span><strong>− ₹ <?php echo h(number_format($paidTotal,2)); ?></strong></div><div class="total-grand"><span>Balance due</span><strong>₹ <?php echo h(number_format($balance,2)); ?></strong></div><?php else: ?><div class="total-line"><span>Subtotal</span><strong>₹ <?php echo h(number_format($pricing['gross'],2)); ?></strong></div><div class="total-line"><span>Discount</span><strong>− ₹ <?php echo h(number_format($pricing['discount'],2)); ?></strong></div><div class="total-grand"><span>Total amount</span><strong>₹ <?php echo h(number_format($pricing['net'],2)); ?></strong></div><div class="total-line"><span>First payment</span><strong>₹ <?php echo h(number_format($schedule['first_payment'] / 100,2)); ?></strong></div><?php endif; ?></div></section>
  <p class="terms"><?php echo h($type==='quotation'?$termText:'Please arrange the balance payment by ' . $dueDate->format('d F Y') . '. Thank you for choosing Anantha Event Lawns.'); ?>
    <?php if ($type === 'invoice' && $balance >= 1 && $booking['booking_status'] !== 'cancelled'): ?>
      <br><a href="<?= h(booking_payment_link($bookingId)) ?>">Open booking payments</a>
    <?php endif; ?>
    <?php if (!empty($booking['proposal_note'])): ?><br><?= h($booking['proposal_note']) ?><?php endif; ?>
  </p>
<?php endif; ?>
<footer class="footer"<?php echo $type==='quotation'?' style="border-top:0"':''; ?>><div class="footer-address">Anantha Event Lawns · DRK Raju Township, Plot 61, Kommadi Rd, Gandhi Nagar, Madhurawada, Andhra Pradesh 530045, India<br><?php echo h(CONTACT_EMAIL); ?> · www.ananthaeventlawns.com · +91 79950 11199</div><?php if ($type !== 'quotation'): ?><div class="signature"><?php echo $type==='receipt'?'RECEIVED BY':'ANANTHA EVENT LAWNS'; ?></div><?php endif; ?></footer>
</main></body></html>
