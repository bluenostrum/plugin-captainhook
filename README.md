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

It brings CaptainHook, its Composer plugin and the conventional-commit validator with it. Allow the
plugin and point it at the package's hook configuration, then delete the repository's own
`captainhook.json`:

```json
"config": {
    "allow-plugins": {
        "captainhook/plugin-composer": true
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
| `verify` | Fails when the project breaks this package's requirements, or any installed bluenostrum package's `bin/verify` fails |

`check` and `ci` run `verify` first, whatever the project configures, so a repository that drops
the shared hooks, or misuses any bluenostrum package, fails its own checks. `pre-commit` and
`pre-push` fingerprint the watched paths with git, so outside a git work tree they exit 2 and run
nothing.

`verify` requires, for this package, `extra.captainhook.config` to name the package's
`captainhook.json`, no `captainhook.json` of the project's own, `captainhook/plugin-composer`
allowed, and the standard layout: every root directory holding a file git does not ignore is one
of `bin/`, `config/`, `docs/`, `public/`, `resources/`, `src/` and `tests/`, dot directories aside.
Anything else (Docker files, migrations, fixtures) goes under `resources/` or `tests/`.

It then runs, with `php` from the project root, the `bin/verify` of every package under
`vendor/bluenostrum/` (the configured `vendor-dir`) that ships one, in name order, and never a
script of another vendor. Each package owns the checks of how a project uses it. A `bin/verify`:

- checks only its own package's configuration and use, without running the tool's full analysis;
- prints one line per problem on stderr, naming the package, the problem and the fix;
- exits 0 when the project is fine and 1 otherwise;
- is plain PHP with no Composer dependencies, and is not listed in `composer.json`'s `bin`, where
  every package's `verify` would collide in `vendor/bin`.

Every verifier runs even after one fails, so a single `verify` reports every problem.

People, agents and CI call `vendor/bin/bluenostrum-dev` directly; a repository keeps no
`bin/` scripts of its own for the pipelines. A fresh checkout or worktree runs `composer install`,
which installs the hooks too, then `vendor/bin/bluenostrum-dev check`.

## Configuration

Under `extra.bluenostrum-dev`; every key is optional:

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
    "bluenostrum-dev": {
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
```
