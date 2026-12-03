<?php
require_once __DIR__ . '/admin_auth.php';
require_once __DIR__ . '/document_preview.php';

function admin_csrf_forms(string $html): string
{
    $employee = employee_user();
    return preg_replace_callback('~(<form\b[^>]*\bmethod\s*=\s*(["\x27]?)post\2[^>]*>)(.*?</form>)~is',static function(array $match) use ($employee):string{
        $opening = $match[1];
        $body = $match[3];
        if ($employee && !str_contains($opening, 'data-staff-readonly')) {
            preg_match_all('~<input\b[^>]*\btype\s*=\s*["\x27]hidden["\x27][^>]*\bname\s*=\s*["\x27]([\w-]+)["\x27][^>]*\bvalue\s*=\s*["\x27]([^"\x27]*)["\x27]~i', $body, $fields);
            $input = array_combine($fields[1], $fields[2]);
            $action = $input['action'] ?? '';
            if ($action === 'save_payment_tab') $input['save_pricing'] = '1';
            if ($action !== 'save_packages_bulk' && employee_action_screen($action) !== null && !employee_can_submit($employee, $action, $input)) {
                $opening = substr($opening, 0, -1) . ' data-staff-readonly>';
            }
        }
        if (!preg_match('~\bname\s*=\s*["\x27]csrf_token["\x27]~i', $body)) {
            $body = '<input type="hidden" name="csrf_token" value="' . h(referral_csrf_token()) . '">' . $body;
        }
        return $opening . $body;
    },$html);
}

function staff_control_available(string $screen, string $operation): bool
{
    $employee = employee_user();
    return !$employee || employee_can_access($employee, $screen, $operation);
}
function admin_nav_icon(string $key): string
{
    $paths = ['dashboard'=>'M4 13h6V4H4v9Zm10 7h6v-9h-6v9ZM4 20h6v-4H4v4Zm10-7h6V4h-6v9Z','leads'=>'M4 20a4 4 0 0 1 8 0M8 12a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm8-1a3 3 0 1 0 0-6m0 6a4 4 0 0 1 4 4','bookings'=>'M6 3v4m12-4v4M4 9h16M5 5h14a1 1 0 0 1 1 1v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a1 1 0 0 1 1-1Z','packages'=>'m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Zm0 0v9m8-4.5-8 4.5m0 0L4 7.5','referrals'=>'M7 20v-2a4 4 0 0 1 8 0v2M11 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm5-7 2 2m0 0 2-2m-2 2v4','email'=>'M3 6h18v12H3V6Zm0 1 9 6 9-6','rate-card'=>'M4 5h16M4 12h16M4 19h16M8 3v4m8 3v4m-5 6v4','terms'=>'M6 3h9l3 3v15H6V3Zm3 7h6m-6 4h6m-6 4h4','reviews'=>'M4 5h16v11H8l-4 4V5Zm4 5h8m-8 3h5','gallery'=>'M4 5h16v14H4V5Zm2 11 3-3 3 2 3-4 3 5M8 9h.01','blog-images'=>'M5 4h14a1 1 0 0 1 1 1v14H4V5a1 1 0 0 1 1-1Zm3 4h8M8 12h8M8 16h5','calendar'=>'M5 4h14a1 1 0 0 1 1 1v14H4V5a1 1 0 0 1 1-1Zm3-2v4m8-4v4M4 9h16','logout'=>'M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7'];
    $paths['vendors'] = 'M3 7h18v13H3zm5 0V4h8v3m5 4a27 27 0 0 1-18 0m9 2v2';
    $paths['employees'] = $paths['leads'];
    $paths['employee-profile'] = 'M4 20a8 8 0 0 1 16 0M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z';
    return '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . ($paths[$key] ?? $paths['dashboard']) . '"></path></svg>';
}
function admin_export_url(string $screen, array $query): string
{
    unset($query['codes_page'], $query['ajax']);
    if ($screen !== 'blog-images') {
        unset($query['page']);
    }
    $query['screen'] = $screen;
    return app_url('export.php', 'admin') . '?' . http_build_query($query);
}

function admin_screen_header(string $title, string $description, ?string $downloadUrl, string $downloadLabel = 'Download Excel', ?callable $actions = null): void
{
    ?>
<header class="admin-screen-header">
  <div class="admin-screen-title">
    <h1><?php echo h($title); ?></h1>
    <p><?php echo h($description); ?></p>
  </div>
  <?php if ($downloadUrl !== null || $actions !== null): ?>
  <div class="admin-screen-actions">
    <?php if ($actions !== null) $actions(); ?>
    <?php if ($downloadUrl !== null): ?>
    <a class="admin-screen-button" data-admin-download href="<?php echo h($downloadUrl); ?>"><i class="fa-solid fa-file-excel" aria-hidden="true"></i> <?php echo h($downloadLabel); ?></a>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</header>
    <?php
}

function admin_search_form(
    string $route,
    string $label,
    string $value,
    array $filters = [],
    string $name = 'q',
    ?string $inputMode = null,
    ?string $id = null,
    ?string $results = null,
    ?string $bulk = null
): void {
    $action = app_url($route, 'admin');
    [$path, $fragment] = array_pad(explode('#', $action, 2), 2, '');
    $clearUrl = $path . ($filters ? '?' . http_build_query($filters) : '') . ($fragment !== '' ? '#' . $fragment : '');
    ?>
<form class="admin-search" role="search" aria-label="<?php echo h($label); ?>" method="get" action="<?php echo h($action); ?>"<?php if ($id !== null): ?> id="<?php echo h($id); ?>"<?php endif; ?><?php if ($results !== null): ?> data-search-results="<?php echo h($results); ?>"<?php endif; ?><?php if ($bulk !== null): ?> data-search-bulk="<?php echo h($bulk); ?>"<?php endif; ?>>
  <?php foreach ($filters as $key => $filter): ?>
  <input type="hidden" name="<?php echo h($key); ?>" value="<?php echo h((string) $filter); ?>">
  <?php endforeach; ?>
  <input class="admin-search-input" type="search" name="<?php echo h($name); ?>" value="<?php echo h($value); ?>" placeholder="<?php echo h($label); ?>" aria-label="<?php echo h($label); ?>"<?php if ($inputMode !== null): ?> inputmode="<?php echo h($inputMode); ?>"<?php endif; ?>>
  <button class="admin-search-icon admin-search-submit" type="submit" aria-label="<?php echo h($label); ?>" title="<?php echo h($label); ?>"></button>
  <a class="admin-search-icon admin-search-clear" href="<?php echo h($clearUrl); ?>" aria-label="Clear search" title="Clear search"></a>
</form>
    <?php
}

