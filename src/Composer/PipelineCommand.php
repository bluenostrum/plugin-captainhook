<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Composer;

use Bluenostrum\CaptainHook\Interrupted;
use Bluenostrum\CaptainHook\Runner;
use Composer\Command\BaseCommand;
use Override;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function is_file;
use function sprintf;

use const PHP_BINARY;

/**
 * A command of the package: builds the context from the project Composer runs in, stops with
 * exit 2 when the settings are malformed or there is no project, and runs, exiting 128 plus the
 * signal's number when a signal interrupts its parallel run. doctor() names the problems of the
 * project and prints them; a tool runs through tool().
 */
abstract class PipelineCommand extends BaseCommand
{
    /**
     * Prints each problem doctor finds on stderr, one per line; true when there is none.
     */
    protected function doctor(Context $context): bool
    {
        $problems = $context->doctor()->problems();

        foreach ($problems as $problem) {
            $this->getIO()->writeError($problem);
        }

        return $problems === [];
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $context = Context::of($this->requireComposer());
        } catch (RuntimeException $runtimeException) { // InvalidSettings among them
            $this->getIO()->writeError($runtimeException->getMessage());

            return Command::INVALID;
        }

        try {
            return $this->perform($context, $input);
        } catch (Interrupted $interrupted) {
            return $interrupted->getCode();
        }
    }

    abstract protected function perform(Context $context, InputInterface $input): int;

    /**
     * Runs a tool Composer installed, through PHP, with its output straight through; fails naming
     * the package to require when the tool is missing.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    protected function tool(Context $context, string $name, string $package, array $arguments, array $environment): int
    {
        $executable = $context->tool($name);

        if (is_file($executable)) {
            return Runner::passthrough([PHP_BINARY, $executable, ...$arguments], $environment);
        }

        $this->getIO()->writeError(
            sprintf('<error>%s is missing: composer require --dev %s.</error>', $executable, $package),
        );

        return 1;
    }
}
