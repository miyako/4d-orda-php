<?php
declare(strict_types=1);

/**
 * ORDA for PHP: query and update a 4D datastore over REST. Unofficial. Pure PHP 8.1+, needs ext-curl and ext-json.
 *
 *   $db = new Orda\Connection('http://127.0.0.1:8111',
 *       ['name' => 'Henry', 'password' => '123'],
 *       new Orda\FileSession('/var/lib/myapp/4d-session.json'));
 *   $st = $db->prepare('Employee', 'salary > :min', columns: 'ID, lastName, employer.name', order: 'lastName');
 *   $st->execute(['min' => 20000]);
 *   foreach ($st as $row) { echo $row['lastName']; }
 *
 * Always pass a FileSession in web applications. PHP forgets everything between requests, so without
 * one every page view would open a new 4D session and hold a licence for at least an hour.
 */
namespace Orda;

class Error extends \RuntimeException {}
/** The call was wrong; nothing was sent. */
class InterfaceError extends Error {}
/** 4D's REST server has no equivalent. */
class NotSupportedError extends InterfaceError {}
/** No usable response. A write may or may not have been applied. */
class NetworkError extends Error {}
class ServerError extends Error {
    public function __construct(string $message, public readonly ?int $httpStatus = null,
                                public readonly ?int $errCode = null, public readonly array $errors = [],
                                public readonly mixed $payload = null) {
        parent::__construct($message, $errCode ?? 0);
    }
}
/** 401: guest session, expired session, or missing privilege. */
class AuthError extends ServerError {}
/** 402: no free session/licence on the server. */
class NoLicenseError extends ServerError {}
/** Someone else saved the entity first (optimistic lock). */
class StaleEntityError extends ServerError {}
/** The entity is locked by another session or process. */
class LockedError extends ServerError {}

/** An N->1 relation that was not fetched: only the related key is known. */
final class Ref { public function __construct(public readonly ?string $dataclass, public readonly mixed $key) {} }
/** An image, BLOB or 1->N relation left on the server. Read with $db->fetchDeferred(). */
final class Deferred { public function __construct(public readonly string $uri) {} }

/** Column => value, plus what 4D needs to write it back. toArray() gives a plain array. */
final class Row extends \ArrayObject implements \JsonSerializable {
    public function __construct(array $values, public readonly ?string $dataclass,
                                public readonly mixed $key, public readonly ?int $stamp) {
        parent::__construct($values);
    }
    public function toArray(): array { return $this->getArrayCopy(); }
    public function jsonSerialize(): array { return $this->getArrayCopy(); }
}

/** Encoding rules shared by every client; checked against tests/spec/vectors.json. */
final class Wire {
    private const JSON = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
    private const PATH = '[^\W\d]\w*(\.[^\W\d]\w*)*';

