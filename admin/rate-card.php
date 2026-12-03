<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_staff('rate-card');

$ready = db_ready();
if ($ready) {
    ensure_rate_card_schema();
}

$search = trim($_GET['q'] ?? '');

function rate_input_value($value): string
{
    $number = (float) $value;
    return floor($number) === $number ? (string) (int) $number : number_format($number, 2, '.', '');
}

function rate_setting_preview(array $setting): string
{
    $value = (float) ($setting['setting_value'] ?? 0);
    $suffix = trim((string) ($setting['suffix'] ?? ''));
    if ($suffix === 'Rs') {
        return 'Rs ' . number_format($value, floor($value) === $value ? 0 : 2);
    }
    return trim(rate_input_value($value) . ' ' . $suffix);
}

function rate_card_rows(string $search): array
{
    if (!db_ready()) {
        return [];
    }

    $params = [];
    $where = '';
    if ($search !== '') {
        $where = 'WHERE label LIKE ? OR suffix LIKE ? OR setting_key LIKE ?';
        $params = ['%' . $search . '%', '%' . $search . '%', '%' . $search . '%'];
    }

    $stmt = db()->prepare("SELECT * FROM rate_card_settings $where ORDER BY display_order ASC, label ASC, setting_key ASC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function render_rate_card_rows(array $settings, string $search): string
{
    ob_start();
    $number = 0;
    foreach ($settings as $setting):
        $back = 'rate-card.php' . ($search !== '' ? '?q=' . rawurlencode($search) : '');
        $fieldPrefix = 'settings[' . (string) $setting['setting_key'] . ']';
        ?>
        <?php $isCompletionReward = $setting['setting_key'] === 'referral_bonus_amount'; ?>
        <tr data-reorder-row<?= $isCompletionReward ? ' id="referral-completion-reward"' : '' ?>>
          <td>
            <div class="reorder-position">
              <span data-row-position><?php echo ++$number; ?></span>
              <button class="package-grip" type="button" draggable="true" data-reorder-grip aria-label="Reorder <?php echo h($setting['label']); ?>" aria-describedby="rateReorderHelp"></button>
            </div>
          </td>
          <td>
            <input form="rateBulkForm" name="<?php echo h($fieldPrefix); ?>[label]" data-reorder-label required value="<?php echo h($setting['label']); ?>">
            <?php if ($isCompletionReward): ?>
              <p class="form-note rate-rule-help" id="referralCompletionRewardHelp">Credits the code owner’s wallet once the referred booking is completed and paid in full with verified payments. A new rate applies to referrals added after it is saved.</p>
            <?php elseif ($setting['setting_key'] === 'advance_percent'): ?>
              <p class="form-note rate-rule-help">Percentage of the booking total requested as the first instalment.</p>
            <?php elseif ($setting['setting_key'] === 'balance_due_days'): ?>
              <p class="form-note rate-rule-help">Days before the event when the remaining balance is due and the email reminder becomes eligible.</p>
            <?php elseif ($setting['setting_key'] === 'convenience_fee_percent'): ?>
              <p class="form-note rate-rule-help">Added when the entire outstanding balance is paid through Razorpay. Enter 2.5 for 2.5%, or 0 to disable the fee.</p>
            <?php endif; ?>
          </td>
          <td><input form="rateBulkForm" name="<?php echo h($fieldPrefix); ?>[setting_value]" type="text" inputmode="decimal" pattern="^\d+(\.\d{1,2})?$" value="<?php echo h(rate_input_value($setting['setting_value'])); ?>" aria-label="<?= $isCompletionReward ? 'Referral completion reward amount' : 'Amount' ?>"<?= $isCompletionReward ? ' aria-describedby="referralCompletionRewardHelp"' : '' ?> autocomplete="off" required></td>
          <td><input form="rateBulkForm" name="<?php echo h($fieldPrefix); ?>[suffix]" value="<?php echo h($setting['suffix'] ?? ''); ?>" placeholder="Rs, guests, hours"></td>
          <td><strong><?php echo h(rate_setting_preview($setting)); ?></strong></td>
          <td>
            <form method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>" onsubmit="return confirm('Delete this rule rate?');">
              <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
              <input type="hidden" name="action" value="delete_rate_setting">
              <input type="hidden" name="back" value="<?php echo h(app_url($back, 'admin')); ?>">
              <input type="hidden" name="setting_key" value="<?php echo h($setting['setting_key']); ?>">
              <button class="icon-btn delete-icon" type="submit" aria-label="Delete <?php echo h($setting['label']); ?>" title="Delete <?php echo h($setting['label']); ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
          </td>
        </tr>
    <?php endforeach;
    if (!$settings): ?>
      <tr><td colspan="6">No venue rule rates found. Add Rule Rate is at the top of this page.</td></tr>
    <?php endif;
    return admin_csrf_forms(ob_get_clean());
}

$settings = $ready ? rate_card_rows($search) : [];

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'html' => render_rate_card_rows($settings, $search),
        'count' => count($settings),
    ]);
    exit;
}

