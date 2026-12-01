<?php

declare(strict_types=1);

namespace Crab\Tests\Async;

use Crab\App;
use Crab\Async\Async;
use Crab\Contracts\Async\Async as AsyncContract;
use Crab\Contracts\Async\TimedOut;
use Crab\Contracts\Http\Request;
use Crab\Engine\Async\Async as Wait;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\EventLoop;
use Crab\Testing\Api;
use Crab\Tests\Support\Wait as WaitUntil;
use PHPUnit\Framework\TestCase;

final class AsyncTest extends TestCase
{
    private Async $async;
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->async = new Async();
        $this->loop = EventLoop::current();
    }

    protected function tearDown(): void
    {
        // Whatever a test left waiting runs out here, so the next test starts on an idle loop.
        $this->loop->run();
    }

    public function testAllRunsEveryPieceAtOnceAndKeepsTheKeysInOrder(): void
    {
        $loop = $this->loop;
        $started = 0;
        // Each piece finishes only once all three have started: they cannot have run one after another.
        $piece = static function (string $value, float $pause) use ($loop, &$started): \Closure {
            return static function (Cancellation $own) use ($loop, &$started, $value, $pause): string {
                $started++;
                WaitUntil::until(
                    $loop,
                    static function () use (&$started): bool {
                        return $started === 3;
                    },
                    'all three pieces to start',
                );
                Wait::sleep($loop, $pause, $own);
                return $value;
            };
        };
        $results = $this->async->all([
            'slow' => $piece('a', 0.02),
            7 => $piece('b', 0.0),
            'mid' => $piece('c', 0.01),
        ]);
        self::assertSame(['slow' => 'a', 7 => 'b', 'mid' => 'c'], $results);
        self::assertSame([], $this->async->all([]));
    }

    public function testAllCancelsTheRestAtTheFirstFailureAndWaitsForThem(): void
    {
        $loop = $this->loop;
        $cancelled = false;
        $finished = false;
        try {
            $this->async->all([
                'waits' => static function (Cancellation $own) use ($loop, &$cancelled, &$finished): void {
                    try {
                        Wait::sleep($loop, 10.0, $own);
                    } catch (CancelledException) {
                        $cancelled = true;
                        Wait::sleep($loop, 0.001);
                        $finished = true;
                    }
                },
                'fails' => static function () use ($loop): never {
                    Wait::sleep($loop, 0.001);
                    throw new \RuntimeException('Upstream refused.');
                },
            ]);
            $thrown = null;
        } catch (\RuntimeException $error) {
            $thrown = $error;
        }
        self::assertSame('Upstream refused.', $thrown?->getMessage());
        self::assertTrue($cancelled, 'The other piece was not cancelled.');
        self::assertTrue($finished, 'all() returned before the cancelled piece finished.');
    }

    public function testTheCallersCancellationStopsEveryPiece(): void
    {
        $loop = $this->loop;
        $caller = new Cancellation();
        $seen = 0;
        $piece = static function (Cancellation $own) use ($loop, &$seen): void {
            try {
                Wait::sleep($loop, 10.0, $own);
            } catch (CancelledException $error) {
                $seen++;
                throw $error;
            }
        };
        $loop->delay(0.001, static fn() => $caller->cancel(new \RuntimeException('Client went away.')));
        try {
            $this->async->all([$piece, $piece], $caller);
            $thrown = null;
        } catch (CancelledException $error) {
            $thrown = $error;
        }
        self::assertSame('Client went away.', $thrown?->getPrevious()?->getMessage());
        self::assertSame(2, $seen);

        $this->expectException(CancelledException::class);
        $this->async->all([static fn(): int => 1], $caller);
    }

    public function testRaceReturnsTheFirstToFinishAndCancelsTheOthers(): void
    {
        $loop = $this->loop;
        $cancelled = false;
        $winner = $this->async->race([
            static function (Cancellation $own) use ($loop, &$cancelled): string {
                try {
                    Wait::sleep($loop, 10.0, $own);
                } catch (CancelledException $error) {
                    $cancelled = true;
                    throw $error;
                }
                return 'slow';
            },
            static function () use ($loop): string {
                Wait::sleep($loop, 0.001);
                return 'fast';
            },
        ]);
        self::assertSame('fast', $winner);
        self::assertTrue($cancelled);

        $this->expectExceptionMessage('First failed.');
        $this->async->race([
            static fn(Cancellation $own) => Wait::sleep($loop, 10.0, $own),
            static fn(): never => throw new \LogicException('First failed.'),
        ]);
    }

    public function testMapRunsNoMoreThanItsLimitAndKeepsTheItemsOrder(): void
    {
        $loop = $this->loop;
        $running = 0;
        $most = 0;
        $items = (static function (): \Generator {
            yield 'a' => 3;
            yield 'b' => 1;
            yield 'c' => 2;
            yield 'd' => 0;
            yield 'e' => 1;
        })();
        $results = $this->async->map(
            $items,
            static function (int $pause, string $key, Cancellation $own) use ($loop, &$running, &$most): string {
                $running++;
                $most = max($most, $running);
                Wait::sleep($loop, $pause / 1000, $own);
                $running--;
                return strtoupper($key) . $pause;
            },
            2,
        );
        self::assertSame(['a' => 'A3', 'b' => 'B1', 'c' => 'C2', 'd' => 'D0', 'e' => 'E1'], $results);
        self::assertSame(2, $most);
    }

    public function testMapStopsStartingItemsAfterAFailure(): void
    {
        $loop = $this->loop;
        $started = [];
        try {
            $this->async->map(
                [1, 2, 3, 4, 5],
                static function (int $item) use ($loop, &$started): int {
                    $started[] = $item;
                    Wait::sleep($loop, 0.001);
                    if ($item === 1) {
                        throw new \RuntimeException('Item 1 failed.');
                    }
                    return $item;
                },
                1,
            );
            $thrown = null;
        } catch (\RuntimeException $error) {
            $thrown = $error;
        }
        self::assertSame('Item 1 failed.', $thrown?->getMessage());
        self::assertSame([1], $started);
    }

    public function testTimeoutCancelsWorkThatRunsPastItAndThrowsTimedOut(): void
    {
        $loop = $this->loop;
        self::assertSame('quick', $this->async->timeout(5.0, static fn(): string => 'quick'));

        $seen = null;
        try {
            $this->async->timeout(0.005, static function (Cancellation $own) use ($loop, &$seen): void {
                try {
                    Wait::sleep($loop, 10.0, $own);
                } catch (CancelledException $error) {
                    $seen = $error;
                    throw $error;
                }
            });
            $thrown = null;
        } catch (TimedOut $error) {
            $thrown = $error;
        }
        self::assertInstanceOf(TimedOut::class, $thrown);
        self::assertSame(0.005, $thrown->seconds);
        self::assertSame($thrown, $seen?->getPrevious(), 'The work was not told why it was cancelled.');
        self::assertSame([], $loop->getIdentifiers(), 'The timer outlived the call.');
    }

    public function testSleepWaitsWithoutHoldingOtherWork(): void
    {
        $loop = $this->loop;
        $order = [];
        $this->async->all([
            function () use (&$order): void {
                $this->async->sleep(0.01);
                $order[] = 'slept';
            },
            static function () use (&$order): void {
                $order[] = 'ran';
            },
        ]);
        self::assertSame(['ran', 'slept'], $order);
    }

    public function testMistakesAreRefusedBeforeAnythingRuns(): void
    {
        $refused = [];
        $attempts = [
            fn() => $this->async->all(['report' => 'strlen']),
            fn() => $this->async->race([]),
            fn() => $this->async->map([1], static fn(): int => 1, 0),
            fn() => $this->async->timeout(0.0, static fn(): int => 1),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
            } catch (\InvalidArgumentException $error) {
                $refused[] = $error->getMessage();
            }
        }
        self::assertSame(
            [
                'all() takes closures; the work under "report" is string. Wrap it: fn() => ...',
                'race() needs at least one piece of work.',
                'map() runs at least one at a time; its limit is 0.',
                'timeout() needs a positive number of seconds; it was given 0.',
            ],
            $refused,
        );
    }

    public function testTheApplicationGivesOneAsyncByContractAndByClass(): void
    {
        $app = new App();
        $async = $app->container->get(AsyncContract::class);
        self::assertInstanceOf(Async::class, $async);
        self::assertSame($async, $app->container->get(Async::class));
    }

    public function testAnActionTakesItInItsConstructorAndWaitsUnderTheRequest(): void
    {
        $app = new App();
        $app->router->get('/dashboard', ShowDashboard::class);
        new Api($app)
            ->get('/dashboard')
            ->assertStatus(200)
            ->assertJson('orders', 3)
            ->assertJson('stats', 'ok');
    }
}

final readonly class ShowDashboard
{
    public function __construct(
        private AsyncContract $async,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(Request $request): array
    {
        return $this->async->all([
            'orders' => function (Cancellation $own): int {
                $this->async->sleep(0.001, $own);
                return 3;
            },
            'stats' => static fn(): string => 'ok',
        ], $request->cancellation());
    }
}
