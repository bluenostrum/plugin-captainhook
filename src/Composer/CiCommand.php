<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/** composer ci: doctor, then every ci command one after another, stopping at the first failure. */
#[AsCommand(
    name: 'ci',
    description: 'Runs doctor, then every ci command one after another, stopping at the first failure',
)]
final class CiCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        if (! $this->doctor($context)) {
            return 1;
        }

        return Runner::fromEnvironment()->serial($context->pipelines->ci());
    }
}
