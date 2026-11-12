<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Composer\CiCommand;
use Bluenostrum\CaptainHook\Composer\DoctorCommand;
use Bluenostrum\CaptainHook\Composer\FixCommand;
use Bluenostrum\CaptainHook\Composer\LintCommand;
use Bluenostrum\CaptainHook\Composer\PreCommitCommand;
use Bluenostrum\CaptainHook\Composer\PrePushCommand;
use Bluenostrum\CaptainHook\Composer\VerifyCommand;
use Composer\Composer;
use Composer\Config;
use Composer\EventDispatcher\EventDispatcher;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\Json\JsonFile;
use Composer\Package\RootPackage;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\InstalledFilesystemRepository;
use Composer\Repository\RepositoryManager;
use Composer\Util\HttpDownloader;
use Composer\Util\Platform;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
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
use function chdir;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function getenv;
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
 * in this process, as Composer runs them from the project root, with tests/bin/composer standing
 * in for Composer, on the PATH and as COMPOSER_BINARY, so a pipeline logs what it would run instead
 * of running it. The project takes its hooks from the package, requires the shared plugins and the
 * tools, holds no PHP code and ignores var/ and vendor/, so doctor passes unless a test says
 * otherwise. Installed plugins are what the test writes to vendor/composer/installed.json. With
 * $git false the directory is no git work tree at all.
 */
final readonly class Project
{
    private const string BIN = __DIR__ . '/bin';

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
        new Process(['rm', '-rf', $this->root], sys_get_temp_dir())->run();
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
     * Composer as it runs in the project: its configuration, with the tools under vendor/bin, and
     * the packages vendor/composer/installed.json lists installed.
     */
    public function composerFor(IOInterface $io): Composer
    {
        $config = new Config(false, $this->root);

        $manager = new RepositoryManager($io, $config, new HttpDownloader($io, $config));

        $installed = $this->path('vendor/composer/installed.json');

        $manager->setLocalRepository(
            is_file($installed)
                ? new InstalledFilesystemRepository(new JsonFile($installed))
                : new InstalledArrayRepository(),
        );

        $composer = new Composer();

        $composer->setConfig($config);

        $composer->setRepositoryManager($manager);

        $composer->setPackage(new RootPackage('acme/project', '1.0.0.0', '1.0.0'));

        $composer->setEventDispatcher(new EventDispatcher($composer, $io));

        return $composer;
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
     * with what it declares under extra.bluenostrum.plugin.
     *
     * @param array<string, array<string, mixed>> $plugins         each package's declaration, by name
     * @param bool                                $composerPlugins whether they are Composer plugins
     */
    public function install(array $plugins, bool $composerPlugins = false): void
    {
        $packages = [];

        foreach ($plugins as $name => $declaration) {
            $packages[] = [
                'name' => $name,
                'version' => '2.0.0',
                'version_normalized' => '2.0.0.0',
                'type' => $composerPlugins ? 'composer-plugin' : 'library',
                'extra' => ['bluenostrum' => ['plugin' => $declaration]],
                'install-path' => '../' . $name,
            ];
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
     * Runs a command of the package in this process from the project root, as "composer <command>"
     * runs it with the package installed: on the Composer composerFor() builds, the fake Composer on
     * the PATH and as COMPOSER_BINARY, VERIFY_VERBOSE unset and the environment given, all put back
     * afterwards with XDEBUG_MODE and the working directory, and the steps run straight through
     * captured.
     *
     * @param array<non-empty-string, string> $environment
     */
    public function run(string $name, array $environment = []): Ran
    {
        $executor = new CapturingExecutor();

        $command = match ($name) {
            'verify' => new VerifyCommand($executor),
            'ci' => new CiCommand($executor),
            'pre-commit' => new PreCommitCommand($executor),
            'pre-push' => new PrePushCommand($executor),
            'doctor' => new DoctorCommand($executor),
            'lint' => new LintCommand($executor),
            'fix' => new FixCommand($executor),
            default => throw new InvalidArgumentException(sprintf('The package has no command %s.', $name)),
        };

        $io = new BufferIO();

        $command->setIO($io);

        $command->setComposer($this->composerFor($io));

        $path = getenv('PATH');

        $environment = [
            'COMPOSER_BINARY' => self::BIN . '/composer',
            'PATH' => self::BIN . ':' . (is_string($path) ? $path : ''),
            'FAKE_COMPOSER_FAILS' => '',
            'VERIFY_VERBOSE' => '',
            ...$environment,
        ];

        $previous = ['XDEBUG_MODE' => Platform::getEnv('XDEBUG_MODE')];

        foreach ($environment as $variable => $value) {
            $previous[$variable] = Platform::getEnv($variable);

            Platform::putEnv($variable, $value);
        }

        $directory = getcwd();

        chdir($this->root);

        try {
            $status = $command->run(new ArrayInput([]), new NullOutput());
        } finally {
            chdir(is_string($directory) ? $directory : dirname(__DIR__));

            foreach ($previous as $variable => $value) {
                $value === false ? Platform::clearEnv($variable) : Platform::putEnv($variable, $value);
            }
        }

        return new Ran($status, $io->getOutput(), $executor->output);
    }

    /** Adds the path to git's index, so git tracks it without a commit. */
    public function stage(string $path): void
    {
        $this->mustRun(['git', 'add', '--', $path]);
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
