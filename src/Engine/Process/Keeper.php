<?php

declare(strict_types=1);

namespace Crab\Engine\Process;

use Crab\Engine\FailureReporter;
use Crab\Engine\Network\Listener;

/**
 * Holds a listening socket for as long as a service runs and keeps one
 * server process, a generation, serving on it. New code needs a new PHP
 * process, so the keeper replaces the generation: it starts a new one on
 * the same socket, and only when that one accepts connections tells the
 * old one to stop. Both accept from the one queue meanwhile, so no
 * connection is refused; and if the new one cannot start, the old one is
 * left as it was.
 *
 * The keeper itself serves nothing and loads nothing new, which is why it
 * can outlive every deploy: its process id is the service's. A generation
 * that ends by itself is started again, a few times.
 *
 * It runs in the background, printing to a log, or in the foreground under
 * whatever started it, where it and its generations print to its own
 * standard output and error.
 *
 * A replacement is asked for by another process: it writes a request
 * beside the process id file and sends the keeper SIGUSR2; request() does
 * both and waits for the answer.
 *
 * Beside it the keeper may hold a second server process, for what must
 * not be cut short by a deploy, such as a long-running agent. A reload
 * leaves that one as it is; it is started again only when it ends by
 * itself, and stopped with the service.
 */
final class Keeper
{
    /**
     * The descriptor a generation finds the listening socket at.
     */
    public const SOCKET = 3;
    /**
     * The descriptor a generation reports to the keeper on.
     */
    public const REPORT = 4;
    /**
     * Seconds the server processes of a keeper that was killed are waited
     * for before their address is given up as taken; see Generation::attach().
     */
    private const LEFT = 3.0;

    /**
     * @var resource|null
     */
    private mixed $socket = null;
    private string $address = '';
    /**
     * The command and working directory of the generation that serves.
     *
     * @var list<string>
     */
    private array $command = [];
    private string $directory = '';
    /**
     * @var array{process: resource, report: resource|null, pid: int, stopTimeout: float}|null
     */
    private ?array $current = null;
    /**
     * A generation being started remains owned if a stop interrupts startup.
     *
     * @var array{process: resource, report: resource|null, pid: int, stopTimeout: float}|null
     */
    private ?array $starting = null;
    /**
     * The command of the held generation, and the names of what it holds,
     * which a reload must ask for as they are; none when nothing is held.
     *
     * @var list<string>
     */
    private array $heldCommand = [];
    /**
     * @var list<string>
     */
    private array $heldNames = [];
    /**
     * @var array{process: resource, report: resource|null, pid: int, stopTimeout: float}|null
     */
    private ?array $held = null;
    /**
     * When the held generation ended by itself, lately.
     *
     * @var list<float>
     */
    private array $heldFailures = [];
    /**
     * Generations told to stop, with the time by which each must have.
     *
     * @var array<int, array{process: resource, pid: int, deadline: float, forced: bool}>
     */
    private array $retiring = [];
    /**
     * When the serving generation ended by itself, lately.
     *
     * @var list<float>
     */
    private array $failures = [];
    private bool $stopping = false;
    private bool $replacing = false;
    private bool $forcing = false;
    private ?string $identity = null;
    /**
     * When the keeper started, which is when the service did: reloads replace the processes under it.
     */
    private float $started = 0.0;

    /**
     * @param string|null $log The file generations print to; null for this process's own output.
     * @param float $startTimeout Seconds a generation has to accept connections.
     * @param float $stopTimeout Seconds a generation has to finish its requests before it is ended outright.
     */
    public function __construct(
        private readonly PidFile $pidFile,
        private readonly ?string $log,
        private readonly float $startTimeout = 20.0,
        private readonly float $stopTimeout = 15.0,
    ) {}