    public static function param(mixed $v): mixed {
        if ($v instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($v)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        return is_array($v) ? array_map(self::param(...), $v) : $v;
    }

    public static function bind(string $where, ?array $params = null): string {
        $params ??= [];
        $named = $params && !array_is_list($params);
        $values = $named ? [] : $params;
        $slots = $used = [];
        $text = preg_replace_callback('/\'[^\']*\'|"[^"]*"|:([A-Za-z_]\w*|\d+)/',
            function (array $m) use ($params, $named, &$values, &$slots, &$used): string {
                if (!isset($m[1])) return $m[0];
                $name = $m[1];
                if (ctype_digit($name)) {
                    if ($named || $name < 1 || $name > count($values)) throw new InterfaceError("no value for placeholder :$name");
                    $used[(int)$name] = true;
                    return $m[0];
                }
                if (!$named || !array_key_exists($name, $params)) throw new InterfaceError("no value for placeholder :$name");
                if (!isset($slots[$name])) { $values[] = $params[$name]; $slots[$name] = count($values); }
                return ':' . $slots[$name];
            }, $where);
        if (($named ? count($slots) : count($used)) !== count($params)) {
            throw new InterfaceError('some bound values are not used by the filter');
        }
        $out = "\$filter='" . rawurlencode(strtr($text, ["'" => '\u0027', '"' => '\u0022'])) . "'";
        return $values ? $out . "&\$params='" . rawurlencode(json_encode(self::param($values), self::JSON)) . "'" : $out;
    }

    public static function entityPath(string $dataclass, mixed $key, string $style = 'bracket'): string {
        self::name($dataclass);
        if ($style === 'paren') return $dataclass . '(' . rawurlencode((string)$key) . ')';
        $esc = preg_replace_callback('~[\x00-\x1f\x7f\'&"()\[\]/\\\\]~', fn($m) => sprintf('\u%04X', ord($m[0])), (string)$key);
        return $dataclass . '[' . rawurlencode($esc) . ']';
    }

    public static function name(string $name, string $what = 'name', string $pattern = '[^\W\d]\w*'): string {
        if (!preg_match('~^(?:' . $pattern . ')$~uD', $name)) throw new InterfaceError("invalid $what: '$name'");
        return rawurlencode($name);
    }

    public static function attribute(string $path): string { return self::name($path, 'attribute', self::PATH); }

    /** @return string[] */
    public static function columns(string|array|null $columns): array {
        if ($columns === null) return [];
        $columns = array_map('trim', is_string($columns) ? explode(',', $columns) : $columns);
        foreach ($columns as $c) self::name($c, 'column', '\*|' . self::PATH . '(\.\*)?');
        return $columns === ['*'] ? [] : $columns;
    }

    public static function attributes(array $columns): array {
        return $columns ? ['$attributes=' . implode(',', array_map('rawurlencode', $columns))] : [];
    }

    public static function order(string $order): string {
        foreach (explode(',', $order) as $part) self::name(trim($part), 'order', self::PATH . '( +(?i:asc|desc))?');
        return "\$orderby='" . rawurlencode($order) . "'";
    }

    public static function decodeDate(?string $text): ?\DateTimeImmutable {
        if (!$text) return null;
        if (preg_match('/^(\d+)!(\d+)!(\d+)$/', $text, $m)) [, $d, $mo, $y] = $m;
        elseif (preg_match('/^(\d{4})-(\d\d)-(\d\d)/', trim($text, '!'), $m)) [, $y, $mo, $d] = $m;
        else return null;
        return (int)$y && (int)$mo && (int)$d ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d)) : null;
    }

    public static function encodeDate(\DateTimeInterface $d): string { return $d->format('j!n!Y'); }

    /** Throw if a response reports failure. An HTTP 200 can still carry __ERROR. */
    public static function check(int $status, mixed $body): void {
        $items = !is_array($body) ? [] : (array_is_list($body) ? $body : [$body, ...($body['__ENTITIES'] ?? [])]);
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $errors = $item['__ERROR'] ?? [];
            $st = $item['__STATUS'] ?? [];
            if (!$errors && ($st['success'] ?? !isset($st['status']))) continue;
            $class = match (true) {
                ($st['status'] ?? 0) === 2, in_array(1263, array_column($errors, 'errCode'), true) => StaleEntityError::class,
                ($st['status'] ?? 0) === 3 => LockedError::class,
                $status === 401 => AuthError::class,
                $status === 402 => NoLicenseError::class,
                default => ServerError::class,
            };
            throw new $class(implode('; ', array_column($errors, 'message')) ?: ($st['statusText'] ?? '4D error'),
                $status, $errors[0]['errCode'] ?? null, $errors, $body);
        }
        if ($status !== 200) {
            $class = [401 => AuthError::class, 402 => NoLicenseError::class][$status] ?? ServerError::class;
            throw new $class("HTTP $status from 4D", $status, payload: $body);
        }
    }
}

