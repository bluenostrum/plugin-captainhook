<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Project as Manifest;
use JsonException;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;
use function sprintf;
use function symlink;

use const JSON_THROW_ON_ERROR;

#[CoversClass(Manifest::class)]
final class ProjectTest extends TestCase
{
    /** The directory the composer.json under test sits in, removed with it. */
    private Project $directory;

    /** @return iterable<string, array{array<mixed>, string, bool}> */
    public static function allowPlugins(): iterable
    {
        yield 'true allows every plugin' => [['allow-plugins' => true], 'acme/plugin', true];

        yield 'false allows none' => [['allow-plugins' => false], 'acme/plugin', false];

        yield 'no config allows none' => [[], 'acme/plugin', false];

        yield 'a key naming it allows it' => [['allow-plugins' => ['acme/plugin' => true]], 'acme/plugin', true];

        yield 'a key naming it refuses it' => [['allow-plugins' => ['acme/plugin' => false]], 'acme/plugin', false];

        yield 'a key naming another allows it not' => [
            ['allow-plugins' => ['acme/other' => true]],
            'acme/plugin',
            false,
        ];

        yield 'a pattern matches across the name' => [['allow-plugins' => ['acme/*' => true]], 'acme/plugin', true];

        yield 'a pattern matches whole names only' => [
            ['allow-plugins' => ['acme/plug' => true]],
            'acme/plugin',
            false,
        ];

        yield 'a pattern matches from the start only' => [['allow-plugins' => ['cme/*' => true]], 'acme/plugin', false];

        yield 'a pattern matches regardless of case' => [
            ['allow-plugins' => ['ACME/Plugin' => true]],
            'acme/plugin',
            true,
        ];

        yield 'a pattern takes no regular expression' => [
            ['allow-plugins' => ['acme.plugin' => true]],
            'acme/plugin',
            false,
        ];

        yield 'the first key matching decides' => [
            ['allow-plugins' => ['acme/other' => false, 'acme/plugin' => false, 'acme/*' => true]],
            'acme/plugin',
            false,
        ];

        yield 'a key matching with anything but true refuses it' => [
            ['allow-plugins' => ['acme/plugin' => 'yes', 'acme/*' => true]],
            'acme/plugin',
            false,
        ];
    }