    /**
     * Binds the address, starts the first generation and keeps the service
     * until told to stop with SIGTERM or SIGINT. Fails when the address
     * cannot be bound or the first generation cannot start.
     *
     * @param list<string> $command What starts a generation, after the PHP binary: the script and its arguments.
     * @param string $directory The directory to start it in.
     * @param \Closure(): void $ready Called once the first generation, and the held one if any, have started.
     * @param array{command: list<string>, names: list<string>}|null $held What starts the held generation, and the names of what it holds; null for none.
     * @return int The exit status: 0 after a stop that was asked for.
     */
    public function run(string $address, array $command, string $directory, \Closure $ready, ?array $held = null): int
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            throw new \RuntimeException('Keeping a server needs PHP\'s pcntl and posix extensions.');
        }
        $this->socket = $this->bind($address);
        $this->address = $address;
        $this->command = $command;
        $this->directory = $directory;
        $this->identity = PidFile::identity(getmypid());
        $this->started = microtime(true);
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void {
            $this->stopping = true;
        });
        pcntl_signal(SIGINT, function (): void {
            $this->stopping = true;
        });
        pcntl_signal(SIGQUIT, function (): void {
            $this->forcing = $this->stopping = true;
        });
        pcntl_signal(SIGUSR2, function (): void {
            $this->replacing = true;
        });
        // The reload signal of a server process: passed on to the one that serves.
        pcntl_signal(SIGUSR1, function (): void {
            if ($this->current !== null) {
                posix_kill($this->current['pid'], SIGUSR1);
            }
        });
        $status = 0;
        try {
            $this->pidFile->write();
            $this->starting = $this->spawn($this->command, $this->directory, $this->socket, $this->stopTimeout);
            $this->publish();
            [$started, $message] = $this->await($this->starting);
            if (!$started) {
                if ($this->stopping) {
                    return 0;
                }
                $this->end($this->starting);
                throw new \RuntimeException($message);
            }
            $this->current = $this->starting;
            $this->starting = null;
            $this->publish();
            $this->log("Serving on {$address}, generation pid {$this->current['pid']}.");
            if ($held !== null) {
                $this->heldCommand = $held['command'];
                $this->heldNames = $held['names'];
                $this->starting = $this->spawn($this->heldCommand, $this->directory, $this->socket, $this->stopTimeout);
                $this->publish();
                [$started, $message] = $this->await($this->starting);
                if (!$started) {
                    if ($this->stopping) {
                        return 0;
                    }
                    $this->end($this->starting);
                    throw new \RuntimeException(
                        'What is kept across reloads, ' . $this->names() . ", did not start: {$message}",
                    );
                }
                $this->held = $this->starting;
                $this->starting = null;
                $this->publish();
                $this->log('Keeping ' . $this->names() . " across reloads, generation pid {$this->held['pid']}.");
            }
            $ready();
            while (!$this->stopping) {
                try {
                    $this->tend();
                } catch (\Throwable $error) {
                    // The keeper has to outlive its own mistakes; the service depends on it.
                    $this->log('The keeper caught: ' . FailureReporter::describe($error));
                }
                if (
                    ($this->current === null || $this->heldCommand !== [] && $this->held === null)
                    && !$this->stopping
                ) {
                    $status = 1;
                    break;
                }
                usleep(100_000);
            }
        } finally {
            $this->shutDown();
            // Only the record that is still this keeper's: a replacement may have written its own.
            if (new KeeperClient($this->pidFile)->allowance(getmypid()) !== null) {
                @unlink($this->pidFile->path . '.state');
            }
            $this->pidFile->remove();
            $this->log('Stopped.');
        }
        return $status;
    }

    /**
     * Binds the address, waiting a moment for the server processes of a
     * keeper that was killed to let go of it: a process manager starts
     * another within milliseconds.
     *
     * @return resource
     */
    private function bind(string $address): mixed
    {
        $until = microtime(true) + self::LEFT;
        while (true) {
            // Asked first: those that end in between leave the next try to succeed.
            $occupied = $this->pidFile->occupied();
            try {
                return Listener::bind($address);
            } catch (\RuntimeException $error) {
                if (!$occupied || microtime(true) > $until) {
                    throw $error;
                }
            }
            usleep(50_000);
        }
    }

    /**
     * Publishes allowances separately from the numeric pid file. Deadlines
     * stay absolute, so a command can calculate remaining time without polling writes.
     */
    private function publish(): void
    {
        $generations = [];
        foreach ($this->retiring as $generation) {
            $generations[$generation['pid']] = [
                'pid' => $generation['pid'],
                'stopTimeout' => null,
                'deadline' => is_finite($generation['deadline']) ? $generation['deadline'] : 0.0,
            ];
        }
        foreach ([$this->current, $this->held, $this->starting] as $generation) {
            if ($generation === null) {
                continue;
            }

            $generations[$generation['pid']] = [
                'pid' => $generation['pid'],
                'stopTimeout' => $generation['stopTimeout'],
                'deadline' => null,
            ];
        }
        self::write($this->pidFile->path . '.state', [
            'pid' => getmypid(),
            'identity' => $this->identity,
            'started' => $this->started,
            // What a later reload or restart reads to start the server as it was started.
            'command' => $this->command,
            'generations' => array_values($generations),
        ]);
    }

    /**
     * Moves an owned generation into the common deadline pass immediately.
     *
     * @param array{process: resource, pid: int} $generation
     */
    private function retire(array $generation, float $seconds): void
    {
        $this->retiring[$generation['pid']] = [
            'process' => $generation['process'],
            'pid' => $generation['pid'],
            'deadline' => microtime(true) + ($this->forcing ? 1.0 : $seconds),
            'forced' => $this->forcing,
        ];
        proc_terminate($generation['process'], $this->forcing ? SIGQUIT : SIGTERM);
        $this->publish();
    }

    /**
     * The same collection pass runs during startup, failed-start cleanup,
     * restart backoff and final shutdown; none can hide a retiree's deadline.
     */
    private function collectRetiring(): void
    {
        $changed = false;
        foreach ($this->retiring as $pid => $generation) {
            if (!proc_get_status($generation['process'])['running']) {
                proc_close($generation['process']);
                unset($this->retiring[$pid]);
                $changed = true;
                continue;
            }
            if ($this->forcing && !$generation['forced']) {
                proc_terminate($generation['process'], SIGQUIT);
                posix_kill($pid, SIGCONT);
                $this->retiring[$pid]['forced'] = true;
                $this->retiring[$pid]['deadline'] = microtime(true) + 1.0;
                $changed = true;
            } elseif (microtime(true) >= $generation['deadline']) {
                if (!$this->forcing) {
                    $this->log("Generation pid {$pid} did not stop in time; ending it.");
                }
                proc_terminate($generation['process'], SIGKILL);
                $this->retiring[$pid]['deadline'] = INF;
                $changed = true;
            }
        }
        if ($changed) {
            $this->publish();
        }
    }

    /**
     * One turn of the keeper's loop: act on a request, collect what has
     * ended, and start the generation again if it ended by itself.
     */
    private function tend(): void
    {
        if ($this->replacing) {
            $this->replacing = false;
            $this->replace();
        }
        $this->collectRetiring();
        if ($this->stopping) {
            return;
        }
        if ($this->current !== null && !proc_get_status($this->current['process'])['running']) {
            $ended = $this->current;
            $this->current = null;
            $this->current = $this->revive($ended, $this->failures, $this->command);
            if ($this->current !== null) {
                $this->log("Serving again, generation pid {$this->current['pid']}.");
            }
        }
        if ($this->stopping || $this->held === null || proc_get_status($this->held['process'])['running']) {
            return;
        }
        $ended = $this->held;
        $this->held = null;
        $this->held = $this->revive($ended, $this->heldFailures, $this->heldCommand);
        if ($this->held !== null) {
            $this->log('Keeping ' . $this->names() . " again, generation pid {$this->held['pid']}.");
        }
    }

    /**
     * Starts a generation that ended by itself again, as it was started,
     * after a pause that grows with each failure; gives up at the sixth
     * failure within a minute.
     *
     * @param array{process: resource, report: resource|null, pid: int, stopTimeout: float} $ended
     * @param list<float> $failures When generations of this kind ended by themselves, lately.
     * @param list<string> $command
     * @return array{process: resource, report: resource|null, pid: int, stopTimeout: float}|null The new generation, or null when it could not be started.
     */
    private function revive(array $ended, array &$failures, array $command): ?array
    {
        $exit = proc_close($ended['process']);
        $this->publish();
        $now = microtime(true);
        $failures = array_values(array_filter($failures, static fn(float $at): bool => ($now - $at) < 60));
        $failures[] = $now;
        if (count($failures) > 5) {
            $this->log(
                "Generation pid {$ended['pid']} ended with status {$exit}, the sixth to do so within a minute. Giving up.",
            );
            return null;
        }
        $this->log("Generation pid {$ended['pid']} ended by itself with status {$exit}. Starting another.");
        // Connections wait in the socket's queue meanwhile; none is refused.
        $restartAt = microtime(true) + min(2.0, 0.1 * (2 ** (count($failures) - 1)));
        while (!$this->stopping && microtime(true) < $restartAt) {
            $this->collectRetiring();
            usleep(10_000);
        }
        if ($this->stopping) {
            return null;
        }
        $this->starting = $this->spawn($command, $this->directory, $this->socket, $ended['stopTimeout']);
        $this->publish();
        [$started, $message] = $this->await($this->starting);
        if ($started) {
            $generation = $this->starting;
            $this->starting = null;
            $this->publish();
            return $generation;
        }
        if (!$this->stopping) {
            $this->end($this->starting);
            $this->log("The new generation did not start: {$message} Giving up.");
        }
        return null;
    }

    /**
     * Replaces the serving generation as the request beside the process
     * id file says, and writes the answer there.
     */
    private function replace(): void
    {
        $request = json_decode((string) @file_get_contents($this->pidFile->path . '.reload'), true);
        if (!is_array($request) || !is_string($request['id'] ?? null) || !is_array($request['command'] ?? null)) {
            $this->log('A replacement was asked for, but its request could not be read.');
            return;
        }
        $id = $request['id'];
        $command = array_map(strval(...), array_values($request['command']));
        $directory = is_string($request['directory'] ?? null) && is_dir($request['directory'])
            ? $request['directory']
            : $this->directory;
        $address = is_string($request['address'] ?? null) ? $request['address'] : $this->address;
        $stopTimeout = $request['stopTimeout'] ?? $this->current['stopTimeout'];
        if (!is_numeric($stopTimeout) || !is_finite((float) $stopTimeout) || (float) $stopTimeout <= 0) {
            $this->answer($id, [
                'ok' => false,
                'message' => 'Set the generation stop timeout to a finite number of seconds greater than zero.',
            ]);
            return;
        }
        $stopTimeout = (float) $stopTimeout;
        $held = array_map(strval(...), array_values((array) ($request['held'] ?? [])));
        if ($held !== $this->heldNames) {
            $this->answer($id, [
                'ok' => false,
                'message' =>
                    'What is kept across reloads was '
                        . ($this->heldNames === [] ? 'nothing' : implode(', ', $this->heldNames))
                        . ', and the code now keeps '
                        . ($held === [] ? 'nothing' : implode(', ', $held))
                        . '. A reload leaves it running as it is; use `restart` to change it.',
            ]);
            return;
        }
        if ($this->held !== null && $address !== $this->address) {
            // The held generation inherited the listening socket, and would keep the old address bound.
            $this->answer($id, [
                'ok' => false,
                'message' =>
                    'A reload cannot move the server to another address while '
                        . $this->names()
                        . ' is kept across reloads; use `restart` to move it.',
            ]);
            return;
        }
        $socket = $this->socket;
        if ($address !== $this->address) {
            try {
                $socket = Listener::bind($address);
            } catch (\Throwable $error) {
                $this->answer($id, ['ok' => false, 'message' => $error->getMessage()]);
                return;
            }
        }
        $this->starting = $this->spawn($command, $directory, $socket, $stopTimeout);
        $this->publish();
        [$started, $message] = $this->await($this->starting);
        if (!$started) {
            if (!$this->stopping) {
                $this->end($this->starting);
            }
            if ($socket !== $this->socket) {
                fclose($socket);
            }
            if ($this->stopping) {
                $this->answer($id, ['ok' => false, 'message' => $message]);
                return;
            }
            $this->log("A new generation did not start, and pid {$this->current['pid']} goes on serving: {$message}");
            $this->answer($id, ['ok' => false, 'message' => $message]);
            return;
        }
        $old = $this->current;
        $new = $this->starting;
        $this->current = $new;
        $this->starting = null;
        $this->command = $command;
        $this->directory = $directory;
        if ($socket !== $this->socket) {
            fclose($this->socket);
            $this->socket = $socket;
            $this->address = $address;
        }
        // It has served until now; it finishes what it has in hand and goes.
        $this->retire($old, $old['stopTimeout']);
        $this->log("Serving on {$address}, generation pid {$new['pid']}, taking over from {$old['pid']}.");
        $this->answer($id, ['ok' => true, 'pid' => $new['pid'], 'previous' => $old['pid']]);
    }

    /**
     * Starts a generation on the socket, with a pipe to hear from it.
     *
     * @param list<string> $command
     * @param resource $socket
     * @return array{process: resource, report: resource|null, pid: int, stopTimeout: float}
     */
    private function spawn(array $command, string $directory, mixed $socket, float $stopTimeout): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            self::SOCKET => $socket,
            self::REPORT => ['pipe', 'w'],
        ];
        if ($this->log !== null) {
            // Otherwise left out, so that it inherits this process's own.
            $descriptors[1] = $descriptors[2] = ['file', $this->log, 'a'];
        }
        $process = @proc_open(
            [...Interpreter::prefix(), ...Interpreter::options(), ...$command],
            $descriptors,
            $pipes,
            $directory,
        );
        if ($process === false) {
            throw new \RuntimeException('Could not start a PHP process for the server.');
        }
        stream_set_blocking($pipes[self::REPORT], false);
        return [
            'process' => $process,
            'report' => $pipes[self::REPORT],
            'pid' => proc_get_status($process)['pid'],
            'stopTimeout' => $stopTimeout,
        ];
    }

    /**
     * Waits for a generation to say it accepts connections, or to fail.
     *
     * @param array{process: resource, report: resource|null, pid: int, stopTimeout: float} $generation
     * @return array{bool, string} Whether it started, and what it said.
     */
    private function await(array &$generation): array
    {
        $deadline = microtime(true) + $this->startTimeout;
        $buffer = '';
        $result = null;
        // What failed first on the way, where the generation tells; see Generation::tellFailures().
        $cause = null;
        while ($result === null) {
            $this->collectRetiring();
            if ($this->stopping) {
                $result = [false, 'The server was told to stop while it was starting.'];
                break;
            }
            $buffer .= (string) @fread($generation['report'], 8192);
            $end = strpos($buffer, "\n");
            if ($end !== false) {
                $report = json_decode(substr($buffer, 0, $end), true);
                $buffer = substr($buffer, $end + 1);
                if (is_array($report) && $report[0] === null) {
                    $cause ??= (string) $report[1];
                    continue;
                }
                $result = is_array($report)
                    ? [(bool) $report[0], (string) $report[1]]
                    : [false, 'It sent a report that could not be read.'];
            } elseif (!proc_get_status($generation['process'])['running']) {
                $result = [false, 'The server process ended before it accepted connections.'];
            } elseif (microtime(true) > $deadline) {
                $result = [false, "The server did not accept connections within {$this->startTimeout} seconds."];
            } else {
                usleep(10_000);
            }
        }
        fclose($generation['report']);
        $generation['report'] = null;
        if (!$result[0] && $cause !== null) {
            $result[1] .= "\n  {$cause}";
        }
        return $result;
    }

    /**
     * Ends a generation that did not start, and collects it.
     *
     * @param array{process: resource, report: resource|null, pid: int, stopTimeout: float} $generation
     */
    private function end(array $generation): void
    {
        if (is_resource($generation['report'])) {
            fclose($generation['report']);
        }
        $this->starting = null;
        $this->retire($generation, min(3.0, $generation['stopTimeout']));
        while (!$this->stopping && isset($this->retiring[$generation['pid']])) {
            $this->collectRetiring();
            usleep(10_000);
        }
    }

    /**
     * Tells every generation to stop and waits for them, ending outright
     * any that takes longer than a graceful stop may.
     */
    private function shutDown(): void
    {
        foreach ([$this->current, $this->held, $this->starting] as $generation) {
            if ($generation === null) {
                continue;
            }

            if (is_resource($generation['report'])) {
                fclose($generation['report']);
            }
            $this->retire($generation, $generation['stopTimeout']);
        }
        $this->current = null;
        $this->held = null;
        $this->starting = null;
        $this->publish();
        while ($this->retiring !== []) {
            $this->collectRetiring();
            usleep(10_000);
        }
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function answer(string $id, array $answer): void
    {
        try {
            self::write($this->pidFile->path . '.reloaded', ['id' => $id] + $answer);
        } catch (\Throwable $error) {
            $this->log('The answer to a request could not be written: ' . $error->getMessage());
        }
    }

    /**
     * Writes a small file in one step, so that a reader never sees half of it.
     *
     * @param array<string, mixed> $content
     * @internal Shared with KeeperClient.
     */
    public static function write(string $file, array $content): void
    {
        $temporary = $file . '.' . getmypid();
        if (
            @file_put_contents($temporary, json_encode($content, JSON_INVALID_UTF8_SUBSTITUTE)) === false
            || !@rename($temporary, $file)
        ) {
            @unlink($temporary);
            throw new \RuntimeException("Could not write {$file}.");
        }
    }

    /**
     * What the held generation holds, as a reader would list it: "codex, agents".
     */
    private function names(): string
    {
        return implode(', ', $this->heldNames);
    }

    private function log(string $line): void
    {
        // Opened each time: the process may have been given other standard streams since it started.
        @file_put_contents(
            $this->log ?? 'php://stderr',
            date('c') . ' [keeper ' . getmypid() . '] ' . $line . "\n",
            FILE_APPEND,
        );
    }
}