/** Keeps the 4D session cookie between PHP requests, so each one does not take a licence. */
class FileSession {
    public function __construct(private readonly string $path) {}
    public function load(): array {
        return is_file($this->path) ? (json_decode((string)@file_get_contents($this->path), true) ?: []) : [];
    }
    public function save(array $cookies): void {
        $tmp = tempnam(dirname($this->path), '4d');     // created with mode 0600
        file_put_contents($tmp, json_encode((object)$cookies));
        rename($tmp, $this->path);
    }
    /** Held while logging in, so that one worker logs in and the others reuse its session. */
    public function locked(callable $work): mixed {
        $f = fopen($this->path . '.lock', 'c');
        flock($f, LOCK_EX);
        try { return $work(); } finally { fclose($f); }
    }
}

/**
 * A prepared query, then a forward-only cursor over its result. Pages after the first come from an
 * entity set held by the server, so the result does not shift while it is being read.
 */
final class Statement implements \IteratorAggregate {
    private array $columns, $fixed, $buffer = [];
    private ?string $set = null;
    private int $next = 0, $end = 0, $count = -1;

    /** @internal use Connection::prepare() */
    public function __construct(private readonly Connection $db, private readonly string $dataclass,
                                private readonly ?string $where, string|array|null $columns, ?string $order,
                                private readonly ?int $limit, private readonly int $page, private readonly int $timeout) {
        if ($page < 1 || ($limit !== null && $limit < 1)) throw new InterfaceError('page and limit must be at least 1');
        Wire::name($dataclass);
        $this->columns = Wire::columns($columns);
        $this->fixed = $order ? [Wire::order($order)] : [];
    }

    public function execute(?array $params = null): static {
        $this->closeCursor();
        if (!$this->where && $params) throw new InterfaceError('values were bound but there is no filter');
        $size = $this->size(0, $this->limit);
        $body = $this->db->request('GET', rawurlencode($this->dataclass), [
            ...($this->where ? [Wire::bind($this->where, $params)] : []), ...$this->fixed, ...Wire::attributes($this->columns),
            '$method=entityset', "\$timeout={$this->timeout}", '$skip=0', "\$top=$size"]);
        if (isset($body['__ENTITYSET'])) $this->set = basename(explode('?', $body['__ENTITYSET'])[0]);
        $this->count = $body['__COUNT'] ?? 0;
        $this->end = $this->limit === null ? $this->count : min($this->count, $this->limit);
        $this->take($body, $size);
        return $this;
    }

    private function size(int $start, ?int $end): int { return $end === null ? $this->page : max(0, min($this->page, $end - $start)); }

    private function take(array $body, int $asked): void {
        $rows = $body['__ENTITIES'] ?? [];
        $this->next += count($rows) ?: $asked;
        // Entities deleted since the set was built come back empty.
        foreach ($rows as $r) if (isset($r['__KEY'])) $this->buffer[] = $this->db->row($this->dataclass, $r, $this->columns);
        if (!$rows || $this->next >= $this->end) { $this->next = $this->end; $this->release(); }
    }

    /** The next Row, or false at the end, like PDOStatement::fetch(). */
    public function fetch(): Row|false {
        while (!$this->buffer) {
            if ($this->next >= $this->end) return false;
            if ($this->set === null) throw new NotSupportedError('the server did not return an entity set; use limit/page');
            $size = $this->size($this->next, $this->end);
            $this->take($this->db->request('GET', rawurlencode($this->dataclass) . '/$entityset/' . $this->set,
                [...Wire::attributes($this->columns), "\$skip={$this->next}", "\$top=$size"]), $size);
        }
        return array_shift($this->buffer);
    }

    /** @return Row[] */
    public function fetchAll(): array { return iterator_to_array($this, false); }

    public function fetchColumn(int|string $column = 0): mixed {
        $row = $this->fetch();
        return $row === false ? false : (is_int($column) ? array_values($row->toArray())[$column] : $row[$column]);
    }

    /** Matching entities. Unlike PDO, reliable for reads. */
    public function rowCount(): int { return $this->count; }

    public function getIterator(): \Generator { while (($row = $this->fetch()) !== false) yield $row; }

