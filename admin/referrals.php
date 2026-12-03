<?php
require_once __DIR__ . '/../includes/admin_layout.php';
$staff = require_staff('referrals');
$ready = db_ready();
$codes = $logs = [];
$totalLogs = $totalCodes = $duplicateCodes = $duplicateContacts = 0;
$ownerId = max(0,(int)($_GET['member'] ?? 0));
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1,(int)($_GET['page'] ?? 1));
$codePage = max(1,(int)($_GET['codes_page'] ?? 1));
if ($ready) {
    ensure_referral_schema();
    // New bookings created by older integrations receive a separate referral code here.
    if (!isset($staff['permissions'])) {
        foreach (db()->query('SELECT b.id FROM event_bookings b LEFT JOIN referral_codes c ON c.booking_id=b.id WHERE c.id IS NULL')->fetchAll() as $row) member_referral_code((int)$row['id']);
    }
    $where = ['c.active_booking_id IS NOT NULL'];
    $params = [];
    if ($ownerId) { $where[]='c.booking_id=?'; $params[]=$ownerId; }
    if ($search !== '') { $where[]='(c.code LIKE ? OR b.client_name LIKE ? OR b.booking_reference LIKE ?)'; $params=array_merge($params,array_fill(0,3,'%'.$search.'%')); }
    $sqlWhere = implode(' AND ',$where);
    $stmt=db()->prepare("SELECT COUNT(*) FROM referral_codes c JOIN event_bookings b ON b.id=c.booking_id WHERE $sqlWhere");
    $stmt->execute($params); $totalCodes=(int)$stmt->fetchColumn();
    $codePage=min($codePage,max(1,(int)ceil($totalCodes/25)));
    $offset=($codePage-1)*25;
    $stmt=db()->prepare("SELECT c.*,b.client_name,b.booking_reference,b.booking_status FROM referral_codes c JOIN event_bookings b ON b.id=c.booking_id WHERE $sqlWhere ORDER BY c.id DESC LIMIT 25 OFFSET $offset");
    $stmt->execute($params); $codes=$stmt->fetchAll();
    $logWhere=[]; $logParams=[];
    if ($ownerId) { $logWhere[]='l.referrer_booking_id=?'; $logParams[]=$ownerId; }
    if ($search !== '') { $logWhere[]='(c.code LIKE ? OR b.client_name LIKE ? OR l.details LIKE ?)'; $logParams=array_merge($logParams,array_fill(0,3,'%'.$search.'%')); }
    $logSql=$logWhere?' WHERE '.implode(' AND ',$logWhere):'';
    $from=' FROM referral_logs l LEFT JOIN referral_codes c ON c.id=l.code_id LEFT JOIN event_bookings b ON b.id=l.referrer_booking_id';
    $stmt=db()->prepare('SELECT COUNT(*)'.$from.$logSql); $stmt->execute($logParams); $totalLogs=(int)$stmt->fetchColumn();
    $page=min($page,max(1,(int)ceil($totalLogs/50))); $offset=($page-1)*50;
    $stmt=db()->prepare('SELECT l.*,c.code,b.client_name'.$from.$logSql." ORDER BY l.id DESC LIMIT 50 OFFSET $offset");
    $stmt->execute($logParams); $logs=$stmt->fetchAll();
    $duplicateCodes=(int)db()->query('SELECT COUNT(*) FROM (SELECT code FROM referral_codes GROUP BY code HAVING COUNT(*)>1) d')->fetchColumn();
    $duplicateCodes+=(int)db()->query("SELECT COUNT(*) FROM (SELECT booking_reference FROM event_bookings WHERE booking_reference IS NOT NULL AND booking_reference<>'' GROUP BY booking_reference HAVING COUNT(*)>1) d")->fetchColumn();
    $phone=booking_contact_digits_sql('phone'); $wa=booking_contact_digits_sql('whatsapp_number');
    $duplicateContacts=(int)db()->query("SELECT COUNT(*) FROM (SELECT contact FROM (SELECT id,RIGHT($phone,10) AS contact FROM event_bookings UNION SELECT id,RIGHT($wa,10) AS contact FROM event_bookings UNION SELECT id,LOWER(TRIM(email)) AS contact FROM event_bookings) n WHERE contact IS NOT NULL AND contact<>'' GROUP BY contact HAVING COUNT(DISTINCT id)>1) d")->fetchColumn();
}
function referral_page_url(array $changes): string {
    return app_url('admin/referrals.php') . '?' . http_build_query(array_merge($_GET,$changes));
}
admin_page_start('Referrals & Logs','referrals');
$exportUrl = $ready && admin_user() ? admin_export_url('referrals', ['q' => $search, 'member' => $ownerId]) : null;
admin_screen_header('Referrals & logs', 'Manage member codes, set usage rules, and review referral activity.', $exportUrl, 'Download audit logs');
?>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready.</div><?php else: ?>
<div class="referral-tabs" role="tablist" aria-label="Referral sections">
  <button type="button" class="referral-tab" id="referral-settings-tab" role="tab" aria-selected="true" aria-controls="referral-settings"><i class="fa-solid fa-sliders" aria-hidden="true"></i><span>Settings</span></button>
  <button type="button" class="referral-tab" id="member-codes-tab" role="tab" aria-selected="false" aria-controls="member-codes" tabindex="-1"><i class="fa-solid fa-users" aria-hidden="true"></i><span>Member codes</span></button>
  <button type="button" class="referral-tab" id="logs-tab" role="tab" aria-selected="false" aria-controls="logs" tabindex="-1"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><span>Audit logs</span></button>
