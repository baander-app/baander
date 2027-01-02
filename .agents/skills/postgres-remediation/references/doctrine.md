# Doctrine in Baander

Use this reference for mapping, schema drift, migration and repository work. Paths
below are relative to this reference. Recheck them after dependency upgrades.

## Identify the environment

[composer.lock](../../../../composer.lock) records DBAL 4.6.0, ORM 3.8.0,
DoctrineBundle 3.4.2, Migrations 3.10.0 and MigrationsBundle 4.0.1. On 2026-12-17 the
installed vendor tree matched the lock for each of them. Inspect both; a fresh
lockfile install and the current runtime need not match. Use
`composer show --locked doctrine/orm` and `composer show doctrine/orm`, repeating
for the relevant packages. Read installed implementation for generated SQL claims.

DBAL's PostgreSQL exception converter
(`vendor/doctrine/dbal/src/Driver/API/PostgreSQL/ExceptionConverter.php`, DBAL 4.6.0,
read 2026-11-24) gives only some SQLSTATEs a class of their own:

- Deadlock `40P01` and serialization failure `40001` both become `DeadlockException`.
  Read in the converter. [DoctrineTransactionTest](../../../../tests/Unit/Shared/Infrastructure/Doctrine/DoctrineTransactionTest.php)
  covers the transaction port's handling of that class with a constructed exception,
  not a real deadlock.
- Lock timeout `55P03` stays a generic `DriverException`; do not assume
  `LockWaitTimeoutException` applies. Read in the converter, and asserted on
  disposable PostgreSQL 18 by the lease contention cases of
  [WorkerDeploymentLeaseTest](../../../../tests/Integration/WorkerDeploymentLeaseTest.php).
- Check violation `23514` stays a generic `DriverException`. Read in the converter, and
  asserted by the rollback case of
  [MusicBrainzMatchApplyTest](../../../../tests/Integration/MusicBrainzMatchApplyTest.php),
  which runs only in the CI image.
- Restrict violation `23001` becomes `ForeignKeyConstraintViolationException`, as
  `23503` does. DBAL 4.5.0 left it a generic `DriverException`. Read in both converters.
  [SchedulerOccurrenceExecutionStoreTest](../../../../tests/Integration/SchedulerOccurrenceExecutionStoreTest.php)
  asserts the SQLSTATE of a refused delete, not the exception class.

Check `getSQLState()` and the installed converter when classifying database errors.
Application code needs no DBAL exception type for a deadlock: the transaction port's
[DoctrineTransaction](../../../../src/Shared/Infrastructure/Doctrine/DoctrineTransaction.php)
rethrows a `DeadlockException` as the Shared `TransactionDeadlockException`, with the
DBAL error as the previous exception. It rethrows a check violation of one of the
member-input bounds that
[MemberInputBoundViolation](../../../../src/Shared/Infrastructure/Doctrine/MemberInputBoundViolation.php)
lists as the Shared `MemberInputBoundException`, a 409 with reason `member_input_bound`;
the constraint is matched by name on the message's first line, because pdo_pgsql
reports it only in the message and the next line holds the failing row. Every other
error passes through unchanged.

[doctrine.yaml](../../../../config/packages/doctrine.yaml) maps attributes under
`src`, uses the underscore naming strategy, and excludes `domain_event_outbox`
from schema introspection. Domain aggregates are separate from Doctrine entities;
read the repository's conversion and synchronization methods, not just domain fields.
`mapping_types: timestamptz: datetime_immutable` is reverse database-type mapping;
on its own it does not make a `datetime_immutable` column emit `timestamptz`.

Instants follow one convention: every instant column is `timestamptz` with no
explicit precision (microseconds), mapped as `datetime_immutable`.
`InstantColumnConventionTest` fails on a zone-less or fixed-precision instant
column. The one exception is `doctrine_migration_versions.executed_at`, which stays
`timestamp(0) without time zone`: Doctrine Migrations' `TableMetadataStorage`
parses it with `Y-m-d H:i:s` and drops a non-matching value to null.

