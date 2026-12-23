<?php

declare(strict_types=1);

namespace Crab\Engine;

use Crab\Engine\Network\Listener;
use Crab\Engine\Process\StatsFile;
use Crab\Engine\Process\Supervisor;
use Crab\Engine\Process\Worker;

final class Runtime
{
    /**
     * @var array<string, Crab>
     */
    private array $groups = [];
    private \Closure $loopFactory;
    private Worker|Supervisor|null $runner = null;
    private bool $running = false;
    private ?\Closure $onReady = null;
    /**
     * @var array<int, \Closure>
     */
    private array $onSignal = [];
    private ?\Closure $onTurn = null;
    private ?string $statsDirectory = null;
    /**
     * @var array<string, mixed>
     */
    private array $about = [];

    /**
     * The factory makes each process's EventLoop; without one it is
     * EventLoop::defaultLoop(): Io\Poll on PHP 8.6 and later, stream_select()
     * before. `fn () => RevoltEventLoop::create('uv')` chooses a native
     * backend.
     */
    public function __construct(
        ?callable $loopFactory = null,
        public readonly float $shutdownTimeout = 5.0,
    ) {
        if (!is_finite($shutdownTimeout) || $shutdownTimeout <= 0) {
            throw new \InvalidArgumentException('Shutdown timeout must be finite and positive.');
        }
        $this->loopFactory = $loopFactory === null ? EventLoop::defaultLoop(...) : $loopFactory(...);
    }

    /**
     * A group may have a shorter drain deadline than the runtime's other
     * workers; its supervisor still allows time for cleanup and exit. A
     * group that does not reload keeps its workers when SIGUSR1 replaces
     * the others.
     */
    public function group(
        string $name = 'default',
        int $workers = 1,
        int $maxConnections = 512,
        int $maxTasks = 1024,
        ?float $shutdownTimeout = null,
        bool $reloads = true,
    ): Crab {
        if ($this->running || isset($this->groups[$name])) {
            throw new \LogicException('Groups must be unique and configured before startup.');
        }
        return $this->groups[$name] = new Crab($name, $workers, $maxConnections, $maxTasks, $shutdownTimeout, $reloads);
    }

    /**
     * Calls back once, in the process that called run(), when every
     * worker has started and is accepting connections. A process that
     * starts the server on someone's behalf waits for this to say that it
     * is up.
     */
    public function onReady(callable $callback): self
    {
        if ($this->running) {
            throw new \LogicException('Say what to do when ready before startup.');
        }
        $this->onReady = $callback(...);
        return $this;
    }

    /**
     * Calls back, in the process that called run(), when that process
     * receives the signal. Workers ignore it. The callback runs in the
     * parent's own loop, not inside the signal, so it may do real work.
     */
    public function onSignal(int $signal, callable $callback): self
    {
        if ($this->running) {
            throw new \LogicException('Say what a signal does before startup.');
        }
        // The supervisor stops on SIGINT and SIGTERM and reloads on SIGUSR1; a callback would replace that.
        if (defined('SIGTERM') && in_array($signal, [SIGINT, SIGTERM, SIGUSR1], true)) {
            throw new \LogicException('SIGINT, SIGTERM and SIGUSR1 are reserved for runtime lifecycle control.');
        }
        $this->onSignal[$signal] = $callback(...);
        return $this;
    }

    /**
     * Calls back about twenty times a second in the process that called
     * run(), from its start until its last worker has gone. It is for what
     * no signal announces, and must be quick.
     */
    public function onTurn(callable $callback): self
    {
        if ($this->running) {
            throw new \LogicException('Say what to do at every turn before startup.');
        }
        $this->onTurn = $callback(...);
        return $this;
    }

    /**
     * Keeps a file in the directory saying how the server is doing: its
     * workers, their state and what they have counted, rewritten about
     * once a second and removed when it stops; see StatsFile. $about is
     * written as it is, for whoever reads the file.
     *
     * @param array<string, mixed> $about
     */
    public function stats(string $directory, array $about = []): self
    {
        if ($this->running) {
            throw new \LogicException('Say where to keep the stats before startup.');
        }
        $this->statsDirectory = $directory;
        $this->about = $about;
        return $this;
    }

