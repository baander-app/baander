---
title: Setting an environment variable twice crashes PHP under Swoole's thread build
date: 2026-12-25
category: runtime-errors
module: Application image (builder-swoole stage) and the backend test lanes
problem_type: runtime_error
component: infrastructure
related_components: [testing_framework]
symptoms:
  - "ParaTest ends a coverage lane with `Exit Code: 139(Segmentation violation)` for `tests/Functional/Auth/AccessTokenSigningTest.php`, in 2 CI runs of dozens"
  - "The same file passes locally with the same seed and coverage, 14 times in shuffled order and 59 times with the crashing test alone"
root_cause: use_after_free
resolution_type: code_fix
severity: medium
framework_version: "PHP 8.5.14 ZTS, Swoole 6.2.4"
retire_when: "A Swoole release takes the old string out of environ before freeing it; RepeatedPutenvTest then passes without docker/swoole/patches/0001-*.patch"
tags: [swoole, putenv, segfault, exit-139, use-after-free, valgrind, zts, coverage, xdebug]
---

# Setting an environment variable twice crashes PHP under Swoole's thread build

## Problem

The PHP process that ran `AccessTokenSigningTest` crashed in CI runs 51449460768 and
51810316871. The file starts no coroutines, so the known
[Xdebug crash](registry-harness-exits-139-at-request-shutdown-under-an-active-xdebug.md)
did not explain it. The coverage lanes are the only ones CI runs, which made Xdebug look
involved. It is not: the script below crashes with Xdebug off.

## Root cause

Swoole's thread build replaces PHP's `putenv()` as soon as the extension loads. Its
version keeps each `NAME=value` string in a map and gives the C library a pointer to it.
Setting or unsetting the name again first overwrites the string in the map, which frees
the old one, and then calls the C library, whose `putenv()` and `unsetenv()` read every
entry of `environ`, the freed one included.

Most calls survive, because the freed memory is still mapped. The process crashes when it
is not, which a large value forces. This script exits 139 on Swoole 6.2.4 and 0 without
the extension:

```php
putenv('PROBE=' . str_repeat('a', 40));
for ($i = 0; $i < 2000; ++$i) {
    putenv('PROBE=' . str_repeat('b', 200000 + $i * 4096 % 4000000));
}
```

`AccessTokenSigningTest` sets the same four variables in every test. Production code of
Baander sets none, but Symfony's console application and its kernel in debug mode set
`SHELL_VERBOSITY`.

## Solution

`docker/swoole/patches/` holds a patch that the `builder-swoole` stage of the `Dockerfile`
applies: a name that is already in the map is taken out of `environ` before its string is
replaced. No order of calls in PHP avoids the defect, because `putenv('NAME')` frees the
string before it reads `environ` too.

## How it was found

- `scripts/backend-test-runner.php` logs each test a process starts. The CI artifact's
  `stack-4/started/<process>.log` named the test that was running, which repeating the
  whole file would not have.
- Repeating the test did not crash. Valgrind showed the invalid read in one passing run:

  ```bash
  XDEBUG_MODE=coverage USE_ZEND_ALLOC=0 valgrind --num-callers=40 --log-file=vg.txt \
    php -d pcre.jit=0 -d opcache.enable_cli=0 vendor/bin/phpunit --filter <test> <file>
  ```

  Without `pcre.jit=0` the log holds thousands of false reports from PCRE's compiled
  patterns. The CI image has no Valgrind; an image built from it installs the package.

## Prevention

- `tests/Unit/Shared/Infrastructure/Swoole/RepeatedPutenvTest.php` sets and unsets a large
  variable 500 times in a process of its own.
- Do not put an exit 139 down to Xdebug because it came from a coverage lane. Run the test
  under Valgrind first.
