<?php
require_once __DIR__ . '/includes/config.php';
ensure_booking_review_schema();
$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$workflow = null;
$booking = null;
$message = '';
$error = '';
if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    $error = 'This review link is invalid. Please contact Anantha for a new link.';
} else {
    $stmt = db()->prepare('SELECT w.*,b.client_name,b.event_type,b.event_date,b.booking_status,b.booking_reference FROM booking_review_workflows w JOIN event_bookings b ON b.id=w.booking_id WHERE w.review_token=?');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row || $row['booking_status'] !== 'event_over') $error = 'This review link is unavailable. Reviews open after the event is completed.';
    else { $workflow = $row; $booking = $row; }
}
if ($workflow && !empty($workflow['submitted_at'])) $message = 'Thank you. Your review has already been received and is awaiting approval.';
if ($workflow && !$message && !$error && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $text = trim(strip_tags((string) ($_POST['review_text'] ?? '')));
    $rating = max(1, min(5, (int) ($_POST['rating'] ?? 5)));
    if (mb_strlen($text) < 8) $error = 'Please write at least a few words about your experience.';
    else {
        try {
            db()->beginTransaction();
            $lock = db()->prepare('SELECT submitted_at FROM booking_review_workflows WHERE booking_id=? FOR UPDATE');
            $lock->execute([(int) $workflow['booking_id']]);
            if ($lock->fetchColumn()) throw new RuntimeException('A review has already been submitted for this booking.');
            $insert = db()->prepare("INSERT INTO reviews(booking_id,client_name,event_type,rating,review_text,status,created_by) VALUES(?,?,?,?,?,'pending','public')");
            $insert->execute([(int) $workflow['booking_id'], $booking['client_name'], $booking['event_type'], $rating, $text]);
            $reviewId = (int) db()->lastInsertId();
            db()->prepare('UPDATE booking_review_workflows SET review_id=?,submitted_at=NOW() WHERE booking_id=?')->execute([$reviewId, (int) $workflow['booking_id']]);
            db()->commit();
            notify_public_review($reviewId, (string) $booking['client_name'], $rating);
            $message = 'Thank you. Your review has been sent to the Anantha team and is awaiting approval.';
            $workflow['submitted_at'] = date('Y-m-d H:i:s');
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'Your review could not be saved. Please try again.';
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Share your Anantha review</title><?php include __DIR__ . '/includes/brand_icons.php'; ?><style>
:root{font-family:Inter,Arial,sans-serif;color:#20382d;background:#f4f3ed}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:22px;background:linear-gradient(140deg,#eef3ec,#f8f4e9)}main{width:min(100%,560px);background:#fff;border:1px solid #e3e8df;border-radius:16px;padding:30px;box-shadow:0 22px 60px -42px #173c3066}h1{margin:4px 0 8px;font-size:26px;color:#173c30}.eyebrow{font-size:11px;letter-spacing:.14em;font-weight:800;color:#a87930;text-transform:uppercase}.sub{margin:0 0 22px;color:#69766d;line-height:1.55}.details{padding:12px 14px;background:#f7f8f3;border-radius:9px;margin-bottom:20px;font-size:13px;line-height:1.6}.rating{display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:6px}.rating input{position:absolute;opacity:0}.rating label{cursor:pointer;font-size:32px;color:#c5c9bf}.rating label:hover,.rating label:hover~label,.rating input:checked~label{color:#d9a050}label.field{display:block;margin:16px 0 7px;font-size:13px;font-weight:700}textarea{width:100%;min-height:140px;padding:12px;border:1px solid #dce3d9;border-radius:9px;font:inherit;resize:vertical}button{margin-top:16px;border:0;border-radius:8px;background:#173c30;color:#fff;padding:12px 18px;font:700 14px inherit;cursor:pointer}.message{padding:12px;border-radius:8px;background:#e6f4eb;color:#225d3b;line-height:1.5}.error{background:#fff0ed;color:#993d32}.muted{color:#718075;font-size:12px}
.review-brand{display:flex;align-items:center;gap:9px;margin-bottom:8px}.review-brand img{display:block;width:32px;height:32px;padding:3px;border-radius:7px;background:#173c30;object-fit:contain}
</style></head><body><main><div class="review-brand"><img src="<?php echo h(app_url('assets/anantha-lotus.png')); ?>" width="288" height="282" alt=""><span class="eyebrow">Anantha Event Lawns</span></div><h1>How was your celebration?</h1>
<?php if ($booking): ?><p class="sub">We hope you had a wonderful event. Share a few words with our team.</p><div class="details"><strong><?php echo h($booking['client_name']); ?></strong><br><?php echo h($booking['event_type'] ?: 'Event'); ?> &middot; <?php echo h(date('d M Y', strtotime($booking['event_date']))); ?><br>Booking <?php echo h($booking['booking_reference'] ?: ('#' . (int) $booking['booking_id'])); ?></div><?php endif; ?>
<?php if ($message): ?><div class="message"><?php echo h($message); ?></div><?php elseif ($error && !$booking): ?><div class="message error"><?php echo h($error); ?></div><?php else: ?>
<?php if ($error): ?><div class="message error"><?php echo h($error); ?></div><?php endif; ?>
<?php if (empty($workflow['submitted_at'])): ?><form method="post"><input type="hidden" name="token" value="<?php echo h($token); ?>"><label class="field">Your rating</label><div class="rating" aria-label="Choose a rating from 1 to 5"><?php for ($score=1;$score<=5;$score++): ?><input id="rating-<?php echo $score; ?>" type="radio" name="rating" value="<?php echo $score; ?>" <?php echo $score===5?'checked':''; ?>><label for="rating-<?php echo $score; ?>" title="<?php echo $score; ?> stars">★</label><?php endfor; ?></div><label class="field" for="reviewText">Your review</label><textarea id="reviewText" name="review_text" required minlength="8" maxlength="3000" placeholder="Tell us what you enjoyed about your event..."><?php echo h((string)($_POST['review_text']??'')); ?></textarea><p class="muted">Your review will be checked by our team before appearing publicly.</p><button type="submit">Submit review</button></form><?php endif; ?>
<?php endif; ?></main></body></html>
