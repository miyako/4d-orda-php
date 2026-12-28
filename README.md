# ORDA for PHP

Query and update a 4D datastore from PHP, over REST. PDO-style API, 4D query syntax, no SQL.
**Unofficial; not affiliated with 4D.** Prototype: tested against a mock server, not yet against a real 4D server.

PHP 8.1 or later (tested on 8.6) with curl and json. Nothing to compile.

## Install

Either copy `src/Orda.php` into your project and `require` it, or use Composer. The package is not on Packagist, so name
the repository in your `composer.json`:

```json
{
    "repositories": [{"type": "vcs", "url": "https://github.com/miyako/4d-orda-php"}],
    "require": {"miyako/orda-php": "dev-main"}
}
```

## Use

```php
$db = new Orda\Connection('https://host', ['name' => 'Henry', 'password' => '...'],
                          new Orda\FileSession('/var/lib/myapp/4d-session'));
$st = $db->prepare('Employee', 'salary > :min AND employer.name === :co',
                   columns: 'ID, lastName, employer.name', order: 'lastName');
foreach ($st->execute(['min' => 20000, 'co' => 'Acme']) as $row) echo $row['lastName'];

$row = $db->get('Employee', 42);
$row = $db->update($row, ['salary' => 52000]);   // StaleEntityError if someone saved it first
[$row, $new] = $db->saveMany('Employee', [[$row, ['salary' => 1]], ['lastName' => 'New']]);   // all or nothing
$total = $db->compute('Employee', 'salary', 'sum');
$city = $db->call('City.getCity', 'Aguada');     // exposed 4D function
```

Keep a result on the server and use it more than once. It is released when the object goes away:

```php
$rich  = $db->select('Employee', 'salary > :1', [20000]);
$paris = $db->select('Employee', 'city = :1', ['Paris']);
$both  = $rich->intersection($paris);            // also union, difference, filter, orderBy, intersects
echo count($both);
foreach ($both->rows('lastName', limit: 20, offset: 40) as $row) echo $row['lastName'];
```

Large files, and query plans:

```php
$row = $db->update($row, ['document' => $db->upload(fopen('scan.pdf', 'rb'))]);
$db->fetchDeferred($row['document'], fopen('copy.pdf', 'wb'));
print_r($db->explain('Employee', 'salary > :1', [20000])['path']);
```

- **Always pass a `FileSession` in web applications.** Otherwise every page view opens a 4D session, which can
  hold a licence for at least an hour. Each server and login gets its own file beside the path you give. Keep that
  folder private and outside the web root: the files are logins.
- With a `FileSession`, the login happens at the first request that needs it, not in the constructor.
- In 4D: enable *Expose as REST server*, use force login, and write an exposed `authentify()` that calls
  `Session.setPrivileges()`. Without force login, every exposed table is open to anyone.
- Date attributes are read as `Orda\Date`, a day without a time zone. Use `new Orda\Date('2026-12-26')` for days in
  filters and function arguments. Any other `DateTimeInterface` there is a moment and is sent in UTC, so midnight
  in Tokyo becomes the day before.
- Every write returns the row as saved. Use that one for the next update: the old one is stale.
- A write is never repeated after a network failure. `NetworkError` means it may or may not have been applied.
- `=` treats `@` as a wildcard, even in bound values. Use `===` for exact matches.
- 4D has no standard "wrong password" reply. Check `$db->loginResult`, or expect `AuthError` on the first read.
- This is not a PDO driver and does not work under Doctrine or Eloquent.

## Check it against your server

    php bin/orda-probe https://host --credentials=creds.json      # vendor/bin/orda-probe under Composer

It changes no records and prints no field values. It opens one session.

## Tests

    php tests/test.php        # also needs python3, for the mock server

`tests/spec/` is a copy of `conformance/` from `orda-spec`, where the protocol rules and limits are described.
`tests/drop.py` is this repo's own: a server that hangs up in the middle of a write.
