<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_staff('reviews');

if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['google_action'])){
    require_admin();
    try{
        require_referral_csrf();
        if($_POST['google_action']==='save'){
            save_google_reviews_settings($_POST);
            set_flash('ok','Google Maps connection saved. Select Test connection to check the reviews.');
        }elseif($_POST['google_action']==='test'){
            if(!google_reviews_configured())throw new RuntimeException('Add your Google API key and Place ID first.');
            $result=google_reviews_data();
            if($result['error']!=='')throw new RuntimeException($result['error']);
            set_flash('ok','Google Maps connected. '.count($result['reviews']).' review excerpts are available for display.');
        }else throw new RuntimeException('Unknown Google connection action.');
    }catch(Throwable $e){set_flash('error',$e instanceof RuntimeException ? $e->getMessage() : 'Google connection could not be updated.');}
    redirect('reviews.php');
}

$ready = db_ready();
if ($ready) ensure_booking_review_schema();
$search = trim($_GET['q'] ?? '');
$status = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'pending', 'published', 'hidden'], true)) {
    $status = 'all';
}

function review_rows(string $search, string $status): array
{
    if (!db_ready()) {
        return [];
    }

    $whereParts = [];
    $params = [];
    if ($status !== 'all') {
        $whereParts[] = 'r.status = ?';
        $params[] = $status;
    }
    if ($search !== '') {
        $whereParts[] = '(r.client_name LIKE ? OR r.event_type LIKE ? OR r.review_text LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $where = $whereParts ? 'WHERE ' . implode(' AND ', $whereParts) : '';
    $stmt = db()->prepare("SELECT r.*,b.booking_reference,b.id AS linked_booking_id FROM reviews r LEFT JOIN event_bookings b ON b.id=r.booking_id $where ORDER BY r.created_at DESC,r.id DESC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function render_review_rows(array $reviews, string $search, string $status): string
{
    ob_start();
    foreach ($reviews as $rowIndex => $review):
        $back = 'reviews.php?status=' . rawurlencode($status) . ($search !== '' ? '&q=' . rawurlencode($search) : '');
        ?>
        <tr><td class="admin-row-number"><?php echo $rowIndex + 1; ?></td>
          <td>
            <input form="reviewsBulkForm" name="reviews[<?php echo (int) $review['id']; ?>][client_name]" required value="<?php echo h($review['client_name']); ?>" placeholder="Client name">
          </td>
          <td><?php if(!empty($review['linked_booking_id'])): ?><a href="<?php echo h(app_url('booking-form.php','admin')); ?>?id=<?php echo (int)$review['linked_booking_id']; ?>#payments"><?php echo h($review['booking_reference'] ?: ('#'.$review['linked_booking_id'])); ?></a><?php else: ?><span class="muted-text">—</span><?php endif; ?></td>
          <td><input form="reviewsBulkForm" name="reviews[<?php echo (int) $review['id']; ?>][event_type]" value="<?php echo h($review['event_type']); ?>" placeholder="Wedding"></td>
          <td><input form="reviewsBulkForm" type="number" min="1" max="5" name="reviews[<?php echo (int) $review['id']; ?>][rating]" value="<?php echo h((string) (int) $review['rating']); ?>"></td>
          <td><textarea form="reviewsBulkForm" name="reviews[<?php echo (int) $review['id']; ?>][review_text]" rows="3" required><?php echo h($review['review_text']); ?></textarea></td>
          <td><select form="reviewsBulkForm" name="reviews[<?php echo (int) $review['id']; ?>][status]"><option value="pending" <?php echo $review['status'] === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="published" <?php echo $review['status'] === 'published' ? 'selected' : ''; ?>>Published</option><option value="hidden" <?php echo $review['status'] === 'hidden' ? 'selected' : ''; ?>>Hidden</option></select></td>
          <td><span class="muted-text">Edit above</span></td>
          <td>
            <form method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>" onsubmit="return confirm('Delete this review?');">
              <input type="hidden" name="action" value="delete_review">
              <input type="hidden" name="back" value="<?php echo h(app_url($back, 'admin')); ?>">
              <input type="hidden" name="review_id" value="<?php echo (int) $review['id']; ?>">
              <button class="icon-btn delete-icon" type="submit" aria-label="Delete review" title="Delete review"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
            </form>
          </td>
        </tr>
    <?php endforeach;
    if (!$reviews): ?>
      <tr><td colspan="9">No reviews found. Add Review is at the top of this page.</td></tr>
    <?php endif;
    return admin_csrf_forms(ob_get_clean());
}

$reviews = $ready ? review_rows($search, $status) : [];

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'html' => render_review_rows($reviews, $search, $status),
        'count' => count($reviews),
    ]);
    exit;
}

