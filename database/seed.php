<?php
declare(strict_types=1);
/**
 * Creates the schema and the sample records from Assignment 1.
 *   php database/seed.php           create/refresh reference data (keeps existing requests)
 *   php database/seed.php --fresh   delete the database file first
 */
$path = getenv('GREENLOOP_DB') ?: __DIR__ . '/greenloop.sqlite';
if (in_array('--fresh', $argv ?? [], true) && is_file($path)) { unlink($path); }

$pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

$materials = [
    ['paper', 'Paper & newspaper', 40], ['cardboard', 'Cardboard', 30], ['plastic', 'Plastic bottles', 60],
    ['glass', 'Glass', 10], ['metal', 'Metal & cans', 120], ['ewaste', 'Small e-waste', 150],
];
// id, zone, day, time, capacity, already booked by others, max kg per request, accepted materials
$slots = [
    [1, 'Satellite Town',      'Monday',    '09:00–11:00', 8,  5, 40, ['paper', 'cardboard', 'plastic']],
    [2, 'Satellite Town',      'Thursday',  '15:00–17:00', 6,  6, 50, ['glass', 'metal', 'plastic']],
    [3, 'Saddar',              'Tuesday',   '10:00–12:00', 10, 4, 60, ['paper', 'cardboard', 'metal', 'ewaste']],
    [4, 'Bahria Town Phase 4', 'Wednesday', '08:00–10:00', 12, 9, 45, ['plastic', 'glass', 'metal']],
    [5, 'Chaklala Scheme III', 'Friday',    '14:00–16:00', 5,  2, 30, ['paper', 'plastic', 'ewaste']],
    [6, 'Westridge',           'Saturday',  '09:30–11:30', 8,  7, 55, ['cardboard', 'paper', 'glass', 'metal']],
    [7, 'Saddar',              'Saturday',  '16:00–18:00', 6,  1, 35, ['plastic', 'glass', 'ewaste']],
    [8, 'Bahria Town Phase 4', 'Monday',    '17:00–19:00', 10, 3, 40, ['paper', 'cardboard']],
];

$pdo->beginTransaction();
$m = $pdo->prepare('INSERT OR REPLACE INTO materials (code, label, rate_per_kg) VALUES (?, ?, ?)');
foreach ($materials as $row) { $m->execute($row); }

$s  = $pdo->prepare('INSERT OR REPLACE INTO slots (id, zone, day, time_range, capacity, base_booked, max_kg) VALUES (?, ?, ?, ?, ?, ?, ?)');
$sm = $pdo->prepare('INSERT OR IGNORE INTO slot_materials (slot_id, material) VALUES (?, ?)');
foreach ($slots as $row) {
    $mats = array_pop($row);
    $s->execute($row);
    foreach ($mats as $code) { $sm->execute([$row[0], $code]); }
}
$pdo->commit();
echo "Database ready: $path (" . count($materials) . " materials, " . count($slots) . " slots)\n";
