# Crab framework architecture

Status: **agreed 2026-10-04, scope narrowed 2026-10-10** (see [Decisions](#decisions)). Sections marked *(today)* describe code that exists. Sections marked *(proposed)* are agreed but not built yet. The rules that follow from this document are in [AGENTS.md](AGENTS.md). The engine has its own document, [src/Engine/ARCHITECTURE.md](src/Engine/ARCHITECTURE.md).

## Goals

1. **Lean.** A small core that an application can read in an afternoon. Features are components you add, not weight you carry.
2. **Standard.** PHP-FIG interfaces wherever one exists, so third-party code plugs in and ours can be used elsewhere.
3. **Long-running by design.** The process serves many requests, so the rules about where state may live are part of the architecture, not an afterthought.
4. **Scalable.** Workers are stateless and interchangeable; adding workers or machines adds capacity.
5. **Measured.** Request-path cost is measured against the engine alone whenever it changes.
6. **Readable by people and by AI agents.** The primary use is a JSON API. Someone, or something, reading a file should understand it without knowing the rest: explicit types on everything, no hidden globals, no auto-discovery, one way to do each thing, and the rules written down in [AGENTS.md](AGENTS.md).

## Layers

Each layer may depend only on the layers below it.

~~~mermaid
flowchart TD
    APP[Applications and third-party packages]
    GLUE[Glue: App, built-in commands, app-level helpers]
    COMP[Components: Http, Routing, Container, Config, Log, Console, ...]
    CON[Contracts and PSR interfaces]
    ENG[Engine: sockets, HTTP/1.1, WebSocket, workers, timers]
    APP --> GLUE
    APP --> CON
    GLUE --> COMP
    COMP --> CON
    COMP --> ENG
    CON --> ENG
~~~

| Layer | Path | May depend on |
| --- | --- | --- |
| Engine *(today)* | `src/Engine/` | PHP only, plus Revolt inside the one adapter folder `src/Engine/EventLoop/`; enforced by `tests/EngineBoundaryTest.php` |
| Contracts *(today)* | `src/Contracts/` | PSR interfaces, other contracts, engine types |
| Components *(today)* | `src/<Component>/` | Contracts, PSR interfaces, the engine; another component only where that is its purpose |
| Glue *(today)* | `src/App.php`, `src/AppBuilder.php`, `src/Route.php`, `src/Command.php`, `src/helpers.php`, `src/Commands/` | Everything above |
| Applications and packages | outside this repository | **Contracts and PSR interfaces only**, plus `App` in the one file that builds it |

The last row is the rule that keeps the framework replaceable piece by piece: a package never names a component's class.

### Enforcing the layers *(today)*

`tests/LayerBoundaryTest.php` fails when a contract references a component, or when a component references the glue or a component it is not listed as built on. Today the listed pairs are `Routing` on `Http`, `Validation` and `WebSocket`, `WebSocket` on `Http`, `Auth` on `Http`, `HttpClient` on `Http`, `Session` on `Http` and `Cache`, and `Testing` on `Container` and `Http`. The cache, the queue and the scheduler need none: where one uses the database, the queue or the cache, it asks for that component's contract. `tests/EngineBoundaryTest.php` does the same for the engine. A rule that is only written down drifts.

## Contracts

A contract exists for everything a package touches, including where no PSR exists. `App` binds each contract in the container, so a package asks for the contract and never for the class.

| Contract | Extends | Status |
| --- | --- | --- |
| `Http\Request` | PSR-7 `ServerRequestInterface` | today |
| `Http\MiddlewareStack` | none | today |
| `Container\Container` | PSR-11 `ContainerInterface` | today |
| `Plugin`, `WorkerPlugin` | none | today |
| `Console\Command`, `Input`, `Output` | none | today |
| `Config\Config` | none | today |
| `Database\Database`, `Database\Connection`, `Database\Query` | none | today |
| `Database\Schema`, `Database\Table`, `Database\Column`, `Database\Migration`, `Database\Migrator` | none | today |
| `Routing\Router` | none; extends Crab's `Http\Handler` | today |
| `Routing\RouteInfo` | none; a value object | today |
| `Routing\Urls` | none | today |
| `Routing\DeclaredRoute`, `Routing\RouteGroup` | none | today |
| `Validation\Validator`, `Validation\Rule` | none | today |
| `Console\Console` | none | today |
| `Clock\Clock` | PSR-20 `ClockInterface` | today |
| `Async\Async` | none; runs work at once on the engine's `Task` and `Cancellation` | today |
| `Http\Middleware`, `Http\Handler` | none; Crab's own, given Crab's `Http\Request` | today |
| `Auth\Identity`, `Auth\PasswordHasher` | none | today |
| `Auth\TokenStore`, `Auth\IdentityResolver` | none | today, for authentication by token |
| `Log\Logger` | PSR-3 `LoggerInterface` | today |
| `Http\Factory` | the five PSR-17 factory interfaces | today |
| `HttpClient\Client` | PSR-18 `ClientInterface` | today |
| `HttpClient\Response` | PSR-7 `ResponseInterface` | today |
| `HttpClient\CookieJar` | none | today |
| `HttpClient\File` | none; a value object | today |
| `WebSocket\Socket`, `WebSocket\Binary` | none; what a socket action is given | today |
| `Broadcast\Broadcaster` | none | today |
| `Broadcast\Carrier` | none; what brings a message to every worker | today |
| `WebSocket\Channels`, `WebSocket\Recipient` | none; how a socket joins without naming `Broadcast` | today |
| `Cache\Cache` | PSR-16 `CacheInterface` | today |
| `Cache\Store` | none; where a cache keeps its entries | today |
| `Session\Session` | none; one request's session, on its `session` attribute | today |
| `Session\Driver` | none; where sessions are kept | today |
| `Session\Record` | none; a value object | today |
| `Events\Dispatcher` | PSR-14 `EventDispatcherInterface` | today |
| `Queue\Queue`, `Queue\Store` | none | today |
| `Queue\Message` | none; a value object | today |
| `Schedule\Schedule`, `Schedule\Task` | none | today |
| `Queue\JobRan`, `Schedule\TaskRan` | none; events dispatched through PSR-14 after each try of a job and each run of a task | today |
| `Runner`, `Workers` | none; runs worker processes that serve no requests, as one group or several | today |
| `Servers` | none; what `start` can run beside HTTP, registered by plugins under an id | today |

Contracts are the stable surface. Once there is a release, a contract changes only in a major version; component classes may change freely behind it.

## Component anatomy

Every component has the same shape, so the tenth looks like the first.

| Part | Rule |
| --- | --- |
| Folder | `src/<Component>/`, namespace `Crab\<Component>` |
| Standalone | Works with `new`, without `App`, the container or a plugin |
| Contract | In `src/Contracts/<Component>/` if packages touch it |
| Plugin | A component ships `<Component>Plugin` that binds its contract; core components are bound by `App`, and `App::configure()` applies the framework's list `App::PLUGINS` |
| Helpers | `helpers.php` in the folder, only for functions that need this component alone |
| Tests | `tests/<Component>/`, exercising the component without `App` |
| Package *(proposed)* | Its own `composer.json`, published read-only from this repository as `crabphp/<component>`, the way the engine already is |

Publishing components separately is what lets someone use the router or container without the framework. It costs a split step at release time and nothing day to day.

An application made with `App::configure()` starts with the core plugins, `App::PLUGINS`: Database, Auth, Cache, Storage, Events, HttpClient. The framework's optional ones, `App::OPTIONAL_PLUGINS` (Queue, Schedule, Runs, Broadcast, Actors, TokenAuth), and its packages' follow through `withPlugins()`, in the order given; the application's own setup comes last, through `withSetup()`. `remove:` leaves out a core plugin; `only:` replaces the core list, and the two cannot be combined. A framework plugin, core or optional, named again is registered once. Nothing is found by convention. `new App()` used directly registers no plugins.

Registration declares bindings, commands and servers; it opens no connection and starts no job. With no database configured, a worker still starts and a database request names the settings to add. A plugin that registers a server, as the queue's and the schedule's do, has `start` run it: listing the plugin is what switches it on.

## Actions *(today)*

The primary use is a JSON API, so what goes into a route is the contract with every client. An action declares it in its signature, and the framework does the HTTP around it:

~~~mermaid
flowchart LR
    REQ[Request] --> VAL[Validate against the signature]
    VAL -->|does not fit| E422[422, problems by field]
    VAL -->|fits| H["Action: fn (int $id, string $name): User"]
    H -->|data| JSON[JSON, 200]
    H -->|a response| ASIS[Sent as it is]
~~~

- An action takes each part of the request from where its parameter says: a path parameter by name, a query field marked `#[FromQuery]`, and the body as one object, an input class or described `Data`. It returns data, or a response when it needs to set the status, a header or the body. It extends nothing and builds no response in the common case, so it can be called and tested as an ordinary function.
- The signature is read once, in the parent, when the route is added. An action the router cannot call, or a field that cannot be validated, stops the application from starting.
- `Validation` builds values from request data by the declared types and rules; it knows nothing of HTTP. `Routing` turns a mismatch into a 422 through `Http\ErrorResponse`, as an ordinary response, so it passes back through middleware.
- Services are never action parameters. An action class takes them in its constructor, which keeps "what the request sends" and "what the application provides" apart.
- Status and headers are set in code, with the `Response` factories. There is no second place that states them, so nothing can fall out of step.
- There is no generated description of the API. An OpenAPI document written from the signatures was built and then removed: PHP has no generics and no inference of a type from a value, so it could say what goes in but not the status or much of what comes out, and keeping it true was a cost on every later feature.

## Lifecycle and where state lives

A long-running server has four phases. The most common bug in this style of framework is state created in the wrong one.

| Phase | Runs in | What happens | State created here |
| --- | --- | --- | --- |
| 1. Define | Parent process, once | Load `.env` and config, create `App`, register plugins, declare routes, middleware and commands | Definitions only: closures, class names, read-only config. No sockets, no files, no connections. |
| 2. Start | Each worker, after the engine forks | Build the middleware chain; run worker-start hooks | Worker-scoped objects: connections, pools, timers |
| 3. Request | Each worker, many times, possibly overlapping | Request → error handler → middleware → router → action → response | Request-scoped data, carried **only** on the request object |
| 4. Stop | Each worker | Drain in-flight requests, run worker-stop hooks, close connections | none |

All four phases exist today. A plugin that implements `WorkerPlugin` gets `start(Worker $worker)` in phase 2 and `stop(Worker $worker)` in phase 4. Plugins start in the order registered and stop in reverse. `stop()` runs only in a worker where every plugin started, and after the event loop has stopped, so it cannot suspend.

### The three scopes

| Scope | Lifetime | Examples | Rule |
| --- | --- | --- | --- |
| Process | Whole run, copied into every worker at fork | Config, route table, plugin list | Fixed after phase 1; during it, plugins may add defaults beneath the application's configuration |
| Worker | One worker's life | Container singletons, connection pools, logger | Shared by every request in that worker; must hold nothing belonging to one request |
| Request | One request | The request, its attributes (route parameters, authenticated user, request id) | Travels as the PSR-7 request and its attributes; never stored in a service or a static |

Consequences worth stating plainly:

- The logged-in user is request scope like everything else about a request: middleware puts it on the request and an action takes it as a parameter.
- There is no `request()` or `auth()` global helper. Global helpers and static names are for process-scope things only (`config()`, `env()`, `Route::get()`, `Command::add()`). Request data is read from the request the action was given.
- A container entry is worker-scoped by default. Anything per-request is passed as an argument.
- `env()` is called only inside config files. Everything else reads `config()`, so configuration has one source and can later be cached.

## Concurrency model *(decided; the database follows it)*

The engine runs each request in its own fiber. An action that calls blocking PHP (PDO, `curl_exec`, `file_get_contents` on a URL) blocks its whole worker until it returns. This decision shapes the database, cache, queue and HTTP client components, so it should be made before any of them.

| | A. Blocking drivers | B. Async drivers |
| --- | --- | --- |
| How it scales | More workers; one in-flight request per worker while it blocks | Many in-flight requests per worker |
| Libraries | Any PHP library works (PDO, Guzzle, Redis extension) | Only fiber-aware clients; we write or adopt each one |
| Dependencies | None beyond PHP extensions | New runtime dependencies or a lot of our own protocol code |
| Risk | Lower throughput per worker under slow I/O | Larger surface to build and get right |

**Decision: write the contracts for B, ship drivers for A first.** Concretely:

- Components that do I/O expose a **pool** in their contract (`acquire()` a connection, use it, `release()` it), even when the first driver is blocking PDO with a pool of one per worker. Code written against the pool is correct under both models.
- No shared service keeps per-request state, as the scopes above already require.
- Async drivers can then be added later, per component, behind the same contracts, without touching application code.

This keeps the framework lean now and does not close the door on high-concurrency workers.

Components take every async tool from the engine's own types (`EventLoop`, `Suspension`, `Pool`, `Task`), never from a third-party library, so the scheduler can be replaced without touching them. The pool itself is the engine's `Async\Pool`: bounded, first come first served, with a wait that times out or is cancelled. The database is the first component built on it, with blocking PDO behind the `Database` and `Connection` contracts.

## Scaling out

- **Stateless workers.** A worker holds nothing another worker needs. Sessions, cache, queues and locks live in external stores behind contracts, so any worker on any machine can serve any request.
- **Process scaling.** `start --workers=N` on one machine; identical instances behind a load balancer across machines. TLS terminates at the proxy (the engine has no TLS).
- **Isolation by worker group.** HTTP, queue consumers and the scheduler run as separate engine worker groups, so a slow job cannot starve request handling. Today each is a command of its own, `start`, `queue:work` and `schedule:work`, and so a process tree of its own; the queue's and the scheduler's are started through the `Runner` contract, which `App` implements.
- **Bounded everything.** The engine already bounds connections, tasks, buffers and body size per worker; framework components that queue or buffer take an explicit limit too.
- **Graceful change.** SIGTERM drains, and a connection that looks idle is read a moment longer, since a request may already be on its way to it. A worker has `server.drain` seconds for the requests in hand and then cuts what is left, logging how many. New code needs a new process, because everything defined in phase 1 lives in the server's parent: `reload` has the server's keeper start a new server process on the socket it holds, and retire the old one only once the new one accepts connections. If the new one cannot start, the old one is left serving. SIGUSR1 still replaces the workers of one server process one at a time, with the code it already has.

## Middleware *(today)*

There is one kind of middleware, Crab's own `Middleware::handle(Request $request, Handler $next)`, and two places to put it. It is not PSR-15's: PHP does not let an implementation narrow PSR-15's `ServerRequestInterface` parameter, and middleware needs Crab's `Request`.

| | Around every request | Around some routes |
| --- | --- | --- |
| Declared | `withMiddleware()` in `app.php` | `middleware:` on a route or a group |
| Runs when no route matches | Yes | No |
| For | Errors, request ids, CORS, logging | Authentication, limits, permissions |

~~~mermaid
flowchart LR
    R[Request] --> G["Every request's<br/>(prepended, the framework's, appended)"]
    G --> RT[Router]
    RT -->|no route| NF[404, back out through the first box]
    RT --> GR["The groups'"] --> RO["The route's"] --> H[Action]
~~~

- **The framework's own middleware is a list anyone can read,** `App::MIDDLEWARE`, and an application says how its own relate to it: before, after, without one of them, or in place of them all. Nothing the framework runs around a request is fixed.
- **The same class works in either place.** Where it runs is decided where it is used, never by the class.
- **Features are middleware, not switches.** Request ids and authentication are things an application adds to a list, so what runs around a request is all in two places: `app.php` and the routes file.
- **All of it is made when a worker starts,** the application's and every route's, so a middleware that cannot be made stops the server from starting. A route naming a middleware that does not exist is refused sooner, when the route is declared.
- **A repeat runs once.** The same name or object given by a group and again by its route runs once; two objects of one class are two middleware and both run.

## Running the server *(today)*

One class, the glue's `Server`, runs the application's HTTP server and controls a running one; the commands are that class with words around it.

| Way | Command | For |
| --- | --- | --- |
| Watched | `dev` | Development: a launcher runs `start` as a child and starts it again when a source file changes |
| Foreground | `start`, then `status`, `reload` | Containers and process managers that keep a process in the foreground |
| Background | `start --daemon`, then `status`, `reload`, `restart`, `stop` | A machine you deploy to without a process manager |

Watching is a command of its own, not a flag or a default of `start`, so that a production server never restarts because a deploy wrote files, and the command typed all day while developing takes no options. `start` pairs with `stop`, `restart`, `reload` and `status`.

A server is three levels of process, in the background and the foreground alike:

~~~mermaid
flowchart TD
    K["Keeper: holds the listening socket.<br/>Its process id is the server's, for good."]
    G1["Server process (generation):<br/>phase 1 runs here, then it forks"]
    W1[Worker]
    W2[Worker]
    G2["New generation, started by a reload<br/>on the same socket"]
    H["Held generation: the servers kept across reloads.<br/>A reload leaves it; a restart replaces it."]
    K --> G1
    G1 --> W1
    G1 --> W2
    K -.-> G2
    K -.-> H
~~~

- **New code is a new process.** PHP cannot redefine a class, and the application is defined in the server process before it forks, so neither a watcher nor a reload tries to change a running process. The watcher stops the old one first, since a moment's gap does not matter in development. A reload overlaps the two.
- **The keeper is what makes the overlap exact.** It binds the address once and passes the socket to each generation it starts, so the old and the new accept from one queue and no connection is left without a taker. It serves nothing and loads nothing new, so it never needs replacing itself, and what a generation opens is never inherited by the next.
- **A reload is all or nothing.** The keeper retires the old generation only when the new one reports that every worker accepts connections; otherwise it ends the new one and says why. A generation that dies by itself is started again.
- **Starting is not done until it works.** `start --daemon` and `reload` return when connections are accepted, or fail with the reason, so a deploy script can trust the exit status.
- **What a deploy must not cut short is held apart.** Servers registered with `reloads: false` run in a second generation the keeper starts after the first (`start --generation --held`), which runs them and no HTTP. A reload leaves it on its old code; it is revived like the other when it dies, and ended only with the service. The launcher tells the keeper the names it holds, so the keeper still loads no application code; a reload whose code holds other names, or that moves the address, is refused, since only a restart may change the held generation.
- **In the foreground the keeper is the process that was started.** It and its generations print to its own output, and whatever started it sees one process that stays. It is stopped and restarted there: `restart` is refused, since the manager would start another beside it. When the keeper is killed, its generations end everything under them within a second and the next keeper waits for that, since every descendant has the listening socket and PHP cannot close it there.
- **Some servers have no keeper:** `dev`'s child, `--single`, one with a listener of its own beside HTTP, and one that cannot write to its storage folder. They serve as one runtime and cannot be reloaded.
- A server writes its process id to `server.pid`. In the background, what it prints goes to `server.log`.

## Extension points

Small and explicit; there are six, and no others are planned.

| Point | How | Status |
| --- | --- | --- |
| Services | `Plugin::register(Container)` | today |
| Per-worker work | `WorkerPlugin::start(Worker)` / `stop(Worker)` | today |
| Around requests | Middleware. Around every request: `withMiddleware()` in `app.php`, or the `MiddlewareStack` contract from a plugin. Around some: `middleware:` on a route or a group. | today |
| Commands | `Console` contract, `add()` | today |
| Reacting to events | The `Events\Dispatcher` contract, PSR-14: `listen()` in a plugin's `register()` | today, registered by default by `App::configure()` |
| Worker processes | The `Runner` contract: `run($group, $work, $workers)` from a command, or `runAll()` for several groups under one parent | today |
| Servers beside HTTP | The `Servers` contract: `add('chat', fn () => [new Workers(...)])` joins `start` as its own workers, `command()` and `process()` run in a process of their own; every one registered runs with `start`; `reloads: false` keeps one across reloads | today |

A package that adds a protocol of its own beside the application's routes, such as crabphp/psx, uses four more contracts. They are for such packages, not for applications:

| Point | How | Status |
| --- | --- | --- |
| Declarations beside routes | `Definitions::add(Definition)`: `finish()` runs once after every plugin, the setup and the route files, adds the routes the declarations stand for, and is described with them | today |
| Calling actions | `Actions::prepare()` gives a `PreparedAction` whose `invoke()` returns the action's value or its rejection, bound by the router's own rules | today |
| Errors and input of a protocol | `Representations::add(Representation)` writes that protocol's errors, and is told by the request's `Entered` record whether the action was called; `DecodePolicies::add(DecodePolicy)` chooses strict decoding before middleware reads the request, by `Router::match()` where it goes by route; `Errors` makes and reads problem responses | today |
| The developer's launcher | `Development`: more watched files, a step before each server, a program beside it; `Invocation` says what started the process | today |

No auto-discovery, no `boot()` phase, no global container accessor. A definition's `finish()` ends defining: it opens nothing, makes no service and reads no request. `Route::get()` and `Command::add()` are static names for `$app->router` and `$app->console`, for declaring routes and commands before workers start; they are the only ones, and there is none for anything a request or a worker owns.

## Errors and observability

- **One error path per entry point.** HTTP requests go through `ErrorHandler` *(today)*. Console commands report through `Console::run()` *(today)*. A task spawned on a worker that fails, a failure that escapes a timer, and a plugin that fails to stop are written to the application's logger, and the worker keeps running *(today)*. A queue job that throws is logged, tried again and in the end kept as failed; a scheduled task that throws is logged and runs again when next due; neither stops its worker *(today)*.
- **The engine drops nothing.** Whatever it catches goes to the group's failure callbacks, and so to the application's logger, or to standard error when there are none *(today)*.
- **Fail at startup, not at first use.** Misconfiguration stops `start` with its cause *(today for every setting, middleware and the logger)*. Each setting is declared with a rule beside its default, and every one that does not fit is named at once with what it takes.
- **Request ids** *(today, opt-in)*. `Http\RequestId` is middleware an application adds with `withMiddleware(prepend: [RequestId::class])`; it assigns an id, stores it as the `request_id` attribute, returns it in `X-Request-Id` and the error handler adds it to the failure's log record. It is opt-in because it costs about 2 µs per request. The logger is shared by overlapping requests, so it cannot add the id by itself; code that logs passes it in the context.
- **Health** *(today, opt-in)*. `withRouting(health: '/up')` adds a route answered by `Http\Health`, which says that the worker takes requests and asks nothing of any store.
- **Metrics** *(proposed)*. `Worker::stats()` exposed through a command or route.
- **CORS** *(today, opt-in)*. `Http\Cors` is middleware an application prepends, with its origins as an argument.
- **Warnings are errors** *(today, in workers)*. Inside a worker, PHP warnings and notices are thrown as `ErrorException` so they reach the same error path; deprecations are logged once per place. Console commands other than `start` run without this.
- **One error renderer** *(today)*. `Http\ErrorResponse` builds every error response, for the error handler and for the router's 404 and 405, so they look the same and unmatched routes still pass back through middleware as ordinary responses. Each carries its `Problem`; an application that binds `Contracts\Http\ErrorRenderer` has it written again in front of the whole stack, keeping the headers middleware added, so one format covers returned and thrown errors alike without every producer taking the renderer.

## Testing

| Level | What | Where |
| --- | --- | --- |
| Component | Each component alone, no `App`, no sockets; plugins with worker hooks through `Testing\WorkerHarness` | `tests/<Component>/` |
| Application | `$app->handle($request)` end to end, no sockets | `tests/AppTest.php` |
| Engine | Real sockets, workers, shutdown | `tests/Engine/` |
| Boundary | Layer rules | `tests/EngineBoundaryTest.php`, `tests/LayerBoundaryTest.php` |
| Manual | Linux container run | `composer test:linux` |
| Performance and stability | Matched benchmarks, long soak | [crabphp/benchmarks](https://github.com/crabphp/benchmarks), separate from the framework |

A PSR implementation should also pass that PSR's public conformance suite where one exists. The PSR-7 suite did not install alongside PHPUnit 13 when tried; that is unresolved.

## Build order

1. **Close the contract gaps:** `Config`, `Router`, `Console` contracts; boundary tests for the layer rules. *Done.*
2. **Worker lifecycle hooks:** `start` and `stop` for plugins; error path for background tasks. *Done.*
3. **Finish Http:** response cookies, multipart uploads, JSON bodies, bodies for router 404 and 405, request id middleware, warnings to exceptions. *Done.* A multipart body is read where the engine stored it, and an uploaded file is never held in memory. Still open: `getBody()` copies a body from the engine's storage when it is asked for.
4. **Small PSR components:** clock (PSR-20), events (PSR-14), cache (PSR-16), HTTP client (PSR-18). *Done.* The client speaks HTTP/2 and HTTP/1.1 on the event loop, with TLS through PHP's streams, an HTTP proxy, a cookie jar, retries and a fake for tests, and finds addresses with the engine's `DnsResolver`. The cache keeps its entries in files, in a database table or in memory, behind a `Store` contract that a Redis store can later implement. File storage keeps files on named disks behind `Contracts\Storage\Disk`: a local folder and a memory disk in the framework, S3 and the services that speak its API in `crabphp/s3`, on the HTTP client rather than a blocking SDK.
5. **Database.** *Connection pool, the thin query layer, the query builder, the schema builder and migrations are done, tested on SQLite and MySQL.* Models with relationships are not planned; see the decisions. `into()` reads rows into readonly record classes of the application's, with casts from their types, and writes them back. Crab's own MySQL driver waits on the event loop behind the `Connection` contract, so a worker serves other requests while a query runs; it is a connection's `async`.
6. **Queue**, then **Scheduling**, each as its own worker group. *Done.* Jobs are kept in a database table and run by `queue:work`; scheduled tasks are run by `schedule:work`, with no cron entry. `start` starts both beside the HTTP workers when their plugins are listed, under the keeper, through the `Servers` contract, so that one command and one reload cover all three; a plugin offers a server of its own the same way.
7. **Validation, Auth.** *Validation is done, together with typed actions. Authentication is done: a way of authenticating is middleware that puts the user on the request, an action takes the user as a parameter, and tokens in the database are one such way, opt-in, with a migration the application owns, sent in a header by programs or in a cookie by browsers, whose changing requests must come from the application's own pages.* Roles and permissions are not planned; see the decisions. Sessions are done, as their own opt-in component (decision 13).
8. **Application skeleton** (`crabphp/crab`) and the `make:*` commands. *The skeleton exists, kept minimal; it grows a folder when a component arrives. The `make:*` commands are `make:migration`, `make:middleware` and `make:command`; `config:publish` writes a section's complete configuration file, and `migrate:fresh` starts a development database over.*
9. **Per-component packages**, CI and the first tagged release. Nothing above needs to be finished first: what exists is a usable API framework, and use will say what is missing.

## Direction *(proposed, 2026-10-23)*

Crab is the framework that people and AI agents can both read, change and verify safely, for long-running JSON APIs. Goal 6 leads the others: when two designs serve an application equally, the one an agent can read and check without reading the framework wins.

What stays fixed: the layers and their boundary tests, the scope of decision 6, PSR-7 and the other standards, explicit wiring with no discovery, a skeleton whose folders are by kind and whose every file means something, and `php cua describe` as the application's own description of itself.

1. **The first release.** Step 9 of the build order: per-component packages, CI and a tagged version, after which the skeleton requires a version instead of `../framework`. Ahead of it, and done: the skeleton's `AGENTS.md`, which states its conventions and says to run `php cua describe` first, and `describe` showing scheduled tasks and event listeners.
2. **Fail early, measure.** Every setting is checked when the application starts, and a wrong one stops `start` with its key and what it takes, as middleware and the logger already are (see [Errors and observability](#errors-and-observability)). *Done for settings:* rules beside the defaults, as JSON Schema, checked by `Config::check()`. *Done for numbers:* each worker counts what it handles with `Worker::count()` and reports its `stats()` to the supervisor, which keeps a file per server that `status` reads.
3. **The schema as data.** An application describes the tables it wants and Crab writes the migration that gets there, as a diff to review. Correct diffs on MySQL and SQLite are hard; this is a project of its own, begun deliberately.

Not planned: a generated OpenAPI document (see [Actions](#actions-today)); folders by feature, or a `Feature` that groups a route, a command and a migration (decision 9); actions that declare their effects, which is research.

## Decisions

All agreed on 2026-10-04:

1. **Contracts:** Crab keeps its own contract for everything a package touches.
2. **Concurrency model:** contracts are written for async drivers; blocking drivers ship first.
3. **Worker hooks:** a plugin may also implement `WorkerPlugin`, with `start(Worker)` and `stop(Worker)`.
4. **Packaging:** each component is published as its own package, at step 9 of the build order.
5. **Global helpers:** process-scope values only (`config()`, `env()`), permanently.

Agreed on 2026-10-10:

6. **Scope:** Crab is not a Laravel on another engine. It stays a framework for JSON APIs that is long-running by design, and leaves out what that does not need: there is no model layer over the query builder and no roles or permissions component. An application that wants one writes it over what is there, or brings a library. Sessions were left out here too, and were added by decision 13.
7. **Own components first:** events, cache, queue, runs, actors and scheduling are Crab's own, because each is small and the queue and the scheduler must run on the engine's worker groups, which a library with a worker loop of its own would sit beside. A third-party library remains welcome behind a contract, as a store or a driver: a Symfony cache adapter as a `Cache\Store`, for one.
8. **Guide:** the usage of every component is written for application developers in `docs/`, one page per topic, and kept in step with the code by the `sync-docs` skill.

Agreed on 2026-10-23:

9. **Folders by kind:** an application's folders are by kind (`routes/`, `app/Actions/`, `database/migrations/`), not by feature. A feature is never removed by deleting a folder: it reaches across the whole application, so a folder that claims to hold it promises a separation that is not there.
10. **PSR-7 stays,** although converting to and from it is a measurable share of the cost of the smallest request. There is no second, raw kind of route.
11. **`describe` is text first.** Agents shown the same application as this text, as TOML and as JSON answered questions about it equally well, so the cheapest form is the default: one thing to a line, each input in TypeScript notation with JSON Schema's names for its limits. `--json` gives the same with each input as JSON Schema, for tools.
12. **A connection is described by name:** `driver`, `host`, `port`, `database`, `username` and `password`, from which Crab writes the data source name. A `dsn` is accepted in their place.

Agreed on 2026-11-12:

13. **Sessions:** an application that renders pages needs somewhere to keep a visit's temporary data, so `Session` is an opt-in component after all. Its state is request scope: `StartSession` puts one request's session on the request, and an action takes it as a parameter; there is no `$_SESSION`, which a worker serving overlapping requests would share between them. It is read on first use and written only when it changed, laying each request's changes over the latest copy, and it keeps JSON values. Drivers: `file` (the default, on the cache's file store), `cookie` (signed with HMAC, not encrypted, so that no PHP extension is needed), `memory` (refused with more than one worker) and `redis` in `crabphp/redis`. Expired file and memory sessions are swept by a lottery as sessions are written, so no scheduled task is needed. Logging in stays with tokens and `CookieAuth`; carts, checkouts and orders stay in tables of their own.
