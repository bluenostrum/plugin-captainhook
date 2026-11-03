# bluenostrum/plugin-captainhook

The git hooks and the `verify`, `ci`, `pre-commit` and `pre-push` pipelines every bluenostrum PHP
repository shares, as Composer commands. A repository requires the package, points CaptainHook at
its hook configuration, and declares in `composer.json` only what its pipelines run besides the
shared commands.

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
repository drops its own requirements on them. Allow the three plugins and point CaptainHook at the
package's hook configuration, then delete the repository's own `captainhook.json` and the scripts
the commands replace:

```json
"config": {
    "allow-plugins": {
        "bluenostrum/plugin-captainhook": true,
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
| `pre-commit` | `composer pre-commit` |
| `pre-push` | `composer pre-push` |

## Commands

Every command runs from the project root, as `composer <command>`:

| Command | Runs |
|---|---|
| `verify` | `doctor`, then every `verify` command at once; a line per tool, the log of each that failed and a summary line (`VERIFY_VERBOSE=1` prints every log) |
| `ci` | `doctor`, then every `ci` command one after another, stopping at the first failure |
| `pre-commit` | `verify`, skipped when no watched path changed since its last pass |
| `pre-push` | The `pre-push` commands one after another, or `verify`, same stamp rule |
| `doctor` | Fails, naming each problem with its fix, when the project leaves the shared hooks, plugins, commands, files or layout |
| `lint` | `parallel-lint` over every autoload path and `bin/`, `config/` and `public/` that exist |
| `psalm` | Psalm on `psalm.xml` |
| `phpunit` | PHPUnit on `phpunit.xml.dist` without coverage, on the test suite `extra.bluenostrum.phpunit.testsuite` names when set; `--fail-on-skipped` fails the run on a skipped test |
| `coverage` | PHPUnit with an HTML report under `var/coverage` |
| `fix` | `composer rector --fix`, then `composer phpcs --fix`, for the plugins installed |

Each command owns its whole command line: a project passes nothing to it, so nothing narrows a
run. The tool commands of the other plugins (`phpcs`, `rector`, `phpstan`, `deps`, `infection`)
come from those plugins, and each reads the project's settings from its own key under
`extra.bluenostrum` in `composer.json`.

## Pipelines

`verify` runs, at once:

1. `composer audit`, `composer validate --strict` and `composer normalize --dry-run`;
2. `composer lint`, and with PHP code `composer psalm` and `composer phpunit`;
3. the commands the installed bluenostrum plugins declare for `verify` (`deps`, `phpcs`, `rector`,
   `phpstan`), as `composer <command>`;
4. the project's `verify` additions.

`ci` runs `verify`'s commands one after another, then the project's `ci` additions, then the commands
the plugins declare for `ci` alone (`infection`), mutation testing last. `pre-push` runs the
project's `pre-push` commands, or `verify`. `pre-commit` and `pre-push` fingerprint the watched
paths with git, so outside a git work tree they exit 2 and run nothing.

A project has PHP code when a `*.php` file sits under `src/` or an `autoload` (not
`autoload-dev`) path.

## Configuration

Under `extra.bluenostrum.captainhook`; every key is optional, and every list adds to the pipeline
rather than replacing it:

| Key | Holds | Default |
|---|---|---|
| `verify` | Commands `verify` runs besides the shared ones, at once with them | none |
| `ci` | Commands `ci` runs after `verify`'s and before the plugins' `ci` commands | none |
| `pre-push` | Commands `pre-push` runs, in order, under its stamp; one of them runs `composer verify`, directly or from a script of the project's own | `composer verify` |
| `watch` | Paths the stamps fingerprint, besides the defaults | none |

A command is one line run by `bash -c`, so it may expand variables. A step that needs setup and
teardown around others, such as a database container started with a `trap`, belongs in a script
of the repository's own that `pre-push` names.

Under `extra.bluenostrum.phpunit`:

| Key | Holds |
|---|---|
| `testsuite` | The test suite `composer phpunit`, `composer coverage` and `composer infection` run, for a project whose other suites need a database |

The stamps fingerprint every `autoload` and `autoload-dev` directory, `bin/`, `composer.json`,
`composer.lock`, `extension.neon`, `phpunit.xml.dist` and `psalm.xml`, then the `watch` paths;
each only when it exists and git does not ignore it.

```json
"extra": {
    "bluenostrum": {
        "captainhook": {
            "verify": ["vendor/bin/bluenostrum container:lint"],
            "ci": ["composer migrations", "composer phpunit-integration"],
            "pre-push": ["composer verify", "bin/integration"],
            "watch": ["config/", "public/", "resources/"]
        },
        "phpunit": {
            "testsuite": "unit"
        }
    }
}
```

## Doctor

`doctor` reads files, asks git which files it tracks, starts no tool, and prints every problem at
once, one line each with its fix. There is no opt-out: a difference every repository may need
belongs in the rules here. It requires:

- **Hooks:** `extra.captainhook.config` naming the package's `captainhook.json`, no
  `captainhook.json` of the project's own, and `captainhook/plugin-composer`,
  `ergebnis/composer-normalize` and every installed bluenostrum plugin allowed in
  `config.allow-plugins`.
- **Plugins:** `bluenostrum/plugin-captainhook` and `bluenostrum/plugin-dependency-analyser` in
  `require-dev` on a released version (not `*` or `dev-…`); with PHP code also `plugin-infection`,
  `plugin-phpcs`, `plugin-phpstan` and `plugin-rector`. A plugin does not require itself, and none
  sits in `require`. `php-parallel-lint/php-parallel-lint` always, `phpunit/phpunit` and
  `vimeo/psalm` with PHP code, in `require-dev`.
- **Stability:** `minimum-stability` absent or `stable`.
- **Commands:** no script named as a command the package or an installed plugin provides, which
  Composer would skip; every key under `extra.bluenostrum` one the package or an installed plugin
  reads; no `verify` or `ci` addition naming a command the pipeline runs already; `pre-push` running
  `composer verify`.
- **Files:** every file an installed plugin generates (`phpcs.xml.dist`, `phpstan.neon`) ignored by
  git and never tracked; none of the tool configurations an installed plugin owns at the root
  (`rector.php`, `infection.json`, `infection.json.dist`, `composer-dependency-analyser.php`, and
  `.phpcs.xml`, `phpcs.xml`, `.phpcs.xml.dist`, `phpstan.neon.dist`, `phpstan.dist.neon`, which
  the tools would read before a generated file), nor `phpunit.xml`, which PHPUnit reads before
  `phpunit.xml.dist`; a plugin may hold the file it ships.
- **Configurations:** with PHP code, `psalm.xml` setting `errorLevel="1"`, listing `src` and
  `tests` under `<projectFiles>`, setting no `errorBaseline`, ignoring neither all of `src/` nor
  all of `tests/`, and suppressing no issue everywhere or for all of `src/`; and `phpunit.xml.dist`
  setting `requireCoverageMetadata`, `beStrictAboutChangesToGlobalState`,
  `beStrictAboutOutputDuringTests`, `failOnDeprecation`, `failOnNotice`, `failOnPhpunitDeprecation`,
  `failOnPhpunitNotice`, `failOnPhpunitWarning`, `failOnRisky` and `failOnWarning` to `true`, and
  `executionOrder="random"`.
- **Layout:** every root directory holding a file git does not ignore is one of `bin/`, `config/`,
  `docs/`, `public/`, `resources/`, `src/` and `tests/`, dot directories aside. Anything else
  (Docker files, migrations, fixtures) goes under `resources/` or `tests/`.

What the other tools run with is not `doctor`'s to verify: each plugin owns its tool's
configuration, reads the project's additions from `composer.json` through a validator that
accepts scoping and additions only, and refuses the rest before the tool runs.

## The plugin contract

A bluenostrum plugin declares itself to the pipelines under `extra.bluenostrum.plugin` of its own
`composer.json`:

```json
"extra": {
    "bluenostrum": {
        "plugin": {
            "settings": "phpstan",
            "verify": ["phpstan"],
            "ci": [],
            "generates": ["phpstan.neon"]
        }
    }
}
```

| Key | Holds |
|---|---|
| `settings` | The key under `extra.bluenostrum` the plugin reads; by default the word its name ends in |
| `verify` | The commands it provides, which `verify` and `ci` run |
| `ci` | The commands it provides, which only `ci` runs, after `verify`'s |
| `generates` | The root files it writes on every run, which `.gitignore` must ignore |

The package reads the declarations from the installed packages, so a plugin that declares nothing
provides no command and reads only its conventional key.

A fresh checkout or worktree runs `composer install`, which installs the hooks too, then
`composer verify`.
