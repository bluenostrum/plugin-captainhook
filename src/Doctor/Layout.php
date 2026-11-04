<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Doctor;

use function array_map;
use function array_unique;
use function implode;
use function in_array;
use function sort;
use function sprintf;
use function str_starts_with;
use function strpos;
use function substr;

/**
 * Every root directory holding a file git does not ignore is one of the standard layout's; dot
 * directories aside. Anything else goes under resources/ or tests/.
 *
 * @internal
 */
final readonly class Layout
{
    public const array ROOT_DIRECTORIES = ['bin', 'config', 'docs', 'public', 'resources', 'src', 'tests'];

    /**
     * @param list<string>|null $files the files git tracks or would add; null outside a git work tree.
     *                                An entry outside any directory, the empty one among them, is no concern
     *
     * @return list<string>
     */
    public static function problems(array|null $files): array
    {
        if ($files === null) {
            return ['the project must be a git work tree with files in it, so doctor can check its layout.'];
        }

        $directories = [];

        foreach ($files as $file) {
            $slash = strpos($file, '/');

            if ($slash === false) {
                continue;
            }

            $directory = substr($file, 0, $slash);

            if (str_starts_with($directory, '.') || in_array($directory, self::ROOT_DIRECTORIES, true)) {
                continue;
            }

            $directories[] = $directory;
        }

        $names = array_unique($directories);

        sort($names);

        return array_map(
            static fn (string $directory): string => sprintf(
                '%s/ is not a standard root directory: the root holds only %s/; move it under resources/.',
                $directory,
                implode('/, ', self::ROOT_DIRECTORIES),
            ),
            $names,
        );
    }
}