    /** @param array<string, mixed> $composer */
    private function manifest(array $composer): Manifest
    {
        $this->directory->write('composer.json', json_encode($composer, JSON_THROW_ON_ERROR));

        return Manifest::at($this->directory->root());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>, bool}> */
    public static function phpCode(): iterable
    {
        yield 'nothing' => [[], [], false];

        yield 'PHP nested under src/' => [[], ['src/Acme/Domain/Thing.php' => '<?php'], true];

        yield 'only other files under src/' => [[], ['src/README.md' => '', 'src/Acme/data.json' => '{}'], false];

        yield 'a directory under src/ named like PHP' => [[], ['src/Thing.php/README' => ''], false];

        yield 'PHP under an autoload directory' => [
            ['autoload' => ['psr-4' => ['Acme\\' => './lib/']]],
            ['lib/Thing.php' => '<?php'],
            true,
        ];

        yield 'a PHP file the classmap names' => [
            ['autoload' => ['classmap' => ['resources/functions.php']]],
            ['resources/functions.php' => '<?php'],
            true,
        ];

        yield 'another file the classmap names' => [
            ['autoload' => ['classmap' => ['resources/data.txt']]],
            ['resources/data.txt' => ''],
            false,
        ];

        yield 'a PHP file the classmap names that does not exist' => [
            ['autoload' => ['classmap' => ['resources/missing.php']]],
            [],
            false,
        ];

        yield 'PHP under an autoload-dev directory only' => [
            ['autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/']]],
            ['tests/ThingTest.php' => '<?php'],
            false,
        ];
    }

    /** Why the project in the directory is refused. */
    private function refusal(): string
    {
        try {
            Manifest::at($this->directory->root());
        } catch (RuntimeException $runtimeException) {
            return $runtimeException->getMessage();
        }

        Assert::fail('The project was accepted.');
    }

    #[Override]
    protected function setUp(): void
    {
        $this->directory = new Project(git: false);
    }

    /** @param array<mixed> $config */
    #[DataProvider('allowPlugins')]
    #[TestDox('config.allow-plugins is read as Composer reads it when $_dataName')]
    public function testAllowsPlugin(array $config, string $plugin, bool $allowed): void
    {
        Assert::assertSame($allowed, $this->manifest(['config' => $config])->allowsPlugin($plugin));
    }

    #[TestDox('A project without composer.json is refused, naming its root')]
    public function testAtRefusesAMissingComposerJson(): void
    {
        $this->directory->remove('composer.json');

        Assert::assertSame(
            sprintf('No readable composer.json in %s; run it from the project root.', $this->directory->root()),
            $this->refusal(),
        );
    }

    #[TestDox('A project whose composer.json is no JSON is refused, with the parse error')]
    public function testAtRefusesInvalidJson(): void
    {
        $this->directory->write('composer.json', '{"name": ');

        try {
            Manifest::at($this->directory->root());
        } catch (RuntimeException $runtimeException) {
            Assert::assertSame(
                sprintf('%s is not valid JSON.', $this->directory->path('composer.json')),
                $runtimeException->getMessage(),
            );

            Assert::assertInstanceOf(JsonException::class, $runtimeException->getPrevious());

            Assert::assertSame(4, $runtimeException->getCode());

            return;
        }

        Assert::fail('The invalid JSON was accepted.');
    }

    #[TestDox('A project whose composer.json holds no object is refused')]
    public function testAtRefusesJsonThatIsNoObject(): void
    {
        $this->directory->write('composer.json', '"acme/project"');

        Assert::assertSame(
            sprintf('%s is not a JSON object.', $this->directory->path('composer.json')),
            $this->refusal(),
        );
    }

    #[TestDox('The autoload paths are every PSR-4, PSR-0 and classmap entry of the section, in order')]
    public function testAutoloadPaths(): void
    {
        $project = $this->manifest([
            'autoload' => [
                'psr-4' => ['Acme\\' => 'src/', 'Acme\\More\\' => ['lib/', 5, 'more/'], 'Acme\\Odd\\' => 7],
                'psr-0' => ['Legacy_' => 'legacy/'],
                'classmap' => ['maps/', 9, 'functions.php'],
            ],
            'autoload-dev' => ['psr-4' => ['Acme\\Tests\\' => 'tests/'], 'classmap' => 'fixtures/'],
        ]);

        Assert::assertSame(
            ['src/', 'lib/', 'more/', 'legacy/', 'maps/', 'functions.php'],
            $project->autoloadPaths('autoload'),
        );

        Assert::assertSame(['tests/', 'fixtures/'], $project->autoloadPaths('autoload-dev'));

        Assert::assertSame([], $this->manifest(['autoload' => 'src/'])->autoloadPaths('autoload'));
    }

    /**
     * @param array<string, mixed>  $composer
     * @param array<string, string> $files
     */
    #[DataProvider('phpCode')]
    #[TestDox('A project has PHP code with $_dataName: $expected')]
    public function testHasPhpCode(array $composer, array $files, bool $expected): void
    {
        foreach ($files as $file => $content) {
            $this->directory->write($file, $content);
        }

        Assert::assertSame($expected, $this->manifest($composer)->hasPhpCode());
    }

    #[TestDox('A project has PHP code a link under src/ reaches')]
    public function testHasPhpCodeThroughALink(): void
    {
        $this->directory->write('resources/Thing.php', '<?php');

        $this->directory->write('src/README.md', '');

        symlink($this->directory->path('resources'), $this->directory->path('src/Linked'));

        Assert::assertTrue($this->manifest([])->hasPhpCode());
    }

    #[TestDox('The lint paths are the autoload paths and conventional directories that exist, each once')]
    public function testLintPaths(): void
    {
        $files = [
            'src/A.php',
            'lib/B.php',
            'tests/C.php',
            'fixtures/D.php',
            'bin/tool',
            'public/index.php',
            'functions.php',
        ];

        foreach ($files as $file) {
            $this->directory->write($file, '<?php');
        }

        $project = $this->manifest([
            'autoload' => [
                'psr-4' => ['Acme\\' => './src/', 'Acme\\Lib\\' => ['lib', 'missing/'], 'Root\\' => ''],
                'classmap' => ['functions.php', '/elsewhere/'],
            ],
            'autoload-dev' => [
                'psr-4' => ['Acme\\Tests\\' => 'tests/', 'Acme\\Again\\' => 'src', 'Acme\\Fixtures\\' => 'fixtures'],
            ],
        ]);

        Assert::assertSame(
            ['src', 'lib', 'functions.php', 'tests', 'fixtures', 'bin', 'public'],
            $project->lintPaths(),
        );
    }

    #[TestDox('The sections read as composer.json holds them, anything of another shape as none')]
    public function testSections(): void
    {
        $project = $this->manifest([
            'name' => 'acme/project',
            'minimum-stability' => 'dev',
            'require' => ['acme/broken' => 5, 'php' => '^8.5'],
            'require-dev' => ['acme/broken' => ['^1.0'], 'acme/tool' => '^1.0'],
            'scripts' => ['test' => 'phpunit', 'all' => ['@test']],
            'extra' => [
                'captainhook' => ['config' => 'captainhook.json'],
                'bluenostrum' => ['phpstan' => ['level' => 9], 'phpcs' => null],
            ],
        ]);

        Assert::assertSame($this->directory->root(), $project->root);

        Assert::assertSame($this->directory->path('composer.json'), $project->file());

        Assert::assertSame('acme/project', $project->name());

        Assert::assertSame('dev', $project->minimumStability());

        Assert::assertSame(['php' => '^8.5'], $project->require());

        Assert::assertSame(['acme/tool' => '^1.0'], $project->requireDev());

        Assert::assertSame(['test' => 'phpunit', 'all' => ['@test']], $project->scripts());

        Assert::assertSame(['phpstan' => ['level' => 9], 'phpcs' => null], $project->bluenostrum());

        Assert::assertSame(['level' => 9], $project->settings('phpstan'));

        Assert::assertNull($project->settings('phpcs'));

        Assert::assertNull($project->settings('rector'));

        Assert::assertSame(['config' => 'captainhook.json'], $project->extra()['captainhook'] ?? null);
    }

    #[TestDox('A composer.json without the sections, or with them of another shape, reads as holding none')]
    public function testSectionsOfAnotherShape(): void
    {
        $project = $this->manifest([
            'name' => 5,
            'minimum-stability' => ['dev'],
            'require' => 'php',
            'scripts' => 'test',
            'extra' => ['bluenostrum' => 'phpstan'],
        ]);

        Assert::assertNull($project->name());

        Assert::assertNull($project->minimumStability());

        Assert::assertSame([], $project->require());

        Assert::assertSame([], $project->requireDev());

        Assert::assertSame([], $project->scripts());

        Assert::assertSame([], $project->bluenostrum());

        Assert::assertSame([], $this->manifest([])->extra());
    }
}
