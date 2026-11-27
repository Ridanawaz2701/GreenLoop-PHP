<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

// GET /api/slots.php?zone=&day=&material=&q=&available=1 -> filtered slots with live space left.
api(function () {
    only_methods('GET');
    $text = static fn(string $k, int $max) => is_string($_GET[$k] ?? null) ? text_cut(trim($_GET[$k]), $max) : '';
    $slots = list_slots([
        'zone' => $text('zone', 60), 'day' => $text('day', 15), 'material' => $text('material', 20),
        'q' => $text('q', 60), 'available' => ($_GET['available'] ?? '') === '1',
    ]);
    json_out(200, ['ok' => true, 'slots' => $slots, 'total' => count(list_slots())]);
});
