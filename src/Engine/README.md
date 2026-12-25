# Crab Engine

A PHP 8.4 networking engine with TCP, HTTP/1.1, WebSocket, coroutines, timers, and supervised worker processes.

The engine has its own event loop type, `Crab\Engine\EventLoop`, which everything is written against; `EventLoop::current()` is the loop of the running process. The default, `EventLoop::defaultLoop()`, is `PollEventLoop` on PHP 8.6 and later, on PHP's `Io\Poll` (epoll, kqueue), and `StreamSelectEventLoop` before, on `stream_select()`; both are the engine's own; backend-neutral scheduling lives in `FiberEventLoop`, so a native backend only adds how streams and signals are watched. `RevoltEventLoop` extends `EventLoop` on `revolt/event-loop` for the native ev, event and uv backends, and is the only code that names Revolt. Swoole and OpenSwoole are not required. A native backend is chosen through the loop factory: `new Runtime(loopFactory: fn () => RevoltEventLoop::create('uv'))`.

## Run it

~~~sh
composer install
php bin/crab examples/servers.php --single
~~~

The example starts HTTP on `127.0.0.1:8080`, WebSocket on `:8081`, and TCP echo on `:8082`.

~~~sh
curl http://127.0.0.1:8080/
websocat ws://127.0.0.1:8081/
~~~

For parallel workers on Unix, enable PHP's `pcntl` and `posix` extensions and omit `--single`:

~~~sh
CRAB_WORKERS=4 php bin/crab examples/servers.php
~~~

Send SIGINT or SIGTERM to the parent for bounded graceful shutdown. SIGUSR1, sent to the parent, starts replacement workers one at a time and waits for readiness before draining their predecessors. Classes already loaded into the parent are inherited, so deploying changed PHP classes requires a new parent.

A `Process\Keeper` replaces the parent without refusing a connection. It holds the listening socket and starts each parent, a generation, on it:

~~~php
// The service: binds the address, starts "php server.php", and stays.
$keeper = new Keeper(new PidFile('/run/app.pid'), '/var/log/app.log');
exit($keeper->run('tcp://0.0.0.0:8080', ['server.php'], __DIR__, static fn () => print("up\n")));

// server.php, the generation: listens on the socket the keeper passed on.
$generation = Generation::inherit();
$runtime->group('web', workers: 2)->listen('tcp://0.0.0.0:8080', $server, socket: $generation->socket);
$generation->attach($runtime);
$runtime->run();

// A deploy: a new generation, and the old one retired once the new one accepts connections.
Keeper::request($pidFile, $pidFile->pid(), 'tcp://0.0.0.0:8080', ['server.php'], __DIR__, 20.0);
~~~

`Process\Daemon::start($logFile)` puts the calling process in the background and lets the launcher `await()` its `ready()` or `fail()`; `Process\PidFile` records and finds a background server; `Process\FileWatcher` reports changed source files for a development restart. The framework's `serve --daemon`, `reload`, `stop` and `serve --watch` commands are built from these.

## Minimal HTTP server

Save a configuration file that returns a `Runtime`:

~~~php
<?php

use Crab\Engine\Http\Request;
use Crab\Engine\Http\Response;
use Crab\Engine\Runtime;
use Crab\Engine\Server\HttpServer;

$runtime = new Runtime();
$runtime->group('web', workers: 2, maxConnections: 512)
    ->listen('tcp://127.0.0.1:8080', new HttpServer(
        static fn(Request $request) => Response::text("Hello\n"),
    ));

return $runtime;
~~~

Run `php bin/crab server.php`. A group can serve several listeners; two workers and three listeners still means two serving processes. Separate groups isolate workloads in different processes.

HTTP provides strict request framing, keep-alive, ordered pipelining, chunked bodies, streaming responses, request cancellation, and configurable deadlines. Request bodies are incrementally parsed into a bounded temporary spool **before** the handler runs; live upload consumption is not exposed yet. See [HTTP behavior](src/Http/README.md).

## WebSocket

~~~php
use Crab\Engine\Network\WriteResult;
use Crab\Engine\Server\WebSocketServer;
use Crab\Engine\WebSocket\MessageType;
use Crab\Engine\WebSocket\WebSocketSession;

$group = $runtime->group('messages');
$group->listen('tcp://127.0.0.1:8081', new WebSocketServer(
    static function (WebSocketSession $session, string $data, MessageType $type): void {
        $result = $type === MessageType::Text
            ? $session->sendText($data)
            : $session->sendBinary($data);
        if ($result === WriteResult::Backpressured) {
            $session->close(1013, 'Slow receiver');
        }
    },
));
~~~

