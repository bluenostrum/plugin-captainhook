# AGENTS.md

This file provides guidance to AI coding agents when working with code in this repository.

## Overview

This is the shared hooks package (`bluenostrum/plugin-captainhook`): a Composer plugin providing the `verify`, `ci`, `pre-commit`, `pre-push`, `doctor`, `lint` and `fix` commands to every bluenostrum PHP repository, and the CaptainHook configuration those repositories take their git hooks from. `README.md` documents the consumer side, the configuration under `extra.bluenostrum.captainhook` and the contract a plugin declares under `extra.bluenostrum.plugin`.

## Commands

Composer never loads a root package as a plugin, so this repository runs its own commands through `tests/Composer/run.php <command>`, Composer's application with the commands added. The other tools come as commands from the sibling plugins installed here (`composer phpcs`, `rector`, `phpstan`, `psalm`, `phpunit`, `coverage`, `deps`, `infection`, each with its `--fix` or `--diff` where it has one), reading this repository's additions under `extra.bluenostrum` in `composer.json`; the files those two write on every run go under `var/`. Also `composer audit`, `composer validate --strict`, `composer normalize --dry-run`.

| Command | Runs | Use |
|---|---|---|
| `composer install` | The dependencies, then the git hooks from `captainhook.dev.json` | Fresh checkout or worktree, before any pipeline |
| `tests/Composer/run.php verify` | `doctor`, then every tool in parallel; prints only failed logs and a summary line (`VERIFY_VERBOSE=1` for all) | An answer without a stamp |
| `tests/Composer/run.php pre-commit` | `verify`, skipped when the tree is unchanged since its last pass | Once before committing; the commit hook trusts its stamp |
| `tests/Composer/run.php pre-push` | `verify`, same stamp rule under its own stamp | Push hook |
| `tests/Composer/run.php ci` | Every tool serially, then Infection | CI, on PHP 8.5 (`.github/workflows/test.yml`) |
| `composer phpunit`, `tests/Composer/run.php lint` | One tool | While iterating |

### Validation Loop

`composer phpunit` while iterating, then `tests/Composer/run.php pre-commit` once. Every step passes with zero errors.

## Architecture

