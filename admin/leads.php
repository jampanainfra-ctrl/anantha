<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/booking_occasions.php';
admin_page_start('Leads', 'leads', 'Manage leads, update their status, and move confirmed customers into Bookings.', static function (): void {
    if (staff_control_available('leads', 'add')) { ?><a class="admin-screen-button" href="#lead-editor">Add lead</a><?php }
});
$ready = db_ready();
if ($ready) { ensure_leads_schema(); ensure_package_schema(); }
$filter = (string) ($_GET['status'] ?? 'all');
$search = trim((string) ($_GET['q'] ?? ''));
$allowed = ['all','new','contacted','interested','booking_ready','follow_up','converted','rejected'];
if (!in_array($filter, $allowed, true)) $filter = 'all';
$whereParts = [$filter === 'all' ? "l.lead_status<>'converted'" : ($filter === 'follow_up' ? "l.lead_status NOT IN ('converted','rejected') AND l.follow_up_stage<>'done' AND l.follow_up_due_at<=NOW()" : 'l.lead_status=?')];
$params = in_array($filter, ['all','follow_up'], true) ? [] : [$filter];
if ($search !== '') {
    [$sourceCondition, $searchParams] = lead_search_filter($search);
    $whereParts[] = $sourceCondition;
    array_push($params, ...$searchParams);
}
$where = ' WHERE ' . implode(' AND ', $whereParts);
$stmt = $ready ? db()->prepare('SELECT l.*, b.booking_reference FROM leads l LEFT JOIN event_bookings b ON b.id=l.booking_id' . $where . ' ORDER BY l.updated_at DESC, l.id DESC') : null;
if ($stmt) { $stmt->execute($params); $leads = $stmt->fetchAll(); } else $leads = [];
$packages = $ready ? active_packages() : [];
$labels = ['new'=>'New','contacted'=>'Contacted','interested'=>'Interested','booking_ready'=>'Ready for booking','follow_up'=>'Follow-up due','converted'=>'Moved to booking','rejected'=>'Rejected'];
$leadCounts = array_fill_keys(array_keys($labels), 0);
if ($ready) { foreach (db()->query("SELECT lead_status, COUNT(*) AS total FROM leads GROUP BY lead_status")->fetchAll() as $countRow) { if (isset($leadCounts[$countRow['lead_status']])) $leadCounts[$countRow['lead_status']] = (int) $countRow['total']; } }
$leadCounts['follow_up'] = $ready ? (int) db()->query("SELECT COUNT(*) FROM leads WHERE lead_status NOT IN ('converted','rejected') AND follow_up_stage<>'done' AND follow_up_due_at<=NOW()")->fetchColumn() : 0;
$leadCounts['all'] = array_sum(array_intersect_key($leadCounts, array_flip(['new','contacted','interested','booking_ready','rejected'])));
$editId = staff_control_available('leads', 'edit') ? (int) ($_GET['edit'] ?? 0) : 0;
$editLead = null;
if ($ready && $editId > 0) { $editStmt = db()->prepare('SELECT * FROM leads WHERE id=?'); $editStmt->execute([$editId]); $editLead = $editStmt->fetch() ?: null; }
$selectedOccasion = $editLead['event_type'] ?? '';
$occasionOptions = booking_occasion_options($ready, $selectedOccasion);
$leadBackUrl = 'leads.php?status=' . rawurlencode($filter) . ($search !== '' ? '&q=' . rawurlencode($search) : '');
?>
<?php show_flash(); ?>
<?php if (staff_control_available('leads', 'add') && staff_control_available('leads', 'edit')): ?><section class="card lead-import-card">
  <div class="lead-import-heading"><div><h2>Import leads</h2><p class="form-note">Upload an Excel or CSV file with lead contact information and event details.</p></div><span class="lead-import-format">CSV or XLSX · Max 10 MB</span></div>
  <form class="lead-import-form" method="POST" enctype="multipart/form-data" action="<?php echo h(app_url('actions.php','admin')); ?>">
    <input type="hidden" name="action" value="import_leads"><input type="hidden" name="back" value="<?php echo h(app_url('leads.php','admin')); ?>">
    <label>Excel or CSV file<input type="file" name="lead_file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
    <button class="btn gold lead-import-submit" type="submit">Import leads</button>
  </form>
