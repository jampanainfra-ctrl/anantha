<?php

const DEFAULT_BOOKING_OCCASIONS = [
    'Wedding', 'Reception', 'Engagement', 'Haldi', 'Mehendi', 'Sangeet',
    'Birthday', 'Anniversary', 'Family celebration', 'Corporate gathering',
];

function ensure_booking_occasion_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    db()->exec('CREATE TABLE IF NOT EXISTS booking_occasions (
        name VARCHAR(120) NOT NULL PRIMARY KEY
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ready = true;
}

function booking_occasion_options(bool $databaseReady, string $current = ''): array
{
    $options = DEFAULT_BOOKING_OCCASIONS;
    if ($databaseReady) {
        ensure_booking_occasion_schema();
        $custom = db()->query('SELECT name FROM booking_occasions ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        $options = array_merge($options, $custom);
    }
    // Keep historical values selectable on their own record.
    if ($current !== '' && !in_array($current, $options, true)) {
        $options[] = $current;
    }
    return $options;
}

function save_custom_booking_occasion(mixed $name): string
{
    $name = is_string($name) ? trim($name) : '';
    if ($name === '') {
        throw new RuntimeException('Please enter the custom occasion.');
    }
    if (!preg_match('/\A[^<>\x00-\x1f\x7f]{1,120}\z/u', $name) || strcasecmp($name, '__other__') === 0) {
        throw new RuntimeException('Please enter a valid occasion name up to 120 characters.');
    }

    foreach (DEFAULT_BOOKING_OCCASIONS as $default) {
        if (strcasecmp($name, $default) === 0) {
            return $default;
        }
    }

    // The unique key keeps repeat saves and concurrent additions idempotent.
    db()->prepare('INSERT INTO booking_occasions (name) VALUES (?) ON DUPLICATE KEY UPDATE name = name')->execute([$name]);
    $saved = db()->prepare('SELECT name FROM booking_occasions WHERE name = ?');
    $saved->execute([$name]);
    return (string) $saved->fetchColumn();
}