[InstantType](../../../../src/Shared/Infrastructure/Doctrine/Type/InstantType.php)
replaces Doctrine's `datetime_immutable` and `datetimetz_immutable`. It declares
`TIMESTAMPTZ`, writes the UTC instant as `Y-m-d H:i:s.uP`, rejects a mutable
`DateTime`, and reads PostgreSQL's text back into a UTC `DateTimeImmutable`.
Every PostgreSQL connection also sets its session `TimeZone` to UTC.
[BaanderDriverMiddleware](../../../../src/Shared/Infrastructure/Doctrine/Platform/BaanderDriverMiddleware.php)
does it on connect, [DedicatedConnectionFactory](../../../../src/Shared/Infrastructure/Doctrine/DedicatedConnectionFactory.php)
adds that middleware to connections built outside DoctrineBundle, and
`RecommendationPoolWorker` sets it on its own PDO connection. Any new connection
that bypasses both must set the zone the same way.

Custom `uuid`, `public_id`, `citext`, `job_status` and the instant types are registered both in
configuration and [CustomTypesRegistrar](../../../../src/Shared/Infrastructure/Doctrine/Type/CustomTypesRegistrar.php),
called by [Kernel::boot](../../../../src/Kernel.php). Swoole's connection creation
can bypass DoctrineBundle's type initialization. New types need compatible
registration and PHP/database conversion, not just an entity attribute. UUID
properties use the project's `Uuid` value object; PublicId emits `TEXT`, not an
inferred fixed-width SQL identifier.

## Generated DDL is evidence, not a verdict

Installed `vendor/doctrine/dbal/src/Platforms/PostgreSQLPlatform.php` emits
`TIMESTAMP(0) WITHOUT TIME ZONE` for datetime and `TIMESTAMP(0) WITH TIME ZONE`
for datetimetz; the project's `InstantType` replaces both immutable variants. `vendor/doctrine/orm/src/Tools/SchemaTool.php` supplies length 255
for a string mapping without length. These are framework choices, not proof the
application requires second precision or a 255-character bound. Apply the
PostgreSQL guidance to the actual data meaning; explain any retained exception.
Changing a mapping alone may not remove platform timestamp precision. Verify
generated SQL and round-trip fractions/timezones before choosing a scoped fix.

PostgreSQL rejects `ALTER COLUMN … TYPE` on a column that a generated column
reads: drop and re-add the generated column in the same migration (verified on
PG 18.4 with `job_monitors.duration_microseconds` before consolidation).
Relaxing `timestamptz(0)` to `timestamptz` keeps stored values without a rewrite;
re-adding a STORED column rewrites the table. On PostgreSQL 18, `ALTER COLUMN …
TYPE` still rebuilds a partial index whose predicate reads the altered column
when the table itself is not rewritten (the three `domain_event_outbox` partial
indexes observed before consolidation), and converting a zone-less column with
`USING … AT TIME ZONE 'UTC'` rewrites the table and all its indexes. Every such
ALTER takes ACCESS EXCLUSIVE; set a bounded `lock_timeout` when making such
a change so it fails rather than queueing behind a running process.

`mapping_types: timestamptz: datetime_immutable` introspects every timestamptz
column as `datetime_immutable`, so schema comparison cannot see timestamptz
precision; `InstantColumnConventionTest` checks it in the catalog instead.
Comparison does see a zone-less column: it introspects as `datetime`, which
declares `TIMESTAMP(0) WITHOUT TIME ZONE` where `InstantType` declares `TIMESTAMPTZ`.

Doctrine's stock `DateTimeImmutableType` writes `Y-m-d H:i:s`, with no offset and
no fraction. `InstantType` replaces it for every mapping and typed bind, but a
hand-written bind that formats its own string bypasses any type. Bind instants with
the type (`Types::DATETIME_IMMUTABLE`) or as a UTC `Y-m-d H:i:s.uP` string, never
as `Y-m-d H:i:s`, ATOM or `'c'`. `InstantBindConventionTest` fails on those formats
in database code, and on the mutable and `tz` instant type names anywhere in `src/`.
Ranges over instants are half-open (`[day start, next day start)`).
When widening timestamp precision, widen cursor sort values too
(`JobMonitorService::extractSortValue`): a whole-second cursor re-includes its own row.

