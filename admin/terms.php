<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_staff('terms');

$ready = db_ready();
if ($ready) {
    ensure_terms_schema();
}

$search = trim($_GET['q'] ?? '');

function term_rows(string $search): array
{
    if (!db_ready()) {
        return [];
    }

    $where = '';
    $params = [];
    if ($search !== '') {
        $where = 'WHERE title LIKE ? OR term_text LIKE ?';
        $params = ['%' . $search . '%', '%' . $search . '%'];
    }

    $stmt = db()->prepare("SELECT * FROM site_terms $where ORDER BY display_order ASC, id ASC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function render_term_rows(array $terms, string $search): string
{
    ob_start();
    foreach ($terms as $rowIndex => $term):
        $back = 'terms.php' . ($search !== '' ? '?q=' . rawurlencode($search) : '');
        $fieldPrefix = 'terms[' . (int) $term['id'] . ']';
        ?>
        <tr data-reorder-row>
          <td>
            <div class="reorder-position">
              <span data-row-position><?php echo $rowIndex + 1; ?></span>
              <button class="package-grip" type="button" draggable="true" data-reorder-grip aria-label="Reorder <?php echo h($term['title']); ?>" aria-describedby="termReorderHelp"></button>
            </div>
          </td>
          <td>
            <input form="termsBulkForm" name="<?php echo h($fieldPrefix); ?>[title]" data-reorder-label required value="<?php echo h($term['title']); ?>">
          </td>
          <td><textarea form="termsBulkForm" name="<?php echo h($fieldPrefix); ?>[term_text]" rows="3" required><?php echo h($term['term_text']); ?></textarea></td>
	          <td><label class="check-label" title="Booking check"><input form="termsBulkForm" type="checkbox" name="<?php echo h($fieldPrefix); ?>[is_booking_required]" aria-label="Booking check" <?php echo (int) ($term['is_booking_required'] ?? 0) === 1 ? 'checked' : ''; ?>></label></td>
	          <td><label class="check-label"><input form="termsBulkForm" type="checkbox" name="<?php echo h($fieldPrefix); ?>[is_active]" <?php echo (int) $term['is_active'] === 1 ? 'checked' : ''; ?>> Active</label></td>
          <td>
            <form method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>" onsubmit="return confirm('Delete this term?');">
              <input type="hidden" name="action" value="delete_term">
              <input type="hidden" name="back" value="<?php echo h(app_url($back, 'admin')); ?>">
              <input type="hidden" name="term_id" value="<?php echo (int) $term['id']; ?>">
              <button class="icon-btn delete-icon" type="submit" aria-label="Delete term" title="Delete term"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
          </td>
        </tr>
    <?php endforeach;
    if (!$terms): ?>
	      <tr><td colspan="6">No terms found. Use Add Terms to create one.</td></tr>
    <?php endif;
    return admin_csrf_forms(ob_get_clean());
}

$terms = $ready ? term_rows($search) : [];

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'html' => render_term_rows($terms, $search),
        'count' => count($terms),
    ]);
    exit;
}

admin_page_start('Terms & Conditions', 'terms', 'Manage venue terms and mark up to three for the enquiry form.', static function (): void {
    ?><a class="admin-screen-button" href="<?php echo h(app_url('../terms.php', 'admin')); ?>" target="_blank">View Public Page</a><?php
});
?>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql first.</div><?php endif; ?>

<?php if (staff_control_available('terms', 'add')): ?><details class="card add-panel package-add-panel" id="add-term" hidden>
  <summary>Add Terms</summary>
  <form class="form-grid" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
    <input type="hidden" name="action" value="save_term">
    <input type="hidden" name="back" value="<?php echo h(app_url('terms.php', 'admin')); ?>">
	    <label>Title<input name="title" required placeholder="Cancellation"></label>
	    <label class="check-label"><input type="checkbox" name="is_booking_required"> Booking check</label>
	    <label class="check-label"><input type="checkbox" name="is_active" checked> Active</label>
    <label class="full">Terms text<textarea name="term_text" rows="4" required placeholder="Write the full condition here"></textarea></label>
    <button class="btn gold">Save Terms</button>
    <button class="btn" type="button" id="closeTermPanel">Close</button>
  </form>
</details>
<?php endif; ?>

<section class="card">
  <div class="package-toolbar" id="termsToolbar">
    <?php admin_search_form('terms.php', 'Search terms', $search, results: 'termTableBody', bulk: 'termsBulkForm'); ?>
    <div style="display:flex;gap:8px;align-items:center"><?php if (staff_control_available('terms', 'add')): ?><a class="btn gold" href="#add-term" id="showTermPanel">Add Terms</a><?php endif; ?><span data-search-bulk-action="termsBulkForm"<?php echo $terms ? '' : ' hidden'; ?>><button form="termsBulkForm" class="btn gold" type="submit">Update All</button></span></div>
  </div>
  <p class="form-note" id="termReorderHelp">Drag a row by its handle or focus the handle and press Up or Down. Select Update All to save the order.</p>
  <p class="form-note" id="termReorderStatus" role="status"></p>
  <div class="table-wrap" role="region" aria-label="Terms table" tabindex="0">
    <form id="termsBulkForm" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
      <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
      <input type="hidden" name="action" value="save_terms_bulk">
      <input type="hidden" name="list_reordered" value="0">
      <input type="hidden" name="back" value="<?php echo h(app_url('terms.php' . ($search !== '' ? '?q=' . rawurlencode($search) : ''), 'admin')); ?>">
    </form>
    <table class="terms-table admin-reorder-table" data-reorder-form="termsBulkForm" data-reorder-status="termReorderStatus">
      <thead>
        <tr>
          <th scope="col">Sl. No.</th>
          <th>Title</th>
	          <th>Terms text</th>
	          <th>Booking check</th>
	          <th>Status</th>
          <th>Delete</th>
        </tr>
      </thead>
      <tbody id="termTableBody">
        <?php echo render_term_rows($terms, $search); ?>
      </tbody>
    </table>
  </div>
</section>

<script>
  const addTermPanel = document.getElementById('add-term');
  const showTermPanel = document.getElementById('showTermPanel');
  const closeTermPanel = document.getElementById('closeTermPanel');
  const termsToolbar = document.getElementById('termsToolbar');

  showTermPanel.addEventListener('click', (event) => {
    event.preventDefault();
    addTermPanel.hidden = false;
    addTermPanel.open = true;
    addTermPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    const firstField = addTermPanel.querySelector('input[name="title"]');
    if (firstField) setTimeout(() => firstField.focus({ preventScroll: true }), 250);
  });
  closeTermPanel.addEventListener('click', () => {
    addTermPanel.open = false;
    addTermPanel.hidden = true;
    termsToolbar.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
</script>

<?php admin_page_end(); ?>
