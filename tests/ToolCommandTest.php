<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Composer\Commands;
use Bluenostrum\CaptainHook\Composer\CoverageCommand;
use Bluenostrum\CaptainHook\Composer\FixCommand;
use Bluenostrum\CaptainHook\Composer\LintCommand;
use Bluenostrum\CaptainHook\Composer\PhpunitCommand;
use Bluenostrum\CaptainHook\Composer\PipelineCommand;
use Bluenostrum\CaptainHook\Composer\Plugin;
use Bluenostrum\CaptainHook\Composer\PsalmCommand;
use Bluenostrum\CaptainHook\Settings;
use Composer\Command\BaseCommand;
use Composer\Composer;
use Composer\IO\NullIO;
use Composer\Plugin\Capability\CommandProvider;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_map;
use function file_get_contents;
use function sprintf;

/**
 * Each tool command runs its tool from the project's bin directory; the tests put a script there
 * that logs its arguments, so what the command passes is what the log holds.
 */
#[CoversClass(Commands::class)]
#[CoversClass(Plugin::class)]
#[CoversClass(PipelineCommand::class)]
#[CoversClass(CoverageCommand::class)]
#[CoversClass(FixCommand::class)]
#[CoversClass(LintCommand::class)]
#[CoversClass(PhpunitCommand::class)]
#[CoversClass(PsalmCommand::class)]
#[CoversClass(Settings::class)]
final class ToolCommandTest extends TestCase
{
    /** A tool that logs its arguments and the XDEBUG_MODE it runs under to <tool>.log. */
    private const string TOOL = "<?php\n\nfile_put_contents(__DIR__ . '/../../%s.log', getenv('XDEBUG_MODE') . ': '"
        . " . implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n";

    /** @param array<string, mixed> $composer */
    private function project(array $composer = [], string ...$tools): Project
    {
        $project = new Project($composer);

        foreach ($tools as $tool) {
            $project->write('vendor/bin/' . $tool, sprintf(self::TOOL, $tool));
        }

        return $project;
    }

    #[TestDox('coverage runs phpunit.xml.dist with an HTML report under var/coverage and Xdebug in coverage mode')]
    public function testCoverageRunsWithAReport(): void
    {
        $project = $this->project([], 'phpunit');

        $process = $project->run('coverage');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame(
            "coverage: --configuration phpunit.xml.dist --coverage-html var/coverage\n",
            file_get_contents($project->path('phpunit.log')),
        );
    }

    #[TestDox('fix passes with nothing to run when no fixer plugin is installed')]
    public function testFixPassesWithoutFixers(): void
    {
        $process = $this->project()->run('fix');

        Assert::assertSame(0, $process->getExitCode());

        Assert::assertSame(
            "Nothing to fix: neither bluenostrum/plugin-rector nor bluenostrum/plugin-phpcs is installed.\n",
            $process->getOutput(),
        );
    }

    #[TestDox('fix runs rector --fix then phpcs --fix through Composer, for the plugins installed')]
    public function testFixRunsTheInstalledFixers(): void
    {
        $project = $this->project();

        $project->install([
            'bluenostrum/plugin-phpcs' => ['verify' => ['phpcs']],
            'bluenostrum/plugin-rector' => ['verify' => ['rector']],
        ]);

        $process = $project->run('fix');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame("rector --fix\nphpcs --fix\n", $project->log());
    }

    #[TestDox('lint passes a project with nothing to lint')]
    public function testLintPassesWithNoPaths(): void
    {
        $process = $this->project()->run('lint');

        Assert::assertSame(0, $process->getExitCode());

        Assert::assertSame("Nothing to lint: the project declares no path that exists.\n", $process->getOutput());
    }

    #[TestDox('lint runs parallel-lint over the autoload paths and conventional directories that exist')]
    public function testLintRunsParallelLintOverTheProjectPaths(): void
    {
        $project = $this->project([
            'autoload' => ['psr-4' => ['Acme\\' => './src/'], 'files' => ['helpers.php']],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests']],
        ], 'parallel-lint');

        foreach (['src/A.php', 'tests/ATest.php', 'bin/console', 'public/index.php'] as $file) {
            $project->write($file, '<?php');
        }

        $process = $project->run('lint');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame("off: src tests bin public\n", file_get_contents($project->path('parallel-lint.log')));
    }

