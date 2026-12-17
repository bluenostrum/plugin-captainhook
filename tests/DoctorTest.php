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
    private const string LAYOUT = 'is not a standard root directory: the root holds only bin/, config/, docs/,'
        . ' public/, resources/, src/, tests/; move it under resources/.';

    private const string SHADOWS = 'shadows the "%1$s" command %2$s provides, which Composer skips: delete the script.';

    private const string NO_SETTING = 'is no setting: no installed plugin reads it; the keys are captainhook,'
        . ' dependency-analyser, exclude, infection, phpcs, phpstan, phpunit, plugin, psalm, rector.';

    /** The eight plugins declaring their commands and settings keys, as installed. */
    private const array PLUGINS = [
        'bluenostrum/plugin-captainhook' => ['settings' => 'captainhook'],
        'bluenostrum/plugin-dependency-analyser' => ['settings' => 'dependency-analyser', 'verify' => ['deps']],
        'bluenostrum/plugin-infection' => ['ci' => ['infection']],
        'bluenostrum/plugin-phpcs' => ['settings' => 'phpcs', 'verify' => ['phpcs']],
        'bluenostrum/plugin-phpstan' => ['settings' => 'phpstan', 'verify' => ['phpstan']],
        'bluenostrum/plugin-phpunit' => ['settings' => 'phpunit', 'verify' => ['phpunit']],
        'bluenostrum/plugin-psalm' => ['settings' => 'psalm', 'verify' => ['psalm']],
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

        yield 'vendor-dir names the standard vendor directory' => [['config' => ['vendor-dir' => 'vendor']], []];

        yield 'lint tool is on a development version, which only the plugins may not be' => [
            ['require-dev' => ['php-parallel-lint/php-parallel-lint' => 'dev-master']],
            [],
        ];

        yield 'own plugin declaration names a settings key the project sets' => [
            ['extra' => ['bluenostrum' => ['plugin' => ['settings' => 'own'], 'own' => ['key' => 'value']]]],
            [],
        ];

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
                        'psalm' => [],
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
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function allowPluginsVariations(): iterable
    {
        yield 'a pattern allows every installed bluenostrum plugin' => [[], ''];

        yield 'true allows every plugin' => [['config' => ['allow-plugins' => true]], ''];

        yield 'an earlier key refusing one plugin decides before the pattern' => [
            [
                'config' => [
                    'allow-plugins' => [
                        'bluenostrum/plugin-*' => null,
                        'bluenostrum/plugin-phpcs' => false,
                        'BlueNostrum/*' => true,
                    ],
                ],
            ],
            "config.allow-plugins must allow bluenostrum/plugin-phpcs, or Composer never loads its commands.\n",
        ];

        yield 'a later key refusing one plugin after allowing another' => [
            [
                'config' => [
                    'allow-plugins' => [
                        'bluenostrum/plugin-*' => null,
                        'bluenostrum/plugin-phpcs' => true,
                        'bluenostrum/plugin-rector' => false,
                    ],
                ],
            ],
            "config.allow-plugins must allow bluenostrum/plugin-rector, or Composer never loads its commands.\n",
        ];

        // Composer itself stops on a plugin allow-plugins says nothing about, so each is refused
        // explicitly after the pattern, which comes first and must not match.
        yield 'a pattern matching none of the plugins allows none' => [
            [
                'config' => [
                    'allow-plugins' => [
                        'bluenostrum/plugin-*' => null,
                        'bluenostrum/plugins-*' => true,
                        'bluenostrum/plugin-phpcs' => false,
                        'bluenostrum/plugin-rector' => false,
                    ],
                ],
            ],
            "config.allow-plugins must allow bluenostrum/plugin-phpcs, or Composer never loads its commands.\n"
            . "config.allow-plugins must allow bluenostrum/plugin-rector, or Composer never loads its commands.\n",
        ];
    }

    /** Runs doctor in the project as Composer runs it. */
    private function doctor(Project $project): Ran
    {
        return $project->run('doctor');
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
     * A project with PHP code under its autoload path and every plugin installed and allowed, so
     * doctor passes; then the overrides.
     *
     * @param array<string, mixed>       $composer merged over the standard composer.json; null removes a key
     * @param array<string, string|null> $files    written over the standard ones; null removes one
     */
    private function phpProject(array $composer = [], array $files = []): Project
    {
        $project = new Project(Project::merge(['autoload' => ['psr-4' => ['Acme\\' => 'src/']]], $composer));

        $project->install(self::PLUGINS);

        $project->write('src/Acme/Thing.php', '<?php');

        $standard = ['.gitignore' => "/var/\n/vendor/\n"];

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
        $ran = $this->doctor($this->phpProject($composer, $files));

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
    }

    #[TestDox('doctor accepts the standard root directories, dot directories and what git ignores')]
    public function testDoctorAcceptsTheStandardLayout(): void
    {
        $project = new Project();

        $directories = ['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests', '.github', 'var', 'vendor'];

        foreach ($directories as $directory) {
            $project->write(sprintf('%s/file', $directory), '');
        }

        Assert::assertSame(0, $this->doctor($project)->status);
    }

    #[TestDox('doctor asks a project without PHP code for no tool plugin, tool or configuration')]
    public function testDoctorChecksNoToolsWithoutPhpCode(): void
    {
        $project = new Project([
            'require-dev' => [
                'bluenostrum/plugin-infection' => null,
                'bluenostrum/plugin-phpcs' => null,
                'bluenostrum/plugin-phpstan' => null,
                'bluenostrum/plugin-phpunit' => null,
                'bluenostrum/plugin-psalm' => null,
                'bluenostrum/plugin-rector' => null,
            ],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
        ]);

        $project->write('tests/ThingTest.php', '<?php');

        $project->write('resources/run.php', '<?php');

        $ran = $this->doctor($project);

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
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

        $ran = $this->doctor($project);

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
    }

    #[TestDox('doctor fails in a git work tree where git lists no file, where it cannot verify the layout')]
    public function testDoctorFailsInAGitWorkTreeListingNoFile(): void
    {
        $project = new Project();

        $project->write('.gitignore', "*\n");

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            "the project must be a git work tree with files in it, so doctor can check its layout.\n",
            $ran->output,
        );
    }

    #[TestDox('doctor fails outside a git work tree, where it cannot verify the layout')]
    public function testDoctorFailsOutsideAGitWorkTree(): void
    {
        $project = new Project(git: false);

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            "the project must be a git work tree with files in it, so doctor can check its layout.\n",
            $ran->output,
        );
    }

    #[TestDox('doctor counts PHP under src/ as PHP code even when no autoload entry names it')]
    public function testDoctorFindsPhpCodeUnderSrcWithoutAutoload(): void
    {
        $project = new Project(['require-dev' => ['bluenostrum/plugin-phpunit' => null]]);

        $project->write('src/Thing.php', '<?php');

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            "require-dev must hold bluenostrum/plugin-phpunit: composer require --dev bluenostrum/plugin-phpunit.\n",
            $ran->output,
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
        $ran = $this->doctor($this->phpProject($composer, $files));

        Assert::assertSame($problems, $ran->output);

        Assert::assertSame(1, $ran->status);
    }

    #[TestDox('doctor names every problem of a project that does not take its hooks from the package')]
    public function testDoctorNamesEveryHookProblem(): void
    {
        $project = new Project([
            'config' => [
                'allow-plugins' => [
                    'bluenostrum/plugin-*' => null,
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

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status, $ran->output);

        Assert::assertSame(
            'extra.captainhook.config must be "vendor/bluenostrum/plugin-captainhook/captainhook.json",'
            . " so the hooks come from bluenostrum/plugin-captainhook.\n"
            . 'captainhook.json must not exist: the hooks come from'
            . " vendor/bluenostrum/plugin-captainhook/captainhook.json.\n"
            . "config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.\n"
            . "config.allow-plugins must allow ergebnis/composer-normalize, the package's plugin behind"
            . " \"composer normalize\", which verify and ci run.\n"
            . "config.allow-plugins must allow bluenostrum/plugin-rector, or Composer never loads its commands.\n",
            $ran->output,
        );
    }

    #[TestDox('doctor names each root directory outside the standard layout, tracked or not, in order')]
    public function testDoctorNamesEveryOtherRootDirectory(): void
    {
        $project = new Project();

        $project->write('migrations/Version1.sql', '');

        $project->write('docker/Dockerfile', '');

        $project->write('src/README', '');

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            sprintf("docker/ %s\nmigrations/ %s\n", self::LAYOUT, self::LAYOUT),
            $ran->output,
        );
    }

    #[TestDox('doctor names a root directory git tracks, and one named outside ASCII as it is named')]
    public function testDoctorNamesTrackedAndNonAsciiRootDirectories(): void
    {
        $project = new Project();

        $project->write('lib/Thing.txt', '');

        $project->stage('lib/Thing.txt');

        $project->write('café/menu.txt', '');

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            sprintf("café/ %s\nlib/ %s\n", self::LAYOUT, self::LAYOUT),
            $ran->output,
        );
    }

    #[TestDox('doctor passes a plugin requiring a sibling plugin it runs in require instead of require-dev')]
    public function testDoctorPassesAPluginRequiringASibling(): void
    {
        $ran = $this->doctor($this->phpProject([
            'name' => 'bluenostrum/plugin-infection',
            'require' => ['bluenostrum/plugin-phpunit' => '^2.0'],
            'require-dev' => ['bluenostrum/plugin-infection' => null, 'bluenostrum/plugin-phpunit' => null],
        ]));

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
    }

    #[TestDox('doctor passes a PHP project requiring the plugins and the tools and keeping the shared configurations')]
    public function testDoctorPassesAStandardPhpProject(): void
    {
        $ran = $this->doctor($this->phpProject());

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
    }

    #[TestDox('doctor passes when the hooks come from the package')]
    public function testDoctorPassesForAProjectOnTheSharedHooks(): void
    {
        $ran = $this->doctor(new Project());

        Assert::assertSame('', $ran->output);

        Assert::assertSame(0, $ran->status);
    }

    /** @param array<string, mixed> $composer */
    #[DataProvider('allowPluginsVariations')]
    #[TestDox('doctor reads config.allow-plugins as Composer does when $_dataName')]
    public function testDoctorReadsAllowPluginsAsComposerDoes(array $composer, string $problems): void
    {
        $project = $this->phpProject($composer);

        $project->install(
            [
                'bluenostrum/plugin-phpcs' => ['settings' => 'phpcs', 'verify' => ['phpcs']],
                'bluenostrum/plugin-rector' => ['settings' => 'rector', 'verify' => ['rector']],
            ],
            composerPlugins: true,
        );

        $ran = $this->doctor($project);

        Assert::assertSame($problems, $ran->output);

        Assert::assertSame($problems === '' ? 0 : 1, $ran->status);
    }

    #[TestDox('doctor requires of the package itself the plugins besides its own')]
    public function testDoctorRequiresOfThePackageItselfTheOtherPlugins(): void
    {
        $project = new Project([
            'name' => 'bluenostrum/plugin-captainhook',
            'require-dev' => [
                'bluenostrum/plugin-captainhook' => null,
                'bluenostrum/plugin-dependency-analyser' => null,
            ],
            'extra' => ['captainhook' => ['config' => 'captainhook.dev.json']],
        ]);

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            'require-dev must hold bluenostrum/plugin-dependency-analyser:'
            . " composer require --dev bluenostrum/plugin-dependency-analyser.\n",
            $ran->output,
        );
    }

    #[TestDox('doctor still requires the hooks package of a project without PHP code')]
    public function testDoctorRequiresTheHooksPackageWithoutPhpCode(): void
    {
        $project = new Project(['require-dev' => ['bluenostrum/plugin-captainhook' => null]]);

        $ran = $this->doctor($project);

        Assert::assertSame(1, $ran->status);

        Assert::assertSame(
            'require-dev must hold bluenostrum/plugin-captainhook:'
            . " composer require --dev bluenostrum/plugin-captainhook.\n",
            $ran->output,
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
                    'bluenostrum/plugin-phpunit' => null,
                    'bluenostrum/plugin-psalm' => null,
                    'bluenostrum/plugin-rector' => null,
                    'php-parallel-lint/php-parallel-lint' => null,
                ],
            ],
            [],
            "require-dev must hold bluenostrum/plugin-phpcs: composer require --dev bluenostrum/plugin-phpcs.\n"
            . "require-dev must hold bluenostrum/plugin-phpunit: composer require --dev bluenostrum/plugin-phpunit.\n"
            . "require-dev must hold bluenostrum/plugin-psalm: composer require --dev bluenostrum/plugin-psalm.\n"
            . "require-dev must hold bluenostrum/plugin-rector: composer require --dev bluenostrum/plugin-rector.\n"
            . 'require-dev must hold php-parallel-lint/php-parallel-lint:'
            . " composer require --dev php-parallel-lint/php-parallel-lint.\n",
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

        yield 'plugin requires a sibling on a development version' => [
            [
                'name' => 'bluenostrum/plugin-infection',
                'require' => ['bluenostrum/plugin-phpunit' => 'dev-main'],
                'require-dev' => ['bluenostrum/plugin-infection' => null, 'bluenostrum/plugin-phpunit' => null],
            ],
            [],
            "require must hold a released version of bluenostrum/plugin-phpunit, not \"dev-main\".\n",
        ];

        yield 'minimum-stability allows dev releases' => [
            ['minimum-stability' => 'dev'],
            [],
            'minimum-stability is "dev": remove it, or set it to "stable", so only stable releases are'
            . " installed.\n",
        ];

        yield 'vendor-dir moves the vendor directory out of the project' => [
            ['config' => ['vendor-dir' => '../shared-vendor']],
            [],
            'config.vendor-dir is "../shared-vendor": remove it, or set it to "vendor", so every tool finds the'
            . " dependencies in vendor/.\n",
        ];

        yield 'vendor-dir moves the vendor directory inside the project' => [
            ['config' => ['vendor-dir' => 'libs/vendor']],
            [],
            'config.vendor-dir is "libs/vendor": remove it, or set it to "vendor", so every tool finds the'
            . " dependencies in vendor/.\n",
        ];

        yield 'scripts shadow the commands the plugins and the package provide' => [
            [
                'scripts' => [
                    'migrations' => 'php bin/app.php migrate',
                    'phpstan' => 'phpstan analyse --level 0',
                    'verify' => 'true',
                    'infection' => 'infection',
                ],
            ],
            [],
            sprintf('scripts.phpstan ' . self::SHADOWS, 'phpstan', 'bluenostrum/plugin-phpstan') . "\n"
            . sprintf('scripts.verify ' . self::SHADOWS, 'verify', 'bluenostrum/plugin-captainhook') . "\n"
            . sprintf('scripts.infection ' . self::SHADOWS, 'infection', 'bluenostrum/plugin-infection') . "\n",
        ];

        yield 'settings under keys no plugin reads' => [
            ['extra' => ['bluenostrum' => ['exclude' => [], 'rector' => [], 'dev' => [], 'phpmd' => []]]],
            [],
            sprintf("extra.bluenostrum.dev %s\nextra.bluenostrum.phpmd %s\n", self::NO_SETTING, self::NO_SETTING),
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

        yield 'the files the plugins write under var/ sit at the root' => [
            [],
            [
                'phpcs.xml.dist' => '<ruleset/>',
                'phpstan.neon' => "parameters:\n",
                'psalm.xml' => '<psalm/>',
                'psalm.xml.dist' => '<psalm/>',
                'phpunit.xml.dist' => '<phpunit/>',
                'phpunit.dist.xml' => '<phpunit/>',
            ],
            'phpcs.xml.dist must not exist: PHP_CodeSniffer runs the file bluenostrum/plugin-phpcs writes under'
            . " var/; the exclusions go in composer.json; delete it.\n"
            . 'phpstan.neon must not exist: PHPStan runs the file bluenostrum/plugin-phpstan writes under var/;'
            . " the settings go in composer.json; delete it.\n"
            . 'psalm.xml must not exist: Psalm runs the file bluenostrum/plugin-psalm writes under var/;'
            . " the settings go in composer.json; delete it.\n"
            . 'psalm.xml.dist must not exist: Psalm runs the file bluenostrum/plugin-psalm writes under var/;'
            . " the settings go in composer.json; delete it.\n"
            . 'phpunit.xml.dist must not exist: PHPUnit runs the file bluenostrum/plugin-phpunit writes under'
            . " var/; the settings go in composer.json; delete it.\n"
            . 'phpunit.dist.xml must not exist: PHPUnit runs the file bluenostrum/plugin-phpunit writes under'
            . " var/; the settings go in composer.json; delete it.\n",
        ];

        yield 'own file sits at the root beside the file of another plugin' => [
            ['name' => 'bluenostrum/plugin-phpcs', 'require-dev' => ['bluenostrum/plugin-phpcs' => null]],
            ['.phpcs.xml' => '<ruleset/>', 'phpstan.neon' => "parameters:\n"],
            'phpstan.neon must not exist: PHPStan runs the file bluenostrum/plugin-phpstan writes under var/;'
            . " the settings go in composer.json; delete it.\n",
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
            'phpcs.xml must not exist: PHP_CodeSniffer runs the file bluenostrum/plugin-phpcs writes under var/;'
            . " the exclusions go in composer.json; delete it.\n"
            . 'phpunit.xml must not exist: PHPUnit runs the file bluenostrum/plugin-phpunit writes under var/;'
            . " the settings go in composer.json; delete it.\n"
            . "rector.php must not exist: Rector runs bluenostrum/plugin-rector's configuration;"
            . " the skips go in composer.json; delete it.\n"
            . "infection.json.dist must not exist: Infection runs bluenostrum/plugin-infection's configuration;"
            . " delete it.\n"
            . 'composer-dependency-analyser.php must not exist: the analyser runs'
            . " bluenostrum/plugin-dependency-analyser's configuration; the ignores go in composer.json; delete it.\n",
        ];
    }
}
