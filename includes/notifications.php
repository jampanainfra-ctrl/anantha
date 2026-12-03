<?php
require_once __DIR__.'/mail.php';

function mail_booking_snapshot(int $id): array
{
    if($id<=0)return [];
    $stmt=db()->prepare('SELECT b.id,b.booking_reference,b.client_name,b.phone,b.whatsapp_number,b.email,b.event_date,b.event_type,b.guests,b.booking_status,b.proposal_amount,b.discount_type,b.discount_value,b.rate_card_snapshot,b.payment_status,b.referred_by_reference,p.package_name,p.price AS package_price FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=?');
    $stmt->execute([$id]);$booking=$stmt->fetch();
    if(!$booking)return [];
    $stmt=db()->prepare('SELECT id,amount,convenience_fee_paise,entry_type,payment_mode,transaction_id,paid_on,verification_status FROM payments WHERE booking_id=? ORDER BY id');
    $stmt->execute([$id]);$payments=$stmt->fetchAll();
    return ['booking'=>$booking,'payments'=>array_column($payments,null,'id')];
}
function mail_capture_action(string $action,array $input): array
{
    try{
        ensure_mail_schema();
        $id=(int)($input['booking_id'] ?? 0);
        if($action==='update_payment'){
            $stmt=db()->prepare('SELECT booking_id FROM payments WHERE id=?');$stmt->execute([(int)($input['payment_id'] ?? 0)]);$id=(int)$stmt->fetchColumn();
        }
        return ['id'=>$id,'before'=>mail_booking_snapshot($id),'referral_log_id'=>(int)db()->query('SELECT COALESCE(MAX(id),0) FROM referral_logs')->fetchColumn()];
    }catch(Throwable $e){error_log('Anantha mail: notification state could not be prepared.');return [];}
}
function booking_notification_rows(array $booking): array
{
    $rows=['Customer'=>$booking['client_name'],'Booking reference'=>$booking['booking_reference'],'Event date'=>date('d M Y',strtotime($booking['event_date'])),'Occasion'=>$booking['event_type'] ?: 'Event','Guests'=>(string)($booking['guests'] ?? ''),'Booking status'=>status_label($booking['booking_status'])];
    if (!empty($booking['package_name'])) $rows['Package'] = $booking['package_name'];
    $rows['Payment status'] = payment_statuses()[$booking['payment_status']] ?? status_label($booking['payment_status']);
    $price=booking_price_summary($booking);
    if ($price['has_total']) {
        $rows += ['Venue amount'=>'Rs '.number_format($price['gross'], 2), 'Discount'=>'Rs '.number_format($price['discount'], 2)];
        foreach ($price['rate_snapshot']['items'] ?? [] as $item) {
            if ((int) $item['amount_cents'] !== 0) {
                $rows[$item['label']] = 'Rs '.number_format($item['amount_cents'] / 100, 2);
            }
        }
        $rows['Grand total including deposit'] = 'Rs '.number_format($price['net'], 2);
    }
    return $rows;
}
function booking_whatsapp_url(string $number, string $heading, array $rows): string
{
    $digits = preg_replace('/\D+/', '', $number);
    if (strlen($digits) === 10) $digits = '91' . $digits;
    if (!preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) return '';
    $lines = [SITE_NAME, $heading, ''];
    foreach ($rows as $label => $value) {
        if ($value !== '') $lines[] = $label . ': ' . $value;
    }
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode(implode("\n", $lines));
}
function payment_notification_details(array $booking, array $payment): array
{
    $state = $payment['verification_status'];
    $kind = ($payment['entry_type'] ?? '') === 'refund' ? 'Refund' : 'Payment';
    $title = match ($state) {
        'verified' => $kind === 'Refund' ? 'Refund confirmed' : 'Payment receipt — verified',
        'rejected' => $kind . ' verification update',
        default => $kind . ' recorded — awaiting verification',
    };
    $intro = match ($state) {
        'verified' => $kind === 'Refund' ? 'Anantha recorded the refund below.' : 'Anantha verified the payment below.',
        'rejected' => 'Verification was declined. Please contact our team for details.',
        default => 'Your transaction is awaiting verification. This is an acknowledgement, not a verified payment receipt.',
    };
    $rows = booking_notification_rows($booking) + [
        $kind . ' reference' => '#' . $payment['id'],
        $kind . ' amount' => 'Rs ' . number_format((float) $payment['amount'], 2),
        $kind . ' method' => payment_modes()[$payment['payment_mode']] ?? $payment['payment_mode'],
        $kind === 'Refund' ? 'Refund date' : 'Paid on' => date('d M Y', strtotime($payment['paid_on'])),
        'Verification status' => payment_verification_statuses()[$state] ?? ucfirst($state),
    ];
    if (!empty($payment['transaction_id'])) $rows['Transaction reference'] = $payment['transaction_id'];
    $fee = (int) ($payment['convenience_fee_paise'] ?? 0);
    if ($fee > 0) {
        $rows['Convenience fee'] = 'Rs ' . number_format($fee / 100, 2);
        $rows['Total charged'] = 'Rs ' . number_format((pricing_money_cents($payment['amount']) + $fee) / 100, 2);
    }
    return [$title, $intro, $rows];
}
function notify_booking_change(int $id,array $before=[],string $source='admin'): void
{
    $after=mail_booking_snapshot($id);
    if(!$after)return;
    $settings=mail_settings();$booking=$after['booking'];$rows=booking_notification_rows($booking);
    if(!$before){
        $stmt=db()->prepare('SELECT code FROM referral_codes WHERE active_booking_id=? LIMIT 1');$stmt->execute([$id]);
        if($code=$stmt->fetchColumn())$rows['Your referral code']=$code;
    }
    $event='booking_updated';$heading='Your booking details were updated';
    $intro='Your updated event details are below. Please contact our team if anything needs changing.';
    if(!$before){$event='booking_created';$heading='We received your booking enquiry';$intro='Thank you for choosing Anantha. Your enquiry is saved. Our team will contact you about availability and the quotation. Your date is confirmed only after the team confirms your booking.';}
    elseif(($before['booking'] ?? [])===$booking)return;
    elseif(($before['booking']['booking_status'] ?? '')!==$booking['booking_status']){
        $heading='Booking status: '.status_label($booking['booking_status']);
        $intro='The status of your booking has changed. Please review the details below.';
    }
    if (booking_venue_amount($booking) !== null && booking_quote_changed($before['booking'] ?? [], $booking)) {
        $heading = !$before ? 'Your booking enquiry and quotation' : 'Your Anantha booking quotation';
        $intro = 'Please review the quotation and reply to this email for payment instructions or questions about your booking.';
    }
    $key=$event.':'.$id.':'.($before ? bin2hex(random_bytes(10)) : 'created');
    if(!empty($settings['customer_emails']))queue_mail($key,$event,(string)$booking['email'],'customer',$heading,$intro,$rows,$id);
    $adminRows = $rows + ['Email'=>(string)$booking['email'], 'Phone'=>$booking['phone'], 'WhatsApp'=>(string)$booking['whatsapp_number']];
    if(!empty($settings['admin_alerts']))queue_mail($key,$event,$settings['admin_email'],'admin',!$before?'New booking enquiry':'Booking updated','A booking was saved through the '.($source==='public'?'customer enquiry form':'admin portal').'.',$adminRows,$id);
}
function booking_quote_changed(array $before, array $after): bool
{
    if (booking_venue_amount($before) !== booking_venue_amount($after)) return true;
    foreach (['discount_type', 'discount_value', 'rate_card_snapshot'] as $field) {
        if (($before[$field] ?? null) !== ($after[$field] ?? null)) return true;
    }
    return false;
}
function notify_payment_changes(int $id,array $before): void
{
    $after=mail_booking_snapshot($id);if(!$after)return;
    foreach($after['payments'] as $paymentId=>$payment){
        if(($before['payments'][$paymentId] ?? null)===$payment)continue;
        queue_payment_notification('payment:'.$paymentId.':'.bin2hex(random_bytes(10)), $after['booking'], $payment);
    }
}
function queue_payment_notification(string $key, array $booking, array $payment): void
{
    [$title, $intro, $rows] = payment_notification_details($booking, $payment);
    $settings = mail_settings();
    if (!empty($settings['customer_emails'])) queue_mail($key, 'payment_updated', (string)$booking['email'], 'customer', $title, $intro, $rows, (int)$booking['id']);
    if (!empty($settings['admin_alerts'])) queue_mail($key, 'payment_updated', $settings['admin_email'], 'admin', $title, $intro, $rows, (int)$booking['id']);
}
function notify_razorpay_payment(int $bookingId, int $paymentId): void
{
    $snapshot = mail_booking_snapshot($bookingId);
    $payment = $snapshot['payments'][$paymentId] ?? null;
    if ($payment && $payment['payment_mode'] === 'razorpay' && $payment['verification_status'] === 'verified') {
        queue_payment_notification('razorpay-payment:' . $paymentId, $snapshot['booking'], $payment);
        mail_schedule_dispatch();
    }
}
function notify_referral_activity(int $bookingId,int $afterLogId): void
{
    $stmt=db()->prepare("SELECT l.*,c.code,c.usage_count,c.usage_limit,c.expires_on,b.email,b.client_name,b.booking_reference FROM referral_logs l LEFT JOIN referral_codes c ON c.id=l.code_id LEFT JOIN event_bookings b ON b.id=l.referrer_booking_id WHERE l.id>? AND (l.referrer_booking_id=? OR l.referred_booking_id=?) AND l.event_type NOT IN ('history_imported','legacy_referral_imported') ORDER BY l.id");
    $stmt->execute([$afterLogId,$bookingId,$bookingId]);$settings=mail_settings();
    foreach($stmt->fetchAll() as $log){
        $label=ucfirst(str_replace('_',' ',$log['event_type']));
        $rows=['Member'=>$log['client_name'] ?: 'Member','Booking reference'=>$log['booking_reference'] ?: '','Referral code'=>$log['code'] ?: '','Activity'=>$label,'Code uses'=>$log['usage_count'].' / '.$log['usage_limit'],'Expiry'=>$log['expires_on'] ?: 'No expiry'];
        $intro='Your referral details have changed. Codes stop at their usage limit or expiry. Replacements are issued only by the admin.';
        if(!empty($settings['customer_emails']) && $log['email'])queue_mail('referral-log:'.$log['id'],'referral_'.$log['event_type'],$log['email'],'customer','Referral update: '.$label,$intro,$rows,(int)$log['referrer_booking_id']);
        if(!empty($settings['admin_alerts']))queue_mail('referral-log:'.$log['id'],'referral_'.$log['event_type'],$settings['admin_email'],'admin','Referral activity: '.$label,$intro,$rows,(int)$log['referrer_booking_id'] ?: null);
    }
}
function notify_admin_action(string $action,array $input,array $captured,int $bookingId=0): void
{
    try{
        $bookingActions=['save_booking_details','add_booking','update_booking','quick_update_booking_status'];
        $paymentActions=['save_payment_tab','add_payment','update_payment','record_refund'];
        $id=$bookingId ?: (int)($captured['id'] ?? $input['booking_id'] ?? 0);
        if(in_array($action,$bookingActions,true))notify_booking_change($id,$captured['before'] ?? []);
        if(in_array($action,$paymentActions,true)){
            notify_payment_changes($id,$captured['before'] ?? []);
            if ($action === 'save_payment_tab') {
                $before = $captured['before'] ?? [];
                $after = mail_booking_snapshot($id);
                if ($before && $after && (($input['save_pricing'] ?? '') === '1' || booking_quote_changed($before['booking'], $after['booking']))) {
                    notify_booking_change($id, $before);
                }
            }
        }
        if($id>0 && isset($captured['referral_log_id']))notify_referral_activity($id,(int)$captured['referral_log_id']);
        // Admin edits across all other management screens use the same mail connection.
        $otherActions=['save_referral','replace_referral_code','save_referral_settings','save_event_inspection','add_penalty','delete_penalty','save_review','delete_review','review_status','add_review','request_booking_review','issue_review_reward','add_gallery','save_gallery_image','save_gallery_category','delete_gallery','add_blog_image','save_blog_image','delete_blog_image','save_package','save_packages_bulk','delete_package','save_rate_setting','delete_rate_setting','save_term','delete_term'];
        $settings=mail_settings();
        if(in_array($action,$otherActions,true) && !empty($settings['admin_alerts'])){
            $rows=['Activity'=>ucfirst(str_replace('_',' ',$action)),'Administrator'=>admin_user()['name'] ?? 'Admin','Time'=>date('d M Y, H:i:s')];
            if($id>0){$snapshot=mail_booking_snapshot($id);if($snapshot)$rows+=booking_notification_rows($snapshot['booking']);}
            // No posted credentials, identity documents, customer notes or form payloads are emailed.
            queue_mail('admin-action:'.bin2hex(random_bytes(16)),$action,$settings['admin_email'],'admin','Admin activity: '.ucfirst(str_replace('_',' ',$action)),'An update was completed in the Anantha administration portal.',$rows,$id ?: null);
        }
        mail_schedule_dispatch();
    }catch(Throwable $e){error_log('Anantha mail: notification could not be queued; the saved data was retained.');}
}
function notify_public_booking(int $id): void
{
    try{
        notify_booking_change($id,[],'public');
        // Only the newly created member and its referrer activity; no historic backfill.
        $stmt=db()->prepare('SELECT COALESCE(MIN(id),0) FROM referral_logs WHERE referred_booking_id=?');$stmt->execute([$id]);$first=(int)$stmt->fetchColumn();
        if($first)notify_referral_activity($id,$first-1);
        mail_schedule_dispatch();
    }catch(Throwable $e){error_log('Anantha mail: enquiry notification could not be queued.');}
}
function notify_public_review(int $reviewId,string $name,int $rating): void
{
    try{
        $settings=mail_settings();
        if(!empty($settings['admin_alerts']))queue_mail('review:'.$reviewId,'review_submitted',$settings['admin_email'],'admin','New review awaiting approval','A customer review is waiting for moderation.',['Review ID'=>(string)$reviewId,'Customer'=>$name,'Rating'=>$rating.' / 5']);
        mail_schedule_dispatch();
    }catch(Throwable $e){error_log('Anantha mail: review notification could not be queued.');}
}

/** Queue a lightweight admin alert when the public home page is opened. */
function notify_home_page_open(): void
{
    try {
        $settings = mail_settings();
        if (empty($settings['admin_alerts']) || !filter_var($settings['admin_email'] ?? '', FILTER_VALIDATE_EMAIL)) return;
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'Unknown');
        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown');
        $minute = date('Y-m-d H:i');
        // Collapse refreshes from the same address during one minute into one alert.
        $visitorKey = hash('sha256', $ip);
        queue_mail(
            'home-open:' . $minute . ':' . $visitorKey,
            'home_page_opened',
            $settings['admin_email'],
            'admin',
            'Anantha home page opened',
            'The public home page was opened.',
            ['Time' => date('Y-m-d H:i:s'), 'IP address' => $ip, 'User agent' => $userAgent]
        );
        mail_schedule_dispatch();
    } catch (Throwable $e) {
        error_log('Anantha mail: home-page notification could not be queued.');
    }
}