admin_page_start('Rate Card', 'rate-card', 'Manage venue rates and fees.');
?>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql first.</div><?php endif; ?>

<?php if (staff_control_available('rate-card', 'add')): ?><details class="card add-panel package-add-panel" id="add-rule-rate">
  <summary>Add Rule Rate</summary>
  <form class="form-grid" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
    <input type="hidden" name="action" value="save_rate_setting">
    <input type="hidden" name="back" value="<?php echo h(app_url('rate-card.php', 'admin')); ?>">
    <label>Rule name<input name="label" required placeholder="Late checkout per hour"></label>
    <label>Amount<input name="setting_value" type="text" inputmode="decimal" pattern="^\d+(\.\d{1,2})?$" autocomplete="off" required placeholder="5000"></label>
    <label>Suffix<input name="suffix" placeholder="Rs, guests, hours"></label>
    <button class="btn gold">Save Rule Rate</button>
  </form>
</details>
<?php endif; ?>

<section class="card">
  <p class="form-note">In Booking → Payments, cleaning is calculated from guest count and the minimum cleaning charge; the refundable deposit and electricity units are added to the total. Other monetary rates can be selected as extra charges. Saved bookings retain their rates until admin chooses the latest Rate Card.</p>
  <div class="package-toolbar">
    <?php admin_search_form('rate-card.php', 'Search rates', $search, results: 'rateTableBody', bulk: 'rateBulkForm'); ?>
    <div style="display:flex;gap:8px;align-items:center"><?php if (staff_control_available('rate-card', 'add')): ?><a class="btn gold" href="#add-rule-rate">Add Rule Rate</a><?php endif; ?><span data-search-bulk-action="rateBulkForm"<?php echo $settings ? '' : ' hidden'; ?>><button form="rateBulkForm" class="btn gold" type="submit">Update All</button></span></div>
  </div>
  <p class="form-note" id="rateReorderHelp">Drag a row by its handle or focus the handle and press Up or Down. Select Update All to save the order.</p>
  <p class="form-note" id="rateReorderStatus" role="status"></p>
  <div class="table-wrap" role="region" aria-label="Rate card table" tabindex="0">
    <form id="rateBulkForm" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
      <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
      <input type="hidden" name="action" value="save_rate_settings_bulk">
      <input type="hidden" name="list_reordered" value="0">
      <input type="hidden" name="back" value="<?php echo h(app_url('rate-card.php' . ($search !== '' ? '?q=' . rawurlencode($search) : ''), 'admin')); ?>">
    </form>
    <table class="rate-rule-table admin-reorder-table" data-reorder-form="rateBulkForm" data-reorder-status="rateReorderStatus">
      <thead>
        <tr>
          <th scope="col">Sl. No.</th>
          <th>Rule</th>
          <th>Value</th>
          <th>Suffix</th>
          <th>Preview</th>
          <th>Delete</th>
        </tr>
      </thead>
      <tbody id="rateTableBody">
        <?php echo render_rate_card_rows($settings, $search); ?>
      </tbody>
    </table>
  </div>
</section>


<?php admin_page_end(); ?>
