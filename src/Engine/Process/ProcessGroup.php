<?php

declare(strict_types=1);

namespace Crab\Engine\Process;

/**
 * Starts a command in a process group of its own, so that signalling the
 * group stops everything the command started. Linux has the `setsid`
 * program; macOS has none, but always has perl, which can do the same.
 *
 * Subprocess and Process use it; a caller may ask whether groups are possible.
 * What has left the group is found by descent instead; see descendants().
 */
final class ProcessGroup
{
    /**
     * Perl's setsid: a new session and group led by this process, then the
     * command in its place, with the same process id. Run by itself, as
     * proc_open starts it, it never leads a group already.
     */
    public const string PERL = 'use POSIX (); POSIX::setsid(); exec { $ARGV[0] } @ARGV or die "$ARGV[0]: $!\n";';

    /** @var list<string>|false|null */
    private static array|false|null $prefix = null;

    /**
     * The command run so, or null where a group cannot be made or signalled.
     *
     * @param list<string> $command
     * @return list<string>|null
     */
    public static function wrap(array $command): ?array
    {
        $prefix = self::$prefix ??= self::find();
        return $prefix === false ? null : [...$prefix, ...$command];
    }

    /**
     * @return list<string>|false
     */
    private static function find(): array|false
    {
        if (!function_exists('posix_kill')) {
            return false;
        }
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $path) {
            if (is_executable($path)) {
                return [$path, '--'];
            }
        }
        if (is_executable('/usr/bin/perl')) {
            return ['/usr/bin/perl', '-e', self::PERL, '--'];
        }
        return false;
    }

    /**
     * Descendants sampled at shutdown, deepest first so their parents
     * cannot exit before they receive TERM. Nothing is kept for later.
     *
     * @return list<int>
     */
    public static function descendants(int $pid): array
    {
        $children = [];
        if (PHP_OS_FAMILY === 'Linux') {
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
                $stat = @file_get_contents($file);
                $end = $stat === false ? false : strrpos($stat, ')');
                if ($end === false) {
                    continue;
                }
                // The command name may itself contain spaces or parentheses.
                $fields = explode(' ', trim(substr($stat, $end + 2)));
                if (isset($fields[1])) {
                    $children[(int) $fields[1]][] = (int) basename(dirname($file));
                }
            }
        } elseif (function_exists('exec')) {
            @exec('ps -axo pid=,ppid= 2>/dev/null', $lines, $status);
            if ($status === 0) {
                foreach ($lines as $line) {
                    $fields = preg_split('/\s+/', trim($line));
                    if (count($fields) === 2) {
                        $children[(int) $fields[1]][] = (int) $fields[0];
                    }
                }
            }
        }
        $descendants = $children[$pid] ?? [];
        // Walking breadth first and reversing puts every child before its parent.
        for ($index = 0; $index < count($descendants); ++$index) {
            array_push($descendants, ...$children[$descendants[$index]] ?? []);
        }
        return array_reverse($descendants);
    }

    /**
     * Ends every process under this one, at once and whatever group it is
     * in. They are all halted first, looking again until none is new: one
     * that forks while the others are being ended would leave a child that
     * nobody finds any more, with every file and socket it was given.
     */
    public static function endDescendants(int $pid): void
    {
        $halted = [];
        do {
            // Only those still there: the ps that lists them is a child too, new each time and gone by now.
            $new = array_filter(
                array_diff(self::descendants($pid), $halted),
                static fn(int $process): bool => posix_kill($process, SIGSTOP),
            );
            $halted = [...$halted, ...$new];
        } while ($new !== []);
        foreach ($halted as $process) {
            posix_kill($process, SIGKILL);
        }
    }
}
