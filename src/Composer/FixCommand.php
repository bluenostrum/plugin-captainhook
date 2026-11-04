<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Command;
use Bluenostrum\CaptainHook\Runner;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

use function array_key_exists;

/**
 * composer fix: rector --fix, then phpcs --fix, each when its plugin is installed, so the code is
 * rewritten and then formatted.
 */
#[AsCommand(
    name: 'fix',
    description: 'Rewrites the code with Rector, then formats it with phpcbf',
)]
final class FixCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $available = $context->plugins->verifyCommands();

        $commands = [];

        foreach (['rector', 'phpcs'] as $name) {
            if (! array_key_exists($name, $available)) {
                continue;
            }

            $commands[] = Command::composer($context->composer, $name, '--fix');
        }

        if ($commands === []) {
            $this->getIO()->write(
                'Nothing to fix: neither bluenostrum/plugin-rector nor bluenostrum/plugin-phpcs is installed.',
            );
        }

        // With nothing to run, the run passes.
        return Runner::fromEnvironment()->serial($commands);
    }
}
