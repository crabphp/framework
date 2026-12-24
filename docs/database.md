# Database: getting started

- [Introduction](#introduction)
- [Configuration](#configuration)
    - [SQLite and power cuts](#sqlite-and-power-cuts)
    - [Several databases](#several-databases)
- [Running SQL](#running-sql)
- [Transactions](#transactions)
- [Connections](#connections)
- [Not blocking the worker](#not-blocking-the-worker)
- [Errors](#errors)
- [What there is not](#what-there-is-not)

## Introduction

Crab's database layer is thin and explicit: pooled connections, parameterized SQL, a [query builder](queries.md) for everyday queries, and [migrations](migrations.md) for schema changes. Rows come back as plain arrays.

MySQL and SQLite are supported; PostgreSQL is not. SQLite needs no external server and works great for local dev, tests, and small services—it's the skeleton's default until you configure MySQL. Because every process shares the same SQLite file, Crab opens it in WAL mode and acquires write locks at transaction start, waiting up to five seconds instead of failing immediately with `"database is locked"`.

## Configuration

The database plugin is registered by default by `App::configure()`, so it needs nothing in `app.php`; configure a connection before using it.

```php
// config/database.php
return [
    'connections' => [
        'main' => [
            'driver' => env('DB_DRIVER', 'sqlite'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', 3306),
            'database' => env('DB_DATABASE', dirname(__DIR__) . '/storage/database.sqlite'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD'),
        ],
    ],
];
```

An application with no database configured still starts; asking for the database then names the missing configuration. A database is always described under `database.connections`, by a name of your choosing, whether you have one or several. `database.default` names the one you get when you name none; left out, it is the first.

For MySQL, set in `.env`:

```text
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=orders
DB_USERNAME=orders
DB_PASSWORD=secret
```

Each connection takes these keys:

| Key | Default | |
| --- | --- | --- |
| `driver` | none | `mysql` or `sqlite` |
| `database` | none | MySQL: the database's name on the server. SQLite: the file, or `:memory:` |
| `host`, `port` | `127.0.0.1`, `3306` | MySQL's server |
| `username`, `password` | none | For MySQL |
| `charset` | the server's | MySQL: the connection's character set, such as `utf8mb4` |
| `unix_socket` | none | MySQL: a socket file in place of `host` and `port` |
| `dsn` | none | In place of all of the above, a PDO data source name such as `mysql:host=127.0.0.1;dbname=app` |
| `options` | `[]` | Further PDO attributes |
| `async` | `false` | Use the nonblocking MySQL driver inside workers |
| `pool` | 10, or 1 for SQLite | The most connections each worker opens |
| `timeout` | `5.0` | Seconds to wait for a free connection |
| `migrations` | `database/migrations` for the default database, none for another | The folder that holds this database's migration files |
| `migrations_table` | `migrations` | Where the migrations that ran are recorded |
| `synchronous` | `normal` | SQLite: `full` waits for the disk at every commit; see [SQLite and power cuts](#sqlite-and-power-cuts) |
| `protected` | `false` | Refuse `migrate:fresh` and `migrate:rollback` |

### SQLite and power cuts

By default, SQLite writes a commit to its log without waiting for the disk to confirm it. This makes writes many times faster, and a worker that is writing gets back to its other requests sooner. A crash of PHP or of the server process loses nothing. A power cut or a crash of the operating system can undo the last few commits, but does not damage the database.

If a commit must survive a power cut, such as a payment, wait for the disk each time:

```php
'synchronous' => 'full',
```

### Several databases

Add another under a name of its own:

```php
// config/database.php
return [
    'default' => 'main',
    'connections' => [
        'main' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'database' => env('DB_DATABASE'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD'),
        ],
        'reports' => [
            'driver' => 'sqlite',
            'database' => dirname(__DIR__) . '/storage/reports.sqlite',
            'migrations' => dirname(__DIR__) . '/database/reports',
        ],
    ],
];
```

```php
$db->table('users')->count();                                  // the default
$db->connection('reports')->table('daily_totals')->get();      // another, by name
```

Each has its own connections and its own migrations: the default database's in `database/migrations`, and another's wherever its `migrations` says. The migration commands take `--database=reports`. A transaction is on one database: neither MySQL nor SQLite can commit across two.

## Running SQL

Ask for the database in a constructor:

```php
use Crab\Contracts\Database\Database;

final readonly class UserReport
{
    public function __construct(private Database $db)
    {
    }
}
```

```php
$users = $db->select('select * from users where active = ?', [true]);               // every row
$user  = $db->first('select * from users where id = :id', ['id' => 7]);              // one row, or null
$id    = $db->insert('insert into users (name) values (?)', ['Ada']);                // the new id
$count = $db->execute('update users set name = ? where id = ?', ['Ada L.', $id]);    // rows affected
```

A row is an array of column name to value.

> [!WARNING]
> Never build a value into the SQL text. Write `?` or `:name` and pass the values as the second argument. That is the whole of the defence against SQL injection, and it is always enough.

For most statements the [query builder](queries.md) is shorter and writes the SQL for the database in use. Write SQL yourself for reports and for anything the builder does not say.

## Transactions

A transaction makes several statements succeed or fail together. It commits when the callback returns and rolls back when it throws:

```php
use Crab\Contracts\Database\Connection;

$db->transaction(function (Connection $tx) use ($from, $to, $amount): void {
    $tx->execute('update accounts set balance = balance - ? where id = ?', [$amount, $from]);
    $tx->execute('update accounts set balance = balance + ? where id = ?', [$amount, $to]);
});
```

> [!WARNING]
> Inside the callback use the connection it is given, `$tx`, not `$db`. Calling `$db` borrows another connection outside the transaction, or waits and can time out when none is free.

`transaction()` returns what the callback returns. A transaction inside a transaction is a savepoint: the inner one can roll back alone.

`$db->current()` gives the connection lent to this fiber by `transaction()` or `run()`, or `$db` outside a callback. Use it when a helper needs to share the caller's transaction:

```php
$db->transaction(function (Connection $tx) use ($db, $id): void {
    $db->current()->table('users')->where('id', $id)->update(['active' => true]);
});
```

A nested call on `$db` borrows another connection; `current()` restores the outer loan when it returns. A nested call on `$tx` uses a savepoint on that connection. Fibers started inside the callback do not inherit its loan, and connections borrowed by hand with `acquire()` are not current. The pool's own statements still borrow separately.

A query built on a lent connection belongs to that loan. Run after the callback returns, or after `release()`, it is refused with a `LogicException`, even when the same connection is lent again: back in the pool, the connection may be another fiber's, inside its transaction. Build the query where it runs, or on `$db` itself, which takes a connection for each statement.

`afterCommit()` runs something once the transaction has committed, and never when it, or the inner transaction that asked, rolls back. Use it for what must not happen for a write that was undone:

```php
$db->transaction(function (Connection $tx) use ($id): void {
    $tx->table('products')->where('id', $id)->update(['price' => 900]);

    $tx->afterCommit(fn () => $this->cache->delete("product.{$id}"));
});
```

To push a job with a write, use the queue's [`within()`](queues.md#with-a-database-write), which does this and better.

`afterRollback()` is its opposite: it runs if the transaction that asked, or one around it, is rolled back or loses its connection, and never once the outermost transaction has committed. Use it to put back what the code changed in memory for a write that did not happen:

```php
$db->transaction(function (Connection $tx) use ($cart): void {
    $tx->table('carts')->where('id', $cart->id)->update(['checked_out' => true]);
    $cart->checkedOut = true;

    $tx->afterRollback(function () use ($cart): void {
        $cart->checkedOut = false;
    });
});
```

Several run last asked first. One that throws does not hide the failure that caused the rollback, and the others still run. Outside a transaction there is nothing to undo, so the callback is dropped.

Do not call another server from inside a transaction. The transaction holds a connection, and on MySQL locks, for as long as the call takes.

## Connections

Connections are pooled per worker. Each statement on `$db` borrows one and returns it; a worker opens them on first use, at most `pool` of them.

To run several statements on one connection without a transaction, borrow one for the length of a callback:

```php
$db->run(function (Connection $connection): void {
    $connection->execute('set @rank := 0');
    $rows = $connection->select('select @rank := @rank + 1 as position, name from users order by score desc');
});
```

A connection the server closed while it sat idle is replaced, and the statement runs once on a new one. When a connection is lost in the middle of a statement or inside a transaction, the failure is reported and nothing is retried, so nothing is applied twice.

> [!NOTE]
> A query holds its worker until the database answers. Keep queries fast, give slow reports to a [queue](queues.md), and raise `server.workers` to run more queries at once.

## Not blocking the worker

Turn on `async` when MySQL queries keep your HTTP workers waiting while other requests could run. The driver suspends the calling fiber during socket I/O and lets the worker serve other requests. SQL, bound values, rows, transactions, migrations and the query builder keep their existing contracts. It also lets one request run several queries at once, with [`Async`](async.md).

```php
// config/database.php
'connections' => [
    'main' => [
        'driver' => 'mysql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'database' => env('DB_DATABASE'),
        'username' => env('DB_USERNAME'),
        'password' => env('DB_PASSWORD'),
        'async' => (bool) env('DB_ASYNC', false),
        'pool' => 10,
    ],
],
```

With this enabled, `pool` is the number of queries one worker can have in flight. A pool of one queues queries even though the driver waits on the event loop. Borrow a separate connection for each concurrent operation; two fibers using one borrowed connection at once are refused. `timeout` bounds connection setup and waiting for a free connection. Queries have no deadline of their own.

Size `pool` for the requests a worker serves at once that use the database. A request that finds every connection lent waits in line for one, and the waiting costs the worker time as well: one worker serving 64 requests at a time, each a lookup by primary key, handled about 3% more requests a second with a pool of 64 than with the default 10. Keep `pool` times the workers of every process that connects, queue workers included, below the server's `max_connections`, 151 by default, with room left for migrations and your own tools.

`async` is each connection's own setting. SQLite and code outside a running plugin worker, including ordinary console commands and `migrate`, keep using PDO.

TLS is off by default. Enable it with `'options' => ['ssl' => true]`, or supply PHP SSL stream options:

```php
// Inside config/database.php
'options' => ['ssl' => ['cafile' => '/etc/mysql/ca.pem']],
```

With `ssl => true`, `verify_peer` and `verify_peer_name` both default to true: the certificate and the `host` are verified. Explicit SSL context options can override those defaults. PHP's OpenSSL extension is needed for TLS and for full `caching_sha2_password` authentication over TCP without TLS. A Unix socket is given with `'unix_socket' => '/path/mysql.sock'` in place of `host` and `port`. Integer PDO options are ignored by the async driver.

The RSA public-key path trusts the key the server sends; it does not authenticate that server. Use verified TLS across an untrusted network, or a trusted local transport. The async driver does not support pinning a public-key file through PDO's integer options.

The driver is tested against MySQL 8.0, 8.4 and 9.7. Two things differ between them:

- `VECTOR` columns need MySQL 9 or newer.
- MySQL 8.4 and newer switch `mysql_native_password` off by default, and an account that still uses it is refused with error 1524. Move such accounts to `caching_sha2_password`.

A certificate MySQL generates for itself names no host, so trusting its CA alone does not pass the host name check. Give the server a certificate for the `host` you connect to; the async driver also takes the name to expect as `peer_name`, which console commands on PDO cannot.

Console commands, including `migrate`, map `cafile`, `capath`, `local_cert`, `local_pk` and `ciphers` to PDO's SSL attributes. `ssl => true` requests TLS with the system's trust and both verification checks enabled. PDO couples certificate and name verification, so `verify_peer` and `verify_peer_name` must be equal; both default to true. Other context keys, including `peer_name`, and conflicting integer PDO SSL attributes are refused. Before lending the connection, Crab checks that the session reports a non-empty SSL cipher and refuses it if TLS was not established.

The driver targets MySQL 8.0–9.x, including VECTOR values returned as binary strings, with `caching_sha2_password` or `mysql_native_password` authentication. MariaDB, other authentication plugins, compression and `LOCAL INFILE` are outside its supported scope. Bind SQL values normally; an unsupported prepared statement falls back to a text command only when it has no bindings. An abandoned exchange drops its session, and worker teardown closes outstanding sessions at the drain deadline. Ordinary pooled task cancellation is cooperative: it does not promptly interrupt a query without a supplied cancellation token.

## Errors

A failed statement throws `Crab\Database\DatabaseException`, which keeps the SQL and the driver's own message; the driver may quote a value (MySQL names a duplicate entry). Crab never adds bindings to messages or log lines, but SQL literals are logged as written, so pass values as bindings.

Catch it where a failure means something to the client, such as a unique key:

```php
try {
    $id = $db->table('users')->insert(['email' => $email]);
} catch (DatabaseException $error) {
    throw new HttpException(409, 'That email is already registered.', previous: $error);
}
```

## What there is not

There is no ORM: no models, no relationships, no lazy loading. This is deliberate. Rows are arrays, or records of a class of yours with [`into()`](queries.md#rows-as-records), queries are visible where they run, and there is no query you did not write.

Where you want a type, give a row one yourself:

```php
final readonly class User
{
    public function __construct(public int $id, public string $email)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (string) $row['email']);
    }
}

$users = array_map(User::fromRow(...), $db->table('users')->get());
```

To load related rows, query for them: fetch the posts, then `whereIn('id', $userIds)` for their authors. Two queries you can read are better than a hundred you cannot see.
