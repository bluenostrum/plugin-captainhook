<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Command;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project as Manifest;
use Bluenostrum\CaptainHook\Settings;
use Composer\Package\Package;
use Composer\Repository\ArrayRepository;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_map;
use function json_encode;

use const JSON_THROW_ON_ERROR;

#[CoversClass(Pipelines::class)]
#[CoversClass(Command::class)]
final class PipelinesTest extends TestCase
{
    private const string COMPOSER = '/opt/composer';

    /** What verify runs first, whatever is installed. */
    private const array COMPOSER_CHECKS = [
        'composer audit',
        'composer validate --strict',
        'composer normalize --dry-run',
    ];

    /** The directory the project under test sits in, removed with it. */
    private Project $directory;

    /**
     * @param list<Command> $commands
     *
     * @return list<string>
     */
    private function labels(array $commands): array
    {
        return array_map(static fn (Command $command): string => $command->label, $commands);
    }

    /**
     * @param array<string, mixed>                $composer
     * @param array<string, array<string, mixed>> $plugins  each plugin's declaration, by name
     * @param list<string>                        $verify
     * @param list<string>                        $ci
     * @param list<string>|null                   $prePush
     * @param list<string>                        $watch
     */
    private function pipelines(
        array $composer = [],
        array $plugins = [],
        array $verify = [],
        array $ci = [],
        array|null $prePush = null,
        array $watch = [],
    ): Pipelines {
        $this->directory->write('composer.json', json_encode($composer, JSON_THROW_ON_ERROR));

        $packages = [];

        foreach ($plugins as $name => $declaration) {
            $package = new Package($name, '1.0.0.0', '1.0.0');

            $package->setExtra(['bluenostrum' => ['plugin' => $declaration]]);

            $packages[] = $package;
        }

        return new Pipelines(
            Manifest::at($this->directory->root()),
            Plugins::installed(new ArrayRepository($packages)),
            new Settings($verify, $ci, $prePush, $watch),
            self::COMPOSER,
        );
    }

    /** @return iterable<string, array{list<string>|null, bool}> */
    public static function prePushCommands(): iterable
    {
        yield 'no commands of its own' => [null, true];

        yield 'composer verify' => [['composer verify'], true];

        yield 'composer verify with arguments, after another command' => [['true', 'composer  verify --no-ansi'], true];

        yield 'composer verify through a path' => [['vendor/bin/composer verify'], true];

        yield 'another command' => [['composer phpunit'], false];

        yield 'a command named like verify' => [['composer verify-all'], false];

        yield 'a script of its own running verify' => [['bin/push --fast'], true];

        yield 'a script of its own, quoted, running verify' => [['"bin/push"'], true];

        yield 'a script of its own running verify, named with spaces around' => [['  bin/push  '], true];

        yield 'a script of its own running something else' => [['bin/other'], false];

        yield 'a script of its own that does not exist' => [['bin/missing'], false];

        yield 'a directory of its own' => [['bin'], false];

        yield 'a script outside the project, by an absolute path' => [['/bin/push'], false];

        yield 'a script reached through a parent directory' => [['bin/../bin/push'], false];

        yield 'an empty program' => [['""'], false];
    }

    #[Override]
    protected function setUp(): void
    {
        $this->directory = new Project(git: false);
    }

    #[TestDox("ci runs verify, then the project's ci additions, then the plugins' ci commands by name")]
    public function testCi(): void
    {
        $pipelines = $this->pipelines(
            plugins: [
                'bluenostrum/plugin-infection' => ['ci' => ['infection']],
                'bluenostrum/plugin-phpunit' => ['verify' => ['phpunit'], 'ci' => ['coverage']],
            ],
            verify: ['composer migrations'],
            ci: ['composer integration'],
        );

        Assert::assertSame(
            [
                ...self::COMPOSER_CHECKS,
                'composer lint',
                'composer phpunit',
                'composer migrations',
                'composer integration',
                'composer coverage',
                'composer infection',
            ],
            $this->labels($pipelines->ci()),
        );
    }

    #[TestDox('pre-push runs verify unless the project lists its own commands')]
    public function testPrePush(): void
    {
        Assert::assertNull($this->pipelines()->prePush());

        $prePush = $this->pipelines(prePush: ['composer verify', 'bin/integration'])->prePush();

        Assert::assertNotNull($prePush);

        Assert::assertSame(['composer verify', 'bin/integration'], $this->labels($prePush));

        Assert::assertSame(
            [['bash', '-c', 'composer verify'], ['bash', '-c', 'bin/integration']],
            array_map(static fn (Command $command): array => $command->argv, $prePush),
        );
    }