function admin_page_start(string $title, string $active, ?string $description = null, ?callable $headerActions = null): array
{
    $admin = require_staff($active);
    $isEmployee = isset($admin['permissions']);
    $documentPreviews = in_array($active, ['bookings', 'employees', 'employee-profile', 'vendors'], true);
    if ((!$isEmployee || ($active === 'bookings' && employee_can_access($admin, 'bookings', 'edit'))) && db_ready()) sync_booking_lifecycle_statuses();
    ob_start('admin_csrf_forms');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/brand_icons.php'; ?>
<?php if (in_array($active, ['email', 'employees', 'employee-profile', 'reviews'], true)): ?>
    <?php require __DIR__ . '/password_visibility_assets.php'; ?>
<?php endif; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo h($title); ?> | Anantha Admin</title>
<link rel="stylesheet" href="<?php echo h(app_url('../assets/forms.css', 'admin')); ?>">
<link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-payments.css', 'admin')); ?>">
<?php if ($documentPreviews): ?>
<link rel="stylesheet" href="<?= h(app_url('assets/document-preview.css')) ?>">
<script src="<?= h(app_url('assets/document-preview.js')) ?>" defer></script>
<?php endif; ?>
<script src="<?php echo h(app_url('../assets/forms.js', 'admin')); ?>" defer></script>
<?php if ($isEmployee): ?>
<style>.staff-restricted[hidden] { display: none !important; }</style>
<script src="<?= h(app_url('../assets/admin-staff-controls.js', 'admin')) ?>" defer></script>
<?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
:root{--deep:#142f28;--leaf:#2e6b58;--gold:#d9a050;--paper:#f7f1e5;--ink:#1b2a24;--muted:#66736d;--line:rgba(20,47,40,.13);--red:#bd453d;--shadow:0 24px 60px -36px rgba(20,47,40,.58)}*{box-sizing:border-box}body{margin:0;font-family:'Inter',sans-serif;background:var(--paper);color:var(--ink)}a{text-decoration:none;color:inherit}.shell{display:grid;grid-template-columns:250px minmax(0,1fr);min-height:100vh}.side{background:var(--deep);color:#eadfc8;padding:24px;position:sticky;top:0;height:100vh}.brand{display:flex;align-items:center;gap:12px;margin-bottom:30px}.brand img{width:48px;height:48px;object-fit:contain}.brand strong{font-family:'Inter',sans-serif;color:#fff}.side a{display:block;padding:12px 14px;border-radius:8px;margin-bottom:8px;color:#eadfc8}.side a:hover,.side a.on{background:rgba(255,255,255,.1);color:#fff}.main{padding:26px;min-width:0}.top{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;margin-bottom:22px}.top h1{font-family:'Inter',sans-serif;font-size:clamp(2rem,4vw,3.1rem);margin:0;color:var(--deep)}.top p{margin:6px 0 0;color:var(--muted)}.grid{display:grid;gap:18px}.stats{grid-template-columns:repeat(4,1fr);margin-bottom:20px}.stat,.card{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:var(--shadow)}.stat{padding:20px}.stat strong{display:block;font-size:1.6rem;color:var(--deep)}.stat span{color:var(--muted);font-size:.88rem}.card{padding:20px;margin-bottom:20px}.help-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px}.help-steps div{background:#fff;border:1px solid var(--line);border-radius:8px;padding:14px 16px}.help-steps strong{display:block;color:var(--deep);margin-bottom:4px}.help-steps span{display:block;color:var(--muted);font-size:.88rem}h2{font-family:'Inter',sans-serif;margin:0 0 15px;color:var(--deep)}.section-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:15px}.section-head h2{margin:0}.dashboard-grid{display:grid;grid-template-columns:1fr 1fr;gap:18px}.task-list{display:grid;gap:10px}.task{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:14px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5}.task strong{display:block;color:var(--deep)}.task span{display:block;color:var(--muted);font-size:.86rem}.add-panel{padding:0;overflow:hidden}.add-panel summary{list-style:none;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 20px;cursor:pointer;font-weight:800;color:var(--deep)}.add-panel summary::-webkit-details-marker{display:none}.add-panel summary:after{content:'+';width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:var(--gold);color:#25190b;font-size:1.25rem;line-height:1}.add-panel[open] summary{border-bottom:1px solid var(--line)}.add-panel[open] summary:after{content:'-'} .add-panel form{padding:20px}.form-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}label{display:block;font-size:.78rem;font-weight:700;color:#56645d}input,select,textarea{width:100%;margin-top:6px;border:1px solid var(--line);border-radius:8px;padding:11px;background:#fff;font:inherit;min-width:0}textarea{resize:vertical}.wide{grid-column:span 2}.full{grid-column:1/-1}.btn{border:0;border-radius:999px;background:var(--deep);color:#fff;padding:11px 16px;font-weight:800;cursor:pointer;display:inline-flex;justify-content:center;align-items:center;text-align:center}.btn.gold{background:var(--gold);color:#25190b}.btn.red{background:var(--red)}.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.filters a{padding:9px 13px;border-radius:999px;background:#fff;border:1px solid var(--line);font-weight:700;font-size:.86rem}.filters .on{background:var(--deep);color:#fff}.table-wrap{overflow:auto;-webkit-overflow-scrolling:touch}table{width:100%;border-collapse:collapse;min-width:980px}th,td{text-align:left;border-bottom:1px solid var(--line);padding:12px;vertical-align:top;font-size:.9rem}th{font-size:.76rem;text-transform:uppercase;color:#697870;background:#fbfaf5}.badge{display:inline-flex;border-radius:999px;padding:5px 9px;font-size:.74rem;font-weight:800;background:#eee;color:#333}.badge.pending,.badge.proposal_sent{background:#fff1d6;color:#825700}.badge.verified,.badge.confirmed,.badge.paid,.badge.advance_paid,.badge.partial_paid{background:#e4f4ec;color:#176244}.badge.rejected,.badge.cancelled{background:#fae2de;color:#9a2f27}.badge.event_happening{background:#e8efff;color:#294d9a}.badge.event_over{background:#e7e3db;color:#615a4f}.mini-form{display:grid;grid-template-columns:1fr 1fr;gap:8px;min-width:330px}.mini-form .full{grid-column:1/-1}.msg{padding:12px 14px;border-radius:8px;margin-bottom:14px}.ok{background:#e4f4ec;color:#176244}.err{background:#fae2de;color:#9a2f27}.gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}.tile{border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff}.tile img{width:100%;height:130px;object-fit:cover}.tile div{padding:10px}.tile strong{display:block}.tile span{color:var(--muted);font-size:.82rem}@media(max-width:980px){.shell{grid-template-columns:1fr}.side{position:static;height:auto}.stats{grid-template-columns:1fr 1fr}.help-steps{grid-template-columns:1fr}.form-grid,.dashboard-grid{grid-template-columns:1fr 1fr}.side{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}.side .brand{grid-column:1/-1;margin-bottom:10px}.side a{margin-bottom:0}}@media(max-width:640px){.main{padding:18px}.stats,.form-grid,.dashboard-grid{grid-template-columns:1fr}.wide{grid-column:auto}.top{flex-direction:column}.side{padding:18px;grid-template-columns:1fr}.card{padding:16px}.add-panel form{padding:16px}.section-head{align-items:flex-start;flex-direction:column}.mini-form{grid-template-columns:1fr;min-width:240px}table{min-width:760px}th,td{padding:10px;font-size:.84rem}.gallery{grid-template-columns:repeat(auto-fill,minmax(145px,1fr))}}
.top-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end}.process-card{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:var(--shadow);padding:20px;margin-bottom:20px}.process-title{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:16px}.process-title h2{margin:0}.process-title p,.section-head p{margin:5px 0 0;color:var(--muted);font-size:.9rem}.help-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:0}.help-steps div{display:grid;grid-template-columns:auto 1fr;column-gap:12px;row-gap:3px;background:#fbfaf5;border:1px solid var(--line);border-radius:8px;padding:16px}.help-steps b{grid-row:1/3;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:var(--gold);color:#25190b;font-size:1rem}.help-steps strong{display:block;color:var(--deep);font-size:1rem;margin:0}.help-steps span{display:block;color:var(--muted);font-size:.9rem;line-height:1.45}.section-head>div{min-width:0}@media(max-width:980px){.process-title{display:block}.top-actions{justify-content:flex-start}.help-steps{grid-template-columns:1fr}}
.booking-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(310px,1fr));gap:16px}.booking-card{border:1px solid var(--line);border-radius:8px;background:#fff;overflow:hidden}.booking-card-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;padding:16px;border-bottom:1px solid var(--line);background:#fbfaf5}.booking-card-head strong{display:block;color:var(--deep);font-size:1.05rem}.booking-card-head span:not(.badge){display:block;color:var(--muted);font-size:.86rem;margin-top:4px}.booking-card-body{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:16px}.booking-card-body p{margin:0;color:var(--ink);font-size:.9rem}.booking-card-body b{display:block;color:var(--muted);font-size:.72rem;text-transform:uppercase;margin-bottom:3px}.money-grid{display:grid;grid-template-columns:repeat(3,1fr);border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:#fbfaf5}.money-grid div{padding:12px;border-right:1px solid var(--line)}.money-grid div:last-child{border-right:0}.money-grid span{display:block;color:var(--muted);font-size:.72rem;text-transform:uppercase}.money-grid strong{display:block;color:var(--deep);font-size:.98rem;margin-top:3px}.booking-card-foot{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:14px 16px}.empty-state{grid-column:1/-1;border:1px dashed var(--line);border-radius:8px;background:#fbfaf5;padding:18px;color:var(--muted);text-align:center}.summary-strip{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:20px}.summary-strip div{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:var(--shadow);padding:16px}.summary-strip span{display:block;color:var(--muted);font-size:.78rem;text-transform:uppercase}.summary-strip strong{display:block;color:var(--deep);font-size:1.15rem;margin-top:5px}.tab-screen{padding:0;overflow:hidden}.tab-input{position:absolute;opacity:0;pointer-events:none}.tab-buttons{display:flex;gap:8px;padding:14px 16px;background:#fbfaf5;border-bottom:1px solid var(--line)}.tab-buttons label{margin:0;width:auto;border:1px solid var(--line);border-radius:999px;background:#fff;color:var(--deep);padding:10px 16px;cursor:pointer;font-size:.9rem;font-weight:800}.tab-panel{display:none;padding:20px}#tab-info:checked~.tab-buttons label[for="tab-info"],#tab-payments:checked~.tab-buttons label[for="tab-payments"]{background:var(--deep);color:#fff;border-color:var(--deep)}#tab-info:checked~.info-panel,#tab-payments:checked~.payment-panel{display:block}.friendly-form{margin-top:4px}.form-note{margin:0;color:var(--muted)}.payment-history{margin-top:20px}
.search-bar{display:grid;grid-template-columns:minmax(220px,1fr) auto auto;gap:10px;align-items:end;margin-bottom:14px;padding:12px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5}.search-bar label{font-size:.82rem}.search-bar .btn{height:43px}.quick-status{display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end;padding:14px 16px;border-top:1px solid var(--line);background:#fff}.quick-status label{font-size:.76rem}.quick-status select{padding:9px}.quick-status .btn{height:39px;white-space:nowrap}.booking-card .btn{min-height:39px}
.booking-grid-toolbar{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:14px}.booking-grid-toolbar>.btn{white-space:nowrap}.compact-search{width:min(520px,100%);grid-template-columns:minmax(180px,1fr) auto auto;margin:0;padding:8px;border-radius:8px}.compact-search input{margin:0;padding:9px 10px}.compact-search .btn{height:38px;min-height:38px;padding:8px 12px}
.field-warning{display:none;margin-top:7px;border-radius:8px;padding:8px 10px;font-size:.78rem;line-height:1.35}.field-warning.show{display:block}.field-warning.err{background:#fae2de;color:#9a2f27}
.payment-entry-form{grid-template-columns:repeat(4,minmax(0,1fr));align-items:start}.payment-entry-form>label{min-width:0}.payment-entry-form>label>input,.payment-entry-form>label>select{height:48px}.payment-entry-form .compact-save{width:max-content;min-width:132px;min-height:38px;padding:9px 14px;justify-self:start}.payment-history-table{min-width:820px}.payment-history-table th:nth-child(5){width:230px}.payment-status-form{display:grid;grid-template-columns:minmax(130px,1fr) auto;gap:8px;align-items:center;min-width:210px}.payment-status-form select{margin:0;padding:8px}.payment-status-form .btn{min-height:36px;padding:8px 12px;white-space:nowrap}
.inspection-panel{background:#fff}#tab-inspection:checked~.tab-buttons label[for="tab-inspection"]{background:var(--deep);color:#fff;border-color:var(--deep)}#tab-inspection:checked~.inspection-panel{display:block}.inspection-reminder{border:1px solid rgba(217,160,80,.45);background:#fff8e9;color:#5b4200;border-radius:8px;padding:12px 14px;margin-bottom:16px;line-height:1.5}.inspection-checklist{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:22px}.check-tile{display:flex;align-items:center;gap:10px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:13px;color:var(--deep);font-size:.9rem}.check-tile input{width:auto;margin:0}.check-tile span{font-weight:800}.inspection-checklist .full{grid-column:1/-1}.inspection-checklist button{width:max-content}.penalty-layout{display:grid;grid-template-columns:1.35fr .65fr;gap:18px;margin:20px 0}.penalty-summary{border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:18px;height:max-content}.charge-total{display:flex;justify-content:space-between;gap:12px;align-items:center;border-bottom:1px solid var(--line);padding:12px 0}.charge-total:first-of-type{padding-top:0}.charge-total span{color:var(--muted);font-size:.88rem}.charge-total strong{color:var(--deep);font-size:1.1rem;text-align:right}.penalty-summary .btn{margin-top:14px;width:100%}.penalty-highlight{margin:-6px -6px 0;padding:14px 12px;border:1px solid rgba(189,69,61,.24);border-radius:8px;background:#fff0e8}.penalty-highlight span{color:#8a332d}.penalty-highlight strong{color:#bd453d;font-size:1.35rem}
.booking-date-picker{border:1px solid var(--line);border-radius:8px;background:#fffdf8;padding:16px}.same-number{display:flex;align-items:center;gap:7px;margin-top:7px;color:var(--muted);font-size:.82rem;font-weight:800}.same-number input{width:auto;margin:0}.booking-date-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:12px}.booking-date-head h3{margin:3px 0 0;color:var(--deep);font-size:1.15rem}.booking-date-actions{display:flex;gap:6px}.booking-date-actions button{width:36px;height:36px;border:1px solid var(--line);border-radius:8px;background:#fff;color:var(--deep);font-size:1.2rem;font-weight:900;cursor:pointer}.booking-date-actions button:disabled{opacity:.42;cursor:not-allowed}.booking-date-week,.booking-date-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:7px}.booking-date-week{margin-bottom:7px}.booking-date-week span{text-align:center;color:var(--muted);font-size:.72rem;font-weight:900;text-transform:uppercase}.booking-date-cell{min-height:54px;border:1px solid var(--line);border-radius:8px;background:#fff;display:flex;flex-direction:column;justify-content:space-between;align-items:flex-start;padding:8px;color:var(--deep);font:inherit;text-align:left}.booking-date-cell strong{font-size:.9rem}.booking-date-cell small{font-size:.62rem;font-weight:900;text-transform:uppercase}.booking-date-cell.available{background:#eaf7ef;border-color:#a8d8ba;cursor:pointer}.booking-date-cell.available small{color:#176244}.booking-date-cell.available:hover{transform:translateY(-1px);box-shadow:0 12px 24px -22px rgba(46,107,88,.9)}.booking-date-cell.booked{background:#fff4d8;border-color:#e6c879;color:#6f4b00;cursor:not-allowed}.booking-date-cell.booked small{color:#6f4b00}.booking-date-cell.past{visibility:hidden;pointer-events:none}.booking-date-cell.selected{outline:3px solid rgba(217,160,80,.82);box-shadow:0 0 0 5px rgba(217,160,80,.16)}.booking-date-loading{grid-column:1/-1;border:1px dashed var(--line);border-radius:8px;background:#fff;padding:18px;text-align:center;color:var(--muted)}.booking-date-legend{display:flex;gap:14px;flex-wrap:wrap;margin-top:12px;color:var(--muted);font-size:.82rem;font-weight:800}.booking-date-legend span{display:inline-flex;align-items:center;gap:7px}.booking-date-legend i{width:11px;height:11px;border-radius:50%;display:inline-block}.booking-date-legend .available{background:#2e6b58}.booking-date-legend .booked{background:#d9a050}
.booking-table{min-width:1180px}.booking-table th:nth-child(1){width:64px}.booking-table th:nth-child(2){width:190px}.booking-table td{background:#fff}.muted-text{color:var(--muted);font-size:.82rem}.table-status-form{display:grid;grid-template-columns:1fr 1fr;gap:8px;min-width:250px}.table-status-form label{font-size:.72rem}.table-status-form select{padding:8px;margin-top:4px}.table-status-form .full{grid-column:1/-1}.booking-table .btn{white-space:nowrap}.booking-table-wrap{box-shadow:0 18px 45px -40px rgba(20,47,40,.8)}.grid-row-number{display:inline-grid;place-items:center;width:34px;height:34px;border-radius:8px;background:#f0eadf;color:var(--deep);font-weight:900}.grid-client,.grid-event,.grid-place{display:grid;gap:4px}.grid-client strong,.grid-event strong{font-size:.96rem}.grid-client a{color:var(--leaf);font-weight:800}.grid-client span,.grid-event span,.grid-place span{color:var(--ink)}.grid-event small,.grid-place small{color:var(--muted);font-size:.8rem;line-height:1.35}.money-value{display:inline-block;color:var(--deep);font-size:.96rem;white-space:nowrap}.money-value.due{color:#9a2f27}.money-value.settled{color:#176244}.payment-count{display:inline-block;margin-top:4px;color:var(--muted);font-size:.78rem;font-weight:800}.grid-manage{min-height:34px;padding:8px 12px}
.package-table{min-width:1220px}.package-table input[type="text"],.package-table input:not([type]){min-width:180px}.package-table input[type="number"]{min-width:110px}.check-label{display:flex;align-items:center;gap:8px;margin-top:0;font-size:.86rem;color:var(--ink)}.check-label input{width:auto;margin:0}.package-table .btn{white-space:nowrap}
.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}.package-add-panel{margin-bottom:20px}.package-toolbar{display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:14px}.package-search{display:flex;align-items:center;gap:8px;width:min(420px,100%);padding:8px;border:1px solid var(--line);border-radius:999px;background:#fbfaf5}.package-search input[type="text"],.package-search input:not([type]){margin:0;border:0;background:transparent;padding:7px 8px;min-width:0}.package-search input:focus{outline:0}.icon-btn{position:relative;flex:0 0 auto;width:36px;height:36px;border:0;border-radius:50%;background:var(--deep);color:#fff;cursor:pointer}.search-icon:before{content:'';position:absolute;left:10px;top:9px;width:12px;height:12px;border:2px solid currentColor;border-radius:50%}.search-icon:after{content:'';position:absolute;left:23px;top:23px;width:8px;height:2px;background:currentColor;transform:rotate(45deg);transform-origin:left center}.reset-icon{background:#fff;color:var(--deep);border:1px solid var(--line)}.reset-icon:before,.reset-icon:after{content:'';position:absolute;left:10px;top:17px;width:15px;height:2px;background:currentColor}.reset-icon:before{transform:rotate(45deg)}.reset-icon:after{transform:rotate(-45deg)}#packageTableBody.is-loading,#rateTableBody.is-loading,#termTableBody.is-loading,#reviewTableBody.is-loading{opacity:.45}
.terms-table{min-width:980px}.terms-table th:nth-child(2){width:460px}.terms-table textarea{min-width:430px;margin-top:0}.terms-table input:not([type]){min-width:180px}.terms-table input[type="number"]{min-width:90px}.terms-table .btn{white-space:nowrap}
.reviews-table{min-width:1120px}.reviews-table th:nth-child(1){width:190px}.reviews-table th:nth-child(4){width:430px}.reviews-table textarea{min-width:400px;margin-top:0}.reviews-table input,.reviews-table select{margin-top:0}.reviews-table input[type="number"]{min-width:80px}.reviews-table .btn{white-space:nowrap}
.gallery-tools{padding:18px 20px}.category-pills{display:flex;flex-wrap:wrap;gap:10px}.category-pills span{display:inline-flex;align-items:center;gap:7px;border:1px solid var(--line);background:#fbfaf5;border-radius:999px;padding:8px 12px;color:var(--deep);font-weight:800;font-size:.86rem}.category-pills b{display:inline-grid;place-items:center;min-width:22px;height:22px;border-radius:999px;background:var(--gold);color:#25190b;font-size:.78rem}.gallery-admin-grid{display:grid;grid-template-columns:1.2fr .8fr;gap:18px;margin-bottom:20px}.upload-card{margin-bottom:20px}.gallery-form{grid-template-columns:1fr 1fr}.upload-form{grid-template-columns:repeat(4,1fr)}.category-select-row{display:grid;grid-template-columns:minmax(0,1fr) 44px;gap:8px;align-items:end}.icon-add{width:44px;height:44px;border:0;cursor:pointer;border-radius:50%;display:grid;place-items:center;background:var(--gold);color:#25190b;font-size:1.45rem;font-weight:900}.new-category-field[hidden]{display:none}.gallery-side-card p{margin:0 0 14px;color:var(--muted);font-size:.9rem}.gallery-grid-admin{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:16px}.gallery-item{border:1px solid var(--line);border-radius:8px;overflow:hidden;background:#fff;box-shadow:var(--shadow)}.gallery-item img{width:100%;height:180px;object-fit:cover;display:block;background:#fbfaf5}.gallery-item-body{display:grid;gap:12px;padding:14px}.gallery-item-body strong{display:block;color:var(--deep);font-size:1rem}.gallery-item-body span{display:block;color:var(--muted);font-size:.84rem;margin-top:4px}.gallery-item-body .btn{width:100%}
.dashboard-hero{display:flex;justify-content:space-between;gap:20px;align-items:flex-end;background:linear-gradient(135deg,#143329,#275d4d);color:#fff;border-radius:8px;padding:26px;margin-bottom:20px;box-shadow:var(--shadow)}.dashboard-hero h1{color:#fff;margin:6px 0;font-family:'Inter',sans-serif;font-size:clamp(2rem,4vw,3.4rem)}.dashboard-hero p{margin:0;color:#eadfc8;max-width:620px}.eyebrow-text{font-size:.78rem;text-transform:uppercase;letter-spacing:.12em;font-weight:800;color:#f3c778}.hero-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end}.hero-actions .btn:not(.gold){background:#fff;color:var(--deep)}.dashboard-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:20px}.dash-stat{display:block;background:#fff;border:1px solid var(--line);border-radius:8px;padding:18px;box-shadow:var(--shadow);position:relative;overflow:hidden}.dash-stat:before{content:'';position:absolute;left:0;top:0;bottom:0;width:5px;background:var(--deep)}.dash-stat.warning:before{background:#d9a050}.dash-stat.success:before{background:#2e6b58}.dash-stat.money:before{background:#294d9a}.dash-stat.danger:before{background:#bd453d}.dash-stat span{display:block;color:var(--muted);font-size:.82rem;font-weight:800;text-transform:uppercase}.dash-stat strong{display:block;color:var(--deep);font-size:1.8rem;margin:8px 0 2px}.dash-stat small{color:var(--muted)}.dashboard-main{display:grid;grid-template-columns:1.2fr .8fr;gap:18px}.attention-list{display:grid;gap:10px}.attention-list a{display:grid;grid-template-columns:1fr auto;gap:4px 12px;align-items:center;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:14px}.attention-list strong{color:var(--deep)}.attention-list span{color:var(--muted);font-size:.88rem}.attention-list b{grid-row:1/3;grid-column:2;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:var(--gold);color:#25190b}.next-event{display:grid;gap:8px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:16px}.next-event strong{font-size:1.2rem;color:var(--deep)}.next-event span{color:var(--muted)}.next-event .btn{margin-top:8px;width:max-content}.dashboard-table{min-width:860px}.dashboard-table .btn{white-space:nowrap}
.prototype-header{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;background:#fff;border:1px solid var(--line);border-radius:8px;padding:18px 20px;margin-bottom:14px;box-shadow:var(--shadow)}.prototype-header h2{margin:4px 0 0;color:var(--deep);font-family:'Inter',sans-serif;font-size:clamp(1.35rem,2.6vw,2.15rem)}.prototype-month{display:inline-flex;align-items:center;min-height:36px;border-radius:999px;background:#eef5f1;color:var(--deep);padding:8px 14px;font-weight:800}.dashboard-filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.dashboard-filter label{font-size:.76rem}.dashboard-filter select,.dashboard-filter input{min-width:150px}.ops-stats{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:20px}.ops-stat{background:#fff;border:1px solid var(--line);border-radius:8px;padding:16px;box-shadow:var(--shadow)}.ops-stat strong{display:block;color:var(--deep);font-size:2rem;line-height:1}.ops-stat span{display:block;color:var(--muted);font-size:.82rem;font-weight:800;text-transform:uppercase;margin-top:8px}.admin-insights{display:grid;grid-template-columns:1fr 1fr;gap:18px}.metric-list{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}.metric-list div{display:flex;justify-content:space-between;gap:14px;align-items:center;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:12px}.metric-list span{color:var(--muted);font-size:.88rem}.metric-list strong{color:var(--deep);font-size:1rem;text-align:right}.metric-list.compact{grid-template-columns:1fr}.mini-month{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:7px}.mini-week{font-size:.72rem;font-weight:900;color:var(--muted);text-align:center;text-transform:uppercase}.mini-day{min-height:58px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:8px;color:var(--deep);overflow:hidden}.mini-day strong{display:block}.mini-day small{display:block;margin-top:4px;color:var(--muted);font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.mini-day.empty{visibility:hidden}.mini-day.booked{background:#fff8e9;border-color:rgba(217,160,80,.48)}.mini-day.confirmed,.mini-day.event_happening,.mini-day.event_over{background:#e4f4ec}.mini-day.cancelled{background:#fae2de}.deposit-note{margin-top:12px;border:1px solid rgba(217,160,80,.45);background:#fff8e9;color:#5b4200;border-radius:8px;padding:14px}.deposit-note strong,.deposit-note span{display:block}.deposit-note span{margin-top:4px;line-height:1.5}.rate-note{margin:12px 0 0;color:var(--muted);line-height:1.55}.rate-helper{background:#fff8e9;border:1px solid rgba(217,160,80,.45);border-radius:8px;padding:14px;margin-bottom:14px;color:#5b4200;line-height:1.55}.rate-helper strong{display:block;color:#25190b;margin-bottom:4px}
.rate-card-hero{background:linear-gradient(135deg,#fff,#fff8e9)}.rate-rule-table{min-width:940px}.rate-rule-table input{margin-top:0}.rate-rule-table th:nth-child(1){width:260px}.rate-rule-table th:nth-child(3){width:170px}.rate-rule-table th:nth-child(4){width:170px}.rate-rule-table th:nth-child(7){width:96px}.rate-card-hero .help-steps{margin-bottom:0}
@media(max-width:980px){.dashboard-hero{align-items:flex-start;flex-direction:column}.hero-actions{justify-content:flex-start}.dashboard-stats,.dashboard-main,.gallery-admin-grid{grid-template-columns:1fr 1fr}}@media(max-width:640px){.dashboard-stats,.dashboard-main,.gallery-admin-grid,.gallery-form{grid-template-columns:1fr}.dashboard-hero{padding:20px}}
@media(max-width:980px){.ops-stats{grid-template-columns:repeat(2,1fr)}.admin-insights,.metric-list{grid-template-columns:1fr}}@media(max-width:640px){.prototype-header{align-items:flex-start;flex-direction:column}.ops-stats{grid-template-columns:1fr}}
@media(max-width:640px){.rate-setting-card .btn{width:100%}}
@media(max-width:980px){.summary-strip{grid-template-columns:1fr 1fr}.booking-card-body{grid-template-columns:1fr}.money-grid{grid-template-columns:1fr}.money-grid div{border-right:0;border-bottom:1px solid var(--line)}.money-grid div:last-child{border-bottom:0}.quick-status{grid-template-columns:1fr}.search-bar{grid-template-columns:1fr}}@media(max-width:640px){.summary-strip{grid-template-columns:1fr}.booking-grid{grid-template-columns:1fr}.tab-buttons{flex-direction:column}.tab-buttons label{text-align:center}.booking-card-foot{align-items:flex-start;flex-direction:column}}
@media(max-width:720px){.booking-grid-toolbar{align-items:stretch;flex-direction:column}.booking-grid-toolbar>.btn,.compact-search{width:100%}.compact-search{grid-template-columns:1fr}}
@media(max-width:640px){.package-toolbar{align-items:stretch;flex-direction:column}.package-search{width:100%}.package-toolbar .btn{width:100%}}
@media(max-width:980px){.inspection-checklist,.penalty-layout{grid-template-columns:1fr}}@media(max-width:640px){.inspection-checklist button{width:100%}}
.main{max-width:1500px}.top h1,.dashboard-hero h1{letter-spacing:0;font-weight:800}.top p,.section-head p,.process-title p{max-width:760px;font-size:.95rem}.btn{min-height:40px;border-radius:8px;line-height:1.2;transition:background .2s ease,transform .2s ease,box-shadow .2s ease}.btn:hover{transform:translateY(-1px);box-shadow:0 12px 22px -18px rgba(20,47,40,.6)}.btn.gold:hover{box-shadow:0 12px 22px -18px rgba(120,74,18,.65)}input,select,textarea{font-size:.95rem;line-height:1.35}.card,.process-card,.dashboard-hero{border-radius:8px}.table-wrap{border:1px solid var(--line);border-radius:8px;background:#fff}table{border-collapse:separate;border-spacing:0}th{position:sticky;top:0;z-index:1;letter-spacing:.04em}td{background:#fff}tbody tr:hover td{background:#fffdf7}td strong{font-weight:800;color:var(--deep)}label{line-height:1.35}.side a{font-size:.94rem;font-weight:700}.side .brand strong{font-weight:800}.badge{line-height:1.2}:focus-visible{outline:3px solid rgba(217,160,80,.75);outline-offset:2px}
.dashboard-top{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(360px,.7fr);gap:18px;margin-bottom:20px}.dashboard-top .dashboard-hero{margin:0;min-height:100%;align-items:flex-end}.availability-widget{padding:18px}.calendar-title{display:flex;justify-content:space-between;gap:14px;align-items:center;margin-bottom:12px}.calendar-title h2{margin:3px 0 0;color:var(--deep);font-size:1.35rem}.calendar-arrows{display:flex;gap:6px}.calendar-arrows a{width:36px;height:36px;border:1px solid var(--line);border-radius:8px;display:grid;place-items:center;background:#fbfaf5;color:var(--deep);font-size:1.35rem;font-weight:800}.compact-calendar{gap:4px}.compact-calendar .mini-day{min-height:40px;padding:5px;border-radius:6px;display:flex;align-items:center;justify-content:space-between}.compact-calendar .mini-day strong{font-size:.78rem}.compact-calendar .mini-day small{margin:0;font-size:.62rem;font-weight:900}.mini-day.available{background:#edf8f1;border-color:#a9d4ba;color:#1e6543}.mini-day.unavailable{background:#f2f1ed;color:#aaa;border-color:#e2e0d9}.calendar-legend{display:flex;flex-wrap:wrap;gap:12px;margin-top:12px;color:var(--muted);font-size:.72rem;font-weight:700}.calendar-legend span,.graph-legend span{display:inline-flex;align-items:center;gap:6px}.calendar-legend i,.graph-legend i{width:9px;height:9px;border-radius:50%;display:inline-block}.calendar-legend .available{background:#55a878}.calendar-legend .pending{background:#d9a050}.calendar-legend .confirmed{background:#2e6b58}.dashboard-analysis{display:grid;grid-template-columns:minmax(0,2fr) minmax(290px,.8fr);gap:18px}.year-graph-card,.summary-card{padding:20px}.graph-heading{align-items:center}.graph-legend{display:flex;gap:14px;color:var(--muted);font-size:.78rem;font-weight:800}.graph-legend .total{background:#d9a050}.graph-legend .confirmed{background:#2e6b58}.year-chart{height:300px;display:grid;grid-template-columns:repeat(12,minmax(42px,1fr));gap:10px;align-items:end;padding:26px 4px 0;border-bottom:1px solid var(--line);background:repeating-linear-gradient(to top,transparent 0,transparent 59px,rgba(20,47,40,.07) 60px)}.chart-month{height:100%;display:grid;grid-template-rows:22px 1fr 26px;gap:5px;text-align:center;min-width:0}.chart-value{color:var(--deep);font-size:.76rem;font-weight:900}.chart-bars{height:100%;display:flex;align-items:flex-end;justify-content:center;gap:4px}.chart-bars .bar{display:block;width:min(14px,42%);border-radius:4px 4px 0 0}.chart-bars .total{background:#d9a050}.chart-bars .confirmed{background:#2e6b58}.chart-month strong{font-size:.72rem;color:var(--muted);text-transform:uppercase}.status-title{margin:22px 0 10px;color:var(--deep);font-size:.95rem}.status-breakdown{display:grid;grid-template-columns:1fr 1fr;gap:8px}.status-breakdown div{display:flex;justify-content:space-between;gap:10px;padding:9px 10px;border-radius:6px;background:#f5f4ef;color:var(--muted);font-size:.78rem}.status-breakdown strong{color:var(--deep)}
@media(max-width:1100px){.dashboard-top,.dashboard-analysis{grid-template-columns:1fr}.dashboard-top .dashboard-hero{min-height:260px}.availability-widget{max-width:none}}@media(max-width:720px){.dashboard-top .dashboard-hero{min-height:0}.dashboard-toolbar{align-items:flex-start;flex-direction:column}.dashboard-filter{width:100%}.dashboard-filter label,.dashboard-filter select,.dashboard-filter input,.dashboard-filter .btn{width:100%}.year-graph-card{overflow:hidden}.year-chart{grid-template-columns:repeat(12,54px);overflow-x:auto;overflow-y:hidden;padding-bottom:0}.status-breakdown{grid-template-columns:1fr}.compact-calendar .mini-day{min-height:36px;padding:4px}.compact-calendar .mini-day small{display:none}}
.dashboard-leads{margin-top:20px;padding:20px}.dashboard-leads .section-head{align-items:center}.leads-table{min-width:920px}.leads-table td:last-child,.leads-table th:last-child{text-align:right}.leads-table .btn{white-space:nowrap}
/* Dashboard reference layout */
body{background:#f4f0e7}.main{width:100%;max-width:1600px}.dashboard-top{grid-template-columns:minmax(0,2fr) minmax(330px,.9fr);align-items:stretch;gap:16px}.dashboard-top .dashboard-hero,.dashboard-top .availability-widget{margin:0}.dashboard-top .dashboard-hero{min-height:268px;background:#153d32;padding:24px}.dashboard-top .dashboard-hero h1{font-size:clamp(2rem,3.4vw,3rem);line-height:1.02}.dashboard-top .hero-actions .btn{min-height:38px;padding:9px 14px}.availability-widget{padding:14px 16px;box-shadow:0 14px 34px -28px rgba(20,47,40,.7)}.calendar-title{margin-bottom:8px}.calendar-title h2{font-size:1.12rem}.calendar-arrows a{width:30px;height:30px;font-size:1.15rem}.compact-calendar{gap:3px}.compact-calendar .mini-day{min-height:29px;padding:3px 5px}.compact-calendar .mini-day strong{font-size:.7rem}.compact-calendar .mini-day small{font-size:.56rem}.compact-calendar .mini-week{font-size:.62rem}.calendar-legend{margin-top:8px;gap:10px;font-size:.64rem}.prototype-header.dashboard-toolbar{margin-bottom:12px;padding:14px 16px;align-items:center}.dashboard-toolbar h2{font-size:1.45rem}.dashboard-filter{margin-left:auto;flex-wrap:nowrap}.dashboard-filter label{min-width:170px}.dashboard-filter select,.dashboard-filter input{height:40px;margin-top:4px;padding:8px 10px}.dashboard-filter .btn{height:40px;min-height:40px}.dashboard-stats{gap:12px;margin-bottom:16px}.dash-stat{padding:14px 16px;min-height:102px}.dash-stat strong{font-size:1.55rem;margin:6px 0 2px}.dash-stat span{font-size:.72rem}.dash-stat small{font-size:.75rem}.dashboard-analysis{grid-template-columns:minmax(0,2.25fr) minmax(280px,.75fr);gap:14px}.dashboard-analysis .card{margin-bottom:0}.year-graph-card,.summary-card{padding:16px}.year-chart{height:330px}.summary-card .metric-list{gap:7px}.summary-card .metric-list div{padding:9px 10px}.summary-card .metric-list span{font-size:.77rem}.summary-card .metric-list strong{font-size:.86rem}.status-title{margin-top:16px}.status-breakdown{gap:6px}.status-breakdown div{padding:7px 8px;font-size:.7rem}.dashboard-leads{margin-top:16px;padding:16px}.dashboard-leads .section-head{margin-bottom:12px}.dashboard-leads th,.dashboard-leads td{padding:10px;font-size:.8rem}.dashboard-leads th{font-size:.66rem}.dashboard-leads .btn{min-height:34px;padding:8px 12px}
@media(max-width:1100px){.dashboard-top,.dashboard-analysis{grid-template-columns:1fr}.dashboard-top .dashboard-hero{min-height:220px}.dashboard-filter{margin-left:0;flex-wrap:wrap}.dashboard-analysis .card{margin-bottom:0}}
@media(max-width:720px){.main{padding:14px}.dashboard-top{gap:12px}.dashboard-top .dashboard-hero{padding:18px;min-height:210px}.availability-widget{padding:12px}.prototype-header.dashboard-toolbar{padding:14px}.dashboard-filter label{min-width:0}.dashboard-stats{gap:10px}.dash-stat{min-height:92px}.year-chart{height:280px}.dashboard-leads{padding:12px}}
.dashboard-hero>div:first-child{align-self:center}.dashboard-top .dashboard-hero h1{max-width:720px;margin:8px 0 10px}.dashboard-top .dashboard-hero p{font-size:.92rem;color:rgba(234,223,200,.78)}.dashboard-top .hero-actions{align-self:flex-end}.dashboard-top .hero-actions .btn{gap:8px}.dashboard-top .hero-actions .btn span{font-size:1.05rem;font-weight:900;line-height:1}.dashboard-top .hero-actions .btn.gold span{font-size:1.25rem}
/* Compact dashboard: avoid empty vertical space */
.dashboard-top .dashboard-hero{min-height:0;padding:20px;align-items:center}.dashboard-top .hero-actions{align-self:center}.availability-widget{align-self:start}.compact-calendar .mini-day{min-height:26px}.dashboard-analysis{align-items:start}.year-chart{height:235px}.chart-empty{min-height:118px;display:grid;place-content:center;text-align:center;border:1px dashed var(--line);border-radius:8px;background:#fbfaf5;color:var(--muted);padding:20px}.chart-empty strong,.chart-empty span{display:block}.chart-empty strong{color:var(--deep);font-size:1rem}.chart-empty span{margin-top:6px;font-size:.82rem}.summary-card .metric-list.compact{grid-template-columns:1fr 1fr}.summary-card .metric-list.compact div{display:block;min-height:54px}.summary-card .metric-list.compact strong{display:block;margin-top:5px;text-align:left}.summary-card .status-breakdown{grid-template-columns:repeat(3,1fr)}
@media(max-width:1100px){.dashboard-top .dashboard-hero{min-height:0}.summary-card .metric-list.compact{grid-template-columns:repeat(3,1fr)}.summary-card .status-breakdown{grid-template-columns:repeat(3,1fr)}}
@media(max-width:560px){.dashboard-top .dashboard-hero{align-items:flex-start}.dashboard-top .hero-actions{align-self:flex-start}.summary-card .metric-list.compact{grid-template-columns:1fr 1fr}.summary-card .status-breakdown{grid-template-columns:1fr 1fr}}
/* Fill dashboard analysis row without dead space */
.dashboard-analysis{align-items:stretch}.dashboard-analysis .year-graph-card,.dashboard-analysis .summary-card{height:100%}.year-graph-card{display:flex;flex-direction:column}.year-graph-card .graph-heading{flex:0 0 auto}.year-graph-card .year-chart{height:auto;min-height:190px;flex:1}.dashboard-leads{margin-top:12px}
@media(max-width:1100px){.dashboard-analysis .year-graph-card,.dashboard-analysis .summary-card{height:auto}.year-graph-card .year-chart{height:230px;flex:none}}
@media(max-width:720px){.year-graph-card .year-chart{height:260px}}
/* Polished dashboard experience */
.admin-dashboard{background:linear-gradient(180deg,#f8f5ee 0,#f1eadf 52%,#f7f1e5 100%)}.admin-dashboard .main{padding:30px}.dashboard-top{grid-template-columns:minmax(0,1.8fr) minmax(330px,.82fr);gap:18px;margin-bottom:14px}.dashboard-top .dashboard-hero{position:relative;overflow:hidden;padding:28px;background:linear-gradient(135deg,#12372e 0,#205747 58%,#d8a153 180%);border:0;box-shadow:0 24px 58px -34px rgba(20,47,40,.9)}.dashboard-top .dashboard-hero:after{content:'';position:absolute;right:-110px;bottom:-160px;width:340px;height:340px;border-radius:50%;background:rgba(255,255,255,.08)}.dashboard-top .dashboard-hero>*{position:relative;z-index:1}.dashboard-top .dashboard-hero h1{font-size:clamp(2rem,3.2vw,3.25rem);line-height:1.04}.hero-pulse{display:flex;flex-wrap:wrap;gap:8px;margin-top:18px}.hero-pulse span{display:inline-flex;align-items:center;gap:7px;min-height:36px;border:1px solid rgba(255,255,255,.18);border-radius:999px;background:rgba(255,255,255,.11);color:#fff6e6;padding:8px 12px;font-size:.82rem;font-weight:700}.hero-pulse strong{color:#fff;font-size:.98rem}.dashboard-top .hero-actions{display:grid;grid-template-columns:1fr;min-width:150px}.dashboard-top .hero-actions .btn{width:100%;box-shadow:none}.availability-widget{border:0;background:rgba(255,255,255,.86);backdrop-filter:blur(8px);box-shadow:0 24px 54px -38px rgba(20,47,40,.85)}.calendar-title h2{font-size:1.2rem}.compact-calendar .mini-day{border-color:rgba(20,47,40,.1);background:#fffdf8;transition:transform .18s ease,box-shadow .18s ease}.compact-calendar a.mini-day:hover{transform:translateY(-1px);box-shadow:0 10px 22px -18px rgba(20,47,40,.7)}.dashboard-brief{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:14px}.dashboard-brief a{display:grid;gap:5px;background:#fff;border:1px solid rgba(20,47,40,.1);border-radius:8px;padding:14px 16px;box-shadow:0 16px 38px -34px rgba(20,47,40,.65)}.dashboard-brief span{color:var(--muted);font-size:.72rem;font-weight:900;text-transform:uppercase}.dashboard-brief strong{color:var(--deep);font-size:.96rem;line-height:1.25}.prototype-header.dashboard-toolbar{border:0;background:#fff;box-shadow:0 18px 48px -38px rgba(20,47,40,.75)}.dashboard-stats{grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.dash-stat{border:0;padding:17px 18px;background:#fff;box-shadow:0 18px 45px -38px rgba(20,47,40,.75);transition:transform .18s ease,box-shadow .18s ease}.dash-stat:hover{transform:translateY(-2px);box-shadow:0 24px 54px -40px rgba(20,47,40,.9)}.dash-stat:before{width:4px}.dash-stat strong{font-size:clamp(1.25rem,2vw,1.75rem);line-height:1.12}.dashboard-analysis{grid-template-columns:minmax(0,1.55fr) minmax(330px,.8fr);gap:14px}.year-graph-card,.summary-card,.dashboard-leads{border:0;background:#fff;box-shadow:0 18px 48px -38px rgba(20,47,40,.75)}.section-head h2{font-size:1.2rem}.year-chart{border:1px solid rgba(20,47,40,.08);border-radius:8px;background:linear-gradient(180deg,#fff 0,#fffaf0 100%);padding:24px 10px 0}.chart-value{font-size:.72rem}.chart-bars .bar{border-radius:6px 6px 0 0}.chart-bars .total{background:linear-gradient(180deg,#efc070,#d99f4e)}.chart-bars .confirmed{background:linear-gradient(180deg,#4d9a78,#2e6b58)}.summary-card{display:grid;align-content:start}.summary-card .metric-list.compact div,.status-breakdown div{border:1px solid rgba(20,47,40,.08);background:#fbfaf5}.dashboard-actions{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:14px 0}.dashboard-actions a{display:grid;grid-template-columns:38px 1fr;grid-template-rows:auto auto;gap:3px 12px;align-items:center;background:#173c32;color:#fff;border-radius:8px;padding:15px;min-height:92px;box-shadow:0 18px 44px -36px rgba(20,47,40,.85)}.dashboard-actions span{grid-row:1/3;width:38px;height:38px;border-radius:8px;display:grid;place-items:center;background:#d9a050;color:#25190b;font-weight:900;font-size:1.1rem}.dashboard-actions strong{font-size:.95rem}.dashboard-actions small{color:#deece4;line-height:1.35}.dashboard-leads .table-wrap{border-color:rgba(20,47,40,.09)}.leads-table th{background:#f7f4ec;color:#627269}.leads-table tbody tr:hover td{background:#fff9ec}.badge{border-radius:7px}.btn{border-radius:8px}.chart-empty{min-height:190px;background:linear-gradient(180deg,#fff,#fff8e9);border-color:rgba(217,160,80,.45)}
@media(max-width:1180px){.dashboard-stats,.dashboard-actions{grid-template-columns:repeat(2,1fr)}.dashboard-brief{grid-template-columns:1fr}}
@media(max-width:760px){.admin-dashboard .main{padding:16px}.dashboard-top{gap:12px}.dashboard-top .dashboard-hero{padding:20px}.dashboard-top .hero-actions{width:100%}.dashboard-top .hero-actions .btn{justify-content:center}.hero-pulse{gap:7px}.hero-pulse span{width:calc(50% - 4px);justify-content:center}.dashboard-stats,.dashboard-actions{grid-template-columns:1fr}.dashboard-actions a{min-height:82px}.dashboard-analysis{gap:12px}.summary-card .metric-list.compact,.summary-card .status-breakdown{grid-template-columns:1fr}.section-head.graph-heading{align-items:flex-start}.graph-legend{width:100%;justify-content:flex-start}.dashboard-leads .section-head{align-items:flex-start;flex-direction:column}.dashboard-leads .section-head .btn{width:100%}}
@media(max-width:440px){.hero-pulse span{width:100%}.calendar-legend{gap:8px}.dashboard-toolbar h2{font-size:1.25rem}}
.admin-dashboard .compact-calendar .mini-day.available{background:#dff5e6;border-color:#74bd8b;color:#145f35}.admin-dashboard .compact-calendar .mini-day.available small{color:#145f35}.admin-dashboard .compact-calendar .mini-day.booked,.admin-dashboard .compact-calendar .mini-day.pending,.admin-dashboard .compact-calendar .mini-day.proposal_sent,.admin-dashboard .compact-calendar .mini-day.confirmed,.admin-dashboard .compact-calendar .mini-day.event_happening{background:#fff4d8;border-color:#e6c879;color:#6f4b00}.admin-dashboard .compact-calendar .mini-day.booked small,.admin-dashboard .compact-calendar .mini-day.pending small,.admin-dashboard .compact-calendar .mini-day.proposal_sent small,.admin-dashboard .compact-calendar .mini-day.confirmed small,.admin-dashboard .compact-calendar .mini-day.event_happening small{color:#6f4b00}.admin-dashboard .compact-calendar .mini-day.unavailable,.admin-dashboard .compact-calendar .mini-day.event_over{background:#f0efeb;border-color:#dedbd2;color:#9a948b}.admin-dashboard .compact-calendar .mini-day.unavailable small,.admin-dashboard .compact-calendar .mini-day.event_over small{color:#9a948b}.admin-dashboard .compact-calendar .mini-day.past{background:#f1f1ef;border-color:#deded9;color:#a09d96}.admin-dashboard .compact-calendar .mini-day.past small{color:#a09d96}.admin-dashboard .calendar-legend .available{background:#2e9b57}.admin-dashboard .calendar-legend .pending,.admin-dashboard .calendar-legend .confirmed{background:#d9a050}.admin-dashboard .calendar-legend .over{background:#cfcfc8}
#tab-terms:checked~.tab-buttons label[for="tab-terms"],#tab-referrals:checked~.tab-buttons label[for="tab-referrals"]{background:var(--deep);color:#fff;border-color:var(--deep)}#tab-terms:checked~.terms-panel,#tab-referrals:checked~.referrals-panel{display:block}.accepted-terms-list{display:grid;gap:12px}.accepted-term{display:grid;grid-template-columns:38px 1fr;gap:12px;border:1px solid var(--line);border-radius:8px;background:#fbfaf5;padding:14px}.term-check{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:#e4f4ec;color:#176244;font-weight:900}.accepted-term strong{display:block;color:var(--deep)}.accepted-term p{margin:5px 0 0;color:var(--muted);line-height:1.5}.accepted-term small{display:block;margin-top:7px;color:#7a6b58;font-weight:700}
html,body{max-width:100%;overflow-x:hidden}img,video,iframe{max-width:100%}button,input,select,textarea{font-size:16px}.btn{min-height:44px;text-align:center}.main,.card,.process-card,.dashboard-hero,.booking-card,.table-wrap{min-width:0}.side{overflow-y:auto}.table-wrap{max-width:100%;-webkit-overflow-scrolling:touch}.tab-buttons,.filters,.dashboard-filter{scrollbar-width:thin}
@media(max-width:820px){
  .shell{grid-template-columns:1fr}
  .side{position:static;height:auto;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;padding:16px}
  .side .brand{grid-column:1/-1;margin-bottom:6px}
  .side a{margin:0;min-height:42px;display:flex;align-items:center}
  .main,.admin-dashboard .main{padding:16px;width:100%;max-width:100%}
  .top,.section-head,.process-title,.booking-grid-toolbar,.package-toolbar,.dashboard-toolbar{align-items:stretch!important;flex-direction:column!important}
  .top-actions,.dashboard-filter{justify-content:flex-start;width:100%}
  .top-actions .btn,.dashboard-filter label,.dashboard-filter select,.dashboard-filter input,.dashboard-filter .btn,.booking-grid-toolbar>.btn,.package-toolbar .btn{width:100%}
  .stats,.dashboard-stats,.dashboard-actions,.dashboard-brief,.dashboard-top,.dashboard-analysis,.dashboard-grid,.help-steps,.summary-strip,.form-grid,.inspection-checklist,.penalty-layout,.payment-entry-form{grid-template-columns:1fr!important}
  .booking-grid{grid-template-columns:1fr}
  .booking-card-head,.booking-card-foot,.quick-status,.search-bar,.compact-search{align-items:stretch;grid-template-columns:1fr!important;flex-direction:column}
  .booking-card-body,.money-grid,.status-breakdown,.summary-card .metric-list.compact{grid-template-columns:1fr!important}
  .money-grid div{border-right:0;border-bottom:1px solid var(--line)}
  .money-grid div:last-child{border-bottom:0}
  .tab-buttons,.filters{display:flex;overflow-x:auto;flex-wrap:nowrap}
  .tab-buttons label,.filters a{flex:0 0 auto}
  .tab-panel,.card,.process-card,.dashboard-leads{padding:16px}
  table{min-width:720px}
  th,td{padding:10px;font-size:.84rem}
  .mini-form,.payment-status-form,.table-status-form{grid-template-columns:1fr;min-width:240px}
  .booking-date-week,.booking-date-grid{grid-template-columns:repeat(7,minmax(30px,1fr));gap:4px}
  .booking-date-cell{min-height:42px;padding:5px;border-radius:6px}
  .booking-date-cell small{display:none}
  .compact-calendar .mini-day small{display:none}
  .year-chart{grid-template-columns:repeat(12,54px);overflow-x:auto;overflow-y:hidden}
}
@media(max-width:460px){
  .side{grid-template-columns:1fr}
  .main,.admin-dashboard .main{padding:12px}
  .card,.process-card,.dashboard-leads,.tab-panel{padding:14px}
  .top h1{font-size:clamp(1.8rem,11vw,2.6rem)}
  body[class^="admin-"] .main>.top h1{font-family:'Inter',sans-serif;font-size:32px;font-weight:600;letter-spacing:-.045em;color:#183b31}
  body[class^="admin-"] .main>.top h1:before{display:block;margin-bottom:7px;font-size:11px;line-height:1;letter-spacing:.16em;font-weight:700;color:#7b8c80}
  body.admin-leads .main>.top h1:before{content:'LEAD MANAGEMENT'}
  body.admin-bookings .main>.top h1:before{content:'BOOKINGS & PAYMENTS'}
  body.admin-packages .main>.top h1:before{content:'VENUE PACKAGES'}
  body.admin-rate-card .main>.top h1:before{content:'PRICING MANAGEMENT'}
  body.admin-terms .main>.top h1:before{content:'VENUE POLICIES'}
  body.admin-reviews .main>.top h1:before{content:'CUSTOMER FEEDBACK'}
  body.admin-gallery .main>.top h1:before{content:'VENUE MEDIA'}
  body.admin-blog-images .main>.top h1:before{content:'CONTENT MEDIA'}
  body.admin-email .main>.top h1:before{content:'MESSAGE CENTER'}
  body.admin-dashboard .dashboard-page-heading h2:before{content:'VENUE OVERVIEW';display:block;margin-bottom:7px;font-size:11px;letter-spacing:.16em;font-weight:700;color:#7b8c80}
  .booking-card-body,.booking-card-head,.booking-card-foot{padding:14px}
  .gallery{grid-template-columns:1fr}
}
.tab-input{width:1px;height:1px;clip-path:inset(50%);overflow:hidden}
@media(min-width:821px) and (max-width:1180px){.payment-entry-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
/* Keep desktop navigation in place while the content pane scrolls. */
@media(min-width:981px){
  body{height:100vh;height:100dvh;overflow:hidden}
  .shell{height:100vh;height:100dvh;min-height:0;grid-template-rows:minmax(0,1fr)}
  .shell>.side{position:fixed;inset:0 auto 0 0;width:250px;height:100vh;height:100dvh;overflow-y:auto;overscroll-behavior:contain;z-index:30;scrollbar-width:thin}
  .shell>.main{position:relative;grid-column:2;height:100%;min-height:0;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;scrollbar-gutter:stable;scroll-padding-block:24px}
}

.rate-charge-controls{padding:18px;border:1px solid var(--line);border-radius:10px;background:#fbfaf5}.rate-charge-controls h3{margin:0;color:var(--deep)}.rate-charge-controls .form-grid{margin-bottom:16px}.rate-charge-controls .rate-refresh{display:flex;align-items:center;gap:8px;align-self:center;font-size:.85rem}.rate-refresh input[type=checkbox]{width:18px;height:18px;margin:0;flex:0 0 18px}.extra-charge-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:16px}.extra-charge-item{padding:12px;background:#fff;border:1px solid var(--line);border-radius:8px}.extra-charge-item>label+label{margin-top:10px}.rate-charge-table{min-width:0;table-layout:fixed}.rate-charge-table th:first-child{width:32%}.rate-charge-table th:last-child{width:24%}.rate-charge-table th,.rate-charge-table td{overflow-wrap:anywhere}.rate-charge-table th:last-child,.rate-charge-table td:last-child{text-align:right}.rate-charge-table tbody tr:last-child{font-weight:800;background:#e9f1e8}.rate-charge-controls>.form-note{font-size:.82rem;line-height:1.6}.pricing-history{margin-top:22px;padding:16px;border:1px solid var(--line);border-radius:8px}.pricing-history summary{font-weight:700;cursor:pointer}.rate-charge-controls input[readonly]{background:#f1f1ec}.rate-charge-controls .table-wrap{margin:14px 0}@media(max-width:820px){.rate-charge-controls{padding:12px}.extra-charge-grid{grid-template-columns:1fr}.rate-charge-table th,.rate-charge-table td{padding:8px;font-size:.76rem}.rate-charge-table th:first-child{width:35%}.rate-charge-table th:last-child{width:30%}}
/* One-row booking overview; smaller screens scroll horizontally without wrapping. */
.booking-overview{display:flex;flex-wrap:nowrap;align-items:stretch;gap:0;max-width:100%;min-width:0;margin:0 0 22px;background:#fff;border:1px solid #dce4db;border-radius:12px;box-shadow:0 8px 24px -18px rgba(20,47,40,.35);overflow-x:auto;overscroll-behavior-x:contain;scrollbar-width:thin;scrollbar-color:#c6a15a #f4f0e7}
.booking-heading-details{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px!important;color:#193b2e!important}
.booking-heading-details span{display:inline-flex;gap:5px;align-items:center;padding:7px 10px;border:1px solid #d9c18a;border-radius:6px;background:#fff9e9;font-size:.84rem;color:#193b2e}
.booking-heading-details strong{font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:#92601e}
.booking-overview__item{flex:1 0 auto;display:flex;flex-direction:column;justify-content:center;gap:8px;min-width:110px;padding:18px 14px;border-right:1px solid #e8ece5;white-space:nowrap}
.booking-overview__item>span{font-size:.59rem;line-height:1.3;letter-spacing:.055em;text-transform:uppercase;font-weight:700;color:#748076}
.booking-overview__item>strong{font-size:.86rem;line-height:1.35;font-weight:800;color:#193b2e;font-variant-numeric:tabular-nums;white-space:nowrap}
.booking-overview__item small{font-size:inherit;font-weight:500;letter-spacing:0}
.booking-overview__identity{border-left:3px solid #d9a050;min-width:126px}
.booking-overview__reference{min-width:max-content;background:#fbfcf8}
.booking-overview__reference>strong{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:.7rem;font-weight:600;letter-spacing:-.025em}
.booking-overview__discount>strong{color:#92601e}
.booking-overview__paid>strong{color:#257549}
.booking-overview__total{background:#f0f5ee;min-width:152px}
.booking-overview__due{min-width:134px;background:#173c2e;border-right:0}
.booking-overview__due>span{color:#e9c67f}
.booking-overview__due>strong{color:#fff;font-size:.98rem}
.booking-overview:focus-visible{outline:2px solid #d9a050;outline-offset:3px}
@media(max-width:820px){.booking-overview__item{padding:15px 12px}.booking-overview{margin-bottom:16px}}
  .side a,.side .admin-logout{display:flex;align-items:center;gap:8px;font-size:.78rem!important;line-height:1.2}.side .nav-icon{width:17px;height:17px;flex:0 0 17px;opacity:.78}.side a.on .nav-icon,.side a:hover .nav-icon,.side .admin-logout:hover .nav-icon{opacity:1}.side .admin-logout{width:100%;text-align:left;padding:8px 10px;border:0;border-radius:8px;background:transparent;color:inherit;font:inherit;cursor:pointer}.side .admin-logout:hover{background:rgba(255,255,255,.08)}
</style>
<?php if ($active === 'dashboard'): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-dashboard.css', 'admin')); ?>"><?php endif; ?>
<?php if ($active === 'referrals'): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-referrals.css', 'admin')); ?>"><?php endif; ?>
<link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-readability.css', 'admin')); ?>">
<?php if (in_array($active, ['packages','rate-card','terms'], true)): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-packages.css', 'admin')); ?>"><?php endif; ?>
<?php if (in_array($active, ['rate-card','terms'], true)): ?><script src="<?php echo h(app_url('../assets/admin-list-reorder.js', 'admin')); ?>" defer></script><?php endif; ?>
<?php if ($active === 'bookings' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'bookings.php'): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-bookings.css', 'admin')); ?>"><?php endif; ?>
<?php if (in_array($active, ['rate-card','terms','reviews','gallery','blog-images','leads'], true)): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-management-compact.css', 'admin')); ?>"><?php endif; ?>
<?php if ($active === 'dashboard'): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-dashboard-compact.css', 'admin')); ?>"><?php endif; ?>
<?php if ($active === 'email'): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-email.css', 'admin')); ?>"><?php endif; ?>
<?php if ($active === 'vendors'): ?><link rel="stylesheet" href="<?= h(app_url('../assets/admin-vendors.css', 'admin')) ?>"><?php endif; ?>
<?php if (in_array($active, ['employees', 'employee-profile'], true)): ?><link rel="stylesheet" href="<?= h(app_url('../assets/admin-employees.css', 'admin')) ?>"><?php endif; ?>
<?php if ($description !== null || in_array($active, ['referrals', 'vendors', 'employees', 'employee-profile'], true)): ?><link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-screen-header.css', 'admin')); ?>"><?php endif; ?>
<?php if (in_array($active, ['leads','bookings','packages','rate-card','terms','reviews','client-login-logs','gallery','blog-images','email','referrals'], true)): ?>
<link rel="stylesheet" href="<?php echo h(app_url('../assets/admin-search.css', 'admin')); ?>">
<script src="<?php echo h(app_url('../assets/admin-search.js', 'admin')); ?>" defer></script>
<?php endif; ?>
<style>
.admin-packages .package-table th{font-size:8px!important;padding:7px!important}.admin-packages .package-table td{font-size:9px!important;padding:6px!important}.admin-packages .package-table input,.admin-packages .package-table textarea{font-size:10px!important;padding:6px 7px!important}.admin-packages .package-table .package-active-check{font-size:9px!important}.admin-packages .package-table-help{font-size:10px!important}.admin-packages .package-toolbar .btn,.admin-packages .package-filters a{font-size:9px!important}
.admin-packages .package-toolbar{display:flex;align-items:center;justify-content:space-between}.admin-packages .package-toolbar>#addPackage{display:inline-flex!important;margin-left:auto}
.admin-packages .package-save-bar{display:flex;align-items:center;justify-content:flex-end;gap:12px}.admin-packages .package-save-bar>span{margin-right:auto}.admin-packages #savePackages{margin-left:auto}
.payment-breakdown-input{width:125px;max-width:100%;margin:0;padding:0;border:0;border-radius:0;background:transparent;box-shadow:none;text-align:right;font:inherit;font-weight:700;color:inherit}.payment-breakdown-input:focus{outline:1px dotted currentColor;outline-offset:2px}
.mobile-admin-menu-toggle,.admin-sidebar-backdrop{display:none}
@media(max-width:980px){
  body .shell{display:block;min-height:100vh}
  .mobile-admin-menu-toggle{position:fixed;display:flex;align-items:center;gap:8px;top:10px;left:10px;z-index:1002;border:1px solid #dbe4da;border-radius:9px;background:#173c30;color:#fff;padding:9px 12px;font:600 13px/1.2 Inter,sans-serif;box-shadow:0 4px 16px #18372d30;cursor:pointer}
  .mobile-admin-menu-toggle span:first-child{font-size:17px;line-height:1}
  .admin-sidebar-backdrop{position:fixed;inset:0;z-index:1000;display:block;border:0;background:rgba(8,24,19,.52);opacity:0;visibility:hidden;transition:opacity .22s ease,visibility .22s ease}
  body.admin-menu-open{overflow:hidden}
  body.admin-menu-open .admin-sidebar-backdrop{opacity:1;visibility:visible}
  body .shell>.side{position:fixed!important;inset:0 auto 0 0;width:min(320px,86vw);height:100vh;height:100dvh;max-height:100dvh;z-index:1001;display:flex!important;flex-direction:column;align-items:stretch;gap:2px;padding:18px 16px 20px;overflow-x:hidden;overflow-y:auto;overscroll-behavior:contain;transform:translateX(-105%);transition:transform .24s ease;box-shadow:16px 0 40px #091b15aa}
  body.admin-menu-open .shell>.side{transform:translateX(0)}
  body .shell>.side .brand{flex:0 0 auto;grid-column:auto;margin:0 0 18px;padding:2px 4px}
  body .shell>.side>a{flex:0 0 auto;width:100%;min-height:46px;margin:0;padding:11px 12px;display:flex;align-items:center;gap:11px}
  body .shell>.side form{margin-top:auto;padding-top:12px}
  body .shell>.side .admin-logout{min-height:44px}
  body .shell>.main{padding-top:68px}
  .mobile-admin-menu-toggle{min-height:44px}
  body .shell>.side{padding-top:64px;visibility:hidden}
  body.admin-menu-open .shell>.side{visibility:visible}
}
@media(prefers-reduced-motion:reduce){.admin-sidebar-backdrop,.shell>.side,.mobile-admin-menu-toggle{transition:none!important}}
.delete-icon{background:#bd453d;color:#fff;border:0;box-shadow:0 6px 14px -8px rgba(189,69,61,.9)}.delete-icon:before{content:'';position:absolute;left:11px;top:12px;width:14px;height:14px;border:2px solid currentColor;border-top:0;border-radius:1px 1px 3px 3px}.delete-icon:after{content:'';position:absolute;left:9px;top:9px;width:18px;height:2px;background:currentColor;box-shadow:5px -3px 0 -0.5px currentColor}
.main .admin-table-pagination{display:flex;justify-content:flex-end;align-items:center;flex-wrap:wrap;gap:9px;margin:12px 0 2px;color:#68766c;font:500 12px/1.3 Inter,sans-serif;font-variant-numeric:tabular-nums}
.main .admin-table-pagination>span:first-child{white-space:nowrap;padding:0 3px}
.main .admin-table-pagination>span:last-child{display:inline-flex;align-items:center;gap:8px;padding:4px 5px 4px 10px;border:1px solid #e1e7dc;border-radius:9px;background:#fff;box-shadow:0 3px 10px rgba(28,55,39,.05);white-space:nowrap}
.main .admin-table-pagination>span:last-child>span{color:#425a49;font-weight:700}
.main .admin-table-pagination button{display:inline-grid;place-items:center;width:30px;height:30px;padding:0;border:1px solid #dfe7da;border-radius:7px;background:#f8faf6;color:#31543b;font:600 20px/1 Inter,sans-serif;cursor:pointer;transition:background .16s ease,border-color .16s ease,color .16s ease}
.main .admin-table-pagination button:hover:not(:disabled){background:#eaf2e8;border-color:#bdcfb9;color:#204638}
.main .admin-table-pagination button:disabled{background:#f5f6f2;color:#a0aaa0;opacity:1;cursor:default}
@media(max-width:480px){.main .admin-table-pagination{gap:6px;font-size:11px}.main .admin-table-pagination>span:last-child{gap:5px;padding-left:7px}.main .admin-table-pagination button{width:28px;height:28px}}
</style></head>
<body class="admin-<?php echo h($active); ?>">
<div class="shell">
<button class="mobile-admin-menu-toggle" id="adminMenuToggle" type="button" aria-expanded="false" aria-controls="adminSidebar" aria-label="Open navigation"><span aria-hidden="true">☰</span><span>Menu</span></button>
<button class="admin-sidebar-backdrop" id="adminSidebarBackdrop" type="button" tabindex="-1" aria-label="Close navigation"></button>
<aside class="side" id="adminSidebar" aria-label="Admin navigation">
  <div class="brand"><img src="<?= h(app_url('assets/anantha-lotus.png')) ?>" width="288" height="282" alt=""><strong><?= $isEmployee ? 'Anantha Staff' : 'Anantha Admin' ?></strong></div>
  <?php
    $navigation = ['dashboard' => 'Dashboard', 'leads' => 'Leads', 'bookings' => 'Bookings & Payments', 'vendors' => 'Vendors',
        'employees' => 'Employees', 'packages' => 'Packages', 'referrals' => 'Referrals & Logs', 'rate-card' => 'Rate Card',
        'terms' => 'Terms', 'reviews' => 'Reviews', 'client-login-logs' => 'Client login logs', 'gallery' => 'Gallery', 'blog-images' => 'Blog Images'];
    if ($isEmployee) {
        $navigation = ['employee-profile' => 'My profile'] + array_filter(employee_screens(),
            static fn(string $screen): bool => employee_can_access($admin, $screen), ARRAY_FILTER_USE_KEY);
    }
    foreach ($navigation as $screen => $label):
  ?>
    <a class="<?= $active === $screen ? 'on' : '' ?>" href="<?= h(app_url($screen . '.php', 'admin')) ?>"><?= admin_nav_icon($screen === 'client-login-logs' ? 'reviews' : $screen) ?><?= h($label) ?></a>
  <?php endforeach; ?>
  <a href="<?php echo h(app_url('../availability.php', 'admin')); ?>" target="_blank"><?php echo admin_nav_icon('calendar'); ?>Public Calendar</a>
  <?php if (!$isEmployee): ?><a class="<?= $active === 'email' ? 'on' : '' ?>" href="<?= h(app_url('email.php', 'admin')) ?>"><?= admin_nav_icon('email') ?>Email &amp; Logs</a><?php endif; ?>
  <form method="POST" action="<?php echo h(app_url('logout.php','admin')); ?>"><button type="submit" class="admin-logout"><?php echo admin_nav_icon('logout'); ?>Logout</button></form>
</aside>
<?php if ($documentPreviews) document_preview_dialog(); ?>
<main class="main" id="adminMain" tabindex="0" aria-label="Admin content">
<?php
if ($description !== null) {
    admin_screen_header($title, $description, $isEmployee ? null : admin_export_url($active, $_GET), 'Download Excel', $headerActions);
}
$exportScreen = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'), '.php');
if (!$isEmployee && $exportScreen === 'booking-form'):
    $exportHref = admin_export_url($exportScreen, $_GET);
?>
<div class="admin-export-toolbar"><span>Export the current screen data and filters</span><a class="btn gold" href="<?php echo h($exportHref); ?>"><i class="fa-solid fa-file-excel" aria-hidden="true"></i> Download Excel</a></div>
<style>.admin-export-toolbar{display:flex;justify-content:flex-end;align-items:center;gap:12px;margin:0 0 14px;color:#66736d;font-size:.8rem}.admin-export-toolbar .btn{gap:8px;text-decoration:none}@media(max-width:640px){.admin-export-toolbar{justify-content:stretch;flex-direction:column;align-items:stretch}.admin-export-toolbar .btn{width:100%}}</style>
<?php endif; ?>
<?php
    return $admin;
}

function admin_page_end(): void
{
    ?>
</main>
</div>
<script>
  (() => {
    const toggle = document.getElementById('adminMenuToggle');
    const sidebar = document.getElementById('adminSidebar');
    const backdrop = document.getElementById('adminSidebarBackdrop');
    const main = document.getElementById('adminMain');
    if (!toggle || !sidebar || !backdrop || !main) return;
    const compact = window.matchMedia('(max-width: 980px)');
    const setMenu = (isOpen) => {
      document.body.classList.toggle('admin-menu-open', isOpen);
      main.inert = isOpen;
      toggle.setAttribute('aria-expanded', String(isOpen));
      toggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
      toggle.querySelector('span:last-child').textContent = isOpen ? 'Close' : 'Menu';
      if (isOpen) {
        (sidebar.querySelector('a.on') ?? sidebar.querySelector('a'))?.focus();
      } else if (compact.matches) {
        toggle.focus({ preventScroll: true });
      }
    };
    const closeMenu = () => { if (toggle.getAttribute('aria-expanded') === 'true') setMenu(false); };
    toggle.addEventListener('click', () => setMenu(toggle.getAttribute('aria-expanded') !== 'true'));
    backdrop.addEventListener('click', closeMenu);
    sidebar.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMenu));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closeMenu(); });
    compact.addEventListener('change', () => { if (!compact.matches) closeMenu(); });
  })();
  (() => {
    const ignored = ['rate-charge-table','compact-calendar','booking-date-grid','reviews-table','admin-reorder-table','package-table','referral-codes-table','referral-logs-table','mail-history'];
    document.querySelectorAll('.main .table-wrap table').forEach((table) => {
      if (ignored.some((name) => table.classList.contains(name)) || table.dataset.adminEnhanced) return;
      const head = table.tHead?.rows[table.tHead.rows.length - 1], body = table.tBodies[0];
      if (!head || !body) return;
      const readRows = () => [...body.rows].filter((row) => row.querySelectorAll('td').length > 1);
      let rows = readRows();
      const refreshable = table.hasAttribute('data-admin-refreshable');
      if (!rows.length && !refreshable) return;
      table.dataset.adminEnhanced = '1';
      const hasHeaderSerial = ['no.', 'sl. no.'].includes(head.firstElementChild?.textContent.trim().toLowerCase());
      if (!hasHeaderSerial) { const serial = document.createElement('th'); serial.textContent = 'No.'; serial.scope = 'col'; serial.style.width = '52px'; head.insertBefore(serial, head.firstElementChild); }
      [...head.cells].forEach((cell, index) => { if (index === 0 || cell.textContent.trim().toLowerCase() === 'action') return; cell.classList.add('admin-sortable'); cell.addEventListener('click', () => { const ascending = !cell.classList.contains('is-asc'); [...head.cells].forEach((item) => item.classList.remove('is-asc','is-desc')); cell.classList.add(ascending ? 'is-asc' : 'is-desc'); rows.sort((a,b) => (a.cells[index]?.innerText || '').localeCompare(b.cells[index]?.innerText || '', undefined, {numeric:true,sensitivity:'base'}) * (ascending ? 1 : -1)); rows.forEach((row) => body.appendChild(row)); render(); }); });
      const pager = document.createElement('div'); pager.className = 'admin-table-pagination'; table.parentElement.after(pager); let page = 1; const size = 10;
      const hideSinglePage = table.hasAttribute('data-admin-hide-single-page-pagination');
      const render = () => {
        const pages = Math.ceil(rows.length / size);
        const showPagination = pages > 0 && (!hideSinglePage || pages > 1);
        pager.style.display = showPagination ? '' : 'none';
        if (!rows.length) return;
        page = Math.min(page, pages);
        rows.forEach((row, index) => {
          row.style.display = index >= (page - 1) * size && index < page * size ? '' : 'none';
          let serial = row.cells[0].querySelector('.grid-row-number');
          if (!serial) {
            serial = row.cells[0];
            if (!serial.classList.contains('admin-row-number')) {
              serial = document.createElement('td');
              serial.className = 'admin-row-number';
              row.insertBefore(serial, row.firstElementChild);
            }
          }
          serial.textContent = String(index + 1);
        });
        if (!showPagination) return;
        pager.innerHTML = `<span>Showing ${(page - 1) * size + 1}–${Math.min(page * size, rows.length)} of ${rows.length}</span><span><button type="button" data-prev aria-label="Previous page" title="Previous page">&lsaquo;</button> <span>Page ${page} of ${pages}</span> <button type="button" data-next aria-label="Next page" title="Next page">&rsaquo;</button></span>`;
        const previous = pager.querySelector('[data-prev]');
        const next = pager.querySelector('[data-next]');
        previous.disabled = page === 1;
        next.disabled = page === pages;
        previous.onclick = () => { page--; render(); };
        next.onclick = () => { page++; render(); };
      };
      if (refreshable) {
        table.addEventListener('admin:rows-replaced', () => {
          rows = readRows();
          page = 1;
          [...head.cells].forEach((cell) => cell.classList.remove('is-asc', 'is-desc'));
          render();
        });
      }
      render();
    });
  })();
  document.querySelectorAll('a[href^="#add-"]').forEach((trigger) => {
    trigger.addEventListener('click', (event) => {
      const panel = document.querySelector(trigger.getAttribute('href'));
      if (!panel || panel.tagName.toLowerCase() !== 'details') return;
      event.preventDefault();
      panel.open = true;
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      const firstField = panel.querySelector('input, select, textarea, button');
      if (firstField) {
        setTimeout(() => firstField.focus({ preventScroll: true }), 250);
      }
    });
  });
</script>
</body>
</html>
<?php
    ob_end_flush();
}

function flash_message(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $message = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($message) ? $message : [];
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function show_flash(): void
{
    $flash = flash_message();
    if ($flash) {
        $class = ($flash['type'] ?? '') === 'error' ? 'err' : 'ok';
        echo '<div class="msg ' . $class . '">' . h($flash['message'] ?? '') . '</div>';
    }
}