</section>
<?php endif; ?>
<?php if ($editLead || staff_control_available('leads', 'add')): ?><details class="card add-panel" id="lead-editor" <?php echo $editLead ? 'open' : ''; ?>>
  <summary><?php echo $editLead ? 'Edit lead' : 'Add a lead'; ?></summary>
  <form class="form-grid" method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>">
    <input type="hidden" name="action" value="save_lead"><input type="hidden" name="lead_id" value="<?php echo (int) ($editLead['id'] ?? 0); ?>"><input type="hidden" name="back" value="<?php echo h(app_url($leadBackUrl,'admin')); ?>">
    <label>Full name<input name="full_name" value="<?php echo h($editLead['full_name'] ?? ''); ?>" required></label>
    <label>Phone number<input name="phone_number" type="tel" inputmode="numeric" value="<?php echo h($editLead['phone_number'] ?? ''); ?>" required></label>
    <label>Booking email (optional)<input name="email" type="email" maxlength="160" value="<?= h($editLead['email'] ?? '') ?>"></label>
    <label>Where did this lead come from?<input name="lead_source" maxlength="100" value="<?= h($editLead['lead_source'] ?? '') ?>" placeholder="<?= h(lead_source_label($editLead ?? []) ?: 'Instagram, WhatsApp, referral…') ?>"></label>
    <label>Occasion
      <select name="event_type_choice" id="leadOccasion">
        <option value="">Select occasion</option>
        <?php foreach ($occasionOptions as $occasion): ?>
          <option value="<?php echo h($occasion); ?>" <?php echo $selectedOccasion === $occasion ? 'selected' : ''; ?>><?php echo h($occasion); ?></option>
        <?php endforeach; ?>
        <option value="__other__">Other (enter a new occasion)</option>
      </select>
      <input id="leadCustomOccasion" name="event_type_custom" type="text" maxlength="120" aria-label="Custom occasion" placeholder="Enter occasion" style="display:none;margin-top:8px">
      <span class="form-note">New occasions you save appear on the website and in admin.</span>
    </label>
    <label>Preferred event date<input name="preferred_event_date" type="date" value="<?php echo h($editLead['preferred_event_date'] ?? ''); ?>"></label>
    <label>Lead status<select name="lead_status" <?php echo ($editLead['lead_status'] ?? '') === 'converted' ? 'disabled' : ''; ?>><?php foreach (['new','contacted','interested','booking_ready','rejected'] as $status): ?><option value="<?php echo h($status); ?>" <?php echo ($editLead['lead_status'] ?? 'new') === $status ? 'selected' : ''; ?>><?php echo h($labels[$status]); ?></option><?php endforeach; ?></select><?php if (($editLead['lead_status'] ?? '') === 'converted'): ?><small>Converted leads keep their booking status.</small><?php endif; ?></label>
    <label>Next follow-up<select name="follow_up_stage"><?php foreach (['24h'=>'In 24 hours','48h'=>'In 48 hours','1week'=>'In 1 week','done'=>'No more follow-up'] as $stage=>$stageLabel): ?><option value="<?php echo h($stage); ?>" <?php echo ($editLead['follow_up_stage'] ?? '24h') === $stage ? 'selected' : ''; ?>><?php echo h($stageLabel); ?></option><?php endforeach; ?></select></label>
    <div class="full"><button class="btn gold" type="submit"><?php echo $editLead ? 'Save changes' : 'Add lead'; ?></button> <a class="btn" href="<?php echo h(app_url($leadBackUrl,'admin')); ?>">Cancel</a></div>
  </form>
