<?php

declare(strict_types=1);

namespace Crab\Contracts\Async;

use Crab\Engine\Async\Cancellation;

/**
 * Runs pieces of work at once in the current worker and waits for them.
 * Each piece runs in a fiber of its own and is given a Cancellation, so
 * a wait it passes that on to (a query, an HTTP call, a sleep) stops when
 * the piece is no longer wanted.
 *
 * Every method returns only once all the work it started has finished:
 * nothing it starts outlives the call. Work that ignores its cancellation
 * is waited for. Only waiting is shared: CPU work and blocking PHP still
 * hold the whole worker.
 *
 * Each method takes the caller's own cancellation, such as
 * `$request->cancellation()`; when it fires, every piece is cancelled and
 * the call throws the CancelledException it fired with.
 */
interface Async
{
    /**
     * Runs every piece at once and returns their results under the same
     * keys, in the order given. The first piece to fail has every other
     * cancelled, and its failure is thrown once they have finished.
     *
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, \Closure(Cancellation): TValue> $work
     * @return array<TKey, TValue>
     */
    public function all(array $work, ?Cancellation $cancellation = null): array;

    /**
     * Runs every piece at once and returns what the first to finish
     * returned, or throws what it threw; the others are cancelled and
     * waited for. At least one piece is needed.
     *
     * @template TValue
     * @param array<array-key, \Closure(Cancellation): TValue> $work
     * @return TValue
     */
    public function race(array $work, ?Cancellation $cancellation = null): mixed;

    /**
     * Calls $work for each item, with no more than $limit running at once,
     * and returns the results under the items' keys, in the items' order.
     * The first call to fail has the others cancelled, no further item is
     * started, and its failure is thrown once they have finished.
     *
     * @template TKey of array-key
     * @template TItem
     * @template TValue
     * @param iterable<TKey, TItem> $items
     * @param \Closure(TItem, TKey, Cancellation): TValue $work
     * @return array<TKey, TValue>
     */
    public function map(iterable $items, \Closure $work, int $limit, ?Cancellation $cancellation = null): array;

    /**
     * Runs $work and returns what it returns. Past $seconds its
     * cancellation fires, and once it has finished TimedOut is thrown.
     *
     * @template TValue
     * @param \Closure(Cancellation): TValue $work
     * @return TValue
     * @throws TimedOut
     */
    public function timeout(float $seconds, \Closure $work, ?Cancellation $cancellation = null): mixed;

    /**
     * Waits $seconds without holding the worker.
     */
    public function sleep(float $seconds, ?Cancellation $cancellation = null): void;
}
