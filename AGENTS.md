# Laravel-Paper

A flat-file Eloquent driver for Laravel.

* PHP 8.4+, Laravel 12/13, Pest 4, PHPStan at max, Pint
* Setup and test commands are in [CONTRIBUTING](.github/CONTRIBUTING.md).
* Report vulnerabilities through [SECURITY](.github/SECURITY.md), never in public.

## Architecture

* **A Paper model is an Eloquent model.** Public API follows Laravel's naming
  and behaves like its Eloquent counterpart.
* **Model configuration is an attribute.** It lives in src/Attributes/, not in
  a property or a method.
* **The core knows "a driver", never a format.** A format implements
  DriverContract and is registered in DriverRegistry.
* Every package exception implements PaperException.
* Casting goes through PaperCasts and content checking through
  PaperQueryBuilder::validateFiles(). Never add a second place for either.

## PHP

* Don't pass a method chain straight into another call. Assign it to a named
  variable first.
* PHPDoc holds types only.

## Testing

* Names describe behavior, not implementation.
* A bug fix adds the test that would have caught it.
* Performance belongs in benchmarks/, not the test suite.

## Changelog

* A code change gets one line under `## Unreleased` in CHANGELOG.md, starting
  with Added, Improved, Optimized, Fixed or Removed, grouped in that order.
* Never add a version block.

## Commits

* Every commit message you write ends with `Assisted-by: <agent>:<model id>`
  naming yourself, e.g. `Assisted-by: Claude:claude-opus-5-5`. Never add
  `Co-Authored-By` or `Signed-off-by` for an AI.