WebSocket supports masking validation, fragmented text/binary messages, ping/pong, UTF-8 checks, close handshakes, subprotocol selection and an application admission callback. Configure bounds with `WebSocket\Config`. `sendBinaryChunk()` streams a fragmented binary message; `pauseRead()` also pauses dispatch of already-buffered messages. Protocol extensions such as per-message compression are not negotiated.

For a socket on an HTTP listener, check the handshake first, finish application admission, then return its upgrade:

~~~php
use Crab\Engine\Http\Request;
use Crab\Engine\Server\HttpServer;
use Crab\Engine\WebSocket\Handshake;
use Crab\Engine\WebSocket\Config;

$server = new HttpServer(static function (Request $request) {
    $handshake = new Handshake($request, subprotocols: ['chat']);
    if ($handshake->response->status !== 101) {
        return $handshake->response;
    }
    // Do any application admission work here, before committing the 101.
    return $handshake->upgrade(
        static function (WebSocketSession $session, string $message): void {
            while ($session->sendText($message) === WriteResult::Backpressured) {
                if (!$session->awaitWritable(belowBytes: 1)) {
                    return;
                }
            }
        },
        config: new Config(pingInterval: 25),
    );
});
~~~

`Handshake::$response` keeps the existing 400, 426 and 403 refusals, or the bodyless 101; `$subprotocol` is the selected protocol or null. `upgrade()` is allowed only after acceptance and transfers unread bytes once. Its callbacks have the same shape as `WebSocketServer`.

`pingInterval` and `idleTimeout` are seconds and default to null (off). With pings enabled, an omitted idle timeout is two intervals. Any received bytes, including data, ping and pong, reset silence; sending a ping does not. Silence is measured only while reading: application read pauses and suspended message handlers stop ping and idle expiry. Resuming starts a full new silence interval. Bound your pauses and handler waits; a paused connection is not timed out. Idle expiry sends Close 1001, then cuts the peer after `closeTimeout`. One reusable deadline handles heartbeat, close and drain; activity does not replace an earlier timer registration.

A message handler may suspend. The next message is delivered only when it returns, in order. The current read batch is bounded by `maxBufferedInputBytes`; while a handler is running, further transport reading pauses. A direct `receive()` that exceeds the bound closes with 1009. Suspended handler cleanup remains owned until it returns, even if the socket closes.

`awaitWritable(?Cancellation $cancellation = null, ?int $belowBytes = null): bool` waits without polling until queued output is strictly below the threshold and a frame slot is available. The default threshold is half the output limit plus one byte. It returns false when the session starts closing or loses its transport; cancellation throws `CancelledException` and removes only that wait. Room is not reserved: always retry the send. Up to `maxWritableWaiters` (64 by default) may wait; another throws `OverflowException`. Thresholds range from one byte to `maxQueuedOutputBytes`. Waiting for an empty queue (`belowBytes: 1`) also leaves room for an individually valid message.

Drain rejects new writes immediately and spreads Close 1001 frames deterministically over at most `min(1, closeTimeout)` seconds, capped at half the remaining worker allowance. The other half remains available for the close handshake. The transport's worker deadline remains the hard cutoff and cancels pending closes. WebSockets do not contribute to the cut HTTP request count.

## Coroutines and timers

~~~php
use Crab\Engine\Async\Async;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Process\Worker;

$runtime->group('jobs', maxTasks: 128)->onStart(
    static function (Worker $worker): void {
        $worker->spawn(static function (Cancellation $cancel) use ($worker): void {
            while (true) {
                Async::sleep($worker->loop, 1.0, $cancel);
                // Perform nonblocking work here.
            }
        });
    },
);
~~~

`Worker::spawn()` tracks tasks until they exit and requests cancellation during shutdown. A group's `onStop()` callbacks run in each worker after it drains, for releasing what `onStart()` opened, and `onFailure()` receives a task that failed, which otherwise goes to PHP's error log, and a failure that escapes a timer callback, which otherwise ends the worker. Tasks return results through `await()`; cancellation of an await only cancels that wait. Pass the supplied token into async operations. HTTP handlers receive `$request->cancellation` for the same purpose. `php bin/crab examples/coroutines.php --single` runs a complete task example.

