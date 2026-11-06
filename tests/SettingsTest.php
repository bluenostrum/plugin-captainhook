<?php

declare(strict_types=1);

namespace Bluenostrum\CaptainHook\Tests;

use Bluenostrum\CaptainHook\Project as Manifest;
use Bluenostrum\CaptainHook\Settings;
use Bluenostrum\Composer\InvalidSettings;
use Override;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

use function implode;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

#[CoversClass(Settings::class)]
final class SettingsTest extends TestCase
{
    private const string AT = 'extra.bluenostrum.captainhook';

    /** The directory the composer.json under test sits in, removed with it. */
    private Project $directory;

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function malformed(): iterable
    {
        yield 'the settings are a list' => [
            ['bluenostrum' => ['captainhook' => ['composer verify']]],
            [self::AT . ' must be an object of settings.'],
        ];

        yield 'the settings are a string' => [
            ['bluenostrum' => ['captainhook' => 'composer verify']],
            [self::AT . ' must be an object of settings.'],
        ];

        yield 'the old key is set, and keys no setting' => [
            [
                'bluenostrum-dev' => ['verify' => self::none()],
                'bluenostrum' => ['captainhook' => ['verify' => self::none(), 'checks' => [], 'watched' => []]],
            ],
            [
                'extra.bluenostrum-dev moved to ' . self::AT . ': move the settings there.',
                self::AT . '.checks is no setting: the settings are verify, ci, pre-push and watch.',
                self::AT . '.watched is no setting: the settings are verify, ci, pre-push and watch.',
            ],
        ];

        yield 'the commands are no list' => [
            [
                'bluenostrum' => [
                    'captainhook' => [
                        'verify' => 'composer phpunit',
                        'ci' => ['first' => 'composer phpunit'],
                        'pre-push' => 5,
                    ],
                ],
            ],
            [
                self::AT . '.verify must be a list of commands.',
                self::AT . '.ci must be a list of commands.',
                self::AT . '.pre-push must be a non-empty list of commands.',
            ],
        ];

        yield 'pre-push lists nothing' => [
            ['bluenostrum' => ['captainhook' => ['verify' => self::none(), 'ci' => [], 'pre-push' => []]]],
            [self::AT . '.pre-push must be a non-empty list of commands.'],
        ];

        yield 'the commands hold entries that are no one-line command, named once per key' => [
            [
                'bluenostrum' => [
                    'captainhook' => [
                        'verify' => ['composer phpunit', 5, "a\nb"],
                        'ci' => [" \t "],
                        'pre-push' => ["composer verify\ncomposer phpunit", ''],
                    ],
                ],
            ],
            [
                self::AT . '.verify holds an entry that is not a one-line command.',
                self::AT . '.ci holds an entry that is not a one-line command.',
                self::AT . '.pre-push holds an entry that is not a one-line command.',
            ],
        ];

        yield 'the watched paths are no list' => [
            ['bluenostrum' => ['captainhook' => ['watch' => ['docs' => 'docs/']]]],
            [self::AT . '.watch must be a list of paths.'],
        ];

        yield 'the watched paths are a string' => [
            ['bluenostrum' => ['captainhook' => ['watch' => 'docs/']]],
            [self::AT . '.watch must be a list of paths.'],
        ];

        yield 'the watched paths hold an empty one, named once' => [
            ['bluenostrum' => ['captainhook' => ['watch' => ['docs/', '', '']]]],
            [self::AT . '.watch must hold paths only.'],
        ];

        yield 'the watched paths hold another value' => [
            ['bluenostrum' => ['captainhook' => ['watch' => ['docs/', 5]]]],
            [self::AT . '.watch must hold paths only.'],
        ];
    }

    /**
     * An empty list of commands for the `verify` setting, which is no TLS option: written as `[]`, the
     * analysis takes it for the falsy value of Guzzle's `verify`.
     *
     * @return list<string>
     */
    private static function none(): array
    {
        return [];
    }

    /** @param array<string, mixed> $extra */
    private function settings(array $extra): Settings
    {
        $this->directory->write('composer.json', json_encode(['extra' => $extra], JSON_THROW_ON_ERROR));

        return Settings::of(Manifest::at($this->directory->root()));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->directory = new Project(git: false);
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<string>         $problems
     */
    #[DataProvider('malformed')]
    #[TestDox('Settings are refused with every problem at once when $_dataName')]
    public function testMalformedSettingsAreRefused(array $extra, array $problems): void
    {
        try {
            $this->settings($extra);
        } catch (InvalidSettings $invalidSettings) {
            Assert::assertSame(
                sprintf(
                    "%s holds settings the pipelines cannot run with:\n- %s",
                    $this->directory->path('composer.json'),
                    implode("\n- ", $problems),
                ),
                $invalidSettings->getMessage(),
            );

            return;
        }

        Assert::fail('The settings were accepted.');
    }

    #[TestDox('No settings add nothing and push through verify')]
    public function testNoSettings(): void
    {
        Assert::assertEquals(new Settings([], [], null, []), $this->settings([]));

        Assert::assertEquals(
            new Settings([], [], null, []),
            $this->settings(['bluenostrum' => ['captainhook' => null]]),
        );
    }

    #[TestDox('Settings read every command trimmed and every watched path as given')]
    public function testSettingsAreRead(): void
    {
        $settings = $this->settings([
            'bluenostrum' => [
                'captainhook' => [
                    'verify' => [' composer migrations ', 'vendor/bin/tool   lint'],
                    'ci' => [],
                    'pre-push' => ["composer verify\t"],
                    'watch' => ['docs/', './resources'],
                ],
            ],
        ]);

        Assert::assertSame(['composer migrations', 'vendor/bin/tool   lint'], $settings->verify);

        Assert::assertSame([], $settings->ci);

        Assert::assertSame(['composer verify'], $settings->prePush);

        Assert::assertSame(['docs/', './resources'], $settings->watch);
    }
}