For IDs, distinguish application-assigned UUID with `GeneratedValue('NONE')`,
explicit `SEQUENCE`/`IDENTITY`, and `AUTO`. Installed ORM's
`Mapping/ClassMetadataFactory.php::determineIdGeneratorStrategy` checks configured
preferences first; DBAL 4 PostgreSQL defaults to IDENTITY, whose current platform
emits `GENERATED BY DEFAULT AS IDENTITY`. Historical serial/sequence columns remain
until deliberately migrated. Do not apply DBAL 3 serial advice to DBAL 4, change
UUID identifiers to integers, or rewrite an applied initial migration.

## Understand what schema comparison omits

[BaanderDriverMiddleware](../../../../src/Shared/Infrastructure/Doctrine/Platform/BaanderDriverMiddleware.php)
selects the custom PostgreSQL platform; the configured schema-manager factory
selects [BaanderPostgreSQLSchemaManager](../../../../src/Shared/Infrastructure/Doctrine/Platform/BaanderPostgreSQLSchemaManager.php).
The platform supports index methods, operator classes and `WITH` options. The
schema manager preserves some method/operator-class metadata, but does not
round-trip all options: it resolves the first operator-class OID and does not
capture PGroonga `WITH` settings. Compare catalog definitions directly.

It hides all index names ending `_trgm` plus the two cases in
[UnmanagedCustomIndex](../../../../src/Shared/Infrastructure/Doctrine/Platform/UnmanagedCustomIndex.php)
(`idx_images_imageable`, `idx_albums_cover_image_null`). These remain migration-managed
physical indexes. Exclusion is not evidence of existence or correctness. Ordinary
partial indexes can be represented with `options: ['where' => ...]`; do not label
every partial index unsupported or add unrelated objects to the exclusion list.
Check SchemaTool's actual unique-index deduplication when indexes share columns.
See [extension checks](extensions.md) before accepting index deletion/recreation.

A generic plan is made without the parameters' values, so it uses a partial index only
when the query states the index predicate with constants. A custom plan is made with
the values and can use the index for a parameter too. PostgreSQL chooses between the
two per prepared statement (`plan_cache_mode`), and PL/pgSQL caches its statements'
plans, so a query meant for a partial index writes the predicate's constant into its
SQL, as [RecommendationRepository](../../../../src/Recommendation/Infrastructure/Doctrine/Repository/RecommendationRepository.php)
`countWrittenByMember()` does with the origin.
[RecommendationOriginSchemaTest](../../../../tests/Integration/RecommendationOriginSchemaTest.php)
asserts that this count uses `idx_recommendations_user_id_member` under a forced generic
plan. In a disposable PostgreSQL 18.7 session on 2026-11-26, the same count with the
origin as a second parameter scanned `uniq_recommendations_source_target_name_user_id`
and filtered on the origin under a generic plan, and used the partial index under a
custom plan.

DBAL 4.6.0 does not model generated columns either: its `Schema/Column.php` has no
generated-column property (read 2026-11-24). PostgreSQL stores their expressions
in `pg_attrdef`, which DBAL would read as column defaults, so the platform's
`getDefaultColumnValueSQLSnippet()` excludes rows with `attgenerated <> ''`. Map
a stored generated column with `columnDefinition` (ignored by `columnsEqual`),
`insertable: false`, `updatable: false` and no default, as
`JobMonitorEntity::$durationMicroseconds` does. Schema comparison does not check
the generation expression; compare it in the catalog directly.

## Migrations and disposable verification

[Version20261223210000](../../../../migrations/Version20261223210000.php)
creates the complete application schema transactionally. New migrations use normal
timestamp ordering from [doctrine_migrations.yaml](../../../../config/packages/doctrine_migrations.yaml).
[InitialSchemaGuard](../../../../src/Shared/Infrastructure/Doctrine/InitialSchemaGuard.php)
refuses a non-empty target before initialization. Extension-owned objects and an
empty Doctrine metadata table are allowed. The guard applies while the initial
migration is pending; subsequent no-op runs and incremental migrations remain usable.