Use the worker's loop for timers: `$worker->loop->delay($seconds, $callback)`, `repeat()`, and `cancel($id)`. It is a `Crab\Engine\EventLoop`; `EventLoop::current()` returns the same one where no worker is at hand. `Async\Pool` is a bounded set of reusable resources such as client connections: `acquire()` makes one on demand up to the limit and otherwise waits, first come first served, until `release()`, a timeout or cancellation; `discard()` replaces a broken one and `run()` lends one for a callback.

`Process\Subprocess::run($argv, directory:, environment:, input:, timeout:, maxBytes:, cancellation:)` runs a command without blocking the loop and returns a `SubprocessResult` (`exitCode`, `stdout`, `stderr`, `output` in arrival order, `timedOut`, `truncated`). Arguments never pass through a shell. With the posix extension the command gets a process group of its own (through `setsid`, or perl on macOS), and the whole group is killed when it ends, times out, writes past `maxBytes` or is cancelled, so nothing it started in the background outlives it.

Fibers provide concurrency within a worker. Worker processes provide CPU parallelism. Blocking database clients, ordinary filesystem calls, DNS lookups made with PHP's own functions, or CPU loops still block their worker; arbitrary PHP functions do not become asynchronous.

## Failures

Nothing the engine catches is dropped. A handler, callback or task that throws is reported through `FailureReporter`, as is what the supervisor notices about its workers:

- A group with `onFailure(fn (Throwable $error, Worker $worker) => ...)` receives every failure caught in its workers: HTTP and WebSocket handlers, streamed responses that fail part-way, connection and accept callbacks, tasks, timers and stop callbacks.
- Without one, and for everything the parent process reports, the failure is written to standard error with its class, message and trace.
- A malformed request is answered (400, 413, 431 and so on) and is not a failure.

An HTTP handler that throws is answered with 500; one that fails after its response has started has its connection closed, so the client does not mistake a partial response for a complete one. `FailureReporter::handleWith()` replaces the destination for a whole process, which is how tests collect reports. `FailureReporter::observeWith()` only watches: it sees every report, whoever takes it, and the framework's own suite uses it to fail a run in which an assertion failed where the engine caught it.

## Transport contracts

`Network\Connection` transports bytes and does not know HTTP or WebSocket. `tryWrite()` returns:

| Result | Meaning |
| --- | --- |
| `WriteResult::Accepted` | All supplied bytes were accepted locally, possibly queued |
| `WriteResult::Backpressured` | No bytes accepted; pause production and retry after `onDrain()` |
| `WriteResult::Closed` | No more writes are accepted |

An individually oversized write throws `LengthException`. `onDrain()` signals a chance to retry; it does not reserve capacity. `shutdownWrite()` on plaintext flushes then sends FIN while retaining the read direction; on TLS it flushes and closes fully with close_notify, because PHP streams expose no safe TLS half-close; `end()` flushes and closes; `close()` releases resources immediately. Low-level application connection and cancellation callbacks must not suspend; WebSocket message handlers may suspend. Other WebSocket callbacks must not suspend. Use tracked tasks for asynchronous application work.

`onClose()` runs after socket cleanup. `onSettled()` additionally waits for service activity to finish, including asynchronous `finally` cleanup. HTTP and WebSocket message dispatch own these activity scopes automatically. Custom protocol owners can use `beginActivity()` and call its returned release closure in `finally`; a closed connection remains in worker admission accounting until all activities release it.

A raw TCP protocol is a `Server\TcpServer`: one handler for every connection's bytes, and an optional second callback given each accepted connection first, where a protocol keeps its state and asks for `onClose()` or `onDrainRequest()`. A listener sizes the connections it accepts: `$group->listen($address, $server, maxWriteBufferSize: 262_144, closeTimeout: 30.0)`.

`Network\Connector::connect($loop, $host, $port, $deadline)` opens an outbound `Connection` from a task, with `tlsHost:` for TLS; the lookup, connect and handshake suspend the task and not the worker. `Network\Relay` carries bytes to a connection for a producer that cannot stop by itself, as a proxy between two connections is: what the destination's queue refuses is held in order, the source connection is not read while anything is held, and `end()` closes the destination once the held bytes are sent.

~~~php
$toClient = new Relay($client, $upstream);
$upstream->onData(static fn (Connection $upstream, string $bytes) => $toClient->write($bytes));
$upstream->onClose(static fn () => $toClient->end());
~~~

`Network\DnsResolver::resolve($loop, $host)` finds a name's addresses first, without holding the worker: it reads the hosts file, keeps answers for as long as they hold, asks the system's name servers over UDP, and only when they give nothing falls back on the system's blocking resolver.

