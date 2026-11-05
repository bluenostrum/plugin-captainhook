<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Bluenostrum\Composer\Values;
use Composer\Package\PackageInterface;

use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * An installed bluenostrum plugin as it declares itself under extra.bluenostrum.plugin of its own
 * composer.json: the commands verify and ci run, the commands only ci runs, the key under
 * extra.bluenostrum it reads. A plugin that declares nothing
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
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $composerPlugin,
        public string $settings,
        public array $verify,
        public array $ci,
    ) {
    }

    /** Whether the plugin declares a command to the pipelines. */
    public function declares(): bool
    {
        return $this->verify !== [] || $this->ci !== [];
    }

    /** What the package declares, or null when it is no bluenostrum plugin. */
    public static function of(PackageInterface $package): self|null
    {
        $name = $package->getName();

        if (! str_starts_with($name, self::PREFIX)) {
            return null;
        }

        $declaration = Values::map(Values::map($package->getExtra()['bluenostrum'] ?? null)[self::KEY] ?? null);

        $settings = self::string($declaration['settings'] ?? null) ?? substr($name, strlen(self::PREFIX));

        return new self(
            $name,
            $package->getPrettyVersion(),
            $package->getType() === 'composer-plugin',
            $settings,
            self::strings($declaration['verify'] ?? null),
            self::strings($declaration['ci'] ?? null),
        );
    }

    /** The value when it is a non-empty string, else null. */
    private static function string(mixed $value): string|null
    {
        $string = Values::string($value);

        return $string === '' ? null : $string;
    }

    /** @return list<string> the non-empty strings of a declared list; anything else, a lone string included, is none */
    private static function strings(mixed $value): array
    {
        $strings = [];

        foreach (Values::map($value) as $item) {
            if (! is_string($item) || $item === '') {
                continue;
            }

            $strings[] = $item;
        }

        return $strings;
    }
}
