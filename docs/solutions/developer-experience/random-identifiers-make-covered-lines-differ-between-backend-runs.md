---
title: Random identifiers make covered lines differ between backend runs
date: 2026-12-13
category: developer-experience
module: Backend coverage comparison (scripts/compare-backend-runs.php, packages/baander-dev-ci)
problem_type: developer_experience
component: testing_framework
related_components: [development_workflow]
severity: medium
applies_when:
  - scripts/compare-backend-runs.php reports a covered_difference while the identities, seed and executable lines agree
  - Comparing a sharded CI run with a local merged run of the same commit, or two lane layouts
  - Writing a test that reaches a branch only through random data such as a generated public ID
tags: [coverage, compare-backend-runs, php-code-coverage, flaky-coverage, public-id, backend-shard]
---

# Random identifiers make covered lines differ between backend runs

## Context

`scripts/compare-backend-runs.php` checks that two merged backend runs selected the same
test identities under the same seed and covered the same lines. When the line sets
differ, `Comparison::compare` (`packages/baander-dev-ci/src/Backend/Comparison.php`)
throws with counts only, such as:

```json
{"executable_difference": 0, "covered_difference": 2}
```

It names neither the lines nor the tests. On 2026-12-13 the comparison of GitHub run
49063154645 (`d6b0bad53`, seed 56585, three shards with four workers) against a local
merged run of the same commit and seed with eight workers gave exactly that result:
18,346 identities in 1,623 files and 80,415 executable statements on both sides, and two
covered lines only in the CI run.

## Guidance

A covered-line difference with equal identities, seed and executable lines points first
at tests that draw random data, not at the lane layout or the shard split. Trace the
lines to their tests, find the random input, and add a deterministic test of that branch.
Rerunning until the sets match proves nothing.

Trace the lines in three steps.

1. Run the comparison with a larger memory limit. The host CLI's 128 MB limit dies in
   `Comparison::lineSet`: `php -d memory_limit=4G scripts/compare-backend-runs.php REF CAND`.
2. List the differing lines. `Comparison::coverage($directory)` returns
   `[$denominators, $executable, $covered]`, and both sets are lists of JSON-encoded
   `[absolute path, line]` strings, so diff them with `array_diff` on the values;
   `array_diff_key` only compares list positions.
3. Find the covering tests in the lanes' serialized coverage. Each `run/<lane>.cov`
   returns an array with `buildInformation`, `basePath`, `codeCoverage` and
   `testResults` when included. `codeCoverage` is a `ProcessedCodeCoverageData`.
   `lineCoverage()` keys files by their path relative to `basePath` (`src/...`), and
   each line maps interned test indexes to hit counts; `testIds()` resolves an index to
   the test name.

```php
require $root . '/vendor/autoload.php';
$comparison = new Baander\DevCi\Backend\Comparison($root);
[, , $reference] = $comparison->coverage($referenceDirectory);
[, , $candidate] = $comparison->coverage($candidateDirectory);
print_r(array_diff($candidate, $reference)); // and the reverse

$lane = include $candidateDirectory . '/run/stack-1.cov';
$names = $lane['codeCoverage']->testIds();
foreach (array_keys($lane['codeCoverage']->lineCoverage()['src/Library/Application/Service/LibraryLookup.php'][46] ?? []) as $index) {
    echo $names[$index], "\n";
}
```

## Why This Matters

The two lines were `src/Library/Application/Service/LibraryLookup.php` 46 and 47, the
`catch` in `LibraryLookup::find` that returns `null` when an identifier is neither a
visible public ID nor a valid slug. In CI, three tests covered them:
`LibraryAdministrationTest::testLibraryErrorsAreReportedInTheUsersLanguageElseTheAcceptLanguageElseEnglish`,
`CatalogReadFirewallTest::testMembershipRevocationImmediatelyHidesCatalogAndLibraryReads`
and `ApiLanguageTest::testInterleavedRequestsOfADanishAndAThaiUserEachGetTheirOwnLanguage`.
Each requests a library by a random public ID: `(new PublicId())->toString()`, or a
fixture library's generated ID. A public ID is 21 characters from `[0-9a-zA-Z_-]`
(`src/Shared/Domain/Model/PublicId.php`). When no library has it, `find` tries it as a
slug, and `LibrarySlug` accepts only `^[a-z0-9]+(?:-[a-z0-9]+)*$` after lowercasing. The
`catch` therefore runs only for an ID with an underscore or a leading, trailing or
doubled hyphen, and the local run drew none.

No test reached that branch on purpose, so whether the comparison passed depended on the
draw. Commit `f15bf891b` added a `LibraryLookupTest` data-provider case, a well-formed
public ID with an underscore and a string that is neither form, which covers both lines
in every run: the test file covers 10 of `LibraryLookup`'s 10 lines with the case and 8
without it.

## When to Apply

- A coverage comparison fails on a handful of covered lines while identities, seed and
  executable lines agree. If the runs used different coverage drivers or opcache
  settings, read [PCOV cannot replace Xdebug](pcov-cannot-replace-xdebug-without-changing-the-covered-lines.md)
  first: there the driver causes the difference.
- A test reaches a branch only through `random_bytes`, `new PublicId()`, a generated
  fixture ID or another random value: give the branch a test with a fixed input.

## Examples

The fixed-input case from `f15bf891b`, in
`tests/Unit/Library/Application/Service/LibraryLookupTest.php`:

```php
#[DataProvider('identifiersThatAreNoSlug')]
public function testAnIdentifierThatIsNoSlugIsNotFoundWithoutASlugQuery(string $identifier): void
{
    $repository = $this->createMock(LibraryRepositoryInterface::class);
    $repository->method('findVisibleByPublicId')->willReturn(null);
    $repository->expects(self::never())->method('findVisibleBySlug');
    // ...expects LibraryNotFoundException for the identifier
}

public static function identifiersThatAreNoSlug(): iterable
{
    yield 'a public ID with an underscore' => ['abc_defghijklmnopqrst'];
    yield 'neither a public ID nor a slug' => ['Not a library!'];
}
```

The comparison tool still prints counts only. Printing the differing lines and their
covering tests would make this trace unnecessary; that change to
`packages/baander-dev-ci/src/Backend/Comparison.php` has not been made.

## Related

- [PCOV cannot replace Xdebug without changing the covered lines](pcov-cannot-replace-xdebug-without-changing-the-covered-lines.md):
  a covered-line difference caused by the coverage driver.
- [Coverage runs push the stack lanes past the backend budget](coverage-runs-push-the-stack-lanes-past-the-backend-budget.md):
  the time budget of the runs being compared.
