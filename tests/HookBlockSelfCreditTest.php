<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

#[CoversFile(__DIR__ . '/../bin/hook-block-self-credit')]
final class HookBlockSelfCreditTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function creditedMessages(): iterable
    {
        yield 'co-author trailer' => ["fix: a thing\n\nCo-Authored-By: Claude <noreply@anthropic.com>\n"];
        yield 'generated-with line' => ["feat: a thing\n\nGenerated with Copilot\n"];
        yield 'robot emoji' => ["docs: a thing \u{1F916}\n"];
    }

    #[DataProvider('creditedMessages')]
    #[TestDox('A commit message crediting an AI is blocked')]
    public function testBlocksAMessageCreditingAnAi(string $message): void
    {
        Assert::assertSame(2, $this->hook($message)->getExitCode());
    }

    #[TestDox('A commit message without AI credit passes')]
    public function testPassesAPlainMessage(): void
    {
        Assert::assertSame(0, $this->hook("fix: keep the stamp when the hook skips\n")->getExitCode());
    }

    private function hook(string $message): Process
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'commit-msg');
        file_put_contents($file, $message);

        $process = new Process([__DIR__ . '/../bin/hook-block-self-credit', $file]);
        $process->run();

        unlink($file);

        return $process;
    }
}
