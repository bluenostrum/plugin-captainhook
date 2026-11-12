<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests\Composer;

use Bluenostrum\CaptainHook\Command;
use Bluenostrum\CaptainHook\Composer\CiCommand;
use Bluenostrum\CaptainHook\Composer\Context;
use Bluenostrum\CaptainHook\Composer\DoctorCommand;
use Bluenostrum\CaptainHook\Composer\FixCommand;
use Bluenostrum\CaptainHook\Composer\LintCommand;
use Bluenostrum\CaptainHook\Composer\PipelineCommand;
use Bluenostrum\CaptainHook\Composer\VerifyCommand;
use Bluenostrum\CaptainHook\Tests\Project;
use Bluenostrum\CaptainHook\Tests\Ran;
use Composer\IO\BufferIO;
use Composer\Util\Platform;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function array_slice;
use function chdir;
use function file_get_contents;
use function getcwd;
use function is_string;
use function mkdir;
use function rmdir;
use function sprintf;

/**
 * The commands run in-process, as Composer runs them, on the paths that stop before a tool runs:
 * a refused project, a doctor that fails, nothing to fix or lint, a missing tool.
 */
#[CoversClass(PipelineCommand::class)]
#[CoversClass(DoctorCommand::class)]
#[CoversClass(VerifyCommand::class)]
#[CoversClass(CiCommand::class)]
#[CoversClass(FixCommand::class)]
#[CoversClass(LintCommand::class)]
#[CoversClass(Context::class)]
final class PipelineCommandTest extends TestCase
{
    private const string FAKE_COMPOSER = __DIR__ . '/../bin/composer';

    private const string LAYOUT = 'lib/ is not a standard root directory: the root holds only bin/, config/, docs/,'
        . ' public/, resources/, src/, tests/; move it under resources/.';

    private string $directory = '';

    private string|false $binary = false;

    #[Override]
    protected function setUp(): void
    {
        $directory = getcwd();

        $this->directory = is_string($directory) ? $directory : __DIR__;

        $binary = Platform::getEnv('COMPOSER_BINARY');

        $this->binary = is_string($binary) ? $binary : false;

        Platform::putEnv('COMPOSER_BINARY', self::FAKE_COMPOSER);
    }

    #[Override]
    protected function tearDown(): void
    {
        chdir($this->directory);

        if ($this->binary === false) {
            Platform::clearEnv('COMPOSER_BINARY');

            return;
        }

        Platform::putEnv('COMPOSER_BINARY', $this->binary);
    }

    #[TestDox('A command stops with exit 2 on settings the pipelines cannot run with')]
    public function testACommandStopsOnInvalidSettings(): void
    {
        $project = new Project(['extra' => ['bluenostrum' => ['captainhook' => ['watch' => 'docs/']]]]);

        Assert::assertEquals(
            new Ran(
                2,
                sprintf(
                    "%s holds settings the pipelines cannot run with:\n- extra.bluenostrum.captainhook.watch must be"
                    . " a list of paths.\n",
                    $project->path('composer.json'),
                ),
                '',
            ),
            $project->run('doctor'),
        );
    }

    #[TestDox('A command stops with exit 2 where there is no project')]
    public function testACommandStopsWithoutAProject(): void
    {
        $project = new Project();

        $project->remove('composer.json');

        Assert::assertEquals(
            new Ran(
                2,
                sprintf("No readable composer.json in %s; run it from the project root.\n", $project->root()),
                '',
            ),
            $project->run('doctor'),
        );
    }

    #[TestDox('doctor passes, printing nothing, on a project that keeps the standard')]
    public function testDoctorPasses(): void
    {
        Assert::assertEquals(new Ran(0, '', ''), new Project()->run('doctor'));
    }

    #[TestDox('doctor, verify and ci fail on a project doctor refuses, naming each problem, before a tool runs')]
    public function testDoctorVerifyAndCiFailOnAProblem(): void
    {
        $project = new Project();

        $project->write('lib/Thing.txt', '');

        foreach (['doctor', 'verify', 'ci'] as $command) {
            Assert::assertEquals(new Ran(1, self::LAYOUT . "\n", ''), $project->run($command));
        }

        Assert::assertSame('', $project->log());
    }

    #[TestDox('fix runs Rector, then PHP_CodeSniffer, each when its plugin is installed')]
    public function testFixRunsTheInstalledFixers(): void
    {
        $phpcs = ['bluenostrum/plugin-phpcs' => ['verify' => ['phpcs']]];

        $both = new Project();

        $both->install([...$phpcs, 'bluenostrum/plugin-rector' => ['verify' => ['rector']]]);

        Assert::assertEquals(new Ran(0, '', ''), $both->run('fix'));

        Assert::assertSame("rector --fix\nphpcs --fix\n", $both->log());

        $phpcsOnly = new Project();

        $phpcsOnly->install($phpcs);

        Assert::assertEquals(new Ran(0, '', ''), $phpcsOnly->run('fix'));

        Assert::assertSame("phpcs --fix\n", $phpcsOnly->log());
    }

