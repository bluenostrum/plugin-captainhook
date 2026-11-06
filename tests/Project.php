<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Doctor;
use Bluenostrum\CaptainHook\Pipelines;
use Bluenostrum\CaptainHook\Plugins;
use Bluenostrum\CaptainHook\Project as Manifest;
use Bluenostrum\CaptainHook\Settings;
use Bluenostrum\Composer\InvalidSettings;
use Composer\Json\JsonFile;
use Composer\Repository\InstalledFilesystemRepository;
use RuntimeException;
use Symfony\Component\Process\Process;

use function array_combine;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function hash;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_encode;
use function mkdir;
use function putenv;
use function random_bytes;
use function sort;
use function sprintf;
use function str_starts_with;
use function strval;
use function sys_get_temp_dir;
use function trim;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * A throwaway git repository with a composer.json, in which the tests run the package's commands
 * as a project runs "composer <command>": through tests/Composer/run.php, with tests/bin/composer
 * standing in for Composer, on the PATH and as COMPOSER_BINARY, so a pipeline logs what it would
 * run instead of running it. The project takes its hooks from the package, requires the shared
 * plugins and the tools, holds no PHP code and ignores var/ and vendor/, so doctor passes unless a
 * test says otherwise. Installed plugins are what the test writes to vendor/composer/installed.json.
 * With $git false the directory is no git work tree at all.
 */
