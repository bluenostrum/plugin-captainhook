<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Symfony\Component\Process\Process;

use function fdiv;
use function hrtime;
use function substr;

/**
 * One command of a parallel run: its process, the last TAIL bytes of the output it produced, in
 * order, and how long it took as the runner observed it. It runs as the leader of a session of its
 * own, so of a process group that stops with it, or, without one, in PHP's process group, where
 * the terminal's signals reach it.
 *
 * @internal Not part of the package's API; the commands are.
 */
final class Run
{
    /** The bytes of a command's output a run keeps, from its end: what a failure report needs. */
    public const int TAIL = 262144;

    /** The seconds a stopped command has after TERM before it is killed. */
    public const float GRACE = 10.0;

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

    /**
     * What interrupt() signals, recorded at start: the command's process group, its id negated, in
     * a session, else its process; nothing before it starts, or when it ended before start() could
     * ask its id.
     *
     * @var list<string>
     */
    private array $targets = [];

    /**
     * The process groups interrupt() signalled, for kill() to finish.
     *
     * @var list<string>
     */
    private array $groups = [];

    private readonly Process $process;

    private float $started;

    private int $seconds = 0;

    public function __construct(
        public readonly Command $command,
        private readonly bool $session,
    ) {
        $this->process = new Process(
            $session ? ['bash', '-c', self::GROUP, 'group', ...$command->argv] : $command->argv,
            timeout: null,
        );

        $this->started = self::now();
    }

    /**
     * Sends the signal to a started command at once, by the id it was started with, without asking
     * its process, which is what a signal handler may do: to its whole process group when it leads
     * one, whose rest kill() then kills, else to it alone.
     */
    public function interrupt(string $signal): void
    {
        foreach ($this->targets as $target) {
            $this->signal($signal, $target);
        }

        $this->groups = $this->session ? $this->targets : [];
    }

    /**
     * Once terminate() has sent TERM, gives the command until the deadline, on the monotonic clock of now(), to exit,
     * kills it when it has not, then kills what is left of its process group when it leads one.
     */
    public function kill(float $deadline): void
    {
        $this->process->stop($deadline - self::now());

        foreach ($this->groups as $group) {
            $this->signal('KILL', $group);
        }
    }

    /** The seconds of a monotonic clock, for durations and deadlines; it has no date. */
    public static function now(): float
    {
        return fdiv(hrtime(true), 1e9);
    }

    public function passed(): bool
    {
        return $this->process->getExitCode() === 0;
    }

    public function seconds(): int
    {
        return $this->seconds;
    }

    /** Sends the signal to a process id, or to a process group as its id negated. */
    private function signal(string $signal, string $target): void
    {
        new Process(['bash', '-c', 'kill -s "$1" -- "$2" 2>/dev/null', 'kill', $signal, $target])->run();
    }

    public function start(): void
    {
        $this->started = self::now();

        $this->process->start(function (string $type, string $data): void {
            $this->log = substr($this->log . $data, -self::TAIL);
        });

        $pid = $this->process->getPid();

        $this->targets = $pid === null ? [] : [($this->session ? '-' : '') . $pid];
    }

    /**
     * Sends TERM to the command, as interrupt() does, when it is still running; a finished command
     * is left as it is, with whatever it left behind.
     */
    public function terminate(): void
    {
        if ($this->process->getPid() === null) {
            return;
        }

        $this->interrupt('TERM');
    }

    public function wait(): void
    {
        $this->process->wait();

        $this->seconds = (int) (self::now() - $this->started);
    }
}