</details>
<?php endif; ?>
<section class="card leads-workspace">
  <div class="leads-toolbar">
    <div class="filters"><?php foreach (['all'=>'All leads'] + $labels as $key => $label): ?><a class="<?php echo $filter === $key ? 'on' : ''; ?>" href="?status=<?php echo h($key); ?><?php echo $search !== '' ? '&q=' . rawurlencode($search) : ''; ?>"><?php echo h($label); ?><span><?php echo (int) ($leadCounts[$key] ?? 0); ?></span></a><?php endforeach; ?></div>
    <?php admin_search_form('leads.php', 'Search leads', $search, ['status' => $filter]); ?>
  </div>
  <div class="table-wrap"><table class="leads-table"><thead><tr><th class="admin-serial-heading" scope="col">Sl. No.</th><th>Lead</th><th>Event</th><th>Lead source</th><th>Lead status</th><th>Follow-up</th><th>Package & booking</th><th>Actions</th></tr></thead><tbody>
  <?php foreach ($leads as $index => $lead): ?>
    <tr><td class="admin-row-number"><?php echo $index + 1; ?></td><td><strong><?php echo h($lead['full_name'] ?: 'No name'); ?></strong><br><a href="tel:<?php echo h($lead['phone_number']); ?>"><?php echo h($lead['phone_number']); ?></a><br><small><?php echo h($lead['created_time'] ?: 'Imported lead'); ?></small></td><td><?php echo h($lead['event_type'] ?: 'Not provided'); ?><br><small><?php echo h($lead['preferred_event_date'] ? date('d M Y', strtotime($lead['preferred_event_date'])) : 'Date not provided'); ?></small></td><td><?= h(lead_source_label($lead) ?: 'Not recorded') ?></td><td><?php if ($lead['lead_status'] === 'converted'): ?><span class="badge confirmed">Moved to <?php echo h($lead['booking_reference']); ?></span><?php else: ?><form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>"><input type="hidden" name="action" value="update_lead_status"><input type="hidden" name="lead_id" value="<?php echo (int) $lead['id']; ?>"><input type="hidden" name="back" value="<?php echo h(app_url($leadBackUrl,'admin')); ?>"><select name="lead_status"><?php foreach (['new','contacted','interested','booking_ready','rejected'] as $status): ?><option value="<?php echo h($status); ?>" <?php echo $lead['lead_status'] === $status ? 'selected' : ''; ?>><?php echo h($labels[$status]); ?></option><?php endforeach; ?></select><button class="btn">Save</button></form><?php endif; ?></td><td><?php if (!in_array($lead['lead_status'], ['converted','rejected'], true)): ?><small><?php echo $lead['follow_up_stage'] === 'done' ? 'Complete' : h($lead['follow_up_stage'] . ' · ' . ($lead['follow_up_due_at'] ? date('d M, H:i', strtotime($lead['follow_up_due_at'])) : 'Not scheduled')); ?></small><form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>"><input type="hidden" name="action" value="update_lead_followup"><input type="hidden" name="lead_id" value="<?php echo (int) $lead['id']; ?>"><input type="hidden" name="back" value="<?php echo h(app_url($leadBackUrl,'admin')); ?>"><select name="follow_up_stage"><?php foreach (['24h'=>'24 hours','48h'=>'48 hours','1week'=>'1 week','done'=>'Complete'] as $stage=>$stageLabel): ?><option value="<?php echo h($stage); ?>" <?php echo $lead['follow_up_stage'] === $stage ? 'selected' : ''; ?>><?php echo h($stageLabel); ?></option><?php endforeach; ?></select><button class="btn">Set next</button></form><?php endif; ?></td><td><?php if ($lead['lead_status'] !== 'converted'): ?><form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>"><input type="hidden" name="action" value="convert_lead_to_booking"><input type="hidden" name="lead_id" value="<?php echo (int) $lead['id']; ?>"><input type="hidden" name="back" value="<?php echo h(app_url($leadBackUrl,'admin')); ?>"><select name="package_id" required><option value="">Select package</option><?php foreach ($packages as $package): ?><option value="<?php echo (int) $package['id']; ?>"><?php echo h($package['package_name']); ?></option><?php endforeach; ?></select><button class="btn gold" <?php echo $lead['lead_status'] !== 'booking_ready' ? 'disabled title="Mark as Ready for booking first"' : ''; ?>>Move to Booking</button></form><?php endif; ?></td><td><?php if (staff_control_available('leads', 'edit')): ?><a class="btn" href="<?php echo h(app_url('leads.php?status=' . rawurlencode($filter) . ($search !== '' ? '&q=' . rawurlencode($search) : '') . '&edit=' . (int) $lead['id'],'admin')); ?>#lead-editor">Edit</a><?php endif; ?><?php if ($lead['lead_status'] !== 'converted'): ?><form method="POST" action="<?php echo h(app_url('actions.php','admin')); ?>" onsubmit="return confirm('Delete this lead? This cannot be undone.');"><input type="hidden" name="action" value="delete_lead"><input type="hidden" name="lead_id" value="<?php echo (int) $lead['id']; ?>"><input type="hidden" name="back" value="<?php echo h(app_url($leadBackUrl,'admin')); ?>"><button class="btn red" type="submit">Delete</button></form><?php else: ?><small>Booking linked</small><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$leads): ?><tr><td colspan="8">No leads found. Add a lead or import an Excel or CSV file.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<script>
(() => {
  const select = document.getElementById('leadOccasion');
  const custom = document.getElementById('leadCustomOccasion');
  if (!select || !custom) return;
  const update = () => { const show = select.value === '__other__'; custom.style.display = show ? '' : 'none'; custom.required = show; if (!show) custom.value = ''; };
  select.addEventListener('change', update);
  update();
})();
</script>
<?php admin_page_end(); ?>
