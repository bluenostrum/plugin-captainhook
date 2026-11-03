<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Symfony\Component\Process\Process;

use function microtime;

/**
 * One command of a parallel run: its process, the output it produced, in order, and how long it
 * took as the runner observed it.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Run
{
    public string $log = '';

    private float $started;

    private int $seconds = 0;

    public function __construct(
        public readonly Command $command,
        private readonly Process $process,
    ) {
        $this->started = microtime(true);
    }

    public function passed(): bool
    {
        return $this->process->getExitCode() === 0;
    }

    public function seconds(): int
    {
        return $this->seconds;
    }

    public function start(): void
    {
        $this->started = microtime(true);

        $this->process->start(function (string $type, string $data): void {
            $this->log .= $data;
        });
    }

    public function wait(): void
    {
        $this->process->wait();

        $this->seconds = (int) (microtime(true) - $this->started);
    }
}