    #[TestDox('phpunit runs phpunit.xml.dist without coverage on the configured suite, and --fail-on-skipped')]
    public function testPhpunitRunsTheConfiguredSuite(): void
    {
        $project = $this->project(['extra' => ['bluenostrum' => ['phpunit' => ['testsuite' => 'unit']]]], 'phpunit');

        $project->run('phpunit');

        $project->run('phpunit', ['--fail-on-skipped']);

        Assert::assertSame(
            "off: --configuration phpunit.xml.dist --no-coverage --testsuite=unit\n"
            . "off: --configuration phpunit.xml.dist --no-coverage --testsuite=unit --fail-on-skipped\n",
            file_get_contents($project->path('phpunit.log')),
        );
    }

    #[TestDox('The plugin provides every command')]
    public function testProvidesTheCommands(): void
    {
        $plugin = new Plugin();

        $composer = new Composer();

        $plugin->activate($composer, new NullIO());

        $plugin->deactivate($composer, new NullIO());

        $plugin->uninstall($composer, new NullIO());

        Assert::assertSame([CommandProvider::class => Commands::class], $plugin->getCapabilities());

        Assert::assertSame(
            ['verify', 'ci', 'pre-commit', 'pre-push', 'doctor', 'lint', 'psalm', 'phpunit', 'coverage', 'fix'],
            array_map(
                static fn (BaseCommand $command): string|null => $command->getName(),
                new Commands()->getCommands(),
            ),
        );
    }

    #[TestDox('psalm runs on psalm.xml with Xdebug off')]
    public function testPsalmRunsOnTheProjectConfiguration(): void
    {
        $project = $this->project([], 'psalm');

        $process = $project->run('psalm');

        Assert::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame("off: --config psalm.xml\n", file_get_contents($project->path('psalm.log')));
    }

    #[TestDox('Malformed PHPUnit settings are refused with every problem')]
    public function testRefusesMalformedPhpunitSettings(): void
    {
        $project = $this->project([
            'extra' => ['bluenostrum' => ['phpunit' => ['testsuite' => '', 'suite' => 'unit']]],
        ]);

        $process = $project->run('phpunit');

        Assert::assertSame(2, $process->getExitCode());

        Assert::assertSame(
            $project->path('composer.json') . " holds settings the pipelines cannot run with:\n"
            . "- extra.bluenostrum.phpunit.suite is no setting: the only one is \"testsuite\".\n"
            . "- extra.bluenostrum.phpunit.testsuite must name the test suite phpunit and infection run.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('Malformed pipeline settings are refused with every problem')]
    public function testRefusesMalformedPipelineSettings(): void
    {
        $project = $this->project([
            'extra' => [
                'bluenostrum' => [
                    'captainhook' => [
                        'verify' => ["true\nfalse"],
                        'ci' => ['first' => 'true'],
                        'pre-push' => [],
                        'watch' => [1],
                        'run' => [],
                    ],
                ],
            ],
        ]);

        $process = $project->run('doctor');

        Assert::assertSame(2, $process->getExitCode());

        Assert::assertSame(
            $project->path('composer.json') . " holds settings the pipelines cannot run with:\n"
            . "- extra.bluenostrum.captainhook.run is no setting: the settings are verify, ci, pre-push and watch.\n"
            . "- extra.bluenostrum.captainhook.verify holds an entry that is not a one-line command.\n"
            . "- extra.bluenostrum.captainhook.ci must be a list of commands.\n"
            . "- extra.bluenostrum.captainhook.pre-push must be a non-empty list of commands.\n"
            . "- extra.bluenostrum.captainhook.watch must hold paths only.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('A tool command fails naming the package to require when the tool is not installed')]
    public function testToolCommandRequiresTheTool(): void
    {
        $project = $this->project();

        $project->write('src/A.php', '<?php');

        $process = $project->run('psalm');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertSame(
            $project->path('vendor/bin') . "/psalm is missing: composer require --dev vimeo/psalm.\n",
            $process->getErrorOutput(),
        );
    }
}
