<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Composer\IO\IOInterface;
use Composer\Util\ProcessExecutor;

use function array_map;
use function count;
use function function_exists;
use function getenv;
use function implode;
use function sprintf;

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

    /**
     * @param IOInterface     $io       Where the report goes, coloured when it is decorated
     * @param ProcessExecutor $executor What runs a step straight through, on the terminal when there is one
     * @param bool            $trap     Whether a parallel run takes HUP, INT and TERM itself, which needs pcntl,
     *                                  and so can start each command in a session of its own, out of the
     *                                  terminal's reach; without, the commands share PHP's process group, where
     *                                  Ctrl-C reaches them, and a stop reaches each command alone, not what it
     *                                  started
     */
    public function __construct(
        private IOInterface $io,
        private ProcessExecutor $executor,
        private bool $verbose,
        private bool $trap,
    ) {
    }

    /** Prints every log under VERIFY_VERBOSE=1; traps signals when pcntl is there. */
    public static function fromEnvironment(IOInterface $io, ProcessExecutor $executor): self
    {
        return new self($io, $executor, getenv('VERIFY_VERBOSE') === '1', function_exists('pcntl_signal'));
    }

    private function paint(int $colour, string $text): string
    {
        return $this->io->isDecorated() ? sprintf("\033[%dm%s\033[0m", $colour, $text) : $text;
    }

    /**
     * Runs every command at once, captures each one's output, and once all have finished prints a
     * line per command in the order given, headed by [ok] or [fail] with its duration, as the
     * runner collected it, followed by the log of each failed command, its last Run::TAIL bytes. A
     * last line counts the failures and names the tools. Returns 1 when any command failed. When
     * the run throws, every command still running is stopped, all at once: TERM to each, then KILL
     * to what is left Run::GRACE seconds later. On HUP, INT or TERM a trapping runner sends TERM to
     * every command's group at once, KILL on a further one, stops them as above once the command it
     * waits for has ended, and throws Interrupted, the handlers it found back in place.
     *
     * @param list<Command> $commands
     */
    public function parallel(array $commands): int
    {
        $runs = array_map(fn (Command $command): Run => new Run($command, $this->trap), $commands);

        $trap = $this->trap ? new Trap($runs) : null;

        try {
            foreach ($runs as $run) {
                $run->start();
            }

            foreach ($runs as $run) {
                $trap?->check();

                $run->wait();
            }
        } finally {
            foreach ($runs as $run) {
                $run->terminate();
            }

            $deadline = Run::now() + Run::GRACE;

            foreach ($runs as $run) {
                $run->kill($deadline);
            }

            $trap?->release();
        }

        $failed = [];

        foreach ($runs as $run) {
            if ($run->passed()) {
                $this->print(sprintf(
                    "%s   %s (%ds)\n",
                    $this->paint(self::GREEN, '[ok]'),
                    $run->command->label,
                    $run->seconds(),
                ));

                if ($this->verbose) {
                    $this->print($run->log);
                }

                continue;
            }

            $this->print(sprintf(
                "%s %s (%ds)\n",
                $this->paint(self::RED, '[fail]'),
                $run->command->label,
                $run->seconds(),
            ));

            $this->print($run->log);

            $failed[] = $run->command->tool();
        }

        if ($failed === []) {
            $this->print($this->paint(self::GREEN, sprintf('All %d passed.', count($commands))) . "\n");

            return 0;
        }

        $this->print($this->paint(
            self::RED,
            sprintf('%d of %d failed: %s', count($failed), count($commands), implode(', ', $failed)),
        ) . "\n");

        return 1;
    }

    /**
     * Runs one process with its output straight through: on the terminal when there is one, else
     * through the IO.
     *
     * @param non-empty-list<string> $argv
     */
    public function passthrough(array $argv): int
    {
        return $this->executor->executeTty($argv);
    }

    /** Writes the text as it is, with no formatting and no newline added. */
    private function print(string $text): void
    {
        $this->io->writeRaw($text, false);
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
            $status = $this->passthrough($command->argv);

            if ($status !== 0) {
                return $status;
            }
        }

        return 0;
    }
}