- `src/Composer/` — The Composer plugin (`Plugin`, `extra.class` in `composer.json`; the package's type is `composer-plugin`), its `Commands` capability, `Context` (the project in the working directory, its `Settings`, the installed `Plugins`, the `Pipelines` they make, Composer's bin directory and `COMPOSER_BINARY`, which Composer sets to itself and the pipelines call the commands back through) and one command per class on `PipelineCommand`, which builds the context, stops with exit 2 on malformed settings, runs `doctor` for `verify` and `ci`, and runs a tool from the bin directory through `tool()`, failing with the package to require when it is missing. `composer/composer` is a dev requirement for the analysis and the tests: Composer provides its own classes, `symfony/console` and `symfony/process` to a plugin at run time.
- `src/Pipelines.php` — What each pipeline runs: Composer's own checks, the package's `lint` (`OWN`), the commands the installed plugins declare, sorted by `ORDER`, then the project's additions; `ci` adds the project's `ci` commands and the plugins' `ci` commands last; `pre-push` is the project's list or `verify`. `watch()` lists the stamped paths. `automatic()` names the commands an addition may not repeat, and `prePushRunsVerify()` finds `composer verify` in a command or a script of the project's own.
- `src/Plugins.php`, `src/Plugin.php` — The installed bluenostrum plugins (`bluenostrum/plugin-*` in Composer's local repository) with what each declares under `extra.bluenostrum.plugin`: `settings`, `verify`, `ci`, and whether Composer loads it (`composer-plugin`). A plugin declaring nothing provides no command and reads the key its name ends in.
- `src/Settings.php` — The project's `extra.bluenostrum.captainhook` (`verify`, `ci`, `pre-push`, `watch`), refused with every problem at once through `bluenostrum/plugin-composer`'s `InvalidSettings`, the one exception every tool plugin throws; the old `extra.bluenostrum-dev` key stops every command with the fix.
- `src/Runner.php`, `src/Run.php`, `src/Trap.php`, `src/Interrupted.php`, `src/Command.php` — `Command` is one step, a Composer command through `COMPOSER_BINARY` or a shell line through `bash -c`, with its label. `Runner::parallel()` starts every step at once and prints the lines, the failed logs and the summary; `serial()` and `passthrough()` run one after another with the output straight through, on the terminal when there is one. `Run` captures a step's output in order and its duration as the runner collected it; when the run throws, the runner stops every step at once, TERM to all (`terminate()`), then KILL to what is left after `Run::GRACE` (`kill()`). Whether the runner traps signals is decided once, in `Runner::fromEnvironment()`, by pcntl being there, and injected through the constructor. A trapping runner starts each step as the leader of a session of its own, through `setsid` or, where it is missing as on macOS, Perl's, so the stop reaches the whole process group, and holds a `Trap` for the run: its handlers for HUP, INT and TERM only send TERM to every group (`Run::interrupt()`, by the pid recorded at start, never touching the process), KILL on a further signal, and never throw, so they cannot break off Symfony Process mid-call; `check()` between waits and `release()` after the stop, which first puts back the handlers and the async-signals setting it found, throw `Interrupted`, whose code, 128 plus the signal, `PipelineCommand` exits with. Without pcntl the steps run in PHP's process group, where the terminal's Ctrl-C reaches them, and a stop signals each step's own process only.
- `src/Stamp.php` — The stamp of `pre-commit` and `pre-push`: a git tree hash of the watched paths' working-tree content, built in a scratch index, compared with `var/.stamp-<name>` and written after a success. Outside a git work tree it fails with exit 2.
- `src/Doctor.php`, `src/Doctor/` — `doctor`'s checks, one class per concern, each `problems()` returning one line per problem with its fix: `Hooks` (the hook configuration, `captainhook.json`, `allow-plugins`), `Requirements` (the plugins and tools in `require-dev`, `minimum-stability`, `config.vendor-dir`), `Commands` (scripts shadowing commands, unknown `extra.bluenostrum` keys, `exclude`, which the tool plugins share, being known, additions repeating the pipeline, `pre-push` running verify), `Files` (the tool configurations an installed plugin owns, `psalm.xml` and the PHPUnit files among them) and `Layout` (the root directories, from `git ls-files`). The package itself is exempt from the hook rules and may keep scripts named as its own commands.
- `src/Project.php` — The project's `composer.json` as the tools read it: the sections, `extra.bluenostrum`, the autoload paths, whether it has PHP code, and the paths `lint` checks.
- `tests/Composer/run.php` — Composer's application with the package's commands added, restarted without Xdebug as Composer is, setting `COMPOSER_BINARY` to itself; for this repository and the tests.
- `bin/hook-block-self-credit` — The `commit-msg` action that blocks AI self-credit.
- `captainhook.json` — The consumers' hook configuration; the pipelines run as `composer pre-commit` and `composer pre-push`, the commit-msg validator through `vendor/`. CaptainHook resolves `config.bootstrap` against this file's directory, so it is `../../autoload.php`, the project's autoloader, without which the PHAR build cannot load the validator. `captainhook.dev.json` is the same with this repository's own scripts (`tests/Composer/run.php`, `bin/`) and the default bootstrap, for this repository's own hooks.
- `tests/` — PHPUnit tests that run the commands through `tests/Composer/run.php` in a throwaway git repository (`Project`), with `tests/bin/composer` standing in for Composer on the `PATH` and as `COMPOSER_BINARY`: it logs each call to `composer.log` and fails on the commands `FAKE_COMPOSER_FAILS` names, so a pipeline test asserts what would run. `Project::install()` writes `vendor/composer/installed.json` with the plugins a test declares, as libraries or as Composer plugins of this package's class. `Project::merge()` merges maps, replaces lists and removes a key set to null. `DoctorTest` builds the PHP project that passes and asserts each refusal's exact message; `PipelineTest` the pipelines and the stamps; `ToolCommandTest` the tool commands against scripts that log their arguments. Beside them, in-process tests per class (`PluginsTest`, `ProjectTest`, `SettingsTest`, `PipelinesTest`, `CommandTest`, `RunTest`, `tests/Doctor/`, `tests/Composer/`, the commands through an injected Composer) give Infection the coverage a subprocess cannot, and `DoctorTest` checks every doctor run against `Project::doctor()`, the same doctor in-process. `RunTest` runs `Run` and `Runner::parallel()` in-process on runs that throw, a signal sent by a command to the test process among them, with host handlers it installs and checks are back; it keeps every in-process run on a throwing path, since a run that returns prints its report, and checks the handlers after a run that returns through `tests/bin/parallel`, a host process. `PipelineTest` sends INT, TERM and HUP to the PHP running `verify` and checks its exit code and that what a command started is gone. `Stamp`, the report `Runner::parallel()` prints and the passthrough runs write to the process's own output and stay covered end to end only.

## Rules

- A change to the consumers' interface (the `extra` keys, the commands, the hook configuration path, what `doctor` requires, the plugin contract) changes every repository: update `README.md` in the same commit.
- A behaviour of a command gets a test in `tests/` that runs it through `Project`; assert whole outputs, not fragments, where the output is the behaviour.
- `doctor` has no opt-out key. A difference a repository legitimately needs changes the rule here, for every repository; each verify gets a passing and a failing case in `tests/DoctorTest.php`, asserting the exact message. Before a release, run `composer doctor` from the root of each consumer repository.
- `captainhook.json` and `captainhook.dev.json` differ only in their paths and bootstrap; change both together.
- No command takes an argument or option that narrows a run; the configuration and `composer.json` name what runs.

## Commits

Conventional commits, validated by CaptainHook. No self-credit (enforced by `bin/hook-block-self-credit`).

## Development Standards

- PHP 8.5.12+ with strict types
- The `Bluenostrum` coding standard of `bluenostrum/plugin-phpcs`
- PHPStan level max with the shared rules of `bluenostrum/plugin-phpstan`, Psalm level 1
- Rector from `bluenostrum/plugin-rector`'s `Preset`
