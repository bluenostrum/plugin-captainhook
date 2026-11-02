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
                'bluenostrum-dev' => ['check' => ['composer lint'], 'pre-push' => ['true']],
            ],
        ]);
        $project->write('src/Thing.php', '<?php');
        $project->write('phpunit.xml', '<phpunit/>');
        $project->remove('composer-dependency-analyser.php');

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
            'extra' => ['bluenostrum-dev' => ['check' => [
                'composer audit',
                'composer validate --strict',
                'composer normalize --dry-run',
                'composer lint',
                'composer deps',
            ]]],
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
            "extra.bluenostrum-dev.ci must run \"composer infection\": the project has PHP code, so CI mutation-tests it.\n"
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
            ['extra' => ['bluenostrum-dev' => [
                'check' => [...self::CHECK, 'vendor/bin/tool lint'],
                'ci' => [...self::CHECK, 'composer phpunit -- --fail-on-skipped', 'composer infection'],
                'pre-push' => ['bin/check-against-postgres'],
            ]]],
            ['bin/check-against-postgres' => "#!/usr/bin/env bash\ndocker compose up -d --wait\n\"\${BLUENOSTRUM_DEV:-vendor/bin/bluenostrum-dev}\" check\n"],
        ];

        yield 'ci is check\'s, with mutation testing in it' => [
            ['extra' => ['bluenostrum-dev' => ['check' => self::CI, 'ci' => null]]],
            [],
        ];

        yield 'minimum-stability is stable' => [['minimum-stability' => 'stable'], []];

        yield 'deps script is a single command' => [['scripts' => ['deps' => 'vendor/bin/composer-dependency-analyser']], []];

        yield 'tool scripts name their own configurations' => [
            ['scripts' => [
                'phpstan' => 'phpstan analyse -c phpstan.neon',
                'psalm' => 'psalm --config=./psalm.xml',
                'rector' => 'vendor/bin/rector process --dry-run --config rector.php',
                'phpunit' => 'phpunit --configuration phpunit.xml.dist --testsuite=unit',
            ]],
            [],
        ];

        yield 'phpcs scopes sniffs and the run to paths' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><arg value="sp"/><arg name="ignore" value="*/vendor/*"/>'
                . '<config name="ignore_warnings_on_exit" value="0"/><rule ref="Bluenostrum" />'
                . '<exclude-pattern>tests/Fixture</exclude-pattern>'
                . '<rule ref="Generic.Files.LineLength"><exclude-pattern>tests/*</exclude-pattern></rule>'
                . '<rule ref="Bluenostrum.Enums.EnumValueSnakeCase"><exclude-pattern>src/Http/HttpMethod.php</exclude-pattern></rule>'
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

        yield 'rector skips paths, and rules for paths' => [
            [],
            ['rector.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                use Bluenostrum\Rector\Preset;
                use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;

                // Preset::for() is the whole configuration; withPaths() would replace its paths.
                return Preset::for( __DIR__ )
                    ->withSkip([
                        __DIR__ . '/tests/Fixture/*',
                        ReadOnlyPropertyRector::class => [__DIR__ . '/src/Entity.php'],
                        ReadOnlyPropertyRector::class => [__DIR__ . '/tests'],
                    ])
                    ->withSkipPath(__DIR__ . '/tests/Stub');
                PHP],
        ];

        yield 'rector names the preset in full' => [[], ['rector.php' => "<?php\n\nreturn \\Bluenostrum\\Rector\\Preset::for(__DIR__);\n"]];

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
            ['extra' => ['bluenostrum-dev' => [
                'check' => ['composer audit', 'composer validate', 'composer lint', 'composer deps', 'composer phpunit'],
                'pre-push' => ['true', 'bin/integration'],
            ]]],
            ['bin/integration' => "#!/usr/bin/env bash\n# runs after check\ncomposer phpunit-integration\n"],
            "extra.bluenostrum-dev.check must run \"composer validate --strict\".\n"
            . "extra.bluenostrum-dev.check must run \"composer normalize --dry-run\".\n"
            . "extra.bluenostrum-dev.check must run \"composer phpcs\".\n"
            . "extra.bluenostrum-dev.check must run \"composer rector\".\n"
            . "extra.bluenostrum-dev.check must run \"composer phpstan\".\n"
            . "extra.bluenostrum-dev.check must run \"composer psalm\".\n"
            . "extra.bluenostrum-dev.pre-push must run \"\$BLUENOSTRUM_DEV\" check, directly or from a script of the project's own.\n",
        ];

        yield 'pipelines run scripts it does not define' => [
            ['extra' => ['bluenostrum-dev' => [
                'check' => [...self::CHECK, 'composer typos'],
                'pre-push' => ['"$BLUENOSTRUM_DEV" check', 'composer typos -- --fix', 'composer e2e'],
            ]]],
            [],
            'extra.bluenostrum-dev.check runs "composer typos", but composer.json has no "typos" script:'
            . " add it to scripts, or drop the command.\n"
            . 'extra.bluenostrum-dev.pre-push runs "composer e2e", but composer.json has no "e2e" script:'
            . " add it to scripts, or drop the command.\n",
        ];

        yield 'ci runs no mutation testing' => [
            ['extra' => ['bluenostrum-dev' => ['ci' => self::CHECK]]],
            [],
            "extra.bluenostrum-dev.ci must run \"composer infection\": the project has PHP code, so CI mutation-tests it.\n",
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
                'extra' => ['bluenostrum-dev' => ['ci' => [
                    ...self::CHECK,
                    'composer phpunit -- --filter Smoke',
                    'composer infection',
                ]]],
                'scripts' => [
                    'phpcs' => 'phpcs -n --runtime-set ignore_warnings_on_exit 1',
                    'phpstan' => 'php vendor/bin/phpstan analyse --level=0 -c other.neon',
                    'psalm' => 'echo skipped',
                    'rector' => 'rector process',
                    'phpunit' => ['@putenv XDEBUG_MODE=off', 'phpunit --no-configuration --exclude-group slow'],
                ],
            ],
            [],
            "scripts.phpcs must not pass -n to phpcs: it narrows what the tool checks.\n"
            . "scripts.phpcs must not pass --runtime-set to phpcs: it narrows what the tool checks.\n"
            . "scripts.phpstan must not pass --level to phpstan: it narrows what the tool checks.\n"
            . "scripts.phpstan must not point phpstan at other.neon: it reads phpstan.neon.\n"
            . "scripts.psalm must run psalm.\n"
            . "scripts.rector must pass --dry-run, so check reports what Rector would change.\n"
            . "scripts.phpunit must not pass --no-configuration to phpunit: it narrows what the tool checks.\n"
            . "scripts.phpunit must not pass --exclude-group to phpunit: it narrows what the tool checks.\n"
            . "extra.bluenostrum-dev.ci must not pass --filter to phpunit: it narrows what the tool checks.\n",
        ];

        yield 'minimum-stability allows dev releases' => [
            ['minimum-stability' => 'dev'],
            [],
            "minimum-stability is \"dev\": remove it, or set it to \"stable\", so only stable releases are installed.\n",
        ];

        yield 'dependency analysis is gone' => [
            ['scripts' => ['deps' => ['@putenv XDEBUG_MODE=off', 'phpstan analyse']]],
            ['composer-dependency-analyser.php' => null],
            "composer-dependency-analyser.php must exist: it configures what composer deps checks.\n"
            . "scripts.deps must run composer-dependency-analyser.\n",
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

        yield 'phpcs switches sniffs off' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum"><exclude name="Generic.Files.LineLength"/></rule>'
                . '<rule ref="Squiz.Commenting.FunctionComment"><severity>0</severity></rule>'
                . '<rule ref="Squiz.Strings.DoubleQuoteUsage"><exclude-pattern>src/*</exclude-pattern></rule></ruleset>'],
            'phpcs.xml.dist must not exclude Generic.Files.LineLength from the Bluenostrum rule:'
            . " scope it with <exclude-pattern> under <rule ref=\"Generic.Files.LineLength\">, or fix the code.\n"
            . 'phpcs.xml.dist must not set <severity>0</severity> on Squiz.Commenting.FunctionComment:'
            . " scope it with <exclude-pattern> instead, or fix the code.\n"
            . 'phpcs.xml.dist must not switch Squiz.Strings.DoubleQuoteUsage off for all of src/:'
            . " exclude only the files that need it.\n",
        ];

        yield 'phpcs excludes whole roots and lets findings pass' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum"/>'
                . '<exclude-pattern>tests/*</exclude-pattern><arg name="ignore" value="*/vendor/*,src"/>'
                . '<arg name="warning-severity" value="0"/><arg value="sn"/>'
                . '<config name="ignore_warnings_on_exit" value="1"/></ruleset>'],
            "phpcs.xml.dist must not exclude all of tests/: exclude only the files that need it.\n"
            . "phpcs.xml.dist must not exclude all of src/: exclude only the files that need it.\n"
            . "phpcs.xml.dist must not set <arg name=\"warning-severity\">: it changes what the shared standard reports.\n"
            . "phpcs.xml.dist must not pass -n: warnings fail the run too.\n"
            . "phpcs.xml.dist must not set ignore_warnings_on_exit: every finding fails the run.\n",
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

        yield 'phpstan leaves out the shared rules and lowers what they set' => [
            [],
            ['phpstan.neon' => "parameters:\n    level: 8\n    checkUninitializedProperties: false\n"
                . "    treatPhpDocTypesAsCertain: false\n    strictRules:\n        booleansInConditions: no\n"
                . "    type_coverage:\n        param: 50\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n"
            . "phpstan.neon must not set parameters.level to 8: the shared extension.neon sets it to max.\n"
            . "phpstan.neon must not set parameters.checkUninitializedProperties to false: the shared extension.neon sets it to true.\n"
            . "phpstan.neon must not set parameters.treatPhpDocTypesAsCertain to false: it switches off a check the shared rules run.\n"
            . "phpstan.neon must not set parameters.strictRules.booleansInConditions to false: it switches off a check the shared rules run.\n"
            . "phpstan.neon must not set parameters.type_coverage.param to 50: the shared extension.neon sets it to 100.\n",
        ];

        yield 'phpstan weakens through quoted keys, inline maps and replaced lists' => [
            [],
            ['phpstan.neon' => "includes: [vendor/bluenostrum/plugin-phpstan/extension.neon]\n"
                . "parameters:\n    'level': 5\n    paths!:\n        - src\n"
                . "    strictRules: {allRules: false, noVariableVariables: true}\n"],
            "phpstan.neon must not set parameters.paths!: the ! replaces what the shared extension.neon sets; add to paths instead.\n"
            . "phpstan.neon must not set parameters.level to 5: the shared extension.neon sets it to max.\n"
            . "phpstan.neon must not set parameters.strictRules.allRules to false: it switches off a check the shared rules run.\n",
        ];

        yield 'phpstan ignores and excludes too much, and includes a baseline' => [
            [],
            ['phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n    - phpstan-baseline.neon\n"
                . "parameters:\n    ignoreErrors:\n        - '#Call to an undefined method#'\n"
                . "        - identifier: argument.type\n"
                . "        -\n            identifier: missingType.iterableValue\n            path: src/*\n"
                . "    excludePaths:\n        - src\n        - tests/Fixture\n"],
            'phpstan.neon must scope the ignoreErrors entry for #Call to an undefined method# with path: or paths:,'
            . " so it ignores only where it must.\n"
            . "phpstan.neon must scope the ignoreErrors entry for argument.type with path: or paths:, so it ignores only where it must.\n"
            . 'phpstan.neon must not ignore missingType.iterableValue in all of src/:'
            . " scope the ignoreErrors entry to the files that need it.\n"
            . "phpstan.neon must not exclude all of src/ from analysis: exclude only the files that need it.\n"
            . 'phpstan.neon must not include phpstan-baseline.neon:'
            . " fix the baselined errors, or scope an ignoreErrors entry to each file.\n",
        ];

        yield 'phpstan takes its rules from an extension.neon that skips the shared one' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - extension.neon\n",
                'extension.neon' => "parameters:\n    level: 5\n",
            ],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n"
            . "extension.neon must not set parameters.level to 5: the shared extension.neon sets it to max.\n",
        ];

        yield 'phpstan includes the shared rules and a file of its own that weakens them' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n    - resources/phpstan/local.neon\n",
                'resources/phpstan/local.neon' => "parameters:\n    checkUninitializedProperties: off\n",
            ],
            'resources/phpstan/local.neon must not set parameters.checkUninitializedProperties to false:'
            . " the shared extension.neon sets it to true.\n",
        ];

        yield 'phpstan includes an extension.neon that does not exist' => [
            [],
            ['phpstan.neon' => "includes:\n    - extension.neon\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, directly or through bluenostrum/framework's or the project's own extension.neon.\n"
            . "phpstan.neon includes extension.neon, which does not exist.\n",
        ];

        yield 'phpstan includes the shared rules before composer install' => [
            [],
            ['vendor/bluenostrum/plugin-phpstan/extension.neon' => null],
            'phpstan.neon includes vendor/bluenostrum/plugin-phpstan/extension.neon, which does not exist:'
            . " run composer install.\n",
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
            . " configure the rest through withSkip().\n"
            . "rector.php must return Preset::for(__DIR__), with Bluenostrum\\Rector\\Preset imported.\n",
        ];

        yield 'rector reconfigures the preset and skips rules everywhere' => [
            [],
            ['rector.php' => <<<'PHP'
                <?php

                use Bluenostrum\Rector\Preset;

                return Preset::for(__DIR__)
                    ->WITHPATHS([__DIR__ . '/src'])
                    ->withPreparedSets(deadCode: false)
                    ->withSkip([
                        SomeRector::class,
                        'Rector\Foo',
                        __DIR__ . '/src',
                        OtherRector::class => [__DIR__ . '/src/*'],
                    ])
                    ->withSkipPath(__DIR__ . '/tests/');
                PHP],
            "rector.php must not call WITHPATHS() on the preset: only withSkip() and withSkipPath() may follow Preset::for(__DIR__).\n"
            . "rector.php must not call withPreparedSets() on the preset: only withSkip() and withSkipPath() may follow Preset::for(__DIR__).\n"
            . "rector.php must not skip SomeRector::class everywhere: name the paths it skips, SomeRector::class => [__DIR__ . '/path'].\n"
            . "rector.php must not skip 'Rector\\Foo' everywhere: name the paths it skips, 'Rector\\Foo' => [__DIR__ . '/path'].\n"
            . "rector.php must not skip all of src/: skip only the files that need it.\n"
            . "rector.php must not skip OtherRector::class for all of src/: skip it only for the files that need it.\n"
            . "rector.php must not skip all of tests/: skip only the files that need it.\n",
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
                'extra' => ['bluenostrum-dev' => ['ci' => self::CI]],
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
