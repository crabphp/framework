<?php

declare(strict_types=1);

namespace Crab;

use Crab\Engine\FailureReporter;
use Crab\Engine\Process\Daemon;
use Crab\Engine\Process\FileWatcher;
use Crab\Engine\Process\Generation;
use Crab\Engine\Process\Interpreter;
use Crab\Engine\Process\Keeper;
use Crab\Engine\Process\KeeperClient;
use Crab\Engine\Process\PidFile;
use Crab\Engine\Process\ProcessGroup;
use Crab\Engine\Runtime;

/**
 * Runs the application's server and controls one that is running: in the
 * foreground, in the background, restarted when files change, stopped,
 * and replaced by a new one without refusing a connection. The `start`,
 * `stop`, `reload`, `restart` and `status` commands are this class with
 * words around it.
 *
 * A server is two levels of process: a keeper, whose process id is the
 * service's and never changes, and under it the server proper, which a
 * reload replaces. The keeper's id is written to "server.pid". In the
 * background everything printed goes to "server.log"; in the foreground
 * the keeper is the process that was started, and prints where it does.
 * Both files default to the storage folder. `dev`, `--single` and what
 * unkeepable() names serve without a keeper, and cannot be reloaded. Finding, reading and stopping a running server
 * needs only those files, and is ServerFiles.
 *
 * Servers registered with `reloads: false` run in a second server process
 * under the keeper, which a reload leaves as it is.
 */
final class Server
{
    /**
     * What a developer edits, watched when "server.watch" does not say.
     */
    public const WATCHED = ['app', 'app.php', 'config', 'routes', '.env'];

    /**
     * The "server" section's settings, at their defaults.
     */
    public const DEFAULTS = [
        'address' => 'tcp://127.0.0.1:8080',
        'workers' => 1,
        'alone' => false,
        'watch' => self::WATCHED,
        'public' => 'public',
        'max_body' => 1_048_576,
        'body_timeout' => 30,
        'response_timeout' => 30,
        'drain' => 5.0,
        'max_connections' => 512,
        'max_requests' => 10_000,
        'max_memory' => '128M',
        'memory_limit' => '512M',
        'loop' => 'auto',
        'pid' => ServerFiles::PID,
        'log' => ServerFiles::LOG,
    ];

    /**
     * A size in bytes, as a whole number or as php.ini writes it ("128M"); 0 for none.
     */
    private const BYTES = [
        'type' => ['integer', 'string'],
        'minimum' => 0,
        'pattern' => '^(0|[1-9][0-9]*[KMG]?)$',
        'examples' => ['128M', '1G', 0],
    ];

