# AGENTS.md

This file provides guidance to AI coding agents when working with code in this repository.

## Overview

This is the shared hooks package (`bluenostrum/plugin-captainhook`): the CaptainHook configuration every bluenostrum PHP repository takes its git hooks from, and `bin/bluenostrum-dev`, which runs the `check`, `ci`, `pre-commit` and `pre-push` pipelines each repository configures under `extra.bluenostrum-dev` in its `composer.json`. `README.md` documents the consumer side.

## Commands

A composer script runs one tool: `lint` (`bash -n` on the scripts, `php -l` on `src/config.php`), `deps` (configured in `composer-dependency-analyser.php`) and `phpunit`. Also `composer audit`, `composer validate --strict`, `composer normalize --dry-run`.

This repository runs its own pipelines straight from `bin/`, configured in its own `composer.json`:

| Pipeline | Runs | Use |
|---|---|---|
| `bin/bluenostrum-dev check` | Every tool in parallel; prints only failed logs and a summary line (`CHECK_VERBOSE=1` for all) | An answer without a stamp |
| `bin/bluenostrum-dev pre-commit` | `check`, skipped when the tree is unchanged since its last pass | Once before committing; the commit hook trusts its stamp |
| `bin/bluenostrum-dev pre-push` | `check`, same stamp rule under its own stamp | Push hook |
| `bin/bluenostrum-dev ci` | Every tool serially | CI, on PHP 8.5 (`.github/workflows/test.yml`) |

### Validation Loop

`composer phpunit` while iterating, then `bin/bluenostrum-dev pre-commit` once. Every step passes with zero errors.

## Architecture

- `bin/bluenostrum-dev` — The entry point, a Composer `bin`. It exports its own path as `BLUENOSTRUM_DEV`, validates the whole configuration before any tool runs, runs `doctor` before `check` and `ci`, and dispatches.
- `src/pipeline.sh` — `paint`, `run_parallel`, `run_serial` and `run_once`, sourced. `run_once` is the stamp: a git tree hash of the watched paths' working-tree content.
- `src/config.php` — Reads `extra.bluenostrum-dev` from the project's `composer.json` (the working directory) and prints one entry per line; `doctor` prints the problems on stderr, one line each with its fix. Plain PHP with no dependencies, since it runs inside every consumer. `doctor` is `problems()` plus one small `*Problems()` function per check: the hooks, the plugins in `require-dev`, the scripts the pipelines name, `minimum-stability`, the dependency analyser, the layout, and — only when `hasPhpCode()` finds a `*.php` under an `autoload` directory — mutation testing in `ci` and the tool configurations (`phpcs.xml.dist`, `phpstan.neon` and a local `extension.neon`, `rector.php`, `psalm.xml`, `phpunit.xml.dist`), read as text, JSON, XML (DOM) or NEON (`neon()`, an indentation reader just deep enough for `includes` and `parameters`). It never starts a tool and stays well under a second.
- `bin/hook-block-self-credit` — The `commit-msg` action that blocks AI self-credit.
- `captainhook.json` — The consumers' hook configuration; every action goes through `vendor/`. CaptainHook resolves `config.bootstrap` against this file's directory, so it is `../../autoload.php`, the project's autoloader, without which the PHAR build cannot load the commit-msg validator. `captainhook.dev.json` is the same with `bin/` paths and the default bootstrap, for this repository's own hooks; `doctor` exempts this package for that reason.
- `tests/` — PHPUnit tests that run the real scripts. `Project` builds a throwaway git repository whose `composer.json` passes `doctor` unless a test overrides it.

## Rules

- A change to the consumers' interface (the `extra` keys, the pipeline names, the hook configuration path, what `doctor` requires) changes every repository: update `README.md` in the same commit.
- A behaviour of `bin/` or `src/` gets a test in `tests/` that runs it through `Project`; assert whole outputs, not fragments, where the output is the behaviour.
- `src/config.php` stays free of Composer dependencies: it runs before the consumer's autoloader is relevant and must work from `vendor/` as is. PHP extensions it uses (`ext-dom`, `ext-libxml`) go in `require`.
- `doctor` has no opt-out key. A difference a repository legitimately needs changes the rule here, for every repository; each check gets a passing and a failing case in `tests/ConfigTest.php`, asserting the exact message.
- `captainhook.json` and `captainhook.dev.json` differ only in their paths and bootstrap; change both together.

## Commits

Conventional commits, validated by CaptainHook. No self-credit (enforced by `bin/hook-block-self-credit`).

## Development Standards

- PHP 8.5.12+ with strict types
- Bash with `set -uo pipefail` in entry points; functions return the status of what failed
