# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Releases up to 1.3.0 are not recorded here; their tags and commits on GitHub describe them.

## [Unreleased]

### Changed

- Requires `bluenostrum/plugin-composer` `^2.0.1`, and the repository develops against the other bluenostrum plugins' latest releases.

## [3.0.1] - 2026-12-27

### Changed

- Requires `bluenostrum/plugin-composer` `^2.0.0`, and the repository develops against the other bluenostrum plugins' public releases.

### Security

- Requires PHP 8.6.1 (`^8.6.1`), up from `^8.6`, so the package no longer installs on PHP 8.6.0, whose security vulnerabilities 8.6.1 fixes.

## [3.0.0] - 2026-12-17

### Added

- The package metadata names its homepage, issue tracker, source and security policy, and keywords for Packagist search.

### Changed

- Released publicly on Packagist under the MIT licence; it was proprietary.
- Every dependency installs from Packagist: the bluenostrum.com Composer repository is gone, and CI needs no private access token.
- Requires `bluenostrum/plugin-composer` `^1.2.1 || ^2.0`: 2.0.0 is the same code as 1.2.1, released under the MIT licence.
- `doctor` accepts a `bluenostrum/plugin-*` package requiring a sibling plugin it runs in `require`, on a released version, instead of `require-dev`, as `bluenostrum/plugin-infection` requires `bluenostrum/plugin-phpunit`. Any other project keeps every plugin in `require-dev`.

## [2.4.1] - 2026-12-11

### Changed

- Requires `bluenostrum/plugin-composer` `^1.2.0`, up from `^1.1.0`.
- In development, the package requires the bluenostrum plugins' PHP 8.6 releases
  (`plugin-dependency-analyser` `^2.3.0`, `plugin-infection` `^2.1.0`, `plugin-phpcs` `^2.2.0`,
  `plugin-phpstan` `^2.6.0`, `plugin-phpunit` `^1.3.0`, `plugin-rector` `^2.3.1`),
  `composer/xdebug-handler` `^3.1.0`, `symfony/console` `^8.2.1` and `symfony/process` `^8.2.1`.
- `doctor` finds the scripts shadowing a plugin's command by key intersection; its messages are
  unchanged.
- CI runs on `actions/checkout` v7 and `actions/cache` v6.

### Security

- The package requires `composer/composer` `^2.11.4` in development, up from `^2.11.2`, for
  GHSA-9hpw-685q-356f and GHSA-374h-4mh9-7rpm.

## [2.4.0] - 2026-11-20

### Changed

- Requires PHP 8.6 (`^8.6`), up from 8.5.12; CI runs on 8.6.

## [2.3.1] - 2026-11-12

### Changed

- The package requires `bluenostrum/plugin-phpunit` `^1.2` in development, so `composer ci` here
  fails unless the tests cover every line of `src/` and `bin/hook-block-self-credit`; they do.
- `bin/hook-block-self-credit` is a PHP script running `Bluenostrum\CaptainHook\SelfCredit`, in
  place of a bash script calling `grep`: the same patterns, matched within a line and regardless of
  case, the same messages and exit 2 on a block or a missing file. Run without a file, it fails with
  a usage error.
- `verify`'s report and the stamps' messages go through Composer's IO, and the report is coloured
  when Composer's output is decorated (`--ansi`, `--no-ansi`, `NO_COLOR`), in place of when stdout
  is a terminal and `NO_COLOR` is unset or empty.
- `ci`, `pre-push`, `fix` and `lint` run their steps through Composer's process executor, on the
  terminal when there is one, still without a time limit: Composer's `process-timeout` does not
  apply. Each command takes an optional `ProcessExecutor`, so a test runs it in process and reads
  what its steps print. The package's tests run every command in process, since coverage follows
  no child process.
- `doctor` and the pipelines still stop on a directory they cannot read under `src/` or an
  `autoload` path, now with PHP's `UnexpectedValueException` naming it rather than Composer's error
  from the warning `scandir()` raised.

## [2.3.0] - 2026-11-05

### Added

- `doctor` refuses a `config.vendor-dir` other than `vendor`, with the fix: every tool plugin
  reads the dependencies from `vendor/`, so a project that moves the directory is no longer
  accepted.

### Changed

- The package requires `bluenostrum/plugin-composer` and refuses malformed settings with its
  `Bluenostrum\Composer\InvalidSettings`, the one exception every tool plugin throws, in place of
  its own `Bluenostrum\CaptainHook\InvalidSettings`, which is removed. Every message stays as it
  was.
- `composer.json` and a plugin's declaration are read through `bluenostrum/plugin-composer`'s
  `Values`, which needs `^1.1`, in place of the package's own copies; nothing read changes.
- The stamp asks git which watched paths it ignores in one `git check-ignore --stdin -z` call,
  in place of one call per path.
- `verify` keeps the last 256 KiB of each command's output for its report, not the whole output,
  so a command printing without end no longer grows the memory of the run.

### Fixed

- The stamp removes its scratch index under `var/` when a git call throws, not only when it
  returns.
- `verify` stops the commands still running when its parallel run throws, rather than leave them
  behind.
