<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Composer\Util\ProcessExecutor;
use Override;

use function is_string;

/**
 * Runs what a command hands executeTty() without a terminal, keeping its output and then its error
 * output, so a test running the command in process reads what the steps run straight through
 * printed.
 */
final class CapturingExecutor extends ProcessExecutor
{
    public string $output = '';

    /** @param string|non-empty-list<string> $command */
    #[Override]
    public function executeTty($command, string|null $cwd = null): int
    {
        $output = '';

        $status = $this->execute($command, $output, $cwd);

        $this->output .= (is_string($output) ? $output : '') . $this->getErrorOutput();

        return $status;
    }
}
