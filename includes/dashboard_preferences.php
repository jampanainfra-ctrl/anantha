<?php
function ensure_dashboard_preferences_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS dashboard_preferences (
        owner_type ENUM('admin','client') NOT NULL,
        owner_key VARCHAR(80) NOT NULL,
        preferences_json TEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (owner_type, owner_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function dashboard_widget_keys(string $type): array
{
    return $type === 'admin' ? ['overview','brief','filters','stats','analysis','actions','bookings'] : ['summary','upcoming','history'];
}

function dashboard_item_groups(): array
{
    return [
        'workspace'=>['section.overview','section.brief','section.filters','section.stats','section.analysis','section.actions','section.bookings'],
        'top'=>['overview.hero','overview.calendar'],
        'hero'=>['overview.greeting','overview.pulse','overview.payment','overview.actions'],
        'pulse'=>['pulse.followups','pulse.fybookings','pulse.booked'],
        'calendar'=>['calendar.title','calendar.days','calendar.legend'],
        'brief'=>['brief.attention','brief.next','brief.reviews'],
        'filters'=>['filters.title','filters.controls'],
        'stats'=>['stats.lead_followups','stats.interested','stats.pending','stats.upcoming','stats.payments','stats.reviews','stats.balance'],
        'analysis'=>['analysis.payments','analysis.chart','analysis.month'],
        'month'=>['month.enquiries','month.booked','month.pending','month.cancelled','month.payments'],
        'fy_status'=>['fy_status.pending','fy_status.confirmed','fy_status.event_over','fy_status.cancelled'],
        'actions'=>['actions.create','actions.upcoming','actions.calendar','actions.gallery','actions.packages','actions.enquiry'],
        'bookings'=>['bookings.heading','bookings.table'],
    ];
}

function dashboard_optional_items(): array
{
    return ['stats.balance', 'actions.packages', 'actions.enquiry'];
}

function dashboard_admin_item_preferences(array $input): array
{
    $groups = dashboard_item_groups();
    $defaults = [];
    foreach ($groups as $group => $keys) {
        foreach ($keys as $key) $defaults[$key] = $group;
    }
    $owners = [
        'top' => 'section.overview', 'hero' => 'overview.hero', 'calendar' => 'overview.calendar',
        'pulse' => 'overview.pulse', 'brief' => 'section.brief', 'filters' => 'section.filters',
        'stats' => 'section.stats', 'analysis' => 'section.analysis', 'month' => 'analysis.month',
        'fy_status' => 'analysis.month', 'actions' => 'section.actions', 'bookings' => 'section.bookings',
    ];
    $storedLocations = is_array($input['item_location'] ?? null) ? $input['item_location'] : [];
    $locations = $defaults;
    foreach ($defaults as $key => $default) {
        $destination = $storedLocations[$key] ?? $default;
        if ($default !== 'workspace' && is_string($destination) && isset($groups[$destination])) {
            $locations[$key] = $destination;
        }
    }
    // Restore the default location for every item whose destination chain contains a cycle.
    do {
        $invalid = [];
        foreach ($locations as $key => $group) {
            $visited = [$key => true];
            while (isset($owners[$group])) {
                $parent = $owners[$group];
                if (isset($visited[$parent])) {
                    $invalid[$key] = $defaults[$key];
                    break;
                }
                $visited[$parent] = true;
                $group = $locations[$parent];
            }
        }
        $locations = array_replace($locations, $invalid);
    } while ($invalid);
    $hidden = dashboard_preference_keys($input['item_hidden'] ?? [], array_keys($defaults));
    foreach (dashboard_optional_items() as $key) {
        if (!array_key_exists($key, $storedLocations)) $hidden[] = $key;
    }
    $storedOrder = is_array($input['item_order'] ?? null) ? $input['item_order'] : [];
    if (!array_key_exists('workspace', $storedOrder)) {
        $widgetKeys = dashboard_widget_keys('admin');
        $storedOrder['workspace'] = array_map(static fn($key) => 'section.' . $key, dashboard_preference_keys($input['order'] ?? [], $widgetKeys));
        foreach (dashboard_preference_keys($input['hidden'] ?? [], $widgetKeys) as $key) $hidden[] = 'section.' . $key;
    }
    $order = [];
    foreach ($groups as $group => $_) {
        $eligible = array_keys($locations, $group, true);
        $requested = dashboard_preference_keys($storedOrder[$group] ?? [], $eligible);
        $order[$group] = array_merge($requested, array_values(array_diff($eligible, $requested)));
    }
    $layouts = [];
    foreach (array_keys($defaults) as $key) {
        $value = $input['item_layout'][$key] ?? null;
        if (!is_array($value)) continue;
        $layout = [];
        foreach ([
            'width' => ['quarter','third','half','wide','full'],
            'height' => ['short','normal','tall'],
            'align' => ['left','center','right','stretch'],
        ] as $property => $allowed) {
            if (in_array($value[$property] ?? null, $allowed, true)) $layout[$property] = $value[$property];
        }
        if ($layout) $layouts[$key] = $layout;
    }
    return [
        'item_order' => $order,
        'item_location' => $locations,
        'item_hidden' => array_values(array_unique($hidden)),
        'item_layout' => $layouts,
    ];
}

function dashboard_preference_keys(mixed $values, array $allowed): array
{
    if (!is_array($values)) return [];
    return array_values(array_unique(array_filter($values, static fn($value) => is_string($value) && in_array($value, $allowed, true))));
}

function dashboard_preferences_read(string $type, string $key): array
{
    ensure_dashboard_preferences_schema();
    $stmt = db()->prepare('SELECT preferences_json FROM dashboard_preferences WHERE owner_type=? AND owner_key=?');
    $stmt->execute([$type, $key]);
    $decoded = json_decode((string) $stmt->fetchColumn(), true);
    return dashboard_normalize_preferences($type, is_array($decoded) ? $decoded : []);
}

function dashboard_normalize_preferences(string $type, array $input): array
{
    $allowed = dashboard_widget_keys($type);
    $order = dashboard_preference_keys($input['order'] ?? [], $allowed);
    $preferences = [
        'order' => array_merge($order, array_values(array_diff($allowed, $order))),
        'hidden' => dashboard_preference_keys($input['hidden'] ?? [], $allowed),
    ];
    return $type === 'admin' ? $preferences + dashboard_admin_item_preferences($input) : $preferences;
}

function dashboard_preferences_save(string $type, string $key, array $input): array
{
    $previous = dashboard_preferences_read($type, $key);
    $provided = array_filter(array_intersect_key($input, $previous), 'is_array');
    $preferences = dashboard_normalize_preferences($type, array_replace($previous, $provided));
    db()->prepare('INSERT INTO dashboard_preferences(owner_type,owner_key,preferences_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE preferences_json=VALUES(preferences_json)')
        ->execute([$type, $key, json_encode($preferences, JSON_THROW_ON_ERROR)]);
    return $preferences;
}
