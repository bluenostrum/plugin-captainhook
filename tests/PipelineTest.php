<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Composer\CiCommand;
use Bluenostrum\CaptainHook\Composer\PreCommitCommand;
use Bluenostrum\CaptainHook\Composer\PrePushCommand;
use Bluenostrum\CaptainHook\Composer\VerifyCommand;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Runner;
use Bluenostrum\CaptainHook\Stamp;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function chmod;
use function file_get_contents;
use function getenv;
use function is_string;
use function scandir;
use function sprintf;
use function str_repeat;
use function trim;

#[CoversClass(VerifyCommand::class)]
#[CoversClass(CiCommand::class)]
#[CoversClass(PreCommitCommand::class)]
#[CoversClass(PrePushCommand::class)]
#[CoversClass(Pipelines::class)]
#[CoversClass(Runner::class)]
#[CoversClass(Stamp::class)]
final class PipelineTest extends TestCase
{
    /** What verify logs on the fake Composer for a project without PHP code and without plugins. */
    private const string SHARED = "audit\nlint\nnormalize --dry-run\nvalidate --strict\n";

    /** The plugins declaring their commands, as the tests install them. */
    private const array PLUGINS = [
        'bluenostrum/plugin-rector' => ['settings' => 'rector', 'verify' => ['rector']],
        'bluenostrum/plugin-phpstan' => ['settings' => 'phpstan', 'verify' => ['phpstan']],
        'bluenostrum/plugin-psalm' => ['settings' => 'psalm', 'verify' => ['psalm']],
        'bluenostrum/plugin-phpunit' => ['settings' => 'phpunit', 'verify' => ['phpunit']],
        'bluenostrum/plugin-infection' => ['ci' => ['infection']],
        'bluenostrum/plugin-phpcs' => ['settings' => 'phpcs', 'verify' => ['phpcs']],
        'bluenostrum/plugin-dependency-analyser' => ['settings' => 'dependency-analyser', 'verify' => ['deps']],
    ];

    /** A git that logs each check-ignore call to $GIT_CALLS, then runs the real one. */
    private const string GIT = <<<'BASH'
        #!/usr/bin/env bash
        if [ "$1" = check-ignore ]; then printf '%s\n' "$*" >> "$GIT_CALLS"; fi
        exec "$REAL_GIT" "$@"

        BASH;

    /** @param array<string, mixed> $settings extra.bluenostrum.captainhook */
    private function project(array $settings = [], bool $git = true): Project
    {
        return new Project(['extra' => ['bluenostrum' => ['captainhook' => $settings]]], $git);
    }

    #[TestDox('verify prints the logs of passing commands too under VERIFY_VERBOSE=1')]
    public function testCheckPrintsPassingLogsWhenVerbose(): void
    {
        $project = $this->project(['verify' => ['echo shown']]);

        $process = $project->run('verify', environment: ['VERIFY_VERBOSE' => '1']);

        Assert::assertStringContainsString("[ok]   echo shown (0s)\nshown\nAll 5 passed.\n", $process->getOutput());
    }

    #[TestDox('verify prints the log of each failed command and names the failed tools')]
    public function testCheckReportsFailedToolsWithTheirLogs(): void
    {
        $project = $this->project(['verify' => ['echo broken; exit 3', 'true']]);

        $process = $project->run('verify', environment: ['FAKE_COMPOSER_FAILS' => 'lint']);

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertStringContainsString("[fail] composer lint (0s)\nbroken\n", $process->getOutput());

        Assert::assertStringContainsString("[fail] echo broken; exit 3 (0s)\nbroken\n", $process->getOutput());

        Assert::assertStringEndsWith("2 of 6 failed: lint, echo\n", $process->getOutput());
    }

    #[TestDox('verify runs no command when doctor fails, even with commands configured')]
    public function testCheckRunsNothingWhenDoctorFails(): void
    {
        $project = new Project([
            'extra' => [
                'captainhook' => ['config' => 'captainhook.json'],
                'bluenostrum' => ['captainhook' => ['verify' => ['touch ran']]],
            ],
        ]);

        $process = $project->run('verify');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertFileDoesNotExist($project->path('ran'));

        Assert::assertSame('', $project->log());
    }

