<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Command;
use Bluenostrum\CaptainHook\Interrupted;
use Bluenostrum\CaptainHook\Run;
use Bluenostrum\CaptainHook\Runner;
use Bluenostrum\CaptainHook\Trap;
use Composer\IO\BufferIO;
use Composer\Util\Platform;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

use function array_slice;
use function count;
use function file_get_contents;
use function getmypid;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function sprintf;
use function str_repeat;
use function trim;

use const SIG_DFL;
use const SIG_IGN;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;

#[CoversClass(Run::class)]
#[CoversClass(Runner::class)]
#[CoversClass(Trap::class)]
#[CoversClass(Interrupted::class)]
final class RunTest extends TestCase
{
    /** Keeps a shell busy until a signal ends it, and ends on its own a while after a test. */
    private const string IDLE = 'while [ $SECONDS -lt 30 ]; do sleep 0.01; done';

    /** Exits 0 when the shell running it shares its parent's process group, else 1. */
    private const string SAME_GROUP = '[ "$(ps -o pgid= -p $$)" = "$(ps -o pgid= -p $PPID)" ]';

    /** @var list<int> */
    private array $caught = [];

    private bool $handled = false;

    /** Asserts the process is gone, giving a killed one a moment to be reaped. */
    private function assertDead(string $pid): void
    {
        $alive = new Process([
            'bash',
            '-c',
            'for _ in $(seq 100); do kill -0 "$1" 2>/dev/null || exit 1; sleep 0.01; done',
            'alive',
            $pid,
        ]);

        Assert::assertSame(1, $alive->run(), sprintf('Process %s is still running.', $pid));
    }

    /** Asserts HUP, INT and TERM meet what handle() set up for them, under the async setting it chose. */
    private function assertHandled(bool $async): void
    {
        Assert::assertSame($async, pcntl_async_signals());

        $before = count($this->caught);

        foreach ([SIGHUP, SIGINT, SIGTERM] as $signal) {
            new Process(['kill', '-' . $signal, (string) getmypid()])->mustRun();

            pcntl_signal_dispatch();
        }

        Assert::assertSame([SIGINT, SIGTERM], array_slice($this->caught, $before));
    }

    private function command(string $line, bool $session = true): Run
    {
        return new Run(Command::shell($line), $session);
    }

