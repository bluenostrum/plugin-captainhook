<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Plugin;
use Bluenostrum\CaptainHook\Plugins;
use Composer\Package\Package;
use Composer\Repository\ArrayRepository;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(Plugin::class)]
#[CoversClass(Plugins::class)]
final class PluginsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, list<string>, list<string>, bool}> */
    public static function declarations(): iterable
    {
        yield 'nothing' => [[], [], [], false];

        yield 'verify commands' => [['verify' => ['phpcs']], ['phpcs'], [], true];

        yield 'ci commands' => [['ci' => ['infection']], [], ['infection'], true];

        yield 'commands for both' => [['verify' => ['a', 'b'], 'ci' => ['c', 'd']], ['a', 'b'], ['c', 'd'], true];

        yield 'lists holding empty and non-string entries' => [
            ['verify' => ['', 'a', 5, ['b'], 'c'], 'ci' => [null, 'd']],
            ['a', 'c'],
            ['d'],
            true,
        ];

        yield 'commands that are no list' => [['verify' => 'phpcs', 'ci' => 5], [], [], false];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedExtras(): iterable
    {
        yield 'no extra.bluenostrum object' => [['bluenostrum' => 'plugin']];

        yield 'no extra.bluenostrum.plugin object' => [['bluenostrum' => ['plugin' => 'phpcs']]];
    }

    /** @param array<string, mixed> $extra */
    private function package(string $name, string $type = 'library', array $extra = []): Package
    {
        $package = new Package($name, '2.1.0.0', 'v2.1.0');

        $package->setType($type);

        $package->setExtra($extra);

        return $package;
    }

    /** @param array<string, mixed> $declaration */
    private function plugin(string $name, array $declaration = [], string $type = 'library'): Package
    {
        return $this->package($name, $type, ['bluenostrum' => ['plugin' => $declaration]]);
    }

    private function plugins(): Plugins
    {
        return Plugins::installed(new ArrayRepository([
            $this->package('acme/library', extra: ['bluenostrum' => ['plugin' => ['verify' => ['acme']]]]),
            $this->plugin(
                'bluenostrum/plugin-phpcs',
                ['settings' => 'sniffs', 'verify' => ['phpcs'], 'ci' => ['diff']],
            ),
            $this->plugin('bluenostrum/plugin-quiet', type: 'composer-plugin'),
            $this->plugin('bluenostrum/plugin-infection', ['ci' => ['infection']], 'composer-plugin'),
            $this->package('acme/other'),
            $this->plugin('bluenostrum/plugin-phpstan', ['verify' => ['phpstan', 'phpstan-strict']], 'composer-plugin'),
        ]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function settingsKeysFallingBack(): iterable
    {
        yield 'empty' => [''];

        yield 'a number' => [5];

        yield 'a list' => [['own']];
    }

    #[TestDox('A package outside bluenostrum/plugin-* is no plugin, whatever it declares')]
    public function testAPackageOutsideThePrefixIsNoPlugin(): void
    {
        Assert::assertNull(Plugin::of($this->plugin('bluenostrum/captainhook', ['verify' => ['phpcs']])));

        Assert::assertNull(Plugin::of($this->plugin('acme/plugin-phpcs', ['verify' => ['phpcs']])));
    }

    #[TestDox('A plugin declaring nothing reads the key its name ends in, as a library')]
    public function testAPluginDeclaringNothing(): void
    {
        $plugin = Plugin::of($this->package('bluenostrum/plugin-dependency-analyser'));

        Assert::assertEquals(
            new Plugin('bluenostrum/plugin-dependency-analyser', 'v2.1.0', false, 'dependency-analyser', [], []),
            $plugin,
        );
    }

    #[DataProvider('settingsKeysFallingBack')]
    #[TestDox('A plugin declaring a settings key that is $_dataName reads the key its name ends in')]
    public function testAPluginFallsBackToItsNameForSettings(mixed $settings): void
    {
        $plugin = Plugin::of($this->plugin('bluenostrum/plugin-phpcs', ['settings' => $settings]));

        Assert::assertSame('phpcs', $plugin?->settings);
    }

    /**
     * @param array<string, mixed> $declaration
     * @param list<string>         $verify
     * @param list<string>         $ci
     */
    #[DataProvider('declarations')]
    #[TestDox('A plugin reads what it declares from $_dataName')]
    public function testAPluginReadsItsDeclaration(array $declaration, array $verify, array $ci, bool $declares): void
    {
        $plugin = Plugin::of($this->plugin('bluenostrum/plugin-phpcs', $declaration));

        Assert::assertInstanceOf(Plugin::class, $plugin);

        Assert::assertSame($verify, $plugin->verify);

        Assert::assertSame($ci, $plugin->ci);

        Assert::assertSame($declares, $plugin->declares());
    }

    #[TestDox('A plugin reads the settings key it declares, and whether Composer loads it')]
    public function testAPluginReadsItsSettingsKeyAndType(): void
    {
        $plugin = Plugin::of($this->plugin('bluenostrum/plugin-phpcs', ['settings' => 'sniffs'], 'composer-plugin'));

        Assert::assertEquals(
            new Plugin('bluenostrum/plugin-phpcs', 'v2.1.0', true, 'sniffs', [], []),
            $plugin,
        );
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('malformedExtras')]
    #[TestDox('A plugin with $_dataName declares nothing')]
    public function testAPluginWithMalformedExtraDeclaresNothing(array $extra): void
    {
        Assert::assertEquals(
            new Plugin('bluenostrum/plugin-phpcs', 'v2.1.0', false, 'phpcs', [], []),
            Plugin::of($this->package('bluenostrum/plugin-phpcs', extra: $extra)),
        );
    }

    #[TestDox('A plugin is declared when it is installed and declares a command')]
    public function testDeclares(): void
    {
        $plugins = $this->plugins();

        Assert::assertTrue($plugins->declares('bluenostrum/plugin-phpcs'));

        Assert::assertTrue($plugins->declares('bluenostrum/plugin-infection'));

        Assert::assertFalse($plugins->declares('bluenostrum/plugin-quiet'));

        Assert::assertFalse($plugins->declares('bluenostrum/plugin-rector'));
    }

    #[TestDox('The installed plugins are the bluenostrum plugins of the repository, in its order')]
    public function testInstalledPluginsAreTheBluenostrumOnes(): void
    {
        $plugins = $this->plugins();

        $names = [
            'bluenostrum/plugin-phpcs',
            'bluenostrum/plugin-quiet',
            'bluenostrum/plugin-infection',
            'bluenostrum/plugin-phpstan',
        ];

        Assert::assertSame($names, $plugins->names());

        Assert::assertSame($names, array_map(static fn (Plugin $plugin): string => $plugin->name, $plugins->all()));
    }

    #[TestDox('The installed plugins name their commands, the plugins Composer loads and the keys they read')]
    public function testInstalledPluginsNameWhatTheyDeclare(): void
    {
        $plugins = $this->plugins();

        Assert::assertSame(
            [
                'phpcs' => 'bluenostrum/plugin-phpcs',
                'phpstan' => 'bluenostrum/plugin-phpstan',
                'phpstan-strict' => 'bluenostrum/plugin-phpstan',
            ],
            $plugins->verifyCommands(),
        );

        Assert::assertSame(
            ['diff' => 'bluenostrum/plugin-phpcs', 'infection' => 'bluenostrum/plugin-infection'],
            $plugins->ciCommands(),
        );

        Assert::assertSame(
            ['bluenostrum/plugin-quiet', 'bluenostrum/plugin-infection', 'bluenostrum/plugin-phpstan'],
            $plugins->composerPlugins(),
        );

        Assert::assertSame(['sniffs', 'quiet', 'infection', 'phpstan'], $plugins->settingsKeys());
    }

    #[TestDox('No plugin installed declares nothing')]
    public function testNone(): void
    {
        $plugins = Plugins::none();

        Assert::assertSame([], $plugins->all());

        Assert::assertSame([], $plugins->names());

        Assert::assertSame([], $plugins->verifyCommands());

        Assert::assertSame([], $plugins->ciCommands());

        Assert::assertSame([], $plugins->composerPlugins());

        Assert::assertSame([], $plugins->settingsKeys());

        Assert::assertFalse($plugins->declares('bluenostrum/plugin-phpcs'));
    }
}
