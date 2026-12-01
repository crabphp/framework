<?php

declare(strict_types=1);

namespace Crab\Async;

use Closure;
use Crab\Contracts\Async\Async as AsyncContract;
use Crab\Contracts\Async\TimedOut;
use Crab\Engine\Async\Async as Wait;
use Crab\Engine\Async\Cancellation;
use Crab\Engine\Async\CancelledException;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use InvalidArgumentException;
use Throwable;

/**
 * Runs work at once on the engine's tasks, in the event loop of the
 * moment: a worker's inside a worker, and outside one the process's,
 * which the waiting caller runs. It keeps nothing between calls, so one
 * object serves every request of a worker.
 */
final class Async implements AsyncContract
{
    public function all(array $work, ?Cancellation $cancellation = null): array
    {
        self::assertClosures($work, 'all');
        return $this->map(
            $work,
            static fn(Closure $piece, int|string $key, Cancellation $own): mixed => $piece($own),
            max(1, count($work)),
            $cancellation,
        );
    }

    public function race(array $work, ?Cancellation $cancellation = null): mixed
    {
        if ($work === []) {
            throw new InvalidArgumentException('race() needs at least one piece of work.');
        }
        self::assertClosures($work, 'race');
        $cancellation?->throwIfCancelled();
        $loop = EventLoop::current();
        $tasks = [];
        foreach ($work as $piece) {
            $tasks[] = Task::spawn($loop, $piece);
        }
        // With at least one task, the first to complete stops the wait.
        $first = self::join($loop, $tasks, $cancellation, static fn(Task $task): bool => true);
        self::stop($loop, $tasks, self::failure($first));
        return $first->result();
    }

    public function map(iterable $items, Closure $work, int $limit, ?Cancellation $cancellation = null): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException("map() runs at least one at a time; its limit is {$limit}.");
        }
        $cancellation?->throwIfCancelled();
        // Read whole first: a generator cannot be advanced by one fiber while another is inside it.
        $items = is_array($items) ? $items : iterator_to_array($items);
        if ($items === []) {
            return [];
        }
        $keys = array_keys($items);
        $next = 0;
        $results = [];
        $loop = EventLoop::current();
        $runners = [];
        for ($i = min($limit, count($keys)); $i > 0; $i--) {
            // Each runner takes the next item when it is free, so no more than $limit are ever under way.
            $runners[] = Task::spawn($loop, static function (Cancellation $own) use (
                $keys,
                $items,
                $work,
                &$next,
                &$results,
            ): void {
                while ($next < count($keys)) {
                    $own->throwIfCancelled();
                    $key = $keys[$next++];
                    $results[$key] = $work($items[$key], $key, $own);
                }
            });
        }
        $failed = self::join(
            $loop,
            $runners,
            $cancellation,
            static fn(Task $task): bool => self::failure($task) !== null,
        );
        if ($failed !== null) {
            $failure = self::failure($failed);
            self::stop($loop, $runners, $failure);
            throw $failure;
        }
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $results[$key];
        }
        return $ordered;
    }

    public function timeout(float $seconds, Closure $work, ?Cancellation $cancellation = null): mixed
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException(
                "timeout() needs a positive number of seconds; it was given {$seconds}.",
            );
        }
        $cancellation?->throwIfCancelled();
        $loop = EventLoop::current();
        $deadline = new Cancellation();
        $timedOut = new TimedOut($seconds);
        $timer = $loop->delay($seconds, static fn() => $deadline->cancel($timedOut));
        $unsubscribe = $cancellation?->subscribe(static fn(CancelledException $error) => $deadline->cancel($error));
        try {
            $task = Task::spawn($loop, $work);
            try {
                self::join($loop, [$task], $deadline, static fn(Task $task): bool => true);
            } catch (CancelledException $cancelled) {
                throw $cancelled->getPrevious() === $timedOut ? $timedOut : $cancelled;
            }
            return $task->result();
        } finally {
            $loop->cancel($timer);
            $unsubscribe?->__invoke();
        }
    }

    public function sleep(float $seconds, ?Cancellation $cancellation = null): void
    {
        Wait::sleep(EventLoop::current(), $seconds, $cancellation);
    }

    /**
     * Waits until a task that completes makes $stop true, which is
     * returned, or until all have completed, when null is. When the
     * caller's cancellation fires first, every task is cancelled and
     * waited for, and its exception is thrown.
     *
     * @param list<Task> $tasks
     * @param Closure(Task): bool $stop
     */
    private static function join(EventLoop $loop, array $tasks, ?Cancellation $cancellation, Closure $stop): ?Task
    {
        try {
            return Wait::await(
                $loop,
                static function (Closure $resume) use ($tasks, $stop): null {
                    $left = count($tasks);
                    foreach ($tasks as $task) {
                        // A later completion resumes nothing: only the first resume counts.
                        $task->onComplete(static function (Task $task) use (&$left, $resume, $stop): void {
                            $left--;
                            if ($stop($task)) {
                                $resume($task);
                            } elseif ($left === 0) {
                                $resume(null);
                            }
                        });
                    }
                    return null;
                },
                $cancellation,
            );
        } catch (CancelledException $cancelled) {
            self::stop($loop, $tasks, $cancelled);
            throw $cancelled;
        }
    }

    /**
     * Cancels the tasks still running and waits for every one to finish.
     * What they end with is dropped: the caller throws the one failure
     * that stopped them, and a later one is most often its echo, such as
     * a second "not found" for the same row.
     *
     * @param list<Task> $tasks
     */
    private static function stop(EventLoop $loop, array $tasks, ?Throwable $reason): void
    {
        foreach ($tasks as $task) {
            $task->cancel($reason instanceof CancelledException ? $reason : null);
        }
        self::join($loop, $tasks, null, static fn(Task $task): bool => false);
    }

    /**
     * What a completed task threw, or null when it returned.
     */
    private static function failure(Task $task): ?Throwable
    {
        try {
            $task->result();
        } catch (Throwable $failure) {
            return $failure;
        }
        return null;
    }

    /**
     * @param array<mixed> $work
     */
    private static function assertClosures(array $work, string $method): void
    {
        foreach ($work as $key => $piece) {
            if (!$piece instanceof Closure) {
                throw new InvalidArgumentException(
                    "{$method}() takes closures; the work under \"{$key}\" is "
                    . get_debug_type($piece)
                    . '. Wrap it: fn() => ...',
                );
            }
        }
    }
}
