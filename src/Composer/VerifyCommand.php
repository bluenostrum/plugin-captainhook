<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * composer verify: doctor, then every verify command at once; a line per tool, the log of each that
 * failed and a summary line (VERIFY_VERBOSE=1 prints every log).
 */
#[AsCommand(
    name: 'verify',
    description: 'Runs doctor, then every verify command at once, and reports what failed',
)]
final class VerifyCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        if (! $this->doctor($context)) {
            return 1;
        }

        return Runner::fromEnvironment()->parallel($context->pipelines->verify());
    }
}
