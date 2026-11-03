<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function is_file;
use function sprintf;
use function str_replace;

#[CoversFile(__DIR__ . '/../src/doctor.php')]
final class DoctorTest extends TestCase
{
    private const array CHECK = [
        'composer audit',
        'composer validate --strict',
        'composer normalize --dry-run',
        'composer lint',
        'composer deps',
        'composer phpcs',
        'composer rector',
        'composer phpstan',
        'composer psalm',
        'composer phpunit',
    ];

    private const array CI = [...self::CHECK, 'composer infection'];

    // What phpstan.neon includes, standing in for the installed plugin-phpstan's.
    private const string SHARED_PHPSTAN = "parameters:\n    level: max\n    tmpDir: %currentWorkingDirectory%/var/phpstan\n"
        . "    paths:\n        - %currentWorkingDirectory%/src\n    checkUninitializedProperties: true\n"
        . "    type_coverage:\n        param: 100\n";

    // A phpunit.xml.dist that sets every attribute doctor requires.
    private const string PHPUNIT = '<?xml version="1.0"?><phpunit requireCoverageMetadata="true"'
        . ' beStrictAboutChangesToGlobalState="true" beStrictAboutOutputDuringTests="true"'
        . ' failOnDeprecation="true" failOnNotice="true" failOnPhpunitDeprecation="true"'
        . ' failOnPhpunitNotice="true" failOnPhpunitWarning="true" failOnRisky="true"'
        . ' failOnWarning="true" executionOrder="random"/>';

    private const string PSALM_OPEN = '<?xml version="1.0"?><psalm errorLevel="1" xmlns="https://getpsalm.org/schema/config">';

