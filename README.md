# bluenostrum/plugin-captainhook

Git hooks and the `verify`, `ci`, `pre-commit` and `pre-push` pipelines for a PHP project, as
Composer commands. A repository requires the package, points CaptainHook at its hook
configuration, and declares in `composer.json` only what its pipelines run besides the shared
commands.

## Before you adopt it

The package is published under the MIT licence. It ties the other bluenostrum plugins together
and is the strictest of them:

- `doctor`, which `verify` and `ci` run first, has no opt-out. Where the project has PHP code it
  requires every bluenostrum tool plugin (`plugin-dependency-analyser`, `plugin-infection`,
  `plugin-phpcs`, `plugin-phpstan`, `plugin-phpunit`, `plugin-psalm` and `plugin-rector`), no tool
  configuration of the project's own at the root, and a root holding only `bin/`, `config/`,
  `docs/`, `public/`, `resources/`, `src/` and `tests/` besides dot directories ([Doctor](#doctor)).
- The `commit-msg` hook requires Conventional Commits, with a fixed list of types, and refuses a
  message crediting an AI assistant.
- To adopt one tool standard without the rest, require that tool's plugin alone: each works
  without this package.
- It needs PHP 8.6.1 and Composer 2.6 or later.

## Installation

```bash
composer require --dev bluenostrum/plugin-captainhook
```

It brings CaptainHook, its Composer plugin, the conventional-commit validator and
`ergebnis/composer-normalize`, which the pipelines run as `composer normalize`, with it; the
repository drops its own requirements on them. Allow the plugins, every bluenostrum one through a
single pattern, and point CaptainHook at the package's hook configuration, then delete the repository's own `captainhook.json` and the scripts
the commands replace:

```json
"config": {
    "allow-plugins": {
        "bluenostrum/plugin-*": true,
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
| `fix` | `composer rector --fix`, then `composer phpcs --fix`, for the plugins installed |

Each command owns its whole command line: a project passes nothing to it, so nothing narrows a
run. The tool commands of the other plugins (`phpcs`, `rector`, `phpstan`, `psalm`, `phpunit`,
`coverage`, `deps`, `infection`) come from those plugins, and each reads the project's settings from its own key under
`extra.bluenostrum` in `composer.json`. They also share `extra.bluenostrum.exclude`, the paths that are no code to
check, such as fixtures or generated files, each group with its reason: every tool plugin leaves them out.

## Pipelines

`verify` runs, at once:

1. `composer audit`, `composer validate --strict` and `composer normalize --dry-run`;
2. `composer lint`;
3. the commands the installed bluenostrum plugins declare for `verify` (`deps`, `phpcs`, `rector`,
   `phpstan`, `psalm`, `phpunit`), as `composer <command>`;
4. the project's `verify` additions.

`ci` runs `verify`'s commands one after another, then the project's `ci` additions, then the commands
the plugins declare for `ci` alone (`infection`), mutation testing last. `pre-push` runs the
project's `pre-push` commands, or `verify`. `pre-commit` and `pre-push` fingerprint the watched
paths with git, so outside a git work tree, or with a watched file git cannot read, they exit 2
and run nothing.

A command run one after another prints straight through, on the terminal when there is one, with
no time limit: Composer's `process-timeout` does not apply. `verify`'s report is coloured when
Composer's output is, as `--ansi`, `--no-ansi` and `NO_COLOR` decide.

Where PHP has the `pcntl` extension, `verify` starts each command in a session of its own, through
`setsid` or, where it is missing as on macOS, Perl's, so without a terminal; when the run fails to
finish it stops each whole session, what the command started with it, TERM first and KILL 10 seconds
later. Since Ctrl-C then reaches only Composer, `verify` takes INT, TERM and HUP itself while it
runs: it sends TERM to every session at once, KILL on a second signal, stops them as above, and
exits with 128 plus the signal's number (130 for Ctrl-C), with Composer's own handlers back in
place. Without `pcntl`, as in the official Docker PHP images, the commands run in Composer's process
group, so Ctrl-C reaches them from the terminal as it reaches Composer, but when the run fails to
finish only each command is stopped, not what it started.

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

The test suite `composer phpunit` and `composer infection` run, and the rest of the PHPUnit
settings, live under `extra.bluenostrum.phpunit`, which `bluenostrum/plugin-phpunit` documents.

The stamps fingerprint every `autoload` and `autoload-dev` directory, `bin/`, `composer.json`,
`composer.lock` and `extension.neon`, then the `watch` paths;
each only when it exists and git does not ignore it.

```json
"extra": {
    "bluenostrum": {
        "captainhook": {
            "verify": ["vendor/bin/bluenostrum container:lint"],
            "ci": ["composer migrations", "composer phpunit-integration"],
            "pre-push": ["composer verify", "bin/integration"],
            "watch": ["config/", "public/", "resources/"]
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
  `config.allow-plugins`, read as Composer reads it: `true` allows every plugin, and in a map the
  first key matching the plugin decides, a pattern such as `bluenostrum/plugin-*` included.
- **Plugins:** `bluenostrum/plugin-captainhook` and `bluenostrum/plugin-dependency-analyser` in
  `require-dev` on a released version (not `*` or `dev-…`); with PHP code also `plugin-infection`,
  `plugin-phpcs`, `plugin-phpstan`, `plugin-phpunit`, `plugin-psalm` and `plugin-rector`. A plugin
  does not require itself, and none sits in `require`, except in a `bluenostrum/plugin-*` package
  that runs a sibling plugin, which may require it there on a released version instead: what a
  plugin requires is a development tool of the projects installing it.
  `php-parallel-lint/php-parallel-lint`, which `lint` runs, in `require-dev`.
- **Stability:** `minimum-stability` absent or `stable`.
- **Vendor directory:** `config.vendor-dir` absent or `vendor`.
- **Commands:** no script named as a command the package or an installed plugin provides, which
  Composer would skip; every key under `extra.bluenostrum` one the package or an installed plugin
  reads, or the shared `exclude`, which the tool plugins validate; no `verify` or `ci` addition naming a command the pipeline runs already; `pre-push` running
  `composer verify`.
- **Files:** none of the tool configurations an installed plugin owns at the root (`rector.php`,
  `infection.json`, `infection.json.dist`, `composer-dependency-analyser.php`, `phpcs.xml.dist`,
  `.phpcs.xml`, `phpcs.xml`, `.phpcs.xml.dist`, `phpstan.neon`, `phpstan.neon.dist`,
  `phpstan.dist.neon`, `psalm.xml`, `psalm.xml.dist`, `phpunit.xml`, `phpunit.xml.dist` and
  `phpunit.dist.xml`: the plugins run the files they ship or write under `var/`); a plugin may
  hold the file it ships.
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
            "ci": []
        }
    }
}
```

| Key | Holds |
|---|---|
| `settings` | The key under `extra.bluenostrum` the plugin reads; by default the word its name ends in |
| `verify` | The commands it provides, which `verify` and `ci` run |
| `ci` | The commands it provides, which only `ci` runs, after `verify`'s |

The package reads the declarations from the installed packages, so a plugin that declares nothing
provides no command and reads only its conventional key.

A fresh checkout or worktree runs `composer install`, which installs the hooks too, then
`composer verify`.
