<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_admin();
if (!db_ready()) { http_response_code(503); exit('Database is not ready.'); }
$screen = (string) ($_GET['screen'] ?? '');
$title = 'Anantha Administration'; $headers = []; $rows = [];
$search = trim((string) ($_GET['q'] ?? '')); $status = (string) ($_GET['status'] ?? 'all'); $filter = (string) ($_GET['filter'] ?? 'active');
$run = static function (string $sql, array $params = []): array { $stmt = db()->prepare($sql); $stmt->execute($params); return $stmt->fetchAll(PDO::FETCH_NUM); };
try {
    switch ($screen) {
        case 'dashboard':
            ensure_leads_schema(); ensure_booking_review_schema();
            $title = 'Dashboard Summary'; $headers = ['Metric','Value'];
            $rows = [['Pending bookings',(string)db()->query("SELECT COUNT(*) FROM event_bookings WHERE booking_status='pending'")->fetchColumn()],['Upcoming bookings',(string)db()->query("SELECT COUNT(*) FROM event_bookings WHERE event_date>=CURDATE() AND booking_status NOT IN ('event_over','cancelled')")->fetchColumn()],['Interested leads',(string)db()->query("SELECT COUNT(*) FROM leads WHERE lead_status='interested'")->fetchColumn()],['Lead follow-ups due',(string)db()->query("SELECT COUNT(*) FROM leads WHERE lead_status NOT IN ('converted','rejected') AND follow_up_stage<>'done' AND follow_up_due_at<=NOW()")->fetchColumn()],['Pending reviews',(string)booking_pending_reviews_count()]];
            break;
        case 'leads':
            ensure_leads_schema(); $title='Leads'; $headers=['Name','Phone','Email','Event type','Preferred event date','Lead source','Lead status','Follow-up stage','Follow-up due','Booking ID','Created'];
            $where=[]; $params=[];
            if($status==='follow_up')$where[]="l.lead_status NOT IN ('converted','rejected') AND l.follow_up_stage<>'done' AND l.follow_up_due_at<=NOW()";
            elseif(in_array($status,['new','contacted','interested','booking_ready','converted','rejected'],true)){$where[]='l.lead_status=?';$params[]=$status;}else $where[]="l.lead_status<>'converted'";
            if ($search !== '') {
                [$condition, $searchParams] = lead_search_filter($search);
                $where[] = $condition;
                array_push($params, ...$searchParams);
            }
            $stmt = db()->prepare('SELECT l.* FROM leads l WHERE '.implode(' AND ',$where).' ORDER BY l.updated_at DESC,l.id DESC');
            $stmt->execute($params);
            $rows = array_map(static fn(array $lead): array => [
                $lead['full_name'], $lead['phone_number'], $lead['email'], $lead['event_type'], $lead['preferred_event_date'],
                lead_source_label($lead), $lead['lead_status'], $lead['follow_up_stage'], $lead['follow_up_due_at'], $lead['booking_id'], $lead['imported_at'],
            ], $stmt->fetchAll());
            break;
        case 'bookings':
            ensure_package_schema(); ensure_payment_verification_schema(); ensure_booking_review_schema(); $title='Bookings'; $headers=['Reference','Client','Phone','WhatsApp','Email','Event date','Event type','Guests','Package','Booking status','Review status','Payment status','Proposal amount','Created'];
            $where=[];$params=[];if($filter==='pending')$where[]="b.booking_status='pending'";elseif($filter==='review_pending')$where[]=booking_pending_reviews_filter_sql();elseif($filter==='upcoming')$where[]="b.event_date>=CURDATE() AND b.booking_status NOT IN ('event_over','cancelled')";elseif($filter==='over')$where[]="(b.booking_status='event_over' OR b.event_date<CURDATE())";else $where[]="b.booking_status NOT IN ('cancelled','event_over')";
            if($search!==''){$where[]='(b.booking_reference LIKE ? OR b.client_name LIKE ? OR b.phone LIKE ? OR b.whatsapp_number LIKE ? OR b.event_type LIKE ? OR b.area_from LIKE ? OR b.city_district LIKE ?)';array_push($params,...array_fill(0,7,'%'.$search.'%'));}
            $requestStatusSql = booking_review_request_status_sql();
            $rows=$run("SELECT b.booking_reference,b.client_name,b.phone,b.whatsapp_number,b.email,b.event_date,b.event_type,b.guests,p.package_name,b.booking_status,CASE WHEN EXISTS(SELECT 1 FROM reviews rp WHERE rp.booking_id=b.id AND rp.status='pending') THEN 'pending' ELSE COALESCE((SELECT rl.status FROM reviews rl WHERE rl.booking_id=b.id ORDER BY rl.id DESC LIMIT 1), ($requestStatusSql)) END,b.payment_status,COALESCE(b.proposal_amount,p.price),b.created_at FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE ".implode(' AND ',$where).' ORDER BY b.event_date,b.id DESC',$params);break;
        case 'booking-form':
            $bookingId=max(0,(int)($_GET['id']??0));if(!$bookingId){http_response_code(400);exit('Choose a booking to export.');}
            $title='Booking Details';$headers=['Section','Field','Value'];
            ensure_package_schema();
            $booking=$run('SELECT b.booking_reference,b.client_name,b.phone,b.whatsapp_number,b.email,b.pin_code,b.area_from,b.city_district,b.client_state,b.lead_source,b.event_date,b.event_type,b.guests,b.booking_status,b.payment_status,COALESCE(b.proposal_amount,p.price),b.proposal_note,b.note,b.created_at FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=?',[$bookingId]);
            if($booking){$labels=['Reference','Client name','Phone','WhatsApp','Email','PIN code','Area','City / district','State','Lead source','Event date','Event type','Guests','Booking status','Payment status','Proposal amount','Proposal note','Booking note','Created'];foreach($booking[0] as $index=>$value)$rows[]=['Booking',$labels[$index]??('Field '.($index+1)),$value];$headers=['Section','Field','Value'];$rows=array_merge($rows,$run("SELECT 'Payment',CONCAT('Payment #',id,' · ',payment_mode,' · ',verification_status),CONCAT(amount,' | ',paid_on,' | ',COALESCE(transaction_id,'')) FROM payments WHERE booking_id=? ORDER BY id",[$bookingId]));}else{$headers=['Message'];$rows=[['Booking not found']];}
            break;
        case 'packages':
            ensure_package_schema();$title='Packages';$headers=['Package','Guest range','Price','Discount percent','Discount reason','Active','Display order'];$where=[];$params=[];
            if(in_array($filter,['active','inactive'],true)){$where[]='is_active=?';$params[]=$filter==='active'?1:0;}if($search!==''){$where[]='(package_name LIKE ? OR guest_range LIKE ?)';array_push($params,'%'.$search.'%','%'.$search.'%');}
            $rows=$run('SELECT package_name,guest_range,price,discount_percent,discount_reason,is_active,display_order FROM event_packages'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY display_order,id',$params);break;
        case 'reviews':
            ensure_booking_review_schema();$title='Reviews';$headers=['Client','Event type','Rating','Review','Status','Created'];$where=[];$params=[];
            if(in_array($status,['pending','published','hidden'],true)){$where[]='r.status=?';$params[]=$status;}if($search!==''){$where[]='(r.client_name LIKE ? OR r.event_type LIKE ? OR r.review_text LIKE ?)';array_push($params,...array_fill(0,3,'%'.$search.'%'));}
            $rows=$run('SELECT r.client_name,r.event_type,r.rating,r.review_text,r.status,r.created_at FROM reviews r'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY r.created_at DESC,r.id DESC',$params);break;
        case 'client-login-logs':
            require_once __DIR__.'/../includes/client_auth.php';ensure_client_auth_schema();$title='Client Login Logs';$headers=['Phone','Activity','Date and time'];$phone=preg_replace('/\D+/','',(string)($_GET['phone']??''));$rows=$run('SELECT phone,result,attempted_at FROM client_login_logs'.($phone!==''?' WHERE phone LIKE ?':'').' ORDER BY attempted_at DESC,id DESC',$phone!==''?['%'.$phone.'%']:[]);break;
        case 'gallery':
            ensure_gallery_category_schema();
            $title = 'Gallery';
            $headers = ['Title','Category','Image path','Active','Display order','Created'];
            $where = $search === '' ? '' : ' WHERE title LIKE ? OR category LIKE ?';
            $rows = $run('SELECT title,category,image_path,is_active,display_order,created_at FROM gallery_images' . $where . ' ORDER BY display_order,id DESC', $search === '' ? [] : array_fill(0, 2, '%' . $search . '%'));
            break;
        case 'blog-images':
            ensure_blog_images_schema();
            $title = 'Blog Images';
            $headers = ['Page','Image path','Alt text','Active','Display order'];
            $page = is_string($_GET['page'] ?? null) ? trim($_GET['page']) : '';
            $conditions = $page === '' ? [] : ['page_slug=?'];
            $params = $page === '' ? [] : [$page];
            if ($search !== '') {
                $conditions[] = '(title LIKE ? OR alt_text LIKE ?)';
                array_push($params, '%' . $search . '%', '%' . $search . '%');
            }
            $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
            $rows = $run('SELECT page_slug,image_path,alt_text,is_active,display_order FROM blog_images' . $where . ' ORDER BY display_order,id', $params);
            break;
        case 'rate-card':
            ensure_rate_card_schema();$title='Rate Card';$headers=['Setting','Label','Value','Suffix','Display order'];$rows=$run('SELECT setting_key,label,setting_value,suffix,display_order FROM rate_card_settings'.($search!==''?' WHERE label LIKE ? OR suffix LIKE ? OR setting_key LIKE ?':'').' ORDER BY display_order,label',$search!==''?array_fill(0,3,'%'.$search.'%'):[]);break;
        case 'terms':
            ensure_terms_schema();$title='Terms and Conditions';$headers=['Title','Text','Display order','Required for booking','Active'];$rows=$run('SELECT title,term_text,display_order,is_booking_required,is_active FROM site_terms'.($search!==''?' WHERE title LIKE ? OR term_text LIKE ?':'').' ORDER BY display_order,id',$search!==''?array_fill(0,2,'%'.$search.'%'):[]);break;
        case 'email':
            ensure_mail_schema();
            $title = 'Email Delivery History';
            $headers = ['Event','Booking ID','Recipient','Audience','Subject','Status','Attempts','Error','Created','Sent'];
            [$where, $params] = email_outbox_search($status, $search);
            $rows = $run('SELECT event_type,booking_id,recipient,audience,subject,status,attempts,last_error,created_at,sent_at FROM email_outbox' . $where . ' ORDER BY id DESC', $params);
            break;
        case 'referrals':
            ensure_referral_schema();$title='Referral Audit Logs';$headers=['Date','Referral code','Member','Details','Referral booking ID'];$where=[];$params=[];$member=max(0,(int)($_GET['member']??0));if($member){$where[]='l.referrer_booking_id=?';$params[]=$member;}if($search!==''){$where[]='(c.code LIKE ? OR b.client_name LIKE ? OR l.details LIKE ?)';array_push($params,...array_fill(0,3,'%'.$search.'%'));}$rows=$run('SELECT l.created_at,c.code,b.client_name,l.details,l.referrer_booking_id FROM referral_logs l LEFT JOIN referral_codes c ON c.id=l.code_id LEFT JOIN event_bookings b ON b.id=l.referrer_booking_id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY l.id DESC',$params);break;
        default: http_response_code(404);exit('No export is available for this admin screen.');
    }
} catch(Throwable $e) { http_response_code(500);exit('The export could not be prepared. Please check database connectivity.'); }
$safeTitle=preg_replace('/[^a-z0-9_-]+/i','-',$title);
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');header('Content-Disposition: attachment; filename="'.strtolower(trim($safeTitle,'-')).'-'.date('Y-m-d').'.xls"');header('Cache-Control: no-store, no-cache, must-revalidate');
echo "\xEF\xBB\xBF";
?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Calibri,Arial,sans-serif;color:#20372c}table{border-collapse:collapse;width:100%;font-size:11pt}td,th{border:1px solid #d8e1d8;padding:8px 10px;vertical-align:top;mso-number-format:"\@"}.title{background:#173c30;color:#fff;font-size:18pt;font-weight:bold;padding:15px;border:0}.meta{background:#f3f6f1;color:#607067;font-size:10pt;padding:8px;border:0}.head{background:#d9a050;color:#25190b;font-weight:bold;text-transform:uppercase}.even{background:#f7f9f5}.empty{color:#7b857e;font-style:italic}</style></head><body><table><tr><td class="title" colspan="<?php echo count($headers); ?>"><?php echo htmlspecialchars($title,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td></tr><tr><td class="meta" colspan="<?php echo count($headers); ?>">Generated <?php echo date('d M Y, h:i A'); ?> · <?php echo count($rows); ?> records</td></tr><tr><?php foreach($headers as $header): ?><th class="head"><?php echo htmlspecialchars($header,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></th><?php endforeach; ?></tr><?php foreach($rows as $index=>$row): ?><tr><?php foreach($row as $value): $value=(string)($value??'');if(preg_match('/^[\s]*[=+\-@]/u',$value))$value="'".$value; ?><td class="<?php echo $index%2?'even':''; ?>"><?php echo nl2br(htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')); ?></td><?php endforeach; ?></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td class="empty" colspan="<?php echo count($headers); ?>">No records match this screen and its current filters.</td></tr><?php endif; ?></table></body></html>