    /**
     * What each of the "server" section's settings may be.
     */
    public const RULES = [
        'address' => [
            'type' => 'string',
            'pattern' => '^tcp://(\\[[^\\]]+\\]|[^:/?#\\s]+):[0-9]{1,5}$',
            'examples' => ['tcp://127.0.0.1:8080'],
        ],
        'workers' => ['type' => 'integer', 'minimum' => 1],
        'alone' => ['type' => 'boolean'],
        'watch' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'minItems' => 1],
        'public' => ['type' => ['string', 'null'], 'minLength' => 1],
        'max_body' => ['type' => 'integer', 'minimum' => 1],
        'body_timeout' => ['type' => 'number', 'exclusiveMinimum' => 0],
        'response_timeout' => ['type' => 'number', 'exclusiveMinimum' => 0],
        'drain' => ['type' => 'number', 'exclusiveMinimum' => 0],
        'max_connections' => ['type' => 'integer', 'minimum' => 1],
        'max_requests' => ['type' => 'integer', 'minimum' => 0],
        'max_memory' => self::BYTES,
        'memory_limit' => self::BYTES,
        'loop' => ['enum' => ['auto', 'select', 'poll', 'ev', 'uv', 'event']],
        'pid' => ['type' => 'string', 'minLength' => 1],
        'log' => ['type' => 'string', 'minLength' => 1],
    ];

    /**
     * A watched child reports its computed stop allowance on this pipe.
     * The launcher keeps old code and configuration across file changes.
     */
    private const WATCH_REPORT = 3;

    public function __construct(
        private readonly App $app,
    ) {}

    /**
     * The files this application's server keeps of itself, where its
     * settings put them; see ServerFiles. "server.pid" and "server.log"
     * are inside the application's folder unless absolute.
     */
    public function files(): ServerFiles
    {
        $pid = (string) $this->app->config->get('server.pid');
        try {
            $stats = $this->app->path(ServerFiles::statsBeside($pid));
        } catch (\LogicException) {
            // An application with no base path has nowhere of its own to keep them.
            $stats = null;
        }
        return new ServerFiles(
            $this->path($pid),
            $this->path((string) $this->app->config->get('server.log')),
            $stats,
            $this->grace(...),
        );
    }

    /**
     * Has the runtime keep a stats file, when there is somewhere to keep it.
     *
     * @internal For App, whose runners keep one too.
     *
     * @param array<string, mixed> $about
     */
    public function keepStats(Runtime $runtime, array $about): Runtime
    {
        $directory = $this->files()->stats;
        if ($directory === null) {
            return $runtime;
        }
        if (isset($about['address'])) {
            // Read here, before the workers inherit this process's limits.
            // The shell running status may have different ones.
            $about['loop'] = $this->app->serverLoop();
            $about['max_connections'] = (int) $this->app->config->get('server.max_connections');
            $about['nofile'] = function_exists('posix_getrlimit')
                ? posix_getrlimit(POSIX_RLIMIT_NOFILE)[0] ?? null
                : null;
        }
        return $runtime->stats($directory, $about);
    }

    /**
     * Seconds a server process is given to stop before it is ended from
     * outside: longer than its own workers are given, so that it is the
     * one that ends them. Ended first, it would leave a worker that is
     * stuck with no one to end it.
     */
    private function grace(): float
    {
        $drain = $this->app->drain();
        try {
            return max(10.0, $drain + 1.0, $this->app->servers->grace($this->app->with())) + 5.0;
        } catch (\LogicException) {
            // A setting that names a server there is not is reported where the server starts.
            return max(10.0, $drain + 1.0) + 5.0;
        }
    }

    /**
     * Serves in this process until it is told to stop.
     */
    public function serve(string $address, int $workers, bool $single = false): void
    {
        $runtime = $this->keepStats($this->app->runtime($address, $workers, servers: !$single), [
            'address' => $address,
            'mode' => $single ? 'single' : 'foreground',
            'left' => $this->app->left($single),
        ]);
        if (in_array('--watch-report', $_SERVER['argv'] ?? [], true)) {
            $report = @fopen('php://fd/' . self::WATCH_REPORT, 'wb');
            if ($report === false) {
                throw new \RuntimeException(
                    'The watched server has no pipe to report its stop allowance. Start it with `dev`.',
                );
            }
            try {
                $allowance = $this->grace() . "\n";
                if (@fwrite($report, $allowance) !== strlen($allowance)) {
                    throw new \RuntimeException(
                        'The watched server could not report its stop allowance. Start it again with `dev`.',
                    );
                }
            } finally {
                fclose($report);
            }
        }
        $runtime->run(singleProcess: $single);
    }

    /**
     * Why a server in the foreground must serve without a keeper, and so
     * cannot be reloaded; null when it can have one.
     */
    public function unkeepable(Runtime $runtime): ?string
    {
        foreach ($runtime->groups() as $name => $group) {
            // Handed over by nobody; see App::group(). What is kept across reloads has a process of its own.
            if ($name !== 'http' && $group->reloads && $group->listeners() !== []) {
                return "\"{$name}\" listens on an address of its own";
            }
        }
        $files = $this->files();
        if ($files->stats === null) {
            return 'the application has no folder of its own';
        }
        $directory = dirname($files->pid);
        if (!is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        return is_writable($directory) ? null : "{$directory} cannot be written";
    }

    /**
     * Serves in the foreground under a keeper, which this process becomes,
     * so that a reload can give the server new code while whatever started
     * this process sees it go on. Returns when it is told to stop.
     *
     * @param list<string> $invocation See start().
     * @param array{address?: string, workers?: int} $given See start().
     * @return int The exit status: 0 after a stop that was asked for, 1 when the server could not be kept up.
     */
    public function keep(string $address, array $given, array $invocation, float $timeout = 20.0): int
    {
        $files = $this->files();
        $lock = $this->lock($files->pidFile());
        try {
            // Again, now that no other start can come in between.
            if (($running = $files->occupant()) !== null) {
                throw new \RuntimeException($this->taken($running));
            }
            return new Keeper($files->pidFile(), null, $timeout, $this->grace())->run(
                $address,
                self::generationCommand($invocation, $given, foreground: true),
                (string) getcwd(),
                static function () use (&$lock): void {
                    fclose($lock);
                    $lock = null;
                },
                $this->heldBy($invocation, $given, foreground: true),
            );
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * What a second start is told about the server that is running.
     */
    public function taken(int $pid): string
    {
        $where = $this->files()->foreground($pid) ? 'foreground' : 'background';
        return "A server is already running in the {$where}, pid {$pid}. Use `reload` to give it new code, or `stop` to end it. To run another beside it, give that one a \"server.pid\" and an address of its own.";
    }

    /**
     * What a keeper starts beside the server that a reload replaces.
     *
     * @param list<string> $invocation
     * @param array{address?: string, workers?: int} $given
     * @return array{command: list<string>, names: list<string>}|null
     */
    private function heldBy(array $invocation, array $given, bool $foreground = false): ?array
    {
        $held = $this->app->held();
        return (
            $held === []
                ? null
                : [
                    'command' => self::generationCommand($invocation, $given, held: true, foreground: $foreground),
                    'names' => $held,
                ]
        );
    }

    /**
     * Starts the server in the background and returns, in the process that
     * called it, once it accepts connections. The process that goes into
     * the background becomes the server's keeper and never returns from
     * here: it holds the listening socket and runs the server proper as a
     * child, which a reload replaces. See Engine\Process\Keeper.
     *
     * @param list<string> $invocation How this application's command line is run, less the command; see invocation().
     * @param array{address?: string, workers?: int} $given The options typed on the command line, which a reload or restart keeps; see given().
     * @param float $timeout Seconds to wait for it to be ready.
     * @return int The server's process id, which stays the same across reloads.
     */
    public function start(string $address, array $given, array $invocation, float $timeout = 20.0): int
    {
        $grace = $this->grace();
        $files = $this->files();
        $pidFile = $files->pidFile();
        $log = $files->log;
        $lock = $this->lock($pidFile);
        $logged = (int) @filesize($log);
        $directory = (string) getcwd();
        $daemon = Daemon::start($log);
        if (!$daemon->background) {
            [$started, $message] = $daemon->await($timeout + 5.0);
            fclose($lock);
            if (!$started) {
                throw new \RuntimeException(
                    "The server did not start in the background: {$message}"
                    . self::firstLines($log, $logged)
                    . "\nIts output is in {$log}.",
                );
            }
            return (int) $message;
        }
        // From here on this process is the keeper. The lock is the launcher's to hold.
        fclose($lock);
        $status = 1;
        try {
            // The daemon's second fork is detached but no longer leads its
            // group. Give only this background keeper its own session/group.
            if (posix_setsid() === -1) {
                throw new \RuntimeException(
                    'Could not give the background keeper its own process group. Start the server again.',
                );
            }
            $keeper = new Keeper($pidFile, $log, $timeout, $grace);
            $status = $keeper->run(
                $address,
                self::generationCommand($invocation, $given),
                $directory,
                static fn() => $daemon->ready((string) getmypid()),
                $this->heldBy($invocation, $given),
            );
        } catch (\Throwable $error) {
            // Before it was ready this reaches the launcher; afterwards the log is all there is.
            $daemon->fail($error->getMessage());
            echo date('c') . ' The server failed: ' . FailureReporter::describe($error) . "\n";
        }
        exit($status);
    }

    /**
     * Serves as the child of a keeper, on the socket it passed on. This is
     * what `start --generation` runs; a keeper starts it and nothing else
     * does. With `--held` it is the keeper's other process, which runs the
     * servers kept across reloads and no HTTP, and with `--foreground` its
     * keeper is in the foreground.
     */
    public function generation(?string $address, int $workers, bool $held = false, bool $foreground = false): never
    {
        $status = 0;
        $generation = null;
        try {
            $generation = Generation::inherit();
            if ($foreground) {
                $generation->tellFailures();
            }
            // Without an address of its own on the command line, it serves where the keeper's socket listens.
            $address ??= 'tcp://' . stream_socket_get_name($generation->socket, false);
            $mode = $foreground ? 'foreground' : 'background';
            $about = $held
                ? ['mode' => $mode, 'held' => true, 'keeper' => posix_getppid()]
                : [
                    'address' => $address,
                    'mode' => $mode,
                    'keeper' => posix_getppid(),
                    'left' => $this->app->left(),
                ];
            $runtime = $this->keepStats(
                $this->app->runtime($address, $workers, $generation->socket, held: $held),
                $about,
            );
            $generation->attach($runtime, yield: $foreground);
            $runtime->run();
        } catch (\Throwable $error) {
            $told = $generation?->fail($error->getMessage()) ?? false;
            if ($foreground && $told) {
                // The keeper says it, in the same place.
                exit(1);
            }
            echo date('c') . ' The server failed: ' . FailureReporter::describe($error) . "\n";
            $status = 1;
        }
        exit($status);
    }

    /**
     * Gives the running server the code and configuration as they are
     * now, without a connection being refused. Its keeper starts a new
     * server process on the socket it holds, so both accept from one
     * queue; when the new one accepts connections the old one is told to
     * stop, and finishes the requests it has. If the new one cannot
     * start, the old one is left serving.
     *
     * @param list<string> $invocation How this application's command line is run, less the command; see invocation().
     * @return array{int, int, int} The server's process id, and those of the new and the previous server process under it.
     */
    public function reload(string $address, array $given, array $invocation, float $timeout = 20.0): array
    {
        $files = $this->files();
        $server = $files->running();
        if ($server === null) {
            foreach ($files->stats() as $other) {
                if (isset($other['about']['address'])) {
                    throw new \RuntimeException(
                        "The server in the foreground, pid {$other['pid']}, cannot be reloaded, for the reason `start` gave, or as `dev` or `--single` started it. Restart it where it was started.",
                    );
                }
            }
            throw new \RuntimeException(
                'No server is running to reload. Start one with `start`, or `start --daemon` in the background.',
            );
        }
        ServerFiles::requireSignals();
        $pidFile = $files->pidFile();
        $lock = $this->lock($pidFile);
        $log = $files->log;
        $logged = (int) @filesize($log);
        $foreground = $files->foreground($server);
        try {
            $answer = new KeeperClient($pidFile)->request(
                $server,
                $address,
                self::generationCommand($invocation, $given, foreground: $foreground),
                (string) getcwd(),
                $timeout + 5.0,
                $this->grace(),
                $this->app->held(),
            );
        } finally {
            fclose($lock);
        }
        if ($answer['ok'] !== true) {
            $why = (string) ($answer['message'] ?? 'It did not say why.');
            $context = PidFile::running($server) ? 'The server was not reloaded, and goes on serving as it was: ' : '';
            throw new \RuntimeException(
                $context
                . $why
                . (
                    $foreground
                        ? "\nIts output is where the server's own goes."
                        : self::firstLines($log, $logged) . "\nIts output is in {$log}."
                ),
            );
        }
        return [$server, (int) $answer['pid'], (int) $answer['previous']];
    }

    /**
     * Serves in a child process and starts it again whenever a watched
     * file changes, until this process is told to stop. For development.
     *
     * @param list<string> $command The command that serves in the foreground, starting with the script.
     * @param list<string> $paths Directories and files to watch, inside the application.
     * @param \Closure(string): void $say Tells the developer what happened: a restart, or the server stopping by itself.
     */
    public function watch(array $command, array $paths, \Closure $say): int
    {
        $grace = $this->grace();
        $development = $this->app->development;
        $watcher = new FileWatcher(array_map($this->path(...), $paths));
        // What plugins asked to have watched as well, each path with its own extensions.
        $others = [];
        foreach ($development->watched() as $path => $extensions) {
            $others[] = new FileWatcher([$this->path($path)], $extensions);
        }
        $changes = static function () use ($watcher, $others): array {
            $own = $watcher->changes();
            $extra = [];
            foreach ($others as $other) {
                $extra = [...$extra, ...$other->changes()];
            }
            return [$own, $extra];
        };

        $stopping = false;
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            $stop = static function () use (&$stopping): void {
                $stopping = true;
            };
            pcntl_signal(SIGINT, $stop);
            pcntl_signal(SIGTERM, $stop);
        }
        $programs = self::programs($development, $say, $stopping);
        $address = null;
        foreach (preg_grep('/^--address=/', $command) ?: [] as $word) {
            $address = substr($word, strlen('--address='));
        }
        $process = null;
        $report = null;
        // Whether the listeners have yet to be told that the server now running accepts connections.
        $awaited = false;
        $first = true;
        if (!$stopping && self::prepared($development, null, $say) !== null) {
            [$process, $report] = self::spawn($command);
            $awaited = true;
            $first = false;
        } elseif (!$stopping) {
            $say('The server was not started. Save a file to try again.');
        }
        while (!$stopping) {
            usleep(300_000);
            $grace = self::reportedGrace($report, $grace);
            if ($process !== null) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    proc_close($process);
                    $process = null;
                    $awaited = false;
                    if (!$stopping) {
                        $say("The server stopped (status {$status['exitcode']}). Save a file to start it again.");
                    }
                }
            }
            if ($awaited && $report === null && ($address === null || self::accepts($address))) {
                $awaited = false;
                foreach ($development->listeners() as $listener) {
                    $listener();
                }
            }
            [$own, $extra] = $changes();
            if ($own === [] && $extra === [] || $stopping) {
                continue;
            }
            // Saving, or switching branch, touches several files; wait until it is over.
            do {
                usleep(150_000);
                [$more, $moreExtra] = $changes();
                $own = [...$own, ...$more];
                $extra = [...$extra, ...$moreExtra];
            } while ($more !== [] || $moreExtra !== []);
            $changed = array_values(array_unique([...$own, ...$extra]));
            // A step that fails leaves the server that last worked running.
            $anew = self::prepared($development, $changed, $say);
            if ($anew === null) {
                continue;
            }
            // The application's own files always start it anew; what a plugin watches does when its step says so.
            if ($process !== null && $own === [] && !$anew && $development->steps() !== []) {
                continue;
            }
            $rest = count($changed) - 1;
            $say(
                ($first ? 'Started: ' : 'Restarted: ')
                . $this->shortened($changed[0])
                . ($rest > 0 ? " and {$rest} more" : '')
                . ' changed.',
            );
            $grace = self::reportedGrace($report, $grace);
            self::terminate($process, $grace);
            if (is_resource($report)) {
                fclose($report);
            }
            // It said where it serves the first time; once is enough.
            [$process, $report] = self::spawn($first ? $command : [...$command, '--quiet']);
            $awaited = true;
            $first = false;
        }
        $grace = self::reportedGrace($report, $grace);
        self::terminate($process, $grace);
        if (is_resource($report)) {
            fclose($report);
        }
        foreach ($programs as $program) {
            self::end($program);
        }
        return 0;
    }

    /**
     * Runs the steps plugins asked for before a server starts; see
     * Contracts\Development::prepare().
     *
     * @param list<string>|null $changed The files that changed, or null before the first server.
     * @return bool|null Whether a step asks for the server to start anew; null when one failed, having said why.
     */
    private static function prepared(Development $development, ?array $changed, \Closure $say): ?bool
    {
        $anew = false;
        foreach ($development->steps() as $id => $step) {
            try {
                $anew = $step($changed) || $anew;
            } catch (\Throwable $error) {
                $say("{$id} failed, so the server was left as it was: {$error->getMessage()}");
                return null;
            }
        }
        return $anew;
    }

    /**
     * Starts the programs plugins asked `dev` to run beside the server,
     * and waits for each to be ready.
     *
     * @return list<resource>
     */
    private static function programs(Development $development, \Closure $say, bool &$stopping): array
    {
        $programs = [];
        foreach ($development->processes() as $id => [$line, $ready]) {
            $program = proc_open(['/bin/sh', '-c', $line], [], $pipes);
            if ($program === false) {
                throw new \RuntimeException("Could not start the development process \"{$id}\": {$line}");
            }
            $programs[] = $program;
            $deadline = microtime(true) + 60.0;
            while ($ready !== null && !$stopping && !$ready()) {
                if (!proc_get_status($program)['running']) {
                    $say("The development process \"{$id}\" stopped before it was ready: {$line}");
                    break;
                }
                if (microtime(true) > $deadline) {
                    $say("The development process \"{$id}\" was not ready after 60 seconds; going on without waiting.");
                    break;
                }
                usleep(100_000);
            }
        }
        return $programs;
    }

    /**
     * Ends a program started through the shell, with everything it started.
     *
     * @param resource $program
     */
    private static function end(mixed $program): void
    {
        $status = proc_get_status($program);
        if ($status['running'] && function_exists('posix_kill')) {
            // The shell does not pass a signal on: its descendants are signalled, deepest first.
            foreach (ProcessGroup::descendants($status['pid']) as $pid) {
                @posix_kill($pid, 15);
            }
        }
        self::terminate($program, 5.0);
    }

    /**
     * Whether something accepts connections at a server address.
     */
    private static function accepts(string $address): bool
    {
        $socket = @stream_socket_client($address, $code, $message, 0.2);
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }

    /**
     * Where the server is reached, as an address to open, and with how
     * many workers when there are several: "http://127.0.0.1:8080 with 4
     * workers". The setting is the socket's address, "tcp://...", since
     * that is what is listened on; what is spoken over it is HTTP.
     */
    public static function describe(string $address, int $workers = 1): string
    {
        $url = (string) preg_replace('~^tcp://~', 'http://', $address);
        // Listening on every interface is not an address to open; this machine's own is.
        $url = str_replace(['://0.0.0.0:', '://[::]:'], '://localhost:', $url);
        return $workers > 1 ? "{$url} with {$workers} workers" : $url;
    }

    /**
     * How this process was started, up to the command's name: the script,
     * and for `bin/crab app.php` the application file, with their full
     * paths, since the server that runs them again may be elsewhere.
     *
     * @return list<string>
     */
    public static function invocation(string $command): array
    {
        $arguments = array_values((array) ($_SERVER['argv'] ?? []));
        $position = array_search($command, $arguments, true);
        $before = array_slice($arguments, 0, $position === false ? 1 : (int) $position);
        $invocation = [];
        foreach ($before as $argument) {
            $path = realpath((string) $argument);
            $invocation[] = $path !== false && is_file($path) ? $path : (string) $argument;
        }
        return $invocation;
    }

    /**
     * The command a keeper starts a server process with, after the PHP
     * binary. It carries only the options that were typed: what was left to
     * the configuration is read from it again by each new server process.
     *
     * @param list<string> $invocation
     * @param array{address?: string, workers?: int} $given
     * @param bool $held True for the process that runs the servers kept across reloads.
     * @param bool $foreground Whether the keeper is in the foreground, which `stop` and `reload` read from here too.
     * @return list<string>
     */
    private static function generationCommand(
        array $invocation,
        array $given,
        bool $held = false,
        bool $foreground = false,
    ): array {
        $command = [...$invocation, 'start', '--generation'];
        if ($foreground) {
            $command[] = '--foreground';
        }
        if ($held) {
            $command[] = '--held';
        }
        foreach ($given as $option => $value) {
            $command[] = "--{$option}={$value}";
        }
        return $command;
    }

    /**
     * A path as it is when absolute, otherwise inside the application's
     * base path, or the working directory when it has none.
     */
    private function path(string $path): string
    {
        try {
            return $this->app->path($path);
        } catch (\LogicException) {
            return getcwd() . '/' . $path;
        }
    }

    /**
     * A path as a developer would name it: from the application's folder.
     */
    private function shortened(string $path): string
    {
        $base = ($this->app->basePath ?? getcwd()) . '/';
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /**
     * Held while a server is being started, so that two starts or reloads
     * at once cannot both go ahead.
     *
     * @return resource
     */
    private function lock(PidFile $pidFile): mixed
    {
        $directory = dirname($pidFile->path);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException("The directory for the process id file, {$directory}, cannot be created.");
        }
        // Closed in what this process starts, which would hold it for as long as it runs.
        $lock = @fopen($pidFile->path . '.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another start or reload of this server is under way.');
        }
        return $lock;
    }

    /**
     * @param list<string> $command
     * @return array{resource, resource} The child process and its stop-allowance pipe.
     */
    private static function spawn(array $command): array
    {
        // The child inherits the terminal. Handing it STDERR instead would make PHP set the
        // descriptor to that stream's own position, rewinding a log that `2>&1` shares with stdout.
        $process = proc_open(
            [...Interpreter::prefix(), ...$command, '--watch-report'],
            [self::WATCH_REPORT => ['pipe', 'w']],
            $pipes,
            // The server it starts knows a developer's launcher is behind it; see Contracts\Invocation.
            env_vars: [...getenv(), Cua::DEVELOPMENT => '1'],
        );
        if ($process === false) {
            throw new \RuntimeException('Could not start the server process.');
        }
        stream_set_blocking($pipes[self::WATCH_REPORT], false);
        return [$process, $pipes[self::WATCH_REPORT]];
    }

    /**
     * Takes the allowance computed by the child's current application,
     * instead of keeping the launcher's older drain setting after a save.
     *
     * @param resource|null $report
     */
    private static function reportedGrace(mixed &$report, float $fallback): float
    {
        if (!is_resource($report)) {
            return $fallback;
        }
        $seconds = trim((string) @fread($report, 64));
        if ($seconds === '' && !feof($report)) {
            return $fallback;
        }
        fclose($report);
        $report = null;
        return is_numeric($seconds) && is_finite((float) $seconds) && (float) $seconds > 0
            ? (float) $seconds
            : $fallback;
    }

    /**
     * Asks a child server to stop, and ends it outright when it takes
     * longer than a graceful stop may.
     *
     * @param resource|null $process
     */
    private static function terminate(mixed $process, float $grace): void
    {
        if ($process === null) {
            return;
        }
        proc_terminate($process, 15);
        $deadline = microtime(true) + $grace;
        while (proc_get_status($process)['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                break;
            }
            usleep(20_000);
        }
        proc_close($process);
    }

    /**
     * What the engine reported first while a server failed to start, which
     * is usually why: a worker that could not be made, for example.
     */
    private static function firstLines(string $log, int $from): string
    {
        clearstatcache();
        $written = (string) @file_get_contents($log, false, null, $from, 8192);
        foreach (explode("\n", $written) as $line) {
            if (str_starts_with($line, '[Crab] ')) {
                return "\n  " . (strlen($line) > 400 ? substr($line, 0, 400) . '...' : $line);
            }
        }
        return '';
    }
}
