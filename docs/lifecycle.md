# Request lifecycle

- [Introduction](#introduction)
- [The four phases](#the-four-phases)
- [Where state lives](#where-state-lives)
- [What this changes in your code](#what-this-changes-in-your-code)
    - [Services hold no request state](#services-hold-no-request-state)
    - [There is no global request or user](#there-is-no-global-request-or-user)
    - [Blocking calls hold the worker](#blocking-calls-hold-the-worker)
- [Following one request](#following-one-request)

## Introduction

Under PHP-FPM, every request starts from scratch: the framework boots, handles one request, and shuts down. Under Crab, your app loads once and serves requests for hours. That's where the speed comes from, and it changes a few habits. Read this page before writing your first service—the mistakes it prevents can be tricky to debug later.

## The four phases

| Phase | Runs | What happens |
| --- | --- | --- |
| 1. Define | Once, in the parent process | Loads `.env` and `config/`, registers plugins, and declares routes, middleware, and commands |
| 2. Start | In each worker, on startup | Instantiates middleware and runs plugin start hooks |
| 3. Request | In each worker, concurrently | Runs request, middleware, router, action, and response |
| 4. Stop | In each worker, on shutdown | Gives in-flight requests up to `server.drain` seconds to finish, closes remaining connections, and stops plugins |

Phase 1 runs when you start the server with `php cua start`. The server then forks its workers, and each worker runs phase 2. Invalid config values, broken routes, middleware construction errors, and failing plugin start hooks all fail startup immediately; an action's dependencies can still fail on its first request.

## Where state lives

Everything your application remembers belongs to one of three scopes:

| Scope | Lives | Examples | Rule |
| --- | --- | --- | --- |
| Process | The whole run, copied into every worker | Configuration, the routes, the plugin list | Fixed after phase 1 |
| Worker | One worker's life | Services from the container, database connections, the logger | Shared by every request the worker serves |
| Request | One request | The request, its route parameters, the logged-in user | Travels on the request object, nowhere else |

A worker handles requests **concurrently**. While one request waits on an external API, the same worker starts handling the next. That means two requests can be inside the same service object at the same time.

## What this changes in your code

### Services hold no request state

The container caches autowired classes and singleton bindings per worker, while `bind()` creates a new instance on each `get()`. Once a route resolves its action callable, it keeps that instance for the life of the worker (even for transient bindings) instead of re-resolving it on every request. Any per-request state stored on a service property will leak into other requests.

```php
use App\User;
use Crab\Contracts\Database\Database;

// Wrong: the second request overwrites the first one's user.
final class StatefulInvoices
{
    private User $user;

    public function for(User $user): static
    {
        $this->user = $user;

        return $this;
    }
}

// Right: what belongs to one request is an argument.
final readonly class Invoices
{
    public function __construct(private Database $db)
    {
    }

    public function listFor(User $user): array
    {
        return $this->db->table('invoices')->where('user_id', $user->id)->get();
    }
}
```

Declaring services `final readonly class` prevents property reassignment; keep request state out of mutable objects those properties hold too. For the same reason, do not keep request data in a `static` property.

### There is no global request or user

There is no `request()` helper and no `Auth::user()`. An action receives what it needs as parameters, and passes it on as arguments:

```php
Route::get('/invoices', static fn (User $user): array => $invoices->listFor($user));
```

The only global helpers are `config()` and `env()`, because configuration is the same for every request.

### Blocking calls hold the worker

A worker handles multiple requests by switching between them whenever one is waiting on I/O. It can only switch when that wait goes through Crab:

| Call | While it waits |
| --- | --- |
| The [HTTP client](http-client.md) | The worker serves other requests |
| A database query (PDO) | The worker blocks until it finishes |
| `file_get_contents()` on a URL, cURL, `sleep()` | The worker blocks until it finishes |

Always call external APIs with Crab's HTTP client, not cURL. Database queries are fast on a healthy database; increase `server.workers` if you need more concurrent queries. Work that takes seconds belongs in a [queue](queues.md), which runs in separate worker processes.

One request can also run several async operations in parallel, like three API calls at once, using [`Async`](async.md).

## Following one request

1. A worker accepts the connection and reads the request.
2. The request enters global middleware, outermost first. The default error handler catches failures inside it (except cancellation); prepended middleware runs outside the error handler.
3. The router matches the route. If nothing matches, it returns a `404` or `405`, which flows back out through global middleware like any other response.
4. The request passes through any group middleware and route-specific middleware.
5. Crab inspects the action's parameters, validates incoming data against them, and returns a `422` if validation fails.
6. The action runs. Its return value becomes the response: plain data is encoded as JSON, or a `Response` object is sent as-is.
7. The response flows back out through the same middleware in reverse order.

Action signatures are analyzed during phase 1, so step 5 has zero reflection overhead per request.
