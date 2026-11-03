<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * composer doctor: fails, naming each problem with its fix, when the project leaves the shared
 * hooks, plugins, commands, files or layout.
 */
#[AsCommand(
    name: 'doctor',
    description: 'Names each way the project leaves the shared standard, with the fix',
)]
final class DoctorCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        return $this->doctor($context) ? 0 : 1;
    }
}
