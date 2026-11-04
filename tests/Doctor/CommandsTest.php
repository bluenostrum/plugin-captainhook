<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests\Doctor;

use Bluenostrum\CaptainHook\Doctor\Commands;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project as Manifest;
use Bluenostrum\CaptainHook\Settings;
use Bluenostrum\CaptainHook\Tests\Project;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(Commands::class)]
final class CommandsTest extends TestCase
{
    /**
     * Doctor runs only on settings Settings accepted; checked on its own, an addition of another
     * shape is no command and repeats nothing.
     */
    #[TestDox('An addition that is no string repeats nothing, and the strings after it are still checked')]
    public function testAnAdditionOfAnotherShapeRepeatsNothing(): void
    {
        $directory = new Project([
            'extra' => ['bluenostrum' => ['captainhook' => ['verify' => [5, ['composer lint'], 'composer audit']]]],
        ]);

        $project = Manifest::at($directory->root());

        $plugins = Plugins::none();

        $pipelines = new Pipelines($project, $plugins, new Settings([], [], null, []), 'composer');

        Assert::assertSame(
            ['extra.bluenostrum.captainhook.verify holds "composer audit", which verify runs already: remove it.'],
            Commands::problems($project, $plugins, $pipelines),
        );
    }
}