Migrations 3.10.0 ordinarily only warns about executed migrations absent from the
directory, and continues under `--no-interaction`. [UnknownExecutedMigrationGuard](../../../../src/Shared/Infrastructure/Doctrine/EventListener/UnknownExecutedMigrationGuard.php)
refuses that history, including with `--no-interaction`. A database created by the
117 migrations that this one replaced on 2026-12-23 requires its owner's explicit approval for a separate manual reset.
Do not mark the new initial migration as executed over an existing schema. Its
`down()` is irreversible and refuses before emitting SQL.

After explicitly selecting an authorized/disposable database, useful commands are:

```bash
php bin/console doctrine:mapping:info --env=test
php bin/console doctrine:schema:validate --env=test
php bin/console doctrine:migrations:status --env=test
php bin/console doctrine:migrations:list --env=test
php bin/console doctrine:migrations:migrate --dry-run --no-interaction --env=test
```

Check command help for installed options. Do not infer isolation from `--env=test`:
the test config has no enabled database-name suffix. Dry-run/console boot may
touch caches or metadata; use a disposable DB for strict no-mutation work.
`doctrine:migrations:diff` writes a candidate PHP file; review every statement.
Never use `schema:update --force` as a deployment shortcut. Test all migrations
on a fresh extension-capable instance, repeat to prove no pending reexecution,
and test refusal of existing objects and data. SchemaTool can create focused
fixtures but does not test migration order, extension setup or hand-written SQL.

A `CHECK` added `NOT VALID` skips only the scan of the rows already stored; every new
row version is checked against it. An update of any column of a row over the bound
fails with 23514, and so do an `ON DELETE SET NULL` cascade into that row and a bulk
`UPDATE` that touches it, which fail the parent delete or the whole merge. Repair the
stored rows and validate the constraint instead of leaving it `NOT VALID`. Measure a
bound by the value alone: `pg_column_size()` reads a stored jsonb value's compressed or
TOASTed size but a new value's raw size, so a stored row can pass `VALIDATE CONSTRAINT`
and fail every rewrite. The length of the text form does not depend on storage, but
jsonb prints a numeric with every decimal of its scale (`5.0e-324` prints as 327
characters), so derive such a bound from the largest value validation accepts.
The member-input bounds went through both steps on PostgreSQL 18.7 (2026-11-26). The
migration and its test (`git show c2d05aa29:migrations/Version20261126212434.php` and
`git show c2d05aa29:tests/Integration/MemberInputBoundRepairMigrationTest.php`) showed
an artist delete cascading into an activity, an album merge over a playlist and a
playback session rewrite refused on rows stored before the bounds and succeeding after
the repair, and a queue that prints as 300000 bytes passing `VALIDATE` of a 262144-byte
`pg_column_size()` bound while its rewrite is refused.

## Unit of Work, transactions and proxies

