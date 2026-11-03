<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Bluenostrum\CaptainHook\Stamp;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * composer pre-push: the project's pre-push commands one after another, or verify, skipped when no
 * watched path changed since its last pass.
 */
#[AsCommand(
    name: 'pre-push',
    description: 'Runs the pre-push commands, or verify, unless no watched path changed since its last pass',
)]
final class PrePushCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $runner = Runner::fromEnvironment();

        $commands = $context->pipelines->prePush();

        return new Stamp($context->project->root, $runner)->run(
            'pre-push',
            $context->pipelines->watch(),
            fn (): int => $commands === null
                ? ($this->doctor($context) ? $runner->parallel($context->pipelines->verify()) : 1)
                : $runner->serial($commands),
        );
    }
}
