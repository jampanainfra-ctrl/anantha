<?php
function pricing_money_cents($value, string $label = 'amount', int $maxWholeDigits = 10): int
{
    $value = str_replace(',', '', trim((string)$value));
    if (!preg_match('/^\d{1,' . $maxWholeDigits . '}(?:\.\d{1,2})?$/D', $value)) throw new RuntimeException('Please enter a valid ' . $label . ' with up to two decimal places.');
    [$whole,$fraction] = array_pad(explode('.',$value,2),2,'');
    return (int)$whole * 100 + (int)str_pad($fraction,2,'0');
}

function booking_consumed_item_values(array $input): array
{
    $title = is_string($input['item_name'] ?? null) ? trim($input['item_name']) : '';
    if ($title === '' || mb_strlen($title) > 160) {
        throw new RuntimeException('Enter an item name of 1 to 160 characters.');
    }

    $priceInput = $input['unit_price'] ?? '';
    $price = pricing_money_cents(is_string($priceInput) ? $priceInput : '', 'item price');
    if ($price < 1) {
        throw new RuntimeException('Item price must be at least Rs 0.01.');
    }

    $quantityInput = $input['quantity'] ?? '';
    $quantity = null;
    if ($quantityInput !== '') {
        $quantity = filter_var($quantityInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
        if ($quantity === false) {
            throw new RuntimeException('Quantity must be a positive whole number.');
        }
    }

    $count = $quantity ?? 1;
    if ($price > intdiv(999999999999, $count)) {
        throw new RuntimeException('The item total is too large. Check the price and quantity.');
    }
    return [$title, number_format($price / 100, 2, '.', ''), $quantity, number_format($price * $count / 100, 2, '.', '')];
}

function booking_venue_amount(?array $booking): ?string
{
    $amount = $booking['proposal_amount'] ?? null;
    if ($amount === null || $amount === '') {
        $amount = $booking['package_price'] ?? null;
    }
    return $amount === null || $amount === '' ? null : (string) $amount;
}

function booking_package_price(int $packageId): ?string
{
    if ($packageId <= 0) return null;
    $stmt = db()->prepare('SELECT price FROM event_packages WHERE id=?');
    $stmt->execute([$packageId]);
    $price = $stmt->fetchColumn();
    return $price === null || $price === false ? null : (string) $price;
}

function booking_price_summary(?array $booking): array
{
    $booking = $booking ?: [];
    $amount = booking_venue_amount($booking);
    $hasTotal = $amount !== null;
    $gross = $hasTotal ? pricing_money_cents($amount, 'total amount') : 0;
    $type = $booking['discount_type'] ?? 'none';
    $value = pricing_money_cents($booking['discount_value'] ?? '0','discount');
    $discount = $type === 'percent' ? intdiv($gross * min(10000,$value) + 5000,10000) : ($type === 'fixed' ? $value : 0);
    $discount = min($gross,$discount);
    $snapshot=decode_booking_rate_snapshot($booking);
    $charges=$deposit=$cleaning=$electricity=$extras=0;
    foreach($snapshot['items']??[] as $item){
        $amount=(int)$item['amount_cents'];$charges+=$amount;
        if($item['key']==='security_deposit')$deposit+=$amount;
        elseif($item['key']==='cleaning')$cleaning+=$amount;
        elseif($item['key']==='electricity')$electricity+=$amount;
        else $extras+=$amount;
    }
    $net=$gross-$discount+$charges;
    $advance = 0;
    if ($snapshot) {
        $basisPoints = (int) $snapshot['advance_basis_points'];
        $advance = isset($snapshot['balance_due_days'])
            ? intdiv($net * $basisPoints + 5000, 10000)
            : intdiv(($net - $deposit) * $basisPoints + 5000, 10000) + $deposit;
    }
    return ['has_total'=>$hasTotal,'gross_cents'=>$gross,'discount_cents'=>$discount,'net_cents'=>$net,
        'gross'=>$gross/100,'discount'=>$discount/100,'net'=>$net/100,'charges_cents'=>$charges,'charges'=>$charges/100,
        'deposit_cents'=>$deposit,'deposit'=>$deposit/100,'cleaning'=>$cleaning/100,'electricity'=>$electricity/100,'extras'=>$extras/100,
        'venue_net'=>($gross-$discount)/100,'suggested_advance'=>$advance/100,'suggested_advance_cents'=>$advance,'rate_snapshot'=>$snapshot];
}

function booking_balance_cents(int $netCents, int $penaltyCents, int $paidCents): int
{
    return max(0, $netCents + $penaltyCents - $paidCents);
}

function booking_payment_receipt_number(int $paymentId, string $paidOn): string
{
    $date = new DateTimeImmutable($paidOn, new DateTimeZone('Asia/Kolkata'));
    return 'ANR/' . $date->format('Y') . '/' . str_pad((string) $paymentId, 4, '0', STR_PAD_LEFT);
}

function booking_paid_cents($verifiedTotal): int
{
    $amount = (string) $verifiedTotal;
    return str_starts_with($amount, '-')
        ? -pricing_money_cents(substr($amount, 1), 'verified payment total', 15)
        : pricing_money_cents($amount, 'verified payment total', 15);
}

function booking_penalty_cents(int $bookingId): int
{
    $stmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM event_penalties WHERE booking_id=?');
    $stmt->execute([$bookingId]);
    return pricing_money_cents($stmt->fetchColumn(), 'penalty total', 15);
}

function booking_has_payable_balance(array $booking, int $penaltyCents, int $dueCents): bool
{
    return $booking['booking_status'] !== 'cancelled' && $dueCents >= 100
        && (booking_venue_amount($booking) !== null || $penaltyCents > 0);
}

function sync_booking_payment(int $bookingId): void
{
    $stmt=db()->prepare('SELECT b.proposal_amount,b.discount_type,b.discount_value,b.rate_card_snapshot,p.price AS package_price
        FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=?');
    $stmt->execute([$bookingId]); $booking=$stmt->fetch();
    if (!$booking) throw new RuntimeException('Booking was not found.');
    $price=booking_price_summary($booking);
    $stmt=db()->prepare("SELECT COALESCE(SUM(CASE WHEN entry_type='refund' THEN -amount ELSE amount END),0), COUNT(*) FROM payments WHERE booking_id=? AND verification_status='verified'");
    $stmt->execute([$bookingId]);$paymentSummary=$stmt->fetch(PDO::FETCH_NUM);$paid=booking_paid_cents($paymentSummary[0] ?? 0);
    // Keep the amount used by a verified payment stable when the catalog changes.
    if ((int) ($paymentSummary[1] ?? 0) > 0 && $booking['proposal_amount'] === null && $booking['package_price'] !== null) {
        db()->prepare('UPDATE event_bookings SET proposal_amount=? WHERE id=? AND proposal_amount IS NULL')
            ->execute([$booking['package_price'], $bookingId]);
    }
    $penalties = booking_penalty_cents($bookingId);
    $hasAmount = $price['has_total'] || $price['charges_cents'] > 0 || $penalties > 0;
    $status = $hasAmount && booking_balance_cents($price['net_cents'], $penalties, $paid) === 0
        ? 'paid' : ($paid > 0 ? 'advance_paid' : 'pending');
    db()->prepare('UPDATE event_bookings SET payment_status=? WHERE id=?')->execute([$status,$bookingId]);
    if ($status === 'paid') wallet_award_completed_referral($bookingId);
    if ($paid > 0) {
        db()->prepare("UPDATE event_bookings SET booking_status='confirmed' WHERE id=? AND booking_status='pending' AND event_date>=CURDATE()")->execute([$bookingId]);
    }
}

function sync_booking_lifecycle_statuses(): void
{
    db()->exec("UPDATE event_bookings SET booking_status='event_over' WHERE booking_status NOT IN ('cancelled','event_over') AND event_date < CURDATE()");
    db()->exec("UPDATE event_bookings b SET booking_status='confirmed'
        WHERE b.booking_status='pending' AND b.event_date>=CURDATE() AND
        (SELECT SUM(CASE WHEN p.entry_type='refund' THEN -p.amount ELSE p.amount END)
         FROM payments p WHERE p.booking_id=b.id AND p.verification_status='verified') > 0");
}

function save_booking_pricing(int $bookingId, array $input): array
{
    $stmt=db()->prepare('SELECT b.*,p.price AS package_price FROM event_bookings b LEFT JOIN event_packages p ON p.id=b.package_id WHERE b.id=? FOR UPDATE');$stmt->execute([$bookingId]);$booking=$stmt->fetch();
    if(!$booking)throw new RuntimeException('Booking was not found.');
    $snapshot=decode_booking_rate_snapshot($booking);
    $before=['proposal_amount'=>$booking['proposal_amount'],'discount_type'=>$booking['discount_type']??'none','discount_value'=>$booking['discount_value']??'0','rate_card_snapshot'=>$booking['rate_card_snapshot']??null,'payment_note'=>$booking['proposal_note']??''];
    $type=(string)($input['discount_type'] ?? 'none');
    if (!in_array($type,['none','percent','fixed'],true)) throw new RuntimeException('Please select a valid discount type.');
    $rawTotal=trim((string)($input['proposal_amount'] ?? ''));
    $venueAmount = booking_venue_amount(['proposal_amount' => $rawTotal, 'package_price' => $booking['package_price']]);
    $gross=$venueAmount === null ? null : pricing_money_cents($venueAmount, 'venue amount');
    if ($type !== 'none' && $gross === null) throw new RuntimeException('Enter the venue amount before applying a discount.');
    $value = $type === 'none' ? 0 : pricing_money_cents($input['discount_value'] ?? '', $type === 'percent' ? 'discount percentage' : 'discount amount');
    if ($type === 'percent' && $value > 10000) throw new RuntimeException('Enter a discount percentage from 0% to 100%.');
    if ($type === 'fixed' && $value > $gross) throw new RuntimeException('The discount amount cannot be greater than the venue amount.');
    if (!empty($input['pricing_overrides'])) {
        $overrides = is_string($input['pricing_overrides']) ? json_decode($input['pricing_overrides'], true) : null;
        if (!is_array($overrides)) throw new RuntimeException('The price breakdown could not be read. Refresh Payments and re-enter your changes.');
        $labels = [
            'cleaning' => 'cleaning charge', 'electricity' => 'electricity charge',
            'security_deposit' => 'refundable deposit', 'extras' => 'additional charges',
        ];
        foreach ($labels as $key => $label) {
            if (!array_key_exists($key, $overrides)) continue;
            if (!is_numeric($overrides[$key])) throw new RuntimeException('Enter a valid ' . $label . ' with up to two decimal places.');
            pricing_money_cents($overrides[$key], $label);
        }
    }
    if(($input['apply_rate_card']??'')==='1'){
        if($gross===null)throw new RuntimeException('Please enter the venue amount before saving Rate Card charges.');
        $catalog=$snapshot && empty($input['refresh_rate_card']) ? $snapshot['catalog'] : booking_rate_catalog();
        $selected=$input['extra_charge_keys']??[];$quantities=$input['extra_charge_qty']??[];
        if(!is_array($selected)||!is_array($quantities))throw new RuntimeException('Please select valid extra charges.');
        $meter=booking_electricity_readings($input,$snapshot);
        $snapshot=build_booking_rate_snapshot($catalog,(int)($booking['guests']??0),$meter['units'],$selected,$quantities);
        $snapshot['electricity_meter_start']=$meter['start'];$snapshot['electricity_meter_end']=$meter['end'];
        foreach($snapshot['items']as&$item){if($item['key']==='electricity'){$item['meter_start']=$meter['start'];$item['meter_end']=$meter['end'];}}unset($item);
        $overrides=json_decode((string)($input['pricing_overrides']??''),true);
        if(is_array($overrides)){
            $extraOverride=isset($overrides['extras'])&&is_numeric($overrides['extras'])?pricing_money_cents((string)$overrides['extras'],'additional charges'):null;$extraApplied=false;
            foreach($snapshot['items']as&$item){$key=$item['key'];if($key==='extras')continue;if(isset($overrides[$key])&&is_numeric($overrides[$key]))$item['amount_cents']=pricing_money_cents((string)$overrides[$key],$key.' amount');if($extraOverride!==null&&!in_array($key,['cleaning','electricity','security_deposit'],true)){if(!$extraApplied){$item['amount_cents']=$extraOverride;$extraApplied=true;}else$item['amount_cents']=0;}}
            unset($item);
        }
    }
    // Apply manually edited breakdown values whenever they were submitted,
    // including Save pricing only requests that keep the existing rate snapshot.
    if(($input['apply_rate_card']??'')!=='1' && !empty($input['pricing_overrides'])){
        $overrides=json_decode((string)$input['pricing_overrides'],true);
        if(is_array($snapshot)&&is_array($overrides)){
            $extraOverride=isset($overrides['extras'])&&is_numeric($overrides['extras'])?pricing_money_cents((string)$overrides['extras'],'additional charges'):null;$extraApplied=false;
            foreach($snapshot['items']as&$item){$key=$item['key'];if(isset($overrides[$key])&&is_numeric($overrides[$key]))$item['amount_cents']=pricing_money_cents((string)$overrides[$key],$key.' amount');if($extraOverride!==null&&!in_array($key,['cleaning','electricity','security_deposit'],true)){if(!$extraApplied){$item['amount_cents']=$extraOverride;$extraApplied=true;}else$item['amount_cents']=0;}}
            unset($item);
        }
    }
    $total=$gross===null ? null : number_format($gross/100,2,'.','');
    $encoded=$snapshot?json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null;
    $next=['proposal_amount'=>$total,'discount_type'=>$type,'discount_value'=>number_format($value/100,2,'.',''),'rate_card_snapshot'=>$encoded,'payment_note'=>trim((string)($input['payment_note']??''))];
    $summary=booking_price_summary($next);
    if($summary['net_cents']>999999999999)throw new RuntimeException('Grand total is too large.');
    db()->prepare('UPDATE event_bookings SET proposal_amount=?,discount_type=?,discount_value=?,proposal_note=?,rate_card_snapshot=? WHERE id=?')
        ->execute([$total,$type,$next['discount_value'],$next['payment_note'],$encoded,$bookingId]);
    // Ignore the snapshot timestamp when deciding whether pricing actually changed.
    $oldSnapshot=json_decode((string)$before['rate_card_snapshot'],true);$newSnapshot=$snapshot;
    if(is_array($oldSnapshot))unset($oldSnapshot['saved_at']);if(is_array($newSnapshot))unset($newSnapshot['saved_at']);
    $changed=$oldSnapshot!==$newSnapshot || (string)$before['proposal_amount']!==(string)$total || $before['discount_type']!==$type || (string)$before['discount_value']!==$next['discount_value'] || $before['payment_note']!==$next['payment_note'];
    if($changed)db()->prepare('INSERT INTO booking_pricing_history(booking_id,snapshot,actor) VALUES (?,?,?)')->execute([$bookingId,json_encode(['pricing'=>$next,'totals'=>$summary],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),referral_actor()]);
    return $summary;
}

function ensure_pricing_history_schema(): void
{
    static $ready=false;
    if($ready)return;
    db()->exec("CREATE TABLE IF NOT EXISTS booking_pricing_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, booking_id INT NOT NULL,
        snapshot LONGTEXT NOT NULL, actor VARCHAR(100) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pricing_booking(booking_id,id)
    ) ENGINE=InnoDB");
    $ready=true;
}

function booking_rate_catalog(): array
{
    $settings=rate_card_settings();
    $get=static function(string $key,string $fallback)use($settings):string{return (string)($settings[$key]['setting_value']??$fallback);};
    $catalog=['cleaning_per_guest'=>$get('cleaning_per_guest','10'),'cleaning_minimum'=>$get('cleaning_minimum','500'),
        'security_deposit'=>$get('security_deposit','10000'),'electricity_per_unit'=>$get('electricity_per_unit','19'),
        'advance_percent'=>$get('advance_percent','50'),'balance_due_days'=>$get('balance_due_days','15'),'extras'=>[]];
    $excluded=['cleaning_per_guest','cleaning_minimum','security_deposit','electricity_per_unit','advance_percent','balance_due_days','convenience_fee_percent'];
    foreach($settings as $key=>$setting){
        if(in_array($key,$excluded,true)||str_starts_with($key,'referral_'))continue;
        if(!preg_match('/^(Rs\.?|INR|₹)(?:\s|$)/iu',trim((string)($setting['suffix']??''))))continue;
        $catalog['extras'][$key]=['label'=>(string)$setting['label'],'rate'=>(string)$setting['setting_value'],'suffix'=>(string)$setting['suffix']];
    }
    return $catalog;
}

function decode_booking_rate_snapshot(?array $booking): ?array
{
    $snapshot=json_decode((string)($booking['rate_card_snapshot']??''),true);
    return is_array($snapshot)&&isset($snapshot['catalog'],$snapshot['items'])?$snapshot:null;
}

function rate_line_amount(int $rate,int $quantity): int
{
    if($rate<0||$quantity<0||($rate>0&&$quantity>intdiv(PHP_INT_MAX-50,$rate)))throw new RuntimeException('Charge quantity is too large.');
    return intdiv($rate*$quantity+50,100);
}

function build_booking_rate_snapshot(array $catalog,int $guests,string $units,array $selected,array $quantities): array
{
    if ($guests < 1 || $guests > 100000) throw new RuntimeException('Enter the expected guest count and save Booking Information before saving Rate Card charges.');
    $perGuest=pricing_money_cents($catalog['cleaning_per_guest'],'cleaning rate');
    $minimum=pricing_money_cents($catalog['cleaning_minimum'],'cleaning minimum');
    $deposit=pricing_money_cents($catalog['security_deposit'],'security deposit');
    $electricRate=pricing_money_cents($catalog['electricity_per_unit'],'electricity rate');
    $unitQuantity=pricing_money_cents($units,'electricity units');
    $advance=pricing_money_cents($catalog['advance_percent'],'advance percentage');
    if($advance>10000)throw new RuntimeException('Advance percentage in Rate Card must be between 0 and 100.');
    $cleaning=max(rate_line_amount($perGuest,$guests*100),$minimum);
    $items=[
        ['key'=>'cleaning','label'=>'Cleaning','quantity'=>(string)$guests,'unit_cents'=>$perGuest,'minimum_cents'=>$minimum,'amount_cents'=>$cleaning,'refundable'=>false],
        ['key'=>'security_deposit','label'=>'Refundable security deposit','quantity'=>'1','unit_cents'=>$deposit,'amount_cents'=>$deposit,'refundable'=>true],
        ['key'=>'electricity','label'=>'Electricity','quantity'=>number_format($unitQuantity/100,2,'.',''),'unit_cents'=>$electricRate,'amount_cents'=>rate_line_amount($electricRate,$unitQuantity),'refundable'=>false],
    ];
    foreach(array_unique($selected)as$key){
        if(!is_string($key)||!isset($catalog['extras'][$key]))throw new RuntimeException('An extra charge is no longer in the selected Rate Card. Deselect it or keep the saved rates.');
        $extra=$catalog['extras'][$key];$quantity=pricing_money_cents($quantities[$key]??'1','quantity for '.$extra['label']);
        if($quantity===0)throw new RuntimeException('Please enter a quantity greater than zero for '.$extra['label'].'.');
        $rate=pricing_money_cents($extra['rate'],'rate for '.$extra['label']);
        $items[]=['key'=>$key,'label'=>$extra['label'],'quantity'=>number_format($quantity/100,2,'.',''),'unit_cents'=>$rate,'amount_cents'=>rate_line_amount($rate,$quantity),'refundable'=>false];
    }
    $total=array_sum(array_column($items,'amount_cents'));
    if($total>999999999999)throw new RuntimeException('Combined charges are too large.');
    return ['version'=>1,'saved_at'=>date('Y-m-d H:i:s'),'catalog'=>$catalog,'guest_count'=>$guests,'electricity_units'=>number_format($unitQuantity/100,2,'.',''),'items'=>$items,'advance_basis_points'=>$advance,
        'balance_due_days'=>booking_balance_due_days($catalog['balance_due_days'] ?? rate_setting_value('balance_due_days', 15))];
}
function booking_electricity_readings(array $input,?array $saved): array
{
    $hasFields=array_key_exists('electricity_meter_start',$input)||array_key_exists('electricity_meter_end',$input);
    if(!$hasFields && !isset($saved['electricity_meter_start'],$saved['electricity_meter_end'])){
        return ['units'=>(string)($input['electricity_units']??$saved['electricity_units']??'0'),'start'=>null,'end'=>null];
    }
    $start=trim((string)($hasFields?($input['electricity_meter_start']??''):($saved['electricity_meter_start']??'')));
    $end=trim((string)($hasFields?($input['electricity_meter_end']??''):($saved['electricity_meter_end']??'')));
    if($start===''&&$end===''){
        // Preserve historic manually entered units until readings replace them.
        $legacy=!isset($saved['electricity_meter_start'],$saved['electricity_meter_end']);
        return ['units'=>$legacy?(string)($saved['electricity_units']??'0'):'0','start'=>null,'end'=>null];
    }
    if($start===''||$end==='')throw new RuntimeException('Please enter both starting and ending electricity meter readings.');
    $startValue=pricing_money_cents($start,'starting meter reading');
    $endValue=pricing_money_cents($end,'ending meter reading');
    if($endValue<$startValue)throw new RuntimeException('Ending meter reading must be greater than or equal to the starting reading.');
    return ['units'=>number_format(($endValue-$startValue)/100,2,'.',''),'start'=>number_format($startValue/100,2,'.',''),'end'=>number_format($endValue/100,2,'.','')];
}
