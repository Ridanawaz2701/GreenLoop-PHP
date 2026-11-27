<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

// GET    /api/requests.php          -> this session's requests
// POST   /api/requests.php          -> create          (JSON body, CSRF header)
// PUT    /api/requests.php?id=N     -> update own      (JSON body, CSRF header)
// DELETE /api/requests.php?id=N     -> cancel own      (CSRF header)
api(function () {
    $method = only_methods('GET', 'POST', 'PUT', 'DELETE');
    $owner = current_owner();

    if ($method === 'GET') {
        json_out(200, ['ok' => true, 'requests' => owner_requests($owner)]);
    }

    require_csrf();

    if ($method === 'POST') {
        json_out(201, ['ok' => true, 'request' => create_request($owner, read_json_body())]);
    }

    $idRaw = $_GET['id'] ?? '';
    if (!is_string($idRaw) || !ctype_digit($idRaw) || (int) $idRaw < 1) {
        throw new ApiError(400, 'A valid request id is required.');
    }
    $id = (int) $idRaw;

    if ($method === 'PUT') {
        json_out(200, ['ok' => true, 'request' => update_request($owner, $id, read_json_body())]);
    }
    delete_request($owner, $id);
    json_out(200, ['ok' => true]);
});