- `verify` runs each command of its parallel run in a process group of its own and stops the
  whole group, TERM then KILL after 10 seconds, so what a command started, a tool behind
  `composer` or a background job of a shell line, no longer outlives it. The group comes from
  `setsid`, or from Perl where `setsid` is missing, as on macOS.
- Ctrl-C, TERM or HUP during `verify` stop its commands again, now that they run outside the
  terminal's process group: with `pcntl`, `verify` takes the signal, sends TERM to every command's
  group at once and KILL on a second signal, stops them as on a failure, puts back the handlers
  it found and exits with 128 plus the signal's number, where it used to die and leave every
  command running. Without `pcntl` the commands stay in Composer's process group, where Ctrl-C
  reaches them, and a failed run stops each command alone, as before the group stop. A failed run
  also stops its commands all at once, in 10 seconds at most, not 10 seconds each.

## [2.2.1] - 2026-11-04

### Fixed

- The package no longer installs `vendor/bin/bluenostrum-dev` into a project, where it failed on
  a missing autoloader: the script runs this repository's own commands and tests only, and a
  project runs `composer verify` and the other commands. It is left out of the package archive.

## [2.2.0] - 2026-11-04

### Changed

- `doctor` requires `bluenostrum/plugin-psalm` in `require-dev` of every repository with PHP code,
  as it does the other tool plugins: it is no longer optional, since no repository stays on
  Psalm 6, and a `psalm.xml` of the repository's own is refused wherever it is installed.

## [2.1.0] - 2026-11-04

### Added

- `doctor` accepts `extra.bluenostrum.exclude`, the paths the tool plugins share as no code to
  check, whatever is installed; the tool plugins validate it.

## [2.0.1] - 2026-11-04

### Fixed

- `doctor` names a root directory whose name holds non-ASCII characters as it is named, `café/`,
  where it gave the quoted, escaped spelling git prints for such paths: it reads `git ls-files -z`.

## [2.0.0] - 2026-11-04

### Changed

- The package is a Composer plugin providing the pipelines as commands: `composer verify`, `ci`, `pre-commit`, `pre-push` and `doctor`, and the tool commands `lint` and `fix`. The hooks run `composer pre-commit` and `composer pre-push`; `vendor/bin/bluenostrum-dev` and the bash pipelines are gone, and a repository deletes the scripts the commands replace. The pipeline is `verify`, not `check`: Composer resolves a command name against its own commands before it loads any plugin, and `check` abbreviates its `check-platform-reqs`, so a plugin command of that name could never run.
- The pipelines are built from what is installed rather than configured: `verify` runs Composer's checks, the package's `lint`, and the commands each installed bluenostrum plugin declares under `extra.bluenostrum.plugin` of its own composer.json (`deps`, `phpcs`, `rector`, `phpstan`, `psalm`, `phpunit`); `ci` adds the commands declared for ci alone (`infection`) last. `extra.bluenostrum.captainhook.verify` and `ci` add to the pipelines and no longer replace them; `pre-push` keeps its list, running `composer verify` by default.
- `doctor` no longer parses scripts, command lines or the tool configurations, which the plugins own and validate themselves. It requires instead that no script shadows a command a plugin provides, that every key under `extra.bluenostrum` is one an installed plugin reads, that no addition repeats what the pipeline runs, that no tool configuration an installed plugin owns sits at the root (`phpcs.xml.dist`, `phpstan.neon`, `psalm.xml` and the PHPUnit files among them: `bluenostrum/plugin-phpcs`, `bluenostrum/plugin-phpstan`, `bluenostrum/plugin-psalm` and `bluenostrum/plugin-phpunit` write theirs under `var/`), and that `php-parallel-lint/php-parallel-lint` is required for development. The rules on the hooks, the plugins, `minimum-stability` and the layout stay.
- Psalm belongs to `bluenostrum/plugin-psalm`, which provides `composer psalm` on the configuration it writes under `var/` from `extra.bluenostrum.psalm`: the package's `psalm` command and the `psalm.xml` rules are gone. The plugin targets Psalm 7, so `doctor` requires neither it nor `vimeo/psalm`: a repository on Psalm 7 installs it, and `doctor` then refuses a root `psalm.xml` or `psalm.xml.dist`; one still on Psalm 6 keeps its `psalm.xml` and runs Psalm through a `psalm` script of its own, added to `verify`.
- PHPUnit belongs to `bluenostrum/plugin-phpunit`, which provides `composer phpunit` and `composer coverage` on the configuration it writes under `var/` from `extra.bluenostrum.phpunit`, `testsuite` included: the package's `phpunit` and `coverage` commands and the `phpunit.xml.dist` rules are gone. With PHP code `doctor` requires `bluenostrum/plugin-phpunit` instead of `phpunit/phpunit`, and refuses a root `phpunit.xml`, `phpunit.xml.dist` or `phpunit.dist.xml`.
- `doctor` reads `config.allow-plugins` as Composer does: `true` allows every plugin, and in a map the first key matching a plugin decides, a pattern such as `bluenostrum/plugin-*` included, so one line allows every bluenostrum plugin.
- Composer provides `symfony/console` and `symfony/process` to the plugin; `composer/composer` is a dev requirement for the analysis and the tests, and `ext-tokenizer`, `ext-dom` and `ext-libxml` are no requirements any more, since `doctor` no longer reads XML.
- The repository itself takes the other tools from the sibling plugins at 2.0, as its consumers do: the scripts, the `verify` and `ci` additions and the hand-written `phpcs.xml.dist`, `phpstan.neon` and `rector.php` are gone.

