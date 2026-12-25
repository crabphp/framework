<?php

declare(strict_types=1);

namespace Crab\Engine\Tests;

use Closure;
use Crab\Engine\EventLoop;
use Crab\Engine\EventLoop\PollEventLoop;
use Crab\Engine\EventLoop\RevoltEventLoop;
use Crab\Engine\EventLoop\StreamSelectEventLoop;
use Crab\Engine\Network\UdpSocket;
use Crab\Engine\Tests\Support\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;

#[RequiresPhpExtension('sockets')]
final class UdpSocketTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function backends(): iterable
    {
        foreach (['select', 'poll', 'revolt-select', 'ev', 'uv', 'event'] as $backend) {
            yield $backend => [$backend];
        }
    }

    #[DataProvider('backends')]
    public function testDatagramsKeepTheirBoundariesBothWays(string $backend): void
    {
        $loop = $this->loop($backend);
        $server = $this->bind($loop);
        $client = $this->connect($loop, $server);
        // macOS sends at most 9,216 bytes unless configured otherwise.
        $large = random_bytes(PHP_OS_FAMILY === 'Darwin' ? 9_216 : 65_507);
        $sent = ['one', '', "\0two\xff", $large, 'last'];
        $senders = [];
        $server->onMessage(static function (UdpSocket $socket, string $bytes, string $from) use (&$senders): void {
            $senders[] = $from;
            $socket->send($bytes, $from);
        });
        $answers = [];
        $client->onMessage(static function (UdpSocket $socket, string $bytes, string $from) use (&$answers): void {
            $answers[] = [$bytes, $from];
        });
        foreach ($sent as $bytes) {
            self::assertTrue($client->send($bytes));
        }
        $this->until($loop, static function () use (&$answers): bool {
            return count($answers) >= 5;
        });
        self::assertSame($sent, array_column($answers, 0));
        self::assertSame([$server->localAddress], array_values(array_unique(array_column($answers, 1))));
        self::assertSame([$client->localAddress], array_values(array_unique($senders)));
        self::assertSame($server->localAddress, $client->remoteAddress);
        self::assertNull($server->remoteAddress);
    }

    #[DataProvider('backends')]
    public function testAnUnreachablePeerNeitherSpinsNorEndsTheLoop(string $backend): void
    {
        $loop = $this->loop($backend);
        $gone = $this->bind($loop);
        $port = $this->port($gone);
        $client = $this->connect($loop, $gone);
        $gone->close();
        $received = [];
        $client->onMessage(static function (UdpSocket $socket, string $bytes) use (&$received): void {
            $received[] = $bytes;
        });
        self::assertTrue($client->send('nobody is there'));
        $before = getrusage();
        $loop->delay(0.3, $loop->stop(...));
        $loop->run();
        $after = getrusage();
        $spent =
            $after['ru_utime.tv_sec'] + $after['ru_stime.tv_sec'] - $before['ru_utime.tv_sec']
                - $before['ru_stime.tv_sec']
            + (
                (
                    $after['ru_utime.tv_usec'] + $after['ru_stime.tv_usec'] - $before['ru_utime.tv_usec']
                    - $before['ru_stime.tv_usec']
                ) / 1e6
            );
        self::assertLessThan(0.15, $spent, 'The loop was busy while it had nothing to do.');
        self::assertSame([], $received);
        self::assertFalse($client->isClosed());

        // The same socket hears a peer that comes back.
        $back = UdpSocket::bind($loop, '127.0.0.1', $port);
        $this->deferCleanup($back->close(...));
        self::assertTrue($back->send('back', $client->localAddress));
        $this->until($loop, static function () use (&$received): bool {
            return $received !== [];
        });
        self::assertSame(['back'], $received);
        self::assertSame([], $this->reports);
    }

    #[DataProvider('backends')]
    public function testClosingInsideAMessageStopsTheTurnAndTheWatcher(string $backend): void
    {
        $loop = $this->loop($backend);
        $server = $this->bind($loop);
        $client = $this->connect($loop, $server);
        $events = [];
        $server->onClose(static function (UdpSocket $socket) use (&$events): void {
            $events[] = 'closed ' . var_export($socket->isClosed(), true);
        });
        $server->onMessage(static function (UdpSocket $socket, string $bytes) use (&$events): void {
            $events[] = $bytes;
            $socket->close();
            $socket->close();
        });
        $client->send('first');
        $client->send('second');
        // Nothing else is watched, so this returns only once the watcher is gone.
        $deadline = $loop->delay(2, $loop->stop(...));
        $loop->unreference($deadline);
        $loop->run();
        self::assertSame(['first', 'closed true'], $events);
        self::assertSame([$deadline], $loop->getIdentifiers());
        $loop->cancel($deadline);
        self::assertFalse($server->send('late', $client->localAddress));
        self::assertNotSame('', $server->localAddress);
        $server->onMessage(static function (): void {});
        self::assertSame([], $loop->getIdentifiers());
        $server->onClose(static function () use (&$events): void {
            $events[] = 'at once';
        });
        self::assertSame('at once', $events[2] ?? null);
    }

    #[DataProvider('backends')]
    public function testOneTurnReadsSeveralDatagramsButNotWithoutEnd(string $backend): void
    {
        $loop = $this->loop($backend);
        $server = $this->bind($loop);
        $client = $this->connect($loop, $server);
        for ($i = 0; $i < 100; ++$i) {
            self::assertTrue($client->send((string) $i));
        }
        $received = [];
        $turns = [];
        $turn = 0;
        $server->onMessage(static function (UdpSocket $socket, string $bytes) use (
            $loop,
            &$received,
            &$turns,
            &$turn,
        ): void {
            if (($turns[$turn] ?? 0) === 0) {
                $loop->defer(static function () use (&$turn): void {
                    ++$turn;
                });
            }
            $turns[$turn] = ($turns[$turn] ?? 0) + 1;
            $received[] = (int) $bytes;
        });
        $this->until($loop, static function () use (&$received): bool {
            return count($received) >= 100;
        });
        self::assertSame(range(0, 99), $received);
        self::assertSame([64, 36], array_values($turns));
    }

    public function testAThrowingHandlerIsReportedAndTheSocketGoesOn(): void
    {
        $loop = $this->loop('select');
        $server = $this->bind($loop);
        $client = $this->connect($loop, $server);
        $received = [];
        $server->onMessage(static function (UdpSocket $socket, string $bytes) use (&$received): void {
            $received[] = $bytes;
            if ($bytes === 'bad') {
                throw new RuntimeException('no sense in it');
            }
        });
        $closed = false;
        $server->onClose(static function (): void {
            throw new RuntimeException('no goodbye');
        });
        $server->onClose(static function () use (&$closed): void {
            $closed = true;
        });
        $client->send('bad');
        $client->send('good');
        $this->until($loop, static function () use (&$received): bool {
            return count($received) >= 2;
        });
        self::assertSame(['bad', 'good'], $received);
        self::assertFalse($server->isClosed());
        $server->close();
        self::assertTrue($closed);
        self::assertSame(
            ['UDP message handler failed: no sense in it', 'UDP close handler failed: no goodbye'],
            $this->reports,
        );
    }

    public function testIpv6(): void
    {
        $loop = $this->loop('select');
        try {
            $server = UdpSocket::bind($loop, '::1');
        } catch (RuntimeException) {
            self::markTestSkipped('This machine has no IPv6 loopback.');
        }
        $this->deferCleanup($server->close(...));
        self::assertMatchesRegularExpression('/^\[::1\]:\d+$/D', $server->localAddress);
        $client = UdpSocket::connect($loop, '::1', $this->port($server));
        $this->deferCleanup($client->close(...));
        $server->onMessage(static function (UdpSocket $socket, string $bytes, string $from): void {
            $socket->send("{$bytes} from {$from}", $from);
        });
        $answer = null;
        $client->onMessage(static function (UdpSocket $socket, string $bytes) use (&$answer): void {
            $answer = $bytes;
        });
        $client->send('hello');
        $this->until($loop, static function () use (&$answer): bool {
            return $answer !== null;
        });
        self::assertSame("hello from {$client->localAddress}", $answer);
    }

    public function testAConnectedSocketHearsOnlyItsPeer(): void
    {
        $loop = $this->loop('select');
        $peer = $this->bind($loop);
        $stranger = $this->bind($loop);
        $client = $this->connect($loop, $peer);
        $received = [];
        $client->onMessage(static function (UdpSocket $socket, string $bytes) use (&$received): void {
            $received[] = $bytes;
        });
        $stranger->send('psst', $client->localAddress);
        $peer->send('hello', $client->localAddress);
        $this->until($loop, static function () use (&$received): bool {
            return $received !== [];
        });
        self::assertSame(['hello'], $received);
        self::assertTrue($client->send('its own address', $peer->localAddress));
        $this->expectException(LogicException::class);
        $client->send('elsewhere', $stranger->localAddress);
    }

    public function testAPortInUseIsRefusedWithTheSystemsErrorNumber(): void
    {
        $loop = $this->loop('select');
        $first = $this->bind($loop);
        $port = $this->port($first);
        try {
            UdpSocket::bind($loop, '127.0.0.1', $port);
            self::fail('Two sockets share a port.');
        } catch (RuntimeException $error) {
            self::assertSame(SOCKET_EADDRINUSE, $error->getCode());
            self::assertStringContainsString("127.0.0.1:{$port}", $error->getMessage());
        }
        $first->close();
        $again = UdpSocket::bind($loop, '127.0.0.1', $port);
        self::assertSame("127.0.0.1:{$port}", $again->localAddress);
        $again->close();
    }

    public function testWhatTheSystemRefusesIsFalse(): void
    {
        $socket = $this->bind($this->loop('select'));
        self::assertFalse($socket->send(str_repeat('x', 65_508), $socket->localAddress));
        if (PHP_OS_FAMILY === 'Linux') {
            // macOS takes a datagram for port 0, which arrives nowhere.
            self::assertFalse($socket->send('x', '127.0.0.1:0'));
        }
        self::assertTrue($socket->send('x', $socket->localAddress));
    }

    public function testABoundSocketNeedsAnAddress(): void
    {
        $socket = $this->bind($this->loop('select'));
        $this->expectException(LogicException::class);
        $socket->send('x');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badAddresses(): iterable
    {
        foreach (['localhost:53', '127.0.0.1', '::1:53', '[127.0.0.1]:53', '127.0.0.1:65536', ''] as $address) {
            yield "'{$address}'" => [$address];
        }
    }

    #[DataProvider('badAddresses')]
    public function testAnAddressThatIsNotNumericIsRefused(string $address): void
    {
        $socket = $this->bind($this->loop('select'));
        $this->expectException(InvalidArgumentException::class);
        $socket->send('x', $address);
    }

    public function testNamesAndPortsOutOfRangeAreRefused(): void
    {
        $loop = $this->loop('select');
        $refused = 0;
        foreach ([
            static fn(): UdpSocket => UdpSocket::bind($loop, 'localhost'),
            static fn(): UdpSocket => UdpSocket::bind($loop, '127.0.0.1', 65_536),
            static fn(): UdpSocket => UdpSocket::connect($loop, 'localhost', 53),
            static fn(): UdpSocket => UdpSocket::connect($loop, '127.0.0.1', 0),
        ] as $open) {
            try {
                $open();
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }
        self::assertSame(4, $refused);
    }

    private function loop(string $backend): EventLoop
    {
        if ($backend === 'select') {
            return new StreamSelectEventLoop();
        }
        if ($backend === 'poll') {
            if (!PollEventLoop::isSupported()) {
                self::markTestSkipped('The poll loop needs PHP 8.6.');
            }
            return new PollEventLoop();
        }
        try {
            return RevoltEventLoop::create($backend === 'revolt-select' ? 'select' : $backend);
        } catch (RuntimeException $error) {
            self::markTestSkipped($error->getMessage());
        }
    }

    private function bind(EventLoop $loop): UdpSocket
    {
        $socket = UdpSocket::bind($loop, '127.0.0.1');
        $this->deferCleanup($socket->close(...));
        return $socket;
    }

    private function connect(EventLoop $loop, UdpSocket $peer): UdpSocket
    {
        $socket = UdpSocket::connect($loop, '127.0.0.1', $this->port($peer));
        $this->deferCleanup($socket->close(...));
        return $socket;
    }

    private function port(UdpSocket $socket): int
    {
        return (int) substr((string) strrchr($socket->localAddress, ':'), 1);
    }

    private function until(EventLoop $loop, Closure $complete): void
    {
        $poll = $loop->repeat(0.001, static function () use ($loop, $complete): void {
            if ($complete()) {
                $loop->stop();
            }
        });
        $deadline = $loop->delay(5, $loop->stop(...));
        $loop->run();
        $loop->cancel($poll);
        $loop->cancel($deadline);
        self::assertTrue($complete(), 'The datagrams did not arrive within five seconds.');
    }
}