Read association owning sides, nullable joins, cascade settings and repository
sync methods together. Persisting a domain object is not ORM persistence; adapters
must synchronize the mapped entity and managed associations. ORM `find`/queries
can reuse managed identity-map objects; a database-authoritative repository is
not a promise to refresh every managed instance. Raw SQL/bulk updates bypass the
Unit of Work; check stale managed state before adding selective clear/refresh.
[Doctrine ORM 3.6 object lifecycle](https://www.doctrine-project.org/projects/doctrine-orm/en/3.6/reference/working-with-objects.html)
explains these boundaries.

The unit of work compares an array field with `===` (ORM 3.8
`UnitOfWork::computeChangeSet`; only objects go through the type's database
value). `jsonb` returns object keys in its own order, so assigning a freshly built
but equal array to a `json`/`jsonb` field schedules an UPDATE on every flush.
Compare key-sorted forms before assigning, as `DiscBackupEntity::observe()` does;
[the learning](../../../../docs/solutions/performance-issues/doctrine-rewrites-a-jsonb-array-field-on-every-flush-when-its-keys-come-back-reordered.md)
has the measurements and the `ctid` guard test.

`MovieDiscIngest` takes its `disc-backup:` and `video-movie-folder:` import keys,
then `MovieRepository::lockForImport()` locks the rows of the movies its placements
name in ID order with `FOR NO KEY UPDATE` (SQL; DQL has no such mode) and re-reads
the placements with `HINT_REFRESH` until no new movie appears. Disc ingests of one
movie take turns with each other, also across folders, and with `lockForPlacement`
(the same lock). A member's write holds the movie `FOR KEY SHARE` and passes both. `tests/Integration/Catalog/DiscJudgingRaceTest.php` shows the second
ingest waiting on a `movies` tuple on PostgreSQL 18; without the lock it waited on a
`video_placements` row and judged with the length the first ingest was replacing.

An `UPDATE` of a column in a unique index locks the row `FOR UPDATE`, for which every
`FOR KEY SHARE` of a foreign-key check waits, unless the index is partial or has
expressions: PostgreSQL counts only plain unique indexes as keys that a foreign key
can refer to. A match gives each episode of a series another number while members
write marks and positions of them, and so `uniq_tv_episodes_season_id_episode_number`
has the predicate `season_id IS NOT NULL`, which excludes no row that could collide.
`uniq_artists_mbid` has `mbid IS NOT NULL` for the same reason: a match and an import give
artists their MusicBrainz ID while members play them for the first time. Lookups by the ID
still use the index, also under a generic plan, because `mbid = $1` and `mbid IN ($1, $2)`
exclude null. `MembersBesideJobsTest` fails without the first predicate on PostgreSQL 18, and
`MusicBrainzMatchApplyRaceTest` without the second.

`LibraryRepository` claims a library in one statement (a `SELECT … FOR UPDATE`
CTE feeding a conditional `UPDATE`), so a refused claimant reads the winner's
claim kind from the same locked row, and `releaseClaim()` uses PostgreSQL 18
`RETURNING old.<column>` to report what it released. Verified on PostgreSQL 18
by the two-session races in `tests/Integration/LibraryScanClaimTest.php`.
`claimDelete()` runs that statement in a transaction after
`pg_advisory_xact_lock(hashtextextended(<library id>, 20261010120000))`; import
writes take the shared form first (`liveClaimKindForImport()`), then read the
claim in a separate statement so its READ COMMITTED snapshot postdates the lock.
Verified by the two-session import/delete tests in the same file.

To move child rows of `users` to another parent, as `LoveStore::move()` moves a merge's
loves, delete the source rows that collide on the key and update the parent column in a
savepoint retried on 23505. An insert's foreign-key check would take `FOR KEY SHARE` on
each user's row while the statement holds their deleted rows
([the learning](../../../../docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md)).

The four playback coordination tables are the worked example of rows that the unit
of work inserts and guarded statements change.
[PlaybackStore](../../../../src/Session/Infrastructure/Doctrine/PlaybackStore.php)
maps them with `readOnly` entities that hold every reference as a scalar `Uuid`;
[PlaybackSessionSchemaListener](../../../../src/Session/Infrastructure/Doctrine/PlaybackSessionSchemaListener.php)
declares their composite keys onto `(id, user_id)`, which an association cannot
target. `readOnly` stops the unit of work computing changes for a managed row; it
restricts neither an insert nor a DQL `UPDATE`.

A row that is only inserted and deleted can also be mapped `readOnly`, with ordinary
associations. Because the unit of work computes no changes for it, a loaded row is not
walked in the flush after its parent was removed and the database cascaded the delete,
which otherwise refuses the removed parent as a new entity. `persist` and `remove`
still write.
[PartyInvitationEntity](../../../../src/Party/Infrastructure/Doctrine/Entity/PartyInvitationEntity.php)
relies on this; its cascade test failed on PostgreSQL 18.7 without the flag
(2026-11-17).

A row lock orders nothing when the read under it answers from the identity map. A
controller often loads an entity before it dispatches the command that locks its row;
a locking DQL or SQL statement then returns that managed entity with the values it was
loaded with, and the handler decides on state another transaction has since changed.
Read under the lock with `Query::HINT_REFRESH` (or `find()` with a pessimistic lock
mode), and refresh rows that are read after the lock but may have been loaded before
it.
[SyncedPartySessionRepository::lockByUuid](../../../../src/Party/Infrastructure/Doctrine/Repository/SyncedPartySessionRepository.php)
and the finders of
[PartyParticipantRepository](../../../../src/Party/Infrastructure/Doctrine/Repository/PartyParticipantRepository.php)
are the worked example. Without the refresh a leave promoted nobody after a competing
host transfer, and an onward transfer left two member rows with the host role; the
cases with a preloaded session or member row in `PartyMembershipSerializationTest`
failed on both (2026-11-17).

- An insert is persisted, flushed and detached in the method that creates it. The
  unit of work does not order inserts across scalar-referenced entities, so a parent
  row is flushed before its child, and a DQL read does not see an unflushed row.
  Inside the caller's transaction each flush runs `SAVEPOINT`, `INSERT`,
  `RELEASE SAVEPOINT`: three statements where an SQL insert sends one.
- An update is one DQL `UPDATE` with its predicate, stamped with
  `CURRENT_TIMESTAMP()` in the statement. An insert takes the same clock from a DQL
  read, which returns one value throughout a transaction.
- A read hydrates arrays, so nothing managed goes stale behind raw SQL or another
  transaction. A DQL lock mode needs an active transaction; outside one Doctrine
  refuses it.
- DQL has no `ON CONFLICT`. Under the account lock an upsert becomes an update
  followed by an insert when no row matched.
- The DQL parser rejects arithmetic after a function in a select list
  (`COALESCE(MAX(i.epoch), 0) + 1`); select the function and add in PHP.
- A flush that fails closes the entity manager, where a failed DBAL statement did
  not. A fixture that hands a store one concrete manager must resolve the current
  manager on every call, as the pooled proxy does.

Five statements stay SQL, each named with its reason in
[the Session README](../../../../src/Session/README.md). Verified on PostgreSQL 18
by `PlaybackStoreContractTest`, `PlaybackSchemaMappingTest` and
`PlaybackSnapshotCostTest`.

For example, [AccessTokenRepository](../../../../src/Auth/Infrastructure/Repository/OAuth/AccessTokenRepository.php)
honors `save(..., false)` and clears after bulk revocation. Preserve the flush
parameter. A flush inside an outer transaction is not a commit; do not publish
cache authorization status or external effects on that basis.
[DoctrineTransaction](../../../../src/Shared/Infrastructure/Doctrine/DoctrineTransaction.php)
flushes within the shared DBAL transaction, clears an open manager on rollback,
and releases only the current coroutine's closed ContextualProxy manager.
Do not replace that path with a blanket reset of the shared proxy/service pool.
ORM native lazy entity objects (DoctrineBundle enables them) and Swoole contextual
service proxies are different mechanisms; tests must exercise the relevant one.

CLI Messenger also needs an explicit pooled-service release boundary. The installed
Swoole `StatefulServicesPass::reduceServiceResetters()` removes pooled services from
Symfony's ordinary reset list. `ResetServicesListener` alone therefore left a closed
manager in the next delivery in a real PostgreSQL test. The application
[WorkerServicePoolResetSubscriber](../../../../src/Shared/Infrastructure/Messenger/WorkerServicePoolResetSubscriber.php)
releases only the current execution context after delivery and at stop, before
Symfony resets remaining services. The pool discards a closed manager through its
stability checker; it must not replace or unset the shared proxy. Preserve this
boundary when extracting the independent worker runtime and recheck it after bundle
upgrades. [CoverExtractionPersistenceTest](../../../../tests/Integration/CoverExtractionPersistenceTest.php)
uses the production kernel/proxy, real failed flush, both reset subscribers and an
independent observer to verify same-process retry and committed recovery.

[DAMA configuration](../../../../config/packages/dama_doctrine_test_bundle.yaml)
and [phpunit.xml.dist](../../../../phpunit.xml.dist) wrap functional tests in static
connections/transactions. They are useful for isolation but cannot alone prove
commit visibility to a separate connection. Use independent writer/observer
connections for commit/rollback tests, clear managed state deliberately, and
reset closed managers through the actual runtime mechanism. See
[AccessTokenCacheTransactionTest](../../../../tests/Integration/AccessTokenCacheTransactionTest.php)
for a focused ORM/SchemaTool fixture; its standalone setup explicitly registers
types, naming strategy and native lazy objects. That fixture does not substitute
for the production kernel/middleware, migration plan or full extension stack.