    #[TestDox('fix has nothing to do without the Rector and PHP_CodeSniffer plugins')]
    public function testFixWithoutThePlugins(): void
    {
        $project = new Project();

        $project->install(['bluenostrum/plugin-phpstan' => ['verify' => ['phpstan']]]);

        Assert::assertEquals(
            new Ran(
                0,
                "Nothing to fix: neither bluenostrum/plugin-rector nor bluenostrum/plugin-phpcs is installed.\n",
                '',
            ),
            $project->run('fix'),
        );
    }

    #[TestDox('lint runs parallel-lint over the paths without Xdebug, exiting as it exits')]
    public function testLintRunsTheTool(): void
    {
        $project = new Project();

        $project->write('bin/tool', '<?php');

        $project->write('public/index.php', '<?php');

        $project->write(
            'vendor/bin/parallel-lint',
            "<?php\n"
            . "file_put_contents('lint.log', getenv('XDEBUG_MODE') . ' ' . implode(' ', array_slice(\$argv, 1)));\n"
            . "echo 'linted';\n"
            . "exit(4);\n",
        );

        Assert::assertEquals(new Ran(4, '', 'linted'), $project->run('lint'));

        Assert::assertSame('off bin public', file_get_contents($project->path('lint.log')));
    }

    #[TestDox('lint has nothing to do when the project declares no path that exists')]
    public function testLintWithoutPaths(): void
    {
        Assert::assertEquals(
            new Ran(0, "Nothing to lint: the project declares no path that exists.\n", ''),
            new Project()->run('lint'),
        );
    }

    #[TestDox('lint fails, naming the package to require, when parallel-lint is not in the bin directory')]
    public function testLintWithoutTheTool(): void
    {
        $project = new Project();

        $project->write('bin/tool', '<?php');

        Assert::assertEquals(
            new Ran(
                1,
                sprintf(
                    '%s/vendor/bin/parallel-lint is missing: composer require --dev'
                    . " php-parallel-lint/php-parallel-lint.\n",
                    $project->root(),
                ),
                '',
            ),
            $project->run('lint'),
        );
    }

    #[TestDox('The context runs the pipelines through COMPOSER_BINARY, or composer when it is unset or empty')]
    public function testTheContextFindsComposer(): void
    {
        $project = new Project();

        chdir($project->root());

        $composer = $project->composerFor(new BufferIO());

        Assert::assertSame(self::FAKE_COMPOSER, Context::of($composer)->composer);

        Platform::putEnv('COMPOSER_BINARY', '');

        Assert::assertSame('composer', Context::of($composer)->composer);

        Platform::clearEnv('COMPOSER_BINARY');

        $context = Context::of($composer);

        Assert::assertSame('composer', $context->composer);

        Assert::assertSame(
            [['composer', 'audit'], ['composer', 'validate', '--strict'], ['composer', 'normalize', '--dry-run']],
            array_map(
                static fn (Command $command): array => $command->argv,
                array_slice($context->pipelines->verify(), 0, 3),
            ),
        );

        Assert::assertSame($project->root() . '/vendor/bin/phpstan', $context->tool('phpstan'));

        Assert::assertSame($project->root(), $context->project->root);
    }

    #[TestDox('The context is refused where there is no project')]
    public function testTheContextIsRefusedWithoutAProject(): void
    {
        $project = new Project();

        $project->remove('composer.json');

        chdir($project->root());

        $this->expectExceptionObject(new RuntimeException(
            sprintf('No readable composer.json in %s; run it from the project root.', $project->root()),
        ));

        Context::of($project->composerFor(new BufferIO()));
    }

    #[TestDox('The context is refused when the working directory is gone')]
    public function testTheContextIsRefusedWithoutAWorkingDirectory(): void
    {
        $project = new Project();

        $composer = $project->composerFor(new BufferIO());

        mkdir($project->path('gone'));

        chdir($project->path('gone'));

        rmdir($project->path('gone'));

        $this->expectExceptionObject(
            new RuntimeException('The working directory is gone; run it from the project root.'),
        );

        Context::of($composer);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('verify exits 128 plus the number of the signal that interrupts its run, printing nothing')]
    public function testVerifyExitsOnASignal(): void
    {
        $settings = ['verify' => ['kill -HUP $PPID; exec sleep 30']];

        $project = new Project(['extra' => ['bluenostrum' => ['captainhook' => $settings]]]);

        Assert::assertEquals(new Ran(129, '', ''), $project->run('verify'));
    }
}
