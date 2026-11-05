<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Command;
use Bluenostrum\CaptainHook\Run;
use Bluenostrum\CaptainHook\Runner;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

use function file_get_contents;
use function sprintf;
use function str_repeat;
use function trim;

#[CoversClass(Run::class)]
#[CoversClass(Runner::class)]
final class RunTest extends TestCase
{
    private function command(string $line): Run
    {
        $command = Command::shell($line);

        return new Run($command, new Process($command->argv, timeout: null));
    }

    #[TestDox('A parallel run that throws stops the commands still running')]
    public function testAParallelRunThatThrowsStopsItsCommands(): void
    {
        $project = new Project(git: false);

        $pid = $project->path('pid');

        $runner = new Runner(false, false);

        try {
            $runner->parallel([
                Command::shell(sprintf('until [ -s %1$s ]; do sleep 0.01; done; kill -KILL $$', $pid)),
                Command::shell(sprintf('echo $$ > %1$s.part; mv %1$s.part %1$s; exec sleep 30', $pid)),
            ]);

            Assert::fail('The killed command should have made the run throw.');
        } catch (ProcessSignaledException $processSignaledException) {
            Assert::assertSame(9, $processSignaledException->getSignal());
        }

        $alive = new Process(['kill', '-0', trim((string) file_get_contents($pid))]);

        Assert::assertSame(1, $alive->run());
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

        // A second passes between building the runs and starting them.
        new Process(['sleep', '1'])->run();

        $quick->start();

        $quick->wait();

        $slow->start();

        $slow->wait();

        Assert::assertSame(0, $quick->seconds());

        Assert::assertSame(1, $slow->seconds());
    }

    #[TestDox('The runner colours text only when told to')]
    public function testPaint(): void
    {
        Assert::assertSame("\033[32m[ok]\033[0m", new Runner(true, false)->paint(Runner::GREEN, '[ok]'));

        Assert::assertSame("\033[31m[fail]\033[0m", new Runner(true, true)->paint(Runner::RED, '[fail]'));

        Assert::assertSame('[ok]', new Runner(false, true)->paint(Runner::GREEN, '[ok]'));
    }
}
