<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/** composer psalm: Psalm on the project's psalm.xml, which doctor holds to the shared settings. */
#[AsCommand(
    name: 'psalm',
    description: 'Runs Psalm on psalm.xml',
)]
final class PsalmCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        return $this->tool($context, 'psalm', 'vimeo/psalm', ['--config', 'psalm.xml'], ['XDEBUG_MODE' => 'off']);
    }
}
