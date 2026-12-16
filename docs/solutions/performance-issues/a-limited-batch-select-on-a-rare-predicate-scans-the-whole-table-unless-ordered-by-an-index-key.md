---
title: A limited batch select on a rare predicate scans the whole table unless it is ordered by an index key
date: 2026-12-15
category: performance-issues
module: Transcode (disc menu session store)
problem_type: performance_issue
component: database
related_components: [background_job]
symptoms:
  - "EXPLAIN of the sweep's batch select showed a Seq Scan with 'Rows Removed by Filter: 19600' to find 40 lapsed sessions among 20,000 rows"
  - "The generic plan chose the Seq Scan even when only 2% of rows were open, while a 1% fixture got an index scan, so the plan flipped with the data"
root_cause: planner_estimate
resolution_type: code_fix
severity: medium
framework_version: "PostgreSQL 18.7"
tags: [postgresql, query-planner, limit, order-by, partial-index, seq-scan, skip-locked, batch-update, explain]
---

# A limited batch select on a rare predicate scans the whole table unless it is ordered by an index key

## Problem

The cache sweep fails disc menu sessions whose worker's lease lapsed, in batches:
one `UPDATE … WHERE id = ANY (ARRAY(SELECT id … LIMIT :limit FOR UPDATE SKIP LOCKED))`
(`DiscMenuSessionStore::FAIL_LAPSED`, added in December 2026). Written without an
`ORDER BY`, the inner select could read every row of `disc_menu_sessions` to find a
handful of lapsed sessions, once per batch.

## Symptoms

The batch is selected by status (`menu` or `content`) and lease
(`claim_token IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP`). The sessions worker
measured these plans on PostgreSQL 18.7 with 20,000 analyzed rows:

- At 10% open rows, both the custom and the generic plan were a `Seq Scan` that
  removed 19,600 rows by filter to return 40 lapsed ones.
- On the test's own fixture (2% open), the first generic plan was a `Seq Scan`
  (rows 392, cost 1281, under `Limit rows=39`).
- At 1% open or less, the plans used `idx_disc_menu_sessions_owner_user_id_status`.

So the plan depended on how many rows were open, and a table with more open rows got
the worse plan.

## What Didn't Work

Relying on the predicate alone. `status IN ('menu', 'content')` matches the partial
unique index `uniq_disc_menu_sessions_owner_user_id_client_id`
(`WHERE status IN ('preparing', 'menu', 'content')`), but with a `LIMIT` and no
ordering the planner does not have to use it.

## Solution

Order the batch by the key of the partial index that covers the predicate:

```sql
UPDATE disc_menu_sessions
SET status = 'failed', state = jsonb_set(state, '{error}', to_jsonb(CAST(:reason AS text))),
    revision = revision + 1, updated_at = CURRENT_TIMESTAMP
WHERE id = ANY (ARRAY(
    SELECT id FROM disc_menu_sessions
    WHERE status IN ('menu', 'content')
      AND (claim_token IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP)
    ORDER BY owner_user_id, client_id
    LIMIT :limit
    FOR UPDATE SKIP LOCKED
))
```

With the `ORDER BY`, none of the fixtures tried produced a `Seq Scan`, under a custom
or a generic plan: the test fixture, 10% open with 1% lapsed, 10% open with all of
them lapsed, 400 owners at 2% open and 8 owners at 0.2%. The plans read the
partial unique index, the owner and status index, or a `BitmapAnd` of both, and the
update finds its rows through `disc_menu_sessions_pkey`. No migration was needed.

## Why This Works

With a `LIMIT`, the planner costs a sequential scan as stopping after it has seen
`limit / selectivity` rows. It assumes the matching rows are spread evenly through
the table, so a scan looks cheap when it expects to fill the batch early. When the
matches are rare, as lapsed sessions are, the scan reads the whole table to collect
them, and every batch reads it again. An `ORDER BY` changes the cost: a sequential
scan now has to read and sort every matching row before the limit applies. An index
that already returns rows in the key order and holds only open sessions becomes the
cheaper path.

The purge next to it already had this shape: `DELETE_FINAL` orders by
`created_at, id`, the key of `idx_disc_menu_sessions_created_at_id_final`
(`WHERE status IN ('failed', 'closed')`).

## Prevention

- Give a limited batch select an `ORDER BY` on the key of an index whose predicate
  covers the rows it looks for, whenever those rows are a small, varying share of the
  table. Without an ordering, the table's mix decides the plan.
- Prove the plan with an EXPLAIN integration test that reads both
  `plan_cache_mode = 'force_custom_plan'` and `'force_generic_plan'` and asserts no
  `Seq Scan` node. The connection sets `ATTR_DISABLE_PREPARES`, so the statements
  that run are planned with their values (the custom plan), but a generic plan shows
  how a change of data could flip the choice.
  `DiscMenuSessionStoreTest::testTheFailureOfLapsedSessionsReadsAnIndexOfOpenSessionsAndUpdatesByPrimaryKey`
  is the example: 20,000 analyzed rows, 8 owners, 2% `menu` or `content`, 1%
  `preparing`, 40 lapsed. It accepts either open-row index, because PostgreSQL does
  not always read the partial index alone.
- Build the fixture with the proportions where the unordered plan went wrong (a
  tenth of the rows matching the outer status) as well as the expected shape. A
  fixture with very few candidate rows hides the problem.

## Related Issues

- `DiscMenuSessionStoreTest`'s purge test reads the `DELETE_FINAL` plan the same way.
- The [postgres-remediation skill](../../../.agents/skills/postgres-remediation/SKILL.md)
  covers schema and query anti-patterns. This planner behaviour is not in its
  references.
