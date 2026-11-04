<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;
use DOMDocument;

use function file_exists;
use function file_get_contents;
use function is_file;
use function is_string;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function sprintf;

use const LIBXML_NONET;

/**
 * The files at the root: no tool configuration a plugin owns sits there once that plugin is
 * installed, since the plugins write theirs under var/; and with PHP code, phpunit.xml.dist holds
 * the shared settings.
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

    private const string INFECTION = "Infection runs bluenostrum/plugin-infection's configuration";

    /**
     * The root files a plugin owns: each with why it must not be there and the plugin that owns
     * it, which may hold it as its own and whose installation brings the rule; null for a file
     * doctor itself reads.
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
        'phpunit.xml' => ['PHPUnit reads it before phpunit.xml.dist, which doctor checks', null],
    ];

    /** The <phpunit> attributes phpunit.xml.dist must set, in the order reported. */
    private const array PHPUNIT_ATTRIBUTES = [
        'requireCoverageMetadata' => 'true',
        'beStrictAboutChangesToGlobalState' => 'true',
        'beStrictAboutOutputDuringTests' => 'true',
        'failOnDeprecation' => 'true',
        'failOnNotice' => 'true',
        'failOnPhpunitDeprecation' => 'true',
        'failOnPhpunitNotice' => 'true',
        'failOnPhpunitWarning' => 'true',
        'failOnRisky' => 'true',
        'failOnWarning' => 'true',
        'executionOrder' => 'random',
    ];

    /** @return list<string> */
    private static function ownedProblems(Project $project, Plugins $plugins): array
    {
        $problems = [];

        foreach (self::OWNED as $file => [$why, $owner]) {
            $applies = $owner === null || ($owner !== $project->name() && $plugins->declares($owner));

            if (! $applies || ! file_exists($project->root . '/' . $file)) {
                continue;
            }

            $problems[] = sprintf('%s must not exist: %s; delete it.', $file, $why);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function phpunitProblems(Project $project): array
    {
        $document = self::xml($project, 'phpunit.xml.dist');

        if (is_string($document)) {
            return [$document];
        }

        $phpunit = $document->documentElement;

        $problems = [];

        foreach (self::PHPUNIT_ATTRIBUTES as $attribute => $value) {
            if ($phpunit?->getAttribute($attribute) === $value) {
                continue;
            }

            $problems[] = sprintf('phpunit.xml.dist must set %s="%s".', $attribute, $value);
        }

        return $problems;
    }

    /** @return list<string> */
    public static function problems(Project $project, Plugins $plugins): array
    {
        $problems = self::ownedProblems($project, $plugins);

        if (! $project->hasPhpCode()) {
            return $problems;
        }

        return [...$problems, ...self::phpunitProblems($project)];
    }

    /** The file parsed as XML, or a problem naming why it cannot be. */
    private static function xml(Project $project, string $file): DOMDocument|string
    {
        if (! is_file($project->root . '/' . $file)) {
            return sprintf('%s must exist: the project has PHP code to check.', $file);
        }

        $document = new DOMDocument();

        $previous = libxml_use_internal_errors(true);

        $loaded = $document->loadXML((string) file_get_contents($project->root . '/' . $file), LIBXML_NONET);

        libxml_clear_errors();

        libxml_use_internal_errors($previous);

        return $loaded ? $document : sprintf('%s is not valid XML.', $file);
    }
}
