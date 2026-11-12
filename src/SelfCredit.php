<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook;

use InvalidArgumentException;
use SplFileObject;

use function file_get_contents;
use function is_file;
use function is_readable;
use function preg_match;
use function sprintf;

/**
 * The commit-msg check bin/hook-block-self-credit runs: a commit message crediting an AI, by a
 * co-author trailer, a "generated with" line or the robot emoji, is blocked. Each pattern matches
 * within a line, case-insensitively. The hook is the package's API, not this class.
 */
final class SelfCredit
{
    private const array PATTERNS = [
        'co-authored-by:.*claude',
        'generated with .*claude',
        'noreply@anthropic\.com',
        'claude\.com/claude-code',
        'co-authored-by:.*copilot',
        'generated with .*copilot',
        'noreply@github\.com.*copilot',
        'co-authored-by:.*(chatgpt|openai)',
        'generated with .*(chatgpt|openai)',
        'co-authored-by:.*cursor',
        'generated with .*cursor',
        'co-authored-by:.*\bai\b',
        'generated (by|with) .*\b(ai|llm)\b',
    ];

    /** What in the message credits an AI, as the hook names it, or null when nothing does. */
    private static function credit(string $message): string|null
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match('~' . $pattern . '~i', $message) === 1) {
                return 'pattern: ' . $pattern;
            }
        }

        return preg_match('~\x{1F916}~u', $message) === 1 ? 'robot emoji' : null;
    }

    /**
     * Checks the commit message in the file the hook's first argument names: prints why on $stderr
     * and returns 2 when the message credits an AI or the file is missing, else returns 0.
     *
     * @param list<string>  $argv   the hook's arguments, its own name first
     * @param SplFileObject $stderr where it prints why it blocks
     *
     * @throws InvalidArgumentException When no file is named.
     */
    public static function hook(array $argv, SplFileObject $stderr): int
    {
        $file = $argv[1] ?? throw new InvalidArgumentException('Usage: hook-block-self-credit <commit-msg-file>');

        $message = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

        if ($message === false) {
            $stderr->fwrite(sprintf("hook-block-self-credit: file not found: %s\n", $file));

            return 2;
        }

        $credit = self::credit($message);

        if ($credit === null) {
            return 0;
        }

        $stderr->fwrite(sprintf("Blocked: commit message contains AI self-credit (%s).\n", $credit));

        return 2;
    }
}
