<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Composer\DoctorCommand;
use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Doctor\Commands;
use Bluenostrum\CaptainHook\Doctor\Files;
use Bluenostrum\CaptainHook\Doctor\Hooks;
use Bluenostrum\CaptainHook\Doctor\Layout;
use Bluenostrum\CaptainHook\Doctor\Requirements;
use Bluenostrum\CaptainHook\Plugin;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project as CaptainHookProject;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function sprintf;
use function str_replace;

use const JSON_THROW_ON_ERROR;

#[CoversClass(DoctorCommand::class)]
#[CoversClass(Doctor::class)]
#[CoversClass(Commands::class)]
#[CoversClass(Files::class)]
#[CoversClass(Hooks::class)]
#[CoversClass(Layout::class)]
#[CoversClass(Requirements::class)]
#[CoversClass(Plugin::class)]
#[CoversClass(Plugins::class)]
#[CoversClass(CaptainHookProject::class)]
final class DoctorTest extends TestCase
{
    /** A phpunit.xml.dist that sets every attribute doctor requires. */
    public const string PHPUNIT = '<?xml version="1.0"?><phpunit requireCoverageMetadata="true"'
        . ' beStrictAboutChangesToGlobalState="true" beStrictAboutOutputDuringTests="true"'
        . ' failOnDeprecation="true" failOnNotice="true" failOnPhpunitDeprecation="true"'
        . ' failOnPhpunitNotice="true" failOnPhpunitWarning="true" failOnRisky="true"'
        . ' failOnWarning="true" executionOrder="random"/>';

    public const string PSALM_OPEN = '<?xml version="1.0"?>'
        . '<psalm errorLevel="1" xmlns="https://getpsalm.org/schema/config">';

    public const string PSALM = self::PSALM_OPEN
        . '<projectFiles><directory name="src"/><directory name="tests"/></projectFiles></psalm>';

    private const string LAYOUT = 'is not a standard root directory: the root holds only bin/, config/, docs/,'
        . ' public/, resources/, src/, tests/; move it under resources/.';

    private const string SHADOWS = 'shadows the "%1$s" command %2$s provides, which Composer skips: delete the script.';

    private const string NO_SETTING = 'is no setting: no installed plugin reads it; the keys are captainhook,'
        . ' dependency-analyser, infection, phpcs, phpstan, phpunit, plugin, rector.';

    private const string SUPPRESS_EVERYWHERE = 'psalm.xml must not suppress %s everywhere:'
        . ' scope an <errorLevel type="suppress"> to the files or directories that need it.';

    /** The six plugins declaring their commands, settings keys and generated files, as installed. */
    private const array PLUGINS = [
        'bluenostrum/plugin-captainhook' => ['settings' => 'captainhook'],
        'bluenostrum/plugin-dependency-analyser' => ['settings' => 'dependency-analyser', 'verify' => ['deps']],
        'bluenostrum/plugin-infection' => ['ci' => ['infection']],
        'bluenostrum/plugin-phpcs' => [
            'settings' => 'phpcs',
            'verify' => ['phpcs'],
            'generates' => ['phpcs.xml.dist'],
        ],
        'bluenostrum/plugin-phpstan' => [
            'settings' => 'phpstan',
            'verify' => ['phpstan'],
            'generates' => ['phpstan.neon'],
        ],
        'bluenostrum/plugin-rector' => ['settings' => 'rector', 'verify' => ['rector']],
    ];

