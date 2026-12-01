# Concurrency

- [Introduction](#introduction)
- [Running work at once](#running-work-at-once)
    - [When one piece fails](#when-one-piece-fails)
- [The first to finish](#the-first-to-finish)
- [Many items, a few at a time](#many-items-a-few-at-a-time)
- [Giving work a deadline](#giving-work-a-deadline)
- [Cancellation](#cancellation)
- [What still blocks](#what-still-blocks)
- [Database connections and transactions](#database-connections-and-transactions)
- [Outside a request](#outside-a-request)

## Introduction

An action often waits on several things that do not depend on each other: three API calls for a dashboard, a query and an HTTP call for a page. Made one after another, the action takes as long as all of them added up. Made at once, it takes as long as the slowest.

`Crab\Contracts\Async\Async` runs pieces of work at once inside the worker and waits for them. Each piece runs in a fiber of its own, a strand of execution that pauses while it waits so another can go on. It helps only work that waits through Crab: the [HTTP client](http-client.md), the [database](database.md#not-blocking-the-worker) with `async` turned on, and sleeps. It does not make CPU work faster; for that, run more workers or push a [job](queues.md).

It is part of every application and needs nothing in `app.php`.

## Running work at once

Ask for `Async` in the action's constructor and give `all()` the work as closures under keys. It returns their results under the same keys, in the order you gave them:

```php
// app/Actions/ShowDashboard.php
use Crab\Contracts\Async\Async;
use Crab\Contracts\Database\Database;
use Crab\Contracts\Http\Request;
use Crab\Contracts\HttpClient\Client;
use Crab\Engine\Async\Cancellation;

final readonly class ShowDashboard
{
    public function __construct(
        private Async $async,
        private Database $db,
        private Client $http,
    ) {
    }

    public function handle(Request $request): array
    {
        return $this->async->all(
            [
                'orders' => fn(): array => $this->db->table('orders')->where('status', 'open')->get(),
                'weather' => fn(Cancellation $own): mixed => $this->http
                    ->request('GET', 'https://api.weather.example/today', cancellation: $own)
                    ->json(),
            ],
            $request->cancellation(),
        );
    }
}
```

Each closure may take a `Cancellation`, its own. Pass it on to whatever it waits for, so the piece stops when it is no longer wanted; see [Cancellation](#cancellation).

`all()` returns only when every piece has finished. Nothing it starts outlives the call, so a piece never runs on after the response has been sent. Work that should go on after the request is a [job](queues.md).

### When one piece fails

The first piece to throw has every other one cancelled. `all()` waits for them to finish, then throws that first failure:

```php
use Crab\Http\Response;
use Crab\HttpClient\NetworkException;

try {
    $results = $this->async->all([
        'rates' => fn(Cancellation $own): mixed => $this->rates($own),
        'stock' => fn(Cancellation $own): mixed => $this->stock($own),
    ]);
} catch (NetworkException $error) {
    return Response::json(['error' => 'An upstream service is down.'], 502);
}
```

Only the first failure is thrown; what the cancelled pieces end with is dropped, since it is most often an echo of the first. A piece that wants to go on without another catches inside its own closure and returns what stands in for it.

## The first to finish

`race()` runs every piece at once and returns what the first to finish returned, or throws what it threw. The others are cancelled and waited for:

```php
$quote = $this->async->race([
    fn(Cancellation $own): mixed => $this->http->request('GET', 'https://eu.quotes.example/latest', cancellation: $own)->json(),
    fn(Cancellation $own): mixed => $this->http->request('GET', 'https://us.quotes.example/latest', cancellation: $own)->json(),
]);
```

The first to finish wins whether it returned or threw.

## Many items, a few at a time

`map()` calls a closure for each item, with no more than a limit running at once. The closure is given the item, its key and its cancellation; the results come back under the items' keys, in the items' order:

```php
$statuses = $this->async->map(
    $webhooks,
    fn(array $hook, int $key, Cancellation $own): int => $this->http
        ->request('POST', $hook['url'], json: $payload, cancellation: $own)
        ->getStatusCode(),
    limit: 10,
);
```

Use it where the list is long or comes from a user: five hundred webhooks sent ten at a time keep ten connections open, not five hundred. The first call to throw stops it as `all()` does: the calls under way are cancelled, no further item is started, and the failure is thrown.

## Giving work a deadline

`timeout()` runs one piece and gives it a number of seconds. Past them, its cancellation fires, and once it has stopped `Crab\Contracts\Async\TimedOut` is thrown:

```php
use Crab\Contracts\Async\TimedOut;

try {
    $suggestions = $this->async->timeout(0.3, fn(Cancellation $own): array => $this->recommend($own));
} catch (TimedOut) {
    $suggestions = [];
}
```

The deadline covers everything inside, including an `all()` or a `map()`. For one HTTP call, the client's own [timeout](http-client.md#timeouts) does the same without a closure.

## Cancellation

A `Cancellation` tells work that its result is no longer wanted. It fires on a piece when another piece failed, when a race was won, when a deadline passed, or when the cancellation you passed to the call fired. A wait that was given it then throws `Crab\Engine\Async\CancelledException`, and the piece ends there.

Pass the request's own, `$request->cancellation()`, as the last argument of every call in an action. It fires when the client has gone, so nothing goes on working for nobody. A job passes the `Cancellation` its `handle()` takes, which fires at its [timeout](queues.md#a-job-that-takes-too-long).

Cancellation is cooperative: it reaches only what was given it. The HTTP client's `request()` and `Async::sleep()` take one; a database query does not, and runs to its end. A loop of your own checks with `$own->throwIfCancelled()`. A piece that ignores its cancellation is still waited for, so a call never returns while one of its pieces is running.

## What still blocks

Every piece runs in the same worker process, so it shares that worker's time. A wait through Crab lets the others run; anything else holds them all, and every other request the worker is serving:

- CPU work: resizing an image, hashing many passwords, a long loop.
- Blocking PHP: `file_get_contents()` on a URL, cURL, `sleep()`, PDO when the database's `async` is off.

Three pieces that each make a blocking call take as long together as one after another. Crab's HTTP client and the async database driver do not block; see [Calling out](http-client.md) and [Not blocking the worker](database.md#not-blocking-the-worker).

## Database connections and transactions

Each piece that queries borrows a connection of its own from the pool, so pieces at once need a pool as large as the queries in flight: with a `pool` of 1 they run one after another.

A [transaction](database.md#transactions) belongs to the code that opened it. A piece started inside the transaction's callback does not run in it, and using the transaction's connection from two pieces at once is refused. Make the queries of one transaction one after another, and run pieces at once outside it.

## Outside a request

`Async` works the same in a [job](queues.md), a [console command](console.md) and a [test](testing.md). Outside a worker, the process runs the event loop while it waits, so pieces still run at once.
