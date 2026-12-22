<?php

declare(strict_types=1);

namespace Crab\Cache;

use Crab\Contracts\Cache\Cache as CacheContract;
use Crab\Contracts\Cache\Lock as LockContract;
use Crab\Contracts\Cache\Store;
use Crab\Engine\Async\Task;
use Crab\Engine\EventLoop;
use Psr\Clock\ClockInterface;

/**
 * A PSR-16 cache in front of a store. It checks keys, works out when an
 * entry expires and turns values into text with serialize(), so anything
 * serialize() takes can be cached, objects included.
 *
 *     $cache = new Cache(new FileStore('/var/cache/app'));
 *     $cache->set('rates', $rates, 3600);
 *
 * A value that is null cannot be told from a missing one by get(); use
 * has(), or do not cache null.
 *
 * Values and locks are kept apart in the store, under "{prefix}value:"
 * and "{prefix}lock:", so that clear() can remove the one and leave the
 * other, and leave every other prefix's entries too.
 */
final readonly class Cache implements CacheContract
{
    /**
     * What a value's key and a lock's key start with, after the prefix.
     * A key cannot contain a colon, so neither can be taken for the other.
     */
    private const VALUES = 'value:';
    private const LOCKS = 'lock:';

    /**
     * Under a value's key while flexible() need not make it again. It is
     * among the values, so clear() takes it too, and holds a colon, so no
     * caller's key is the same.
     */
    private const FRESH = self::VALUES . 'fresh:';

    /**
     * Seconds one caller may take to refresh a value before another may try.
     */
    private const REFRESH = 300;

    /**
     * @param string $prefix Put before every key, to keep two applications apart in one store.
     * @param int|null $ttl Seconds an entry lives when no time to live is given; forever when null.
     * @param ClockInterface|null $clock Tells whether an entry has expired; the real time when left out.
     */
    public function __construct(
        private Store $store,
        private string $prefix = '',
        private ?int $ttl = null,
        private ?ClockInterface $clock = null,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->store->get($this->key($key), $this->now());
        return $entry === null ? $default : unserialize($entry);
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        $now = $this->now();
        $expiresAt = $this->expiresAt($ttl, $now);
        if ($expiresAt !== null && $expiresAt <= $now) {
            // PSR-16: a time to live of nothing or less removes the entry.
            $this->store->delete($this->key($key));
            return true;
        }
        $key = $this->key($key);
        if ($this->store instanceof ArrayStore) {
            $this->store->pruneIfDue($now);
        }
        $this->store->set($key, serialize($value), $expiresAt);
        return true;
    }

    public function take(string $key, mixed $default = null): mixed
    {
        $entry = $this->store->take($this->key($key), $this->now());
        return $entry === null ? $default : unserialize($entry);
    }

    public function add(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        $now = $this->now();
        $expiresAt = $this->expiresAt($ttl, $now);
        if ($expiresAt !== null && $expiresAt <= $now) {
            return false;
        }
        return $this->store->add($this->key($key), serialize($value), $expiresAt, $now);
    }

    public function increment(string $key, int $by = 1, int|\DateInterval|null $ttl = null): int
    {
        $now = $this->now();
        return $this->store->increment($this->key($key), $by, $this->expiresAt($ttl, $now), $now);
    }

    public function lock(string $key, int|\DateInterval $ttl): ?LockContract
    {
        $key = $this->key($key, self::LOCKS);
        $now = $this->now();
        $expiresAt = $this->lockExpiresAt($ttl, $now);
        $token = bin2hex(random_bytes(16));
        if (!$this->store->add($key, $token, $expiresAt, $now)) {
            return null;
        }
        return new Lock($this->store, $key, $token, $this->now(...), $this->lockExpiresAt(...));
    }

    public function remember(string $key, int|\DateInterval|null $ttl, \Closure $make): mixed
    {
        $entry = $this->store->get($this->key($key), $this->now());
        if ($entry !== null) {
            return unserialize($entry);
        }
        $value = $make();
        $this->set($key, $value, $ttl);
        return $value;
    }

    public function flexible(string $key, int $fresh, int $keep, \Closure $make): mixed
    {
        if ($fresh < 1 || $keep <= $fresh) {
            throw new \InvalidArgumentException(
                "A flexible value is fresh for at least a second and kept for longer than that, not {$fresh} and {$keep} seconds.",
            );
        }
        $entry = $this->store->get($this->key($key), $this->now());
        if ($entry === null) {
            return $this->renew($key, $fresh, $keep, $make);
        }
        if ($this->store->get($this->key($key, self::FRESH), $this->now()) === null) {
            $this->refresh($key, $fresh, $keep, $make);
        }
        return unserialize($entry);
    }

    public function expire(string $key): void
    {
        $this->store->delete($this->key($key, self::FRESH));
    }

    /**
     * Has the aged value made again, by one caller of all that find it aged.
     */
    private function refresh(string $key, int $fresh, int $keep, \Closure $make): void
    {
        $lock = $this->lock("flexible.{$key}", self::REFRESH);
        if ($lock === null) {
            return;
        }
        $work = function () use ($key, $fresh, $keep, $make, $lock): void {
            try {
                // Whoever held the lock before may have made it since this caller looked.
                if ($this->store->get($this->key($key, self::FRESH), $this->now()) === null) {
                    $this->renew($key, $fresh, $keep, $make);
                }
            } finally {
                $lock->release();
            }
        };
        if (\Fiber::getCurrent() === null) {
            $work();
            return;
        }
        $loop = EventLoop::current();
        Task::spawn($loop, $work)->onComplete(static function (Task $task) use ($loop): void {
            // Thrown from the loop, a failure reaches the worker's log.
            $loop->defer(static fn(): mixed => $task->result());
        });
    }

    private function renew(string $key, int $fresh, int $keep, \Closure $make): mixed
    {
        $value = $make();
        $this->set($key, $value, $keep);
        $now = $this->now();
        $this->store->set($this->key($key, self::FRESH), '1', $now + $fresh);
        return $value;
    }

    public function delete(string $key): bool
    {
        $this->store->delete($this->key($key));
        return true;
    }

    public function clear(): bool
    {
        $this->store->clear($this->prefix . self::VALUES);
        return true;
    }

    public function clearLocks(): void
    {
        $this->store->clear($this->prefix . self::LOCKS);
    }

    public function has(string $key): bool
    {
        return $this->store->get($this->key($key), $this->now()) !== null;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }
        return $values;
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            // A key made of digits arrives from an array as an integer.
            $this->set((string) $key, $value, $ttl);
        }
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }
        return true;
    }

    private function key(mixed $key, string $namespace = self::VALUES): string
    {
        if (!is_string($key) || $key === '' || strpbrk($key, '{}()/\\@:') !== false) {
            $shown = is_string($key) ? "\"{$key}\"" : get_debug_type($key);
            throw new InvalidKey(
                "{$shown} cannot be a cache key. A key is text that is not empty and has none of {}()/\\@: in it; separate its parts with a dot or a dash.",
            );
        }
        return $this->prefix . $namespace . $key;
    }

    /**
     * When a lock taken or refreshed now runs out, which must be later than now.
     */
    private function lockExpiresAt(int|\DateInterval $ttl, int $now): int
    {
        $expiresAt = $this->expiresAt($ttl, $now);
        if ($expiresAt === null || $expiresAt <= $now) {
            throw new \InvalidArgumentException(
                'A cache lock needs a positive time to live. Give seconds or a DateInterval that expires in the future.',
            );
        }
        return $expiresAt;
    }

    private function expiresAt(int|\DateInterval|null $ttl, int $now): ?int
    {
        $ttl ??= $this->ttl;
        if ($ttl === null) {
            return null;
        }
        if ($ttl instanceof \DateInterval) {
            // Past a hundred million of any part, PHP's date arithmetic wraps round without a word.
            if (
                max(abs($ttl->y), abs($ttl->m), abs($ttl->d), abs($ttl->h), abs($ttl->i), abs($ttl->s), abs($ttl->f))
                <= 100_000_000
            ) {
                return new \DateTimeImmutable('@' . $now)->add($ttl)->getTimestamp();
            }
        } else {
            $expiresAt = $now + $ttl;
            if (is_int($expiresAt)) {
                return $expiresAt;
            }
        }
        throw new \InvalidArgumentException(
            'A cache time to live is too long. Its expiry must fit between Unix timestamps '
            . PHP_INT_MIN
            . ' and '
            . PHP_INT_MAX
            . '. Give fewer seconds or a shorter DateInterval.',
        );
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
