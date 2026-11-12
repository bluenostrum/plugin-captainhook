<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

/**
 * What a command run in process left: its exit code, what it printed through Composer's IO, its
 * report and errors alike, and what the steps it ran straight through printed.
 */
final readonly class Ran
{
    public function __construct(
        public int $status,
        public string $output,
        public string $steps,
    ) {
    }
}