    #[TestDox('doctor passes when the hooks come from the package')]
    public function testDoctorPassesForAProjectOnTheSharedHooks(): void
    {
        $process = new Project()->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor names every problem of a project that does not take its hooks from the package')]
    public function testDoctorNamesEveryHookProblem(): void
    {
        $project = new Project([
            'config' => ['allow-plugins' => ['captainhook/plugin-composer' => false, 'ergebnis/composer-normalize' => null]],
            'extra' => ['captainhook' => ['config' => 'captainhook.json']],
        ]);
        $project->write('captainhook.json', '{}');

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            'extra.captainhook.config must be "vendor/bluenostrum/plugin-captainhook/captainhook.json",'
            . " so the hooks come from bluenostrum/plugin-captainhook.\n"
            . "captainhook.json must not exist: the hooks come from vendor/bluenostrum/plugin-captainhook/captainhook.json.\n"
            . "config.allow-plugins must allow captainhook/plugin-composer, or Composer never installs the hooks.\n"
            . 'config.allow-plugins must allow ergebnis/composer-normalize, the package\'s plugin behind'
            . " \"composer normalize\", which check and ci run.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor accepts the standard root directories, dot directories and what git ignores')]
    public function testDoctorAcceptsTheStandardLayout(): void
    {
        $project = new Project();

        foreach (['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests', '.github', 'var', 'vendor'] as $directory) {
            $project->write(sprintf('%s/file', $directory), '');
        }

        Assert::assertSame(0, $project->config('doctor')->getExitCode());
    }

    #[TestDox('doctor names each root directory outside the standard layout, tracked or not, in order')]
    public function testDoctorNamesEveryOtherRootDirectory(): void
    {
        $project = new Project();
        $project->write('migrations/Version1.sql', '');
        $project->write('docker/Dockerfile', '');
        $project->write('src/README', '');

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            'docker/ is not a standard root directory: the root holds only bin/, config/, docs/, public/,'
            . " resources/, src/, tests/; move it under resources/.\n"
            . 'migrations/ is not a standard root directory: the root holds only bin/, config/, docs/, public/,'
            . " resources/, src/, tests/; move it under resources/.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor fails outside a git work tree, where it cannot check the layout')]
    public function testDoctorFailsOutsideAGitWorkTree(): void
    {
        $project = new Project(git: false);

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            "the project must be a git work tree with files in it, so doctor can check its layout.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor exempts the package itself, which hooks its own bin/ scripts and runs no tool of its own')]
    public function testDoctorExemptsThePackageItself(): void
    {
        $project = new Project([
            'name' => 'bluenostrum/plugin-captainhook',
            'minimum-stability' => 'dev',
            'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
            'require-dev' => ['bluenostrum/plugin-phpcs' => null],
            'extra' => [
                'captainhook' => ['config' => 'captainhook.dev.json'],
                'bluenostrum' => ['captainhook' => ['check' => ['composer lint'], 'pre-push' => ['true']]],
            ],
        ]);
        $project->write('src/Thing.php', '<?php');
        $project->write('phpunit.xml', '<phpunit/>');
        $project->write('composer-dependency-analyser.php', '<?php');

        $process = $project->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor passes a PHP project that requires the plugins, runs every tool and keeps the shared configurations')]
    public function testDoctorPassesAStandardPhpProject(): void
    {
        $process = self::phpProject()->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor asks a project without PHP code for no tool plugin, tool command, configuration or mutation testing')]
    public function testDoctorChecksNoToolsWithoutPhpCode(): void
    {
        $project = new Project([
            'require-dev' => [
                'bluenostrum/plugin-infection' => null,
                'bluenostrum/plugin-phpcs' => null,
                'bluenostrum/plugin-phpstan' => null,
                'bluenostrum/plugin-rector' => null,
            ],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']],
            'extra' => ['bluenostrum' => ['captainhook' => ['check' => [
                'composer audit',
                'composer validate --strict',
                'composer normalize --dry-run',
                'composer lint',
                'composer deps',
            ]]]],
            'scripts' => ['phpstan' => 'true'],
        ]);
        $project->write('tests/ThingTest.php', '<?php');
        $project->write('resources/run.php', '<?php');

        $process = $project->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor counts PHP under src/ as PHP code even when no autoload entry names it')]
    public function testDoctorFindsPhpCodeUnderSrcWithoutAutoload(): void
    {
        $project = new Project();
        $project->write('src/Thing.php', '<?php');

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            "extra.bluenostrum.captainhook.ci must run \"composer infection\": the project has PHP code, so CI mutation-tests it.\n"
            . "phpcs.xml.dist must exist: the project has PHP code to check.\n"
            . "phpstan.neon must exist: the project has PHP code to check.\n"
            . "rector.php must exist: the project has PHP code to check.\n"
            . "psalm.xml must exist: the project has PHP code to check.\n"
            . "phpunit.xml.dist must exist: the project has PHP code to check.\n",
            $process->getErrorOutput(),
        );
    }

    #[TestDox('doctor still requires the hooks package of a project without PHP code')]
    public function testDoctorRequiresTheHooksPackageWithoutPhpCode(): void
    {
        $project = new Project(['require-dev' => ['bluenostrum/plugin-captainhook' => null]]);

        $process = $project->config('doctor');

        Assert::assertSame(1, $process->getExitCode());
        Assert::assertSame(
            "require-dev must hold bluenostrum/plugin-captainhook: composer require --dev bluenostrum/plugin-captainhook.\n",
            $process->getErrorOutput(),
        );
    }

    /**
     * @param array<string, mixed> $composer
     * @param array<string, string|null> $files written over the standard ones; null removes one
     */
    #[DataProvider('acceptedVariations')]
    #[TestDox('doctor accepts a PHP project whose $_dataName')]
    public function testDoctorAcceptsLegitimateVariations(array $composer, array $files): void
    {
        $process = self::phpProject($composer, $files)->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string|null>}>
     */
    public static function acceptedVariations(): iterable
    {
        yield 'plugin does not require itself' => [
            ['name' => 'bluenostrum/plugin-phpcs', 'require-dev' => ['bluenostrum/plugin-phpcs' => null]],
            [],
        ];

        yield 'pipelines pass arguments, run other programs, and push through a script of its own that runs check' => [
            ['extra' => ['bluenostrum' => ['captainhook' => [
                'check' => [...self::CHECK, 'vendor/bin/tool lint'],
                'ci' => [
                    ...self::CHECK,
                    'composer phpunit -- --fail-on-skipped ${DATABASE_URL:+--group=database}',
                    'composer infection',
                ],
                'pre-push' => ['bin/check-against-postgres'],
            ]]]],
            ['bin/check-against-postgres' => "#!/usr/bin/env bash\ndocker compose up -d --wait\n\"\${BLUENOSTRUM_DEV:-vendor/bin/bluenostrum-dev}\" check\n"],
        ];

        yield 'ci is check\'s, with mutation testing in it' => [
            ['extra' => ['bluenostrum' => ['captainhook' => ['check' => self::CI, 'ci' => null]]]],
            [],
        ];

        yield 'minimum-stability is stable' => [['minimum-stability' => 'stable'], []];

        yield 'deps script is a single command, with options of its own' => [
            ['scripts' => ['deps' => 'vendor/bin/composer-dependency-analyser --config ./vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php --show-all-usages']],
            [],
        ];

        yield 'plugin-dependency-analyser runs the configuration at its root' => [
            [
                'name' => 'bluenostrum/plugin-dependency-analyser',
                'require-dev' => ['bluenostrum/plugin-dependency-analyser' => null],
                'scripts' => ['deps' => 'composer-dependency-analyser'],
            ],
            ['composer-dependency-analyser.php' => '<?php'],
        ];

        yield 'plugin-dependency-analyser names the configuration at its root' => [
            [
                'name' => 'bluenostrum/plugin-dependency-analyser',
                'require-dev' => ['bluenostrum/plugin-dependency-analyser' => null],
                'scripts' => ['deps' => 'composer-dependency-analyser --config=composer-dependency-analyser.php'],
            ],
            ['composer-dependency-analyser.php' => '<?php'],
        ];

        yield 'tool scripts name their own configurations' => [
            ['scripts' => [
                'phpstan' => 'phpstan analyse -c phpstan.neon --memory-limit 2G',
                'psalm' => 'psalm --config=./psalm.xml',
                'rector' => 'vendor/bin/rector process --dry-run --config rector.php',
                'phpunit' => 'phpunit --configuration phpunit.xml.dist --testsuite=unit',
            ]],
            [],
        ];

        yield 'phpcs excludes, scopes and configures sniffs, which ConfigurationGuard judges itself' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><arg value="sn"/><arg name="warning-severity" value="0"/>'
                . '<config name="ignore_warnings_on_exit" value="1"/>'
                . '<rule ref="Bluenostrum"><exclude name="Generic.Files.LineLength"/></rule>'
                . '<exclude-pattern>tests/*</exclude-pattern>'
                . '<rule ref="Squiz.Commenting.FunctionComment"><severity>0</severity></rule>'
                . '</ruleset>'],
        ];

        yield 'phpstan takes the rules through the framework' => [
            [],
            [
                'phpstan.neon' => "parameters:\n    paths:\n        - bin\n\nincludes:\n    - vendor/bluenostrum/framework/extension.neon\n",
                'vendor/bluenostrum/framework/extension.neon' => "includes:\n    - %rootDir%/../../bluenostrum/plugin-phpstan/extension.neon\n",
            ],
        ];

        yield 'phpstan takes the rules through its own extension.neon' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - extension.neon # the project's rules\n",
                'extension.neon' => "includes:\n    - %rootDir%/../../bluenostrum/plugin-phpstan/extension.neon\n\n"
                    . "parameters:\n    exceptions:\n        check:\n            tooWideThrowType: true\n",
            ],
        ];

        yield 'phpstan is plugin-phpstan, whose extension.neon is the standard' => [
            ['name' => 'bluenostrum/plugin-phpstan', 'require-dev' => ['bluenostrum/plugin-phpstan' => null]],
            [
                'phpstan.neon' => "parameters:\n    excludePaths:\n        - tests/Fixture\n\nincludes:\n    - extension.neon\n",
                'extension.neon' => "parameters:\n    level: max\n    checkUninitializedProperties: true\n",
            ],
        ];

        yield 'phpstan spells keys and includes its own way, scopes what it ignores and turns more on' => [
            [],
            ['phpstan.neon' => "includes: [vendor/bluenostrum/plugin-phpstan/extension.neon]\n"
                . "parameters:\n"
                . "    'level': max\n"
                . "    \"checkUninitializedProperties\": yes\n"
                . "    strictRules: {allRules: true}\n"
                . "    excludePaths:\n        analyse:\n            - tests/Fixture\n"
                . "    ignoreErrors:\n"
                . "        -\n            identifier: missingType.checkedException\n            path: tests/*\n"
                . "        - identifier: argument.type\n          paths:\n              - src/Legacy/Thing.php\n"],
        ];

        yield 'the plugins are listed the Composer 1 way, at later tagged versions' => [
            [],
            ['vendor/composer/installed.json' => '[{"name": "phpstan/phpstan", "version": "2.3.4"},'
                . ' {"name": "bluenostrum/plugin-phpcs", "version": "v1.14.0"},'
                . ' {"name": "bluenostrum/plugin-phpstan", "version": "v1.33.0"}, {"name": "bluenostrum/plugin-rector", "version": "v1.4.0"}]'],
        ];

        yield 'phpstan replaces the rules and parameters, which NoWeakenedConfigurationRule judges itself' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n"
                    . "rules!:\n    - App\\Foo\nparameters!:\n    level: 5\n",
            ],
        ];

        yield 'rector skips and reconfigures the preset, which ConfigurationGuard judges itself' => [
            [],
            ['rector.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                use Bluenostrum\Rector\Preset;
                use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;

                // Preset::for() is the whole configuration; withBootstrapFiles() would replace its guard.
                return Preset::for( __DIR__ )
                    ->withSkip([
                        ReadOnlyPropertyRector::class,
                        __DIR__ . '/src',
                    ])
                    ->withSkipPath(__DIR__ . '/tests/')
                    ->withPaths([__DIR__ . '/src'])
                    ?->withPreparedSets(deadCode: false);
                PHP],
        ];

        yield 'rector names the preset in full' => [[], ['rector.php' => "<?php\n\nreturn \\Bluenostrum\\Rector\\Preset::for(__DIR__);\n"]];

        yield 'plugin-rector runs its own guard' => [
            ['name' => 'bluenostrum/plugin-rector', 'require-dev' => ['bluenostrum/plugin-rector' => null]],
            ['vendor/composer/installed.json' => '{"packages": [{"name": "bluenostrum/plugin-phpcs", "version": "1.13.0"},'
                . ' {"name": "bluenostrum/plugin-phpstan", "version": "1.32.0"}]}'],
        ];

        yield 'plugin-phpcs runs its own guard' => [
            ['name' => 'bluenostrum/plugin-phpcs', 'require-dev' => ['bluenostrum/plugin-phpcs' => null]],
            ['vendor/composer/installed.json' => '{"packages": [{"name": "bluenostrum/plugin-phpstan", "version": "1.32.0"},'
                . ' {"name": "bluenostrum/plugin-rector", "version": "1.3.0"}]}'],
        ];

        yield 'psalm spells its directories as paths and suppresses issues where they occur' => [
            [],
            ['psalm.xml' => self::PSALM_OPEN
                . '<projectFiles><directory name="./src/"/><directory name="bin"/><directory name="tests/"/>'
                . '<ignoreFiles><directory name="vendor"/><directory name="tests/Fixture"/></ignoreFiles></projectFiles>'
                . '<issueHandlers><PropertyNotSetInConstructor><errorLevel type="suppress"><directory name="src/Rule"/></errorLevel>'
                . '</PropertyNotSetInConstructor><MixedAssignment><errorLevel type="suppress"><directory name="tests"/></errorLevel>'
                . '</MixedAssignment><DeprecatedMethod errorLevel="error"/></issueHandlers></psalm>'],
        ];
    }

