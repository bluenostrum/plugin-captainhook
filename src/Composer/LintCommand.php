<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Composer\Util\Platform;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * composer lint: parallel-lint over every autoload path and conventional directory of the project,
 * without Xdebug.
 */
#[AsCommand(
    name: 'lint',
    description: 'Checks the syntax of every PHP file in the project paths with parallel-lint',
)]
final class LintCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $paths = $context->project->lintPaths();

        if ($paths === []) {
            $this->getIO()->write('Nothing to lint: the project declares no path that exists.');

            return 0;
        }

        Platform::putEnv('XDEBUG_MODE', 'off');

        return $this->tool($context, 'parallel-lint', 'php-parallel-lint/php-parallel-lint', $paths);
    }
}
