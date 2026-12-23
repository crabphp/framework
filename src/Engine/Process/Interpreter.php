<?php

declare(strict_types=1);

namespace Crab\Engine\Process;

/**
 * How this PHP program is run again in a new process. Ordinarily that is
 * the PHP binary followed by the script. A self-contained executable, PHP
 * and the application in one file as static-php-cli's micro builds it, is
 * its own script: there is no PHP binary to name before it, and it takes
 * none of PHP's options, such as -r.
 */
final class Interpreter
{
    /**
     * Whether this program is a self-contained executable.
     */
    public static function selfContained(): bool
    {
        return PHP_SAPI === 'micro';
    }

    /**
     * What goes before the script on the command line: the PHP binary, or
     * nothing for a self-contained executable, whose script is itself.
     *
     * @return list<string>
     */
    public static function prefix(): array
    {
        return self::selfContained() ? [] : [PHP_BINARY];
    }

    /**
     * The options PHP itself was given before the script, as in
     * `php -d opcache.jit=tracing cua start`: the settings of this process,
     * which one started in its place is to have too. From /proc where the
     * system has it, otherwise from ps, which cannot tell a space inside an
     * option from one between two.
     *
     * @return list<string>
     */
    public static function options(): array
    {
        $script = $_SERVER['argv'][0] ?? null;
        if (self::selfContained() || !is_string($script)) {
            return [];
        }
        $line = @file_get_contents('/proc/self/cmdline');
        if (is_string($line) && $line !== '') {
            $words = explode("\0", rtrim($line, "\0"));
        } elseif (function_exists('exec')) {
            $words = explode(' ', trim((string) @exec('ps -ww -o command= -p ' . getmypid() . ' 2>/dev/null')));
        } else {
            return [];
        }
        $position = array_search($script, $words, true);
        return $position === false ? [] : array_slice($words, 1, max(0, $position - 1));
    }
}