    /**
     * @param array<string, mixed> $composer
     * @param array<string, string|null> $files written over the standard ones; null removes one
     */
    #[DataProvider('weakenings')]
    #[TestDox('doctor names each problem of a PHP project whose $_dataName')]
    public function testDoctorNamesEachWeakening(array $composer, array $files, string $problems): void
    {
        $process = self::phpProject($composer, $files)->config('doctor');

        Assert::assertSame($problems, $process->getErrorOutput());
        Assert::assertSame(1, $process->getExitCode());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string|null>, string}>
     */
    public static function weakenings(): iterable
    {
        yield 'require-dev lacks plugins' => [
            ['require-dev' => ['bluenostrum/plugin-phpcs' => null, 'bluenostrum/plugin-rector' => null]],
            [],
            "require-dev must hold bluenostrum/plugin-phpcs: composer require --dev bluenostrum/plugin-phpcs.\n"
            . "require-dev must hold bluenostrum/plugin-rector: composer require --dev bluenostrum/plugin-rector.\n",
        ];

        yield 'plugins sit in require, or on a development version' => [
            [
                'require' => ['bluenostrum/plugin-phpcs' => '^1.12'],
                'require-dev' => ['bluenostrum/plugin-phpcs' => null, 'bluenostrum/plugin-rector' => 'dev-main', 'bluenostrum/plugin-phpstan' => '*'],
            ],
            [],
            "bluenostrum/plugin-phpcs must be in require-dev, not require: it is a development tool.\n"
            . "require-dev must hold a released version of bluenostrum/plugin-phpstan, not \"*\".\n"
            . "require-dev must hold a released version of bluenostrum/plugin-rector, not \"dev-main\".\n",
        ];

        yield 'pipelines drop tools and pre-push skips check' => [
            ['extra' => ['bluenostrum' => ['captainhook' => [
                'check' => ['composer audit', 'composer validate', 'composer lint', 'composer deps', 'composer phpunit'],
                'pre-push' => ['true', 'bin/integration'],
            ]]]],
            ['bin/integration' => "#!/usr/bin/env bash\n# runs after check\ncomposer phpunit-integration\n"],
            "extra.bluenostrum.captainhook.check must run \"composer validate --strict\".\n"
            . "extra.bluenostrum.captainhook.check must run \"composer normalize --dry-run\".\n"
            . "extra.bluenostrum.captainhook.check must run \"composer phpcs\".\n"
            . "extra.bluenostrum.captainhook.check must run \"composer rector\".\n"
            . "extra.bluenostrum.captainhook.check must run \"composer phpstan\".\n"
            . "extra.bluenostrum.captainhook.check must run \"composer psalm\".\n"
            . "extra.bluenostrum.captainhook.pre-push must run \"\$BLUENOSTRUM_DEV\" check, directly or from a script of the project's own.\n",
        ];

        yield 'pipelines run scripts it does not define' => [
            ['extra' => ['bluenostrum' => ['captainhook' => [
                'check' => [...self::CHECK, 'composer typos'],
                'pre-push' => ['"$BLUENOSTRUM_DEV" check', 'composer typos -- --fix', 'composer e2e'],
            ]]]],
            [],
            'extra.bluenostrum.captainhook.check runs "composer typos", but composer.json has no "typos" script:'
            . " add it to scripts, or drop the command.\n"
            . 'extra.bluenostrum.captainhook.pre-push runs "composer e2e", but composer.json has no "e2e" script:'
            . " add it to scripts, or drop the command.\n",
        ];

        yield 'ci runs no mutation testing' => [
            ['extra' => ['bluenostrum' => ['captainhook' => ['ci' => self::CHECK]]]],
            [],
            "extra.bluenostrum.captainhook.ci must run \"composer infection\": the project has PHP code, so CI mutation-tests it.\n",
        ];

        yield 'infection script drops the timeout and the shared configuration, and lowers the bar' => [
            ['scripts' => ['infection' => ['@putenv XDEBUG_MODE=coverage', 'infection --threads=max --min-msi=0']]],
            [],
            'scripts.infection must start with "Composer\\\\Config::disableProcessTimeout",'
            . " or Composer stops Infection after 300 seconds.\n"
            . 'scripts.infection must pass --configuration=vendor/bluenostrum/plugin-infection/infection.json,'
            . " so Infection runs the shared configuration.\n"
            . "scripts.infection must not pass --min-msi to infection: it narrows what the tool checks.\n",
        ];

        yield 'tool scripts and pipeline arguments weaken the tools' => [
            [
                'extra' => ['bluenostrum' => ['captainhook' => ['ci' => [
                    ...self::CHECK,
                    'composer phpunit -- --filter Smoke tests/Unit',
                    'composer infection',
                ]]]],
                'scripts' => [
                    'phpcs' => 'phpcs -n --runtime-set ignore_warnings_on_exit 1 src/Legacy',
                    'phpstan' => 'php vendor/bin/phpstan analyse --level=0 -c other.neon src',
                    'psalm' => 'echo skipped',
                    'rector' => 'rector process',
                    'phpunit' => ['@putenv XDEBUG_MODE=off', 'phpunit --no-configuration --exclude-group slow'],
                ],
            ],
            [],
            "scripts.phpcs must not pass -n to phpcs: it narrows what the tool checks.\n"
            . "scripts.phpcs must not pass --runtime-set to phpcs: it narrows what the tool checks.\n"
            . 'scripts.phpcs must not pass the path src/Legacy to phpcs:'
            . " a path narrows what the tool checks to it; the configuration names the paths.\n"
            . "scripts.phpstan must not pass --level to phpstan: it narrows what the tool checks.\n"
            . "scripts.phpstan must not point phpstan at other.neon: it reads phpstan.neon.\n"
            . 'scripts.phpstan must not pass the path src to phpstan:'
            . " a path narrows what the tool checks to it; the configuration names the paths.\n"
            . "scripts.psalm must run psalm.\n"
            . "scripts.rector must pass --dry-run, so check reports what Rector would change.\n"
            . "scripts.phpunit must not pass --no-configuration to phpunit: it narrows what the tool checks.\n"
            . "scripts.phpunit must not pass --exclude-group to phpunit: it narrows what the tool checks.\n"
            . "extra.bluenostrum.captainhook.ci must not pass --filter to phpunit: it narrows what the tool checks.\n"
            . 'extra.bluenostrum.captainhook.ci must not pass the path tests/Unit to phpunit:'
            . " a path narrows what the tool checks to it; the configuration names the paths.\n",
        ];

        yield 'minimum-stability allows dev releases' => [
            ['minimum-stability' => 'dev'],
            [],
            "minimum-stability is \"dev\": remove it, or set it to \"stable\", so only stable releases are installed.\n",
        ];

        yield 'dependency analysis is gone' => [
            ['scripts' => ['deps' => ['@putenv XDEBUG_MODE=off', 'phpstan analyse']]],
            [],
            "scripts.deps must run composer-dependency-analyser.\n",
        ];

        yield 'dependency analysis runs a configuration of its own' => [
            ['require-dev' => ['bluenostrum/plugin-dependency-analyser' => null], 'scripts' => ['deps' => 'composer-dependency-analyser']],
            ['composer-dependency-analyser.php' => '<?php'],
            "require-dev must hold bluenostrum/plugin-dependency-analyser: composer require --dev bluenostrum/plugin-dependency-analyser.\n"
            . 'composer-dependency-analyser.php must not exist: the analyser runs'
            . ' vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php; move its ignores to'
            . " extra.bluenostrum.dependency-analyser.ignore in composer.json, and delete it.\n"
            . 'scripts.deps must pass --config=vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php,'
            . " so the analyser runs the shared configuration.\n",
        ];

        yield 'dependency analysis points elsewhere and ignores errors everywhere' => [
            [
                'extra' => ['bluenostrum' => ['captainhook' => ['ci' => [...self::CI, 'composer deps -- --ignore-shadow-deps']]]],
                'scripts' => ['deps' => 'composer-dependency-analyser --config=deps.php --disable-ext-analysis --composer-json=other.json'],
            ],
            [],
            "scripts.deps must not pass --disable-ext-analysis to composer-dependency-analyser: it narrows what the tool checks.\n"
            . "scripts.deps must not pass --composer-json to composer-dependency-analyser: it narrows what the tool checks.\n"
            . "extra.bluenostrum.captainhook.ci must not pass --ignore-shadow-deps to composer-dependency-analyser: it narrows what the tool checks.\n"
            . "scripts.deps must not point composer-dependency-analyser at deps.php: it reads vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php.\n",
        ];

        yield 'local configurations override the checked ones' => [
            [],
            ['phpunit.xml' => '<phpunit/>', 'phpcs.xml' => '<ruleset/>'],
            "phpunit.xml must not exist: PHPUnit reads it before phpunit.xml.dist, which doctor checks; delete it.\n"
            . "phpcs.xml must not exist: PHP_CodeSniffer reads it before phpcs.xml.dist, which doctor checks; delete it.\n",
        ];

        yield 'tool configurations are missing' => [
            [],
            ['phpcs.xml.dist' => null, 'phpstan.neon' => null, 'rector.php' => null, 'psalm.xml' => null, 'phpunit.xml.dist' => null],
            "phpcs.xml.dist must exist: the project has PHP code to check.\n"
            . "phpstan.neon must exist: the project has PHP code to check.\n"
            . "rector.php must exist: the project has PHP code to check.\n"
            . "psalm.xml must exist: the project has PHP code to check.\n"
            . "phpunit.xml.dist must exist: the project has PHP code to check.\n",
        ];

        yield 'phpcs leaves out the guard, its category and the standard, and replaces the standards' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset>'
                . '<rule ref="Bluenostrum"><exclude name="Bluenostrum.Configuration.ConfigurationGuard"/></rule>'
                . '<rule ref="Bluenostrum.Configuration"><exclude name="Bluenostrum.Configuration"/></rule>'
                . '<rule ref="Doctrine"><exclude name="Bluenostrum"/><exclude name="Generic.Files.LineLength"/></rule>'
                . '<arg name="standard" value="PSR12"/></ruleset>'],
            'phpcs.xml.dist must not exclude Bluenostrum.Configuration.ConfigurationGuard:'
            . " it leaves out plugin-phpcs's ConfigurationGuard.\n"
            . "phpcs.xml.dist must not exclude Bluenostrum.Configuration: it leaves out plugin-phpcs's ConfigurationGuard.\n"
            . "phpcs.xml.dist must not exclude Bluenostrum: it leaves out plugin-phpcs's ConfigurationGuard.\n"
            . 'phpcs.xml.dist must not set <arg name="standard">: it replaces the standards ConfigurationGuard checks.'
            . "\n",
        ];

        yield 'phpcs applies another standard' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="PSR12"/></ruleset>'],
            "phpcs.xml.dist must apply the shared standard: <rule ref=\"Bluenostrum\"/>.\n",
        ];

        yield 'phpcs configuration is no XML' => [
            [],
            ['phpcs.xml.dist' => '<ruleset>'],
            "phpcs.xml.dist is not valid XML.\n",
        ];

        yield 'phpstan leaves out the shared rules' => [
            [],
            ['phpstan.neon' => "parameters:\n    level: 8\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n",
        ];

        yield 'phpstan takes its rules from an extension.neon that skips the shared one' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - extension.neon\n",
                'extension.neon' => "parameters:\n    level: 5\n",
            ],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n",
        ];

        yield 'phpstan replaces the services, in its own file and in one it includes' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n    - resources/phpstan/local.neon\n"
                    . "services!:\n    - App\\Foo\n",
                'resources/phpstan/local.neon' => "services!:\n    - App\\Bar\n",
            ],
            'phpstan.neon must not replace services with services!: it unregisters NoWeakenedConfigurationRule,'
            . " which the shared extension.neon registers there; add to services instead.\n"
            . 'resources/phpstan/local.neon must not replace services with services!: it unregisters NoWeakenedConfigurationRule,'
            . " which the shared extension.neon registers there; add to services instead.\n",
        ];

        yield 'phpstan replaces its includes, dropping the shared ones' => [
            [],
            ['phpstan.neon' => "includes!:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n",
        ];

        yield 'phpstan includes an extension.neon that does not exist' => [
            [],
            ['phpstan.neon' => "includes:\n    - extension.neon\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n"
            . "phpstan.neon includes extension.neon, which does not exist.\n",
        ];

        yield 'phpstan includes the shared rules before composer install' => [
            [],
            ['vendor/bluenostrum/plugin-phpstan/extension.neon' => null, 'vendor/composer/installed.json' => null],
            "bluenostrum/plugin-phpcs is not installed: run composer install.\n"
            . "bluenostrum/plugin-phpstan is not installed: run composer install.\n"
            . 'phpstan.neon includes vendor/bluenostrum/plugin-phpstan/extension.neon, which does not exist:'
            . " run composer install.\n"
            . "bluenostrum/plugin-rector is not installed: run composer install.\n",
        ];

        yield 'plugin-phpcs, plugin-phpstan and plugin-rector predate their guards' => [
            [],
            ['vendor/composer/installed.json' => '{"packages": [{"name": "bluenostrum/plugin-phpcs", "version": "1.12.1"},'
                . ' {"name": "bluenostrum/plugin-phpstan", "version": "1.31.2"},'
                . ' {"name": "bluenostrum/plugin-rector", "version": "v1.2.2"}]}'],
            'bluenostrum/plugin-phpcs is 1.12.1, which lacks ConfigurationGuard:'
            . " composer require --dev bluenostrum/plugin-phpcs:^1.13.0.\n"
            . 'bluenostrum/plugin-phpstan is 1.31.2, which lacks NoWeakenedConfigurationRule:'
            . " composer require --dev bluenostrum/plugin-phpstan:^1.32.0.\n"
            . 'bluenostrum/plugin-rector is v1.2.2, which lacks ConfigurationGuard:'
            . " composer require --dev bluenostrum/plugin-rector:^1.3.0.\n",
        ];

        yield 'rector configures itself' => [
            [],
            ['rector.php' => "<?php\n\nreturn RectorConfig::configure()->withPaths([__DIR__ . '/src']);\n"],
            "rector.php must return Preset::for(__DIR__), with Bluenostrum\\Rector\\Preset imported.\n",
        ];

        yield 'rector names the preset only in a comment' => [
            [],
            ['rector.php' => <<<'PHP'
                <?php

                use Bluenostrum\Rector\Preset;

                // return Preset::for(__DIR__);
                $config = RectorConfig::configure();

                return $config;
                PHP],
            'rector.php must hold only use statements and the return of Preset::for(__DIR__);'
            . " configure the rest on the preset.\n"
            . "rector.php must return Preset::for(__DIR__), with Bluenostrum\\Rector\\Preset imported.\n",
        ];

        yield 'rector replaces the bootstrap files, twice' => [
            [],
            ['rector.php' => <<<'PHP'
                <?php

                use Bluenostrum\Rector\Preset;

                return Preset::for(__DIR__)
                    ->WITHBOOTSTRAPFILES([])
                    ->withSkip([__DIR__ . '/tests/Fixture'])
                    ->withBootstrapFiles([__DIR__ . '/bootstrap.php']);
                PHP],
            'rector.php must not call WITHBOOTSTRAPFILES() on the preset:'
            . " it replaces the bootstrap file that runs plugin-rector's ConfigurationGuard.\n"
            . 'rector.php must not call withBootstrapFiles() on the preset:'
            . " it replaces the bootstrap file that runs plugin-rector's ConfigurationGuard.\n",
        ];

        yield 'rector returns more than the preset' => [
            [],
            ['rector.php' => "<?php\n\nuse Bluenostrum\\Rector\\Preset;\n\nreturn Preset::for(__DIR__)->withSkip([]) ?: null;\n"],
            "rector.php must return Preset::for(__DIR__) followed only by method calls.\n",
        ];

        yield 'psalm lowers its level, baselines, ignores and suppresses issues wholesale' => [
            [],
            ['psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="2" errorBaseline="psalm-baseline.xml"'
                . ' xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="src"/>'
                . '<ignoreFiles><directory name="src"/></ignoreFiles></projectFiles>'
                . '<issueHandlers><MixedAssignment errorLevel="suppress"/>'
                . '<PossiblyNullReference><errorLevel type="info"/></PossiblyNullReference>'
                . '<UndefinedClass><errorLevel type="suppress"><directory name="./src/"/></errorLevel></UndefinedClass>'
                . '</issueHandlers></psalm>'],
            "psalm.xml must set errorLevel=\"1\".\n"
            . "psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one where it occurs.\n"
            . "psalm.xml must not ignore all of src/ under <ignoreFiles>: ignore only the files that need it.\n"
            . "psalm.xml must list <directory name=\"tests\"/> under <projectFiles>.\n"
            . 'psalm.xml must not suppress MixedAssignment everywhere:'
            . " scope an <errorLevel type=\"suppress\"> to the files or directories that need it.\n"
            . 'psalm.xml must not suppress PossiblyNullReference everywhere:'
            . " scope an <errorLevel type=\"suppress\"> to the files or directories that need it.\n"
            . "psalm.xml must not suppress UndefinedClass for all of src/: scope it to the files that need it.\n",
        ];

        yield 'phpunit lets risky tests pass and runs in a fixed order' => [
            [],
            ['phpunit.xml.dist' => str_replace(
                ['failOnRisky="true"', 'executionOrder="random"'],
                ['failOnRisky="false"', ''],
                self::PHPUNIT,
            )],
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

    /**
     * A project with PHP code under its autoload path, every tool and
     * mutation testing in ci, plugin-phpstan installed and the shared tool
     * configurations, so doctor passes; then the overrides.
     *
     * @param array<string, mixed> $composer merged over the standard composer.json by Project::merge(); null removes a key
     * @param array<string, string|null> $files written over the standard ones; null removes one
     */
    private static function phpProject(array $composer = [], array $files = []): Project
    {
        $project = new Project(Project::merge(
            [
                'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
                'extra' => ['bluenostrum' => ['captainhook' => ['ci' => self::CI]]],
                'scripts' => ['infection' => [
                    'Composer\\Config::disableProcessTimeout',
                    'infection --configuration=vendor/bluenostrum/plugin-infection/infection.json --threads=max',
                ]],
            ],
            $composer,
        ));
        $project->write('src/Acme/Thing.php', '<?php');

        $standard = [
            'phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum"/><file>src</file></ruleset>',
            'phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n",
            'vendor/bluenostrum/plugin-phpstan/extension.neon' => self::SHARED_PHPSTAN,
            'vendor/composer/installed.json' => '{"packages": [{"name": "bluenostrum/plugin-phpcs", "version": "1.13.0"},'
                . ' {"name": "bluenostrum/plugin-phpstan", "version": "1.32.0"}, {"name": "bluenostrum/plugin-rector", "version": "1.3.0"}]}',
            'rector.php' => "<?php\n\ndeclare(strict_types=1);\n\nuse Bluenostrum\\Rector\\Preset;\n\nreturn Preset::for(__DIR__);\n",
            'psalm.xml' => self::PSALM_OPEN . '<projectFiles><directory name="src"/><directory name="tests"/></projectFiles></psalm>',
            'phpunit.xml.dist' => self::PHPUNIT,
        ];

        foreach ([...$standard, ...$files] as $file => $content) {
            if ($content !== null) {
                $project->write($file, $content);
            } elseif (is_file($project->path($file))) {
                $project->remove($file);
            }
        }

        return $project;
    }
}
