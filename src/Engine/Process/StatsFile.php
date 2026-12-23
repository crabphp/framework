<?php

declare(strict_types=1);

namespace Crab\Engine\Process;

/**
 * Where a running server says how it is doing: one JSON file for each
 * server, named after the process that runs it and written by that
 * process about once a second, so that a command run beside it can show
 * its workers and what they have counted. The file is replaced in one
 * step, so a reader never sees it half written, and removed when the
 * server stops.
 *
 * Where the system has /dev/shm the file itself is kept there, in memory,
 * and the directory holds a link to it, made once: a server with nothing
 * to do then writes nothing to disk. Elsewhere the file is in the
 * directory. Readers go through the directory either way.
 *
 *     {"pid": 4120, "identity": "…", "started": 1761300000.5, "updated": 1761300042.1,
 *      "about": {…}, "state": "running",
 *      "workers": [{"group": "http", "index": 0, "pid": 4121, "state": "ready", "started": …,
 *                   "restarts": 0, "recycles": 1, "recycled": "memory", "reported": …,
 *                   "connections": 3, "tasks": 0,
 *                   "memory": 4194304, "counts": {"requests": 1200}}]}
 */
final class StatsFile
{
    private const MEMORY = '/dev/shm';

    public readonly string $path;

    /** The file in memory that $path links to, or null when $path is the file. */
    private ?string $target = null;
    private bool $placed = false;
    private ?string $identity = null;
    private float $started;

    /**
     * @param array<string, mixed> $about What the server is, as whoever starts it describes it: an address, a mode.
     */
    public function __construct(
        public readonly string $directory,
        private readonly array $about = [],
    ) {
        $this->path = rtrim($directory, '/') . '/' . getmypid() . '.json';
        $this->started = microtime(true);
    }

    /**
     * Replaces the file with the server as it is now. A file that cannot be
     * written is left as it was: what a server says of itself never stops it.
     *
     * @param string $state starting, running, reloading or stopping.
     * @param list<array<string, mixed>> $workers Each as worker() makes it.
     */
    public function write(string $state, array $workers): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return;
        }
        $this->place();
        $this->identity ??= PidFile::identity((int) getmypid()) ?? '';
        $json = json_encode(
            [
                'pid' => getmypid(),
                'identity' => $this->identity,
                'started' => $this->started,
                'updated' => microtime(true),
                'about' => (object) $this->about,
                'state' => $state,
                'workers' => $workers,
            ],
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
        $file = $this->target ?? $this->path;
        $temporary = $file . '.tmp';
        if (@file_put_contents($temporary, $json . "\n") === false || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }

    public function remove(): void
    {
        self::discard($this->path);
        if ($this->target !== null) {
            // The link may have been removed by someone else.
            @unlink($this->target);
            @rmdir(dirname($this->target));
        }
    }

    /**
     * Puts the file in memory and links to it, or settles for the
     * directory. Done again when either end has gone: systemd empties
     * /dev/shm of a user's files when they log out, and a deploy may
     * clear storage.
     */
    private function place(): void
    {
        clearstatcache();
        if ($this->placed && ($this->target === null || is_link($this->path) && is_dir(dirname($this->target)))) {
            return;
        }
        $this->remove();
        $this->placed = true;
        $this->target = null;
        // Everyone may write to /dev/shm, so the name cannot be guessed and
        // the folder is only this user's to write in.
        $folder = self::MEMORY . '/crab-stats-' . bin2hex(random_bytes(8));
        if (!@is_dir(self::MEMORY) || !@mkdir($folder, 0o755)) {
            return;
        }
        $target = $folder . '/' . basename($this->path);
        if (!@symlink($target, $this->path)) {
            @rmdir($folder);
            return;
        }
        $this->target = $target;
    }

    /**
     * Removes a stats file, and what it links to in memory.
     */
    private static function discard(string $file): void
    {
        $target = is_link($file) ? (string) @readlink($file) : '';
        if (str_starts_with($target, self::MEMORY . '/crab-stats-')) {
            @unlink($target);
            @unlink($target . '.tmp');
            @rmdir(dirname($target));
        }
        @unlink($file);
    }

    /**
     * One worker for write(), from what the worker reported of itself.
     *
     * @param array<string, mixed> $stats What Worker::stats() gave, or [] before its first report.
     * @param string $state starting, ready, retiring, restarting or stopped.
     * @param int $recycles How many times the slot's worker was replaced because it asked to be, by its limits.
     * @param string|null $recycled Why it last asked: "requests", "memory" or what Worker::recycle() was told.
     * @return array<string, mixed>
     */
    public static function worker(
        string $group,
        int $index,
        ?int $pid,
        string $state,
        array $stats = [],
        int $restarts = 0,
        ?float $reported = null,
        int $recycles = 0,
        ?string $recycled = null,
    ): array {
        return [
            'group' => $group,
            'index' => $index,
            'pid' => $pid,
            'state' => $state,
            'started' => $stats['started'] ?? null,
            'restarts' => $restarts,
            'recycles' => $recycles,
            'recycled' => $recycled,
            'reported' => $reported,
            'connections' => $stats['connections'] ?? 0,
            'tasks' => $stats['tasks'] ?? 0,
            'memory' => $stats['memoryBytes'] ?? 0,
            'counts' => (object) ($stats['counts'] ?? []),
        ];
    }

    /**
     * The servers running now, from the files in a directory, oldest
     * first. A file whose process has gone, or whose id now belongs to
     * another process, is left from a server that was killed and is
     * removed.
     *
     * @return list<array<string, mixed>>
     */
    public static function read(string $directory): array
    {
        $servers = [];
        foreach (glob(rtrim($directory, '/') . '/*.json') ?: [] as $file) {
            $server = json_decode((string) @file_get_contents($file), true);
            $pid = (int) basename($file, '.json');
            if (!is_array($server) || ($server['pid'] ?? null) !== $pid) {
                // A restart of the machine empties /dev/shm but leaves the link.
                if (is_link($file) && !PidFile::running($pid)) {
                    self::discard($file);
                }
                continue;
            }
            $running = PidFile::running($pid);
            $identity = $running ? PidFile::identity($pid) : null;
            $recorded = $server['identity'] ?? '';
            if (!$running || $identity !== null && $recorded !== '' && $identity !== $recorded) {
                self::discard($file);
                continue;
            }
            $servers[] = $server;
        }
        usort($servers, static fn(array $a, array $b): int => $a['started'] <=> $b['started']);
        return $servers;
    }
}
