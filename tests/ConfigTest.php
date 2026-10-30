<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function sprintf;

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

    #[TestDox('verify passes when the hooks come from the package')]
    public function testVerifyPassesForAProjectOnTheSharedHooks(): void
    {
        $project = new Project();

        Assert::assertSame(0, $project->config('verify')->getExitCode());
    }

    #[TestDox('verify names every problem of a project that does not take its hooks from the package')]
    public function testVerifyNamesEveryProblem(): void
    {
        $project = new Project([
            'config' => ['allow-plugins' => ['captainhook/plugin-composer' => false]],
            'extra' => ['captainhook' => ['config' => 'captainhook.json']],
        ]);
        $project->write('captainhook.json', '{}');

        $process = $project->config('verify');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            'extra.captainhook.config must be "vendor/bluenostrum/plugin-captainhook/captainhook.json",'
            . " so the hooks come from bluenostrum/plugin-captainhook.\n"
            . "captainhook.json must not exist: the hooks come from vendor/bluenostrum/plugin-captainhook/captainhook.json.\n"
            . "config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('verify accepts the standard root directories, dot directories and what git ignores')]
    public function testVerifyAcceptsTheStandardLayout(): void
    {
        $project = new Project();

        foreach (['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests', '.github', 'var', 'vendor'] as $directory) {
            $project->write(sprintf('%s/file', $directory), '');
        }

        Assert::assertSame(0, $project->config('verify')->getExitCode());
    }

    #[TestDox('verify names each root directory outside the standard layout, tracked or not, in order')]
    public function testVerifyNamesEveryOtherRootDirectory(): void
    {
        $project = new Project();
        $project->write('migrations/Version1.php', '');
        $project->write('docker/Dockerfile', '');
        $project->write('src/Thing.php', '');

        $process = $project->config('verify');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            'docker/ is not a standard root directory: the root holds only bin/, config/, docs/, public/,'
            . " resources/, src/, tests/; move it under resources/.\n"
            . 'migrations/ is not a standard root directory: the root holds only bin/, config/, docs/, public/,'
            . " resources/, src/, tests/; move it under resources/.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('verify fails outside a git work tree, where it cannot check the layout')]
    public function testVerifyFailsOutsideAGitWorkTree(): void
    {
        $project = new Project(git: false);

        $process = $project->config('verify');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            "the project must be a git work tree with files in it, so verify can check its layout.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('verify exempts the package itself, which hooks its own bin/ scripts')]
    public function testVerifyExemptsThePackageItself(): void
    {
        $project = new Project([
            'name' => 'bluenostrum/plugin-captainhook',
            'extra' => ['captainhook' => ['config' => 'captainhook.dev.json']],
        ]);

        Assert::assertSame(0, $project->config('verify')->getExitCode());
    }

    #[TestDox('verifiers lists the bin/verify of each bluenostrum package under the configured vendor directory, in name order, and no other vendor\'s')]
    public function testVerifiersListsTheBluenostrumScriptsUnderTheVendorDirectory(): void
    {
        $project = new Project(['config' => ['vendor-dir' => 'lib/vendor']]);
        $project->write('lib/vendor/bluenostrum/plugin-b/bin/verify', '<?php');
        $project->write('lib/vendor/bluenostrum/plugin-a/bin/verify', '<?php');
        $project->write('lib/vendor/bluenostrum/plugin-c/README.md', '');
        $project->write('lib/vendor/acme/tool/bin/verify', '<?php');
        $project->write('vendor/bluenostrum/plugin-d/bin/verify', '<?php');

        $process = $project->config('verifiers');

        Assert::assertSame(0, $process->getExitCode());
        Assert::assertSame(
            "lib/vendor/bluenostrum/plugin-a/bin/verify\nlib/vendor/bluenostrum/plugin-b/bin/verify\n",
            $process->getOutput(),
        );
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