</div>
<section class="card referral-settings" id="referral-settings" role="tabpanel" aria-labelledby="referral-settings-tab">
  <div class="referral-section-heading"><div><h2>Referral settings</h2><p>Set the defaults for newly issued codes.</p></div><a class="text-link" href="<?= h(app_url('rate-card.php', 'admin')) ?>?q=referral#referral-completion-reward">Referral rewards in Rate Card &nearr;</a></div>
  <div class="settings-layout"><form class="referral-settings-form" method="post" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
    <input type="hidden" name="action" value="save_referral_settings"><input type="hidden" name="back" value="<?php echo h(app_url('referrals.php', 'admin')); ?>"><input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
    <label>Uses allowed per code <span class="required-mark" aria-hidden="true">*</span><input type="number" name="usage_limit" min="1" max="100000" step="1" required value="<?php echo referral_code_usage_limit(); ?>" placeholder="Please enter usage limit"><span class="field-help">Each referred booking counts as one use.</span></label>
    <label>Code validity in days <span class="required-mark" aria-hidden="true">*</span><input type="number" name="eligibility_days" min="0" max="36500" step="1" required value="<?php echo referral_eligibility_days(); ?>" placeholder="Please enter validity in days"><span class="field-help">Enter 0 for no expiry.</span></label>
    <label class="apply-current"><input type="checkbox" name="apply_current" value="1"><span>Update usage limits on current codes too<small>Existing expiry dates stay the same.</small></span></label>
    <div class="settings-save">
      <button type="submit" class="btn referral-save-button"><i class="fa-solid fa-check" aria-hidden="true"></i> Save settings</button>
      <span>Applies to newly issued codes by default.</span>
    </div>
  </form><aside class="settings-guide"><h3>How referral codes work</h3><ul><li>Codes stop working at their usage limit or expiry.</li><li>Cancelled or removed referrals still count toward the usage limit.</li><li>A booking can claim a referral only once.</li><li>Issuing a replacement starts a new validity period and keeps past codes and activity in the audit log.</li></ul></aside></div>