### UDP

`Network\UdpSocket` exchanges datagrams on the event loop. `bind()` hears from anyone and says whom each answer goes to; `connect()` has one peer, and the system drops what others send:

~~~php
use Crab\Engine\Network\UdpSocket;

$socket = UdpSocket::bind($worker->loop, '0.0.0.0', 27900);
$socket->onMessage(static function (UdpSocket $socket, string $bytes, string $remoteAddress): void {
    $socket->send($bytes, $remoteAddress);
});

$upstream = UdpSocket::connect($worker->loop, '192.0.2.1', 53);
$upstream->send($question);
~~~

Addresses are numeric, `192.0.2.1:53` or `[2001:db8::1]:53`; find a name's with `DnsResolver`. `localAddress` tells which port `bind()` with port 0 was given, and `remoteAddress` is the peer of a connected socket, null on a bound one. Callbacks must not suspend. One that throws is reported, and the socket goes on. One turn of the loop reads at most 64 datagrams or about 256 KiB before others have theirs.

`send()` never waits and queues nothing: it is false when the socket is closed or the system refused the datagram, as when its buffer is full. True means only that the system took it. On a connected socket, false can also be the peer's refusal of an earlier datagram, so the next one may go through. Datagrams hold up to 65,507 bytes over IPv4; macOS sends no more than 9,216 unless configured otherwise.

`bind()` needs PHP's `sockets` extension, since PHP's own streams would silently share a port that is already in use. When it cannot bind, the exception's code is the system's error number, such as `SOCKET_EADDRINUSE`. One process at a time can hold a port, so bind in the `onStart()` of a group with one worker, and close in its `onStop()`. A rolling restart starts the new worker before the old one ends, so a fixed port is still taken then: restart such a group instead of reloading it. A worker does not count these sockets among its connections or close them for you when it drains.

### TLS and mail DNS

Implicit TLS uses a TCP listener with SSL context options, read in each worker:

~~~php
$group->listen('tcp://127.0.0.1:4650', $protocol,
    tls: ['local_cert' => '/srv/certs/fullchain.pem', 'local_pk' => '/srv/certs/key.pem'],
    handshakeTimeout: 10.0);
~~~

Streams created by `Listener` and `Connector` have their own contexts, so PHP's mutable default SSL context cannot alter their handshakes. An outside stream handed to `Connection` must also be opened with `context: stream_context_create()`. `startTls()` rejects pre-existing SSL options that differ from its explicit options; PHP cannot remove such options from a stream.

The protocol receives the connection after the handshake. Pending handshakes count against worker admission. `remoteAddress` is the peer address and `isEncrypted()` reports encryption. A worker reload reads renewed certificate files. Implicit listener startup validates certificate/key readability, parsing and correspondence in the worker; an unusable configuration fails startup with its OpenSSL reason. Each server upgrade also validates its local certificate, so a later broken renewal is reported through the connection failure handler and closed. Local handshake setup failures include both the PHP diagnostic and the OpenSSL error queue, even when PHP emits no warning; earlier unrelated OpenSSL errors are cleared before every handshake step. Empty or non-string cipher lists fail bootstrap validation; PHP has no API to validate nonempty cipher expressions before negotiation. Bad peer handshakes and client verification failures stay quiet. A STARTTLS protocol owner validates `new Network\TlsCertificate($options)->check()` during worker bootstrap too, before accepting connections.

For STARTTLS, flush the positive reply first, then call `startTls($onReady, $options, server: true, timeout: 10.0, unread: $remainingInput)`. Queued output throws `LogicException`; parser-owned trailing plaintext supplied in `unread` closes the connection. Untouched socket bytes go to OpenSSL: a legitimate ClientHello may already be waiting after the positive reply. Discard pre-upgrade protocol state. Ordinary I/O is held during the nonblocking handshake; failure or timeout closes the connection and calls its close observers. Low-level callbacks must not suspend. A client uses `server: false`, `peer_name` and verified certificates by default. Server-to-server SMTP can explicitly pass `verify_peer: false` and `verify_peer_name: false` in the options for opportunistic TLS.

TLS reads drain decrypted records beyond short reads, with a deferred continuation at the 256 KiB turn budget. `Connection` accepts `readSize:` (1–65,536 bytes) for bounded readers. Megabyte bursts in both directions are tested with 64 KiB and 1 KiB reads.

