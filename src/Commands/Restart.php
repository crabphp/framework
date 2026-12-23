<?php

declare(strict_types=1);

namespace Crab\Commands;

use Crab\App;
use Crab\Contracts\Console\Command;
use Crab\Contracts\Console\Input;
use Crab\Contracts\Console\Output;
use Crab\Server;

final readonly class Restart implements Command
{
    public function __construct(
        private App $app,
    ) {}

    public function description(): string
    {
        return <<<'TEXT'
            Stop the server in the background and start it again

            Options:
              --address=tcp://127.0.0.1:8080   Where to listen; default as the server was started
              --port=8081                      Listen on this port, at the host the server was started with
              --workers=1                      Worker processes; default as the server was started
              --timeout=15                     Graceful wait in seconds; if omitted, read from the running server
              --force                          Cut requests and end every old server process now

            Connections are refused between the stop and the start. `reload` replaces
            the server without that gap. A server in the foreground is refused: what
            started it, such as Supervisor, is to restart it.
            TEXT;
    }

    public function handle(Input $input, Output $output): int
    {
        Start::requireValues($input, ['address', 'port', 'workers', 'timeout']);
        Start::checkTyped($this->app, $input);
        $seconds = Stop::timeout($input);
        $server = new Server($this->app);
        // As the server was started, but for what is typed now.
        $kept = $server->files()->given();
        $address = Start::address($this->app, $input, $kept['address'] ?? null);
        $workers = Start::workers($this->app, $input, $kept['workers'] ?? null);
        $this->app->config->check();
        $running = $server->files()->running();
        if ($running !== null && $server->files()->foreground($running)) {
            // Stopped here, it would be started again by its manager and by this command, both on one address.
            $output->error(
                "The server, pid {$running}, runs in the foreground, and was left as it is: only what started it can start it there again. Restart it with that, such as `supervisorctl restart` or `systemctl restart`, or give it new code with `reload`.",
            );
            return 1;
        }
        try {
            $old = $server->files()->stop($seconds, $input->flag('force'));
            if ($old !== null) {
                $output->line("Stopped the server, pid {$old}.");
            }
            $server->start($address, Start::given($input, $address, $workers, $kept), Server::invocation('restart'));
        } catch (\RuntimeException $error) {
            $output->error($error->getMessage());
            return 1;
        }
        Start::announceBackground($output, $this->app, $address, $workers);
        return 0;
    }
}