</section>
<section class="card referral-members" id="member-codes" role="tabpanel" aria-labelledby="member-codes-tab" hidden>
  <div class="referral-section-heading"><div><h2>Member referral codes</h2><p>View usage, copy a code, or issue a replacement.</p></div></div>
  <dl class="referral-metrics">
    <div><dt>Member codes</dt><dd><?php echo $totalCodes; ?></dd></div>
    <div class="<?php echo $duplicateCodes ? 'metric-warning' : ''; ?>"><dt>Duplicate codes</dt><dd><?php echo $duplicateCodes; ?></dd></div>
    <div class="<?php echo $duplicateContacts ? 'metric-warning' : ''; ?>"><dt>Shared contacts</dt><dd><?php echo $duplicateContacts; ?></dd></div>
  </dl>
  <?php admin_search_form('referrals.php#member-codes', 'Search member or code', $search, $ownerId ? ['member' => $ownerId] : []); ?>
  <?php if ($ownerId): ?><div class="filter-notice">Showing one member’s codes and audit history. <a href="<?php echo h(app_url('referrals.php', 'admin')); ?>#member-codes">View all members &rarr;</a></div><?php endif; ?>
  <p class="referral-table-hint">Scroll sideways to see all columns.</p><div class="table-wrap" tabindex="0" role="region" aria-label="Member codes table"><table class="referral-codes-table"><thead><tr><th class="admin-serial-heading" scope="col">Sl. No.</th><th>Member</th><th>Current referral code</th><th>Usage</th><th>Expires</th><th>Status</th><th>Action</th></tr></thead><tbody>
  <?php foreach ($codes as $index => $code): $state=referral_code_state($code); $cancelled=$code['booking_status']==='cancelled'; $usagePercent=min(100,(int)round(100*(int)$code['usage_count']/max(1,(int)$code['usage_limit']))); ?>
  <tr><td class="admin-row-number"><?php echo ($codePage - 1) * 25 + $index + 1; ?></td><td><a class="member-name" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int)$code['booking_id']; ?>#referrals"><?php echo h($code['client_name']); ?></a><small class="booking-reference">Booking: <?php echo h($code['booking_reference']); ?></small></td>
  <td>
    <div class="code-value"><code><?php echo h($code['code']); ?></code><button class="copy-code" type="button" data-copy-code="<?php echo h($code['code']); ?>" aria-label="Copy referral code for <?php echo h($code['client_name']); ?>">Copy</button></div>
    <?php if (!$cancelled && $state === 'active'): ?>
      <a class="member-logs" href="<?= h(referral_whatsapp_share_link($code['code'])) ?>" target="_blank" rel="noopener">Share on WhatsApp</a><br>
    <?php endif; ?>
    <a class="member-logs" href="<?php echo h(app_url('referrals.php', 'admin')); ?>?member=<?php echo (int)$code['booking_id']; ?>#logs">View member history &rarr;</a>
  </td>
  <td><div class="usage-value"><strong><?php echo (int)$code['usage_count']; ?></strong><span>/ <?php echo (int)$code['usage_limit']; ?></span></div><div class="usage-track" aria-hidden="true"><span style="width:<?php echo $usagePercent; ?>%"></span></div></td>
  <td class="expiry-cell"><?php echo $code['expires_on'] ? h(date('d M Y',strtotime($code['expires_on']))) : 'No expiry'; ?></td>
  <td><span class="referral-status status-<?php echo $cancelled ? 'cancelled' : h($state); ?>"><?php echo $cancelled ? 'Member cancelled' : h(ucfirst($state)); ?></span></td>
  <td><form method="post" action="<?php echo h(app_url('actions.php', 'admin')); ?>" onsubmit="return confirm('Retire this referral code permanently and issue a new code? Booking references and history stay unchanged.');"><input type="hidden" name="action" value="replace_referral_code"><input type="hidden" name="back" value="<?php echo h(referral_page_url([])); ?>"><input type="hidden" name="booking_id" value="<?php echo (int)$code['booking_id']; ?>"><input type="hidden" name="expected_code_id" value="<?php echo (int)$code['id']; ?>"><input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>"><button class="replace-button" <?php echo $cancelled ? 'disabled' : ''; ?>>Replace code</button></form></td></tr>
  <?php endforeach; ?><?php if (!$codes): ?><tr><td colspan="7"><div class="referral-empty"><strong>No members found</strong><p>Try a different member name or referral code.</p><a href="<?php echo h(app_url('referrals.php', 'admin')); ?>#member-codes">Clear filters</a></div></td></tr><?php endif; ?></tbody></table></div>
  <nav class="referral-pagination" aria-label="Member codes pages"><span>Showing <?php echo $totalCodes ? ($codePage-1)*25+1 : 0; ?>&ndash;<?php echo min($codePage*25,$totalCodes); ?> of <?php echo $totalCodes; ?> members</span><div><span>Page <?php echo $codePage; ?> of <?php echo max(1,(int)ceil($totalCodes/25)); ?></span><?php if ($codePage>1): ?><a aria-label="Previous page" title="Previous page" href="<?php echo h(referral_page_url(['codes_page'=>$codePage-1])); ?>#member-codes">&lsaquo;</a><?php endif; ?><?php if ($codePage*25<$totalCodes): ?><a aria-label="Next page" title="Next page" href="<?php echo h(referral_page_url(['codes_page'=>$codePage+1])); ?>#member-codes">&rsaquo;</a><?php endif; ?></div></nav>
