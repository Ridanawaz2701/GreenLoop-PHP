<?php
declare(strict_types=1);

/* =========================================================
   Data access + validation for GreenLoop (PDO, prepared statements only)
   ========================================================= */

function materials_map(): array
{
    $out = [];
    foreach (db()->query('SELECT code, label, rate_per_kg FROM materials ORDER BY rowid') as $r) {
        $out[$r['code']] = ['label' => $r['label'], 'rate' => (int) $r['rate_per_kg']];
    }
    return $out;
}

function zones_list(): array
{
    return db()->query('SELECT DISTINCT zone FROM slots ORDER BY zone')->fetchAll(PDO::FETCH_COLUMN);
}

/** Escape % and _ so user text in LIKE is matched literally. */
function like_escape(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

/** Slots with live booked counts. $f = zone, day, material, q (strings), available (bool). */
function list_slots(array $f = [], ?int $onlyId = null): array
{
    $q = trim((string) ($f['q'] ?? ''));
    $sql = 'SELECT * FROM (
              SELECT s.id, s.zone, s.day, s.time_range, s.capacity, s.max_kg,
                     s.base_booked + (SELECT COUNT(*) FROM pickup_requests r WHERE r.slot_id = s.id) AS booked
              FROM slots s
              WHERE (:zone = \'\' OR s.zone = :zone)
                AND (:day = \'\' OR s.day = :day)
                AND (:id = 0 OR s.id = :id)
                AND (:material = \'\' OR EXISTS (SELECT 1 FROM slot_materials sm WHERE sm.slot_id = s.id AND sm.material = :material))
                AND (:q = \'\' OR s.zone LIKE :like ESCAPE \'\\\' OR s.day LIKE :like ESCAPE \'\\\' OR s.time_range LIKE :like ESCAPE \'\\\'
                     OR EXISTS (SELECT 1 FROM slot_materials sm JOIN materials m ON m.code = sm.material
                                WHERE sm.slot_id = s.id AND m.label LIKE :like ESCAPE \'\\\'))
            ) WHERE (:avail = 0 OR capacity > booked)
            ORDER BY id';
    $st = db()->prepare($sql);
    // bindValue with explicit types: execute([...]) would bind integers as text, and in SQLite '0' = 0 is false.
    $st->bindValue(':zone', (string) ($f['zone'] ?? ''));
    $st->bindValue(':day', (string) ($f['day'] ?? ''));
    $st->bindValue(':id', $onlyId ?? 0, PDO::PARAM_INT);
    $st->bindValue(':material', (string) ($f['material'] ?? ''));
    $st->bindValue(':q', $q);
    $st->bindValue(':like', '%' . like_escape($q) . '%');
    $st->bindValue(':avail', !empty($f['available']) ? 1 : 0, PDO::PARAM_INT);
    $st->execute();
    $slots = $st->fetchAll();

    $mats = [];
    foreach (db()->query('SELECT slot_id, material FROM slot_materials ORDER BY material') as $r) {
        $mats[(int) $r['slot_id']][] = $r['material'];
    }
    foreach ($slots as &$s) {
        $s['id'] = (int) $s['id']; $s['capacity'] = (int) $s['capacity'];
        $s['max_kg'] = (int) $s['max_kg']; $s['booked'] = (int) $s['booked'];
        $s['space_left'] = max(0, $s['capacity'] - $s['booked']);
        $s['materials'] = $mats[$s['id']] ?? [];
    }
    return $slots;
}

function normalise_phone(string $p): string { return str_replace('-', '', $p); }

/** Estimated credit: weight split evenly across materials, times each rate/kg. */
function calc_credit(array $codes, float $weight, array $rates): int
{
    if (!$codes || $weight <= 0) { return 0; }
    $share = $weight / count($codes);
    $sum = 0.0;
    foreach ($codes as $c) { $sum += $rates[$c]['rate'] * $share; }
    return (int) round($sum);
}

/**
 * Server-side validation. Returns [cleanData, errors]. Errors are keyed by field.
 * Types are checked strictly because JSON can carry arrays/objects/null where text is expected.
 */
function validate_request_input(array $in, array $materialMap): array
{
    $e = [];
    $str = static fn($k) => isset($in[$k]) && is_string($in[$k]) ? trim($in[$k]) : null;

    $name = $str('name');
    if ($name === null || text_len($name) < 3 || text_len($name) > 60) {
        $e['name'] = 'Enter your full name (3 to 60 characters).';
    }
    $phone = $str('phone');
    if ($phone === null || !preg_match('/^03\d{2}-?\d{7}$/', $phone)) {
        $e['phone'] = 'Enter a valid mobile number like 0300-1234567.';
    }
    $address = $str('address');
    if ($address === null || text_len($address) < 8 || text_len($address) > 120) {
        $e['address'] = 'Enter a pickup address (8 to 120 characters).';
    }
    $notes = array_key_exists('notes', $in) && $in['notes'] !== null ? $str('notes') : '';
    if ($notes === null || text_len($notes) > 200) {
        $e['notes'] = 'Notes must be text of at most 200 characters.';
    }
    $slotId = $in['slot_id'] ?? null;
    if (is_string($slotId) && ctype_digit($slotId)) { $slotId = (int) $slotId; }
    if (!is_int($slotId) || $slotId < 1) {
        $e['slot_id'] = 'Choose a pickup slot.';
    }
    $mats = $in['materials'] ?? null;
    if (!is_array($mats) || !array_is_list($mats) || count($mats) === 0) {
        $e['materials'] = 'Select at least one material.';
        $mats = [];
    } else {
        foreach ($mats as $m) {
            if (!is_string($m) || !isset($materialMap[$m])) { $e['materials'] = 'One or more materials are not recognised.'; break; }
        }
        $mats = array_values(array_unique(array_filter($mats, 'is_string')));
    }
    $weight = $in['weight'] ?? null;
    if (is_string($weight) && is_numeric($weight)) { $weight = (float) $weight; }
    if ((!is_int($weight) && !is_float($weight)) || $weight < 1 || $weight > 200) {
        $e['weight'] = 'Estimated weight must be a number between 1 and 200 kg.';
    }

    $clean = [
        'name' => (string) $name, 'phone' => normalise_phone((string) $phone), 'address' => (string) $address,
        'notes' => (string) $notes, 'slot_id' => is_int($slotId) ? $slotId : 0,
        'materials' => $mats, 'weight' => is_numeric($weight) ? round((float) $weight, 1) : 0.0,
    ];
    return [$clean, $e];
}

/** Rules that need the database: capacity, accepted materials, load limit, duplicates, same-day clash. */
function check_rules(array $c, array $materialMap, int $excludeId = 0): array
{
    $e = [];
    $slots = list_slots([], $c['slot_id']);
    if (!$slots) { return ['slot_id' => 'That pickup slot does not exist.']; }
    $slot = $slots[0];

    // When editing, the request's own place in this slot must not count against capacity.
    $own = 0;
    if ($excludeId > 0) {
        $st = db()->prepare('SELECT COUNT(*) FROM pickup_requests WHERE id = :id AND slot_id = :slot');
        $st->execute([':id' => $excludeId, ':slot' => $slot['id']]);
        $own = (int) $st->fetchColumn();
    }
    if ($slot['space_left'] + $own <= 0) {
        $e['slot_id'] = 'That slot is fully booked. Pick another slot.';
    }
    $rejected = array_diff($c['materials'], $slot['materials']);
    if ($rejected) {
        $labels = array_map(static fn($m) => $materialMap[$m]['label'] ?? $m, $rejected);
        $e['materials'] = 'This slot does not accept: ' . implode(', ', $labels) . '.';
    }
    if ($c['weight'] > $slot['max_kg']) {
        $e['weight'] = "Load of {$c['weight']} kg is over this slot's limit of {$slot['max_kg']} kg per request.";
    }

    $st = db()->prepare('SELECT COUNT(*) FROM pickup_requests WHERE phone = :phone AND slot_id = :slot AND id <> :id');
    $st->execute([':phone' => $c['phone'], ':slot' => $slot['id'], ':id' => $excludeId]);
    if ((int) $st->fetchColumn() > 0) {
        $e['slot_id'] = 'This phone number already has a request for this slot.';
    } else {
        $st = db()->prepare('SELECT COUNT(*) FROM pickup_requests r JOIN slots s ON s.id = r.slot_id
                             WHERE r.phone = :phone AND s.day = :day AND r.id <> :id');
        $st->execute([':phone' => $c['phone'], ':day' => $slot['day'], ':id' => $excludeId]);
        if ((int) $st->fetchColumn() > 0) {
            $e['slot_id'] = "Time clash: this phone number already has a pickup booked on {$slot['day']}.";
        }
    }
    return $e;
}

function fetch_request(int $id): ?array
{
    $st = db()->prepare('SELECT r.id, r.owner_token, r.name, r.phone, r.address, r.slot_id, r.weight, r.credit, r.notes,
                                r.created_at, r.updated_at, s.zone, s.day, s.time_range
                         FROM pickup_requests r JOIN slots s ON s.id = r.slot_id WHERE r.id = :id');
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    if (!$r) { return null; }
    $m = db()->prepare('SELECT material FROM request_materials WHERE request_id = :id ORDER BY material');
    $m->execute([':id' => $id]);
    $r['materials'] = $m->fetchAll(PDO::FETCH_COLUMN);
    $r['id'] = (int) $r['id']; $r['slot_id'] = (int) $r['slot_id'];
    $r['weight'] = (float) $r['weight']; $r['credit'] = (int) $r['credit'];
    return $r;
}

/** Public shape of a request (the owner token never leaves the server). */
function public_request(array $r): array
{
    unset($r['owner_token']);
    return $r;
}

function owner_requests(string $owner): array
{
    $st = db()->prepare('SELECT id FROM pickup_requests WHERE owner_token = :o ORDER BY id DESC');
    $st->execute([':o' => $owner]);
    return array_map(static fn($id) => public_request(fetch_request((int) $id)), $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Loads a request and makes sure the current session owns it. */
function owned_request(string $owner, int $id): array
{
    $r = fetch_request($id);
    if ($r === null) { throw new ApiError(404, 'Request not found.'); }
    if (!hash_equals($r['owner_token'], $owner)) { throw new ApiError(403, 'You can only change your own requests.', [], 'forbidden'); }
    return $r;
}

function save_materials(int $id, array $codes): void
{
    db()->prepare('DELETE FROM request_materials WHERE request_id = :id')->execute([':id' => $id]);
    $ins = db()->prepare('INSERT INTO request_materials (request_id, material) VALUES (:id, :m)');
    foreach ($codes as $m) { $ins->execute([':id' => $id, ':m' => $m]); }
}

/** BEGIN IMMEDIATE takes the write lock first, so two people cannot both take the last place. */
function in_write_tx(callable $fn): mixed
{
    db()->exec('BEGIN IMMEDIATE');
    try {
        $out = $fn();
        db()->exec('COMMIT');
        return $out;
    } catch (Throwable $t) {
        if (db()->inTransaction()) { db()->exec('ROLLBACK'); }
        throw $t;
    }
}

function create_request(string $owner, array $in): array
{
    $map = materials_map();
    return in_write_tx(function () use ($owner, $in, $map) {
        [$c, $errors] = validate_request_input($in, $map);
        if (!$errors) { $errors = check_rules($c, $map); }
        if ($errors) { throw new ApiError(422, 'Please fix the highlighted problems.', $errors); }
        $st = db()->prepare('INSERT INTO pickup_requests (owner_token, name, phone, address, slot_id, weight, credit, notes)
                             VALUES (:o, :name, :phone, :address, :slot, :weight, :credit, :notes)');
        $st->execute([':o' => $owner, ':name' => $c['name'], ':phone' => $c['phone'], ':address' => $c['address'],
                      ':slot' => $c['slot_id'], ':weight' => $c['weight'],
                      ':credit' => calc_credit($c['materials'], $c['weight'], $map), ':notes' => $c['notes']]);
        $id = (int) db()->lastInsertId();
        save_materials($id, $c['materials']);
        return public_request(fetch_request($id));
    });
}

function update_request(string $owner, int $id, array $in): array
{
    $map = materials_map();
    return in_write_tx(function () use ($owner, $id, $in, $map) {
        owned_request($owner, $id);
        [$c, $errors] = validate_request_input($in, $map);
        if (!$errors) { $errors = check_rules($c, $map, $id); }
        if ($errors) { throw new ApiError(422, 'Please fix the highlighted problems.', $errors); }
        $st = db()->prepare('UPDATE pickup_requests SET name = :name, phone = :phone, address = :address, slot_id = :slot,
                             weight = :weight, credit = :credit, notes = :notes, updated_at = datetime(\'now\')
                             WHERE id = :id AND owner_token = :o');
        $st->execute([':name' => $c['name'], ':phone' => $c['phone'], ':address' => $c['address'], ':slot' => $c['slot_id'],
                      ':weight' => $c['weight'], ':credit' => calc_credit($c['materials'], $c['weight'], $map),
                      ':notes' => $c['notes'], ':id' => $id, ':o' => $owner]);
        save_materials($id, $c['materials']);
        return public_request(fetch_request($id));
    });
}

function delete_request(string $owner, int $id): void
{
    in_write_tx(function () use ($owner, $id) {
        owned_request($owner, $id);
        $st = db()->prepare('DELETE FROM pickup_requests WHERE id = :id AND owner_token = :o');
        $st->execute([':id' => $id, ':o' => $owner]);
    });
}
