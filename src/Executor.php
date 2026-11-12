<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Composer\Util\ProcessExecutor;
use Override;

/**
 * Composer's process executor without Composer's process-timeout: a step of a pipeline, a mutation
 * run among them, takes as long as it takes.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Executor extends ProcessExecutor
{
    #[Override]
    public static function getTimeout(): int
    {
        return 0;
    }
}
