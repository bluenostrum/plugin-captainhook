<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * composer check: doctor, then every check command at once; a line per tool, the log of each that
 * failed and a summary line (CHECK_VERBOSE=1 prints every log).
 */
#[AsCommand(
    name: 'check',
    description: 'Runs doctor, then every check command at once, and reports what failed',
)]
final class CheckCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        if (! $this->doctor($context)) {
            return 1;
        }

        return Runner::fromEnvironment()->parallel($context->pipelines->check());
    }
}
