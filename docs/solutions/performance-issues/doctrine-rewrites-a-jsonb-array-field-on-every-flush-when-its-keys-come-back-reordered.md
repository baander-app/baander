---
title: Doctrine rewrites a jsonb array field on every flush when its keys come back reordered
date: "2026-12-02"
category: performance-issues
module: Library disc backup observation (DiscBackupEntity) and Catalog disc title ingest (MovieDiscIngest placements); every entity with a json or jsonb array field that a periodic job reassigns
problem_type: performance_issue
component: database
related_components: [background_job]
symptoms:
  - "Every library scan issued one UPDATE per present disc backup although nothing on disc had changed (3 unchanged backups: 3 UPDATEs per scan)"
  - "Each of those UPDATEs fired the BEFORE UPDATE live-update capture trigger on library_disc_backups, so members received change events for unchanged backups"
  - "A disc title placement's raw_parse was written again on every repeat ingest of the same disc"
root_cause: wrong_api
resolution_type: code_fix
severity: medium
framework_version: doctrine/orm 3.8.0, PostgreSQL 18
tags: [doctrine, unit-of-work, jsonb, json, change-set, key-order, rescan, capture-trigger, disc-backup]
---

# Doctrine rewrites a jsonb array field on every flush when its keys come back reordered

## Problem

A scan rebuilds each disc backup's probe metadata as a PHP array and assigns it to
the entity's `jsonb` field. Doctrine saw a change every time, even when the probe
was identical to the stored value, so every present backup was updated on every
scan, and the capture trigger published a change for each one.

## Symptoms

- Worker measurement inside a test transaction: a scan of 3 unchanged backups sent
  9 statements, 3 of them UPDATEs. After the fix it sent 4 statements and no
  UPDATE.
- The live-update capture trigger on `library_disc_backups` (migration
  `Version20261202150000`) fired once per backup per scan.
- Disc title placements (`raw_parse`) showed the same pattern on repeat disc
  ingests.

## Solution

Compare the key-sorted forms of the stored and the new value, and assign only when
they differ. `DiscBackupEntity::observe()` in
`src/Library/Infrastructure/Doctrine/Entity/DiscBackupEntity.php` (commit
`27e663cf7`):

```php
if (self::canonical($observed) !== self::canonical($this->probeMetadata)) {
    $this->probeMetadata = $observed;
}

/** The value with the keys of every object in byte order; list order is kept. */
private static function canonical(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return array_map(self::canonical(...), $value);
}
```

`MovieDiscIngest::observe()` and `keySorted()` in
`src/Catalog/Application/Service/MovieDiscIngest.php` (commit `f924df915`) do the
same before calling `VideoPlacement::observe()`.

## Why This Works

Doctrine ORM 3.8 decides whether a field changed in
`UnitOfWork::computeChangeSet()`. For a field that is not an association it
compares the original and the current value with `===`. Only when both are
objects does it fall back to `isSameConvertedDatabaseValue()`, which compares the
two values as the field's DBAL type would write them. Arrays never take that
path, so two arrays with the same entries in a different key order count as a
change.

PostgreSQL's `jsonb` does not keep the key order of an object. It stores keys in
its own order (shorter keys first, then by bytes), so the array that Doctrine
hydrates from the column has a different key order from the array the scan built
in PHP. The two are equal as JSON and unequal under `===`, and the flush writes the
row.

Comparing canonical forms on both sides removes the order from the comparison.
Sorting only the new value before assigning it does not help: PHP's `ksort()`
orders keys by bytes, not shorter-first, so the sorted array still differs from
what `jsonb` returns. For example, `jsonb` returns `key` before `chapters`, and
`ksort()` puts `chapters` first.

## Prevention

- When a periodic job (a scan, a sync, a sweep) reassigns a `json` or `jsonb`
  array field from freshly built data, compare canonical forms before assigning.
  Assigning unconditionally costs an UPDATE per row per run, plus whatever
  triggers the table carries.
- Guard such a path with a test that the row is not written.
  `tests/Integration/Library/DiscBackupObservationTest.php`
  (`testAnUnchangedRescanLeavesTheObservationRowUnwritten`) reads the row's `ctid` before and after an unchanged rescan and asserts that it
  is unchanged, then asserts that a real change moves it. A repeat disc ingest is
  guarded by the statement-count test in
  `tests/Integration/Catalog/DiscTitleBindingTest.php`
  (`testARepeatIngestSendsAsManyStatementsForThirtyTitlesAsForSix`).
- Evidence: the lead ran `DiscBackupObservationTest` with the change in commit
  `27e663cf7` and `DiscTitleBindingTest` with commit `f924df915`; both passed. The
  statement counts above were measured by the worker that wrote the fix and were
  not rerun.

## Related Issues

- `.agents/skills/postgres-remediation/references/doctrine.md`, section "Unit of
  Work, transactions and proxies".
- `docs/solutions/runtime-errors/doctrine-cannot-update-a-loaded-entity-keyed-by-its-association-under-the-strict-uuid-type.md`
  covers another case where the unit of work's view of a field differs from the
  database's.
