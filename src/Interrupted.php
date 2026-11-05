<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use RuntimeException;

use function sprintf;

/**
 * A parallel run stopped by a signal. Its code is the status a shell reports for a process the
 * signal killed, 128 plus the signal's number, which the commands exit with.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Interrupted extends RuntimeException
{
    public function __construct(int $signal)
    {
        parent::__construct(sprintf('The run was stopped by signal %d.', $signal), 128 + $signal);
    }
}