final readonly class Project
{
    private const string RUNNER = __DIR__ . '/Composer/run.php';

    private const string BIN = __DIR__ . '/bin';

    /**
     * The Composer plugin an installed package is, when Composer loads it: one of its own under the
     * package's namespace, providing nothing, since Composer copies a plugin class's source from
     * the package's autoload before it activates it.
     */
    private const string FAKE_PLUGIN = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace %s;

        use Composer\Composer;
        use Composer\IO\IOInterface;
        use Composer\Plugin\PluginInterface;

        final class Plugin implements PluginInterface
        {
            public function activate(Composer $composer, IOInterface $io): void
            {
            }

            public function deactivate(Composer $composer, IOInterface $io): void
            {
            }

            public function uninstall(Composer $composer, IOInterface $io): void
            {
            }
        }

        PHP;

    private string $root;

    /** @param array<string, mixed> $composer merged over a composer.json that passes doctor */
    public function __construct(array $composer = [], bool $git = true)
    {
        $this->forgetTheOuterRepository();

        $this->root = sprintf('%s/bluenostrum-dev-test-%s', sys_get_temp_dir(), bin2hex(random_bytes(8)));

        mkdir($this->root);

        if ($git) {
            $this->mustRun(['git', 'init', '--quiet']);

            $this->write('.gitignore', "/var/\n/vendor/\n");
        }

        $this->composer($composer);
    }

    public function __destruct()
    {
        new Process(['rm', '-rf', $this->root])->run();
    }

    /**
     * @param array<string, mixed> $composer merged over a composer.json that passes doctor, by merge();
     *                                       null removes a key
     */
    public function composer(array $composer): void
    {
        $base = [
            'name' => 'acme/project',
            'require-dev' => [
                'bluenostrum/plugin-captainhook' => '^2.0',
                'bluenostrum/plugin-dependency-analyser' => '^2.0',
                'bluenostrum/plugin-infection' => '^2.0',
                'bluenostrum/plugin-phpcs' => '^2.0',
                'bluenostrum/plugin-phpstan' => '^2.0',
                'bluenostrum/plugin-phpunit' => '^1.0',
                'bluenostrum/plugin-psalm' => '^1.0',
                'bluenostrum/plugin-rector' => '^2.0',
                'php-parallel-lint/php-parallel-lint' => '^1.4',
            ],
            'config' => [
                'allow-plugins' => [
                    'bluenostrum/plugin-*' => true,
                    'captainhook/plugin-composer' => true,
                    'ergebnis/composer-normalize' => true,
                ],
            ],
            'extra' => [
                'captainhook' => ['config' => 'vendor/bluenostrum/plugin-captainhook/captainhook.json'],
            ],
        ];

        $this->write('composer.json', json_encode(
            self::prune(self::merge($base, $composer)),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * What doctor prints for the project, computed in-process from the same objects the command
     * builds (its composer.json, the plugins installed.json lists, its settings and pipelines), so
     * the doctor's code runs where coverage and mutation testing see it: one problem per line, or
     * the message that stops the command when the settings or the project are refused.
     */
    public function doctor(): string
    {
        try {
            $project = Manifest::at($this->root);

            $installed = $this->path('vendor/composer/installed.json');

            $plugins = is_file($installed)
                ? Plugins::installed(new InstalledFilesystemRepository(new JsonFile($installed)))
                : Plugins::none();

            $settings = Settings::of($project);
        } catch (InvalidSettings | RuntimeException $exception) {
            return $exception->getMessage() . "\n";
        }

        $problems = new Doctor($project, $plugins, new Pipelines($project, $plugins, $settings, 'composer'))
            ->problems();

        return $problems === [] ? '' : implode("\n", $problems) . "\n";
    }

    /**
     * Drops the GIT_* variables a git hook exports, such as GIT_INDEX_FILE, so neither these tests
     * nor the processes they start reach the repository whose hook runs them.
     */
    private function forgetTheOuterRepository(): void
    {
        foreach (array_keys(getenv()) as $name) {
            if (! str_starts_with($name, 'GIT_')) {
                continue;
            }

            putenv($name);
        }
    }

    /**
     * Installs plugins, as far as the commands see them: vendor/composer/installed.json lists each
     * with what it declares under extra.bluenostrum.plugin, and each has its directory, which
     * Composer checks before it counts a package as installed.
     *
     * @param array<string, array<string, mixed>> $plugins         each package's declaration, by name
     * @param bool                                $composerPlugins whether Composer loads them, each as a
     *                                                             plugin class of its own that does nothing
     */
    public function install(array $plugins, bool $composerPlugins = false): void
    {
        $packages = [];

        foreach ($plugins as $name => $declaration) {
            $namespace = 'Fake' . hash('xxh3', $name);

            $packages[] = [
                'name' => $name,
                'version' => '2.0.0',
                'version_normalized' => '2.0.0.0',
                'type' => $composerPlugins ? 'composer-plugin' : 'library',
                'require' => $composerPlugins ? ['composer-plugin-api' => '^2.6'] : [],
                'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']],
                'extra' => [
                    'bluenostrum' => ['plugin' => $declaration],
                    'class' => $namespace . '\\Plugin',
                ],
                'install-path' => '../' . $name,
            ];

            $this->write(sprintf('vendor/%s/src/Plugin.php', $name), sprintf(self::FAKE_PLUGIN, $namespace));

            $this->write(
                sprintf('vendor/%s/composer.json', $name),
                json_encode(['name' => $name], JSON_THROW_ON_ERROR),
            );
        }

        $this->write('vendor/composer/installed.json', json_encode(
            ['packages' => $packages, 'dev' => true, 'dev-package-names' => []],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    /** The calls the fake Composer logged, one line each, in order. */
    public function log(): string
    {
        return is_file($this->path('composer.log')) ? (string) file_get_contents($this->path('composer.log')) : '';
    }

    /** The calls the fake Composer logged, one line each, sorted: a parallel run logs them in any order. */
    public function logged(): string
    {
        $lines = explode("\n", trim($this->log()));

        sort($lines);

        return $this->log() === '' ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * $override over $base: maps merge key by key, a list replaces the value whole, and null stays,
     * for composer() to remove the key.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        $keys = array_values(array_unique([...array_keys($base), ...array_keys($override)]));

        return array_combine($keys, array_map(
            static fn (string $key): mixed => array_key_exists($key, $override)
                ? self::merged($base[$key] ?? null, $override[$key])
                : $base[$key] ?? null,
            $keys,
        ));
    }

    /** $override over $current: two maps merge key by key; anything else is replaced whole. */
    private static function merged(mixed $current, mixed $override): mixed
    {
        if (! is_array($override) || ! is_array($current) || array_is_list($override) || array_is_list($current)) {
            return $override;
        }

        return self::merge(self::stringKeys($current), self::stringKeys($override));
    }

    /** @param list<string> $command */
    private function mustRun(array $command): void
    {
        $process = new Process($command, $this->root);

        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf('%s failed: %s', implode(' ', $command), $process->getErrorOutput()));
        }
    }

    public function path(string $path): string
    {
        return sprintf('%s/%s', $this->root, $path);
    }

    /**
     * The map without its null entries, at every depth.
     *
     * @param array<string, mixed> $composer
     *
     * @return array<string, mixed>
     */
    private static function prune(array $composer): array
    {
        return array_map(
            static fn (mixed $value): mixed => is_array($value) && $value !== [] && ! array_is_list($value)
                ? self::prune(self::stringKeys($value))
                : $value,
            array_filter($composer, static fn (mixed $value): bool => $value !== null),
        );
    }

    public function remove(string $path): void
    {
        unlink($this->path($path));
    }

    /** The directory the project sits in. */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * Runs a command of the package from the project root, as "composer <command>" runs it, with
     * the fake Composer standing in for Composer, no colours, and a root version Composer need not
     * guess from git, and no COMPOSER of the caller pointing it at another manifest.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    public function run(string $command, array $arguments = [], array $environment = []): Process
    {
        $process = $this->start($command, $arguments, $environment);

        $process->wait();

        return $process;
    }

    /** Adds the path to git's index, so git tracks it without a commit. */
    public function stage(string $path): void
    {
        $this->mustRun(['git', 'add', '--', $path]);
    }

    /**
     * Starts a command of the package as run() runs it, without waiting for it.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    public function start(string $command, array $arguments = [], array $environment = []): Process
    {
        $path = getenv('PATH');

        $process = new Process(
            [self::RUNNER, $command, ...$arguments],
            $this->root,
            [
                'NO_COLOR' => '1',
                'COMPOSER' => false,
                'COMPOSER_BINARY' => self::BIN . '/composer',
                'PATH' => self::BIN . ':' . (is_string($path) ? $path : ''),
                'COMPOSER_ROOT_VERSION' => '1.0.0',
                'FAKE_COMPOSER_FAILS' => '',
                ...$environment,
            ],
            timeout: null,
        );

        $process->start();

        return $process;
    }

    /**
     * @param array<mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $map): array
    {
        return array_combine(array_map(strval(...), array_keys($map)), array_values($map));
    }

    public function write(string $path, string $content): void
    {
        $directory = dirname($this->path($path));

        if (! is_dir($directory)) {
            mkdir($directory, recursive: true);
        }

        file_put_contents($this->path($path), $content);
    }
}