    /** @return iterable<string, array{array<string, mixed>, array<string, string|null>}> */
    public static function acceptedVariations(): iterable
    {
        yield 'plugin does not require itself' => [
            ['name' => 'bluenostrum/plugin-phpcs', 'require-dev' => ['bluenostrum/plugin-phpcs' => null]],
            [],
        ];

        yield 'pipelines add commands, and push through a script of its own that runs verify' => [
            [
                'extra' => [
                    'bluenostrum' => [
                        'captainhook' => [
                            'verify' => ['vendor/bin/tool lint'],
                            'ci' => ['composer migrations'],
                            'pre-push' => ['bin/check-against-postgres'],
                        ],
                    ],
                ],
            ],
            ['bin/check-against-postgres' => "#!/usr/bin/env bash\ndocker compose up -d --wait\ncomposer verify\n"],
        ];

        yield 'minimum-stability is stable' => [['minimum-stability' => 'stable'], []];

        yield 'scripts of its own, named apart from the commands' => [
            ['scripts' => ['migrations' => 'php bin/app.php migrate', 'integration' => 'phpunit --testsuite=i']],
            [],
        ];

        yield 'settings for every installed plugin and the package' => [
            [
                'extra' => [
                    'bluenostrum' => [
                        'rector' => ['skip' => []],
                        'phpstan' => [],
                        'phpcs' => [],
                        'dependency-analyser' => ['ignore' => []],
                        'phpunit' => ['testsuite' => 'unit'],
                    ],
                ],
            ],
            [],
        ];

        yield 'a plugin owning the file it ships' => [
            ['name' => 'bluenostrum/plugin-rector', 'require-dev' => ['bluenostrum/plugin-rector' => null]],
            ['rector.php' => '<?php'],
        ];

        yield 'psalm spells its directories as paths and suppresses issues where they occur' => [
            [],
            [
                'psalm.xml' => self::PSALM_OPEN
                    . '<projectFiles><directory name="./src/"/><directory name="bin"/><directory name="tests/"/>'
                    . '<ignoreFiles><directory name="vendor"/><directory name="tests/Fixture"/></ignoreFiles>'
                    . '</projectFiles><issueHandlers><PropertyNotSetInConstructor><errorLevel type="suppress">'
                    . '<directory name="src/Rule"/></errorLevel></PropertyNotSetInConstructor>'
                    . '<MixedAssignment><errorLevel type="suppress"><directory name="tests"/></errorLevel>'
                    . '</MixedAssignment><DeprecatedMethod errorLevel="error"/></issueHandlers></psalm>',
            ],
        ];
    }

    /**
     * The first action of a hook in a CaptainHook configuration.
     *
     * @param array<mixed> $config
     */
    private function firstAction(array $config, string $hook): mixed
    {
        $actions = $this->map($this->map($config[$hook] ?? null)['actions'] ?? null);

        return $this->map($actions[0] ?? null)['action'] ?? null;
    }

    /** @return array<mixed> the value when it is an array, else none */
    private function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * A project with PHP code under its autoload path, every plugin installed and allowed, the
     * generated files ignored, and the shared psalm.xml and phpunit.xml.dist, so doctor passes;
     * then the overrides.
     *
     * @param array<string, mixed>       $composer merged over the standard composer.json; null removes a key
     * @param array<string, string|null> $files    written over the standard ones; null removes one
     */
    private function phpProject(array $composer = [], array $files = []): Project
    {
        $project = new Project(Project::merge(['autoload' => ['psr-4' => ['Acme\\' => 'src/']]], $composer));

        $project->install(self::PLUGINS);

        $project->write('src/Acme/Thing.php', '<?php');

        $standard = [
            '.gitignore' => "/var/\n/vendor/\n/phpcs.xml.dist\n/phpstan.neon\n",
            'psalm.xml' => self::PSALM,
            'phpunit.xml.dist' => self::PHPUNIT,
        ];

        foreach ([...$standard, ...$files] as $file => $content) {
            if ($content !== null) {
                $project->write($file, $content);

                continue;
            }

            if (! is_file($project->path($file))) {
                continue;
            }

            $project->remove($file);
        }

        return $project;
    }

