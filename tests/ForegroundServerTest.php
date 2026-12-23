<?php

declare(strict_types=1);

namespace Crab\Tests;

use Crab\Engine\Process\PidFile;
use Crab\Engine\Process\ProcessGroup;
use Crab\ServerFiles;
use PHPUnit\Framework\TestCase;

/**
 * `start` in the foreground, as a process manager such as Supervisor runs
 * it: the process it started stays, whatever `reload` puts under it.
 */
final class ForegroundServerTest extends TestCase
{
    private string $directory;
    private string $address;
    /**
     * @var list<array{resource, string}> Each server started, with the file it prints to.
     */
    private array $servers = [];
    /**
     * Every process seen under a server, so that none outlives a test that failed.
     *
     * @var array<int, string|null> Its start identity by its id.
     */
    private array $seen = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            self::markTestSkipped('A server with a keeper needs pcntl and posix.');
        }
        $this->directory = realpath(sys_get_temp_dir()) . '/crab-foreground-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/app', recursive: true);
        mkdir($this->directory . '/config');
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        file_put_contents(
            $this->directory . '/cua',
            "<?php\nrequire '{$autoload}';\nexit(Crab\\Cua::run(__DIR__ . '/app.php', array_slice(\$argv, 1)));\n",
        );
        $this->application();
        $this->version('one');
        $this->address = self::free();
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) {
            return;
        }
        foreach ($this->servers as [$process]) {
            $status = proc_get_status($process);
            if ($status['running']) {
                $this->observe($status['pid']);
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
        foreach ($this->seen as $pid => $identity) {
            if ($identity !== null && PidFile::identity($pid) === $identity) {
                posix_kill($pid, SIGKILL);
            }
        }
        $this->cua('stop', '--force');
        @chmod($this->directory . '/storage', 0o755);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testReloadGivesItNewCodeWhileTheProcessThatWasStartedStays(): void
    {
        [$server, $log] = $this->start('--workers=2');
        $pid = proc_get_status($server)['pid'];
        self::assertSame($pid, (int) file_get_contents($this->directory . '/storage/crab.pid'));
        self::assertSame('one', $this->get('/'));

        foreach (['two', 'three'] as $version) {
            $this->version($version);
            [$status, $output] = $this->cua('reload');
            self::assertSame(0, $status, $output);
            self::assertStringContainsString("Reloaded the server, pid {$pid}, on ", $output);
            self::assertStringContainsString('with 2 workers', $output, 'What was typed to `start` is kept.');
            self::assertSame($version, $this->get('/'));
            self::assertTrue(proc_get_status($server)['running']);
        }
        self::assertStringContainsString('error output of three', (string) file_get_contents($log));
        self::assertFileDoesNotExist($this->directory . '/storage/logs/server.log');

        // The one from before is younger than the second that tells a reload from the start.
        usleep(1_100_000);
        self::assertSame(0, $this->cua('reload')[0]);
        [$status, $output] = $this->cua('status');
        self::assertSame(0, $status);
        self::assertMatchesRegularExpression(
            "~In the foreground on \\S+, pid {$pid}, up \\d+s, reloaded \\d+s ago\n~",
            $output,
        );
        self::assertStringNotContainsString('Its output goes to', $output);
        self::assertNull(json_decode($this->cua('status', '--json')[1], true)['background']);

        $this->version('four');
        file_put_contents(
            $this->directory . '/app/routes.php',
            "\nCrab\\Route::get('/bad', static fn() => '')->middleware(new Crab\\Http\\RateLimit(0, 0));",
            FILE_APPEND,
        );
        [$status, $output] = $this->cua('reload');
        self::assertSame(1, $status, $output);
        self::assertSame('three', $this->get('/'), 'Code that cannot start changes nothing.');
        $this->version('four');

        [$status, $output] = $this->cua('restart');
        self::assertSame(1, $status);
        self::assertStringContainsString('runs in the foreground, and was left as it is', $output);
        self::assertSame('three', $this->get('/'));

        $this->version('five');
        [$status, $output] = $this->cua('stop');
        self::assertSame(0, $status, $output);
        self::assertStringContainsString("Stopped the server, pid {$pid}.\nIt ran in the foreground:", $output);
        self::assertSame(0, $this->ended($server));
        self::assertFileDoesNotExist($this->directory . '/storage/crab.pid');
    }

    public function testAReloadWhoseWorkersCannotStartSaysWhyAsInTheBackground(): void
    {
        $this->start();
        $this->application('->withPlugins([new BrokenPlugin()])', <<<'PHP'
            final class BrokenPlugin implements Crab\Contracts\Plugin, Crab\Contracts\WorkerPlugin
            {
                public function register(Crab\Contracts\Container\Container $container): void {}
                public function start(Crab\Engine\Process\Worker $worker, Crab\Contracts\Container\Container $container): void
                {
                    throw new RuntimeException('no route to the message broker');
                }
                public function stop(Crab\Engine\Process\Worker $worker, Crab\Contracts\Container\Container $container): void {}
            }
            PHP);
        [$status, $output] = $this->cua('reload');
        self::assertSame(1, $status);
        self::assertStringContainsString('The server was not reloaded, and goes on serving as it was: ', $output);
        self::assertStringContainsString('no route to the message broker', $output);
        self::assertSame('one', $this->get('/'));
    }

    public function testNoTwoServersOfOneApplicationStart(): void
    {
        [$server] = $this->start();
        $pid = proc_get_status($server)['pid'];
        foreach ([[], ['--daemon']] as $more) {
            [$status, $output] = $this->cua('start', '--address=' . self::free(), ...$more);
            self::assertSame(1, $status);
            self::assertStringContainsString("A server is already running in the foreground, pid {$pid}.", $output);
        }
        $this->cua('stop');
        self::assertSame(0, $this->ended($server));

        self::assertSame(0, $this->cua('start', '--daemon', "--address={$this->address}")[0]);
        [$status, $output] = $this->cua('start', '--address=' . self::free());
        self::assertSame(1, $status);
        self::assertStringContainsString('A server is already running in the background, pid ', $output);
        self::assertSame(0, $this->cua('stop')[0]);
    }

    public function testTheSignalsOfAManagerAndATerminalLetRequestsFinish(): void
    {
        foreach ([SIGTERM, SIGINT] as $signal) {
            [$server] = $this->start();
            $pid = proc_get_status($server)['pid'];
            $slow = $this->request('/wait?seconds=1');
            usleep(200_000);
            if ($signal === SIGINT) {
                // Ctrl+C reaches every process of the terminal's group, not the first alone.
                foreach (ProcessGroup::descendants($pid) as $under) {
                    posix_kill($under, $signal);
                }
            }
            posix_kill($pid, $signal);
            self::assertStringEndsWith('waited', (string) stream_get_contents($slow));
            self::assertSame(0, $this->ended($server));
        }
    }

    public function testNothingStaysOnThePortWhenTheManagerKillsThatProcessAlone(): void
    {
        // What takes longest to go: a worker PHP blocks, and a program that ignores being told to stop.
        $this->application('->withPlugins([new StubbornPlugin()])', <<<'PHP'
            final class StubbornPlugin implements Crab\Contracts\Plugin
            {
                public function register(Crab\Contracts\Container\Container $container): void
                {
                    $container->get(Crab\Contracts\Servers::class)->process('stubborn', 'trap "" TERM; while true; do sleep 0.2; done');
                }
            }
            PHP);
        file_put_contents($this->directory . '/config/server.php', "<?php return ['drain' => 60.0];");
        [$server] = $this->start('--workers=2');
        $pid = proc_get_status($server)['pid'];
        $this->request('/block');
        usleep(300_000);
        $under = $this->observe($pid);
        self::assertGreaterThan(4, count($under));

        posix_kill($pid, SIGKILL);
        self::assertSame(-1, $this->ended($server));
        // At once, as a manager does; not a second later.
        [$again] = $this->start();
        self::assertSame('one', $this->get('/'));
        self::assertNotSame($pid, proc_get_status($again)['pid']);
        foreach ($under as $process => $identity) {
            self::assertFalse(
                PidFile::running($process) && PidFile::identity($process) === $identity,
                "Process {$process} of the killed server is still running.",
            );
        }
    }

    public function testAManagerThatStopsReadingWhenItsProcessIsKilledLeavesNothingEither(): void
    {
        // Supervisor reads what the server prints from a pipe, and closes it once its process has gone.
        $process = proc_open(
            [PHP_BINARY, $this->directory . '/cua', 'start', "--address={$this->address}"],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $this->directory,
        );
        $this->servers[] = [$process, ''];
        stream_set_timeout($pipes[1], 10);
        do {
            $line = fgets($pipes[1]);
        } while ($line !== false && !str_contains($line, '] Serving on '));
        self::assertNotFalse($line);
        file_put_contents($this->directory . '/config/server.php', "<?php return ['drain' => 60.0];");
        self::assertSame(0, $this->cua('reload')[0]);

        $slow = $this->request('/wait?seconds=30');
        usleep(200_000);
        $pid = proc_get_status($process)['pid'];
        $under = $this->observe($pid);
        // Its patience ends while the request is being waited for.
        posix_kill($pid, SIGTERM);
        usleep(300_000);
        posix_kill($pid, SIGKILL);
        fclose($pipes[1]);
        self::assertSame(-1, $this->ended($process));
        $this->start();
        self::assertSame('one', $this->get('/'));
        self::assertSame('', stream_get_contents($slow));
        foreach ($under as $left => $identity) {
            self::assertFalse(PidFile::running($left) && PidFile::identity($left) === $identity);
        }
    }

    public function testAServerProcessThatDiesIsStartedAgainAndTheSixthTimeTheManagerIsLeftToIt(): void
    {
        [$server] = $this->start();
        $pid = proc_get_status($server)['pid'];
        $last = 0;
        for ($death = 1; $death <= 6; ++$death) {
            $generation = $this->generation($last);
            self::assertTrue(proc_get_status($server)['running']);
            if ($death === 2) {
                self::assertSame('one', $this->get('/'));
            }
            $this->observe($pid);
            posix_kill($generation, SIGKILL);
            $last = $generation;
        }
        self::assertSame(1, $this->ended($server), 'A failure, so that the manager starts it again.');
    }

    public function testWhatIsKeptAcrossReloadsStaysAndAServerAloneRunsNeither(): void
    {
        $this->application('->withPlugins([new KeptPlugin()])', <<<'PHP'
            final class KeptPlugin implements Crab\Contracts\Plugin
            {
                public function register(Crab\Contracts\Container\Container $container): void
                {
                    $servers = $container->get(Crab\Contracts\Servers::class);
                    $servers->process('kept', 'echo $$ >> kept; exec sleep 60', reloads: false);
                    $servers->process('fresh', 'echo $$ >> fresh; exec sleep 60');
                }
            }
            PHP);
        [$server] = $this->start();
        $this->lines('kept', 1);
        $this->lines('fresh', 1);
        self::assertSame(0, $this->cua('reload')[0]);
        $this->lines('fresh', 2);
        $kept = $this->lines('kept', 1);
        self::assertCount(1, $kept);
        self::assertTrue(posix_kill((int) $kept[0], 0));
        self::assertStringContainsString('In the foreground, kept across reloads', $this->cua('status')[1]);
        $this->cua('stop');
        self::assertSame(0, $this->ended($server));
        self::assertFalse(posix_kill((int) $kept[0], 0));

        file_put_contents($this->directory . '/config/server.php', "<?php return ['alone' => true];");
        $this->start();
        self::assertSame(0, $this->cua('reload')[0]);
        self::assertStringContainsString('HTTP ALONE. NOT STARTED: kept, fresh', $this->cua('status')[1]);
        self::assertCount(1, $this->lines('kept', 1));
    }

    public function testAServerThatNoReloadCouldReachServesAsItDid(): void
    {
        $other = self::free();
        $this->application('->withPlugins([new ListeningPlugin()])', <<<PHP
            final class ListeningPlugin implements Crab\Contracts\Plugin
            {
                public function register(Crab\Contracts\Container\Container \$container): void
                {
                    \$container->get(Crab\Contracts\Servers::class)->add('chat', static fn (): array => [
                        new Crab\Contracts\Workers('chat', setup: static function (Crab\Engine\Crab \$group): void {
                            \$group->listen('{$other}', static function (\$connection): void { \$connection->close(); });
                        }),
                    ]);
                }
            }
            PHP);
        [$server, $log] = $this->start();
        self::assertStringContainsString(
            '`reload` cannot reach this server, as "chat" listens on an address of its own; restart it for new code.',
            (string) file_get_contents($log),
        );
        self::assertIsResource(@stream_socket_client($other, $errno, $error, 2));
        self::assertFileDoesNotExist($this->directory . '/storage/crab.pid');
        [$status, $output] = $this->cua('reload');
        self::assertSame(1, $status);
        self::assertStringContainsString('cannot be reloaded, for the reason `start` gave', $output);
        posix_kill(proc_get_status($server)['pid'], SIGTERM);
        self::assertSame(0, $this->ended($server));

        $this->application();
        [$server] = $this->start('--single');
        self::assertFileDoesNotExist($this->directory . '/storage/crab.pid');
        posix_kill(proc_get_status($server)['pid'], SIGTERM);
        self::assertSame(0, $this->ended($server));

        if (posix_geteuid() === 0) {
            return; // Root may write anywhere.
        }
        // As in a container whose files cannot be written.
        chmod($this->directory . '/storage', 0o555);
        [$server, $log] = $this->start();
        self::assertStringContainsString('storage cannot be written; restart it', (string) file_get_contents($log));
        posix_kill(proc_get_status($server)['pid'], SIGTERM);
        self::assertSame(0, $this->ended($server));
    }

    public function testAFileLeftByAKilledServerDoesNotKeepItFromStarting(): void
    {
        mkdir($this->directory . '/storage');
        $file = $this->directory . '/storage/crab.pid';
        // The first process of a container finds its own number in the file it left the last time.
        file_put_contents($file, getmypid() . "\n");
        self::assertNull(ServerFiles::in($this->directory)->occupant());

        // After the machine started again, the number may be anyone's.
        [$other] = $this->start();
        $pid = proc_get_status($other)['pid'];
        $state = json_decode((string) file_get_contents($file . '.state'), true);
        file_put_contents($file . '.state', json_encode(['identity' => 'another time', 'generations' => []] + $state));
        self::assertNull(ServerFiles::in($this->directory)->occupant());
        $this->address = self::free();
        $this->start();
        self::assertNotSame($pid, (int) file_get_contents($file));
        self::assertTrue(posix_kill($pid, 0), 'And the other is not touched.');
    }

    public function testTheOptionsPhpWasGivenReachWhatServes(): void
    {
        [$server] = $this->start(php: ['-d', 'precision=5', '-dserialize_precision=7']);
        self::assertSame('5 7', $this->get('/precision'));
        self::assertSame(0, $this->cua('reload')[0]);
        self::assertSame('5 7', $this->get('/precision'));
        $this->cua('stop');
        self::assertSame(0, $this->ended($server));
    }

    private function application(string $with = '', string $classes = ''): void
    {
        file_put_contents(
            $this->directory . '/app.php',
            "<?php\n{$classes}\nreturn Crab\\App::configure(__DIR__){$with}->withRouting(routes: 'app/routes.php')->create();\n",
        );
    }

    private function version(string $text): void
    {
        file_put_contents($this->directory . '/app/routes.php', <<<PHP
            <?php
            use Crab\Contracts\Async\Async;
            use Crab\Route;

            final readonly class Wait
            {
                public function __construct(private Async \$async) {}
                public function handle(#[Crab\Routing\FromQuery] float \$seconds): string
                {
                    \$this->async->sleep(\$seconds);
                    return 'waited';
                }
            }
            Route::get('/', static function (): string {
                file_put_contents('php://stderr', "error output of {$text}\\n");
                return '{$text}';
            });
            Route::get('/wait', Wait::class);
            Route::get('/block', static function (): string {
                sleep(60);
                return 'blocked';
            });
            Route::get('/precision', static fn(): string => ini_get('precision') . ' ' . ini_get('serialize_precision'));
            PHP);
    }

    /**
     * Starts a server in the foreground and waits until it accepts connections.
     *
     * @param list<string> $php
     * @return array{resource, string}
     */
    private function start(string|array ...$options): array
    {
        $php = (array) ($options['php'] ?? []);
        unset($options['php']);
        $log = $this->directory . '/output-' . count($this->servers);
        $process = proc_open(
            [PHP_BINARY, ...$php, $this->directory . '/cua', 'start', "--address={$this->address}", ...$options],
            [
                ['file', '/dev/null', 'r'],
                ['file', $log,        'a'],
                ['file', $log,        'a'],
            ],
            $pipes,
            $this->directory,
        );
        self::assertIsResource($process);
        $this->servers[] = [$process, $log];
        $deadline = hrtime(true) + 15_000_000_000;
        while (hrtime(true) < $deadline && proc_get_status($process)['running']) {
            $said = (string) file_get_contents($log);
            // With a keeper it says so once it serves; without one, being connected to is all there is.
            $kept = !in_array('--single', $options, true) && !str_contains($said, 'cannot reach this server');
            if ($kept) {
                if (str_contains($said, '] Serving on ')) {
                    return [$process, $log];
                }
            } elseif (@stream_socket_client($this->address, $errno, $error, 1) !== false) {
                // It accepts from when it is bound, a moment before it minds signals.
                usleep(300_000);
                return [$process, $log];
            }
            usleep(20_000);
        }
        self::fail('The server did not start: ' . file_get_contents($log));
    }

    /**
     * The exit status of a server once it has ended: -1 when a signal ended it.
     */
    private function ended(mixed $process): int
    {
        $deadline = hrtime(true) + 15_000_000_000;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return $status['signaled'] ? -1 : $status['exitcode'];
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        self::fail('The server did not end.');
    }

    /**
     * The server process under the keeper, once it is another than the last and serving.
     */
    private function generation(int $last): int
    {
        $deadline = hrtime(true) + 15_000_000_000;
        do {
            foreach (ServerFiles::in($this->directory)->stats() as $server) {
                if ($server['pid'] !== $last && $server['state'] === 'running') {
                    return $server['pid'];
                }
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        self::fail('No server process was started again.');
    }

    /**
     * @return array<int, string|null>
     */
    private function observe(int $pid): array
    {
        $under = [];
        foreach (ProcessGroup::descendants($pid) as $process) {
            $under[$process] = PidFile::identity($process);
        }
        $this->seen = $under + $this->seen;
        return $under;
    }

    /**
     * @return list<string>
     */
    private function lines(string $file, int $count): array
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $lines = @file($this->directory . '/' . $file, FILE_IGNORE_NEW_LINES) ?: [];
            if (count($lines) >= $count) {
                return $lines;
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        self::fail("{$file} was not started {$count} times.");
    }

    /**
     * @return array{int, string}
     */
    private function cua(string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->directory . '/cua', ...$arguments],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $this->directory,
        );
        $output = (string) stream_get_contents($pipes[1]);
        return [proc_close($process), $output];
    }

    private function request(string $path): mixed
    {
        $connection = stream_socket_client($this->address, $errno, $error, 5);
        stream_set_timeout($connection, 10);
        fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        return $connection;
    }

    private function get(string $path): string
    {
        $response = (string) stream_get_contents($this->request($path));
        return substr($response, (int) strpos($response, "\r\n\r\n") + 4);
    }

    private static function free(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = 'tcp://' . stream_socket_get_name($probe, false);
        fclose($probe);
        return $address;
    }
}