</section>
<section class="card referral-audit" id="logs" role="tabpanel" aria-labelledby="logs-tab" hidden>
  <div class="referral-section-heading"><div><h2>Referral audit logs <span class="section-count"><?php echo $totalLogs; ?></span></h2><p>Review code issuance, replacements, claims, bonus edits, and settings changes.</p></div></div>
  <?php admin_search_form('referrals.php#logs', 'Search referral audit logs', $search, $ownerId ? ['member' => $ownerId] : []); ?>
  <p class="referral-table-hint">Scroll sideways to see all columns.</p><div class="table-wrap" tabindex="0" role="region" aria-label="Audit logs table"><table class="referral-logs-table"><thead><tr><th class="admin-serial-heading" scope="col">Sl. No.</th><th>When</th><th>Activity</th><th>Member / code</th><th>Referred booking</th><th>By</th><th>Details</th></tr></thead><tbody>
  <?php foreach ($logs as $index => $log): ?><tr><td class="admin-row-number"><?php echo ($page - 1) * 50 + $index + 1; ?></td><td><span class="log-date"><?php echo h(date('d M Y',strtotime($log['created_at']))); ?></span><small><?php echo h(date('H:i:s',strtotime($log['created_at']))); ?></small></td><td><span class="audit-action"><?php echo h(ucfirst(str_replace('_',' ',$log['event_type']))); ?></span></td><td><strong><?php echo h($log['client_name'] ?? 'System'); ?></strong><?php if (!empty($log['code'])): ?><code class="log-code"><?php echo h($log['code']); ?></code><?php endif; ?></td><td><?php if ($log['referred_booking_id']): ?><a class="text-link" href="<?php echo h(app_url('booking-form.php', 'admin')); ?>?id=<?php echo (int)$log['referred_booking_id']; ?>#referrals">Booking #<?php echo (int)$log['referred_booking_id']; ?> &nearr;</a><?php else: ?><span class="muted">&mdash;</span><?php endif; ?></td><td><span class="log-actor"><?php echo h($log['actor']); ?></span></td><td class="log-details"><?php echo h($log['details']); ?></td></tr><?php endforeach; ?>
  <?php if (!$logs): ?><tr><td colspan="7"><div class="referral-empty"><strong>No activity found</strong><p>Referral activity will appear here as codes are used or updated.</p></div></td></tr><?php endif; ?></tbody></table></div>
  <nav class="referral-pagination" aria-label="Audit log pages"><span>Showing <?php echo $totalLogs ? ($page-1)*50+1 : 0; ?>&ndash;<?php echo min($page*50,$totalLogs); ?> of <?php echo $totalLogs; ?> entries</span><div><span>Page <?php echo $page; ?> of <?php echo max(1,(int)ceil($totalLogs/50)); ?></span><?php if ($page>1): ?><a aria-label="Previous page" title="Previous page" href="<?php echo h(referral_page_url(['page'=>$page-1])); ?>#logs">&lsaquo;</a><?php endif; ?><?php if ($page*50<$totalLogs): ?><a aria-label="Next page" title="Next page" href="<?php echo h(referral_page_url(['page'=>$page+1])); ?>#logs">&rsaquo;</a><?php endif; ?></div></nav>
  <p class="audit-footnote">Legacy referrals were imported with their original booking references and usage history.</p>
</section>
<p class="copy-feedback" role="status" aria-live="polite"></p>
<script src="<?php echo h(app_url('../assets/admin-referrals.js', 'admin')); ?>" defer></script>
<?php endif; admin_page_end(); ?>
