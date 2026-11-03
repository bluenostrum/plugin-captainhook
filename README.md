# bluenostrum/plugin-captainhook

The git hooks and the `check`, `ci`, `pre-commit` and `pre-push` pipelines every bluenostrum PHP
repository shares. A repository requires the package, points CaptainHook at its hook
configuration, and declares in `composer.json` only what its pipelines run differently.

## Installation

The package is private; declare it as a VCS repository next to the other plugins:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/bluenostrum/plugin-captainhook"
    }
]
```

```bash
composer require --dev bluenostrum/plugin-captainhook
```

It brings CaptainHook, its Composer plugin, the conventional-commit validator and
`ergebnis/composer-normalize`, which the pipelines run as `composer normalize`, with it; the
repository drops its own requirements on them. Allow both plugins and point CaptainHook at the
package's hook configuration, then delete the repository's own `captainhook.json`:

```json
"config": {
    "allow-plugins": {
        "captainhook/plugin-composer": true,
        "ergebnis/composer-normalize": true
    }
},
"extra": {
    "captainhook": {
        "config": "vendor/bluenostrum/plugin-captainhook/captainhook.json",
        "force-install": true
    }
}
```

The next `composer install` installs the hooks. `force-install` rewrites them on every install:
without it the plugin only installs hooks that are missing, so a checkout whose hooks still name the
repository's old `captainhook.json` would keep them, and fail on its next commit.

| Hook | Runs |
|---|---|
| `commit-msg` | Conventional Commits, and a block on AI self-credit |
| `pre-commit` | `bluenostrum-dev pre-commit` |
| `pre-push` | `bluenostrum-dev pre-push` |

## Pipelines

`vendor/bin/bluenostrum-dev <pipeline>`, from the project root:

| Pipeline | Runs |
|---|---|
| `check` | Every `check` command at once; a line per tool, the log of each that failed and a summary line (`CHECK_VERBOSE=1` prints every log) |
| `ci` | Every `ci` command one after another, stopping at the first failure |
| `pre-commit` | `check`, skipped when no watched path changed since its last pass |
| `pre-push` | The `pre-push` commands one after another, same stamp rule |
| `doctor` | Fails when the project leaves the shared hooks, plugins, tool configurations or layout |

`check` and `ci` run `doctor` first, whatever the project configures, so a repository that drops
the shared hooks or weakens a shared tool fails its own checks. `pre-commit` and `pre-push`
fingerprint the watched paths with git, so outside a git work tree they exit 2 and run nothing.

`doctor` reads files only, starts no tool, and prints every problem at once, one line each with its
fix. There is no opt-out: a difference every repository may need belongs in the rules here. It
requires:

- **Hooks:** `extra.captainhook.config` naming the package's `captainhook.json`, no
  `captainhook.json` of the project's own, and `captainhook/plugin-composer` and
  `ergebnis/composer-normalize` allowed.
- **Plugins:** `bluenostrum/plugin-captainhook` and `bluenostrum/plugin-dependency-analyser` in
  `require-dev` on a released version (not `*` or `dev-…`); with PHP code also `plugin-infection`,
  `plugin-phpcs`, `plugin-phpstan` and `plugin-rector`. A plugin does not require itself, and none
  sits in `require`.
- **Pipelines:** `check`, and `ci` when the project sets it, each run `composer audit`,
  `composer validate --strict`, `composer normalize --dry-run`, `composer lint` and
  `composer deps`, and with PHP code `composer phpcs`, `rector`, `phpstan`, `psalm` and `phpunit`;
  more commands are fine. `pre-push` runs `"$BLUENOSTRUM_DEV" check`, directly or from a script
  of the project's own (such as one that starts a database first).
- **Scripts:** every `composer <name>` in the resolved `check`, `ci` and `pre-push` names a script
  in `scripts`; `audit`, `validate` and `normalize` are Composer's own.
- **Stability:** `minimum-stability` absent or `stable`.
- **Dependencies:** a `deps` script that runs `composer-dependency-analyser` with
  `--config=vendor/bluenostrum/plugin-dependency-analyser/composer-dependency-analyser.php`, without
  `--composer-json`, `--disable-ext-analysis` or any `--ignore-…` option, in the script or from a
  pipeline command; and no `composer-dependency-analyser.php` at the root. The ignores the analyser
  needs go under `extra.bluenostrum.dependency-analyser.ignore` in `composer.json`, where
  plugin-dependency-analyser refuses those that would weaken the analysis.
- **Layout:** every root directory holding a file git does not ignore is one of `bin/`, `config/`,
  `docs/`, `public/`, `resources/`, `src/` and `tests/`, dot directories aside. Anything else
  (Docker files, migrations, fixtures) goes under `resources/` or `tests/`.

A project has PHP code when a `*.php` file sits under `src/` or an `autoload` (not
`autoload-dev`) path. Then `doctor` also requires mutation testing, every tool on its shared
configuration, and none of them weakened. Ignoring, skipping and excluding stay allowed for the
paths that need it; a sniff, rule or issue may be scoped away from tests, but nothing may cover all
of `src/`, and nothing but a single sniff, rule or issue may cover all of `tests/`.

| Where | Must | Must not |
|---|---|---|
| `composer.json` | run `composer infection` in `ci`, with an `infection` script that starts with `Composer\\Config::disableProcessTimeout` and passes `--configuration=vendor/bluenostrum/plugin-infection/infection.json`; give each tool script its tool, and `rector` `--dry-run` | pass a tool, in its script or from a pipeline command, a path (any word that is no option, no value of an option, no subcommand such as `analyse` or `process`, and no shell expansion such as `${VAR:+--option}`), which narrows the run to it, or an option that narrows it: phpcs `--standard`, `--sniffs`, `--exclude`, `--ignore`, `--filter`, `--extensions`, `--severity`, `--error-severity`, `--warning-severity`, `--runtime-set`, `-n`, `-l`; phpstan `--level`/`-l`, `--generate-baseline`/`-b`; psalm `--error-level` and the baseline options; rector `--only`; phpunit `--no-configuration`, `--group`, `--exclude-group`, `--filter`, `--exclude-filter`, `--covers`, `--uses`, `--test-suffix`, `--exclude-testsuite`; infection `--min-msi`, `--min-covered-msi`, `--mutators`, `--filter`, `--ignore-msi-with-no-mutations`, `--git-diff-*`; or point a tool at another configuration than the one below |
| The root | — | hold `phpunit.xml`, `phpcs.xml`, `.phpcs.xml` or `.phpcs.xml.dist`, which the tools read before the files below |
| `phpcs.xml.dist` | hold `<rule ref="Bluenostrum"/>`, with plugin-phpcs 1.13.0 or later installed (plugin-phpcs itself aside) | exclude `Bluenostrum.Configuration.ConfigurationGuard`, `Bluenostrum.Configuration` or `Bluenostrum` with `<exclude name>` in any rule, which leaves out the guard below, or set `<arg name="standard">`, which replaces the standards it checks |
| `phpstan.neon` | reach plugin-phpstan's `extension.neon` through its includes, directly or through `bluenostrum/framework`'s or the project's own `extension.neon` (plugin-phpstan its own), with plugin-phpstan 1.32.0 or later installed | replace `services` with `services!:` in any file it includes, which unregisters the rule below |
| `rector.php` | hold only `use` statements and return `Preset::for(__DIR__)` followed only by method calls, with `Bluenostrum\Rector\Preset` imported or named in full, read as PHP tokens so comments and strings do not count, with plugin-rector 1.3.0 or later installed | call `withBootstrapFiles()` on the preset, which replaces the bootstrap file that runs the guard below |
| `psalm.xml` | set `errorLevel="1"` and list `src` and `tests` under `<projectFiles>` | set `errorBaseline`, ignore all of `src/` or `tests/` under `<ignoreFiles>`, or suppress an issue (`suppress` or `info`) everywhere or for all of `src/` |
| `phpunit.xml.dist` | set `requireCoverageMetadata`, `beStrictAboutChangesToGlobalState`, `beStrictAboutOutputDuringTests`, `failOnDeprecation`, `failOnNotice`, `failOnPhpunitDeprecation`, `failOnPhpunitNotice`, `failOnPhpunitWarning`, `failOnRisky` and `failOnWarning` to `true`, and `executionOrder="random"` | — |

What `phpcs.xml.dist`, `phpstan.neon` and `rector.php` set is not `doctor`'s to check:
plugin-phpcs's and plugin-rector's `ConfigurationGuard` stop PHP_CodeSniffer and Rector, and
plugin-phpstan's `NoWeakenedConfigurationRule` fails PHPStan, unignorably, when the configuration the
tool runs with is weaker than the shared one, however that is spelled. `doctor` only makes sure each
is installed and loaded, reading the installed versions, so it needs `composer install` first, as
every pipeline does. What the command line adds, options and paths, is `doctor`'s to refuse in the
scripts and pipelines; a scoped run by hand stays possible.

People, agents and CI call `vendor/bin/bluenostrum-dev` directly; a repository keeps no
`bin/` scripts of its own for the pipelines. A fresh checkout or worktree runs `composer install`,
which installs the hooks too, then `vendor/bin/bluenostrum-dev check`.

## Configuration

Under `extra.bluenostrum.captainhook`; every key is optional:

| Key | Holds | Default |
|---|---|---|
| `check` | Commands, run in parallel | `composer audit`, `validate --strict`, `normalize --dry-run`, `lint`, `deps`, `phpcs`, `rector`, `phpstan`, `psalm`, `phpunit` |
| `ci` | Commands, run in order | `check`'s |
| `pre-push` | Commands, run in order under the stamp | `"$BLUENOSTRUM_DEV" check` |
| `watch` | Paths the stamps fingerprint, besides the defaults | none |

A command is one line run by `bash -c`, so it may expand variables:
`composer phpunit -- ${DATABASE_POSTGRESQL_URL:+--fail-on-skipped}` passes the flag only when the
variable is set. `BLUENOSTRUM_DEV` names the `bluenostrum-dev` script, for a command that calls a
pipeline back. A step that needs setup and teardown around others, such as a database container
started with a `trap`, belongs in a script of the repository's own that `pre-push` names.

The stamps fingerprint every `autoload` and `autoload-dev` directory, `bin/`, `composer.json`,
`composer.lock` and the tool configurations (`phpstan.neon`, `psalm.xml`, `rector.php`,
`phpunit.xml.dist`, `phpcs.xml.dist`, `infection.json.dist`, `composer-dependency-analyser.php`,
`extension.neon`), then the `watch` paths; each only when it exists and git does not ignore it.

```json
"extra": {
    "bluenostrum": {
        "captainhook": {
            "check": [
                "composer audit",
                "composer validate --strict",
                "composer normalize --dry-run",
                "composer lint",
                "composer deps",
                "composer phpcs",
                "composer rector",
                "composer phpstan",
                "composer psalm",
                "composer phpunit",
                "vendor/bin/bluenostrum container:lint"
            ],
            "pre-push": [
                "\"$BLUENOSTRUM_DEV\" check",
                "composer migrations",
                "composer phpunit-integration"
            ],
            "watch": ["config/", "migrations/", "public/", "resources/"]
        }
    }
}
```

The settings lived under `extra.bluenostrum-dev` up to 1.3; a project that still sets that key
fails every pipeline until it moves them. Each bluenostrum package reads its own key under
`extra.bluenostrum`, such as `dependency-analyser` for `bluenostrum/plugin-dependency-analyser`.
