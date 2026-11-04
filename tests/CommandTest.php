<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Command;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(Command::class)]
final class CommandTest extends TestCase
{
    #[TestDox('A Composer command runs through the given Composer, labelled as composer')]
    public function testComposer(): void
    {
        $command = Command::composer('/opt/composer', 'validate', '--strict', '--no-check-lock');

        Assert::assertSame('composer validate --strict --no-check-lock', $command->label);

        Assert::assertSame(['/opt/composer', 'validate', '--strict', '--no-check-lock'], $command->argv);
    }

    #[TestDox('A Composer command takes its arguments in order, however they are passed')]
    public function testComposerArgumentsFormAList(): void
    {
        $command = Command::composer('/opt/composer', 'phpunit', ...['first' => '--', 'second' => '--testdox']);

        Assert::assertSame(['/opt/composer', 'phpunit', '--', '--testdox'], $command->argv);

        Assert::assertSame('composer phpunit -- --testdox', $command->label);
    }

    #[TestDox('A shell line runs through bash, labelled as written')]
    public function testShell(): void
    {
        $command = Command::shell('vendor/bin/tool "$HOME"');

        Assert::assertSame('vendor/bin/tool "$HOME"', $command->label);

        Assert::assertSame(['bash', '-c', 'vendor/bin/tool "$HOME"'], $command->argv);
    }

    #[DataProvider('tools')]
    #[TestDox('The tool of $_dataName is $tool')]
    public function testTool(Command $command, string $tool): void
    {
        Assert::assertSame($tool, $command->tool());
    }

    /** @return iterable<string, array{Command, string}> */
    public static function tools(): iterable
    {
        yield 'a Composer command' => [Command::composer('/opt/composer', 'phpstan'), 'phpstan'];

        yield 'a Composer command with arguments' => [
            Command::composer('/opt/composer', 'phpunit', '--', '--fail-on-skipped'),
            'phpunit',
        ];

        yield 'a shell line running Composer' => [Command::shell('composer migrations --dry-run'), 'migrations'];

        yield 'a shell line' => [Command::shell('vendor/bin/tool lint'), 'vendor/bin/tool'];

        yield 'a shell line of one word' => [Command::shell('true'), 'true'];

        yield 'a shell line starting like composer' => [
            Command::shell('composer-lock-diff --md'),
            'composer-lock-diff',
        ];
    }
}
