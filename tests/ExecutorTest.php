<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Executor;
use Composer\Util\ProcessExecutor;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(Executor::class)]
final class ExecutorTest extends TestCase
{
    #[TestDox("The executor runs a step past Composer's process-timeout")]
    public function testRunsPastTheProcessTimeout(): void
    {
        $timeout = ProcessExecutor::getTimeout();

        ProcessExecutor::setTimeout(1);

        $output = '';

        try {
            Assert::assertSame(0, new Executor()->execute(['bash', '-c', 'sleep 1.5; echo done'], $output));
        } finally {
            ProcessExecutor::setTimeout($timeout);
        }

        Assert::assertSame("done\n", $output);
    }
}
