<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Bluenostrum\CaptainHook\Stamp;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/** composer pre-commit: verify, skipped when no watched path changed since its last pass. */
#[AsCommand(
    name: 'pre-commit',
    description: 'Runs verify, unless no watched path changed since its last pass',
)]
final class PreCommitCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $runner = Runner::fromEnvironment();

        return new Stamp($context->project->root, $runner)->run(
            'pre-commit',
            $context->pipelines->watch(),
            fn (): int => $this->doctor($context) ? $runner->parallel($context->pipelines->verify()) : 1,
        );
    }
}