## [1.5.0] - 2026-11-03

### Added

- The package requires `ergebnis/composer-normalize`, which `check` and `ci` run as
  `composer normalize --dry-run`, so a repository drops its own requirement on it.
- `doctor` requires `config.allow-plugins` to allow `ergebnis/composer-normalize`, without which
  `composer normalize` is no command.

## [1.4.0] - 2026-11-03

### Added

- `doctor` enforces the shared quality standard, so `check` and `ci` fail a repository that leaves
  it:
  - `bluenostrum/plugin-captainhook` in `require-dev` on a released version.
  - `check` and `ci` running Composer's checks, `lint` and `deps`, and `pre-push` running `check`.
  - A script for every `composer <name>` the pipelines run.
  - `minimum-stability` absent or `stable`.
  - `bluenostrum/plugin-dependency-analyser` in `require-dev`, and a `deps` script that runs
    composer-dependency-analyser on its configuration, with no option that ignores a kind of error
    everywhere; no `composer-dependency-analyser.php` at the root, since the ignores go in
    `composer.json`, where the plugin checks them.

  A repository with PHP code under `src/` or an `autoload` path also needs:
  - The infection, phpcs, phpstan and rector plugins.
  - Every tool in `check` and `ci`, and `composer infection` in `ci`.
  - Tool scripts, and the pipeline commands that run them, without options or paths that narrow them.
  - No local `phpunit.xml` or `phpcs.xml` overriding the checked files.
  - Unweakened `psalm.xml` and `phpunit.xml.dist`.
  - A `phpcs.xml.dist` that runs plugin-phpcs's `ConfigurationGuard`, at plugin-phpcs 1.13.0 or later:
    it applies `Bluenostrum`, excludes neither the guard, its category nor the standard, and sets no
    `<arg name="standard">`. The guard checks what the PHP_CodeSniffer configuration holds, inside
    PHP_CodeSniffer.
  - A `phpstan.neon` that loads plugin-phpstan's `NoWeakenedConfigurationRule`, at plugin-phpstan
    1.32.0 or later: it reaches the shared `extension.neon` and never replaces `services` with `services!:`.
    The rule checks what the PHPStan configuration holds, inside PHPStan.
  - A `rector.php` that runs plugin-rector's `ConfigurationGuard`, at plugin-rector 1.3.0 or later:
    read as PHP tokens, it returns `Preset::for(__DIR__)` and never calls `withBootstrapFiles()` on it.
    The guard checks what the Rector configuration holds, inside Rector.

  Skips, ignores and excludes stay allowed for the paths that need them. See the README for each
  rule.

### Changed

- The pipeline settings move from `extra.bluenostrum-dev` to `extra.bluenostrum.captainhook`,
  beside the other bluenostrum packages' settings. A project that still sets
  `extra.bluenostrum-dev` fails every pipeline with the fix, rather than run on the defaults.

- `doctor` moves to `src/doctor.php`, which `src/config.php` requires.
- The package requires `ext-dom`, `ext-libxml` and `ext-tokenizer`, which `doctor` reads the XML
  and PHP configurations with.

[Unreleased]: https://github.com/bluenostrum/plugin-captainhook/compare/3.0.1...HEAD
[3.0.1]: https://github.com/bluenostrum/plugin-captainhook/compare/3.0.0...3.0.1
[3.0.0]: https://github.com/bluenostrum/plugin-captainhook/compare/2.4.1...3.0.0
[2.4.1]: https://github.com/bluenostrum/plugin-captainhook/compare/2.4.0...2.4.1
[2.4.0]: https://github.com/bluenostrum/plugin-captainhook/compare/2.3.1...2.4.0
[2.3.1]: https://github.com/bluenostrum/plugin-captainhook/compare/2.3.0...2.3.1
[2.3.0]: https://github.com/bluenostrum/plugin-captainhook/compare/2.2.1...2.3.0
[2.2.1]: https://github.com/bluenostrum/plugin-captainhook/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/bluenostrum/plugin-captainhook/compare/2.1.0...2.2.0
[2.1.0]: https://github.com/bluenostrum/plugin-captainhook/compare/2.0.1...2.1.0
[2.0.1]: https://github.com/bluenostrum/plugin-captainhook/compare/2.0.0...2.0.1
[2.0.0]: https://github.com/bluenostrum/plugin-captainhook/compare/1.5.0...2.0.0
[1.5.0]: https://github.com/bluenostrum/plugin-captainhook/compare/1.4.0...1.5.0
[1.4.0]: https://github.com/bluenostrum/plugin-captainhook/compare/1.3.0...1.4.0
