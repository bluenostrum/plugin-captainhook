<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Composer\Package\PackageInterface;

use function is_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * An installed bluenostrum plugin as it declares itself under extra.bluenostrum.plugin of its own
 * composer.json: the commands verify and ci run, the commands only ci runs, the key under
 * extra.bluenostrum it reads, and the root files it generates. A plugin that declares nothing
 * provides no command and reads, by convention, the key its name ends in.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Plugin
{
    public const string PREFIX = 'bluenostrum/plugin-';

    private const string KEY = 'plugin';

    /**
     * @param bool         $composerPlugin whether Composer loads it, so config.allow-plugins must allow it
     * @param list<string> $verify
     * @param list<string> $ci
     * @param list<string> $generates
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $composerPlugin,
        public string|null $settings,
        public array $verify,
        public array $ci,
        public array $generates,
    ) {
    }

    /** Whether the plugin declares anything to the pipelines: a command or a generated file. */
    public function declares(): bool
    {
        return $this->verify !== [] || $this->ci !== [] || $this->generates !== [];
    }

    /** @return array<mixed> the value when it is an array, else none */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** What the package declares, or null when it is no bluenostrum plugin. */
    public static function of(PackageInterface $package): self|null
    {
        $name = $package->getName();

        if (! str_starts_with($name, self::PREFIX)) {
            return null;
        }

        $declaration = self::map(self::map($package->getExtra()['bluenostrum'] ?? null)[self::KEY] ?? null);

        $settings = self::string($declaration['settings'] ?? null) ?? substr($name, strlen(self::PREFIX));

        return new self(
            $name,
            $package->getPrettyVersion(),
            $package->getType() === 'composer-plugin',
            $settings,
            self::strings($declaration['verify'] ?? null),
            self::strings($declaration['ci'] ?? null),
            self::strings($declaration['generates'] ?? null),
        );
    }

    private static function string(mixed $value): string|null
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return list<string> the strings of a declared list; anything else is none */
    private static function strings(mixed $value): array
    {
        $strings = [];

        foreach (self::map($value) as $item) {
            if (! is_string($item) || $item === '') {
                continue;
            }

            $strings[] = $item;
        }

        return $strings;
    }
}