    /**
     * The groups configured, by name.
     *
     * @return array<string, Crab>
     */
    public function groups(): array
    {
        return $this->groups;
    }

    public function run(bool $singleProcess = false): void
    {
        if ($this->running || $this->groups === []) {
            throw new \LogicException('Configure a group before running; a runtime cannot run recursively.');
        }
        if ($singleProcess && (count($this->groups) !== 1 || reset($this->groups)->workers !== 1)) {
            throw new \InvalidArgumentException('Single-process mode requires one group with one worker.');
        }
        if (!$singleProcess && (!extension_loaded('pcntl') || !extension_loaded('posix'))) {
            throw new \RuntimeException('Supervised mode requires pcntl and posix; use singleProcess: true otherwise.');
        }
        $bindings = [];
        $this->running = true;
        $statsFile = $this->statsDirectory === null ? null : new StatsFile($this->statsDirectory, $this->about);
        try {
            foreach ($this->groups as $name => $group) {
                $group->freeze();
                $bindings[$name] = ['tcp' => []];
                foreach ($group->listeners() as $definition) {
                    $socket = $definition['socket'] ?? Listener::bind($definition['address'], $definition['options']);
                    stream_set_blocking($socket, false);
                    $bindings[$name]['tcp'][] = $socket;
                }
            }
            if ($singleProcess) {
                $group = reset($this->groups);
                $driver = EventLoop::install(($this->loopFactory)());
                $this->runner = new Worker(
                    $driver,
                    $group,
                    0,
                    $bindings[$group->name],
                    $group->shutdownTimeout ?? $this->shutdownTimeout,
                    report: $statsFile === null
                        ? null
                        : static function (array $stats) use ($statsFile, $group): void {
                            $statsFile->write($stats['draining'] ? 'stopping' : 'running', [
                                StatsFile::worker(
                                    $group->name,
                                    0,
                                    $stats['pid'],
                                    $stats['draining'] ? 'retiring' : 'ready',
                                    $stats,
                                    reported: microtime(true),
                                ),
                            ]);
                        },
                );
                if ($this->onReady !== null) {
                    // The first turn of the loop comes after the worker has started.
                    $onReady = $this->onReady;
                    $driver->defer(static function () use ($onReady): void {
                        $onReady();
                    });
                }
                if ($this->onTurn !== null) {
                    $onTurn = $this->onTurn;
                    $driver->unreference($driver->repeat(0.05, static function () use ($onTurn): void {
                        $onTurn();
                    }));
                }
                if (extension_loaded('pcntl')) {
                    foreach ($this->onSignal as $signal => $callback) {
                        $driver->onSignal($signal, static function () use ($callback): void {
                            $callback();
                        });
                    }
                }
            } else {
                $this->runner = new Supervisor(
                    $this->groups,
                    $bindings,
                    $this->loopFactory,
                    $this->shutdownTimeout,
                    onReady: $this->onReady,
                    onSignal: $this->onSignal,
                    statsFile: $statsFile,
                    onTurn: $this->onTurn,
                );
            }
            $this->runner->run();
        } finally {
            foreach ($bindings as $groupBindings) {
                foreach ($groupBindings as $streams) {
                    foreach ($streams as $stream) {
                        if (!is_resource($stream)) {
                            continue;
                        }

                        fclose($stream);
                    }
                }
            }
            $statsFile?->remove();
            $this->runner = null;
            $this->running = false;
        }
    }

    public function stop(): void
    {
        $this->runner?->stop();
    }

    /**
     * Ends workers without waiting for their drain and collects them in
     * their supervisor. In one process, normal finalization closes its sockets.
     */
    public function force(): void
    {
        if ($this->runner instanceof Supervisor) {
            $this->runner->force();
        } elseif ($this->runner instanceof Worker) {
            $this->runner->stop();
            $this->runner->loop->stop();
        }
    }
}
