<?php

declare(strict_types=1);

namespace Crab\Engine\Process;

use Crab\Engine\FailureReporter;
use Crab\Engine\Network\Listener;
use Crab\Engine\Runtime;

/**
 * A server process as its Keeper started it: listening on the socket the
 * keeper holds, and reporting to the keeper when it accepts connections.
 *
 *     $generation = Generation::inherit();
 *     $runtime = new Runtime();
 *     $runtime->group('web')->listen($address, $handler, socket: $generation->socket);
 *     $generation->attach($runtime);
 *     $runtime->run();
 */
final class Generation
{
    /**
     * @param resource $socket The listening socket passed on by the keeper.
     * @param resource|null $report Where the keeper is told how the start went.
     */
    private function __construct(
        public readonly mixed $socket,
        private mixed $report,
    ) {}

    /**
     * Takes up what the keeper passed to this process. Fails in a process
     * that no keeper started.
     */
    public static function inherit(): self
    {
        $socket = Listener::inherited(Keeper::SOCKET);
        $report = @fopen('php://fd/' . Keeper::REPORT, 'wb');
        if ($report === false) {
            throw new \RuntimeException('This process was not started by a keeper: it has nowhere to report to.');
        }
        return new self($socket, $report);
    }

    /**
     * Makes the runtime tell the keeper when it is ready, and stop when
     * the keeper has gone: a server no keeper knows of could be neither
     * reloaded nor stopped.
     *
     * Every process under this one has the listening socket too, so the
     * address stays taken until the last of them has ended. Where whatever
     * started the keeper starts it again at once, $yield ends them all a
     * second after the keeper has gone, whatever they still have in hand.
     */
    public function attach(Runtime $runtime, bool $yield = false): void
    {
        $runtime->onSignal(SIGQUIT, $runtime->force(...));
        $keeper = posix_getppid();
        $lost = false;
        $runtime->onReady(function () use (&$lost): void {
            // A keeper that went before this process asked for its id is noticed by its silence.
            $lost = !$this->tell(true, (string) getmypid());
        });
        $since = null;
        $runtime->onTurn(static function () use ($runtime, $keeper, $yield, &$lost, &$since): void {
            if ($since === null) {
                if (!$lost && posix_getppid() === $keeper) {
                    return;
                }
                $since = hrtime(true);
                $runtime->stop();
                // Not with echo: a process manager closes the pipe it read when the keeper dies,
                // and PHP ends a process whose standard output is gone, here before its workers.
                @file_put_contents(
                    'php://stderr',
                    date('c') . ' The keeper, pid ' . $keeper . ", has gone; stopping.\n",
                );
            } elseif ($yield && (hrtime(true) - $since) > 1_000_000_000) {
                ProcessGroup::endDescendants((int) getmypid());
            }
        });
    }

    /**
     * Has the keeper hear what fails while this process and its workers
     * start, so that whoever asked for it is told the cause and not only
     * that it did not start. For a keeper that has no log to read it in.
     */
    public function tellFailures(): void
    {
        FailureReporter::observeWith(function (string $what, ?\Throwable $error): void {
            $line = '[Crab] ' . $what . ($error === null ? '' : ': ' . FailureReporter::describe($error));
            $line = (string) strtok($line, "\n");
            $this->write(null, strlen($line) > 400 ? substr($line, 0, 400) . '...' : $line);
        });
    }

    /**
     * Tells the keeper this process could not start. After it has said it
     * was ready, nothing is told.
     *
     * @return bool Whether the keeper was told.
     */
    public function fail(string $message): bool
    {
        return $this->tell(false, $message);
    }

    private function tell(bool $started, string $message): bool
    {
        $told = $this->write($started, $message);
        if (is_resource($this->report)) {
            fclose($this->report);
        }
        $this->report = null;
        return $told;
    }

    /**
     * @param bool|null $started Whether this process started; null for what failed on the way.
     */
    private function write(?bool $started, string $message): bool
    {
        if (!is_resource($this->report)) {
            return false;
        }
        $line = json_encode([$started, $message], JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        return @fwrite($this->report, $line) === strlen($line);
    }
}
