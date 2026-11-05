<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Closure;

use function is_int;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;

/**
 * Takes HUP, INT and TERM for a parallel run, from its construction until release(), with async
 * signals on. The first sends TERM to the process group of every run started, the next ones KILL;
 * neither throws, so the handler never breaks off the code it lands in. check() throws the signal
 * as Interrupted where the run can stop, and release() puts back the handlers and the
 * async-signals setting it found before it does the same. Needs pcntl, and runs in sessions.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Trap
{
    private const array SIGNALS = [1, 2, 15];

    private readonly bool $async;

    private int|null $caught = null;

    /** @var array<int, (Closure(mixed...): void)|int> */
    private array $previous = [];

    /** @param list<Run> $runs */
    public function __construct(private readonly array $runs)
    {
        $this->async = pcntl_async_signals(true);

        foreach (self::SIGNALS as $signal) {
            $handler = pcntl_signal_get_handler($signal);

            $this->previous[$signal] = is_int($handler)
                ? $handler
                : static function (mixed ...$arguments) use ($handler): void {
                    $handler(...$arguments);
                };

            pcntl_signal($signal, $this->handle(...));
        }
    }

    public function check(): void
    {
        if ($this->caught !== null) {
            throw new Interrupted($this->caught);
        }
    }

    private function handle(int $signal): void
    {
        if ($this->caught !== null) {
            $this->interrupt('KILL');

            return;
        }

        $this->caught = $signal;

        $this->interrupt('TERM');
    }

    private function interrupt(string $signal): void
    {
        foreach ($this->runs as $run) {
            $run->interrupt($signal);
        }
    }

    public function release(): void
    {
        foreach ($this->previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        pcntl_async_signals($this->async);

        $this->check();
    }
}
