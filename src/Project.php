<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use JsonException;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_values;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_dir;
use function is_file;
use function is_readable;
use function is_string;
use function json_decode;
use function preg_match;
use function preg_quote;
use function rtrim;
use function scandir;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * The project the pipelines run on: its composer.json, read as the tools read it, and its layout.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Project
{
    /** Checked whenever they exist, besides the autoload entries: entry points and configuration. */
    public const array CONVENTIONAL_DIRECTORIES = ['bin', 'config', 'public'];

    /**
     * @param array<mixed> $composer the decoded object, keyed as PHP keys it: a numeric key becomes an
     *                             integer, which no section of composer.json uses
     */
    private function __construct(
        public string $root,
        private array $composer,
    ) {
    }

    /**
     * Whether config.allow-plugins allows the plugin, as Composer reads it: true allows every
     * plugin and false none; a map is read in order, each key a package-name pattern where "*"
     * matches any characters, case-insensitively, and the first key matching the plugin decides.
     */
    public function allowsPlugin(string $name): bool
    {
        if (($this->config()['allow-plugins'] ?? null) === true) {
            return true;
        }

        $allowed = $this->map($this->config()['allow-plugins'] ?? null);

        foreach (array_keys($allowed) as $pattern) {
            $regexp = '{^' . str_replace('\\*', '.*', preg_quote((string) $pattern)) . '$}i';

            if (preg_match($regexp, $name) === 1) {
                return $allowed[$pattern] === true;
            }
        }

        return false;
    }

    public static function at(string $root): self
    {
        $file = $root . '/composer.json';

        $json = is_readable($file) ? file_get_contents($file) : false;

        if ($json === false) {
            throw new RuntimeException(
                sprintf('No readable composer.json in %s; run it from the project root.', $root),
            );
        }

        try {
            $composer = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException(
                sprintf('%s is not valid JSON.', $file),
                $jsonException->getCode(),
                previous: $jsonException,
            );
        }

        if (! is_array($composer)) {
            throw new RuntimeException(sprintf('%s is not a JSON object.', $file));
        }

        return new self($root, $composer);
    }

    /**
     * The directories and files of every PSR-4, PSR-0 and classmap entry of one autoload section,
     * as declared.
     *
     * @return list<string>
     */
    public function autoloadPaths(string $section): array
    {
        $autoload = $this->map($this->composer[$section] ?? null);

        $paths = [];

        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach (array_map($this->strings(...), $this->map($autoload[$standard] ?? null)) as $directories) {
                foreach ($directories as $directory) {
                    $paths[] = $directory;
                }
            }
        }

        return [...$paths, ...$this->strings($autoload['classmap'] ?? null)];
    }

    /** @return array<mixed> what extra.bluenostrum holds */
    public function bluenostrum(): array
    {
        return $this->map($this->extra()['bluenostrum'] ?? null);
    }

    /** @return array<mixed> */
    private function config(): array
    {
        return $this->map($this->composer['config'] ?? null);
    }

    /** @return array<string> */
    private function constraints(mixed $section): array
    {
        $constraints = [];

        foreach ($this->map($section) as $package => $constraint) {
            if (! is_string($constraint)) {
                continue;
            }

            $constraints[$package] = $constraint;
        }

        return $constraints;
    }

    /** @return array<mixed> */
    public function extra(): array
    {
        return $this->map($this->composer['extra'] ?? null);
    }

    public function file(): string
    {
        return $this->root . '/composer.json';
    }

    /**
     * Whether a *.php file sits under src/ or an autoload (not autoload-dev) path: the tool
     * plugins, configurations and mutation testing apply only then. src/ counts on its own, so
     * dropping the autoload entry does not switch the checks off.
     */
    public function hasPhpCode(): bool
    {
        foreach (['src', ...$this->autoloadPaths('autoload')] as $path) {
            $path = $this->root . '/' . $this->relative($path);

            if (is_file($path) && str_ends_with($path, '.php')) {
                return true;
            }

            if (is_dir($path) && self::holdsPhp($path)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a *.php file sits anywhere below the directory. */
    private static function holdsPhp(string $directory): bool
    {
        $entries = scandir($directory);

        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_dir($path) ? self::holdsPhp($path) : str_ends_with($entry, '.php')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The paths parallel-lint checks: every autoload and autoload-dev entry and conventional
     * directory that exists, relative to the root, each once.
     *
     * @return list<string>
     */
    public function lintPaths(): array
    {
        $paths = [];

        $declared = [
            ...$this->autoloadPaths('autoload'),
            ...$this->autoloadPaths('autoload-dev'),
            ...self::CONVENTIONAL_DIRECTORIES,
        ];

        foreach ($declared as $path) {
            $relative = $this->relative($path);

            if ($relative === '' || str_starts_with($relative, '/') || ! file_exists($this->root . '/' . $relative)) {
                continue;
            }

            $paths[$relative] = $relative;
        }

        return array_values($paths);
    }

    /** @return array<mixed> the value when it is an array, else none */
    private function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    public function minimumStability(): string|null
    {
        return $this->string($this->composer['minimum-stability'] ?? null);
    }

    public function name(): string|null
    {
        return $this->string($this->composer['name'] ?? null);
    }

    /** A path as composer.json spells it, without "./" and a trailing slash: "./src/" is "src". */
    private function relative(string $path): string
    {
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return rtrim($path, '/');
    }

    /** @return array<string> the require section, each package's constraint */
    public function require(): array
    {
        return $this->constraints($this->composer['require'] ?? null);
    }

    /** @return array<string> the require-dev section, each package's constraint */
    public function requireDev(): array
    {
        return $this->constraints($this->composer['require-dev'] ?? null);
    }

    /** @return array<mixed> */
    public function scripts(): array
    {
        return $this->map($this->composer['scripts'] ?? null);
    }

    /** What extra.bluenostrum.<key> holds, or null when composer.json sets nothing there. */
    public function settings(string $key): mixed
    {
        return $this->bluenostrum()[$key] ?? null;
    }

    /** The value when it is a string, else null. */
    private function string(mixed $value): string|null
    {
        return is_string($value) ? $value : null;
    }

    /**
     * The value when it is a string, its string items when it is an array, else none, so an
     * entry of an unexpected shape is ignored rather than fatal.
     *
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        $strings = [];

        foreach ($this->map($value) as $item) {
            if (! is_string($item)) {
                continue;
            }

            $strings[] = $item;
        }

        return $strings;
    }

    /** What config.vendor-dir holds, in the form it is written in; null when it is not set to a string. */
    public function vendorDirectory(): string|null
    {
        return $this->string($this->config()['vendor-dir'] ?? null);
    }
}
