<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use Symfony\Component\Process\Process;

use function array_diff;
use function array_values;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function implode;
use function is_dir;
use function is_file;
use function mkdir;
use function rtrim;
use function sprintf;
use function tempnam;
use function trim;
use function unlink;

use const STDERR;
use const STDOUT;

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
        private Runner $runner,
    ) {
    }

    /**
     * The git tree hash of the watched paths' working-tree content, less the paths git ignores,
     * since git refuses to add an ignored path named outright; null when it cannot be built.
     *
     * @param list<string> $watched
     */
    private function fingerprint(array $watched): string|null
    {
        $paths = array_values(array_diff($watched, $this->ignored($watched)));

        $index = tempnam($this->root . '/var', 'index');

        if ($index === false) {
            return null;
        }

        try {
            unlink($index);

            $added = $this->git(['add', '--all', '--', ...$paths], ['GIT_INDEX_FILE' => $index]);

            $tree = $added->getExitCode() === 0 ? $this->git(['write-tree'], ['GIT_INDEX_FILE' => $index]) : null;
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }

        if (! $tree instanceof Process || $tree->getExitCode() !== 0) {
            return null;
        }

        $fingerprint = trim($tree->getOutput());

        return $fingerprint === '' ? null : $fingerprint;
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function git(array $arguments, array $environment = [], string|null $input = null): Process
    {
        $process = new Process(['git', ...$arguments], $this->root, $environment, $input, timeout: null);

        $process->run();

        return $process;
    }

    /**
     * The watched paths git ignores, asked in one call with every path NUL-terminated, so a name
     * may hold any character; none when nothing is watched.
     *
     * @param list<string> $watched
     *
     * @return list<string>
     */
    private function ignored(array $watched): array
    {
        if ($watched === []) {
            return [];
        }

        $output = $this->git(['check-ignore', '--stdin', '-z'], input: implode("\0", $watched) . "\0")->getOutput();

        return explode("\0", rtrim($output, "\0"));
    }

    /**
     * @param list<string>    $watched
     * @param callable(): int $pipeline
     */
    public function run(string $name, array $watched, callable $pipeline): int
    {
        if (trim($this->git(['rev-parse', '--is-inside-work-tree'])->getOutput()) !== 'true') {
            fwrite(STDERR, sprintf("%s needs a git work tree; run it from the project root.\n", $name));

            return 2;
        }

        if (! is_dir($this->root . '/var')) {
            mkdir($this->root . '/var');
        }

        $fingerprint = $this->fingerprint($watched);

        if ($fingerprint === null) {
            fwrite(STDERR, sprintf("%s could not fingerprint the watched paths.\n", $name));

            return 2;
        }

        $stamp = sprintf('%s/var/.stamp-%s', $this->root, $name);

        if (is_file($stamp) && file_get_contents($stamp) === $fingerprint) {
            fwrite(STDOUT, $this->runner->paint(
                Runner::GREEN,
                sprintf('No changes since the last successful %s run; skipping.', $name),
            ) . "\n");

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
