<?php
// php tests/test.php   (starts tests/spec/mock4d.py itself; needs python3)
declare(strict_types=1);
use Orda\{Connection, Date, FileSession, Wire, Ref, Deferred};
require __DIR__ . '/../src/Orda.php';
if (($argv[1] ?? '') === 'worker') {    // one of the simultaneous page views below
    $db = new Connection($argv[2], ['name' => 'Henry', 'password' => '123'], new FileSession($argv[3]));
    exit($db->get('Employee', 1)['ID'] === 1 ? 0 : 1);
}
error_reporting(E_ALL);
set_error_handler(fn($n, $m, $f, $l) => error_reporting() & $n ? throw new ErrorException($m, 0, $n, $f, $l) : false);

$checks = $failed = 0;
function same(mixed $expected, mixed $actual, string $what): void {
    global $checks, $failed;
    $checks++;
    if ($expected !== $actual) { $failed++; echo "FAIL $what\n  expected ", var_export($expected, true), "\n  actual   ", var_export($actual, true), "\n"; }
}
function raised(callable $f): ?string {
    try { $f(); return null; } catch (Orda\Error $e) { return (new ReflectionClass($e))->getShortName(); }
}

$v = json_decode(file_get_contents(__DIR__ . '/spec/vectors.json'), true);
foreach ($v['bind'] as $c) same($c['query'], Wire::bind($c['filter'], $c['params']), $c['name']);
foreach ($v['bind_errors'] as $c) same('InterfaceError', raised(fn() => Wire::bind($c['filter'], $c['params'])), $c['name']);
foreach ($v['entity_path'] as $c) same($c['path'], Wire::entityPath($c['dataclass'], $c['key'], $c['style']), $c['name']);
foreach ($v['decode_date'] as $c) same($c['out'], Wire::decodeDate($c['in'])?->format('Y-m-d'), 'decode ' . $c['in']);
foreach ($v['encode_date'] as $c) same($c['out'], Wire::encodeDate(new DateTimeImmutable($c['in'])), 'encode ' . $c['in']);
foreach ($v['errors'] as $c) same($c['raises'], raised(fn() => Wire::check($c['status'], $c['body'])), $c['name']);

// dates, wherever the server happens to be
$zone = date_default_timezone_get();
foreach (['UTC', 'Asia/Tokyo', 'America/Los_Angeles'] as $z) {
    date_default_timezone_set($z);
    $day = Wire::decodeDate('7!2!2020');
    same(['2020-02-07T00:00:00Z', '7!2!2020', '"2020-02-07"'], [Wire::param($day), Wire::encodeDate($day), json_encode($day)], "$z day");
    same('2020-02-07T00:00:00Z', Wire::param(new Date('2020-02-07')), "$z own day");
}
date_default_timezone_set($zone);
same('2020-02-06T15:00:00Z', Wire::param(new DateTimeImmutable('2020-02-07 00:00 Asia/Tokyo')), 'a moment is sent in UTC');
same([null, null], [Wire::decodeDate('1!13!2020'), Wire::decodeDate('31!2!2020')], 'impossible dates');
same('InterfaceError', raised(fn() => Wire::bind('a = :1', ["\xff"])), 'text that is not UTF-8');

// a server that drops a kept-alive connection without answering: a write must be sent once, and reported
$log = tempnam(sys_get_temp_dir(), 'orda');
$proc = proc_open(['python3', __DIR__ . '/spec/drop.py'], [1 => ['pipe', 'w'], 2 => ['file', $log, 'w']], $pipes);
$db = new Connection('http://127.0.0.1:' . trim(fgets($pipes[1])));
$db->request('GET', 'warm-up');
same('NetworkError', raised(fn() => $db->request('POST', 'write', body: [1])), 'a lost write is reported');
same(1, substr_count(file_get_contents($log), 'POST /rest/write '), 'a lost write is not repeated');
unset($db);
proc_terminate($proc);
unlink($log);

