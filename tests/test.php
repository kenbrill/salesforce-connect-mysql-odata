<?php
// Usage: start the service, then run: php tests/test.php
// Optional: ODATA_ENV_FILE=path/to/.env ODATA_BASE=http://127.0.0.1:8765 php tests/test.php
$env = parse_ini_file(getenv('ODATA_ENV_FILE') ?: __DIR__ . '/../service/.env', false, INI_SCANNER_RAW);
$base = getenv('ODATA_BASE') ?: 'http://127.0.0.1:8765';
$fail = 0;
function req(string $path, bool $auth = true, string $method = 'GET'): array {
    global $env, $base;
    $h = $auth ? 'Authorization: Basic ' . base64_encode($env['ODATA_USER'] . ':' . $env['ODATA_PASS']) : '';
    $body = @file_get_contents($base . $path, false, stream_context_create(['http' => ['method' => $method, 'header' => $h, 'ignore_errors' => true]]));
    $headers = http_get_last_response_headers() ?? [];
    preg_match('/ (\d{3})/', $headers[0] ?? '', $m);
    return [(int)($m[1] ?? 0), (string)$body, implode("\n", $headers), json_decode((string)$body, true)];
}
function q(array $p): string { return '/Colors?' . http_build_query($p, '', '&', PHP_QUERY_RFC3986); }
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }

check('401 without credentials', req('/Colors', false)[0] === 401);
check('401 on metadata without credentials', req('/$metadata', false)[0] === 401);
check('405 on write', req('/Colors', true, 'POST')[0] === 405);
[$s, , $h, $j] = req('/');
check('service document', $s === 200 && $j['value'][0]['name'] === 'Colors' && stripos($h, 'OData-Version: 4.0') !== false);
[$s, $b] = req('/$metadata');
check('metadata is XML with key', $s === 200 && simplexml_load_string($b) !== false && str_contains($b, '<PropertyRef Name="ColorId"/>'));
$total = (int)req('/Colors/$count')[1];
check('$count path', $total > 1000);
[$s, , , $j] = req(q(['$top' => 3, '$count' => 'true', '$orderby' => 'ColorId']));
check('top + count', $s === 200 && count($j['value']) === 3 && $j['@odata.count'] === $total);
$first = $j['value'][0];
$j2 = req(q(['$top' => 2, '$skip' => 1, '$orderby' => 'ColorId']))[3];
check('skip', $j2['value'][0]['ColorId'] === $j['value'][1]['ColorId']);
check('ISO timestamp', (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)$first['LastModified']));
$j = req(q(['$select' => 'ColorId,Name', '$top' => 1]))[3];
check('select', array_keys($j['value'][0]) === ['ColorId', 'Name']);
$j = req(q(['$orderby' => 'ColorId desc', '$top' => 2]))[3];
check('orderby desc', $j['value'][0]['ColorId'] > $j['value'][1]['ColorId']);
[$s, , , $j] = req('/Colors(' . $first['ColorId'] . ')');
check('by key', $s === 200 && $j['Name'] === $first['Name']);
check('missing key is 404', req('/Colors(999999999)')[0] === 404);
$j = req('/Colors')[3];
check('server paging', count($j['value']) === 500 && str_contains($j['@odata.nextLink'] ?? '', 'skip'));

$f = fn(string $x) => req(q(['$filter' => $x, '$count' => 'true']));
$n = fn(string $x) => $f($x)[3]['@odata.count'] ?? -1;
check('eq number', $n('ColorId eq ' . $first['ColorId']) === 1);
check('contains', $n("contains(Name,'Blue')") > 0 && $n("contains(Name,'Blue')") < $total);
check('startswith + and', $n("startswith(Name,'Blue') and Hex ne null") <= $n("startswith(Name,'Blue')"));
check('eq null + ne null = all', $n('Hex eq null') + $n('Hex ne null') === $total);
check('not + parentheses', $n("not (contains(Name,'Blue') or contains(Name,'Red'))") + $n("contains(Name,'Blue') or contains(Name,'Red')") === $total);
check('% is literal', $n("contains(Name,'%%%')") === 0);
check('quote escaping', $f("Name eq 'it''s'")[0] === 200);
check('date compare', $n('LastModified gt 2000-01-01T00:00:00Z') === $total);
foreach (["1 eq 1", "Name eq 'a' OR 1=1 --", "Name eq 'a'; DROP TABLE colors", "password eq 'x'", "sleep(5) eq 0", "Name eq", str_repeat('(', 200)] as $bad) {
    [$s, $b] = $f($bad);
    check('rejects filter: ' . substr($bad, 0, 30), $s === 400 && stripos($b, 'SQL') === false);
}
check('bad orderby rejected', req(q(['$orderby' => 'Name; DROP']))[0] === 400);
check('unsupported option is 501', req(q(['$expand' => 'x']))[0] === 501);
check('.env not served', !str_contains(req('/.env')[1], 'DB_PASS'));
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