    /**
     * @param array<string, mixed>       $composer
     * @param array<string, string|null> $files    written over the standard ones; null removes one
     */
    #[DataProvider('acceptedVariations')]
    #[TestDox('doctor accepts a PHP project whose $_dataName')]
    public function testDoctorAcceptsLegitimateVariations(array $composer, array $files): void
    {
        $process = $this->phpProject($composer, $files)->run('doctor');

        Assert::assertSame('', $process->getErrorOutput());

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor accepts the standard root directories, dot directories and what git ignores')]
    public function testDoctorAcceptsTheStandardLayout(): void
    {
        $project = new Project();

        $directories = ['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests', '.github', 'var', 'vendor'];

        foreach ($directories as $directory) {
            $project->write(sprintf('%s/file', $directory), '');
        }

        Assert::assertSame(0, $project->run('doctor')->getExitCode());
    }

    #[TestDox('doctor asks a project without PHP code for no tool plugin, tool or configuration')]
    public function testDoctorChecksNoToolsWithoutPhpCode(): void
    {
        $project = new Project([
            'require-dev' => [
                'bluenostrum/plugin-infection' => null,
                'bluenostrum/plugin-phpcs' => null,
                'bluenostrum/plugin-phpstan' => null,
                'bluenostrum/plugin-rector' => null,
                'phpunit/phpunit' => null,
                'vimeo/psalm' => null,
            ],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
        ]);

        $project->write('tests/ThingTest.php', '<?php');

        $project->write('resources/run.php', '<?php');

        $process = $project->run('doctor');

        Assert::assertSame('', $process->getErrorOutput());

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor exempts the package itself from the hook rules and lets it keep its own scripts')]
    public function testDoctorExemptsThePackageItself(): void
    {
        $project = new Project([
            'name' => 'bluenostrum/plugin-captainhook',
            'require-dev' => ['bluenostrum/plugin-captainhook' => null],
            'extra' => ['captainhook' => ['config' => 'captainhook.dev.json']],
            'scripts' => ['phpcs' => 'phpcs'],
        ]);

        $project->write('captainhook.json', '{}');

        $process = $project->run('doctor');

        Assert::assertSame('', $process->getErrorOutput());

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor fails outside a git work tree, where it cannot verify the layout')]
    public function testDoctorFailsOutsideAGitWorkTree(): void
    {
        $project = new Project(git: false);

        $process = $project->run('doctor');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertSame(
            "the project must be a git work tree with files in it, so doctor can check its layout.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor counts PHP under src/ as PHP code even when no autoload entry names it')]
    public function testDoctorFindsPhpCodeUnderSrcWithoutAutoload(): void
    {
        $project = new Project();

        $project->write('src/Thing.php', '<?php');

        $process = $project->run('doctor');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertSame(
            "psalm.xml must exist: the project has PHP code to check.\n"
            . "phpunit.xml.dist must exist: the project has PHP code to check.\n",
            $process->getErrorOutput(),
        );
    }

    /**
     * @param array<string, mixed>       $composer
     * @param array<string, string|null> $files    written over the standard ones; null removes one
     */
    #[DataProvider('weakenings')]
    #[TestDox('doctor names each problem of a PHP project whose $_dataName')]
    public function testDoctorNamesEachWeakening(array $composer, array $files, string $problems): void
    {
        $process = $this->phpProject($composer, $files)->run('doctor');

        Assert::assertSame($problems, $process->getErrorOutput());

        Assert::assertSame(1, $process->getExitCode());
    }

    #[TestDox('doctor names every problem of a project that does not take its hooks from the package')]
    public function testDoctorNamesEveryHookProblem(): void
    {
        $project = new Project([
            'config' => [
                'allow-plugins' => [
                    'captainhook/plugin-composer' => false,
                    'ergebnis/composer-normalize' => null,
                    'bluenostrum/plugin-rector' => false,
                ],
            ],
            'extra' => ['captainhook' => ['config' => 'captainhook.json']],
        ]);

        $project->install(
            ['bluenostrum/plugin-rector' => ['settings' => 'rector', 'verify' => ['rector']]],
            composerPlugins: true,
        );

        $project->write('captainhook.json', '{}');

        $process = $project->run('doctor');

        Assert::assertSame(1, $process->getExitCode(), $process->getErrorOutput());

        Assert::assertSame(
            'extra.captainhook.config must be "vendor/bluenostrum/plugin-captainhook/captainhook.json",'
            . " so the hooks come from bluenostrum/plugin-captainhook.\n"
            . 'captainhook.json must not exist: the hooks come from'
            . " vendor/bluenostrum/plugin-captainhook/captainhook.json.\n"
            . "config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.\n"
            . "config.allow-plugins must allow ergebnis/composer-normalize, the package's plugin behind"
            . " \"composer normalize\", which verify and ci run.\n"
            . "config.allow-plugins must allow bluenostrum/plugin-rector, or Composer never loads its commands.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor names each root directory outside the standard layout, tracked or not, in order')]
    public function testDoctorNamesEveryOtherRootDirectory(): void
    {
        $project = new Project();

        $project->write('migrations/Version1.sql', '');

        $project->write('docker/Dockerfile', '');

        $project->write('src/README', '');

        $process = $project->run('doctor');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertSame(
            sprintf("docker/ %s\nmigrations/ %s\n", self::LAYOUT, self::LAYOUT),
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor passes a PHP project requiring the plugins and the tools and keeping the shared configurations')]
    public function testDoctorPassesAStandardPhpProject(): void
    {
        $process = $this->phpProject()->run('doctor');

        Assert::assertSame('', $process->getErrorOutput());

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor passes when the hooks come from the package')]
    public function testDoctorPassesForAProjectOnTheSharedHooks(): void
    {
        $process = new Project()->run('doctor');

        Assert::assertSame('', $process->getErrorOutput());

        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor still requires the hooks package of a project without PHP code')]
    public function testDoctorRequiresTheHooksPackageWithoutPhpCode(): void
    {
        $project = new Project(['require-dev' => ['bluenostrum/plugin-captainhook' => null]]);

        $process = $project->run('doctor');

        Assert::assertSame(1, $process->getExitCode());

        Assert::assertSame(
            'require-dev must hold bluenostrum/plugin-captainhook:'
            . " composer require --dev bluenostrum/plugin-captainhook.\n",
            $process->getErrorOutput(),
        );
    }

    /**
     * CaptainHook resolves the bootstrap file against the directory of the configuration, and its
     * PHAR build skips autoloading when that file is missing, so the commit-msg validator would
     * not load from a consumer.
     */
    #[TestDox("The consumers' hook configuration bootstraps the project autoloader and runs the commands")]
    public function testHookConfigurationBootstrapsTheProjectAutoloader(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/../captainhook.json');

        $config = $this->map(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        Assert::assertSame('../../autoload.php', $this->map($config['config'] ?? null)['bootstrap'] ?? null);

        Assert::assertSame('composer pre-commit', $this->firstAction($config, 'pre-commit'));

        Assert::assertSame('composer pre-push', $this->firstAction($config, 'pre-push'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string|null>, string}> */
    public static function weakenings(): iterable
    {
        yield 'require-dev lacks plugins and tools' => [
            [
                'require-dev' => [
                    'bluenostrum/plugin-phpcs' => null,
                    'bluenostrum/plugin-rector' => null,
                    'vimeo/psalm' => null,
                ],
            ],
            [],
            "require-dev must hold bluenostrum/plugin-phpcs: composer require --dev bluenostrum/plugin-phpcs.\n"
            . "require-dev must hold bluenostrum/plugin-rector: composer require --dev bluenostrum/plugin-rector.\n"
            . "require-dev must hold vimeo/psalm: composer require --dev vimeo/psalm.\n",
        ];

        yield 'plugins sit in require, or on a development version' => [
            [
                'require' => ['bluenostrum/plugin-phpcs' => '^2.0'],
                'require-dev' => [
                    'bluenostrum/plugin-phpcs' => null,
                    'bluenostrum/plugin-rector' => 'dev-main',
                    'bluenostrum/plugin-phpstan' => '*',
                ],
            ],
            [],
            "bluenostrum/plugin-phpcs must be in require-dev, not require: it is a development tool.\n"
            . "require-dev must hold a released version of bluenostrum/plugin-phpstan, not \"*\".\n"
            . "require-dev must hold a released version of bluenostrum/plugin-rector, not \"dev-main\".\n",
        ];

        yield 'minimum-stability allows dev releases' => [
            ['minimum-stability' => 'dev'],
            [],
            'minimum-stability is "dev": remove it, or set it to "stable", so only stable releases are'
            . " installed.\n",
        ];

        yield 'scripts shadow the commands the plugins and the package provide' => [
            ['scripts' => ['phpstan' => 'phpstan analyse --level 0', 'verify' => 'true', 'infection' => 'infection']],
            [],
            sprintf('scripts.phpstan ' . self::SHADOWS, 'phpstan', 'bluenostrum/plugin-phpstan') . "\n"
            . sprintf('scripts.verify ' . self::SHADOWS, 'verify', 'bluenostrum/plugin-captainhook') . "\n"
            . sprintf('scripts.infection ' . self::SHADOWS, 'infection', 'bluenostrum/plugin-infection') . "\n",
        ];

        yield 'settings under keys no plugin reads' => [
            ['extra' => ['bluenostrum' => ['psalm' => [], 'rector' => [], 'dev' => []]]],
            [],
            sprintf("extra.bluenostrum.psalm %s\nextra.bluenostrum.dev %s\n", self::NO_SETTING, self::NO_SETTING),
        ];

        yield 'additions repeat what verify runs, and pre-push skips verify' => [
            [
                'extra' => [
                    'bluenostrum' => [
                        'captainhook' => [
                            'verify' => ['composer phpstan', 'composer audit', 'vendor/bin/tool'],
                            'ci' => ['composer infection', 'composer  psalm '],
                            'pre-push' => ['true', 'bin/integration'],
                        ],
                    ],
                ],
            ],
            ['bin/integration' => "#!/usr/bin/env bash\n# runs after verify\ncomposer phpunit-integration\n"],
            "extra.bluenostrum.captainhook.verify holds \"composer phpstan\", which verify runs already: remove it.\n"
            . "extra.bluenostrum.captainhook.verify holds \"composer audit\", which verify runs already: remove it.\n"
            . "extra.bluenostrum.captainhook.ci holds \"composer psalm\", which ci runs already: remove it.\n"
            . 'extra.bluenostrum.captainhook.pre-push must run "composer verify", directly or from a script of'
            . " the project's own.\n",
        ];

        yield 'generated files are tracked and not ignored' => [
            [],
            ['.gitignore' => "/var/\n/vendor/\n", 'phpcs.xml.dist' => '<ruleset/>', 'phpstan.neon' => "parameters:\n"],
            '.gitignore must ignore phpcs.xml.dist, which bluenostrum/plugin-phpcs generates:'
            . " add the line \"/phpcs.xml.dist\".\n"
            . 'phpcs.xml.dist is tracked, but bluenostrum/plugin-phpcs generates it:'
            . " git rm --cached phpcs.xml.dist, and ignore it.\n"
            . '.gitignore must ignore phpstan.neon, which bluenostrum/plugin-phpstan generates:'
            . " add the line \"/phpstan.neon\".\n"
            . 'phpstan.neon is tracked, but bluenostrum/plugin-phpstan generates it:'
            . " git rm --cached phpstan.neon, and ignore it.\n",
        ];

        yield 'tool configurations the plugins own sit at the root' => [
            [],
            [
                'phpunit.xml' => '<phpunit/>',
                'phpcs.xml' => '<ruleset/>',
                'rector.php' => '<?php',
                'infection.json.dist' => '{}',
                'composer-dependency-analyser.php' => '<?php',
            ],
            'phpcs.xml must not exist: PHP_CodeSniffer reads it before the phpcs.xml.dist'
            . " bluenostrum/plugin-phpcs generates; delete it.\n"
            . "rector.php must not exist: Rector runs bluenostrum/plugin-rector's configuration;"
            . " the skips go in composer.json; delete it.\n"
            . "infection.json.dist must not exist: Infection runs bluenostrum/plugin-infection's configuration;"
            . " delete it.\n"
            . 'composer-dependency-analyser.php must not exist: the analyser runs'
            . " bluenostrum/plugin-dependency-analyser's configuration; the ignores go in composer.json; delete it.\n"
            . "phpunit.xml must not exist: PHPUnit reads it before phpunit.xml.dist, which doctor checks; delete it.\n",
        ];

        yield 'tool configurations are missing' => [
            [],
            ['psalm.xml' => null, 'phpunit.xml.dist' => null],
            "psalm.xml must exist: the project has PHP code to check.\n"
            . "phpunit.xml.dist must exist: the project has PHP code to check.\n",
        ];

        yield 'psalm lowers its level, baselines, ignores and suppresses issues wholesale' => [
            [],
            [
                'psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="2" errorBaseline="psalm-baseline.xml"'
                . ' xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="src"/>'
                . '<ignoreFiles><directory name="src"/></ignoreFiles></projectFiles>'
                . '<issueHandlers><MixedAssignment errorLevel="suppress"/>'
                . '<PossiblyNullReference><errorLevel type="info"/></PossiblyNullReference>'
                . '<UndefinedClass><errorLevel type="suppress"><directory name="./src/"/></errorLevel>'
                . '</UndefinedClass></issueHandlers></psalm>',
            ],
            "psalm.xml must set errorLevel=\"1\".\n"
            . 'psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one where it'
            . " occurs.\n"
            . "psalm.xml must not ignore all of src/ under <ignoreFiles>: ignore only the files that need it.\n"
            . "psalm.xml must list <directory name=\"tests\"/> under <projectFiles>.\n"
            . sprintf(self::SUPPRESS_EVERYWHERE, 'MixedAssignment') . "\n"
            . sprintf(self::SUPPRESS_EVERYWHERE, 'PossiblyNullReference') . "\n"
            . "psalm.xml must not suppress UndefinedClass for all of src/: scope it to the files that need it.\n",
        ];

        yield 'psalm configuration is no XML' => [
            [],
            ['psalm.xml' => '<psalm>'],
            "psalm.xml is not valid XML.\n",
        ];

        yield 'phpunit lets risky tests pass and runs in a fixed order' => [
            [],
            [
                'phpunit.xml.dist' => str_replace(
                    ['failOnRisky="true"', 'executionOrder="random"'],
                    ['failOnRisky="false"', ''],
                    self::PHPUNIT,
                ),
            ],
            "phpunit.xml.dist must set failOnRisky=\"true\".\nphpunit.xml.dist must set executionOrder=\"random\".\n",
        ];

        yield 'phpunit configuration is bare' => [
            [],
            ['phpunit.xml.dist' => '<?xml version="1.0"?><phpunit/>'],
            "phpunit.xml.dist must set requireCoverageMetadata=\"true\".\n"
            . "phpunit.xml.dist must set beStrictAboutChangesToGlobalState=\"true\".\n"
            . "phpunit.xml.dist must set beStrictAboutOutputDuringTests=\"true\".\n"
            . "phpunit.xml.dist must set failOnDeprecation=\"true\".\n"
            . "phpunit.xml.dist must set failOnNotice=\"true\".\n"
            . "phpunit.xml.dist must set failOnPhpunitDeprecation=\"true\".\n"
            . "phpunit.xml.dist must set failOnPhpunitNotice=\"true\".\n"
            . "phpunit.xml.dist must set failOnPhpunitWarning=\"true\".\n"
            . "phpunit.xml.dist must set failOnRisky=\"true\".\n"
            . "phpunit.xml.dist must set failOnWarning=\"true\".\n"
            . "phpunit.xml.dist must set executionOrder=\"random\".\n",
        ];
    }
}
