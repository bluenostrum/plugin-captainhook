<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function file_exists;
use function file_get_contents;
use function sprintf;

#[CoversFile(__DIR__ . '/../bin/bluenostrum-dev')]
final class PipelineTest extends TestCase
{
    #[TestDox('check runs every command and ends with a summary when all pass')]
    public function testCheckSummarisesWhenEveryCommandPasses(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['true', 'echo hidden']]]]);

        $process = $project->pipeline('check');

        Assert::assertSame(0, $process->getExitCode());
        Assert::assertSame(
            "[ok]   true (0s)\n[ok]   echo hidden (0s)\nAll 2 passed.\n",
            $process->getOutput(),
        );
    }

    #[TestDox('check prints the log of each failed command and names the failed tools')]
    public function testCheckReportsFailedToolsWithTheirLogs(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => [
            'check' => ['true', 'echo broken; exit 3', 'composer phpstan-missing --ansi'],
        ]]]);

        $process = $project->pipeline('check');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertStringContainsString("[fail] echo broken; exit 3 (0s)\nbroken\n", $process->getOutput());
        Assert::assertStringEndsWith("2 of 3 failed: echo, phpstan-missing\n", $process->getOutput());
    }

    #[TestDox('check prints the logs of passing commands too under CHECK_VERBOSE=1')]
    public function testCheckPrintsPassingLogsWhenVerbose(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo shown']]]]);

        $process = $project->pipeline('check', ['CHECK_VERBOSE' => '1']);

        Assert::assertSame("[ok]   echo shown (0s)\nshown\nAll 1 passed.\n", $process->getOutput());
    }

    #[TestDox('check runs no command when verify fails, even with commands configured')]
    public function testCheckRunsNothingWhenVerifyFailsItsOwnChecks(): void
    {
        $project = new Project([
            'extra' => [
                'captainhook' => ['config' => 'captainhook.json'],
                'bluenostrum-dev' => ['check' => ['touch ran']],
            ],
        ]);

        $process = $project->pipeline('check');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertFalse(file_exists($project->path('ran')));
    }

    #[TestDox('verify runs every installed bluenostrum bin/verify, even after one fails, never another vendor\'s, and fails with their reports')]
    public function testVerifyRunsEveryBluenostrumVerifier(): void
    {
        $project = new Project();
        $project->write('vendor/bluenostrum/plugin-a/bin/verify', "<?php\nfwrite(STDERR, \"plugin-a: broken\\n\");\nexit(1);\n");
        $project->write('vendor/bluenostrum/plugin-b/bin/verify', "<?php\ntouch('ran-b');\n");
        $project->write('vendor/acme/tool/bin/verify', "<?php\ntouch('ran-acme');\n");

        $process = $project->pipeline('verify');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame("plugin-a: broken\n", $process->getErrorOutput());
        Assert::assertTrue(file_exists($project->path('ran-b')));
        Assert::assertFalse(file_exists($project->path('ran-acme')));
    }

    #[TestDox('check runs no command when an installed bluenostrum bin/verify fails')]
    public function testCheckRunsNothingWhenAVerifierFails(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['touch ran']]]]);
        $project->write('vendor/bluenostrum/plugin-a/bin/verify', "<?php\nexit(1);\n");

        $process = $project->pipeline('check');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertFalse(file_exists($project->path('ran')));
    }

    #[TestDox('ci runs the commands in order and stops at the first that fails')]
    public function testCiStopsAtTheFirstFailure(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => [
            'ci' => ['echo one >> order', 'exit 4', 'echo three >> order'],
        ]]]);

        $process = $project->pipeline('ci');

        Assert::assertSame(4, $process->getExitCode());
        Assert::assertSame("one\n", file_get_contents($project->path('order')));
    }

    #[TestDox('ci runs the check commands when it has none of its own')]
    public function testCiFallsBackToTheCheckCommands(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo from-check >> order']]]]);

        $project->pipeline('ci');

        Assert::assertSame("from-check\n", file_get_contents($project->path('order')));
    }

    #[TestDox('ci runs no command when verify fails')]
    public function testCiRunsNothingWhenVerifyFails(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['ci' => ['touch ran']]]]);
        $project->write('captainhook.json', '{}');

        $process = $project->pipeline('ci');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertFalse(file_exists($project->path('ran')));
    }

    #[TestDox('pre-commit skips check when no watched path changed since its last pass')]
    public function testPreCommitSkipsWhenNothingWatchedChanged(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo run >> runs']]]]);

        $project->pipeline('pre-commit');
        $second = $project->pipeline('pre-commit');

        Assert::assertSame("run\n", file_get_contents($project->path('runs')));
        Assert::assertSame("No changes since the last successful pre-commit run; skipping.\n", $second->getOutput());
    }

    #[TestDox('pre-commit runs check again once a watched file changes')]
    public function testPreCommitRunsAgainWhenAWatchedFileChanges(): void
    {
        $project = new Project([
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'extra' => ['bluenostrum-dev' => ['check' => ['echo run >> runs']]],
        ]);
        $project->write('src/Thing.php', '<?php');

        $project->pipeline('pre-commit');
        $project->write('src/Thing.php', '<?php // changed');
        $project->pipeline('pre-commit');

        Assert::assertSame("run\nrun\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-commit still skips when only an unwatched file changes')]
    public function testPreCommitIgnoresUnwatchedChanges(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo run >> runs']]]]);

        $project->pipeline('pre-commit');
        $project->write('README.md', 'docs only');
        $project->pipeline('pre-commit');

        Assert::assertSame("run\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-commit and pre-push refuse to run outside a git work tree, every time, and stamp nothing')]
    #[TestWith(['pre-commit'])]
    #[TestWith(['pre-push'])]
    public function testStampedPipelinesFailOutsideAGitWorkTree(string $pipeline): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo run >> runs']]]], git: false);

        $first  = $project->pipeline($pipeline);
        $second = $project->pipeline($pipeline);

        Assert::assertSame(2, $first->getExitCode());
        Assert::assertSame(2, $second->getExitCode());
        Assert::assertSame(
            sprintf("bluenostrum-dev: %s needs a git work tree; run it from the project root.\n", $pipeline),
            $second->getErrorOutput(),
        );
        Assert::assertFalse(file_exists($project->path('runs')));
        Assert::assertFalse(file_exists($project->path(sprintf('var/.stamp-%s', $pipeline))));
    }

    #[TestDox('pre-commit leaves no stamp when check fails, so the next run tries again')]
    public function testPreCommitWritesNoStampWhenCheckFails(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo run >> runs; false']]]]);

        $first = $project->pipeline('pre-commit');
        $project->pipeline('pre-commit');

        Assert::assertSame(1, $first->getExitCode());
        Assert::assertFalse(file_exists($project->path('var/.stamp-pre-commit')));
        Assert::assertSame("run\nrun\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-commit fingerprints a watched path that git ignores without failing')]
    public function testPreCommitLeavesIgnoredWatchedPathsOut(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['true']]]]);
        $project->write('.gitignore', "composer.lock\n");
        $project->write('composer.lock', '{}');

        $process = $project->pipeline('pre-commit');

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('pre-push runs the configured commands in order under its own stamp')]
    public function testPrePushRunsTheConfiguredCommands(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => [
            'pre-push' => ['echo first >> order', 'echo second >> order'],
        ]]]);

        $project->pipeline('pre-push');
        $project->pipeline('pre-push');

        Assert::assertSame("first\nsecond\n", file_get_contents($project->path('order')));
        Assert::assertTrue(file_exists($project->path('var/.stamp-pre-push')));
    }

    #[TestDox('pre-push runs check when it has no commands of its own')]
    public function testPrePushRunsCheckByDefault(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['echo checked >> order']]]]);

        $process = $project->pipeline('pre-push');

        Assert::assertSame(0, $process->getExitCode());
        Assert::assertSame("checked\n", file_get_contents($project->path('order')));
    }

    #[TestDox('An invalid configuration stops any pipeline before a tool runs')]
    public function testInvalidConfigurationStopsEveryPipeline(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => [
            'check' => ['touch ran'],
            'ci' => 'not a list',
        ]]]);

        $process = $project->pipeline('check');

        Assert::assertSame(2, $process->getExitCode());
        Assert::assertStringContainsString('extra.bluenostrum-dev.ci must be', $process->getErrorOutput());
        Assert::assertFalse(file_exists($project->path('ran')));
    }

    #[TestDox('An unknown pipeline prints the usage and exits 2')]
    public function testUnknownPipelinePrintsUsage(): void
    {
        $project = new Project();

        $process = $project->pipeline('deploy');

        Assert::assertSame(2, $process->getExitCode());
        Assert::assertSame(
            "Usage: bluenostrum-dev check|ci|pre-commit|pre-push|verify\n",
            $process->getErrorOutput(),
        );
    }
}
