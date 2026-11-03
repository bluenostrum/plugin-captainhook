<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Composer\Command\BaseCommand;
use Composer\Plugin\Capability\CommandProvider;
use Override;

/** The commands the plugin provides. */
final class Commands implements CommandProvider
{
    /** @return list<BaseCommand> */
    #[Override]
    public function getCommands(): array
    {
        return [
            new VerifyCommand(),
            new CiCommand(),
            new PreCommitCommand(),
            new PrePushCommand(),
            new DoctorCommand(),
            new LintCommand(),
            new PsalmCommand(),
            new PhpunitCommand(),
            new CoverageCommand(),
            new FixCommand(),
        ];
    }
}
