<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversFile(__DIR__ . '/../src/config.php')]
final class ConfigTest extends TestCase
{
    #[TestDox('check defaults to every standard tool when the project configures none')]
    public function testCheckDefaultsToTheStandardTools(): void
    {
        $project = new Project();

        Assert::assertSame(
            "composer audit\ncomposer validate --strict\ncomposer normalize --dry-run\ncomposer lint\n"
            . "composer deps\ncomposer phpcs\ncomposer rector\ncomposer phpstan\ncomposer psalm\ncomposer phpunit\n",
            $project->config('check')->getOutput(),
        );
    }

    #[TestDox('pre-push defaults to calling check back through the pipeline')]
    public function testPrePushDefaultsToCheck(): void
    {
        $project = new Project();

        Assert::assertSame("\"\$BLUENOSTRUM_DEV\" check\n", $project->config('pre-push')->getOutput());
    }

    #[TestDox('watch lists the autoload directories, the standard files and the extra paths that exist, each once')]
    public function testWatchListsExistingAutoloadDirectoriesAndFiles(): void
    {
        $project = new Project([
            'autoload' => [
                'psr-4' => ['Acme\\' => ['./src', 'lib/']],
                'classmap' => ['legacy/'],
            ],
            'autoload-dev' => [
                'psr-4' => ['Acme\\Tests\\' => 'tests/', 'Acme\\Data\\' => 'data/'],
            ],
            'extra' => ['bluenostrum' => ['captainhook' => ['watch' => ['migrations/', 'src', 'missing/']]]],
        ]);

        foreach (['src/A.php', 'lib/B.php', 'tests/CTest.php', 'migrations/V1.php', 'composer-dependency-analyser.php', 'phpstan.neon'] as $file) {
            $project->write($file, '<?php');
        }

        Assert::assertSame(
            "src/\nlib/\ntests/\ncomposer.json\ncomposer-dependency-analyser.php\nphpstan.neon\nmigrations/\n",
            $project->config('watch')->getOutput(),
        );
    }

    #[TestDox('A command list that is empty or holds a multi-line entry is rejected')]
    public function testCommandListsMustHoldOneLineCommands(): void
    {
        $empty = new Project(['extra' => ['bluenostrum' => ['captainhook' => ['check' => []]]]]);
        $multiLine = new Project(['extra' => ['bluenostrum' => ['captainhook' => ['check' => ["true\nfalse"]]]]]);

        Assert::assertSame(2, $empty->config('check')->getExitCode());
        Assert::assertSame(2, $multiLine->config('check')->getExitCode());
    }

    #[TestDox('Settings left under the old extra.bluenostrum-dev key stop every pipeline, with the fix')]
    public function testSettingsUnderTheOldKeyAreRefused(): void
    {
        $project = new Project(['extra' => ['bluenostrum-dev' => ['check' => ['true']]]]);

        foreach (['check', 'ci', 'pre-push', 'watch'] as $key) {
            $process = $project->config($key);

            Assert::assertSame(2, $process->getExitCode());
            Assert::assertSame(
                "bluenostrum-dev: extra.bluenostrum-dev moved to extra.bluenostrum.captainhook: move the settings there.\n",
                $process->getErrorOutput(),
            );
        }
    }

    #[TestDox('Settings that are no object are refused')]
    public function testSettingsMustBeAnObject(): void
    {
        $process = new Project(['extra' => ['bluenostrum' => ['captainhook' => 'check']]])->config('check');

        Assert::assertSame(2, $process->getExitCode());
        Assert::assertSame(
            "bluenostrum-dev: extra.bluenostrum.captainhook must be an object of settings.\n",
            $process->getErrorOutput(),
        );
    }
}
