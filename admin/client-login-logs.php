<?php
require_once __DIR__ . '/../includes/admin_layout.php';
$admin = admin_page_start('Client Login Logs', 'client-login-logs', 'Review phone numbers and times for client sign-in attempts.');
if (!db_ready()) {
    echo '<div class="msg err">Database is not available. Client login history cannot be loaded.</div>';
    admin_page_end();
    exit;
}
require_once __DIR__ . '/../includes/client_auth.php';
ensure_client_auth_schema();
$search = trim((string) ($_GET['phone'] ?? ''));
$where = '';
$params = [];
if ($search !== '') { $where = 'WHERE phone LIKE ?'; $params[] = '%' . preg_replace('/\D+/', '', $search) . '%'; }
$stmt = db()->prepare("SELECT phone,result,attempted_at FROM client_login_logs $where ORDER BY attempted_at DESC,id DESC LIMIT 250");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$labels = ['otp_sent'=>'Setup SMS sent','login_success'=>'Signed in','login_failed'=>'Sign-in rejected','not_registered'=>'No booking found','otp_error'=>'SMS error','rate_limited'=>'Rate limited'];
?>
<?php show_flash(); ?>
<section class="card">
  <?php admin_search_form('client-login-logs.php', 'Search mobile number', $search, name: 'phone', inputMode: 'numeric'); ?>
  <div class="table-wrap"><table><thead><tr><th class="admin-serial-heading" scope="col">Sl. No.</th><th>Phone number</th><th>Activity</th><th>Date and time</th></tr></thead><tbody>
    <?php foreach($rows as $index => $row): ?><tr><td class="admin-row-number"><?php echo $index + 1; ?></td><td><a href="tel:<?php echo h($row['phone']); ?>"><?php echo h($row['phone']); ?></a></td><td><?php echo h($labels[$row['result']] ?? $row['result']); ?></td><td><?php echo h((new DateTimeImmutable($row['attempted_at']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A')); ?> IST</td></tr><?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="4">No client login activity found.</td></tr><?php endif; ?>
  </tbody></table></div><p class="form-note">Showing the latest <?php echo count($rows); ?> records.</p>
</section>
<?php admin_page_end(); ?>
