<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * composer phpunit: PHPUnit on phpunit.xml.dist without coverage, on the test suite
 * extra.bluenostrum.phpunit.testsuite names when the project sets one; --fail-on-skipped makes a
 * skipped test fail the run, for a pipeline that provides what the tests otherwise skip for.
 */
#[AsCommand(
    name: 'phpunit',
    description: 'Runs PHPUnit on phpunit.xml.dist, on the configured test suite',
)]
final class PhpunitCommand extends PipelineCommand
{
    #[Override]
    protected function configure(): void
    {
        $this->addOption('fail-on-skipped', null, InputOption::VALUE_NONE, 'Fail the run when a test is skipped');
    }

    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $arguments = ['--configuration', 'phpunit.xml.dist', '--no-coverage'];

        if ($context->settings->testsuite !== null) {
            $arguments[] = '--testsuite=' . $context->settings->testsuite;
        }

        if ($input->getOption('fail-on-skipped') === true) {
            $arguments[] = '--fail-on-skipped';
        }

        return $this->tool($context, 'phpunit', 'phpunit/phpunit', $arguments, ['XDEBUG_MODE' => 'off']);
    }
}