    /** @param list<string>|null $prePush */
    #[DataProvider('prePushCommands')]
    #[TestDox('pre-push runs verify with $_dataName: $runs')]
    public function testPrePushRunsVerify(array|null $prePush, bool $runs): void
    {
        $this->directory->write('bin/push', "#!/usr/bin/env bash\nset -e\ncomposer verify\necho pushed\n");

        $this->directory->write('bin/other', "#!/usr/bin/env bash\ncomposer verify-all\ncomposer phpunit\n");

        Assert::assertSame($runs, $this->pipelines(prePush: $prePush)->prePushRunsVerify());
    }

    #[TestDox("The steps run Composer's checks and the tools through Composer, the additions through bash")]
    public function testTheStepsRunThroughComposerOrBash(): void
    {
        $verify = $this->pipelines(verify: ['vendor/bin/tool "$HOME"'])->verify();

        Assert::assertSame(
            [
                [self::COMPOSER, 'audit'],
                [self::COMPOSER, 'validate', '--strict'],
                [self::COMPOSER, 'normalize', '--dry-run'],
                [self::COMPOSER, 'lint'],
                ['bash', '-c', 'vendor/bin/tool "$HOME"'],
            ],
            array_map(static fn (Command $command): array => $command->argv, $verify),
        );
    }

    #[TestDox("verify runs the plugins' commands in the tools' order, the others after by name, then the additions")]
    public function testVerifyOrdersThePluginCommands(): void
    {
        $pipelines = $this->pipelines(
            plugins: [
                'bluenostrum/plugin-zeta' => ['verify' => ['zeta']],
                'bluenostrum/plugin-phpunit' => ['verify' => ['phpunit']],
                'bluenostrum/plugin-psalm' => ['verify' => ['psalm']],
                'bluenostrum/plugin-alpha' => ['verify' => ['alpha']],
                'bluenostrum/plugin-phpstan' => ['verify' => ['phpstan']],
                'bluenostrum/plugin-rector' => ['verify' => ['rector']],
                'bluenostrum/plugin-phpcs' => ['verify' => ['phpcs']],
                'bluenostrum/plugin-dependency-analyser' => ['verify' => ['deps']],
            ],
            verify: ['vendor/bin/tool check', 'composer migrations'],
        );

        $shared = [
            ...self::COMPOSER_CHECKS,
            'composer lint',
            'composer deps',
            'composer phpcs',
            'composer rector',
            'composer phpstan',
            'composer psalm',
            'composer phpunit',
            'composer alpha',
            'composer zeta',
        ];

        Assert::assertSame(
            [...$shared, 'vendor/bin/tool check', 'composer migrations'],
            $this->labels($pipelines->verify()),
        );

        Assert::assertSame($shared, $pipelines->automatic());
    }

    #[TestDox("verify runs Composer's checks, then lint, without plugins or additions")]
    public function testVerifyWithoutPlugins(): void
    {
        $pipelines = $this->pipelines();

        Assert::assertSame([...self::COMPOSER_CHECKS, 'composer lint'], $this->labels($pipelines->verify()));

        Assert::assertSame($this->labels($pipelines->verify()), $this->labels($pipelines->ci()));
    }

    #[TestDox("The stamps watch the autoload directories, standard files and project's paths that exist, once each")]
    public function testWatch(): void
    {
        $files = [
            'src/A.php',
            'lib/B.php',
            'tests/C.php',
            'fixtures/d.json',
            'bin/tool',
            'extension.neon',
            'docs/index.md',
            'notes.txt',
        ];

        foreach ($files as $file) {
            $this->directory->write($file, '');
        }

        $pipelines = $this->pipelines(
            composer: [
                'autoload' => ['psr-4' => ['Acme\\' => 'src/', 'Acme\\Lib\\' => './lib', 'Acme\\Gone\\' => 'gone/']],
                'autoload-dev' => [
                    'psr-4' => ['Acme\\Tests\\' => 'tests/', 'Acme\\Root\\' => '', 'Acme\\Fixtures\\' => 'fixtures'],
                ],
            ],
            watch: ['docs', './src', 'composer.json', 'notes.txt', '', 'missing.txt'],
        );

        Assert::assertSame(
            ['src/', 'lib/', 'tests/', 'fixtures/', 'bin/', 'composer.json', 'extension.neon', 'docs/', 'notes.txt'],
            $pipelines->watch(),
        );
    }
}
