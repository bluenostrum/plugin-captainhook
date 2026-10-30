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
            'extra' => ['bluenostrum-dev' => ['watch' => ['migrations/', 'src', 'missing/']]],
        ]);

        foreach (['src/A.php', 'lib/B.php', 'tests/CTest.php', 'migrations/V1.php', 'phpstan.neon'] as $file) {
            $project->write($file, '<?php');
        }

        Assert::assertSame(
            "src/\nlib/\ntests/\ncomposer.json\nphpstan.neon\nmigrations/\n",
            $project->config('watch')->getOutput(),
        );
    }

    #[TestDox('doctor passes when the hooks come from the package')]
    public function testDoctorPassesForAProjectOnTheSharedHooks(): void
    {
        $project = new Project();

        Assert::assertSame(0, $project->config('doctor')->getExitCode());
    }

    #[TestDox('doctor names every problem of a project that does not take its hooks from the package')]
    public function testDoctorNamesEveryProblem(): void
    {
        $project = new Project([
            'config' => ['allow-plugins' => ['captainhook/plugin-composer' => false]],
            'extra' => ['captainhook' => ['config' => 'captainhook.json']],
        ]);
        $project->write('captainhook.json', '{}');

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            'extra.captainhook.config must be "vendor/bluenostrum/plugin-captainhook/captainhook.json",'
            . " so the hooks come from bluenostrum/plugin-captainhook.\n"
            . "captainhook.json must not exist: the hooks come from vendor/bluenostrum/plugin-captainhook/captainhook.json.\n"
            . "config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor exempts the package itself, which hooks its own bin/ scripts')]
    public function testDoctorExemptsThePackageItself(): void
    {
        $project = new Project([
            'name' => 'bluenostrum/plugin-captainhook',
            'extra' => ['captainhook' => ['config' => 'captainhook.dev.json']],
        ]);

        Assert::assertSame(0, $project->config('doctor')->getExitCode());
    }

    #[TestDox('A command list that is empty or holds a multi-line entry is rejected')]
    public function testCommandListsMustHoldOneLineCommands(): void
    {
        $empty = new Project(['extra' => ['bluenostrum-dev' => ['check' => []]]]);
        $multiLine = new Project(['extra' => ['bluenostrum-dev' => ['check' => ["true\nfalse"]]]]);

        Assert::assertSame(2, $empty->config('check')->getExitCode());
        Assert::assertSame(2, $multiLine->config('check')->getExitCode());
    }
}
