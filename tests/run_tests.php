<?php
declare(strict_types=1);
/**
 * End-to-end tests over real HTTP. Starts PHP's built-in server on a temporary
 * database, so your real data is never touched.   Run:  php tests/run_tests.php
 */
$root = dirname(__DIR__);
$db   = sys_get_temp_dir() . '/greenloop_test_' . getmypid() . '.sqlite';
$port = random_int(20000, 40000);
$base = "http://127.0.0.1:$port";

putenv("GREENLOOP_DB=$db");
$argv = ['seed.php', '--fresh'];
ob_start(); require $root . '/database/seed.php'; ob_end_clean();

$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';   // where to throw away the server's console output
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public'],
    [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $root, array_merge(getenv(), ['GREENLOOP_DB' => $db]));
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }

/** A tiny HTTP client with its own cookie jar = one "browser session". */
final class Client
{
    public array $cookies = [];
    public string $csrf = '';
    public function __construct(private string $base) {}

    public function call(string $method, string $path, ?array $json = null, bool $withCsrf = true): array
    {
        $h = ['Accept: application/json'];
        if ($this->cookies) { $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies)); }
        if ($withCsrf && $method !== 'GET' && $this->csrf) { $h[] = 'X-CSRF-Token: ' . $this->csrf; }
        $opts = ['method' => $method, 'ignore_errors' => true, 'header' => $h];
        if ($json !== null) { $opts['header'][] = 'Content-Type: application/json'; $opts['content'] = json_encode($json); }
        $body = file_get_contents($this->base . $path, false, stream_context_create(['http' => $opts]));
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        $status = (int) substr($headers[0] ?? 'HTTP/1.1 0', 9, 3);
        foreach ($headers as $line) {
            if (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) { $this->cookies[$m[1]] = $m[2]; }
        }
        return [$status, json_decode((string) $body, true) ?? [], (string) $body];
    }

    public function start(): void { [, $d] = $this->call('GET', '/api/meta.php'); $this->csrf = $d['csrf']; }
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
}

$valid = ['name' => 'Ayesha Khan', 'phone' => '0300-1234567', 'address' => 'House 12, Street 4, Block B',
          'slot_id' => 3, 'materials' => ['paper', 'metal'], 'weight' => 10, 'notes' => ''];

$a = new Client($base); $a->start();
$b = new Client($base); $b->start();

echo "\nGreenLoop test run ($base)\n\n";

// ---- 1. Invalid / missing input ---------------------------------------------------------
[$st, $d] = $a->call('POST', '/api/requests.php', ['name' => 'Al', 'phone' => '12345', 'materials' => [], 'weight' => 500]);
check('T1 invalid/missing input -> 422 with field errors',
    $st === 422 && isset($d['errors']['name'], $d['errors']['phone'], $d['errors']['address'], $d['errors']['slot_id'], $d['errors']['materials'], $d['errors']['weight']),
    "status $st " . json_encode($d['errors'] ?? []));

[$st] = $a->call('POST', '/api/requests.php', ['name' => ['x'], 'phone' => 3, 'address' => null, 'slot_id' => 'abc', 'materials' => 'paper', 'weight' => 'heavy']);
check('T1b wrong data types are rejected, not crashed -> 422', $st === 422, "status $st");

// ---- 2. Successful create ---------------------------------------------------------------
[$st, $d] = $a->call('POST', '/api/requests.php', $valid);
$id = $d['request']['id'] ?? 0;
check('T2 valid create -> 201, credit calculated by server (10 kg: paper+metal = Rs 800)',
    $st === 201 && $id > 0 && ($d['request']['credit'] ?? 0) === 800 && !isset($d['request']['owner_token']), "status $st " . json_encode($d));

// ---- 3. Successful update ---------------------------------------------------------------
[$st, $d] = $a->call('PUT', "/api/requests.php?id=$id", array_merge($valid, ['weight' => 15, 'materials' => ['paper'], 'notes' => 'Leave at gate']));
check('T3 update own request -> 200, weight/materials/notes changed and credit recalculated (15 kg paper = Rs 600)',
    $st === 200 && $d['request']['weight'] == 15 && $d['request']['materials'] === ['paper'] && $d['request']['credit'] === 600 && $d['request']['notes'] === 'Leave at gate', "status $st " . json_encode($d));

