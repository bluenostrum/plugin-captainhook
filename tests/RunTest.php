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
use Symfony\Component\Process\Process;

#[CoversClass(Run::class)]
#[CoversClass(Runner::class)]
final class RunTest extends TestCase
{
    private function command(string $line): Run
    {
        $command = Command::shell($line);

        return new Run($command, new Process($command->argv, timeout: null));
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
