<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;

use function file_exists;
use function sprintf;

/**
 * The files at the root: no tool configuration a plugin owns sits there once that plugin is
 * installed, since each plugin runs the file it ships or writes its own under var/. Nothing at
 * the root holds shared settings any more.
 *
 * @internal
 */
final readonly class Files
{
    private const string PHPCS = 'PHP_CodeSniffer runs the file bluenostrum/plugin-phpcs writes under var/;'
        . ' the exclusions go in composer.json';

    private const string PHPSTAN = 'PHPStan runs the file bluenostrum/plugin-phpstan writes under var/;'
        . ' the settings go in composer.json';

    private const string PSALM = 'Psalm runs the file bluenostrum/plugin-psalm writes under var/;'
        . ' the settings go in composer.json';

    private const string PHPUNIT = 'PHPUnit runs the file bluenostrum/plugin-phpunit writes under var/;'
        . ' the settings go in composer.json';

    private const string INFECTION = "Infection runs bluenostrum/plugin-infection's configuration";

    /**
     * The root files a plugin owns: each with why it must not be there and the plugin that owns
     * it, which may hold it as its own and whose installation brings the rule.
     */
    private const array OWNED = [
        '.phpcs.xml' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        'phpcs.xml' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        '.phpcs.xml.dist' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        'phpcs.xml.dist' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        'phpstan.neon' => [self::PHPSTAN, 'bluenostrum/plugin-phpstan'],
        'phpstan.neon.dist' => [self::PHPSTAN, 'bluenostrum/plugin-phpstan'],
        'phpstan.dist.neon' => [self::PHPSTAN, 'bluenostrum/plugin-phpstan'],
        'psalm.xml' => [self::PSALM, 'bluenostrum/plugin-psalm'],
        'psalm.xml.dist' => [self::PSALM, 'bluenostrum/plugin-psalm'],
        'phpunit.xml' => [self::PHPUNIT, 'bluenostrum/plugin-phpunit'],
        'phpunit.xml.dist' => [self::PHPUNIT, 'bluenostrum/plugin-phpunit'],
        'phpunit.dist.xml' => [self::PHPUNIT, 'bluenostrum/plugin-phpunit'],
        'rector.php' => [
            "Rector runs bluenostrum/plugin-rector's configuration; the skips go in composer.json",
            'bluenostrum/plugin-rector',
        ],
        'infection.json' => [self::INFECTION, 'bluenostrum/plugin-infection'],
        'infection.json.dist' => [self::INFECTION, 'bluenostrum/plugin-infection'],
        'composer-dependency-analyser.php' => [
            "the analyser runs bluenostrum/plugin-dependency-analyser's configuration; the ignores go in composer.json",
            'bluenostrum/plugin-dependency-analyser',
        ],
    ];

    /** @return list<string> */
    public static function problems(Project $project, Plugins $plugins): array
    {
        $problems = [];

        foreach (self::OWNED as $file => [$why, $owner]) {
            if ($owner === $project->name() || ! $plugins->declares($owner)) {
                continue;
            }

            if (! file_exists($project->root . '/' . $file)) {
                continue;
            }

            $problems[] = sprintf('%s must not exist: %s; delete it.', $file, $why);
        }

        return $problems;
    }
}
