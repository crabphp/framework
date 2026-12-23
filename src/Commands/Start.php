<?php

declare(strict_types=1);

namespace Crab\Commands;

use Crab\App;
use Crab\Contracts\Console\Command;
use Crab\Contracts\Console\Input;
use Crab\Contracts\Console\Output;
use Crab\Server;

final readonly class Start implements Command
{
    public function __construct(
        private App $app,
    ) {}

    public function description(): string
    {
        return <<<'TEXT'
            Start the application's server, for production

            Options:
              --address=tcp://127.0.0.1:8080   Where to listen; default from "server.address"
              --port=8081                      Listen on this port, at the host of "server.address"
              --workers=1                      Worker processes; default from "server.workers"
              --single                         Serve in this process, without pcntl and posix
              --daemon, -d                     Serve in the background and return once it is up

            For production: nothing is watched. While developing, `dev` restarts the
            server when a file is saved. SIGINT or SIGTERM stops it gracefully, and
            `reload` gives it new code, in the foreground or the background.
            TEXT;
    }

    public function handle(Input $input, Output $output): int
    {
        self::requireValues($input, ['address', 'port', 'workers']);
        if ($input->option('watch') !== null || $input->flag('no-watch')) {
            $output->error('`start` does not watch files; `dev` restarts the server when a file is saved.');
            return 1;
        }
        $server = new Server($this->app);
        $address = self::address($this->app, $input);
        $single = $input->flag('single');
        $workers = self::workers($this->app, $input);
        // Before anything starts, in the foreground or the background, so that what is wrong is said here.
        $this->app->config->check();
        if ($single) {
            $workers = 1;
        }
        $daemon = $input->flag('daemon') || $input->flag('d');

        if ($input->flag('generation')) {
            // How a server's keeper starts the server proper; see Server::start() and keep().
            $server->generation(
                self::typedAddress($input) ? $address : null,
                $workers,
                held: $input->flag('held'),
                foreground: $input->flag('foreground'),
            );
        }
        if ($daemon) {
            if ($single) {
                $output->error('--single serves in this process, so it cannot be combined with --daemon.');
                return 1;
            }
            $running = $server->files()->occupant();
            if ($running !== null) {
                $output->error($server->taken($running));
                return 1;
            }
            try {
                $server->start($address, self::given($input, $address, $workers), Server::invocation('start'));
            } catch (\RuntimeException $error) {
                $output->error($error->getMessage());
                return 1;
            }
            self::announceBackground($output, $this->app, $address, $workers);
            return 0;
        }
        // `dev` starts it anew by itself, and one process has nobody to start another.
        $kept = !$single && !$input->flag('watch-report') && extension_loaded('pcntl') && extension_loaded('posix');
        $unkept = null;
        if ($kept) {
            $running = $server->files()->occupant();
            if ($running !== null) {
                $output->error($server->taken($running));
                return 1;
            }
            // Made here only to be looked at, so that what does not fit is said before anything starts.
            $unkept = $server->unkeepable($this->app->runtime($address, $workers));
        }
        if (!$input->flag('quiet')) {
            $this->announce($output, $address, $workers, $single);
            if ($unkept !== null) {
                $output->line("`reload` cannot reach this server, as {$unkept}; restart it for new code.");
            }
        }
        try {
            if ($kept && $unkept === null) {
                return $server->keep($address, self::given($input, $address, $workers), Server::invocation('start'));
            }
            $server->serve($address, $workers, $single);
        } catch (\RuntimeException $error) {
            if (!str_starts_with($error->getMessage(), 'Could not bind ')) {
                if (!$kept || $unkept !== null) {
                    throw $error;
                }
                $output->error($error->getMessage());
                return 1;
            }
            $output->error($error->getMessage() . '. Free the address or choose another port, such as --port=8081.');
            return 1;
        }
        return 0;
    }

    /**
     * What a developer wants to know when the server comes up: where to
     * open it, what runs with it, and how to stop it.
     */
    private function announce(Output $output, string $address, int $workers, bool $single = false): void
    {
        $output->line('Starting ' . self::name($this->app) . ' server on ' . Server::describe($address));
        if ($single) {
            $left = $this->app->left(single: true);
            if ($left !== []) {
                // One process has room for HTTP alone.
                $output->line('  --single serves HTTP alone; not started: ' . implode(', ', $left));
            }
        } else {
            self::announceServers($output, $this->app, $address, $workers);
        }
        $output->line('Press Ctrl+C to stop');
    }

    /**
     * For a server that was put in the background: it is up, where, and
     * what runs with it. `status`, `reload` and `stop` say the rest when asked.
     */
    public static function announceBackground(Output $output, App $app, string $address, int $workers = 1): void
    {
        $output->line(self::name($app) . ' server running on ' . Server::describe($address));
        self::announceServers($output, $app, $address, $workers);
    }

    /**
     * The servers running under this one, each by its id: "http", then
     * those the plugins registered, such as "queue" and "schedule".
     * Nothing is drawn for a server that runs HTTP alone.
     */
    private static function announceServers(Output $output, App $app, string $address, int $workers): void
    {
        $servers = $app->servers;
        $left = $app->left();
        if ($left !== []) {
            // Work that nobody does is easily forgotten.
            $output->line();
            $output->line('  HTTP ALONE, as server.alone is set. NOT STARTED: ' . implode(', ', $left));
            $output->line();
        }
        $with = $app->with();
        if ($with === []) {
            return;
        }
        $rows = [['Server', 'Workers', 'Runs'], ['http', (string) $workers, Server::describe($address)]];
        foreach ($with as $id) {
            $groups = $app->alongside([$id]);
            if ($groups === []) {
                // Registered, with nothing to run in this setup, such as crabphp/actors' server on the local carrier.
                continue;
            }
            $runs = $servers->label($id);
            if ($servers->kind($id) === 'groups' && count($groups) > 1) {
                // Which groups of workers it brought: "queue:mail" is "mail".
                $runs .=
                    ($runs === '' ? '' : ': ')
                    . implode(', ', array_map(
                        static fn($group): string => (
                            preg_replace('/^[^:]+:/', '', $group->group) . ' x' . $group->workers
                        ),
                        $groups,
                    ));
            }
            $rows[] = [$id, (string) array_sum(array_map(static fn($group): int => $group->workers, $groups)), $runs];
        }
        $output->line();
        $output->table(self::ruled($rows), '  ');
        $output->line();
    }

    /**
     * The rows with a rule under the heading, as wide as each column.
     *
     * @param list<list<string>> $rows
     * @return list<list<string>>
     * @internal Shared by the server commands.
     */
    public static function ruled(array $rows): array
    {
        $rule = [];
        foreach ($rows[0] as $column => $heading) {
            $rule[] = str_repeat('-', max(array_map(static fn(array $row): int => strlen($row[$column]), $rows)));
        }
        array_splice($rows, 1, 0, [$rule]);
        return $rows;
    }

    private static function name(App $app): string
    {
        return (string) $app->config->get('app.name');
    }

    /**
     * Diagnose omitted values before another option or argument can obscure them.
     *
     * @param list<string> $options
     * @internal Shared by the server commands.
     */
    public static function requireValues(Input $input, array $options): void
    {
        foreach ($options as $option) {
            $input->value($option);
        }
    }

    /**
     * Refuses a typed --address, --port or --workers of the wrong form before the
     * running server's state is read.
     *
     * @internal Shared by the server commands.
     */
    public static function checkTyped(App $app, Input $input): void
    {
        if ($input->option('address') !== null || $input->option('port') !== null) {
            self::address($app, $input);
        }
        if ($input->option('workers') !== null) {
            self::workers($app, $input);
        }
    }

    /**
     * The options typed on this command line, as the server keeps them for a
     * reload or restart, merged over those it was started with.
     *
     * @param array{address?: string, workers?: string} $kept
     * @return array{address?: string, workers?: int}
     * @internal Shared by the server commands.
     */
    public static function given(Input $input, string $address, int $workers, array $kept = []): array
    {
        $given = [];
        if (self::typedAddress($input) || isset($kept['address'])) {
            $given['address'] = $address;
        }
        if (is_string($input->option('workers')) || isset($kept['workers'])) {
            $given['workers'] = $workers;
        }
        return $given;
    }

    /**
     * Whether where to listen was typed, as --address or --port.
     */
    private static function typedAddress(Input $input): bool
    {
        return is_string($input->option('address')) || is_string($input->option('port'));
    }

    /**
     * Where to listen: the option, else what the running server was started
     * with ($kept), else the configuration. --port replaces only the port of
     * that address, so the host stays what it was: 127.0.0.1 by default.
     */
    public static function address(App $app, Input $input, ?string $kept = null): string
    {
        $typed = $input->value('address', 'tcp://127.0.0.1:8080');
        $port = $input->value('port', '8081');
        if ($typed !== null && $port !== null) {
            throw new \InvalidArgumentException(
                '--address and --port both say where to listen; give one, such as --port=8081 or --address=tcp://127.0.0.1:8081.',
            );
        }
        if ($port !== null && (preg_match('/^[0-9]{1,5}$/D', $port) !== 1 || (int) $port > 65_535)) {
            throw new \InvalidArgumentException('--port must be a whole number from 0 to 65535; use --port=8081.');
        }
        $address = $typed ?? $kept ?? $app->config->get('server.address');
        $parts = [];
        $valid =
            is_string($address) && preg_match('~^tcp://(\[[^\]]+\]|[^:/?#\s]+):([0-9]+)$~D', $address, $parts) === 1;
        if ($valid) {
            $host = $parts[1];
            $valid =
                (int) $parts[2] <= 65_535
                && (
                    str_starts_with($host, '[')
                        ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                        : filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
                );
        }
        if (!$valid) {
            throw new \InvalidArgumentException(
                '--address (server.address) must be tcp://host:port, with a port from 0 to 65535; use --address=tcp://127.0.0.1:8080.',
            );
        }
        if ($port !== null) {
            return 'tcp://' . $parts[1] . ':' . (int) $port;
        }
        return $address;
    }

    /**
     * How many workers: the option, else what the running server was started
     * with ($kept), else the configuration.
     */
    public static function workers(App $app, Input $input, ?string $kept = null): int
    {
        $workers = $input->value('workers', '4');
        $workers ??= $kept ?? $app->config->get('server.workers');
        if (
            !is_int($workers) && (!is_string($workers) || preg_match('/^[1-9][0-9]*$/D', $workers) !== 1)
            || filter_var($workers, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
        ) {
            throw new \InvalidArgumentException(
                '--workers (server.workers) must be a positive whole number within PHP\'s integer range; use --workers=4.',
            );
        }
        return (int) $workers;
    }
}
