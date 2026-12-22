<?php

declare(strict_types=1);

namespace Crab\Contracts\Cache;

use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16's cache, with values made when missing, atomic counts and locks
 * that only their holder can release.
 *
 * A time to live is a number of seconds, a DateInterval, or null for the
 * cache's default. A key is text without any of {}()/\@: in it.
 */
interface Cache extends CacheInterface
{
    /**
     * Returns and removes a value atomically, so only one caller receives
     * it. A missing or expired entry returns the given default.
     */
    public function take(string $key, mixed $default = null): mixed;

    /**
     * The value at the key; when there is none, what $make returns, which
     * is then kept for the time to live:
     *
     *     $rates = $cache->remember('rates', 3600, fn () => $this->bank->rates());
     *
     * Two callers that miss at the same moment may both make the value.
     *
     * @param \Closure(): mixed $make
     */
    public function remember(string $key, int|\DateInterval|null $ttl, \Closure $make): mixed;

    /**
     * remember(), but nobody waits for a value that has aged. For $fresh
     * seconds the value is returned as it is. After that, until $keep, the
     * old value is still returned at once and one caller makes the new one:
     * inside a worker after its own answer, in a task of its own, and
     * elsewhere, as in a command, before this returns.
     *
     *     $stats = $cache->flexible('stats', 300, 86400, fn () => $this->count());
     *
     * Only the first call, and one after $keep, waits for $make. When a
     * refresh fails the old value stays, the failure is thrown to the
     * worker's log, and the next caller tries again. Work done in $make
     * outlives the request, so it must not use what belongs to one.
     *
     * delete() makes the next call wait for a new value; expire() keeps the
     * old one while it is made.
     *
     * @param int $fresh Seconds the value is fresh, at least 1.
     * @param int $keep Seconds it may be returned at all, more than $fresh.
     * @param \Closure(): mixed $make
     * @throws \InvalidArgumentException When the times are not in that order.
     */
    public function flexible(string $key, int $fresh, int $keep, \Closure $make): mixed;

    /**
     * Marks a flexible() value as aged, so the next call returns it once
     * more and has it made again.
     */
    public function expire(string $key): void;

    /**
     * Sets the value only when the key holds none, as one step, so that
     * of several callers at once exactly one is told true.
     *
     * @return bool Whether this call set it.
     */
    public function add(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool;

    /**
     * Takes a lock, or returns null when another caller holds it. The
     * lock uses its own keys, apart from ordinary cached values, and
     * clear() leaves it. Give a positive time to live so a crashed
     * process cannot hold it forever; refresh() it to hold it longer.
     *
     * @throws \InvalidArgumentException When the time to live is zero or less.
     */
    public function lock(string $key, int|\DateInterval $ttl): ?Lock;

    /**
     * Adds to the whole number at the key, as one step, so that of
     * several callers at once each is told a different count. A key that
     * holds none counts from zero, and the time to live is given to a
     * count as it starts, not moved by each addition:
     *
     *     $attempts = $cache->increment('login.' . $email, ttl: 900);
     *
     * An entry that is not a whole number is replaced by the count.
     *
     * @param int $by How much to add; less than zero takes away.
     * @return int The number now at the key.
     */
    public function increment(string $key, int $by = 1, int|\DateInterval|null $ttl = null): int;

    /**
     * Removes every value of this cache, as PSR-16 says, and nothing
     * else: locks stay, and so does anything another cache keeps in the
     * same store under another prefix.
     */
    public function clear(): bool;

    /**
     * Removes every lock of this cache, whether its holder is still at
     * work or long gone. Work that holds one goes on, and no longer
     * keeps another caller out; it is for a lock left behind by a
     * process that died, which would otherwise wait out its time.
     */
    public function clearLocks(): void;
}