`DnsResolver::resolveMx($loop, $host, $cancellation)` returns `MxRecord` values (`preference`, `exchange`), lowest preference first; `exchange === '.'` is a null MX. `resolveTxt()` returns one string per TXT record, joining its character strings. `resolveA()` returns IPv4 only, `resolveAaaa()` IPv6 only, and `resolvePtr($loop, $address, $cancellation)` constructs the IPv4/IPv6 reverse query and returns validated lowercase host names. These explicit lookups return an empty list for a valid answer without that record kind and never use the blocking system fallback. Their caches are separate from each other and from `resolve()`'s address-family fallback. These use UDP on the loop with cancellation, coalesced lookups and the same 5–300 second TTL bounds as address lookups. Questions and every declared answer, authority and additional record are structurally validated before accepting an answer; TXT RDATA must contain a character-string. Valid empty answers are cached; unavailable or malformed answers throw. MX/TXT never use the blocking system fallback or hosts file.

## Bounds and scope

Defaults include 512 owned TCP connections/pending connects (including closed connections still running service cleanup) and 1,024 tracked tasks per worker; 1 MiB and 4,096 entries per TCP output queue; and bounded protocol input/output buffers. Configure lower limits for the application's memory budget. These bounds do not cap memory allocated independently by application code.

The select backend, the default before PHP 8.6, has platform descriptor limits and scanning costs. The poll backend has no descriptor limit; PHP 8.6's `Io\Poll` still checks every level-triggered stream's read buffer on each wait, so a very large number of idle connections costs about 12 ns each per turn. Linux/macOS CLI are the intended targets; this change was exercised on macOS. Single-process operation does not require process extensions, but cannot forcibly interrupt blocked PHP code. Optional backends are selected through `new Runtime(loopFactory: ...)`, and a loop of your own is any class that extends `Crab\Engine\EventLoop`.

HTTP/2, HTTP/3, generic framed-protocol helpers, a cross-process job pool, and the later web framework are outside this implementation. HTTP and WebSocket are protocol servers without routing, middleware containers, ORM, templates or agent-specific features.

This replaces the experimental `Crab::run()/Server::listen()` API. The sibling application scaffold is a separate future layer.

## Manual checks

These checks are run by hand, never as part of `composer test`.

**Linux.** Builds a Linux image from the working tree with Docker and runs the suite inside it, once as shipped and once with tracing JIT in random order:

~~~sh
composer test:linux
~~~

**Soak.** The [engine maintainer tools in crabphp/benchmarks](https://github.com/crabphp/benchmarks/tree/main/engine) cycle mixed HTTP and WebSocket traffic and sample resting memory and open descriptors. Run that harness against the framework checkout being changed. It needs `wrk` and Node.js; its README gives setup, commands and report paths. Minutes prove little; run it for hours.

## Verify and measure

~~~sh
composer test
composer test -- --filter HttpTest
~~~

PHPUnit 13 is a development dependency, omitted by `composer install --no-dev`. Tests exercise real sockets, malformed frames, partial writes, cancellation, all four servers together, worker failure, rolling restart, and shutdown. Individual cases are discoverable and filterable through PHPUnit. Process-specific tests skip when their required extensions are unavailable; the single-process tests still run.

See [architecture](ARCHITECTURE.md) and [crabphp/benchmarks](https://github.com/crabphp/benchmarks) for measurements and methodology. Performance claims refer to measured workloads; this is a tested foundation, not an assertion of universal maximum throughput or completed production qualification.

**TLS.** `php84 tests/Engine/Fixtures/tls-server.php /path/to/combined-cert-and-key.pem` runs a local SMTP-shaped transport fixture on 4650 (implicit TLS) and 5870 (STARTTLS). With a localhost development certificate, both checks must verify the certificate and return `250`/`221`:

~~~sh
set -e
printf 'EHLO localhost\r\nQUIT\r\n' | openssl s_client -connect 127.0.0.1:4650 -servername localhost -CAfile /path/to/cert.pem -verify_return_error -quiet
printf 'EHLO localhost\r\nQUIT\r\n' | openssl s_client -starttls smtp -connect 127.0.0.1:5870 -servername localhost -CAfile /path/to/cert.pem -verify_return_error -quiet
~~~

`TlsTest` exercises 3 MiB bursts in both directions (64 KiB and 1 KiB reads), read pause/resume, verified and opportunistic client upgrades, injection refusal, pending-handshake admission, deadlines, and changed PHP default contexts. `DnsResolverTest` uses a local fake DNS server for MX/TXT; it contacts no public mail server.
