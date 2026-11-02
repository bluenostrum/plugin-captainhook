# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Releases up to 1.3.0 are not recorded here; their tags and commits on GitHub describe them.

## [Unreleased]

### Added

- `doctor` enforces the shared quality standard, so `check` and `ci` fail a repository that leaves
  it: `bluenostrum/plugin-captainhook` in `require-dev`, and with PHP code under an `autoload`
  directory the infection, phpcs, phpstan and rector plugins too; a script for every
  `composer <name>` the pipelines run; `minimum-stability` absent or `stable`;
  `composer-dependency-analyser.php` and a `deps` script that runs it. With PHP code, also
  `composer infection` in `ci` on the shared Infection configuration, and unweakened
  `phpcs.xml.dist`, `phpstan.neon`, `rector.php`, `psalm.xml` and `phpunit.xml.dist`. See the
  README for each rule.

### Changed

- The package requires `ext-dom` and `ext-libxml`, which `doctor` reads the XML configurations
  with.

[Unreleased]: https://github.com/bluenostrum/plugin-captainhook/compare/1.3.0...HEAD
