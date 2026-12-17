<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Plugin;
use Bluenostrum\CaptainHook\Project;

use function array_key_exists;
use function preg_match;
use function sprintf;
use function str_starts_with;

/**
 * Every repository requires the hooks package and the dependency analyser, and with PHP code the
 * six tool plugins, each in require-dev on a released version; a plugin does not require itself,
 * and may require a sibling in require instead, which it runs: what a plugin requires is a
 * development tool of the projects installing it.
 * The tool the package's own lint runs, parallel-lint, is required for development too. Only
 * stable releases are installed, into the vendor directory every tool reads.
 *
 * @internal
 */
final readonly class Requirements
{
    /** The packages every repository requires for development, whatever it holds. */
    public const array BASE_PLUGINS = [Doctor::PACKAGE, 'bluenostrum/plugin-dependency-analyser'];

    /** ... and with PHP code, the six tool plugins too. */
    public const array PLUGINS = [
        ...self::BASE_PLUGINS,
        'bluenostrum/plugin-infection',
        'bluenostrum/plugin-phpcs',
        'bluenostrum/plugin-phpstan',
        'bluenostrum/plugin-phpunit',
        'bluenostrum/plugin-psalm',
        'bluenostrum/plugin-rector',
    ];

    /** The tool the package's own lint runs. */
    private const array TOOLS = ['php-parallel-lint/php-parallel-lint'];

    /**
     * Why the package is not required for development as it should be, or null.
     */
    private static function packageProblem(Project $project, string $package, bool $released): string|null
    {
        $runtime = array_key_exists($package, $project->require());

        if ($runtime && ! str_starts_with($project->name() ?? '', Plugin::PREFIX)) {
            return sprintf('%s must be in require-dev, not require: it is a development tool.', $package);
        }

        $section = $runtime ? 'require' : 'require-dev';

        $constraint = $runtime ? $project->require()[$package] : $project->requireDev()[$package] ?? null;

        if ($constraint === null) {
            return sprintf('require-dev must hold %1$s: composer require --dev %1$s.', $package);
        }

        if ($released && ($constraint === '*' || preg_match('/(^|[\s|,@-])dev\b/', $constraint) === 1)) {
            return sprintf('%s must hold a released version of %s, not "%s".', $section, $package, $constraint);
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
            ...self::packageProblems($project, self::TOOLS, false),
            ...self::stabilityProblems($project),
            ...self::vendorProblems($project),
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

    /** @return list<string> */
    private static function vendorProblems(Project $project): array
    {
        $directory = $project->vendorDirectory();

        if ($directory === null || $directory === 'vendor') {
            return [];
        }

        return [
            sprintf(
                'config.vendor-dir is "%s": remove it, or set it to "vendor", so every tool finds the'
                . ' dependencies in vendor/.',
                $directory,
            ),
        ];
    }
}
