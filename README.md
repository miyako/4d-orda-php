# ORDA for PHP

Query and update a 4D datastore from PHP, over REST. PDO-style API, 4D query syntax, no SQL.
**Unofficial; not affiliated with 4D.** Prototype: not yet verified against a real 4D server.

PHP 8.1 or later with curl and json. Nothing to compile.

```php
$db = new Orda\Connection('https://host', ['name' => 'Henry', 'password' => '...'],
                          new Orda\FileSession('/var/lib/myapp/4d-session.json'));
$st = $db->prepare('Employee', 'salary > :min AND employer.name === :co',
                   columns: 'ID, lastName, employer.name', order: 'lastName');
foreach ($st->execute(['min' => 20000, 'co' => 'Acme']) as $row) echo $row['lastName'];

$row = $db->get('Employee', 42);
$row = $db->update($row, ['salary' => 52000]);   // StaleEntityError if someone saved it first
$db->saveMany('Employee', [[$row, ['salary' => 1]], ['lastName' => 'New']]);   // all or nothing
$total = $db->compute('Employee', 'salary', 'sum');
$city = $db->call('City.getCity', 'Aguada');     // exposed 4D function
```

- **Always pass a `FileSession` in web applications.** Otherwise every page view opens a 4D session, which can
  hold a licence for at least an hour. Keep the file outside the web root: it is a login.
- In 4D: enable *Expose as REST server*, use force login, and write an exposed `authentify()` that calls
  `Session.setPrivileges()`. Without force login, every exposed table is open to anyone.
- `=` treats `@` as a wildcard, even in bound values. Use `===` for exact matches.
- 4D has no standard "wrong password" reply. Check `$db->loginResult`, or expect `AuthError` on the first read.
- This is not a PDO driver and does not work under Doctrine or Eloquent.

## Tests

    php tests/test.php        # also needs python3, for the mock server

`tests/spec/` is a copy of `conformance/` from `orda-spec`, where the protocol rules and limits are described.
To check a real server, use the probe in `orda-python`.
