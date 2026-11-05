<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Symfony\Component\Process\Process;

use function array_map;
use function count;
use function fwrite;
use function getenv;
use function implode;
use function sprintf;
use function stream_isatty;

use const STDERR;
use const STDOUT;

/**
 * Runs the steps of a pipeline: every one at once with its output captured, or one after another
 * with its output straight through.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Runner
{
    public const int GREEN = 32;

    public const int RED = 31;

    public function __construct(
        private bool $colour,
        private bool $verbose,
    ) {
    }

    /**
     * Colours when stdout is a terminal and NO_COLOR is unset or empty; prints every log under
     * VERIFY_VERBOSE=1.
     */
    public static function fromEnvironment(): self
    {
        return new self(
            stream_isatty(STDOUT) && (getenv('NO_COLOR') === false || getenv('NO_COLOR') === ''),
            getenv('VERIFY_VERBOSE') === '1',
        );
    }

    public function paint(int $colour, string $text): string
    {
        return $this->colour ? sprintf("\033[%dm%s\033[0m", $colour, $text) : $text;
    }

    /**
     * Runs every command at once, captures each one's output, and once all have finished prints a
     * line per command in the order given, headed by [ok] or [fail] with its duration, as the
     * runner collected it, followed by the log of each failed command, its last Run::TAIL bytes. A
     * last line counts the failures and names the tools. Returns 1 when any command failed. When
     * the run throws, every command still running is stopped.
     *
     * @param list<Command> $commands
     */
    public function parallel(array $commands): int
    {
        $runs = array_map(
            static fn (Command $command): Run => new Run($command, new Process($command->argv, timeout: null)),
            $commands,
        );

        try {
            foreach ($runs as $run) {
                $run->start();
            }

            foreach ($runs as $run) {
                $run->wait();
            }
        } finally {
            foreach ($runs as $run) {
                $run->stop();
            }
        }

        $failed = [];

        foreach ($runs as $run) {
            if ($run->passed()) {
                fwrite(STDOUT, sprintf(
                    "%s   %s (%ds)\n",
                    $this->paint(self::GREEN, '[ok]'),
                    $run->command->label,
                    $run->seconds(),
                ));

                if ($this->verbose) {
                    fwrite(STDOUT, $run->log);
                }

                continue;
            }

            fwrite(STDOUT, sprintf(
                "%s %s (%ds)\n",
                $this->paint(self::RED, '[fail]'),
                $run->command->label,
                $run->seconds(),
            ));

            fwrite(STDOUT, $run->log);

            $failed[] = $run->command->tool();
        }

        if ($failed === []) {
            fwrite(STDOUT, $this->paint(self::GREEN, sprintf('All %d passed.', count($commands))) . "\n");

            return 0;
        }

        fwrite(STDOUT, $this->paint(
            self::RED,
            sprintf('%d of %d failed: %s', count($failed), count($commands), implode(', ', $failed)),
        ) . "\n");

        return 1;
    }

    /**
     * Runs one process with its output straight through: on the terminal when there is one, else
     * streamed.
     *
     * @param list<string>          $argv
     * @param array<string, string> $environment
     */
    public static function passthrough(array $argv, array $environment = []): int
    {
        $process = new Process($argv, env: $environment, timeout: null);

        if (Process::isTtySupported() && stream_isatty(STDOUT)) {
            $process->setTty(true);

            return $process->run();
        }

        return $process->run(static function (string $type, string $data): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $data);
        });
    }

    /**
     * Runs the commands one after another, their output straight through, and stops at the first
     * that fails, returning its status.
     *
     * @param list<Command> $commands
     */
    public function serial(array $commands): int
    {
        foreach ($commands as $command) {
            $status = self::passthrough($command->argv);

            if ($status !== 0) {
                return $status;
            }
        }

        return 0;
    }
}
