<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use RuntimeException;
use Symfony\Component\Process\Process;

use function array_replace_recursive;
use function dirname;
use function file_put_contents;
use function is_dir;
use function json_encode;
use function mkdir;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * A throwaway git repository with a composer.json, in which the tests run
 * bin/bluenostrum-dev as a project would. It takes its hooks from the
 * package, requires the shared plugins, defines the scripts the default
 * check runs, holds no PHP code and ignores var/ and vendor/ unless a test
 * says otherwise, so doctor passes by default. With $git false the
 * directory is no git work tree at all.
 */
final readonly class Project
{
    private const string PIPELINE = __DIR__ . '/../bin/bluenostrum-dev';

    private string $root;

    /**
     * @param array<string, mixed> $composer merged over a composer.json that passes doctor
     */
    public function __construct(array $composer = [], bool $git = true)
    {
        $this->root = sprintf('%s/bluenostrum-dev-test-%s', sys_get_temp_dir(), uniqid());

        mkdir($this->root);

        if ($git) {
            $this->mustRun(['git', 'init', '--quiet']);
            $this->write('.gitignore', "/var/\n/vendor/\n");
        }

        $this->composer($composer);
        $this->write('composer-dependency-analyser.php', '<?php');
    }

    public function __destruct()
    {
        new Process(['rm', '-rf', $this->root])->run();
    }

    /**
     * @param array<string, mixed> $composer merged over a composer.json that passes doctor
     */
    public function composer(array $composer): void
    {
        $base = [
            'name' => 'acme/project',
            'require-dev' => [
                'bluenostrum/plugin-captainhook' => '^1.4',
                'bluenostrum/plugin-infection' => '^1.1',
                'bluenostrum/plugin-phpcs' => '^1.12',
                'bluenostrum/plugin-phpstan' => '^1.31',
                'bluenostrum/plugin-rector' => '^1.2',
            ],
            'config' => [
                'allow-plugins' => ['captainhook/plugin-composer' => true],
            ],
            'extra' => [
                'captainhook' => ['config' => 'vendor/bluenostrum/plugin-captainhook/captainhook.json'],
            ],
            'scripts' => [
                'deps' => ['@putenv XDEBUG_MODE=off', 'composer-dependency-analyser'],
                'lint' => 'true',
                'phpcs' => 'true',
                'phpstan' => 'true',
                'phpunit' => 'true',
                'psalm' => 'true',
                'rector' => 'true',
            ],
        ];

        $this->write('composer.json', json_encode(
            array_replace_recursive($base, $composer),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    public function path(string $path): string
    {
        return sprintf('%s/%s', $this->root, $path);
    }

    /**
     * Runs bin/bluenostrum-dev with the arguments from the project root,
     * without colours.
     *
     * @param array<string, string> $environment
     */
    public function pipeline(string $pipeline, array $environment = []): Process
    {
        $process = new Process(
            [self::PIPELINE, $pipeline],
            $this->root,
            ['NO_COLOR' => '1', ...$environment],
        );

        $process->run();

        return $process;
    }

    /**
     * Runs src/config.php with the key from the project root.
     */
    public function config(string $key): Process
    {
        $process = new Process(['php', __DIR__ . '/../src/config.php', $key], $this->root);

        $process->run();

        return $process;
    }

    public function write(string $path, string $content): void
    {
        $directory = dirname($this->path($path));

        if (! is_dir($directory)) {
            mkdir($directory, recursive: true);
        }

        file_put_contents($this->path($path), $content);
    }

    public function remove(string $path): void
    {
        unlink($this->path($path));
    }

    /**
     * @param list<string> $command
     */
    private function mustRun(array $command): void
    {
        $process = new Process($command, $this->root);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf('%s failed: %s', $command[0], $process->getErrorOutput()));
        }
    }
}
