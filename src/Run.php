<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Symfony\Component\Process\Process;

use function microtime;
use function substr;

/**
 * One command of a parallel run, in a process group of its own: its process, the last TAIL bytes
 * of the output it produced, in order, and how long it took as the runner observed it.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Run
{
    /** The bytes of a command's output a run keeps, from its end: what a failure report needs. */
    public const int TAIL = 262144;

    /** The seconds a stopped command has after TERM before its group is killed. */
    public const int GRACE = 10;

    /**
     * Runs its arguments as the leader of a new session, so of a new process group: through setsid
     * where it exists, as on Linux, else through Perl's, as on macOS. Both exec, so the command keeps
     * the process's id and its exit status.
     */
    private const string GROUP = <<<'BASH'
        command -v setsid >/dev/null && exec setsid "$@"
        exec perl -MPOSIX=setsid -e 'setsid; exec { $ARGV[0] } @ARGV or exit 127' -- "$@"
        BASH;

    public private(set) string $log = '';

    private readonly Process $process;

    private float $started;

    private int $seconds = 0;

    public function __construct(public readonly Command $command)
    {
        $this->process = new Process(['bash', '-c', self::GROUP, 'group', ...$command->argv], timeout: null);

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

    private function signal(string $signal, int $group): void
    {
        new Process(['bash', '-c', 'kill -s "$1" -- "$2" 2>/dev/null', 'kill', $signal, '-' . $group])->run();
    }

    public function start(): void
    {
        $this->started = microtime(true);

        $this->process->start(function (string $type, string $data): void {
            $this->log = substr($this->log . $data, -self::TAIL);
        });
    }

    /**
     * Stops the command when it is still running: TERM to its process group, then, once the
     * command has exited or GRACE seconds have passed, KILL to whatever of the group is left. A
     * finished command is left as it is.
     */
    public function stop(): void
    {
        $pid = $this->process->getPid();

        if ($pid === null) {
            return;
        }

        $this->signal('TERM', $pid);

        $this->process->stop(self::GRACE);

        $this->signal('KILL', $pid);
    }

    public function wait(): void
    {
        $this->process->wait();

        $this->seconds = (int) (microtime(true) - $this->started);
    }
}