admin_page_start('Reviews', 'reviews', 'Manage and publish customer reviews.');
?>
<?php show_flash(); ?>
<?php if (!$ready): ?><div class="msg err">Database is not ready. Import database.sql first.</div><?php endif; ?>
<?php if (admin_user()): ?><details class="card add-panel" id="google-connection"<?php echo !google_reviews_configured() ? ' open' : ''; ?>>
  <summary>Google Maps connection &middot; <?php echo google_reviews_configured() ? 'Key saved' : 'Setup needed'; ?></summary>
  <form class="form-grid" method="POST">
    <input type="hidden" name="google_action" value="save">
    <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
    <p class="full">Public reviews come from Google Maps. Places API (New) returns up to five reviews, even when Maps shows a higher total. Fetching every review requires a separate owner-authorized Google Business Profile connection. Website reviews below remain available for internal management.</p>
    <label>Google API key<input type="password" name="api_key" autocomplete="new-password" <?php echo !google_reviews_configured() ? 'required' : ''; ?> placeholder="<?php echo google_reviews_configured() ? 'Leave blank to keep the saved key' : 'Please enter Google API key'; ?>"><span class="hint">The saved key is kept private and is never displayed here.</span></label>
    <label>Google Place ID<input name="place_id" required value="<?php echo h(GOOGLE_PLACE_ID); ?>" placeholder="Please enter Google Place ID"></label>
    <p class="full"><a href="https://developers.google.com/maps/documentation/places/web-service/get-api-key" target="_blank" rel="noopener">Create an API key</a> with Places API (New) enabled and billing linked. Restrict it to Places API (New) and your hosting server's outbound IP address. Use the <a href="https://developers.google.com/maps/documentation/places/web-service/place-id" target="_blank" rel="noopener">Place ID finder</a> for Anantha Event Lawns. Google supplies a limited selection of reviews; all reviews remain accessible on Maps.</p>
    <button class="btn gold" type="submit">Save Google connection</button>
  </form>
  <form method="POST" style="padding-top:0">
    <input type="hidden" name="google_action" value="test">
    <input type="hidden" name="csrf_token" value="<?php echo h(referral_csrf_token()); ?>">
    <button class="btn" type="submit">Test connection</button>
  </form>
</details>
<?php endif; ?>

<?php if (staff_control_available('reviews', 'add')): ?><details class="card add-panel package-add-panel" id="add-review">
  <summary>Add Review</summary>
  <form class="form-grid" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>">
    <input type="hidden" name="action" value="save_review">
    <input type="hidden" name="back" value="<?php echo h(app_url('reviews.php', 'admin')); ?>">
    <label>Client<input name="client_name" required placeholder="Client name"></label>
    <label>Event<input name="event_type" placeholder="Wedding"></label>
    <label>Rating<input type="number" min="1" max="5" value="5" name="rating"></label>
    <label>Status<select name="status"><option value="published">Published</option><option value="pending">Pending</option><option value="hidden">Hidden</option></select></label>
    <label class="full">Review<textarea name="review_text" required rows="3" placeholder="Write the review text"></textarea></label>
    <button class="btn gold">Save Review</button>
  </form>
</details>
<?php endif; ?>

<section class="card">
  <div class="package-toolbar">
    <?php admin_search_form('reviews.php', 'Search reviews', $search, ['status' => $status], id: 'reviewSearch', results: 'reviewTableBody', bulk: 'reviewsBulkForm'); ?>
    <div style="display:flex;gap:8px;align-items:center"><?php if (staff_control_available('reviews', 'add')): ?><a class="btn gold" href="#add-review">Add Review</a><?php endif; ?><span data-search-bulk-action="reviewsBulkForm"<?php echo $reviews ? '' : ' hidden'; ?>><button form="reviewsBulkForm" class="btn gold" type="submit">Update All</button></span></div>
  </div>
  <div class="filters review-filters">
    <?php foreach (['all'=>'All reviews','pending'=>'Pending','published'=>'Published','hidden'=>'Hidden'] as $key => $label): ?>
      <a class="<?php echo $status === $key ? 'on' : ''; ?>" href="?status=<?php echo h($key); ?><?php echo $search !== '' ? '&q=' . h(rawurlencode($search)) : ''; ?>" data-status="<?php echo h($key); ?>"><?php echo h($label); ?></a>
    <?php endforeach; ?>
  </div>
  <div class="table-wrap" role="region" aria-label="Reviews table" tabindex="0">
    <form id="reviewsBulkForm" method="POST" action="<?php echo h(app_url('actions.php', 'admin')); ?>"><input type="hidden" name="action" value="save_reviews_bulk"><input type="hidden" name="back" value="<?php echo h(app_url('reviews.php?status=' . rawurlencode($status) . ($search !== '' ? '&q=' . rawurlencode($search) : ''), 'admin')); ?>"></form>
    <table class="reviews-table">
      <thead>
        <tr>
          <th class="admin-serial-heading" scope="col">Sl. No.</th>
          <th>Client</th>
          <th>Booking</th>
          <th>Event</th>
          <th>Rating</th>
          <th>Review</th>
          <th>Status</th>
          <th>Update</th>
          <th>Delete</th>
        </tr>
      </thead>
      <tbody id="reviewTableBody">
        <?php echo render_review_rows($reviews, $search, $status); ?>
      </tbody>
    </table>
  </div>
</section>


<?php admin_page_end(); ?>
