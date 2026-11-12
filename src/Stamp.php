<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Composer\IO\IOInterface;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_values;
use function bin2hex;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rtrim;
use function sprintf;
use function trim;
use function unlink;

/**
 * Runs a pipeline unless the watched paths are in the same state as when it last succeeded. The
 * state is the git tree hash of those paths' working-tree content, built in a scratch index, so
 * it changes when and only when a watched file changes: untracked files count, ignored files and
 * HEAD do not. A docs-only commit, or committing the very tree a successful run already validated,
 * finds the stamp current and skips. The stamp is written after every success, whether a git hook
 * or a developer ran the pipeline, so a pipeline run by hand is the run the hook trusts.
 *
 * Outside a git work tree there is no fingerprint to compare, so it fails with exit 2 and runs
 * nothing, rather than stamp an empty hash every later run would match.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Stamp
{
    public function __construct(
        private string $root,
        private IOInterface $io,
    ) {
    }

    /**
     * The git tree hash of the watched paths' working-tree content, less the paths git ignores,
     * since git refuses to add an ignored path named outright; null when git cannot add them, a
     * file it may not read among them.
     *
     * @param list<string> $watched
     */
    private function fingerprint(array $watched): string|null
    {
        $paths = array_values(array_diff($watched, $this->ignored($watched)));

        $index = ['GIT_INDEX_FILE' => sprintf('%s/var/index-%s', $this->root, bin2hex(random_bytes(8)))];

        try {
            if ($this->git(['add', '--all', '--', ...$paths], $index)->run() !== 0) {
                return null;
            }

            return trim($this->git(['write-tree'], $index)->mustRun()->getOutput());
        } finally {
            if (is_file($index['GIT_INDEX_FILE'])) {
                unlink($index['GIT_INDEX_FILE']);
            }
        }
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function git(array $arguments, array $environment = [], string|null $input = null): Process
    {
        return new Process(['git', ...$arguments], $this->root, $environment, $input, timeout: null);
    }

    /**
     * The watched paths git ignores, asked in one call with every path NUL-terminated, so a name
     * may hold any character.
     *
     * @param list<string> $watched
     *
     * @return list<string>
     */
    private function ignored(array $watched): array
    {
        $process = $this->git(['check-ignore', '--stdin', '-z'], input: implode("\0", $watched) . "\0");

        $process->run();

        return explode("\0", rtrim($process->getOutput(), "\0"));
    }

    /**
     * @param list<string>    $watched
     * @param callable(): int $pipeline
     */
    public function run(string $name, array $watched, callable $pipeline): int
    {
        $workTree = $this->git(['rev-parse', '--is-inside-work-tree']);

        $workTree->run();

        if (trim($workTree->getOutput()) !== 'true') {
            $this->io->writeError(sprintf('%s needs a git work tree; run it from the project root.', $name));

            return 2;
        }

        if (! is_dir($this->root . '/var')) {
            mkdir($this->root . '/var');
        }

        $fingerprint = $this->fingerprint($watched);

        if ($fingerprint === null) {
            $this->io->writeError(sprintf('%s could not fingerprint the watched paths.', $name));

            return 2;
        }

        $stamp = sprintf('%s/var/.stamp-%s', $this->root, $name);

        if (is_file($stamp) && file_get_contents($stamp) === $fingerprint) {
            $this->io->write(
                sprintf('<info>No changes since the last successful %s run; skipping.</info>', $name),
            );

            return 0;
        }

        $status = $pipeline();

        if ($status !== 0) {
            return $status;
        }

        file_put_contents($stamp, $fingerprint);

        return 0;
    }
}