foreach ([[], ['--legacy']] as $flags) {
    $proc = proc_open(['python3', __DIR__ . '/spec/mock4d.py', '0', ...$flags], [1 => ['pipe', 'w']], $pipes);
    preg_match('~http://\S+~', fgets($pipes[1]), $m);
    $tag = implode($flags) . ' ';
    $login = ['name' => 'Henry', 'password' => '123'];
    $db = new Connection($m[0], $login);

    $st = $db->prepare('Employee', 'salary > :min', columns: 'ID, lastName, employer.name, hired', order: 'salary desc', page: 10);
    $rows = $st->execute(['min' => 2000])->fetchAll();
    same([23, 23], [$st->rowCount(), count($rows)], $tag . 'paging');
    same(range(25, 3), array_map(fn($r) => $r['ID'], $rows), $tag . 'order kept across pages');
    same(['Smith', 'Globex', '2020-02-25'], [$rows[0]['lastName'], $rows[0]['employer.name'], $rows[0]['hired']->format('Y-m-d')], $tag . 'columns');
    same(10, count($db->query('Employee', order: 'ID', limit: 10, page: 4)->fetchAll()), $tag . 'limit');
    foreach (["O'Reilly", 'Quote"d', 'Élan', 'Back\\'] as $n) same($n, $db->query('Employee', 'lastName = :1', [$n])->fetch()['lastName'], $tag . $n);
    same([25, 0], [$db->query('Employee', 'email = :1', ['@'])->rowCount(), $db->query('Employee', 'email === :1', ['@'])->rowCount()], $tag . 'wildcard');

    same('2020-02-02', $db->get('Company', 1, 'staff.hired')['staff.hired'][0]->format('Y-m-d'), $tag . 'dates across a 1->N relation');
    $row = $db->insert('Employee', ['lastName' => 'New', 'hired' => new DateTimeImmutable('2026-12-26'), 'employer' => new Ref('Company', '1')]);
    same(['2026-12-26', '1'], [$row['hired']->format('Y-m-d'), $row['employer']->key], $tag . 'insert');
    same($row->key, $db->query('Employee', 'hired = :d', ['d' => $row['hired']])->fetch()->key, $tag . 'a date read back finds its row');
    same('2020-01-01T00:00:00Z', $db->update($db->get('Employee', 2), ['email' => new DateTimeImmutable('2020-01-01 UTC')])['email'], $tag . 'moment in another type of attribute');
    same('InterfaceError', raised(fn() => $db->insert('Employee', ['lastName' => "\xff"])), $tag . 'write of text that is not UTF-8');
    $newer = $db->update($row, ['lastName' => 'Newer']);
    same('StaleEntityError', raised(fn() => $db->update($row, ['lastName' => 'Lost'])), $tag . 'stale');
    $db->delete($newer);
    $one = $db->get('Employee', 1);
    same('ServerError', raised(fn() => $db->saveMany('Employee', [[$one, ['salary' => 9]], [$newer, ['salary' => 9]]])), $tag . 'atomic');
    same(1000, $db->get('Employee', 1)['salary'], $tag . 'rolled back');
    same(2, count($db->saveMany('Employee', [[$one, ['salary' => 1000]], ['lastName' => 'Extra']])), $tag . 'saveMany');
    same(6000, $db->compute('Employee', 'salary', 'sum', 'salary <= :1', [3000]), $tag . 'compute');
    same(['Acme', 'Globex'], $db->distinct('Company', 'name'), $tag . 'distinct');
    same([26, 'Employee 3'], [$db->call('Employee.headcount'), $db->callOn($db->get('Employee', 3), 'describe')], $tag . 'functions');
    $r = $db->update($db->get('Employee', 1), ['photo' => $db->upload("\x89PNG\x00\xff", true)]);
    same("\x89PNG\x00\xff", $db->fetchDeferred($r['photo']), $tag . 'blob round trip');
    $db->deleteWhere('Employee', 'salary > :1', [20000]);
    same(21, $db->query('Employee')->rowCount(), $tag . 'deleteWhere');
    same('InterfaceError', raised(fn() => $db->deleteWhere('Employee', '')), $tag . 'empty deleteWhere');
    same('NotSupportedError', raised(fn() => $db->beginTransaction()), $tag . 'transaction');

    // selections
    $ids = fn($sel) => array_map(fn($r) => $r['ID'], $sel->rows('ID', page: 4)->fetchAll());
    $rich = $db->select('Employee', 'salary > :1 AND salary <= 20000', [15000], order: 'ID');
    $acme = $db->select('Employee', 'employer.name === :1', ['Acme']);
    same([5, range(16, 20), range(16, 20)], [count($rich), $ids($rich), $ids($rich)], $tag . 'selection read twice');
    same([[16, 18, 20], [17, 19]], [$ids($rich->intersection($acme)), $ids($rich->difference($acme))], $tag . 'set operations');
    same(count($acme) + 2, count($rich->union($acme)), $tag . 'union');
    same([true, false], [$rich->intersects($acme), $rich->intersects($db->select('Employee', 'salary < 3000'))], $tag . 'intersects');
    same([19, 18], array_map(fn($r) => $r['ID'], $rich->orderBy('ID desc')->rows('ID', limit: 2, offset: 1, page: 1)->fetchAll()), $tag . 'temporary selection outlives its expression');
    same([16, 17], $ids($rich->filter('ID <= :max', ['max' => 17])), $tag . 'filter a selection');
    same([5, [['__DATASET' => $rich->id(), '__ENTITIES' => true]]], [$db->callOn($rich, 'headcount'), $db->call('echo', $rich)], $tag . 'selection and functions');
    $db->delete($db->get('Employee', 20));
    same([5, 4, 4], [count($rich), count($ids($rich)), count($rich->clean())], $tag . 'deleted entities');
    $rich->release();
    same('InterfaceError', raised(fn() => $rich->rows()), $tag . 'released');
    same('InterfaceError', raised(fn() => $acme->union($db->select('Company'))), $tag . 'mixed dataclasses');

    // plans, integers, streaming
    same(2, $db->explain('Employee', 'salary <= :1', [2000])['path']['steps'][0]['recordsfounds'], $tag . 'explain');
    same(PHP_INT_MAX, $db->update($db->get('Employee', 1), ['badge' => PHP_INT_MAX])['badge'], $tag . '64-bit integer');
    same(1, $db->query('Employee', 'badge = :1', [9007199254740995])->rowCount(), $tag . '64-bit parameter');
    $data = random_bytes(300000);
    [$in, $to] = [tmpfile(), tmpfile()];
    fwrite($in, 'skip' . $data);
    fseek($in, 4);
    $r = $db->update($db->get('Employee', 1), ['photo' => $db->upload($in, true)]);
    same(null, $db->fetchDeferred($r['photo'], $to), $tag . 'streamed download');
    same('ServerError', raised(fn() => $db->fetchDeferred(new Deferred('/rest/Employee(999)/photo'), $to)), $tag . 'stream error');
    same($data, stream_get_contents($to, offset: 0), $tag . 'only the file was written');

    // sessions
    $file = sys_get_temp_dir() . '/orda-test-' . getmypid();
    $saved = fn() => count(preg_grep('/\.[0-9a-f]{32}$/', glob("$file.*")));
    $open = fn(array $as) => new Connection($m[0], $as, new FileSession($file));
    $guest = $open($login);
    $guest->catalog();
    same(0, $saved(), $tag . 'a guest read is not a login');
    foreach (range(1, 5) as $_) same(1, $open($login)->get('Employee', 1)['ID'], $tag . 'shared session');
    same(1, $saved(), $tag . 'one saved session');
    same('AuthError', raised(fn() => $open(['name' => 'Henry', 'password' => 'wrong'])->get('Employee', 1)), $tag . 'saved session needs the right password');
    same(1, $saved(), $tag . 'a failed login leaves nothing behind');
    same('NoLicenseError', raised(fn() => $open(['name' => 'Alice', 'password' => '123'])->get('Employee', 1)), $tag . 'another user gets another session');
    same(1, $open(['password' => '123', 'name' => 'Henry'])->get('Employee', 1)['ID'], $tag . 'credential order does not matter');
    same('NoLicenseError', raised(fn() => new Connection($m[0], $login)), $tag . 'only two seats were taken');
    $row = $db->get('Employee', 1);
    $db->lock($row);
    $other = $open($login);
    same('LockedError', raised(fn() => $other->update($other->get('Employee', 1), ['salary' => 5])), $tag . 'lock');
    $other->logout();
    same(0, $saved(), $tag . 'logout');
    same('AuthError', raised(fn() => (new Connection($m[0], ['name' => 'x', 'password' => 'no']))->get('Employee', 1)), $tag . 'bad password');

    // twelve page views at once find no session, then an expired one: one login each time
    unset($db, $other);
    $mock = fn(string $do) => json_decode(file_get_contents("$m[0]/mock/$do"), true);
    $mock('reset');
    foreach (['first use', 'after expiry'] as $when) {
        $mock('expire');
        $workers = $none = [];
        for ($i = 0; $i < 12; $i++) $workers[] = proc_open([PHP_BINARY, __FILE__, 'worker', $m[0], $file], [], $none);
        same(array_fill(0, 12, 0), array_map(proc_close(...), $workers), $tag . "workers, $when");
        same(1, $mock('state')['seats'], $tag . "one login for all, $when");
    }
    array_map('unlink', glob("$file.*"));
    unset($rich, $acme, $guest);
    unset($st);
    proc_terminate($proc);
}
echo $checks - $failed, "/$checks checks passed\n";
exit($failed ? 1 : 0);
