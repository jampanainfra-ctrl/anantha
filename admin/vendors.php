<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/vendors.php';

$staff = require_staff('vendors');
$canChange = static fn(string $operation): bool => !isset($staff['permissions']) || employee_can_access($staff, 'vendors', $operation);
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

$statuses = vendor_statuses();
$documentLabels = vendor_document_labels();
$documentKinds = [];
$route = app_url('vendors.php', 'admin');
$documentUrl = static fn(int $id, string $kind): string => $route . '?' . http_build_query(['id' => $id, 'document' => $kind]);
if (array_key_exists('document', $_GET)) {
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    if ($method === 'POST') {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $kind = $_GET['document'];
    if (!$id || !is_string($kind) || !isset($documentLabels[$kind])) {
        http_response_code(404);
        exit('Vendor document not found.');
    }
    try {
        ensure_vendor_schema();
        $stmt = db()->prepare('SELECT mime, image_data FROM vendor_documents WHERE vendor_id=? AND kind=?');
        $stmt->execute([$id, $kind]);
        $image = $stmt->fetch();
    } catch (PDOException $e) {
        http_response_code(503);
        error_log('Could not load the vendor document.');
        exit('Vendor document is temporarily unavailable.');
    }
    if (!$image || !in_array($image['mime'], ['image/jpeg', 'image/png'], true)) {
        http_response_code(404);
        exit('Vendor document not found.');
    }
    $extension = $image['mime'] === 'image/png' ? 'png' : 'jpg';
    header('Content-Type: ' . $image['mime']);
    header('Content-Disposition: inline; filename="vendor-' . $kind . '.' . $extension . '"');
    header('Content-Length: ' . strlen($image['image_data']));
    if ($method === 'GET') echo $image['image_data'];
    exit;
}

$query = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 120) : '';
$category = is_string($_GET['category'] ?? null) ? mb_substr(trim($_GET['category']), 0, 100) : '';
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : '';
$filters = array_filter(['q' => $query, 'category' => $category, 'status' => $status], static fn($value) => $value !== '');
$listUrl = $route . ($filters ? '?' . http_build_query($filters) : '');
$vendorUrl = static fn(array $params): string => $route . '?' . http_build_query($params + $filters) . '#vendor-editor';
$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
$showEditor = $editId > 0 || ($_GET['add'] ?? '') === '1';
if ($showEditor && !$canChange($editId > 0 ? 'edit' : 'add')) staff_forbidden();
$editor = ['status' => 'active'];
$error = '';
$vendors = [];
$categories = vendor_categories();
$ready = db_ready();

