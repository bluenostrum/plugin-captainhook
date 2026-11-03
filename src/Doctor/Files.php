<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project;
use DOMDocument;
use DOMElement;
use DOMNode;

use function array_map;
use function explode;
use function file_exists;
use function file_get_contents;
use function in_array;
use function is_file;
use function is_string;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_replace;
use function sprintf;
use function strtolower;
use function trim;

use const LIBXML_NONET;

/**
 * The files at the root: each file a plugin generates is ignored by git and never tracked; no tool
 * configuration a plugin owns, or one a tool would read before a generated one, sits there once
 * that plugin is installed; and with PHP code, psalm.xml and phpunit.xml.dist hold the shared
 * settings.
 *
 * @internal
 */
final readonly class Files
{
    private const string PHPCS = 'PHP_CodeSniffer reads it before the phpcs.xml.dist bluenostrum/plugin-phpcs'
        . ' generates';

    private const string PHPSTAN = 'PHPStan would read it where the phpstan.neon bluenostrum/plugin-phpstan'
        . ' generates is missing';

    private const string INFECTION = "Infection runs bluenostrum/plugin-infection's configuration";

    /**
     * The root files a plugin owns, or that a tool would read before a generated one: each with why
     * it must not be there and the plugin that owns it, which may hold it as its own and whose
     * installation brings the rule; null for a file doctor itself reads.
     */
    private const array OWNED = [
        '.phpcs.xml' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        'phpcs.xml' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        '.phpcs.xml.dist' => [self::PHPCS, 'bluenostrum/plugin-phpcs'],
        'phpstan.neon.dist' => [self::PHPSTAN, 'bluenostrum/plugin-phpstan'],
        'phpstan.dist.neon' => [self::PHPSTAN, 'bluenostrum/plugin-phpstan'],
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

    /** @return list<DOMElement> */
    private static function childElements(DOMNode $node, string|null $name = null): array
    {
        $children = [];

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement || ($name !== null && $child->localName !== $name)) {
                continue;
            }

            $children[] = $child;
        }

        return $children;
    }

    /**
     * The root a path or pattern covers whole: "" for every file, or one of $roots; null when it
     * covers less.
     *
     * @param list<string> $roots
     */
    private static function coveredRoot(string $pattern, array $roots): string|null
    {
        $path = trim($pattern, " \t\"'");

        do {
            $before = $path;

            $path = (string) preg_replace('#^(\./|/|\*\*?/)#', '', $path);

            $path = (string) preg_replace('#(/\*\*?|/\*\.php|/)$#', '', $path);
        } while ($path !== $before);

        if (in_array($path, ['', '.', '*', '**', '*.php'], true)) {
            return '';
        }

        return in_array($path, $roots, true) ? $path : null;
    }

    /**
     * @param list<string> $tracked the files git tracks or would add
     *
     * @return list<string>
     */
    private static function generatedProblems(Project $project, Plugins $plugins, array $tracked): array
    {
        $problems = [];

        $ignored = is_file($project->root . '/.gitignore')
            ? array_map(trim(...), explode("\n", (string) file_get_contents($project->root . '/.gitignore')))
            : [];

        foreach ($plugins->generated() as $file => $plugin) {
            if (! in_array($file, $ignored, true) && ! in_array('/' . $file, $ignored, true)) {
                $problems[] = sprintf(
                    '.gitignore must ignore %s, which %s generates: add the line "/%s".',
                    $file,
                    $plugin,
                    $file,
                );
            }

            if (! in_array($file, $tracked, true)) {
                continue;
            }

            $problems[] = sprintf(
                '%s is tracked, but %s generates it: git rm --cached %s, and ignore it.',
                $file,
                $plugin,
                $file,
            );
        }

        return $problems;
    }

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

    /**
     * @param list<string> $tracked
     *
     * @return list<string>
     */
    public static function problems(Project $project, Plugins $plugins, array $tracked): array
    {
        $problems = [
            ...self::generatedProblems($project, $plugins, $tracked),
            ...self::ownedProblems($project, $plugins),
        ];

        if (! $project->hasPhpCode()) {
            return $problems;
        }

        return [...$problems, ...self::psalmProblems($project), ...self::phpunitProblems($project)];
    }

    /** @return list<string> */
    private static function psalmFileProblems(DOMElement $psalm): array
    {
        $problems = [];

        $directories = [];

        foreach (self::childElements($psalm, 'projectFiles') as $projectFiles) {
            foreach (self::childElements($projectFiles, 'directory') as $directory) {
                $directories[] = trim((string) preg_replace('#^\./#', '', $directory->getAttribute('name')), '/');
            }

            foreach (self::childElements($projectFiles, 'ignoreFiles') as $ignoreFiles) {
                $problems = [...$problems, ...self::psalmIgnoreProblems($ignoreFiles)];
            }
        }

        foreach (['src', 'tests'] as $directory) {
            if (in_array($directory, $directories, true)) {
                continue;
            }

            $problems[] = sprintf('psalm.xml must list <directory name="%s"/> under <projectFiles>.', $directory);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function psalmHandlerProblems(DOMElement $handler): array
    {
        $issue = $handler->nodeName;

        $everywhere = sprintf(
            'psalm.xml must not suppress %s everywhere: scope an <errorLevel type="suppress"> to the files or'
            . ' directories that need it.',
            $issue,
        );

        if (self::silent($handler->getAttribute('errorLevel'))) {
            return [$everywhere];
        }

        $problems = [];

        foreach (self::childElements($handler, 'errorLevel') as $level) {
            if (! self::silent($level->getAttribute('type'))) {
                continue;
            }

            $scopes = self::childElements($level);

            if ($scopes === []) {
                $problems[] = $everywhere;
            }

            $problems = [...$problems, ...self::psalmScopeProblems($issue, $scopes)];
        }

        return $problems;
    }

    /** @return list<string> */
    private static function psalmIgnoreProblems(DOMElement $ignoreFiles): array
    {
        $problems = [];

        foreach (self::childElements($ignoreFiles) as $ignored) {
            $root = self::coveredRoot($ignored->getAttribute('name'), ['src', 'tests']);

            if ($root === null) {
                continue;
            }

            $problems[] = sprintf(
                'psalm.xml must not ignore %s under <ignoreFiles>: ignore only the files that need it.',
                self::scope($root),
            );
        }

        return $problems;
    }

    /** @return list<string> */
    private static function psalmProblems(Project $project): array
    {
        $document = self::xml($project, 'psalm.xml');

        if (is_string($document) || ! $document->documentElement instanceof DOMElement) {
            return [is_string($document) ? $document : 'psalm.xml is not valid XML.'];
        }

        $psalm = $document->documentElement;

        $problems = [];

        if ($psalm->getAttribute('errorLevel') !== '1') {
            $problems[] = 'psalm.xml must set errorLevel="1".';
        }

        if ($psalm->hasAttribute('errorBaseline')) {
            $problems[] = 'psalm.xml must not set errorBaseline: fix the baselined issues, or suppress each one'
                . ' where it occurs.';
        }

        $problems = [...$problems, ...self::psalmFileProblems($psalm)];

        foreach (self::childElements($psalm, 'issueHandlers') as $issueHandlers) {
            foreach (self::childElements($issueHandlers) as $handler) {
                $problems = [...$problems, ...self::psalmHandlerProblems($handler)];
            }
        }

        return $problems;
    }

    /**
     * @param list<DOMElement> $scopes
     *
     * @return list<string>
     */
    private static function psalmScopeProblems(string $issue, array $scopes): array
    {
        $problems = [];

        foreach ($scopes as $scope) {
            $root = in_array($scope->localName, ['directory', 'file'], true)
                ? self::coveredRoot($scope->getAttribute('name'), ['src'])
                : null;

            if ($root === null) {
                continue;
            }

            $problems[] = sprintf(
                'psalm.xml must not suppress %s for %s: scope it to the files that need it.',
                $issue,
                self::scope($root),
            );
        }

        return $problems;
    }

    private static function scope(string $root): string
    {
        return $root === '' ? 'every file' : sprintf('all of %s/', $root);
    }

    /** Whether a Psalm error level keeps an issue from failing the run. */
    private static function silent(string $level): bool
    {
        return in_array(strtolower($level), ['suppress', 'info'], true);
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
