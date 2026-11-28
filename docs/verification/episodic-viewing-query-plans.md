# Episodic viewing query checks

On November 28, 2026, the member viewing reads were exercised against a separate
PostgreSQL 18.7 container. Its public schema applied the repository migrations
through `Version20261128232000`. The measurement schema copied those table and
index definitions and used generated data. The
[recorded plans](episodic-viewing-query-plans.json) contain the SQL, bound parameters
and complete `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` output for the cases below.

The fixture contained 100,000 resume rows, including 10,000 for the measured
member, and 1,000 series history rows for that member. Of those series, 100 were
inside the 30-day activity window. There were 110,000 episodes: 1,000 series of
100 episodes and another series of 10,000 episodes. The late-successor request
opened episode 9,000 of the latter series and returned episode 9,001.

The availability adapter reported the generated files available. These measurements
cover SQL selection, ordering and candidate reduction; they exclude filesystem
checks, HTTP transport and rendering. The recorded plans used warm PostgreSQL
buffers and are diagnostic measurements, not latency guarantees.

## Database observations

| Read | Database work | Execution time | Shared buffer hits / reads |
|---|---|---:|---:|
| Resume batch before the ordered index | Read 10,000 member rows, sort, return 100 | 16.998 ms | 252 / 0 |
| Resume batch with the ordered index | Backward index scan, return 100 | 0.075 ms | 5 / 0 |
| Active series batch | Read 22 active index entries, return 21 | 0.044 ms | 3 / 0 |
| Late episode before seeking within its season | Read 10,000 episode rows; reject the preceding 9,000; return 100 | 9.753 ms | 209 / 0 |
| Late episode with a season and episode lower bound | Read 1,001 episode heap candidates; return 100 | 3.671 ms | 3,046 / 0 |

The resume index is
`idx_resume_positions_user_id_last_played_at_video_id`, on
`(user_id, last_played_at, video_id)`, restricted to positive positions with a
known placement and playback timestamp. The read orders both playback time and
video ID descending, so a backward scan supplies the batch without sorting the
member's entire history. The index's catalog definition and predicate were read
back with `pg_get_indexdef()` and `pg_get_expr()`.

The active-series read applies the inactivity cutoff and requires a completion
anchor in SQL. Candidate batches share their anchor reads. The late-episode read enters the selected season at the anchor's episode
number. Its plan still visits the series index's 10,000 references while combining
index conditions, but it no longer fetches and checks the preceding 9,000 episode
rows. The higher buffer-hit count reflects the changed join plan; it is not a
claim that every measure improved.

## Application observations

A 20-item Continue Watching request now issues two SQL statements and fetches one
100-row history batch. An Up Next request scans the member's positive episode
resumes once, in batches of at most 1,000. Each batch resolves only the supplied
placement and episode identities and checks those exact files for availability.
It retains the resulting series IDs, without loading their complete episode
catalogues or their alternate versions. An originless cursor supplies no series
attribution; an explicit origin cannot suppress another library's series when
both libraries contain the same video.

The regression test compares a five-episode catalogue with a 1,005-episode
catalogue for a member with no resumes. Both requests issue exactly one resume
query. In the recorded larger fixture, a second member with no resumes and the
same 1,000 series history entries also needs one suppression query. Its index
lookup returns zero rows in 0.034 ms with three shared buffer hits. The complete
20-item page issues 115 SQL statements, including successor, watched-state,
version and catalog file-link reads.

The member with 10,000 positive resumes requires 11 history reads: ten full
1,000-row batches and an empty final batch. Its complete 20-item page issues
135 SQL statements. The first history batch returns 1,000 rows in 0.630 ms with
28 shared buffer hits. The summed execution times of the captured SQL statements
are 48.991 ms for the member with no resumes and 683.518 ms for the member with
10,000 resumes. Suppression cost therefore follows the member's positive history,
not the number of unwatched episodes in candidate series. These totals exclude
production availability-adapter queries and are not endpoint latency guarantees.

Row selection still stops once its page and lookahead are available. Equal
playback timestamps are collected together and sorted by public title ID so
pagination remains deterministic across a batch boundary. The late-successor
request issues 15 SQL statements. The recorded JSON retains the initial five
selection plans and adds the positive-resume, origin-binding and empty-resume
plans from this review.

## Verification

The [member viewing integration suite](../../tests/Integration/MemberViewingReadTest.php)
passed all eight tests with 37 assertions against this disposable PostgreSQL schema.
It covers exact edition resumes, unavailable editions across a 100-row batch,
member and library isolation, partial-rewatch suppression, clearing a resume,
manual unmarking of the current anchor, season boundaries, specials, expiry and
unknown shared-file boundaries, ambiguous origins, shared videos across libraries and
suppression query counts as the catalogue grows. The controller suite passed eight tests with
22 assertions. Targeted PHPStan and import formatting checks passed for the
changed implementation and tests.
