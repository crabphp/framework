<?php

declare(strict_types=1);

namespace Crab\Contracts\Async;

/**
 * What Async::timeout() throws when its work ran past the time it was
 * given. The work itself was told by its cancellation, whose waits threw
 * a CancelledException with this as its previous exception.
 */
final class TimedOut extends \RuntimeException
{
    public function __construct(
        public readonly float $seconds,
    ) {
        parent::__construct(
            "The work ran past its timeout of {$seconds} " . ($seconds === 1.0 ? 'second.' : 'seconds.'),
        );
    }
}
