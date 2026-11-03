<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use RuntimeException;

use function implode;
use function sprintf;

/**
 * Thrown when the project's composer.json holds settings the pipelines cannot run with, with every
 * problem at once, one line each with its fix. Every command stops with it before a tool runs.
 */
final class InvalidSettings extends RuntimeException
{
    /** @param non-empty-list<string> $problems */
    public static function of(string $file, array $problems): self
    {
        return new self(sprintf(
            "%s holds settings the pipelines cannot run with:\n- %s",
            $file,
            implode("\n- ", $problems),
        ));
    }
}
