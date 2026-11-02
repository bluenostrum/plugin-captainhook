<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_replace_recursive;
use function is_file;
use function sprintf;
use function str_replace;

#[CoversFile(__DIR__ . '/../src/config.php')]
final class ConfigTest extends TestCase
{
    // A phpunit.xml.dist that sets every attribute doctor requires.
    private const string PHPUNIT = '<?xml version="1.0"?><phpunit requireCoverageMetadata="true"'
        . ' beStrictAboutChangesToGlobalState="true" beStrictAboutOutputDuringTests="true"'
        . ' failOnDeprecation="true" failOnNotice="true" failOnPhpunitDeprecation="true"'
        . ' failOnPhpunitNotice="true" failOnPhpunitWarning="true" failOnRisky="true"'
        . ' failOnWarning="true" executionOrder="random"/>';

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
            "src/\nlib/\ntests/\ncomposer.json\ncomposer-dependency-analyser.php\nphpstan.neon\nmigrations/\n",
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
        $project->write('migrations/Version1.php', '');
        $project->write('docker/Dockerfile', '');
        $project->write('src/Thing.php', '');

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
            'extra' => ['captainhook' => ['config' => 'captainhook.dev.json']],
        ]);
        $project->write('src/Thing.php', '<?php');
        $project->remove('composer-dependency-analyser.php');

        $process = $project->config('doctor');

        Assert::assertSame(0, $process->getExitCode());
        Assert::assertSame('', $process->getErrorOutput());
    }

    #[TestDox('doctor passes a PHP project that requires the plugins and keeps the shared tool configurations')]
    public function testDoctorPassesAStandardPhpProject(): void
    {
        $process = self::phpProject()->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
    }

    #[TestDox('doctor asks a project without PHP code under its autoload paths for no tool plugin, configuration or mutation testing')]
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
            'extra' => ['bluenostrum-dev' => ['check' => ['composer deps']]],
        ]);
        $project->write('tests/ThingTest.php', '<?php');
        $project->write('resources/run.php', '<?php');

        $process = $project->config('doctor');

        Assert::assertSame('', $process->getErrorOutput());
        Assert::assertSame(0, $process->getExitCode());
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

        yield 'commands pass arguments, call Composer\'s own commands and run other programs' => [
            ['extra' => ['bluenostrum-dev' => [
                'check' => ['composer audit', 'composer validate --strict', 'composer normalize --dry-run', 'vendor/bin/tool lint'],
                'ci' => ['composer phpunit -- --fail-on-skipped', 'composer infection'],
                'pre-push' => ['"$BLUENOSTRUM_DEV" check', 'bin/integration'],
            ]]],
            [],
        ];

        yield 'minimum-stability is stable' => [['minimum-stability' => 'stable'], []];

        yield 'deps script is a single command' => [['scripts' => ['deps' => 'vendor/bin/composer-dependency-analyser']], []];

        yield 'phpcs scopes a sniff to paths' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum" /><exclude-pattern>tests/Fixture</exclude-pattern>'
                . '<rule ref="Generic.Files.LineLength"><exclude-pattern>tests/*</exclude-pattern></rule></ruleset>'],
        ];

        yield 'phpstan takes the rules through the framework' => [
            [],
            ['phpstan.neon' => "parameters:\n    paths:\n        - bin\n\nincludes:\n    - vendor/bluenostrum/framework/extension.neon\n"],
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
                'phpstan.neon' => "includes:\n    - extension.neon\n",
                'extension.neon' => "parameters:\n    level: max\n",
            ],
        ];

        yield 'phpstan turns more on' => [
            [],
            ['phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n"
                . "parameters:\n    checkUninitializedProperties: true\n    strictRules: {allRules: true}\n"],
        ];

        yield 'rector skips paths' => [
            [],
            ['rector.php' => "<?php\n\nreturn Preset::for( __DIR__ )\n    ->withSkip([__DIR__ . '/tests/Fixture']);\n"],
        ];

        yield 'psalm spells its directories as paths' => [
            [],
            ['psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="1" xmlns="https://getpsalm.org/schema/config">'
                . '<projectFiles><directory name="./src/"/><directory name="bin"/><directory name="tests/"/></projectFiles></psalm>'],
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

        yield 'pipelines run scripts it does not define' => [
            ['extra' => ['bluenostrum-dev' => [
                'check' => ['composer audit', 'composer typos'],
                'pre-push' => ['composer typos -- --fix', 'composer e2e'],
            ]]],
            [],
            'extra.bluenostrum-dev.check runs "composer typos", but composer.json has no "typos" script:'
            . " add it to scripts, or drop the command.\n"
            . 'extra.bluenostrum-dev.pre-push runs "composer e2e", but composer.json has no "e2e" script:'
            . " add it to scripts, or drop the command.\n",
        ];

        yield 'ci runs no mutation testing' => [
            ['extra' => ['bluenostrum-dev' => ['ci' => ['composer phpunit']]]],
            [],
            "extra.bluenostrum-dev.ci must run \"composer infection\": the project has PHP code, so CI mutation-tests it.\n",
        ];

        yield 'infection script drops the timeout and the shared configuration' => [
            ['scripts' => ['infection' => ['@putenv XDEBUG_MODE=coverage', 'infection --threads=max']]],
            [],
            'scripts.infection must start with "Composer\\\\Config::disableProcessTimeout",'
            . " or Composer stops Infection after 300 seconds.\n"
            . 'scripts.infection must pass --configuration=vendor/bluenostrum/plugin-infection/infection.json,'
            . " so Infection runs the shared configuration.\n",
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

        yield 'tool configurations are missing' => [
            [],
            ['phpcs.xml.dist' => null, 'phpstan.neon' => null, 'rector.php' => null, 'psalm.xml' => null, 'phpunit.xml.dist' => null],
            "phpcs.xml.dist must exist: the project has PHP code to check.\n"
            . "phpstan.neon must exist: the project has PHP code to check.\n"
            . "rector.php must exist: the project has PHP code to check.\n"
            . "psalm.xml must exist: the project has PHP code to check.\n"
            . "phpunit.xml.dist must exist: the project has PHP code to check.\n",
        ];

        yield 'phpcs switches sniffs off for the whole project' => [
            [],
            ['phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum"><exclude name="Generic.Files.LineLength"/></rule>'
                . '<rule ref="Squiz.Commenting.FunctionComment"><severity>0</severity></rule></ruleset>'],
            'phpcs.xml.dist must not exclude Generic.Files.LineLength from the Bluenostrum rule:'
            . " scope it with <exclude-pattern> under <rule ref=\"Generic.Files.LineLength\">, or fix the code.\n"
            . 'phpcs.xml.dist must not set <severity>0</severity> on Squiz.Commenting.FunctionComment:'
            . " scope it with <exclude-pattern> instead, or fix the code.\n",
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

        yield 'phpstan configures its own level and switches strictness off' => [
            [],
            ['phpstan.neon' => "parameters:\n    level: 8\n    checkUninitializedProperties: false\n"
                . "    strictRules:\n        booleansInConditions: no\n"],
            "phpstan.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon, or bluenostrum/framework's, which includes it.\n"
            . "phpstan.neon must not set parameters.level: the shared extension.neon sets it to max.\n"
            . "phpstan.neon must not set parameters.checkUninitializedProperties to false: the shared extension.neon enables it.\n"
            . "phpstan.neon must not set parameters.strictRules.booleansInConditions to false: the shared extension.neon enables it.\n",
        ];

        yield 'phpstan switches strict rules off inline' => [
            [],
            ['phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n"
                . "parameters:\n    strictRules: {allRules: false, noVariableVariables: true}\n"],
            "phpstan.neon must not set parameters.strictRules.allRules to false: the shared extension.neon enables it.\n",
        ];

        yield 'phpstan takes its rules from an extension.neon that skips the shared one' => [
            [],
            [
                'phpstan.neon' => "includes:\n    - extension.neon\n",
                'extension.neon' => "parameters:\n    level: 5\n",
            ],
            'extension.neon must include vendor/bluenostrum/plugin-phpstan/extension.neon,'
            . " since phpstan.neon takes the shared rules through it.\n"
            . "extension.neon must not set parameters.level: the shared extension.neon sets it to max.\n",
        ];

        yield 'phpstan includes an extension.neon that does not exist' => [
            [],
            ['phpstan.neon' => "includes:\n    - extension.neon\n"],
            "phpstan.neon includes extension.neon, which does not exist.\n",
        ];

        yield 'rector configures itself' => [
            [],
            ['rector.php' => "<?php\n\nreturn RectorConfig::configure()\n    ->withPaths([__DIR__ . '/src'])\n    ->withPhpSets();\n"],
            "rector.php must return Preset::for(__DIR__), from bluenostrum/plugin-rector.\n"
            . "rector.php must not call withPaths(): the preset sets the paths.\n"
            . "rector.php must not call withPhpSets(): the preset sets the PHP version.\n",
        ];

        yield 'psalm lowers its level, baselines issues and skips the tests' => [
            [],
            ['psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="2" errorBaseline="psalm-baseline.xml"'
                . ' xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="src"/></projectFiles></psalm>'],
            "psalm.xml must set errorLevel=\"1\".\n"
            . "psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one where it occurs.\n"
            . "psalm.xml must list <directory name=\"tests\"/> under <projectFiles>.\n",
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
     * A project with PHP code under its autoload path, mutation-tested in
     * ci and configured with the shared tool configurations, so doctor
     * passes; then the overrides.
     *
     * @param array<string, mixed> $composer merged over the standard composer.json
     * @param array<string, string|null> $files written over the standard ones; null removes one
     */
    private static function phpProject(array $composer = [], array $files = []): Project
    {
        $project = new Project(array_replace_recursive(
            [
                'autoload' => ['psr-4' => ['Acme\\' => 'src/']],
                'extra' => ['bluenostrum-dev' => ['ci' => ['composer infection']]],
                'scripts' => ['infection' => [
                    'Composer\\Config::disableProcessTimeout',
                    'infection --configuration=vendor/bluenostrum/plugin-infection/infection.json',
                ]],
            ],
            $composer,
        ));
        $project->write('src/Acme/Thing.php', '<?php');

        $standard = [
            'phpcs.xml.dist' => '<?xml version="1.0"?><ruleset><rule ref="Bluenostrum"/><file>src</file></ruleset>',
            'phpstan.neon' => "includes:\n    - vendor/bluenostrum/plugin-phpstan/extension.neon\n",
            'rector.php' => "<?php\n\nreturn Preset::for(__DIR__);\n",
            'psalm.xml' => '<?xml version="1.0"?><psalm errorLevel="1" xmlns="https://getpsalm.org/schema/config">'
                . '<projectFiles><directory name="src"/><directory name="tests"/></projectFiles></psalm>',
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

    #[TestDox('A command list that is empty or holds a multi-line entry is rejected')]
    public function testCommandListsMustHoldOneLineCommands(): void
    {
        $empty = new Project(['extra' => ['bluenostrum-dev' => ['check' => []]]]);
        $multiLine = new Project(['extra' => ['bluenostrum-dev' => ['check' => ["true\nfalse"]]]]);

        Assert::assertSame(2, $empty->config('check')->getExitCode());
        Assert::assertSame(2, $multiLine->config('check')->getExitCode());
    }
}
