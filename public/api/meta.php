<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

// GET /api/meta.php -> reference data for the form plus a fresh CSRF token.
api(function () {
    only_methods('GET');
    json_out(200, ['ok' => true, 'materials' => materials_map(), 'zones' => zones_list(), 'csrf' => csrf_token()]);
});
