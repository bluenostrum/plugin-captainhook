<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests\Composer;

use Bluenostrum\CaptainHook\Composer\Commands;
use Bluenostrum\CaptainHook\Composer\Context;
use Bluenostrum\CaptainHook\Composer\Plugin;
use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project as Manifest;
use Bluenostrum\CaptainHook\Settings;
use Bluenostrum\CaptainHook\Tests\Project;
use Composer\Command\BaseCommand;
use Composer\Plugin\Capability\CommandProvider;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_map;

#[CoversClass(Plugin::class)]
#[CoversClass(Commands::class)]
#[CoversClass(Context::class)]
final class PluginTest extends TestCase
{
    #[TestDox('The commands are verify, ci, pre-commit, pre-push, doctor, lint and fix')]
    public function testTheCommands(): void
    {
        Assert::assertSame(
            ['verify', 'ci', 'pre-commit', 'pre-push', 'doctor', 'lint', 'fix'],
            array_map(
                static fn (BaseCommand $command): string|null => $command->getName(),
                new Commands()->getCommands(),
            ),
        );
    }

    #[TestDox('The context runs the tools from the bin directory and checks the project with its doctor')]
    public function testTheContext(): void
    {
        $directory = new Project();

        $project = Manifest::at($directory->root());

        $plugins = Plugins::none();

        $settings = new Settings([], [], null, []);

        $pipelines = new Pipelines($project, $plugins, $settings, '/opt/composer');

        $context = new Context($project, $plugins, $settings, $pipelines, '/opt/project/tools', '/opt/composer');

        Assert::assertSame('/opt/project/tools/parallel-lint', $context->tool('parallel-lint'));

        Assert::assertEquals(new Doctor($project, $plugins, $pipelines), $context->doctor());

        Assert::assertSame('/opt/composer', $context->composer);
    }

    #[TestDox('The plugin provides the commands')]
    public function testThePluginProvidesTheCommands(): void
    {
        Assert::assertSame([CommandProvider::class => Commands::class], new Plugin()->getCapabilities());
    }
}
