<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversFile;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function array_pop;
use function dirname;
use function explode;
use function file_get_contents;
use function implode;
use function json_decode;

use const JSON_THROW_ON_ERROR;

#[CoversFile(__DIR__ . '/../captainhook.json')]
final class HookConfigTest extends TestCase
{
    private const string INSTALLED_AT = 'vendor/bluenostrum/plugin-captainhook/captainhook.json';

    /**
     * CaptainHook resolves the bootstrap file against the directory of the
     * configuration, and its PHAR build skips autoloading when that file is
     * missing, so the commit-msg validator would not load from a consumer.
     */
    #[TestDox('The consumers\' hook configuration bootstraps the project autoloader from where Composer installs it')]
    public function testBootstrapResolvesToTheProjectAutoloader(): void
    {
        $config = json_decode((string) file_get_contents(__DIR__ . '/../captainhook.json'), true, flags: JSON_THROW_ON_ERROR);

        Assert::assertSame(
            'vendor/autoload.php',
            $this->normalise(dirname(self::INSTALLED_AT) . '/' . $config['config']['bootstrap']),
        );
    }

    private function normalise(string $path): string
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