// ---- 4. Unauthorized operations ---------------------------------------------------------
[$st] = $b->call('PUT', "/api/requests.php?id=$id", $valid);
check('T4a another session cannot update my request -> 403', $st === 403, "status $st");
[$st] = $b->call('DELETE', "/api/requests.php?id=$id");
check('T4b another session cannot delete my request -> 403', $st === 403, "status $st");
[, $d] = $b->call('GET', '/api/requests.php');
check('T4c another session cannot see my request in its list', ($d['requests'] ?? null) === [], json_encode($d));

// ---- 5. CSRF ----------------------------------------------------------------------------
[$st, $d] = $a->call('POST', '/api/requests.php', array_merge($valid, ['phone' => '0311-7654321']), false);
check('T5a POST without CSRF token -> 403', $st === 403 && ($d['code'] ?? '') === 'csrf', "status $st");
$saved = $a->csrf; $a->csrf = 'wrong-token';
[$st] = $a->call('DELETE', "/api/requests.php?id=$id");
check('T5b DELETE with wrong CSRF token -> 403 and request survives', $st === 403, "status $st");
$a->csrf = $saved;

// ---- 6. Business rules ------------------------------------------------------------------
$other = ['name' => 'Bilal Ahmed', 'phone' => '0345-1112223', 'address' => 'Flat 5, Block C, Saddar'];
[$st, $d] = $b->call('POST', '/api/requests.php', array_merge($valid, $other, ['slot_id' => 2, 'materials' => ['glass']]));
check('T6a fully booked slot -> 422', $st === 422 && isset($d['errors']['slot_id']), "status $st " . json_encode($d['errors'] ?? []));
[$st, $d] = $b->call('POST', '/api/requests.php', array_merge($valid, $other, ['materials' => ['glass']]));
check('T6b material not accepted by slot -> 422', $st === 422 && isset($d['errors']['materials']), json_encode($d['errors'] ?? []));
[$st, $d] = $b->call('POST', '/api/requests.php', array_merge($valid, $other, ['weight' => 61]));
check('T6c load over slot limit -> 422', $st === 422 && isset($d['errors']['weight']), json_encode($d['errors'] ?? []));
[$st, $d] = $b->call('POST', '/api/requests.php', array_merge($valid, ['slot_id' => 3]));
check('T6d same phone, same slot (duplicate) -> 422', $st === 422 && isset($d['errors']['slot_id']), json_encode($d['errors'] ?? []));

// ---- 7. Safe handling of hostile input ---------------------------------------------------
[$st, $d, $raw] = $a->call('GET', "/api/slots.php?zone=" . urlencode("' OR 1=1 --") . "&q=" . urlencode("%"));
check("T7a SQL-injection style filter returns no rows, no error", $st === 200 && $d['slots'] === [], "status $st");
$xss = '<script>alert(1)</script>';
[$st, $d, $raw] = $b->call('POST', '/api/requests.php', array_merge($valid, $other, ['name' => $xss . 'Bob', 'slot_id' => 7, 'materials' => ['plastic'], 'weight' => 5]));
check('T7b markup in a name is stored as data and JSON-escaped (no raw <script> in response)', $st === 201 && !str_contains($raw, '<script>'), "status $st");
[$st, , $html] = $a->call('GET', '/index.php');
check('T7c page HTML never contains a user\'s stored data (it is only ever loaded through JSON + textContent)', $st === 200 && !str_contains($html, 'Bob') && !str_contains($html, 'Ayesha'), "status $st");

// ---- 8. Delete + capacity restored ------------------------------------------------------
[, $before] = $a->call('GET', '/api/slots.php');
$space = fn(array $d, int $sid) => array_values(array_filter($d['slots'], fn($s) => $s['id'] === $sid))[0]['space_left'];
[$st] = $a->call('DELETE', "/api/requests.php?id=$id");
[, $after] = $a->call('GET', '/api/slots.php');
check('T8 owner can cancel -> 200 and the slot gets its place back', $st === 200 && $space($after, 3) === $space($before, 3) + 1, "status $st");
[$st] = $a->call('DELETE', "/api/requests.php?id=$id");
check('T8b deleting a missing request -> 404', $st === 404, "status $st");

[$st] = $a->call('PATCH', '/api/requests.php');
check('T9 unsupported method -> 405', $st === 405, "status $st");

echo "\n$pass passed, $fail failed\n";
proc_terminate($proc); @unlink($db);
exit($fail === 0 ? 0 : 1);