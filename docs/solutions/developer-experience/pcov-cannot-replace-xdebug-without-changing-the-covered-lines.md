---
title: PCOV cannot replace Xdebug without changing the covered lines
date: 2026-12-12
category: developer-experience
module: Backend coverage runs (Xdebug in the CI image, scripts/compare-backend-runs.php)
problem_type: tooling_decision
component: testing_framework
related_components: [development_workflow]
severity: medium
applies_when:
  - Looking for a faster coverage driver for make phpunit, make ci or the CI step "PHPUnit with coverage"
  - Comparing two backend coverage runs that used different drivers or opcache settings
  - Changing opcache.optimization_level in docker/php/opcache.ini
retire_when: "A PCOV release attributes match arms and multi-line conditions the way Xdebug does (check the PCOV changelog at pecl.php.net/package/pcov), or the CI image runs PHP 8.6 or later with php-code-coverage 14.6 or later, which then derives executable lines from bytecode both drivers report; repeat the comparison in Examples on the full suite"
tags: [coverage, xdebug, pcov, opcache, php-code-coverage, compare-backend-runs, backend-coordinator]
---

# PCOV cannot replace Xdebug without changing the covered lines

## Context

Backend coverage runs use Xdebug 3.5.0, and they are slow. CI run 48953720595 on `master` lost its step "PHPUnit with coverage" to the 3,600-second backend budget (`Backend exit 124` after 3,656 s), and local `make ci` runs lost stack lanes the same way (see [coverage runs push the stack lanes past the backend budget](coverage-runs-push-the-stack-lanes-past-the-backend-budget.md)). PCOV is the usual suggestion for faster PHP coverage, so on 2026-12-12 a research agent measured it as a replacement while the test-suite running time was being planned. The author did not rerun these measurements.

Setup: the local CI image `baander-ci-perf:local` with PHP 8.5.13 ZTS and php-code-coverage 14.6.1. PCOV 1.0.12 from PECL builds and loads there, and php-code-coverage selects it (the lane log prints "Runtime: PHP 8.5.13 with PCOV 1.0.12"). The selection was 17 database test files (51 tests) on one stack lane, plus 20 unit test files run one process per file. Lane time on the database selection: 108 s without coverage, 424 s with Xdebug, 222–234 s with PCOV.

## Guidance

Keep Xdebug while "the same coverage" means identical covered-line sets in `scripts/compare-backend-runs.php`. On PHP 8.5, PCOV fails that check in two ways.

**With the image's opcache settings, PCOV loses executable lines.** `docker/php/opcache.ini` sets `opcache.optimization_level = 0x7FFFBFFF`. Under it, PCOV reported 423 fewer executable lines in 168 files than Xdebug, with 36 covered lines missing and 2 added. The optimizer folds away lines that compile to nothing at run time, such as the local string assignments after the guard clauses of `CatalogReadScopeQuery::apply`, and `break` statements. Xdebug reported those lines in the same image; the agent attributed that to Xdebug turning optimizer passes off when coverage is on, which was not checked in Xdebug's source.

**With `opcache.optimization_level=0`, the executable lines match but the covered lines do not.** Both drivers reported 77,436 executable statements and `executable_difference` 0, but `Comparison::compare` reported `covered_difference` 2 on the database selection. PCOV alone marked these lines covered:

- a match arm in `PlaybackTransfer::acknowledge`;
- the `default => throw` arm in `JsonTransportSerializer::encode`, which cannot have run, because the tests passed;
- in the unit run, continuation lines of the multi-line `||` condition in `WorkerRuntimeConfiguration::__construct`.

The two drivers report different lines inside multi-line expressions as executed. On PHP 8.5, php-code-coverage 14.6 derives executable lines from syntax and gives every line of a multi-line statement the same status once one of them ran, with exceptions for the `||`, `&&` and `?->` operand lines a driver reports as not executed (`vendor/phpunit/php-code-coverage/ChangeLog-14.6.md`, "Changed"). The extra lines PCOV contributes therefore include code that never executed, as the throw arm shows. Two Xdebug runs of the same selection produced identical line sets, so the difference comes from the driver, not from run-to-run noise.

The user decided on 2026-12-12 to keep Xdebug, over switching to PCOV and over measuring PCOV on the full suite for a later switch. The full-suite difference was not measured.

## Why This Matters

A driver switch changes the numbers that the coverage baseline and `scripts/compare-backend-runs.php` compare, so every before/after check across the switch would fail or need an exception. Most of the per-file cost in the stack and native lanes is not the driver anyway. With `includeUncoveredFiles`, which is on by default, each fresh PHPUnit process warms php-code-coverage's static-analysis cache over all source files and seeds every file it did not load. In the same session's unit run, 20 files one process each took 71–73 s with Xdebug and 43–44 s with PCOV; with `includeUncoveredFiles=false` they took 10.3 s and 7.1 s. Cutting that overhead removes most of the gap. The line sets stay the same only if the files no test loads are still seeded once, for example when the lane results are merged; that has not been measured on the full suite.

## When to Apply

- Before proposing PCOV, or any other coverage driver, to speed up `make phpunit`, `make ci` or CI.
- When two coverage runs differ by a handful of covered lines and one of them used another driver or other opcache settings.
- When changing `opcache.optimization_level`: on PHP 8.5, Xdebug coverage runs reported the full executable set under the image's setting, but a PCOV run would not.

## Examples

`Comparison::compare` (`packages/baander-dev-ci/src/Backend/Comparison.php`), which `scripts/compare-backend-runs.php` runs, throws when two runs differ. Between the Xdebug run and the PCOV run with the optimizer off, its message carried equal denominators and:

```json
{"executable_difference": 0, "covered_difference": 2}
```

To repeat the comparison after a PCOV release or a PHP upgrade: install PCOV beside Xdebug in the CI image, disabled by default, because php-code-coverage uses an enabled PCOV in preference to Xdebug (`vendor/phpunit/php-code-coverage/src/Driver/Selector.php`). Run the same full suite under each driver with the same opcache settings (`opcache.optimization_level=0` for both), and compare the two run directories with `scripts/compare-backend-runs.php`. Only a `covered_difference` of 0 on the full suite shows that the drivers agree.

## Related

- [Coverage runs push the stack lanes past the backend budget](coverage-runs-push-the-stack-lanes-past-the-backend-budget.md): the time budget that coverage runs outgrow, and how to treat a lane that timed out.