    private function release(): void {
        [$held, $this->set] = [$this->set, null];
        if ($held !== null) $this->db->releaseSet($this->dataclass, $held);
    }

    public function closeCursor(): void { $this->release(); $this->buffer = []; $this->next = $this->end = 0; }
    public function __destruct() { $this->release(); }
}

final class Connection {
    private \CurlHandle $curl;
    private string $base;
    private array $cookies = [], $locks = [];
    private ?array $catalog = null;
    private bool $bracket = false, $hasRelease = true;
    /** What the login function returned. 4D has no standard "wrong password" signal, so check it yourself. */
    public mixed $loginResult = null;

    /**
     * @param string $login 'authentify' calls that datastore function with $credentials as its argument;
     *                      'directory' uses the deprecated $directory/login (username, password).
     */
    public function __construct(string $url, #[\SensitiveParameter] private readonly ?array $credentials = null,
                                private readonly ?FileSession $session = null, private readonly string $login = 'authentify',
                                int $timeout = 30, ?string $caFile = null) {
        $u = parse_url($url);
        if (!in_array($u['scheme'] ?? '', ['http', 'https'], true) || empty($u['host']) || isset($u['user'])) {
            throw new InterfaceError('url must look like https://host:port, without credentials in it');
        }
        $this->base = rtrim($url, '/') . '/rest/';
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]
            + ($caFile ? [CURLOPT_CAINFO => $caFile] : []));
        $this->cookies = $session?->load() ?? [];
        if ($credentials !== null && !$this->cookies) $this->renew(null);
    }

    // -- transport

    private function send(string $method, string $path, array $query, mixed $body, array $headers, bool $raw): array {
        $headers[] = 'Accept: ' . ($raw ? '*/*' : 'application/json');
        $headers[] = 'Expect:';
        if ($this->cookies) $headers[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        if ($body !== null && !is_string($body)) {
            $body = json_encode(Wire::param($body), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }
        $before = $this->cookies;
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $this->base . $path . ($query ? '?' . implode('&', $query) : ''),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($_, string $line): int {
                if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;\r\n]*)/i', $line, $m)) $this->cookies[$m[1]] = $m[2];
                return strlen($line);
            }] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body ?? ''] : [CURLOPT_HTTPGET => true]));
        $data = curl_exec($this->curl);
        if ($data === false) throw new NetworkError("$method /rest/$path: " . curl_error($this->curl));
        // With credentials, only login() saves: a 401 hands out a guest cookie that must not
        // replace a session another worker has just opened.
        if ($this->session && $this->credentials === null && $this->cookies !== $before) $this->session->save($this->cookies);
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        if ($raw && $status === 200) return [$status, $data];
        $json = json_decode($data, true, 512, JSON_BIGINT_AS_STRING);
        return [$status, trim($data) === '' ? [] : (json_last_error() ? $data : $json)];
    }

    /** @internal but public as an escape hatch for REST features this class does not wrap */
    public function request(string $method, string $path, array $query = [], mixed $body = null,
                            array $headers = [], bool $raw = false, bool $retry = true): mixed {
        $again = fn(): array => $this->send($method, $path, $query, $body, $headers, $raw);
        [$status, $out] = $again();
        if ($status === 401 && $retry && $this->credentials !== null) {
            if ($this->locks) {
                $this->locks = [];
                throw new AuthError('the 4D session ended and its record locks are gone', 401, payload: $out);
            }
            [$status, $out] = $this->renew($again);
        }
        Wire::check($status, $out);
        return $out;
    }

    /** Get a logged-in session, preferring one another worker has just opened. */
    private function renew(?callable $again): ?array {
        $work = function () use ($again): ?array {
            $shared = $this->session?->load() ?? [];
            if ($shared && $shared !== $this->cookies) {
                $this->cookies = $shared;
                if (!$again) return null;
                $r = $again();
                if ($r[0] !== 401) return $r;
            }
            $this->login();
            return null;
        };
        return ($this->session ? $this->session->locked($work) : $work()) ?? ($again ? $again() : null);
    }

    public function login(): mixed {
        $this->loginResult = $this->login === 'directory'
            ? $this->request('POST', '$directory/login', headers: ['username-4D: ' . $this->credentials['username'],
                'password-4D: ' . $this->credentials['password']], retry: false)
            : $this->invoke('$catalog/' . Wire::name($this->login), [$this->credentials], false);
        $this->session?->save($this->cookies);
        return $this->loginResult;
    }

    /** End the server session. UNDOCUMENTED: the request 4D's own web client sends. */
    public function logout(): void {
        $this->request('POST', '$infos', retry: false);
        $this->cookies = [];
        $this->session?->save([]);
    }

    /** @internal */
    public function releaseSet(string $dataclass, string $set): void {
        try {
            if ($this->hasRelease) {
                try {
                    $this->request('POST', rawurlencode($dataclass) . '/$entityset/$release', body: [$set], retry: false);
                    return;
                } catch (ServerError) { $this->hasRelease = false; }    // added in 4D 21 R4
            }
            $this->request('GET', rawurlencode($dataclass) . '/$entityset/' . $set, ['$method=release'], retry: false);
        } catch (Error) {}    // cleanup only: the set expires by itself
    }

    // -- schema and decoding

    /** [dataclass => ['attributes' => [name => definition], 'key' => [names]]] */
    public function catalog(): array {
        if ($this->catalog === null) {
            $raw = $this->request('GET', '$catalog/$all');
            $this->bracket = (bool)($raw['properties']['supportJSONEntityKey'] ?? false);
            $this->catalog = [];
            foreach ($raw['dataClasses'] ?? [] as $d) {
                $this->catalog[$d['name']] = ['attributes' => array_column($d['attributes'] ?? [], null, 'name'),
                                              'key' => array_column($d['key'] ?? [], 'name')];
            }
        }
        return $this->catalog;
    }

    private function entity(?string $dataclass, mixed $key): string {
        $this->catalog();
        return Wire::entityPath((string)$dataclass, $key, $this->bracket ? 'bracket' : 'paren');
    }

    private function definition(?string $dataclass, string $path): array {
        $a = [];
        foreach (explode('.', $path) as $part) {
            $a = $this->catalog()[$dataclass]['attributes'][$part] ?? null;
            if ($a === null) return [];
            $dataclass = $a['type'] ?? null;
        }
        return $a;
    }

    /** @internal */
    public function row(?string $dataclass, array $raw, array $columns = []): Row {
        $names = array_values(array_filter($columns, fn($c) => !str_ends_with($c, '*')));
        if (!$columns || count($names) !== count($columns)) {
            foreach (array_keys($raw) as $n) if (!str_starts_with($n, '__') && $n !== 'uri' && !in_array($n, $names, true)) $names[] = $n;
        }
        $out = [];
        foreach ($names as $name) {
            $value = $raw;
            foreach (explode('.', $name) as $part) $value = self::step($value, $part);
            $out[$name] = $this->value($this->definition($dataclass, $name), $value);
        }
        return new Row($out, $dataclass, $raw['__KEY'] ?? null, $raw['__STAMP'] ?? null);
    }

    private static function step(mixed $value, string $part): mixed {
        if (!is_array($value)) return null;
        $value = $value['__ENTITIES'] ?? $value;
        if (!array_is_list($value) || !$value) return $value[$part] ?? null;
        $out = [];
        foreach ($value as $v) {
            if (is_array($v)) foreach ($v['__ENTITIES'] ?? [$v] as $e) if (is_array($e)) $out[] = $e[$part] ?? null;
        }
        return $out;
    }

    private function value(array $a, mixed $value): mixed {
        $type = $a['type'] ?? null;
        if (is_array($value)) {
            if (isset($value['__deferred'])) {
                $d = $value['__deferred'];
                return array_key_exists('__KEY', $d) ? new Ref($type, $d['__KEY']) : new Deferred($d['uri'] ?? '');
            }
            if (isset($value['__ENTITIES'])) {
                $target = preg_replace('/Selection$/', '', (string)$type);
                return array_map(fn($e) => $this->row($target, $e), array_values(array_filter($value['__ENTITIES'])));
            }
            if (($a['kind'] ?? '') === 'relatedEntity') return $this->row($type, $value);
        }
        if ($type === 'date') return is_array($value) ? array_map(Wire::decodeDate(...), $value) : Wire::decodeDate($value);
        return $value;
    }

    private function encode(string $dataclass, array $values): array {
        $out = [];
        foreach ($values as $name => $value) {
            $a = $this->catalog()[$dataclass]['attributes'][$name] ?? throw new InterfaceError("$dataclass has no attribute '$name'");
            if ($value instanceof Ref || $value instanceof Row) $value = ['__KEY' => $value->key];
            elseif ($value instanceof Deferred) throw new InterfaceError("$name was not fetched; leave it out of the write");
            elseif ($a['type'] === 'date' && $value instanceof \DateTimeInterface) $value = Wire::encodeDate($value);
            $out[$name] = $value;
        }
        return $out;
    }

    // -- reading

    public function prepare(string $dataclass, ?string $where = null, string|array|null $columns = null,
                            ?string $order = null, ?int $limit = null, int $page = 100, int $timeout = 600): Statement {
        return new Statement($this, $dataclass, $where, $columns, $order, $limit, $page, $timeout);
    }

    public function query(string $dataclass, ?string $where = null, ?array $params = null,
                          string|array|null $columns = null, ?string $order = null, ?int $limit = null, int $page = 100): Statement {
        return $this->prepare($dataclass, $where, $columns, $order, $limit, $page)->execute($params);
    }

    public function get(string $dataclass, mixed $key, string|array|null $columns = null): Row {
        $columns = Wire::columns($columns);
        return $this->row($dataclass, $this->request('GET', $this->entity($dataclass, $key), Wire::attributes($columns)), $columns);
    }

    /** @param string $function sum, average, min, max or count */
    public function compute(string $dataclass, string $attribute, string $function, ?string $where = null, ?array $params = null): mixed {
        if (!in_array($function, ['sum', 'average', 'min', 'max', 'count'], true)) throw new InterfaceError("unknown function '$function'");
        return $this->request('GET', Wire::name($dataclass) . '/' . Wire::attribute($attribute),
            ["\$compute=$function", ...($where ? [Wire::bind($where, $params)] : [])]);
    }

    public function distinct(string $dataclass, string $attribute, ?string $where = null, ?array $params = null, ?int $limit = null): array {
        return $this->request('GET', Wire::name($dataclass) . '/' . Wire::attribute($attribute),
            ['$distinct=true', ...($where ? [Wire::bind($where, $params)] : []), ...($limit !== null ? ["\$top=$limit"] : [])]);
    }

    /** Bytes of an image or BLOB. */
    public function fetchDeferred(Deferred $d): string {
        $u = parse_url($d->uri);
        $path = explode('/rest/', $u['path'] ?? '', 2)[1] ?? throw new InterfaceError("unexpected uri '{$d->uri}'");
        return $this->request('GET', $path, isset($u['query']) ? [$u['query']] : [], raw: true);
    }

    // -- writing

    public function insert(string $dataclass, array $values): Row {
        return $this->row($dataclass, $this->save($dataclass, (object)$this->encode($dataclass, $values)));
    }

    /** Save changes to a row that was read earlier. Throws StaleEntityError if it changed since. */
    public function update(Row $row, array $values): Row {
        return $this->row($row->dataclass, $this->save((string)$row->dataclass, $this->change($row, $values)));
    }

    private function change(Row $row, array $values): array {
        if ($row->key === null || $row->stamp === null) throw new InterfaceError('update needs a row that came from the server');
        return ['__KEY' => $row->key, '__STAMP' => $row->stamp] + $this->encode((string)$row->dataclass, $values);
    }

    /**
     * All or nothing when atomic.
     * @param array $changes arrays to insert, or [Row, array] pairs to update
     * @return Row[]
     */
    public function saveMany(string $dataclass, array $changes, bool $atomic = true): array {
        if (!$changes) return [];
        $body = [];
        foreach ($changes as $c) {
            if (($c[0] ?? null) instanceof Row) {
                if ($c[0]->dataclass !== $dataclass) throw new InterfaceError("a row to update must come from $dataclass");
                $body[] = $this->change($c[0], $c[1]);
            } else {
                $body[] = (object)$this->encode($dataclass, $c);
            }
        }
        $out = $this->save($dataclass, $body, $atomic ? ['$atomic=true'] : []);
        return array_map(fn($i) => $this->row($dataclass, $i), array_is_list($out) ? $out : ($out['__ENTITIES'] ?? [$out]));
    }

    private function save(string $dataclass, array|object $body, array $query = []): array {
        // json_encode directly: Wire::param() must not see the objects that keep {} from becoming [].
        return $this->request('POST', Wire::name($dataclass), ['$method=update', ...$query],
            json_encode($body, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
    }

    public function delete(Row $row): void { $this->request('POST', $this->entity($row->dataclass, $row->key), ['$method=delete']); }

    public function deleteWhere(string $dataclass, string $where, ?array $params = null): void {
        if (trim($where) === '') throw new InterfaceError('deleteWhere needs a filter');
        $this->request('POST', Wire::name($dataclass), [Wire::bind($where, $params), '$method=delete']);
    }

    /** Send bytes; the returned value can be saved into an image or BLOB attribute. */
    public function upload(string $bytes, bool $image = false): array {
        return ['ID' => $this->request('POST', '$upload', [$image ? '$rawPict=true' : '$binary=true'], $bytes,
            ['Content-Type: application/octet-stream'])['ID']];
    }

    public function lock(Row $row): void {
        $this->request('GET', $this->entity($row->dataclass, $row->key), ['$lock=true']);
        $this->locks["$row->dataclass $row->key"] = true;
    }

    public function unlock(Row $row): void {
        $this->request('GET', $this->entity($row->dataclass, $row->key), ['$lock=false']);
        unset($this->locks["$row->dataclass $row->key"]);
    }

    public function beginTransaction(): never {
        throw new NotSupportedError('REST has no transaction that spans requests. Use saveMany(atomic: true), '
            . 'or put the work in an exposed 4D function and call() it.');
    }

    // -- server functions

    /** call('fn') datastore, call('Class.fn') dataclass or selection. */
    public function call(string $function, mixed ...$args): mixed {
        [$owner, $name] = str_contains($function, '.') ? explode('.', $function, 2) : [null, $function];
        return $this->invoke(($owner === null ? '$catalog' : Wire::name($owner)) . '/' . Wire::name($name), $args);
    }
    public function callOn(Row $row, string $function, mixed ...$args): mixed {
        return $this->invoke($this->entity($row->dataclass, $row->key) . '/' . Wire::name($function), $args);
    }
    public function callSingleton(string $class, string $function, mixed ...$args): mixed {
        return $this->invoke('$singleton/' . Wire::name($class) . '/' . Wire::name($function), $args);
    }

    private function invoke(string $path, array $args, bool $retry = true): mixed {
        $args = array_map(fn($a) => $a instanceof Row ? ['__DATACLASS' => $a->dataclass, '__ENTITY' => true, '__KEY' => $a->key] : $a,
            array_values($args));
        $out = $this->request('POST', $path, body: $args, retry: $retry);
        if (is_array($out)) {
            if (array_keys($out) === ['result']) return $out['result'];
            $class = $out['__DATACLASS'] ?? $out['__entityModel'] ?? null;
            if (isset($out['__KEY']) && $class) return $this->row($class, $out);
        }
        return $out;
    }
}