    #[TestDox("verify runs the plugins' commands in the tools' order")]
    public function testCheckRunsThePluginCommands(): void
    {
        $project = $this->project();

        $project->install(self::PLUGINS);

        $project->write('.gitignore', "/var/\n/vendor/\n");

        $project->composer(['autoload' => ['psr-4' => ['Acme\\' => 'src/']]]);

        $project->write('src/Thing.php', '<?php');

        $process = $project->run('verify');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        Assert::assertSame(
            "[ok]   composer audit (0s)\n[ok]   composer validate --strict (0s)\n"
            . "[ok]   composer normalize --dry-run (0s)\n[ok]   composer lint (0s)\n[ok]   composer deps (0s)\n"
            . "[ok]   composer phpcs (0s)\n[ok]   composer rector (0s)\n[ok]   composer phpstan (0s)\n"
            . "[ok]   composer psalm (0s)\n[ok]   composer phpunit (0s)\nAll 10 passed.\n",
            $process->getOutput(),
        );
    }

    #[TestDox("verify runs Composer's checks, lint and the project's additions at once, and ends with a summary")]
    public function testCheckRunsTheSharedCommandsAndTheAdditions(): void
    {
        $project = $this->project(['verify' => ['true', 'echo hidden']]);

        $process = $project->run('verify');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame(
            "[ok]   composer audit (0s)\n[ok]   composer validate --strict (0s)\n"
            . "[ok]   composer normalize --dry-run (0s)\n[ok]   composer lint (0s)\n[ok]   true (0s)\n"
            . "[ok]   echo hidden (0s)\nAll 6 passed.\n",
            $process->getOutput(),
        );

        Assert::assertSame(self::SHARED, $project->logged());
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('verify stops its commands and what they started on $signal, exiting $status')]
    #[TestWith(['INT', 130])]
    #[TestWith(['TERM', 143])]
    #[TestWith(['HUP', 129])]
    public function testCheckStopsItsCommandsOnASignal(string $signal, int $status): void
    {
        $project = $this->project([
            'verify' => [
                'sleep 30 & echo $! > child.part; mv child.part child;'
                . ' echo $PPID > php.part; mv php.part php; wait',
            ],
        ]);

        $process = $project->start('verify');

        try {
            $ready = new Process(
                ['bash', '-c', 'for _ in $(seq 1000); do [ -e php ] && exit 0; sleep 0.01; done; exit 1'],
                $project->root(),
            );

            Assert::assertSame(0, $ready->run(), $process->getErrorOutput() . $process->getOutput());

            new Process(['kill', '-s', $signal, trim((string) file_get_contents($project->path('php')))])->mustRun();

            Assert::assertSame($status, $process->wait(), $process->getErrorOutput() . $process->getOutput());

            Assert::assertSame('', $process->getOutput());
        } finally {
            $process->stop(0);
        }

        $alive = new Process([
            'bash',
            '-c',
            'for _ in $(seq 100); do kill -0 "$1" 2>/dev/null || exit 1; sleep 0.01; done; kill -KILL "$1"',
            'alive',
            trim((string) file_get_contents($project->path('child'))),
        ]);

        Assert::assertSame(1, $alive->run());
    }

