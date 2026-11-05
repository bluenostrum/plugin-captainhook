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
use Composer\Composer;
use Composer\Config;
use Composer\EventDispatcher\EventDispatcher;
use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Package\RootPackage;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Util\HttpDownloader;
use Composer\Util\Platform;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

use function array_map;
use function array_slice;
use function chdir;
use function file_get_contents;
use function getcwd;
use function is_string;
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

    /** Composer as it runs in the project: its configuration, with the tools under tools/, and the packages installed. */
    private function composer(Project $project, Package ...$installed): Composer
    {
        $io = new BufferIO();

        $config = new Config(false, $project->root());

        $config->merge(['config' => ['bin-dir' => 'tools']]);

        $manager = new RepositoryManager($io, $config, new HttpDownloader($io, $config));

        $manager->setLocalRepository(new InstalledArrayRepository($installed));

        $composer = new Composer();

        $composer->setConfig($config);

        $composer->setRepositoryManager($manager);

        $composer->setPackage(new RootPackage('acme/project', '1.0.0.0', '1.0.0'));

        $composer->setEventDispatcher(new EventDispatcher($composer, $io));

        return $composer;
    }

    /**
     * Runs the command in the project, as Composer would.
     *
     * @return array{int, string} its exit code and what it printed
     */
    private function perform(PipelineCommand $command, Project $project, Package ...$installed): array
    {
        chdir($project->root());

        $io = new BufferIO();

        $command->setComposer($this->composer($project, ...$installed));

        $command->setIO($io);

        $status = $command->run(new ArrayInput([]), new NullOutput());

        return [$status, $io->getOutput()];
    }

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

        Assert::assertSame(
            [
                2,
                sprintf(
                    "%s holds settings the pipelines cannot run with:\n- extra.bluenostrum.captainhook.watch must be"
                    . " a list of paths.\n",
                    $project->path('composer.json'),
                ),
            ],
            $this->perform(new DoctorCommand(), $project),
        );
    }

    #[TestDox('A command stops with exit 2 where there is no project')]
    public function testACommandStopsWithoutAProject(): void
    {
        $project = new Project();

        $project->remove('composer.json');

        [$status, $output] = $this->perform(new DoctorCommand(), $project);

        Assert::assertSame(2, $status);

        Assert::assertSame(
            sprintf("No readable composer.json in %s; run it from the project root.\n", $project->root()),
            $output,
        );
    }

    #[TestDox('doctor passes, printing nothing, on a project that keeps the standard')]
    public function testDoctorPasses(): void
    {
        Assert::assertSame([0, ''], $this->perform(new DoctorCommand(), new Project()));
    }

    #[TestDox('doctor, verify and ci fail on a project doctor refuses, naming each problem, before a tool runs')]
    public function testDoctorVerifyAndCiFailOnAProblem(): void
    {
        $project = new Project();

        $project->write('lib/Thing.txt', '');

        foreach ([new DoctorCommand(), new VerifyCommand(), new CiCommand()] as $command) {
            Assert::assertSame([1, self::LAYOUT . "\n"], $this->perform($command, $project));
        }

        Assert::assertSame('', $project->log());
    }

    #[TestDox('fix runs Rector, then PHP_CodeSniffer, each when its plugin is installed')]
    public function testFixRunsTheInstalledFixers(): void
    {
        $phpcs = new Package('bluenostrum/plugin-phpcs', '2.0.0.0', '2.0.0');

        $phpcs->setExtra(['bluenostrum' => ['plugin' => ['verify' => ['phpcs']]]]);

        $rector = new Package('bluenostrum/plugin-rector', '2.0.0.0', '2.0.0');

        $rector->setExtra(['bluenostrum' => ['plugin' => ['verify' => ['rector']]]]);

        $both = new Project();

        Assert::assertSame([0, ''], $this->perform(new FixCommand(), $both, $phpcs, $rector));

        Assert::assertSame("rector --fix\nphpcs --fix\n", $both->log());

        $phpcsOnly = new Project();

        Assert::assertSame([0, ''], $this->perform(new FixCommand(), $phpcsOnly, clone $phpcs));

        Assert::assertSame("phpcs --fix\n", $phpcsOnly->log());
    }

    #[TestDox('fix has nothing to do without the Rector and PHP_CodeSniffer plugins')]
    public function testFixWithoutThePlugins(): void
    {
        $installed = new Package('bluenostrum/plugin-phpstan', '2.0.0.0', '2.0.0');

        $installed->setExtra(['bluenostrum' => ['plugin' => ['verify' => ['phpstan']]]]);

        Assert::assertSame(
            [0, "Nothing to fix: neither bluenostrum/plugin-rector nor bluenostrum/plugin-phpcs is installed.\n"],
            $this->perform(new FixCommand(), new Project(), $installed),
        );
    }

    #[TestDox('lint runs parallel-lint over the paths without Xdebug, exiting as it exits')]
    public function testLintRunsTheTool(): void
    {
        $project = new Project();

        $project->write('bin/tool', '<?php');

        $project->write('public/index.php', '<?php');

        $project->write(
            'tools/parallel-lint',
            "<?php\n"
            . "file_put_contents('lint.log', getenv('XDEBUG_MODE') . ' ' . implode(' ', array_slice(\$argv, 1)));\n"
            . "exit(4);\n",
        );

        Assert::assertSame([4, ''], $this->perform(new LintCommand(), $project));

        Assert::assertSame('off bin public', file_get_contents($project->path('lint.log')));
    }

    #[TestDox('lint has nothing to do when the project declares no path that exists')]
    public function testLintWithoutPaths(): void
    {
        Assert::assertSame(
            [0, "Nothing to lint: the project declares no path that exists.\n"],
            $this->perform(new LintCommand(), new Project()),
        );
    }

    #[TestDox('lint fails, naming the package to require, when parallel-lint is not in the bin directory')]
    public function testLintWithoutTheTool(): void
    {
        $project = new Project();

        $project->write('bin/tool', '<?php');

        [$status, $output] = $this->perform(new LintCommand(), $project);

        Assert::assertSame(1, $status);

        Assert::assertSame(
            sprintf(
                "%s/tools/parallel-lint is missing: composer require --dev php-parallel-lint/php-parallel-lint.\n",
                $project->root(),
            ),
            $output,
        );
    }

    #[TestDox('The context runs the pipelines through COMPOSER_BINARY, or composer when it is unset or empty')]
    public function testTheContextFindsComposer(): void
    {
        $project = new Project();

        chdir($project->root());

        Assert::assertSame(self::FAKE_COMPOSER, Context::of($this->composer($project))->composer);

        Platform::putEnv('COMPOSER_BINARY', '');

        Assert::assertSame('composer', Context::of($this->composer($project))->composer);

        Platform::clearEnv('COMPOSER_BINARY');

        $context = Context::of($this->composer($project));

        Assert::assertSame('composer', $context->composer);

        Assert::assertSame(
            [['composer', 'audit'], ['composer', 'validate', '--strict'], ['composer', 'normalize', '--dry-run']],
            array_map(
                static fn (Command $command): array => $command->argv,
                array_slice($context->pipelines->verify(), 0, 3),
            ),
        );

        Assert::assertSame($project->root() . '/tools/phpstan', $context->tool('phpstan'));

        Assert::assertSame($project->root(), $context->project->root);
    }

    #[TestDox('The context is refused where there is no project')]
    public function testTheContextIsRefusedWithoutAProject(): void
    {
        $project = new Project();

        $project->remove('composer.json');

        chdir($project->root());

        $this->expectException(RuntimeException::class);

        Context::of($this->composer($project));
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestDox('verify exits 128 plus the number of the signal that interrupts its run, printing nothing')]
    public function testVerifyExitsOnASignal(): void
    {
        $settings = ['verify' => ['kill -HUP $PPID; exec sleep 30']];

        $project = new Project(['extra' => ['bluenostrum' => ['captainhook' => $settings]]]);

        Assert::assertSame([129, ''], $this->perform(new VerifyCommand(), $project));
    }
}
