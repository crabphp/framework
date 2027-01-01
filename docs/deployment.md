# Deployment

- [Introduction](#introduction)
- [Running the server](#running-the-server)
    - [While developing](#while-developing)
    - [In a container](#in-a-container)
    - [Under Supervisor](#under-supervisor)
    - [Under systemd](#under-systemd)
    - [On a server you manage](#on-a-server-you-manage)
- [Deploying new code](#deploying-new-code)
    - [Services that cannot be made](#services-that-cannot-be-made)
    - [When the new code does not load](#when-the-new-code-does-not-load)
- [Finishing requests on stop](#finishing-requests-on-stop)
- [Slow answers](#slow-answers)
- [How many workers](#how-many-workers)
- [How many connections](#how-many-connections)
- [Behind a proxy](#behind-a-proxy)
- [The other processes](#the-other-processes)
    - [HTTP alone](#http-alone)
- [A deploy, start to finish](#a-deploy-start-to-finish)
- [Storage elsewhere](#storage-elsewhere)
- [A single executable](#a-single-executable)
- [Before going live](#before-going-live)
- [How a server holds together](#how-a-server-holds-together)

## Introduction

A Crab application is its own server. There's no PHP-FPM or reverse proxy required just to run PHP: `php cua start` listens on a port and serves requests directly. Deploying is just keeping one command running and reloading it when you ship new code.

This page covers the three ways to run Crab, how to deploy new code without dropping in-flight requests, and what other processes you need.

## Running the server

```sh
php cua dev                  # while developing: restarts when a file is saved
php cua start                # in the foreground, for a process manager or a container
php cua start --daemon       # in the background, returning once it is up
```

| Option | |
| --- | --- |
| `--address=tcp://0.0.0.0:8080` | Where to listen; the default is `server.address` |
| `--port=8081` | Listen on this port, at the host of `server.address` (`127.0.0.1` unless set) |
| `--workers=4` | Worker processes; the default is `server.workers` |
| `--single` | Serve in this one process, without the `pcntl` and `posix` extensions |
| `--daemon`, `-d` | Serve in the background; `start` only |
| `--watch=app,config` | What to watch, in place of `server.watch`; `dev` only |

Value options are checked before server control: `--workers` and `SERVER_WORKERS` in the skeleton are positive whole numbers within PHP's integer range; `--address` is `tcp://host:port` (bracket IPv6 hosts); `--port` is a whole number from 0 to 65535, and is refused beside `--address`; and `--watch` lists existing readable local files or folders without empty entries. Mistyped values fail before startup, reload or restart contacts the running server.

Two applications on one machine each need a port of their own. `--port` changes only the port, so the host stays the one `server.address` names:

```sh
php cua start --daemon              # 127.0.0.1:8080
php cua start --daemon --port=8081  # another application, on 127.0.0.1:8081
```

### While developing

`dev` is for local development. It runs `start` as a child process and automatically restarts whenever a PHP file under `app`, `config`, or `routes`—or `app.php` or `.env`—is added, changed, or removed. If your code fails to load, the error stays on screen and saving a fix restarts the server automatically.

Set `server.watch` to other paths. `start` never watches, so a deploy that writes files does not restart a production server.

`dev` and `start --single` cannot be reloaded, and `stop` does not find them; stop them where you started them.

### In a container

Run the server in the foreground and let the platform keep it alive:

```text
CMD ["php", "cua", "start", "--address=tcp://0.0.0.0:8080"]
```

A container is replaced, not reloaded: a deploy starts new containers and stops the old ones, and the platform moves traffic between them. Where the code is a mounted folder instead, `docker exec <container> php cua reload` gives the server new code and leaves the container running. On SIGTERM the server gives its requests up to `server.drain` seconds to finish, then cuts remaining connections and stops. Give the platform longer than that before it kills the container: `docker stop` waits 10 seconds, Kubernetes 30.

A container whose files cannot be written serves as well, but `reload` cannot reach it, since `storage/` is where it would find the server; `start` says so.

Point the platform's health check at the [health path](configuration.md#a-health-check), `GET /up`, after asking for it with `withRouting(health: '/up')` in `app.php`.

#### Ready for traffic

A platform that tells *alive* from *ready* restarts a container that fails the first check, and only stops sending traffic to one that fails the second. Keep the two apart. `/up` says the worker answers. A readiness action can also ask the database and the cache:

```php
namespace App\Actions;

use Crab\Contracts\Cache\Cache;
use Crab\Contracts\Database\Database;
use Crab\Http\HttpException;

final readonly class Ready
{
    public function __construct(
        private Database $db,
        private Cache $cache,
    ) {}

    public function handle(): array
    {
        try {
            $this->db->select('SELECT 1');
            $this->cache->get('ready');
        } catch (\Throwable $error) {
            // Logged with its cause; the client is told no more than this.
            throw new HttpException(503, 'Not ready.', previous: $error);
        }
        return ['status' => 'ready'];
    }
}
```

```php
// routes/web.php
Route::get('/ready', Ready::class);
```

Point the readiness probe at `GET /ready` and the liveness probe at `GET /up`. When the database is down, every container stops taking traffic and none is restarted, since restarting would not bring the database back. Ask only what every request needs: a mail plugin or a payment API that is down should fail the requests that use it, not take the whole service out of rotation.

Give the probe a short timeout of its own, a second or two. The database's `timeout` setting bounds connecting and waiting for a free connection; a query has no deadline of its own, so a database that accepts the connection and then hangs is caught by the probe's timeout.

### Under Supervisor

Have Supervisor keep `start`, and reload it from your deploy:

```text
; /etc/supervisor/conf.d/shop.conf
[program:shop]
command=php cua start
directory=/srv/shop
user=www-data
autostart=true
autorestart=true
redirect_stderr=true
stdout_logfile=/var/log/shop.log
stopwaitsecs=20
```

```sh
php cua reload               # as the same user, in the deploy script
```

`reload` gives the server the new code without refusing a connection, and Supervisor notices nothing: the process it started stays, with the same process id, and what the new code prints goes to the same log. A reload that cannot start leaves the old code serving, as [below](#deploying-new-code).

- **Set `stopwaitsecs` above `server.drain`,** by a few seconds, or as long as your slowest job needs. Supervisor waits 10 seconds unless told, then kills the server; its workers then have one second left, and requests still running are cut. Nothing stays on the port, so the server Supervisor starts next can take it.
- **Stop and restart it with Supervisor:** `supervisorctl stop shop`, `supervisorctl restart shop`. `php cua stop` stops the server too, but Supervisor starts it again at once, and the command reminds you. `php cua restart` is refused: it would start a second server beside the one Supervisor starts.
- **When the server cannot go on,** because its processes died six times within a minute, it exits with a failure, and Supervisor starts it again.
- **Keep one process:** `numprocs=1`. The server has workers of its own, `server.workers`.

A server that was started before the framework could do this needs one `supervisorctl restart` first.

### Under systemd

```text
[Service]
WorkingDirectory=/srv/shop
ExecStart=/usr/bin/php cua start
ExecReload=/usr/bin/php cua reload
KillMode=mixed
TimeoutStopSec=20
Restart=always
```

`systemctl reload shop` is then a deploy without a gap, and its output is in the journal. `KillMode=mixed` tells only the server to stop, which stops its workers in order, and ends whatever is left after `TimeoutStopSec`; set that above `server.drain`. Stop and restart it with `systemctl`.

### On a server you manage

Choose the production settings and prepare the database in [A deploy, start to finish](#a-deploy-start-to-finish), then have a process manager keep it, as above, or run it in the background yourself:

```sh
php cua start --daemon       # start
php cua status               # its workers and what they have handled; exit status 0 when it runs
php cua reload               # new code, without refusing a connection
php cua restart              # stop, then start: a short gap
php cua stop                 # allow server.drain seconds for requests, then stop
```

`start --daemon` returns when the server accepts connections, and fails with the reason when it cannot start, so a deploy script can trust its exit status.

`stop` uses the running server's longest remaining stop allowance, with time to deliver the signal and collect its processes. Changing `server.drain` on disk, even to an invalid value, does not shorten that wait. `restart` drains the old server the same way, then uses the new configuration to start its replacement. An older server without a recorded allowance uses the configuration fallback, at least 15 seconds by default.

`--timeout` sets a graceful stop's wait exactly, including `--timeout=15`. Give a finite number of seconds at least zero; an invalid value is refused before the server is contacted. A shorter explicit timeout can return before draining finishes. Use `--force` to cut requests and end the background server, including registered programs. When the keeper does not lead its own session, force ends only the keeper, reports that workers may remain and exits non-zero; whatever started the server must end them.

```sh
php cua stop --timeout=15     # give a graceful stop exactly this wait
php cua stop --force          # cut requests and end the whole server now
```

The process id is in `server.pid` (`storage/crab.pid`) and everything the server prints goes to `server.log` (`storage/logs/server.log`).

Nothing starts a background server again when the machine restarts, or when the server gives up. A [process manager](#under-supervisor) does.

### What a server is doing

`status` shows every server of the application that is running, in the background or the foreground, `queue:work` and `schedule:work` included. It says when each was last reloaded:

```text
$ php cua status
In the background on http://127.0.0.1:8080, pid 4120, up 3h 12m, reloaded 25m ago
  HTTP on poll, up to 512 connections per worker, soft NOFILE 4096

  Worker       Pid   Up      Handled                 Connections  Memory  State
  -----------  ----  ------  ----------------------  -----------  ------  ---------------------
  http #0      4188  25m 3s  48,210 requests         12           6 MB    ready
  http #1      4201  4m 9s   7,032 requests          9            6 MB    ready, restarted once
  queue #0     4190  25m 3s  1,204 jobs, 3 failed    0            8 MB    ready
  schedule #0  4191  25m 3s  50 runs                 0            4 MB    ready

  Its output goes to /srv/app/storage/logs/server.log.
```

- **Handled** counts since the worker started: HTTP requests, queue jobs tried and those that failed, scheduled task runs. A reload or a restart starts the count again, so the numbers are for the code now running.
- **restarted** says how many times the server started that worker again after it died. A worker that dies keeps dying for a reason worth reading in the log.
- **State** is `starting` until the worker accepts work, then `ready`; `retiring` while it finishes what it has before a reload or a stop replaces it.
- A server that has not said how it is doing for five seconds is marked as *not heard from*: it is stuck, or too busy to run its loop.

`status --json` prints the same for a monitor or a script. Each server rewrites a file about once a second in `storage/crab.stats/`, beside `server.pid`, and removes it when it stops; `status` reads those files and passes over any left by a server that was killed. On Linux the file is kept in memory, in `/dev/shm`, and `storage/crab.stats/` holds a link to it, so an idle server does not write to the disk.

## Deploying new code

A running server holds the code it started with. `reload` is how new code goes live, for a server in the foreground or the background:

```sh
php cua reload
```

The server starts a new process, with the code and configuration as they are now, on the socket it already listens on. When every worker of the new process accepts connections, the old process gives its requests up to its `server.drain` limit to finish and stops.

- **Connections keep being accepted.** The old and the new process accept from the same socket. Requests already in flight finish within the old workers' `server.drain` limit; connections still open at that limit are cut.
- **A reload that fails at startup leaves the old process serving.** Settings that do not fit are refused before the running server is touched. So is a service the code names and the container cannot make, as described in [Services that cannot be made](#services-that-cannot-be-made). Syntax errors, middleware construction and plugin start hooks fail here too. What a constructor or a closure binding does when it runs is still found by the first request that needs it.
- **It starts the server as it was started.** An `--address`, `--port` or `--workers` typed to `start` is kept by every `reload` and `restart` after it; one left to `server.address` or `server.workers` follows the configuration as it is now. Typing one to `reload` changes it without refusing a connection, and it is kept from then on:

```sh
php cua start --workers=4            # four workers, whatever server.workers says
php cua reload                       # still four
php cua reload --workers=8           # eight from now on, with no gap
```

A new `--address` or `--port` is bound before the new process starts, and the old one lets the old address go when it stops.

**After upgrading the framework, restart once.** `reload` gives the new code to a new server process, but the process that holds the socket and starts each one stays as it is for as long as the service runs, and keeps the framework it started with. Its fixes, and any change to how it talks to its server processes, apply only after `php cua restart` (with a process manager, `supervisorctl restart` or `systemctl restart`), at the cost of a short gap. Upgrading your own code or other packages needs only `reload`.

**Some servers cannot be reloaded,** and `start` says so when it starts them in the foreground: one with [a server on an address of its own](plugins.md#a-server-of-your-own-beside-http) beside HTTP, unless that is kept across reloads, and one that cannot write to `storage/`. Restart those for new code.

One application runs one server: a second `start` is refused, in the foreground and the background alike. To run two beside each other, give each a `server.pid` and an address of its own.

### Services that cannot be made

Before a server starts, and before a reload hands over, the framework follows what each piece of unattended code needs from the container, without making any of it:

- each route's action, and the middleware given by name;
- every listener;
- every scheduled task, job and command.

An interface nothing binds, a class that no longer exists, or a constructor parameter that cannot be autowired stops the start or the reload. Every problem is listed at once, each with where it is named:

```text
The server was not reloaded, and goes on serving as it was: 2 services cannot be made:
  Route POST /roms: App\Actions\ImportRom needs App\RomScanner, which has no binding and is not a class that can be constructed.
  A listener for App\Events\RomImported: App\Listeners\IndexRom needs App\Search\Index, which is bound to App\Search\Engine, which takes $url, which cannot be autowired; bind App\Search\Engine with a closure.
```

`php cua describe app` lists the same problems, so a CI step can find them before a deploy. Nothing is constructed, so no constructor runs and nothing opens a connection. A closure binding is taken on trust, since only running it would tell. A job pushed from code is not named anywhere until it is pushed, so it is not checked. Commands typed at the console are not checked either: they fail in front of whoever typed them.

### When the new code does not load

`php cua` loads the application before it runs a command. When the new code cannot be loaded, because of a syntax error or a plugin that throws, `status` and `stop` still run, from the files the server keeps in `storage/`:

```sh
php cua status
# The application cannot be loaded, so this is from the files in storage/ alone: ParseError: ...
# In the background on http://127.0.0.1:8080, pid 4120, up 2h 5m
```

Every other command, `reload` among them, says why the application did not load and stops. The running server is not touched: it goes on serving the code it started with until you fix the files and `reload`, or `stop` it.

Without the application, `status` and `stop` cannot read `server.pid`, so they look in `storage/crab.pid`. When the setting puts the file elsewhere, give the path with `--pid`:

```sh
php cua stop --pid=/srv/api/shared/crab.pid
```

Both commands check that the process named in the file is the server it recorded, started at the time it recorded. A stale file whose number now belongs to another process is refused, not signalled.

> [!NOTE]
> An application whose `cua` predates this still loads the application first, and `status` fails with it. Replace the last line of `cua` with `exit(Crab\Cua::run(__DIR__ . '/app.php', array_slice($argv, 1)));`.

> [!NOTE]
> Sending the server SIGUSR1 replaces its workers one at a time with the code it already has. It does not load new code; `reload` does.

## Finishing requests on stop

Set `server.drain` when a report request needs more than the default five seconds to finish during a deploy:

```php
// config/server.php
'drain' => 30.0,
```

After an HTTP worker stops accepting connections, it has this many seconds to finish its in-flight requests. Stop, reload, restart and a watched restart use the same limit. The setting accepts a finite number of seconds greater than zero; an invalid value stops `start` at startup.

At the limit, the worker cuts its remaining connections and logs one warning with its process id and the number of connections still reading, handling or answering a request. Idle keep-alive connections do not add to that count. If the logger throws, the same warning goes to standard error and the logger's failure is reported separately; worker plugins still stop.

The HTTP supervisor allows `server.drain` plus one second for cleanup, regardless of another worker group's stop allowance. The background keeper and watcher allow additional time for the generation to exit. On reload, the old generation keeps its old allowance and the new generation uses the new setting. The keeper continues enforcing retiring generations' deadlines during startup and failed-start cleanup. A stop during startup includes the starting generation in the same shutdown pass. Request and response timeouts still apply while draining.

Give your container or process manager enough termination time for the drain and process cleanup. Blocking PHP code holds the worker's event loop. If the worker cannot stop, its supervisor ends it and reports the group, process id and seconds allowed once. A worker blocked in PHP cannot count its connections, so that supervisor notice is the only record in that case.

## Slow answers

An answer has `server.response_timeout` seconds, 30 unless set, from when its request has arrived until its first byte, and again between any two parts of it. After that the connection is closed with nothing said, and the request's `cancellation()` is cancelled. An action that waits longer for a queue worker or another service needs more:

```php
// config/server.php
'response_timeout' => 100,
'drain' => 100,
```

```text
# nginx
proxy_read_timeout 110s;
```

Keep the waits in order, each longer than the one inside it: what the action waits, then `server.response_timeout`, then the proxy's own wait, which is 60 seconds in nginx unless set. The innermost then ends first, and the client gets an answer you wrote rather than the proxy's 502 or 504. `server.drain` is to be as long as well, or a deploy cuts such a request short.

## How many workers

Start with one worker per CPU core; environment names such as `SERVER_WORKERS`, `APP_DEBUG` and `LOG_LEVEL` work only when your configuration files read them:

```text
SERVER_WORKERS=4
```

A worker serves many requests at once as long as they wait through Crab, as calls made with the [HTTP client](http-client.md) do. A database query or heavy computation holds its worker until it is done. So:

- An API that mostly calls other services needs few workers.
- An API that mostly queries the database needs more: roughly as many as the queries you want running at once, and no more than the database allows connections. Each worker opens up to its database connection's `pool`.

Workers share nothing. Anything two requests must both see, a cache entry, a rate limit, a session, belongs in the database, the cache or a store they share, never in a worker's memory: with more than one machine, keep [sessions](sessions.md#choosing-a-driver) in Redis.

## Fresh workers

A worker lives for as long as the server does, and PHP seldom gives back memory it has taken: one large request leaves its worker at that size. So each HTTP worker is replaced by a fresh one after about `server.max_requests` requests (10,000, give or take a tenth so that workers started together are not replaced together) and once PHP holds more than `server.max_memory` for it (`128M`), checked as each request arrives. The new worker starts first and the old one stops once it is ready, finishing what it has in hand as on a reload, so no request waits or is refused, even with one worker. Being replaced is not a restart: it does not count toward the five restarts a minute that stop the server. `php cua status` shows how often each worker was replaced and why:

```text
http #0   4122   3h 2m   9,412 requests   2   38 MB   ready, replaced 3 times, last for its requests
```

A worker replaced now and then is healthy. One replaced for its memory every few minutes is holding on to something; look for what grows. Set either to `0` to turn it off, or raise it for an application that starts large:

```text
SERVER_MAX_REQUESTS=50000
SERVER_MAX_MEMORY=256M
```

`server.memory_limit` (`512M`) is PHP's memory limit in each HTTP worker where php.ini sets none (`-1`, the default of PHP's command line), so one request that runs away ends its own worker, which is started again, rather than taking the machine's memory. A limit php.ini sets is kept; `0` leaves PHP as it is.

A worker is replaced only under a supervisor, with PHP's `pcntl` extension; a server started with `--single` carries on past both limits. In the engine, these are `Crab::maxRequests()` and `Crab::maxMemory()` on a worker group, and `Worker::recycle($reason)` asks for a replacement from code.

## How many connections

Run `php cua status` to see the loop the server chose, its connection limit per HTTP worker and the soft limit on open file descriptors (NOFILE) the workers inherited. In `status --json` these are `loop`, `max_connections` and `nofile` under the HTTP server's `about`. The running server records them at startup. Where PHP cannot read the limit, `nofile` is null and the line leaves it out.

`server.max_connections` defaults to 512. It counts incoming HTTP and upgraded connections together, including idle ones. Each takes a descriptor. Leave room under NOFILE for listeners, logs, open files, database and Redis connections, and the [HTTP client's pools](http-client.md#configuration) for every server you call. For example, 800 incoming connections and four full pools of eight use 832 descriptors before those other costs. `status` warns if the incoming limit alone reaches or exceeds NOFILE. Check your peak usage even if there is no warning.

With `server.loop` set to `auto`, Crab uses PHP's `Io\Poll` where available from PHP 8.6 (epoll on Linux, kqueue on macOS and BSD). Otherwise it uses `select`. On `select`, Crab refuses a limit above 900. PHP's `stream_select()` needs each watched descriptor number below the compiled `FD_SETSIZE`, usually 1024. Other open files can put a socket over that boundary even with fewer than 900 connections. Raising NOFILE leaves that boundary in place.

To compare the loops on PHP 8.6, run the same route with one worker and a fixed number of busy connections. Try `server.loop` set to `select` and then `poll`, reloading between runs. Repeat both with idle keep-alive connections open alongside the busy ones, staying within both limits. Compare worker CPU, latency, throughput and errors. Scanning idle sockets costs `select` time even when few sockets are ready.

For more connections per worker, use `poll` or install `ev`, `event` or `uv` and set `server.loop` to it. Raise `server.max_connections` and, if needed, the descriptor limit in the environment that starts the server. Restart the service after changing that environment.

```text
# systemd, in [Service]
LimitNOFILE=65536

# a shell that starts the server
ulimit -n 65536

# Docker
docker run --ulimit nofile=65536:65536 ...
```

Each connection also costs memory for its buffers; see the [WebSockets](websockets.md#configuration) limits when sockets stay open.

## Behind a proxy

The application HTTP server uses plaintext HTTP by default. Custom engine listeners can use [implicit TLS and STARTTLS](../src/Engine/README.md#tls-and-mail-dns). For production HTTP, put a proxy that terminates TLS in front of it: Nginx, Caddy, or your platform's load balancer.

```text
server {
    listen 443 ssl;
    server_name api.example.com;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $remote_addr;
        client_max_body_size 50m;
    }
}
```

Keep the server on `127.0.0.1` so that only the proxy reaches it. Match the proxy's body limit to `server.max_body`.

Tell the application which proxy you trust, so `ip()` and address-based rate limits see the client:

```php
// app.php
use Crab\Http\TrustedProxies;

->withMiddleware(prepend: [new TrustedProxies(['127.0.0.1'])])
```

Name only the addresses of proxies you control; use your proxy's address if it is on another machine.

## The other processes

`start` runs, beside HTTP, the server of every plugin listed in `app.php` that has one: the queue's workers for `QueuePlugin`, the scheduler for `SchedulePlugin`, and any a package's plugin adds, such as the actors of [crabphp/actors](https://github.com/crabphp/actors) when the broadcast carrier is Redis. No cron or separate process manager is needed, and no setting switches them on: listing the plugin is what does. One setting switches all of them off, for a server that is to answer and do nothing by itself: see [HTTP alone](#http-alone).

```text
$ php cua start
Starting Shop server on http://127.0.0.1:8080

  Server    Workers  Runs
  --------  -------  -------------------------------
  http      2        http://127.0.0.1:8080
  queue     3        queue:work: mail x1, default x2
  schedule  1        schedule:work

Press Ctrl+C to stop
```

Each server running under `start` has an id: `http`, `queue`, `schedule`. They are started, stopped and reloaded together: `reload` after a deploy gives every one of them the new code, each given its shutdown period to finish the work in hand before remaining workers are ended. A server registered with `reloads: false` is the exception: `reload` leaves it running, and only `restart` and `stop` end it; see [Keeping a server across reloads](plugins.md#keeping-a-server-across-reloads). Each has processes of its own, so a slow job never holds up a request. With HTTP alone, `start` prints no server table; `php cua describe` lists every server registered.

| On | What runs | Mind |
| --- | --- | --- |
| Your own machine | what `app.php` lists | A listed queue runs its jobs as you work |
| One server | HTTP, and the queue and schedule when listed | One command, one reload |
| Several servers | the same on each | Every one runs a scheduler: mark tasks [`onOneServer()`](scheduling.md#several-servers), so each runs once among them |

`php cua queue:work` and `php cua schedule:work` still run a queue's workers or the scheduler on their own, for a machine that serves no HTTP. Keep them alive with systemd, Supervisor or containers and restart them after deployment; `reload` only covers what `start` runs.

### HTTP alone

A second server on the same database may have to answer requests and leave the work to the first: a new version that runs beside the old one and takes no visitors yet, or a machine that only serves HTTP. Set `server.alone`:

```php
// config/server.php
'alone' => env('SERVER_ALONE', false),
```

`start` then runs HTTP, with as many workers as ever, and nothing registered beside it. Jobs that its requests push stay in the queue for whoever works on it, and no task is run. As work that nobody does is easily forgotten, `start` and `status` both say it:

```text
In the background on http://127.0.0.1:8080, pid 4120, up 3h 12m
  HTTP on poll, up to 512 connections per worker, soft NOFILE 4096
  HTTP ALONE. NOT STARTED: queue, schedule
```

Take the setting away and `reload` to start them, or `restart` where a server is [kept across reloads](plugins.md#keeping-a-server-across-reloads). `queue:work`, `schedule:work` and every other command run when you type them, whatever the setting.

`--single` serves HTTP alone too, as one process has room for nothing else. To add a server of your own to the list, a WebSocket server, a command of yours, or a program such as `npm run dev`, see [Service plugins](plugins.md#a-server-of-your-own-beside-http).

To see all of it on one page, requests, the queue, scheduled tasks, workers and exceptions, install the `crabphp/clockwerk` package, a dashboard served by the application itself at `/clockwerk`.

See [Queues](queues.md#in-production) and [Task scheduling](scheduling.md#running-the-scheduler).

## A deploy, start to finish

For one machine running HTTP, and the queue and scheduler its `app.php` lists, set these production values in `.env`. Choose `SERVER_WORKERS` for the machine; four is an example.

```text
APP_DEBUG=false
APP_URL=https://api.example.com
LOG_LEVEL=info
SERVER_WORKERS=4
```

Set `APP_URL` to the public application URL: [named links](routing.md#named-routes) use it in actions, jobs and commands alike.

When using the database queue, generate its migration once with `php cua queue:install` and ship it with the application. Then run this deploy script from the application directory:

```sh
set -e
git pull                                 # or unpack the new release
composer install --no-dev --optimize-autoloader
php cua migrate
php cua reload
```

Installation and migration must succeed before reload; `set -e` stops the script at a failed step. For the first deployment, start the server in place of `php cua reload`, with `supervisorctl update`, `systemctl enable --now shop` or `php cua start --daemon`. The one command manages HTTP, queue and scheduler, so there are no separate services to restart. If you deliberately run workers separately, restart those services only after the preceding steps succeed.

Run the migrations before the reload, and write them so that the old code still works on the new tables for the moment between the two: add a column in one deploy, start using it in the next.

## Storage elsewhere

Everything the application writes is in one folder, `storage/` in the application's folder by default: logs, `server.pid` and the stats beside it, the file cache, the `local` disk and a SQLite file. Move it without touching the code with `CRAB_STORAGE`, or in `app.php`:

```text
# .env, or the real environment
CRAB_STORAGE=/var/lib/shop
```

```php
return App::configure(__DIR__)
    ->withStorage('/var/lib/shop')       // takes precedence over CRAB_STORAGE
    // ...
```

A relative `CRAB_STORAGE` is followed from the working directory; a relative `withStorage()` from the application's folder. Settings that name `storage/...`, such as `log.path` and `server.pid`, follow the folder, and a configuration file names a file in it with `storage_path('database.sqlite')` in place of `dirname(__DIR__) . '/storage/database.sqlite'`.

For deploys into a new release folder each time, point every release at one shared folder: `reload` then finds the server from any of them. When the application cannot be loaded, `status` and `stop` find the server through `CRAB_STORAGE` from the real environment only, since they do not read `.env` or `app.php` then; give `--pid` otherwise.

## A single executable

An application can ship as one file that holds PHP and the application together: copy it to a server and run it, with no PHP installed there. [crabphp/build](https://github.com/crabphp/build) makes it, from a prebuilt PHP of [static-php-cli](https://static-php.dev). It is a development package, and has no plugin to list:

```sh
composer require --dev crabphp/build
vendor/bin/crab-build                          # dist/shop, for this machine
vendor/bin/crab-build --target=linux-x86_64    # for a Linux server, from a Mac
```

The application's folder is not changed. `storage/`, `tests/`, `.env` and the development packages are left out, and the build says what will not work from inside a file. A new application is about 17 MB, most of it PHP.

`./shop` is then `php cua`: `./shop migrate`, `./shop start --daemon`, `./shop reload`, `./shop status`. What the application writes, and its `.env`, are beside the file, since nothing can be written inside it: `storage/` is made next to `shop` when first needed, and `CRAB_STORAGE` moves it as usual. Workers, servers beside HTTP, servers kept across reloads, `reload` and `restart` all work as they do under `php`.

To update, move the new file into the place of the old one, since a file that is running cannot be written over, then `./shop reload`. No request is dropped.

- **The code is fixed in the file.** Configuration files and routes are part of it; a change is a new build. Settings that differ between machines belong in `.env`.
- **Commands that write into the application's folder,** such as `make:command` and `config:publish`, are for development, not for the executable; and `dev` has no files to watch.
- **One platform per build:** Linux on x86-64 or ARM, or macOS on Apple silicon.
- **No static files:** `public/` is not served from inside the file. Serve it from a proxy or a CDN.
- **Slower than an installed PHP:** the prebuilt one has no OPcache. A simple JSON route answered about 30% fewer requests a second; one that waits on a database loses less.

## Before going live

- `APP_DEBUG=false`. Debug mode shows traces to clients.
- `APP_URL` set to the externally reachable HTTPS URL, so [named links](routing.md#named-routes) point to production.
- `LOG_LEVEL=info` or `warning`, and a `log.path` you collect or rotate.
- Choose `SERVER_WORKERS` explicitly; the skeleton starts with one for development.
- List the plugins the application uses in `app.php`, and apply the database queue migration before starting. With more than one server, each runs the scheduler: mark tasks `onOneServer()`.
- The `pcntl` and `posix` extensions, for workers and `reload`.
- Connections per worker within the loop's reach: at most 900 on `select`; beyond that PHP 8.6's `poll` loop or a native `server.loop`, and a raised descriptor limit, as in [How many connections](#how-many-connections).
- OPcache on, with `opcache.enable_cli=1`: the server runs under PHP's command line.
- The JIT on, with `opcache.jit=tracing` and a `opcache.jit_buffer_size` such as `64M`: about 12% more requests on a small JSON response. PHP 8.4 ships with `opcache.jit=disable`, which cannot be changed once PHP has started, so set it in `php.ini` or with `php -d opcache.jit=tracing cua start`.
- A proxy with TLS in front, and the server on `127.0.0.1`.
- `TrustedProxies` in `app.php`, naming only the proxy addresses you control, so clients have their own address-based limits.
- `storage/` writable by the user the server runs as.
- `php cua status --json` and `GET /up` in your monitoring.

## How a server holds together

```text
keeper            holds the listening socket; its process id is the server's and never changes
├─ server         the application, loaded once; a reload starts a new one beside it and retires this one
│  ├─ worker      serves requests
│  └─ worker
└─ held server    only with servers kept across reloads; a reload leaves it, a restart replaces it
   └─ worker
```

- **The keeper** binds the address once and passes the socket to each server process it starts. It serves nothing and loads none of your code, so it never needs replacing. Restart it only after upgrading the framework itself. In the foreground it is the process you or your process manager started, and it takes about 20 MB. `dev`, `--single` and a server that cannot be reloaded have none.
- **A server process that dies is started again** by the keeper, on the socket that never closed. Six deaths within a minute and the keeper gives up and exits with a failure. The held server is looked after the same way, and `status` lists it as `kept across reloads`.
- **When the keeper itself is killed,** its server processes notice at once and stop. In the background they finish their requests first. In the foreground they have one second, since whatever kept the server starts another right away, and that one waits up to three seconds for the address.
- **The new process starts in the directory `reload` was run from.** Deploying into a new release folder and reloading from there works, as long as `storage/` is shared between the folders, since the process id file is how `reload` finds the server; see [Storage elsewhere](#storage-elsewhere).