    #[TestDox("ci runs verify's commands, the ci additions and the plugins' ci commands in order, and stops at a fail")]
    public function testCiRunsInOrderAndStopsAtTheFirstFailure(): void
    {
        $project = $this->project([
            'verify' => ['echo one >> order'],
            'ci' => ['echo two >> order', 'exit 4', 'echo four >> order'],
        ]);

        $project->install(['bluenostrum/plugin-infection' => ['ci' => ['infection']]]);

        $process = $project->run('ci');

        Assert::assertSame(4, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame("one\ntwo\n", file_get_contents($project->path('order')));

        Assert::assertSame("audit\nvalidate --strict\nnormalize --dry-run\nlint\n", $project->log());
    }

    #[TestDox('ci runs no command when doctor fails')]
    public function testCiRunsNothingWhenDoctorFails(): void
    {
        $project = new Project(['extra' => ['bluenostrum' => ['captainhook' => ['ci' => ['touch ran']]]]]);

        $project->write('captainhook.json', '{}');

        $process = $project->run('ci');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertFileDoesNotExist($project->path('ran'));
    }

    #[TestDox("ci runs the plugins' ci commands last")]
    public function testCiRunsThePluginCiCommandsLast(): void
    {
        $project = $this->project(['ci' => ['echo addition >> order']]);

        $project->install(['bluenostrum/plugin-infection' => ['ci' => ['infection']]]);

        $process = $project->run('ci');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame("audit\nvalidate --strict\nnormalize --dry-run\nlint\ninfection\n", $project->log());
    }

    #[TestDox('Malformed settings stop any pipeline before a tool runs')]
    public function testInvalidSettingsStopEveryPipeline(): void
    {
        $project = $this->project(['verify' => ['touch ran'], 'ci' => 'not a list']);

        $process = $project->run('verify');

        Assert::assertSame(2, $process->getExitCode());

        Assert::assertSame(
            $project->path('composer.json') . " holds settings the pipelines cannot run with:\n"
            . "- extra.bluenostrum.captainhook.ci must be a list of commands.\n",
            $process->getErrorOutput(),
        );

        Assert::assertFileDoesNotExist($project->path('ran'));
    }

    #[TestDox('pre-commit asks git once which watched paths it ignores, whatever characters their names hold')]
    public function testPreCommitAsksGitOnceForTheIgnoredPaths(): void
    {
        $project = $this->project([
            'verify' => ['echo run >> runs'],
            'watch' => ['kept file', "kept\nname", 'ignored file', "ignored\nname"],
        ]);

        $project->write('.gitignore', "/var/\n/vendor/\nignored*\n");

        foreach (['kept file', "kept\nname", 'ignored file', "ignored\nname"] as $path) {
            $project->write($path, 'first');
        }

        $project->write('var/fake/git', self::GIT);

        chmod($project->path('var/fake/git'), 0o755);

        $path = getenv('PATH');

        $environment = [
            'PATH' => $project->path('var/fake') . ':' . __DIR__ . '/bin:' . (is_string($path) ? $path : ''),
            'REAL_GIT' => (string) new ExecutableFinder()->find('git'),
            'GIT_CALLS' => $project->path('var/git-calls'),
        ];

        $first = $project->run('pre-commit', environment: $environment);

        Assert::assertSame(0, $first->getExitCode(), $first->getErrorOutput());

        $project->write("ignored\nname", 'changed');

        $project->write('ignored file', 'changed');

        $project->run('pre-commit', environment: $environment);

        $project->write("kept\nname", 'changed');

        $project->run('pre-commit', environment: $environment);

        $project->write('kept file', 'changed');

        $project->run('pre-commit', environment: $environment);

        Assert::assertSame("run\nrun\nrun\n", file_get_contents($project->path('runs')));

        Assert::assertSame(
            str_repeat("check-ignore --stdin -z\n", 4),
            file_get_contents($project->path('var/git-calls')),
        );
    }

    #[TestDox('pre-commit still skips when only an unwatched file changes')]
    public function testPreCommitIgnoresUnwatchedChanges(): void
    {
        $project = $this->project(['verify' => ['echo run >> runs']]);

        $project->run('pre-commit');

        $project->write('README.md', 'docs only');

        $project->run('pre-commit');

        Assert::assertSame("run\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-commit fingerprints a watched path that git ignores without failing')]
    public function testPreCommitLeavesIgnoredWatchedPathsOut(): void
    {
        $project = $this->project(['verify' => ['true']]);

        $project->write('.gitignore', "composer.lock\n");

        $project->write('composer.lock', '{}');

        $process = $project->run('pre-commit');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    #[TestDox('pre-commit removes its scratch index, leaving only the stamp under var/')]
    public function testPreCommitRemovesItsScratchIndex(): void
    {
        $project = $this->project(['verify' => ['true']]);

        $project->run('pre-commit');

        Assert::assertSame(['.', '..', '.stamp-pre-commit'], scandir($project->path('var')));
    }

    #[TestDox('pre-commit runs verify again once a watched file changes')]
    public function testPreCommitRunsAgainWhenAWatchedFileChanges(): void
    {
        $project = new Project([
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
            'extra' => ['bluenostrum' => ['captainhook' => ['verify' => ['echo run >> runs']]]],
        ]);

        $project->write('tests/ThingTest.php', '<?php');

        $project->run('pre-commit');

        $project->write('tests/ThingTest.php', '<?php // changed');

        $project->run('pre-commit');

        Assert::assertSame("run\nrun\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-commit skips verify when no watched path changed since its last pass')]
    public function testPreCommitSkipsWhenNothingWatchedChanged(): void
    {
        $project = $this->project(['verify' => ['echo run >> runs']]);

        $project->run('pre-commit');

        $second = $project->run('pre-commit');

        Assert::assertSame("run\n", file_get_contents($project->path('runs')));

        Assert::assertSame("No changes since the last successful pre-commit run; skipping.\n", $second->getOutput());
    }

    #[TestDox('pre-commit leaves no stamp when verify fails, so the next run tries again')]
    public function testPreCommitWritesNoStampWhenCheckFails(): void
    {
        $project = $this->project(['verify' => ['echo run >> runs; false']]);

        $first = $project->run('pre-commit');

        $project->run('pre-commit');

        Assert::assertSame(1, $first->getExitCode());

        Assert::assertFileDoesNotExist($project->path('var/.stamp-pre-commit'));

        Assert::assertSame("run\nrun\n", file_get_contents($project->path('runs')));
    }

    #[TestDox('pre-push runs verify when it has no commands of its own')]
    public function testPrePushRunsCheckByDefault(): void
    {
        $project = $this->project(['verify' => ['echo checked >> order']]);

        $process = $project->run('pre-push');

        Assert::assertSame(0, $process->getExitCode());

        Assert::assertSame("checked\n", file_get_contents($project->path('order')));

        Assert::assertSame(self::SHARED, $project->logged());
    }

    #[TestDox('pre-push runs the configured commands in order under its own stamp')]
    public function testPrePushRunsTheConfiguredCommands(): void
    {
        $project = $this->project(['pre-push' => ['composer verify', 'echo first >> order', 'echo second >> order']]);

        $project->run('pre-push');

        $project->run('pre-push');

        Assert::assertSame("first\nsecond\n", file_get_contents($project->path('order')));

        Assert::assertSame("verify\n", $project->log());

        Assert::assertFileExists($project->path('var/.stamp-pre-push'));
    }

    #[TestDox('Settings left under the old extra.bluenostrum-dev key stop every pipeline, with the fix')]
    public function testSettingsUnderTheOldKeyAreRefused(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['verify' => ['true']]]]);

        $process = $project->run('doctor');

        Assert::assertSame(2, $process->getExitCode());

        Assert::assertSame(
            $project->path('composer.json') . " holds settings the pipelines cannot run with:\n"
            . "- extra.bluenostrum-dev moved to extra.bluenostrum.captainhook: move the settings there.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('pre-commit and pre-push refuse to run outside a git work tree, every time, and stamp nothing')]
    #[TestWith(['pre-commit'])]
    #[TestWith(['pre-push'])]
    public function testStampedPipelinesFailOutsideAGitWorkTree(string $pipeline): void
    {
        $project = $this->project(['verify' => ['echo run >> runs']], git: false);

        $first = $project->run($pipeline);

        $second = $project->run($pipeline);

        Assert::assertSame(2, $first->getExitCode());

        Assert::assertSame(2, $second->getExitCode());

        Assert::assertSame(
            sprintf("%s needs a git work tree; run it from the project root.\n", $pipeline),
            $second->getErrorOutput(),
        );

        Assert::assertFileDoesNotExist($project->path('runs'));

        Assert::assertFileDoesNotExist($project->path(sprintf('var/.stamp-%s', $pipeline)));
    }
}
