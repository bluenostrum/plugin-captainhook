<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Project;

use function array_key_exists;
use function preg_match;
use function sprintf;

/**
 * Every repository requires the hooks package and the dependency analyser, and with PHP code the
 * four tool plugins and the tools the package's own commands run, each in require-dev on a
 * released version; a plugin does not require itself. bluenostrum/plugin-psalm is optional: it
 * targets Psalm 7, and a repository still on Psalm 6 runs Psalm through a script of its own.
 * Only stable releases are installed.
 *
 * @internal
 */
final readonly class Requirements
{
    /** The packages every repository requires for development, whatever it holds. */
    public const array BASE_PLUGINS = [Doctor::PACKAGE, 'bluenostrum/plugin-dependency-analyser'];

    /** ... and with PHP code, the four tool plugins too. */
    public const array PLUGINS = [
        ...self::BASE_PLUGINS,
        'bluenostrum/plugin-infection',
        'bluenostrum/plugin-phpcs',
        'bluenostrum/plugin-phpstan',
        'bluenostrum/plugin-rector',
    ];

    /** The tools the package's own commands run: parallel-lint always, PHPUnit with PHP code. */
    private const array TOOLS = ['php-parallel-lint/php-parallel-lint'];

    private const array PHP_TOOLS = [...self::TOOLS, 'phpunit/phpunit'];

    /**
     * Why the package is not required for development as it should be, or null.
     */
    private static function packageProblem(Project $project, string $package, bool $released): string|null
    {
        if (array_key_exists($package, $project->require())) {
            return sprintf('%s must be in require-dev, not require: it is a development tool.', $package);
        }

        $constraint = $project->requireDev()[$package] ?? null;

        if ($constraint === null) {
            return sprintf('require-dev must hold %1$s: composer require --dev %1$s.', $package);
        }

        if ($released && ($constraint === '*' || preg_match('/(^|[\s|,@-])dev\b/', $constraint) === 1)) {
            return sprintf('require-dev must hold a released version of %s, not "%s".', $package, $constraint);
        }

        return null;
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string>
     */
    private static function packageProblems(Project $project, array $packages, bool $released): array
    {
        $problems = [];

        foreach ($packages as $package) {
            if ($package === $project->name()) {
                continue;
            }

            $problem = self::packageProblem($project, $package, $released);

            if ($problem === null) {
                continue;
            }

            $problems[] = $problem;
        }

        return $problems;
    }

    /** @return list<string> */
    public static function problems(Project $project): array
    {
        $php = $project->hasPhpCode();

        return [
            ...self::packageProblems($project, $php ? self::PLUGINS : self::BASE_PLUGINS, true),
            ...self::packageProblems($project, $php ? self::PHP_TOOLS : self::TOOLS, false),
            ...self::stabilityProblems($project),
        ];
    }

    /** @return list<string> */
    private static function stabilityProblems(Project $project): array
    {
        $stability = $project->minimumStability() ?? 'stable';

        if ($stability === 'stable') {
            return [];
        }

        return [
            sprintf(
                'minimum-stability is "%s": remove it, or set it to "stable", so only stable releases are installed.',
                $stability,
            ),
        ];
    }
}