if ($ready) {
    try {
        ensure_vendor_schema();
        if ($method === 'POST') {
            if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                http_response_code(413);
                $error = 'The upload is too large. Choose smaller images and try again.';
            } else {
                try {
                    require_referral_csrf();
                } catch (RuntimeException $e) {
                    http_response_code(403);
                    $error = $e->getMessage();
                }
            }

            if ($error === '') {
                try {
                    $action = $_POST['action'] ?? '';
                    $id = filter_var($_POST['vendor_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($id === false || ($id === 0 && $action !== 'save')) {
                        throw new InvalidArgumentException('Select a valid vendor.');
                    }
                    $operation = match ($action) {
                        'save' => $id ? 'edit' : 'add',
                        'status' => 'edit',
                        'delete' => 'delete',
                        default => throw new InvalidArgumentException('Select a valid vendor action.'),
                    };
                    if (!$canChange($operation)) staff_forbidden();
                    if ($action === 'save') {
                        $editId = $id;
                        $showEditor = true;
                        $editor = vendor_input($_POST);
                        $remove = is_array($_POST['remove_documents'] ?? null) ? $_POST['remove_documents'] : [];
                        if ($remove && ($id === 0 || !$canChange('delete'))) staff_forbidden();
                        vendor_save($id, $editor, vendor_uploaded_documents($_FILES, $_POST), $remove);
                        set_flash('ok', $id ? 'Vendor details saved.' : 'Vendor added.');
                    } elseif ($action === 'status') {
                        $newStatus = $_POST['status'] ?? '';
                        if (!is_string($newStatus) || !isset($statuses[$newStatus])) {
                            throw new InvalidArgumentException('Select a valid vendor status.');
                        }
                        $stmt = db()->prepare('UPDATE vendors SET status=? WHERE id=?');
                        $stmt->execute([$newStatus, $id]);
                        if (!$stmt->rowCount() && !vendor_find($id)) throw new InvalidArgumentException('Vendor record could not be found.');
                        set_flash('ok', 'Vendor status updated.');
                    } elseif ($action === 'delete') {
                        $stmt = db()->prepare('DELETE FROM vendors WHERE id=?');
                        $stmt->execute([$id]);
                        if (!$stmt->rowCount()) throw new InvalidArgumentException('Vendor record could not be found.');
                        set_flash('ok', 'Vendor deleted.');
                    }
                    header('Location: ' . ($action === 'save' && $id === 0 ? $route : $listUrl), true, 303);
                    exit;
                } catch (InvalidArgumentException $e) {
                    http_response_code(422);
                    $error = $e->getMessage();
                }
            }
        } elseif ($editId > 0) {
            $record = vendor_find($editId);
            if ($record) {
                $editor = $record;
            } else {
                http_response_code(404);
                $error = 'Vendor record could not be found.';
                $showEditor = false;
            }
        }

        if ($showEditor && $editId > 0) $documentKinds = vendor_document_kinds($editId);

        $conditions = $params = [];
        if ($query !== '') {
            $conditions[] = "LOCATE(?, CONCAT_WS(' ', vendor_name, business_name, service_category, phone, email)) > 0";
            $params[] = $query;
        }
        foreach (['service_category' => $category, 'status' => $status] as $column => $value) {
            if ($value !== '') {
                $conditions[] = $column . '=?';
                $params[] = $value;
            }
        }
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $stmt = db()->prepare('SELECT id, vendor_name, business_name, service_category, phone, email, status,
            (SELECT GROUP_CONCAT(kind) FROM vendor_documents WHERE vendor_id=vendors.id) AS document_kinds
            FROM vendors' . $where . ' ORDER BY vendor_name, id');
        $stmt->execute($params);
        $vendors = $stmt->fetchAll();

        $savedCategories = db()->query('SELECT DISTINCT service_category FROM vendors')->fetchAll(PDO::FETCH_COLUMN);
        $choices = [];
        foreach (array_merge($categories, $savedCategories) as $label) {
            $choices[mb_strtolower($label)] ??= $label;
        }
        $categories = array_values($choices);
        natcasesort($categories);
    } catch (PDOException $e) {
        $ready = false;
        error_log('Could not access the vendor directory (SQLSTATE ' . $e->getCode() . ').');
    }
}
if (!$ready) http_response_code(503);

admin_page_start('Vendors', 'vendors');
admin_screen_header('Vendors', 'Manage suppliers, service categories, and registration details.', null, actions: $ready && $canChange('add') ? static function () use ($vendorUrl): void {
    ?><a class="admin-screen-button" href="<?= h($vendorUrl(['add' => 1])) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add vendor</a><?php
} : null);
show_flash();
?>
<?php if (!$ready): ?>
  <p class="msg err" role="alert">The vendor directory is temporarily unavailable. Check the database connection and try again.</p>
<?php else: ?>
  <?php if ($error !== ''): ?><p class="msg err" role="alert"><?= h($error) ?></p><?php endif; ?>
  <?php if ($showEditor): ?>
    <section class="card vendor-editor" id="vendor-editor" aria-labelledby="vendor-editor-title">
      <h2 id="vendor-editor-title"><?= $editId ? 'Edit vendor' : 'Register vendor' ?></h2>
      <form class="vendor-editor-form" method="post" action="<?= h($vendorUrl($editId ? ['edit' => $editId] : ['add' => 1])) ?>" enctype="multipart/form-data" autocomplete="off">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="vendor_id" value="<?= $editId ?>">
        <label>Vendor name<input name="vendor_name" maxlength="120" value="<?= h($editor['vendor_name'] ?? '') ?>" required></label>
        <label>Business name<input name="business_name" maxlength="160" value="<?= h($editor['business_name'] ?? '') ?>"></label>
        <label>Service category
          <input name="service_category" list="vendor-categories" maxlength="100" value="<?= h($editor['service_category'] ?? '') ?>" aria-describedby="vendor-category-help" required>
          <small id="vendor-category-help">Choose a category or enter your own.</small>
          <datalist id="vendor-categories">
            <?php foreach ($categories as $label): ?><option value="<?= h($label) ?>"></option><?php endforeach; ?>
          </datalist>
        </label>
        <label>Status
          <select name="status">
            <?php foreach ($statuses as $value => $label): ?><option value="<?= h($value) ?>" <?= ($editor['status'] ?? 'active') === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Phone<input name="phone" type="tel" maxlength="32" value="<?= h($editor['phone'] ?? '') ?>"></label>
        <label>Email<input name="email" type="email" maxlength="160" value="<?= h($editor['email'] ?? '') ?>"></label>
        <label>GSTIN<input name="gstin" maxlength="15" autocapitalize="characters" spellcheck="false" value="<?= h(mb_substr($editor['gstin'] ?? '', 0, 15)) ?>"></label>
        <label>Aadhaar last four digits
          <input name="aadhaar_last_four" inputmode="numeric" pattern="[0-9]{4}" value="<?= h(preg_match('/\A[0-9]{4}\z/', $editor['aadhaar_last_four'] ?? '') ? $editor['aadhaar_last_four'] : '') ?>">
        </label>
        <label class="vendor-editor-wide">Business address<textarea name="address" rows="2" maxlength="500"><?= h($editor['address'] ?? '') ?></textarea></label>
        <label class="vendor-editor-wide">Notes<textarea name="notes" rows="2" maxlength="2000"><?= h($editor['notes'] ?? '') ?></textarea></label>
        <fieldset class="vendor-documents">
          <legend>Photos and documents</legend>
          <p class="form-note">Optional. Upload JPEG or PNG images up to 2 MB each.</p>
          <div class="vendor-document-fields">
            <?php foreach ($documentLabels as $kind => $label): ?>
              <?php $savedUrl = in_array($kind, $documentKinds, true) ? $documentUrl($editId, $kind) : ''; ?>
              <div class="vendor-document-field">
                <?php document_preview_upload('document_' . $kind, $label, 'image/jpeg,image/png', 2, $savedUrl); ?>
                <?php if ($kind === 'aadhaar'): ?>
                  <label class="vendor-document-check"><input type="checkbox" name="aadhaar_masked" value="1"> Only the last four digits are visible.</label>
                <?php endif; ?>
                <?php if ($savedUrl !== ''): ?>
                  <?php if ($canChange('delete')): ?><label class="vendor-document-check"><input type="checkbox" name="remove_documents[]" value="<?= h($kind) ?>"> Remove saved image</label><?php endif; ?>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <div class="vendor-editor-actions">
          <button class="btn gold" type="submit"><?= $editId ? 'Save changes' : 'Register vendor' ?></button>
          <a class="btn" href="<?= h($listUrl) ?>">Cancel</a>
        </div>
      </form>
    </section>
  <?php endif; ?>
  <section class="card vendor-directory" aria-labelledby="vendor-directory-title">
    <div class="vendor-directory-heading">
      <h2 id="vendor-directory-title">Vendor directory</h2>
      <p><?= count($vendors) ?> vendor<?= count($vendors) === 1 ? '' : 's' ?></p>
    </div>
    <form class="vendor-filters" method="get" action="<?= h($route) ?>" role="search" aria-label="Filter vendors">
      <label>Search<input type="search" name="q" value="<?= h($query) ?>" maxlength="120" placeholder="Name, business, service or phone"></label>
      <label>Service category<select name="category">
        <option value="">All categories</option>
        <?php foreach ($categories as $label): ?><option value="<?= h($label) ?>" <?= mb_strtolower($category) === mb_strtolower($label) ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select></label>
      <label>Status<select name="status">
        <option value="">All statuses</option>
        <?php foreach ($statuses as $value => $label): ?><option value="<?= h($value) ?>" <?= $status === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select></label>
      <div class="vendor-filter-actions">
        <button class="btn" type="submit">Apply filters</button>
        <?php if ($filters): ?><a href="<?= h($route) ?>">Clear</a><?php endif; ?>
      </div>
    </form>
    <?php if (!$vendors): ?>
      <div class="empty-state"><?= $filters ? 'No vendors match these filters.' : 'No vendors registered yet.' ?></div>
    <?php else: ?>
      <div class="table-wrap" role="region" aria-label="Vendors" tabindex="0">
        <table class="vendor-table">
          <thead><tr><th scope="col">Vendor</th><th scope="col">Service category</th><th scope="col">Contact</th><th scope="col">Photos and documents</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
          <tbody>
            <?php foreach ($vendors as $vendor): $id = (int) $vendor['id']; ?>
              <tr>
                <td><strong><?= h($vendor['vendor_name']) ?></strong><?php if ($vendor['business_name'] !== ''): ?><small><?= h($vendor['business_name']) ?></small><?php endif; ?></td>
                <td><?= h($vendor['service_category']) ?></td>
                <td>
                  <?php if ($vendor['phone'] !== ''): ?><a href="tel:<?= h(preg_replace('/[^+0-9]/', '', $vendor['phone'])) ?>"><?= h($vendor['phone']) ?></a><?php endif; ?>
                  <?php if ($vendor['email'] !== ''): ?><small><a href="mailto:<?= h($vendor['email']) ?>"><?= h($vendor['email']) ?></a></small><?php endif; ?>
                  <?php if ($vendor['phone'] === '' && $vendor['email'] === ''): ?><span class="muted-text">No contact details</span><?php endif; ?>
                </td>
                <td>
                  <?php $savedDocuments = array_intersect_key($documentLabels, array_flip(explode(',', $vendor['document_kinds'] ?? ''))); ?>
                  <?php if (!$savedDocuments): ?><span class="muted-text">&mdash;</span><?php else: ?>
                    <ul class="vendor-document-links document-preview-list">
                      <?php foreach ($savedDocuments as $kind => $label): ?>
                        <li class="document-preview-item">
                          <?php document_preview_link($documentUrl($id, $kind), $label); ?>
                          <small><?= h($label) ?></small>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($canChange('edit')): ?>
                  <form class="vendor-status-form" method="post" action="<?= h($listUrl) ?>">
                    <input type="hidden" name="action" value="status">
                    <input type="hidden" name="vendor_id" value="<?= $id ?>">
                    <select name="status" aria-label="Status for <?= h($vendor['vendor_name']) ?>">
                      <?php foreach ($statuses as $value => $label): ?><option value="<?= h($value) ?>" <?= $vendor['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn" type="submit">Save</button>
                  </form>
                  <?php else: ?><span class="badge"><?= h($statuses[$vendor['status']]) ?></span><?php endif; ?>
                </td>
                <td>
                  <div class="vendor-row-actions">
                    <?php if ($canChange('edit')): ?><a class="btn" href="<?= h($vendorUrl(['edit' => $id])) ?>" aria-label="Edit <?= h($vendor['vendor_name']) ?>">Edit</a><?php endif; ?>
                    <?php if ($canChange('delete')): ?>
                    <form method="post" action="<?= h($listUrl) ?>" onsubmit="return confirm('Delete this vendor and its registration details?');">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="vendor_id" value="<?= $id ?>">
                      <button class="btn red" type="submit" aria-label="Delete <?= h($vendor['vendor_name']) ?>">Delete</button>
                    </form>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php admin_page_end(); ?>