    /** Sets up signals as a host process would: INT and TERM recorded by handlers, HUP ignored. */
    private function handle(bool $async): void
    {
        $this->handled = true;

        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, function (int $signal): void {
                $this->caught[] = $signal;
            });
        }

        pcntl_signal(SIGHUP, SIG_IGN);

        pcntl_async_signals($async);
    }

    /** A runner reporting to a buffer, its steps straight through captured, not verbose. */
    private function runner(bool $trap): Runner
    {
        return new Runner(new BufferIO(), new CapturingExecutor(), false, $trap);
    }

    #[Override]
    protected function tearDown(): void
    {
        if (! $this->handled) {
            return;
        }

        foreach ([SIGHUP, SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        pcntl_async_signals(false);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run checks for a signal before it waits for each command')]
    public function testAParallelRunChecksForASignalBetweenCommands(): void
    {
        $project = new Project(git: false);

        $ready = $project->path('ready');

        try {
            $this->runner(true)->parallel([
                Command::shell(sprintf(
                    "trap 'exit 0' TERM; until [ -e %s ]; do sleep 0.01; done; kill -INT \$PPID; %s",
                    $ready,
                    self::IDLE,
                )),
                Command::shell(sprintf("trap 'trap exit TERM' TERM; touch %s; %s", $ready, self::IDLE)),
            ]);

            Assert::fail('The signal should have made the run throw.');
        } catch (Interrupted $interrupted) {
            Assert::assertSame(130, $interrupted->getCode());
        }
    }

    #[TestDox('A parallel run colours its report on a decorated output')]
    public function testAParallelRunColoursItsReportWhenDecorated(): void
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_NORMAL, new OutputFormatter(true));

        $runner = new Runner($io, new CapturingExecutor(), false, false);

        Assert::assertSame(0, $runner->parallel([Command::shell('true')]));

        Assert::assertSame(1, $runner->parallel([Command::shell('true'), Command::shell('echo broken; exit 3')]));

        Assert::assertSame(
            "\033[32m[ok]\033[0m   true (0s)\n\033[32mAll 1 passed.\033[0m\n"
            . "\033[32m[ok]\033[0m   true (0s)\n\033[31m[fail]\033[0m echo broken; exit 3 (0s)\nbroken\n"
            . "\033[31m1 of 2 failed: echo\033[0m\n",
            $io->getOutput(),
        );
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run interrupted by a signal stops its commands, puts the handlers back and throws')]
    public function testAParallelRunInterruptedBySignalStopsItsCommands(): void
    {
        $project = new Project(git: false);

        $ready = $project->path('ready');

        $marker = $project->path('marker');

        $this->handle(true);

        try {
            $this->runner(true)->parallel([
                Command::shell(
                    sprintf('until [ -e %s ]; do sleep 0.01; done; kill -INT $PPID; exec sleep 30', $ready),
                ),
                Command::shell(sprintf(
                    "trap 'echo term > %s; exit' TERM; touch %s; %s",
                    $marker,
                    $ready,
                    self::IDLE,
                )),
            ]);

            Assert::fail('The signal should have made the run throw.');
        } catch (Interrupted $interrupted) {
            Assert::assertSame(130, $interrupted->getCode());

            Assert::assertSame('The run was stopped by signal 2.', $interrupted->getMessage());
        }

        Assert::assertSame("term\n", file_get_contents($marker));

        Assert::assertSame([], $this->caught);

        $this->assertHandled(true);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run kills its commands on a second signal, even what ignored the first, and throws that')]
    public function testAParallelRunKillsItsCommandsOnASecondSignal(): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        $termed = $project->path('termed');

        try {
            $this->runner(true)->parallel([
                Command::shell(sprintf(
                    "trap 'touch %1\$s' TERM; echo \$\$ > %2\$s; kill -INT \$PPID;"
                    . ' until [ -e %1$s ]; do sleep 0.01; done; kill -TERM $PPID; %3$s',
                    $termed,
                    $pid,
                    self::IDLE,
                )),
            ]);

            Assert::fail('The signals should have made the run throw.');
        } catch (Interrupted $interrupted) {
            Assert::assertSame(130, $interrupted->getCode());
        }

        $this->assertDead(trim((string) file_get_contents($pid)));
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run puts the handlers it found back when it returns')]
    public function testAParallelRunThatReturnsRestoresTheHandlers(): void
    {
        $host = new Process([__DIR__ . '/bin/parallel', 'true']);

        try {
            $host->run();

            Assert::fail('The host should have died of HUP.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(SIGHUP, $processSignaledException->getSignal());
        }

        Assert::assertSame("0: 2 15, async off\n", $host->getErrorOutput());
    }

    #[TestDox('A parallel run that throws kills what its commands started, even what ignores TERM')]
    public function testAParallelRunThatThrowsKillsWhatItsCommandsStarted(): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        try {
            $this->runner(true)->parallel([
                Command::shell(sprintf('until [ -s %1$s ]; do sleep 0.01; done; kill -KILL $$', $pid)),
                Command::shell(sprintf(
                    "(trap '' TERM; exec sleep 30) & echo \$! > %1\$s.part; mv %1\$s.part %1\$s; wait",
                    $pid,
                )),
            ]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(9, $processSignaledException->getSignal());
        }

        $this->assertDead(trim((string) file_get_contents($pid)));
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run that throws puts the handlers it found back')]
    public function testAParallelRunThatThrowsRestoresTheHandlers(): void
    {
        $this->handle(false);

        try {
            $this->runner(true)->parallel([Command::shell('kill -KILL $$')]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException) {
            $this->assertHandled(false);
        }
    }

    #[TestDox('A parallel run that throws stops the commands still running')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAParallelRunThatThrowsStopsItsCommands(bool $trap): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        try {
            $this->runner($trap)->parallel([
                Command::shell(sprintf('until [ -s %1$s ]; do sleep 0.01; done; kill -KILL $$', $pid)),
                Command::shell(sprintf('echo $$ > %1$s.part; mv %1$s.part %1$s; exec sleep 30', $pid)),
            ]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(9, $processSignaledException->getSignal());
        }

        $this->assertDead(trim((string) file_get_contents($pid)));
    }

    #[TestDox('A parallel run that throws stops its commands at once, giving each the grace together')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAParallelRunThatThrowsStopsItsCommandsAtOnce(bool $trap): void
    {
        $project = new Project(git: false);

        $waiting = "trap 'touch %1\$s.term; until [ -e %2\$s.term ]; do sleep 0.01; done; touch %1\$s.done; exit' TERM;"
            . ' touch %1$s; ' . self::IDLE;

        $one = $project->path('one');

        $two = $project->path('two');

        try {
            $this->runner($trap)->parallel([
                Command::shell(sprintf('until [ -e %s ] && [ -e %s ]; do sleep 0.01; done; kill -KILL $$', $one, $two)),
                Command::shell(sprintf($waiting, $one, $two)),
                Command::shell(sprintf($waiting, $two, $one)),
            ]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(9, $processSignaledException->getSignal());
        }

        Assert::assertFileExists($one . '.done');

        Assert::assertFileExists($two . '.done');
    }

    #[TestDox('A run collects everything its command printed, in order, and fails with it')]
    public function testARunCollectsItsOutput(): void
    {
        $run = $this->command('printf one; sleep 0.2; printf two >&2; sleep 0.2; printf three; exit 3');

        $run->start();

        $run->wait();

        Assert::assertSame('onetwothree', $run->log);

        Assert::assertFalse($run->passed());
    }

    #[TestDox('A run keeps only the last 256 KiB of what its command printed')]
    public function testARunKeepsABoundedTail(): void
    {
        $run = $this->command("printf head; head -c 262144 /dev/zero | tr '\\0' x; printf tail");

        $run->start();

        $run->wait();

        Assert::assertSame(str_repeat('x', 262140) . 'tail', $run->log);
    }

    #[TestDox("A run leads a process group of its own in a session, else shares the runner's")]
    public function testARunLeadsAGroupOnlyInASession(): void
    {
        $own = $this->command(self::SAME_GROUP);

        $shared = $this->command(self::SAME_GROUP, false);

        $own->start();

        $own->wait();

        $shared->start();

        $shared->wait();

        Assert::assertFalse($own->passed());

        Assert::assertTrue($shared->passed());
    }

    #[TestDox('A runner from the environment prints a passing log under VERIFY_VERBOSE=$verbose: $_dataName')]
    #[TestWith(
        ['1', "[ok]   echo shown (0s)\nshown\nAll 1 passed.\n"],
        'yes',
    )]
    #[TestWith(
        ['true', "[ok]   echo shown (0s)\nAll 1 passed.\n"],
        'no',
    )]
    #[TestWith(
        ['', "[ok]   echo shown (0s)\nAll 1 passed.\n"],
        'no, empty',
    )]
    public function testARunnerFromTheEnvironmentPrintsEveryLogWhenVerbose(string $verbose, string $report): void
    {
        $previous = Platform::getEnv('VERIFY_VERBOSE');

        $io = new BufferIO();

        Platform::putEnv('VERIFY_VERBOSE', $verbose);

        try {
            Runner::fromEnvironment($io, new CapturingExecutor())->parallel([Command::shell('echo shown')]);
        } finally {
            $previous === false ? Platform::clearEnv('VERIFY_VERBOSE') : Platform::putEnv('VERIFY_VERBOSE', $previous);
        }

        Assert::assertSame($report, $io->getOutput());
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A runner from the environment runs each command in a session of its own where pcntl is')]
    public function testARunnerFromTheEnvironmentTrapsWithPcntl(): void
    {
        $io = new BufferIO();

        Assert::assertSame(
            1,
            Runner::fromEnvironment($io, new CapturingExecutor())->parallel([Command::shell(self::SAME_GROUP)]),
        );
    }

    #[TestDox('A run not started yet takes no signal, and runs as usual once started')]
    public function testARunNotStartedTakesNoSignal(): void
    {
        $run = $this->command('echo ran');

        $run->interrupt('KILL');

        $run->start();

        $run->wait();

        Assert::assertTrue($run->passed());

        Assert::assertSame("ran\n", $run->log);
    }

    #[TestDox('A run passes when its command exits with 0')]
    public function testARunPasses(): void
    {
        $run = $this->command('true');

        $run->start();

        $run->wait();

        Assert::assertTrue($run->passed());

        Assert::assertSame('', $run->log);
    }

    #[TestDox('A run takes as long as from its start until it was waited for, in whole seconds')]
    public function testARunTimesFromItsStart(): void
    {
        $quick = $this->command('true');

        $slow = $this->command('sleep 1.2');

        Assert::assertSame(0, $slow->seconds());

        new Process(['sleep', '1'])->run();

        $quick->start();

        $quick->wait();

        $slow->start();

        $slow->wait();

        Assert::assertSame(0, $quick->seconds());

        Assert::assertSame(1, $slow->seconds());
    }

    #[TestDox('A serial run runs the commands one after another, straight through, and stops at the first that fails')]
    public function testASerialRunStopsAtTheFirstFailure(): void
    {
        $io = new BufferIO();

        $executor = new CapturingExecutor();

        $runner = new Runner($io, $executor, false, true);

        Assert::assertSame(0, $runner->serial([]));

        Assert::assertSame(
            3,
            $runner->serial([
                Command::shell('echo one'),
                Command::shell('echo two >&2; exit 3'),
                Command::shell('echo three'),
            ]),
        );

        Assert::assertSame("one\ntwo\n", $executor->output);

        Assert::assertSame('', $io->getOutput());
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('A parallel run throws a signal that comes while it stops its commands once they have stopped')]
    public function testASignalWhileStoppingIsThrownOnceStopped(): void
    {
        $project = new Project(git: false);

        $ready = $project->path('ready');

        $pid = $project->path('pid');

        $this->handle(true);

        try {
            $this->runner(true)->parallel([
                Command::shell(
                    sprintf('until [ -e %s ] && [ -s %s ]; do sleep 0.01; done; kill -KILL $$', $ready, $pid),
                ),
                Command::shell(sprintf(
                    "trap 'kill -HUP \$PPID; sleep 0.2; exit' TERM; touch %s; %s",
                    $ready,
                    self::IDLE,
                )),
                Command::shell(sprintf(
                    "(trap '' TERM; exec sleep 30) & echo \$! > %1\$s.part; mv %1\$s.part %1\$s; wait",
                    $pid,
                )),
            ]);

            Assert::fail('The signal should have made the run throw.');
        } catch (Interrupted $interrupted) {
            Assert::assertSame(129, $interrupted->getCode());
        }

        $this->assertDead(trim((string) file_get_contents($pid)));

        $this->assertHandled(true);
    }

    #[TestDox('A stopped run kills its command at the deadline when it ignores TERM')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAStoppedRunKillsItsCommandAtTheDeadline(bool $session): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        $run = $this->command(
            sprintf("trap '' TERM; echo \$\$ > %1\$s.part; mv %1\$s.part %1\$s; %2\$s", $pid, self::IDLE),
            $session,
        );

        $run->start();

        $this->waitFor($pid);

        $run->terminate();

        $run->kill(Run::now() + 0.2);

        $this->assertDead(trim((string) file_get_contents($pid)));
    }

    #[TestDox('A stopped run leaves a finished command alone, with what it left running')]
    public function testAStoppedRunLeavesAFinishedCommandAlone(): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        $run = $this->command(sprintf('sleep 30 > /dev/null 2>&1 & echo $! > %s', $pid));

        $run->start();

        $run->wait();

        $left = trim((string) file_get_contents($pid));

        try {
            $run->terminate();

            $run->kill(Run::now() + Run::GRACE);

            Assert::assertSame(0, new Process(['kill', '-0', $left])->run());
        } finally {
            new Process(['kill', '-KILL', $left])->run();
        }
    }

    #[TestDox('A stopped run sends TERM to what its command started before it kills them')]
    public function testAStoppedRunTerminatesWhatItsCommandStarted(): void
    {
        $project = new Project(git: false);

        $ready = $project->path('ready');

        $marker = $project->path('marker');

        $run = $this->command(sprintf(
            "trap 'wait; exit' TERM; (trap 'echo term > %s; exit' TERM; sleep 30 & touch %s; wait) & wait",
            $marker,
            $ready,
        ));

        $run->start();

        $this->waitFor($ready);

        $run->terminate();

        $run->kill(Run::now() + Run::GRACE);

        Assert::assertSame("term\n", file_get_contents($marker));
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('Without trapping, a parallel run leaves signals to the handlers it found and its commands in its group')]
    public function testWithoutTrappingSignalsReachTheHost(): void
    {
        $this->handle(true);

        try {
            $this->runner(false)->parallel([
                Command::shell(self::SAME_GROUP . ' && kill -INT $PPID; kill -KILL $$'),
            ]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(9, $processSignaledException->getSignal());
        }

        Assert::assertSame([SIGINT], $this->caught);

        $this->assertHandled(true);
    }

    /** Waits until the file exists. */
    private function waitFor(string $path): void
    {
        new Process(['bash', '-c', 'until [ -e "$1" ]; do sleep 0.01; done', 'wait', $path])->run();
    }
}
