<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests\Doctor;

use Bluenostrum\CaptainHook\Doctor\Layout;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function sprintf;

#[CoversClass(Layout::class)]
final class LayoutTest extends TestCase
{
    private const string LAYOUT = '%s/ is not a standard root directory: the root holds only bin/, config/, docs/,'
        . ' public/, resources/, src/, tests/; move it under resources/.';

    #[TestDox('Each root directory outside the layout is named once, in order, whatever order git lists it in')]
    public function testEveryOtherDirectoryOnceInOrder(): void
    {
        $files = [
            'zeta/one.txt',
            'composer.json',
            '',
            'src/Thing.php',
            'alpha/one.txt',
            'zeta/two/three.txt',
            '.github/workflows/test.yml',
            '123/data.csv',
            'tests/ThingTest.php',
            'alpha/two.txt',
        ];

        Assert::assertSame(
            [sprintf(self::LAYOUT, '123'), sprintf(self::LAYOUT, 'alpha'), sprintf(self::LAYOUT, 'zeta')],
            Layout::problems($files),
        );
    }

    #[TestDox('The standard root directories, dot directories and files at the root are no problem')]
    public function testTheStandardLayout(): void
    {
        $files = [
            'bin/a',
            'config/b',
            'docs/c',
            'public/d',
            'resources/e',
            'src/f',
            'tests/g',
            '.git-blame/h',
            'README.md',
        ];

        Assert::assertSame([], Layout::problems($files));

        Assert::assertSame([], Layout::problems([]));
    }

    #[TestDox('Without the files git lists, the layout cannot be checked')]
    public function testWithoutFiles(): void
    {
        Assert::assertSame(
            ['the project must be a git work tree with files in it, so doctor can check its layout.'],
            Layout::problems(null),
        );
    }
}
