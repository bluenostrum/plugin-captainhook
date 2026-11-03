<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Runner;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

use function is_file;
use function sprintf;

use const PHP_BINARY;

/**
 * composer coverage: PHPUnit on phpunit.xml.dist with an HTML coverage report under var/coverage,
 * on the configured test suite, with Xdebug in coverage mode.
 */
#[AsCommand(
    name: 'coverage',
    description: 'Runs PHPUnit with an HTML coverage report under var/coverage',
)]
final class CoverageCommand extends PipelineCommand
{
    #[Override]
    protected function perform(Context $context, InputInterface $input): int
    {
        $phpunit = $context->tool('phpunit');

        if (! is_file($phpunit)) {
            $this->getIO()->writeError(
                sprintf('<error>%s is missing: composer require --dev phpunit/phpunit.</error>', $phpunit),
            );

            return 1;
        }

        $arguments = [PHP_BINARY, '-d', 'memory_limit=2G', $phpunit, '--configuration', 'phpunit.xml.dist'];

        if ($context->settings->testsuite !== null) {
            $arguments[] = '--testsuite=' . $context->settings->testsuite;
        }

        return Runner::passthrough([...$arguments, '--coverage-html', 'var/coverage'], ['XDEBUG_MODE' => 'coverage']);
    }
}
