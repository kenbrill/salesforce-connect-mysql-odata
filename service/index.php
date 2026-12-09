<?php
// Read-only OData 4.0 service over sf_odata_sample.colors.
// Run: php -S 127.0.0.1:8765 index.php   (as a router script, so no file is served directly)
// Settings come from .env next to this file, or from the file named in ODATA_ENV_FILE.

const PAGE = 500;
// OData property => [column, EDM type]. Only these names ever reach SQL.
const FIELDS = [
    'ColorId' => ['id', 'Edm.Int32'],
    'MaterialProfileId' => ['material_profile_id', 'Edm.Int32'],
    'Name' => ['name', 'Edm.String'],
    'Hex' => ['hex', 'Edm.String'],
    'Sku' => ['sku', 'Edm.String'],
    'ProductUrl' => ['product_url', 'Edm.String'],
    'PhotoUrl' => ['photo_url', 'Edm.String'],
    'LastModified' => ['last_modified', 'Edm.DateTimeOffset'],
];

class ODataError extends Exception {}

function send(int $status, string $body, string $type = 'application/json;odata.metadata=minimal;charset=utf-8'): never {
    http_response_code($status);
    header("Content-Type: $type");
    header('OData-Version: 4.0');
    error_log("$status {$_SERVER['REQUEST_METHOD']} {$_SERVER['REQUEST_URI']}\n", 3, __DIR__ . '/requests.log');
    echo $body;
    exit;
}
function json(array $data, int $status = 200): never {
    send($status, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}
function fail(int $status, string $message): never {
    json(['error' => ['code' => (string)$status, 'message' => $message]], $status);
}

// Recursive-descent parser: turns $filter into a WHERE clause with bound values.
class Filter {
    private array $t = [];
    private int $i = 0;
    private int $depth = 0;
    public array $params = [];
    private const OPS = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='];

    public function toSql(string $src): string {
        if (strlen($src) > 4000) throw new ODataError('Filter too long');
        $re = "/\G\s*('(?:[^']|'')*'|\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)|-?\d+|[A-Za-z_]\w*|[(),])/";
        $src = rtrim($src);
        for ($p = 0; $p < strlen($src); $p += strlen($m[0])) {
            if (!preg_match($re, $src, $m, 0, $p)) throw new ODataError('Unsupported filter syntax');
            $this->t[] = $m[1];
        }
        $sql = $this->orExpr();
        if ($this->i < count($this->t)) throw new ODataError('Unsupported filter syntax');
        return $sql;
    }
    private function peek(): string { return $this->t[$this->i] ?? ''; }
    private function next(): string { return $this->t[$this->i++] ?? throw new ODataError('Incomplete filter'); }
    private function expect(string $x): void { if ($this->next() !== $x) throw new ODataError("Expected $x"); }
    private function orExpr(): string {
        $s = $this->andExpr();
        while ($this->peek() === 'or') { $this->i++; $s = "($s OR {$this->andExpr()})"; }
        return $s;
    }
    private function andExpr(): string {
        $s = $this->unary();
        while ($this->peek() === 'and') { $this->i++; $s = "($s AND {$this->unary()})"; }
        return $s;
    }
    private function unary(): string {
        if (++$this->depth > 50) throw new ODataError('Filter too deeply nested');
        $tok = $this->next();
        if ($tok === 'not') {
            // COALESCE so that rows with NULL values are negated correctly.
            $s = "(NOT COALESCE({$this->unary()}, FALSE))";
        } elseif ($tok === '(') {
            $s = $this->orExpr();
            $this->expect(')');
        } elseif (in_array($tok, ['contains', 'startswith', 'endswith'], true)) {
            $this->expect('(');
            [$col, $type] = $this->field($this->next());
            $this->expect(',');
            $v = $this->next();
            $this->expect(')');
            if ($type !== 'Edm.String' || $v[0] !== "'") throw new ODataError("$tok needs a text field and a string");
            $v = addcslashes($this->unquote($v), '%_\\');
            $this->params[] = ($tok === 'startswith' ? '' : '%') . $v . ($tok === 'endswith' ? '' : '%');
            $s = "`$col` LIKE ?";
        } else {
            [$col, $type] = $this->field($tok);
            $op = $this->next();
            if (!isset(self::OPS[$op])) throw new ODataError('Unsupported operator');
            $v = $this->next();
            if ($v === 'null') {
                if ($op !== 'eq' && $op !== 'ne') throw new ODataError('null only works with eq or ne');
                $s = "`$col` IS " . ($op === 'ne' ? 'NOT ' : '') . 'NULL';
            } else {
                $this->params[] = $this->value($v, $type);
                // ne must also match rows where the column is NULL.
                $s = $op === 'ne' ? "NOT (`$col` <=> ?)" : "`$col` " . self::OPS[$op] . ' ?';
            }
        }
        $this->depth--;
        return $s;
    }
    private function field(string $name): array { return FIELDS[$name] ?? throw new ODataError('Unknown property'); }
    private function unquote(string $v): string { return str_replace("''", "'", substr($v, 1, -1)); }
    private function value(string $v, string $type): string|int {
        if ($type === 'Edm.String' && $v[0] === "'") return $this->unquote($v);
        if ($type === 'Edm.Int32' && preg_match('/^-?\d+$/', $v)) return (int)$v;
        if ($type === 'Edm.DateTimeOffset' && preg_match('/^\d{4}-/', $v)) {
            try { $d = new DateTimeImmutable($v); } catch (Exception) { throw new ODataError('Bad date'); }
            return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        throw new ODataError('Value does not match property type');
    }
}

function entity(array $row): array {
    $out = [];
    foreach ($row as $name => $v) {
        $out[$name] = match (true) {
            $v === null => null,
            FIELDS[$name][1] === 'Edm.Int32' => (int)$v,
            FIELDS[$name][1] === 'Edm.DateTimeOffset' => str_replace(' ', 'T', $v) . 'Z',
            default => $v,
        };
    }
    return $out;
}
function columns(array $names): string {
    return implode(', ', array_map(fn($n) => '`' . FIELDS[$n][0] . "` AS `$n`", $names));
}
function nonNegative(string $v): int {
    if (!ctype_digit($v) || strlen($v) > 9) throw new ODataError('$top and $skip must be non-negative integers');
    return (int)$v;
}

function handle(): never {
    $env = parse_ini_file(getenv('ODATA_ENV_FILE') ?: __DIR__ . '/.env', false, INI_SCANNER_RAW);
    $authOk = !empty($env['ODATA_PASS'])
        && hash_equals($env['ODATA_USER'], $_SERVER['PHP_AUTH_USER'] ?? '')
        && hash_equals($env['ODATA_PASS'], $_SERVER['PHP_AUTH_PW'] ?? '');
    if (!$authOk) { header('WWW-Authenticate: Basic realm="odata"'); fail(401, 'Authentication required'); }
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) fail(405, 'Read-only service');

    $path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
    parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
    foreach ($q as $k => $v) {
        if (!is_string($v)) throw new ODataError('Bad query option');
        if (str_starts_with($k, '$') && !in_array($k, ['$filter', '$select', '$orderby', '$top', '$skip', '$count', '$format'], true)) {
            fail(501, "$k is not supported");
        }
    }
    $proto = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
    $base = "$proto://{$_SERVER['HTTP_HOST']}";

    if ($path === '/') {
        json(['@odata.context' => "$base/\$metadata", 'value' => [['name' => 'Colors', 'kind' => 'EntitySet', 'url' => 'Colors']]]);
    }
    if ($path === '/$metadata') {
        $props = '';
        foreach (FIELDS as $name => [, $type]) {
            $props .= "<Property Name=\"$name\" Type=\"$type\"" . ($name === 'ColorId' ? ' Nullable="false"' : '') . '/>';
        }
        send(200, '<?xml version="1.0" encoding="utf-8"?>'
            . '<edmx:Edmx Version="4.0" xmlns:edmx="http://docs.oasis-open.org/odata/ns/edmx"><edmx:DataServices>'
            . '<Schema Namespace="FilamentTracker" xmlns="http://docs.oasis-open.org/odata/ns/edm">'
            . '<EntityType Name="Color"><Key><PropertyRef Name="ColorId"/></Key>' . $props . '</EntityType>'
            . '<EntityContainer Name="Container"><EntitySet Name="Colors" EntityType="FilamentTracker.Color"/></EntityContainer>'
            . '</Schema></edmx:DataServices></edmx:Edmx>', 'application/xml;charset=utf-8');
    }
    if (!preg_match('~^/Colors(?:\((\d{1,9})\)|(/\$count))?/?$~', $path, $m)) fail(404, 'Not found');

    $db = new PDO("mysql:host=localhost;dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    $run = function (string $sql, array $params) use ($db): PDOStatement {
        $st = $db->prepare($sql);
        $st->execute($params);
        return $st;
    };

    $select = isset($q['$select']) && $q['$select'] !== '*' ? array_map('trim', explode(',', $q['$select'])) : array_keys(FIELDS);
    foreach ($select as $n) if (!isset(FIELDS[$n])) throw new ODataError('Unknown property in $select');

    if (($m[1] ?? '') !== '') {
        $row = $run('SELECT ' . columns($select) . ' FROM colors WHERE id = ?', [(int)$m[1]])->fetch(PDO::FETCH_ASSOC);
        if (!$row) fail(404, 'Color not found');
        json(['@odata.context' => "$base/\$metadata#Colors/\$entity"] + entity($row));
    }

    $where = '';
    $params = [];
    if (($q['$filter'] ?? '') !== '') {
        $f = new Filter();
        $where = ' WHERE ' . $f->toSql($q['$filter']);
        $params = $f->params;
    }
    $count = fn() => (int)$run("SELECT COUNT(*) FROM colors$where", $params)->fetchColumn();
    if (($m[2] ?? '') !== '') send(200, (string)$count(), 'text/plain');

    $order = [];
    foreach (($q['$orderby'] ?? '') === '' ? [] : explode(',', $q['$orderby']) as $part) {
        if (!preg_match('/^\s*(\w+)(?:\s+(asc|desc))?\s*$/', $part, $o) || !isset(FIELDS[$o[1]])) throw new ODataError('Bad $orderby');
        $order[] = '`' . FIELDS[$o[1]][0] . '` ' . strtoupper($o[2] ?? 'asc');
    }
    $order[] = '`id` ASC'; // stable paging

    $top = isset($q['$top']) ? nonNegative($q['$top']) : null;
    $skip = isset($q['$skip']) ? nonNegative($q['$skip']) : 0;
    $limit = $top === null ? PAGE + 1 : min($top, PAGE + 1);
    $rows = $run('SELECT ' . columns($select) . " FROM colors$where ORDER BY " . implode(', ', $order) . " LIMIT $limit OFFSET $skip", $params)
        ->fetchAll(PDO::FETCH_ASSOC);

    $out = ['@odata.context' => "$base/\$metadata#Colors"];
    if (($q['$count'] ?? '') === 'true') $out['@odata.count'] = $count();
    $more = count($rows) > PAGE;
    $out['value'] = array_map('entity', array_slice($rows, 0, PAGE));
    if ($more) {
        $next = $q;
        $next['$skip'] = $skip + PAGE;
        if ($top !== null) $next['$top'] = $top - PAGE;
        $out['@odata.nextLink'] = "$base/Colors?" . http_build_query($next, '', '&', PHP_QUERY_RFC3986);
    }
    json($out);
}

try {
    handle();
} catch (ODataError $e) {
    fail(400, $e->getMessage());
} catch (Throwable $e) {
    error_log($e->getMessage() . "\n", 3, __DIR__ . '/error.log');
    fail(500, 'Server error');
}
