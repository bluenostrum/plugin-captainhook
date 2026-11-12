<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use function array_values;
use function explode;
use function implode;
use function str_starts_with;
use function substr;

/**
 * One step of a pipeline: a Composer command run through the Composer that runs the pipeline, or a
 * shell line of the project's own, with the label the pipeline prints for it.
 *
 * @internal Not part of the package's API; the commands are.
 */
final readonly class Command
{
    /** @param non-empty-list<string> $argv */
    private function __construct(
        public string $label,
        public array $argv,
    ) {
    }

    /** "composer <name> <arguments>", run through $composer. */
    public static function composer(string $composer, string $name, string ...$arguments): self
    {
        $arguments = array_values($arguments);

        return new self(implode(' ', ['composer', $name, ...$arguments]), [$composer, $name, ...$arguments]);
    }

    /** A line run by bash -c, so it may expand variables. */
    public static function shell(string $line): self
    {
        return new self($line, ['bash', '-c', $line]);
    }

    /** The tool the step runs, for the summary: "composer phpunit -- --fail-on-skipped" is phpunit. */
    public function tool(): string
    {
        $label = str_starts_with($this->label, 'composer ') ? substr($this->label, 9) : $this->label;

        return explode(' ', $label)[0];
    }
}
