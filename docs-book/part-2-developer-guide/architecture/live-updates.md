# Live updates

A mounted view needs to learn when its server data changes. A query's stale time
does not schedule that work: it only determines whether the cached result is fresh
when another operation checks it. Bånder's live-update contracts connect each
reader to the changes that require another authorized read.

The backend captures committed changes, projects revisions, and delivers authorized
hints over the existing WebSocket connection. The authenticated application enables
the shared coordinator for catalog, personal, preference, and administrative
readers. Change hints schedule authorized HTTP reads; they do not carry resource
contents or replay user actions.

```mermaid
flowchart TD
    accTitle: From a committed change to a refreshed view
    accDescr: A business transaction captures changes in an inbox. The revision projector updates scoped revisions. Authorized subscriptions send WebSocket hints so the browser can reread resources and refresh mounted views.
    subgraph transaction[Business transaction]
        write[Business write] --> capture[Capture trigger]
        capture --> inbox[Change inbox]
    end
    inbox -->|Committed rows| projector[Revision projector]
    projector --> revisions[Scoped revisions]
    revisions --> subscription[Worker subscription]
    subscription -->|Change hint| coordinator[Read coordinator]
    coordinator --> reads[HTTP reads]
    reads --> views[Mounted views]
```

## Registering a reader

Each feature owns its query descriptors. A descriptor records its family, query
key variants, source tables or external source, authorization audience, refresh
policy, and verification. Include list, detail, filtered, and paginated keys.
Readers that keep server results outside React Query also need a descriptor;
sidebar configuration and EQ profiles are examples.

Classify the source before choosing a refresh policy:

- Stored state changes when a database transaction commits.
- Sampled state, such as worker occupancy, needs a bounded cadence while visible.
- Demand-driven state, such as an external lyrics search, follows explicit input.
- Deployment-fixed definitions need a new read when the server incarnation changes.

The coverage test inspects actual consuming calls. Unused generated endpoint
exports do not require descriptors. A new consuming call must be classified even
when an adjacent call already uses the same family. Classification establishes
coverage; a behavior test must still prove that the right change refreshes it.

## Coordinating browser reads

`OwnedQueryClient` connects consuming queries to `LiveQueryCoordinator`. Feature
modules export `LiveQueryDescriptor` entries with a family and a `matches` function;
`shared/live/descriptors.ts` assembles them and expands dependent families. Match
key segments with `keyStartsWith` or `firstKeyMatches`, including generated URL
keys and infinite-query variants. Keep the source and verification inventory in
`shared/live/coverage.ts` alongside the runtime descriptors.

A change marks matching cached queries stale. Active readers refresh; inactive
variants retain that dirtiness until observed. Each read acknowledges the dirty
generation it started with, so a change received during a read still requires a
later read. Infinite queries keep their loaded pages and refresh them through
bounded page requests. Do not clear loaded content merely to indicate updating.

An authoritative resource response of 403 or 404 completes the attempted
generation as unavailable. The coordinator clears retained resource data and
preserves the error for the view, rather than retrying that generation forever.
A later hint can restore the resource. Transient failures retain dirty work and
retry; an obsolete response cannot acknowledge a newer authorization or change.
The image reader treats an absent cover as successful empty content.

Readers outside React Query register a `LiveReadAdapter` through
`useLiveCoordinator()`. Supply a stable `id`, `family`, `isActive`, an abortable
`read(signal)`, and a `purge` callback for protected mirrors. Unregister on cleanup
and call `notifyAdapterActivityChanged()` when visibility changes without a query
observer change. Thread the supplied `AbortSignal` into every HTTP read, including
all pages. Generated query hooks inherit their owning query's signal; request
options must not replace it. A late completion must also pass its ownership check
before writing a store.

Use the endpoint's registered URL, including its trailing slash. DPoP binds a
proof to the request URL; a collection redirect can therefore turn a valid
signed read into a denial. Generated clients already use the registered route.
Handwritten readers and playback actions need the same path, with behavior tests
that check the actual request.

Use `sampleIntervalMs` for sampled state: runtime counters and job status commonly
use 5,000ms, spans use 10,000ms, and analytics use 30,000ms. Sampling runs while the
reader is active, visible, online, and authorized. Classify explicit searches as
`refreshPolicy: 'demand'` and deployment definitions as `deploymentFixed: true` or
`refreshPolicy: 'deployment'`. Provider credentials read from the server environment
belong to deployment definitions, rather than stored credential changes. Do not
add a feature socket, polling timer, or independent recovery loop.

The coordinator coalesces work for 100ms and spaces starts for each family by at
least 500ms. It times these delays, the retry backoff and the sampling intervals on
the monotonic `performance.now()` clock, which a step of the device's wall clock
does not move. It retains at most 256 pending read identities and keeps excess work
as family dirtiness. HTTP admission covers actual attempts, retries, and infinite
pages: at most four background requests run concurrently and at most 20 attempts
start per second. Foreground reads have priority. Hidden or offline clients defer
background work. Admitted resource requests have a 30-second timeout, preserving
any shorter explicit timeout. A stalled response releases its admission slot on
timeout so queued readers and retries can proceed. These are configured budgets,
not measured throughput or latency.

## Local mutations, drafts, and preferences

Acquire a family hold before an optimistic mutation. Release it after confirmation
or rollback, including failure paths:

```ts
const stamp = captureOwnership()
const release = coordinator.beginMutation(['playlists'])
try {
  await savePlaylist()
  assertCurrentOwnership(stamp)
  // Apply the confirmed response to this owner's state.
} finally {
  release()
}
```

`beginMutation` cancels affected reads and holds background refreshes. Its release
is idempotent and hints the affected families, so local feedback need not wait for
the client's own socket message. Keep rollback under the same ownership checks.
Use `guardMutationCallbacks` for per-call callbacks and check again after every
`await` inside them. A callback guard checks entry; it cannot guard a continuation
that has already suspended.

Hold only the affected families. A global pause while any mutation is pending
would stop unrelated notifications and other readers during a slow save. Device
rename and forget mutations hold `['devices']` until their request completes,
while playback session coordination runs through `PlaybackSessionCoordinator`.
Do not use the total mutation count as a substitute for these scopes.

An initial query deferred by admission or a family hold is still pending, even
when it is not currently fetching. Automatic readers use `isPending` to distinguish
that state from a completed empty or missing-resource response. For demand readers,
pair pending state with the activation condition: a disabled query is pending too.
A placeholder is not evidence that the source has completed its first read.
Background refresh keeps existing content visible.

Editors use `useDraft` in `shared/drafts/use-draft.ts` to separate server snapshots
from local fields. Feed refreshed snapshots to `receive`; clean drafts adopt them,
while dirty drafts retain input and expose a conflict when the baseline changes.
Deletion uses the unavailable state. Access revocation uses `revokeAccess`, which
removes server-owned values while retaining locally edited fields. A save captures
its submitted field revisions with `beginSave`; `completeSave` acknowledges those
revisions without clearing edits made while the save was pending. Pair failures
with `failSave` and offer the server or local conflict choice explicitly.

Preference mirrors use `usePreferenceSync` in
`features/settings/hooks/use-preference-sync.ts`. It coordinates version reads,
debounced writes, retries, conflicts, and ownership with the same refresh path.
Receiving a remote value must not enqueue it as a new local save. Keep pending
local edits until acknowledged, and do not apply an EQ profile merely because its
list refreshed. The signed-in player subscribes even when the EQ panel is closed.
When the selected profile gains a revision, the player applies the saved chain and
keeps any local draft available for editing. Edits to other profiles update the
selector. Returning to an unassigned output restores the account’s working audio
preferences. [Profile reconciler](../../../ui/web/src/features/equalizer/components/EqProfileReconciler.tsx)

Selection, scroll, queue, playback position and browser-local navigation remain
owned by their existing feature state.

Audio, layout and player preference endpoints return `204 No Content` until the
account saves a value. The reader completes that first read at version zero and
keeps the defaults and any pending edits. The first save uses version zero. An
empty response arriving after a known version enters the failed-read path, which
preserves local edits and conflicts. Authorization failures, missing routes and
transient errors also enter that path.

## Mapping a stored change

The source catalog lives in `tests/Fixtures/LiveUpdates/capture-sources.json`.
Record the queried tables and relationships, relevant columns, old and new
audiences, delete dependencies, and any response cache between storage and the
reader. Do not include secret values or row snapshots in change notifications.
Lease heartbeats that do not alter visible state need no refresh.

An audience describes who may learn that data changed. User-private data uses its
owner; library and playlist data follows current access; administrative data
requires the current role. Shared authenticated data must be explicitly classified.
Neither a family name nor a notification grants access to a resource.

## Committed capture and projection

The capture migration installs triggers on the catalog's declared tables. A
business write appends family and audience identifiers to `query_change_inbox`
in the same transaction. A rollback therefore removes the hint as well as the
write. Triggers compare the relevant fields, retain old and new audiences, and
resolve deletion dependencies before their parent rows disappear. Bulk personal
updates use statement transition tables to look up each affected recipient once.
The same holds for new and changed songs and podcast episodes, for artist credits, plays,
playlist entries and the files of the index, for changed and deleted recommendations, and for
deleted job records, album match states, publications, issues, books, audiobooks and podcasts,
because one statement can change thousands of rows with the same audience. Four functions serve
these tables:

- `query_live_capture_songs_statement()` collects the songs, albums and artists that the
  changed songs, credits and genre links name, and resolves them together. It reads the
  tables after the statement, and finds an album or artist that a row named before in the
  old rows.
- `query_live_capture_users_statement()` records the members whose rows changed, and the
  administrators when the families include one of theirs, as for plays.
- `query_live_capture_statement()` resolves each distinct value of the columns that the
  table's routes read, such as `playlist_id`, once per statement.
- `query_live_capture_files_statement()` resolves the libraries of new, changed and deleted
  files, and those who have the songs that their paths belong to.

The other tables have row triggers. Most of their writers change one row per statement, for
which a statement trigger saves nothing. The deletion of a song, an album or another parent
in [Cascades](#cascades) needs a row trigger when its readers are found through other rows:
it has to run before the foreign keys delete these, and a trigger sees all rows of its
statement only after that. A statement that deletes several songs or albums therefore looks up
a shared reader once for each of them. A publication, a book or a podcast episode tells only
the readers of its library, whose ID the deleted row holds, so a statement trigger finds them.

`StatementCaptureTest` runs the same random statements with the statement triggers and with
row triggers in their place, and fails when they reach different readers. Add a table to it
when you convert one. A trigger on `UPDATE OF` columns cannot have transition tables, so the
functions compare the relevant columns themselves.

Two audiences are wider than the change needs. Deleting shared recommendations reaches
everyone who can read a library, and changing a library reaches every member who has
activity, a playlist or a personal recommendation. A hint only makes a client read
again, while finding the exact members would mean reading every item that the rows name.

The inbox holds each scope once for a transaction. Its column `transaction_id` defaults to
`pg_current_xact_id()`, a unique index covers it together with the family and the scope, and
every capture function inserts with `ON CONFLICT … DO NOTHING`. An import that writes each song
with statements of its own therefore records a member once, however many of its songs the member
has played. Rows of two transactions never conflict, so neither transaction waits for the other.
Each has to record the scope for itself, because the projector may already have removed the row
of the one that committed first. When a savepoint is rolled back, the next statement records its
scopes again. A skipped row still takes an ID from the sequence, so the IDs have gaps. For a
transaction with three scopes, such as a play, the index costs about 15 µs of processor time.

The inbox stores identifiers rather than source rows or secrets. TOTP capture
compares only whether the secret is absent, because that changes visible security
status.

Resolve typed references inside their source route before querying dependent
owners. For example, `token_id` holds an opaque string on OAuth token rows but a
UUID reference on token metadata. A SQL `WHERE` condition does not establish the
evaluation order needed to protect that conversion. The capture function resolves
the UUID only inside the applicable procedural route check, then uses the typed
value for its indexed lookup.

`DoctrineLiveChangeProjector` takes an advisory lock and folds at most 1,000
committed inbox rows into `query_scope_revision`. Updating the revisions and
deleting those selected inbox rows happen in one transaction. An inbox ID is an
address, not a commit-order cursor: an earlier ID can commit after a later one,
and the next batch still processes it. Revision rows remain after deletion of
their source resources so a surviving counter cannot restart at an older value.

The projector owns its transaction and sends all of it in one message, so nothing of the
web worker runs between its statements. Its limits, 225ms for a statement and 250ms for
the transaction, therefore count the time that PostgreSQL works, and its locks last as
long. A failed projection discards the connection. The revision reader accepts an idle connection or a
read-only transaction and queries at most 500 scopes per batch. An authorization
snapshot can therefore read membership and revisions in one consistent
transaction. Both tables are migration-managed and excluded from Doctrine's
entity schema comparison.

### Cascades

PostgreSQL carries out the `ON DELETE` action of a foreign key in a trigger of its own,
after the parent's capture has recorded the audience of the whole deletion. A capture
trigger with the condition `pg_trigger_depth() = 0` therefore skips the rows that such
an action deletes or clears. Without the condition, deleting a library resolves the
same members again for every song, credit and file. A table may have it only if every
parent whose foreign key can change its rows:

- is captured before its own row disappears, or from its deleted rows when these hold the ID of
  the library whose readers it reaches, as those of an issue or an episode do,
- names the families of the row, or families that `LIVE_FAMILY_DEPENDENCIES` expands
  to them, as `catalog` does for `lyrics`, and
- resolves everyone whom the row would reach.

`CommittedCaptureTest` checks the first two for each trigger that has the condition,
so a new foreign key to an unsuitable parent fails there. It cannot check the third.
The condition also skips the rows that any other trigger writes to such a table, so
that trigger has to record its change itself. For a statement trigger with the condition,
PostgreSQL still collects the rows that a cascade changes. Deleting 12,000 songs with their
credits and plays took no longer than with row triggers.

Never change rows of a table with such a statement trigger in the statement that deletes one
of their parents, as `WITH dropped AS (DELETE FROM media_activities …) DELETE FROM users …`
does. PostgreSQL calls a statement trigger once for a table and an event, after the cascades:
the cascade drops the call that the statement had queued for its own rows, and the condition
refuses the new one. The change of those rows is then recorded nowhere. Two statements in one
transaction record both.

A parent can name a family only for its deletion, which the source catalog lists under
`families_on_delete`. Most tables that belong to an account keep their triggers, because
an account names few of their families. Its plays and loves are skipped: deleting an
account names `activity` and `admin-metadata`.

### Cost of a changed row

A scan writes song and credit rows one by one, so the triggers decide much of its database
time, and plays and loves of these titles wait until its transaction ends.
`query_live_capture()` and `query_live_dependents()` therefore run only the queries that can
find an audience for the changed table and its families, keep each on one index, and force
generic plans, since PostgreSQL otherwise plans each of them again for every row.

An artist can have thousands of plays by a few members. `query_live_dependents()` therefore
steps from one member to the next in the index on `(artist_id, user_id)`, and its time grows
with the listeners and not with the plays. In a database with 60,000 songs, 200,000 plays and
40 members, merging an artist with 1,200 songs into another takes about 0.5 s, and an import
of 50 changed songs of an artist with 20,000 plays about 0.3 s. Such an import writes each
song with statements of its own, so it still looks up the shared readers once for each of them,
although the inbox keeps each only once.

A statement that marks files unavailable looks up everyone who has their songs. In a database of
the same size, on a busy machine, 250 songs take 0.08 to 0.15 s, 1,000 songs 0.2 to 0.4 s and
1,000 files of episodes 0.1 to 0.15 s. A transaction therefore marks at most
`LibraryFileIndexRepositoryInterface::PATHS_PER_TRANSACTION` files, unless its caller has to
change more of them together.

Be careful with `LIMIT` in these functions. Their plans are kept for all artists and expect
each to have plays, so PostgreSQL may look for the first ones in the whole table or in another
index, and for an artist without plays it reads that to the end. Each step therefore asks for
the next entry in the order of both columns, which only the one index has.

The capture functions build the comparison of old and new rows from the trigger's arguments,
and PostgreSQL plans such a statement each time. `query_live_changed_rows()` therefore
compares each row as one value: `EXCEPT` over the 35 columns of a song takes 2 ms to plan,
which every changed song would pay. `query_live_capture_users_statement()` compares fewer
than 100 rows as `jsonb`, in a statement whose plan PostgreSQL keeps.
`query_live_capture_files_statement()` names its columns in such a statement, because a scan
writes files one by one. `StatementCaptureTest` fails when they differ from the trigger's arguments.

PL/pgSQL plans a statement once in a session and keeps the plan. A statement that reads
transition tables is planned for the number of rows that they have in its first call, and has to
suit one row as well as thousands:

- Do not join the old rows with the new ones. The plan for one row is a nested loop, which
  compares each of 10,000 rows with all others: a trigger took 22 s instead of 0.08 s for 10,000
  episodes. Read both as one set, grouped by the row's ID or by its values.
- Do not join them with a large table. The plan for thousands of rows reads that table to the
  end, and then does so for a single row too. Collect the keys into arrays, and look them up in a
  function with `plan_cache_mode = force_generic_plan`. That fixes when the plan is made. Where
  the conditions also allow another way through the tables, `join_collapse_limit = 1` fixes the
  order as well: without statistics, as in the first import of a library, PostgreSQL otherwise
  went from the library to all of its seasons, and 250 files took longer than 60 s instead of
  0.03 s.

`SeasonMarkingPlanTest` and `StatementCaptureTest` count what a statement reads after another
with far fewer or far more rows, and without statistics.

The capture of a changed item does not look up the shared recommendations that name it.
Whoever reads such a recommendation can read the libraries of both its items, and the
`catalog` hint of the changed item's library already makes their client read
recommendations again. The owner of a personal recommendation can have lost access to
the library, so owners are still looked up.

## Message contract

PHP and TypeScript validate the same examples in
`tests/Fixtures/LiveUpdates/protocol.json`. The finite family vocabulary appears
in `LiveFamily` and `LIVE_FAMILIES`; the fixture tests detect disagreement.

A subscription contains only `type: live.subscribe` and `version: 1`.
Clients cannot select users, rooms, families, or raw query keys. Server messages
use `live.ready`, `live.changed`, `live.reset`, or `live.health` and carry a
subscription identity, authorization generation, opaque authorization fingerprint,
family names, and pipeline health. Generations are positive decimal strings,
bounded by PostgreSQL bigint, so JavaScript does not round them.

Resource contents remain behind their normal authorized HTTP endpoints. The
fingerprint identifies a change in authorization; it is not an access credential.
A healthy connection alone does not prove that publication or subsequent reads
succeeded.

`live.ready` establishes the subscription's permitted families. `live.changed`
names affected families. An authorization change sends `live.reset` with the union
of the old and new families, including families whose access was removed. That
union tells the browser what to purge; it is not the new permission set. The client
must fence pending work and obtain the current recovery snapshot before scheduling
resource reads.

## Authorization and recovery

`GET /api/live/recovery` uses the normal DPoP authentication path and returns a
private, non-cacheable snapshot of permitted families, the authorization fingerprint,
and pipeline health. Disabled or deleted accounts are denied. Database failures
cannot produce a successful baseline.

The snapshot reads the current account, library access, playlist access, revisions,
and backlog in one read-only repeatable-read transaction. Context-owned ports
resolve access with scalar database reads, so retained entities and token roles
cannot preserve revoked permissions. A 500ms statement deadline bounds each read. The
limit for the transaction is 30 seconds: where queries yield, the worker's other requests
run between its statements, and PostgreSQL counts that time too. The transaction locks no
row, so only a worker that is stuck has to reach the limit. A failed rollback closes the
connection.

## Worker delivery

HTTP worker zero checks for committed changes every 250ms, including when no
browser is connected. Each HTTP worker reconciles its own subscriptions every
second, rotating fairly through at most 32 principals per pass. Overlap guards
prevent concurrent passes. Worker shutdown clears timers and pending frames;
draining workers stop starting projection and reconciliation work.

Database services are released at the read or projection boundary, before socket
delivery. Coroutine cleanup provides a second release path. Send and watchdog
callbacks also register cleanup, because logging can acquire pooled services too.
Each connection has at most one pending frame; family changes are coalesced into it
without losing reset information. Delivery limits the socket queue plus the
outgoing frame to 64KiB; a 100ms watchdog closes a peer whose native send remains
blocked.

Health messages are due every five seconds. Read or projection failure reports
degraded health while retaining the last baseline. Recovery to current health is
reported even when the revision vector did not change. A backlog older than five
seconds is also degraded. Clients still need their own expiry and HTTP recovery
policy when no message arrives.

## Browser ownership

The authenticated application owns one shared transport. `PlaybackSessionCoordinator`
starts whenever a principal is signed in and retains that shared transport. On
connect it registers the browser's device over HTTP (`POST /api/devices`), then
sends its playback endpoint as a `session.endpoint` message over the shared
transport rather than opening a second socket.

Swoole's configured 300-second idle check uses
[the server's last receive time](https://github.com/swoole/swoole-src/blob/v6.2.0/src/server/master.cc#L1693),
so outgoing server health messages do not refresh it. The shared transport sends
the existing authenticated `ping` every 30 seconds while its owned socket is open
and retained. Error, close, reconnect and last release clear the timer;
generation and socket checks reject obsolete callbacks. The `pong` reply is a
transport acknowledgement; authority and publication health retain separate checks.

Freshness messages retain their 64 KiB limit. The shared socket also carries full
listening-session queues, which use a separate 16 MiB envelope ceiling matching
the native configuration. Both limits count UTF-8 bytes; a large valid session
snapshot must not be discarded under the smaller freshness limit.

Each principal session owns its QueryClient and mounted observers. Token rotation
keeps that identity. Switching accounts replaces it; a same-account access change
fences pending work and clears protected query results and store mirrors without
remounting the player. Removing a query from the cache alone is insufficient:
mounted observers must also stop rendering its old result and move to a new query.
TanStack moves an observer when its component renders, which a component that was
still loading has no reason to do; `dropQuery` moves the observers itself.

Construct the client, recovery controller and coordinator together. React
StrictMode may repeat a state initializer; mutating an object retained by another
initializer can attach the client to a discarded coordinator. Provider tests must
mount a real query and prove both its initial read and its response to a change
hint, as well as checking connection cleanup.

Query functions, mutation callbacks, Axios responses, and session restoration
carry ownership stamps. Feature code that continues after an `await` must recheck
its captured stamp before changing a store or dispatching playback work. Use
`guardMutationCallbacks` for per-call mutation callbacks; an asynchronous callback
still needs a check after each awaited operation. Clearing a mutation cache does
not cancel callbacks already running.

Some writes change the writer's own access: creating, sharing or leaving a playlist
does. Such a mutation sets `meta.outlivesAccessChange` and stamps its requests with
`capturePrincipal()`. That stamp ends with the principal and not with an access
change, so the reset that the write causes does not discard its answer or the steps
after it. Reads always use `captureOwnership()`.

A temporary delivery failure retains the last authorized readable data, including
loaded pages and mirrors, while new protected reads wait for permission recovery.
An explicit reset, changed authorization fingerprint, or recovery denial purges
protected state and rejects late work from the prior generation. Recovery with
the same fingerprint retains the loaded data. Successful permission recovery is
separate from completing the resource reads needed to establish freshness.

The coverage inventory classifies the recovery endpoint as a protocol control.
It is excluded from resource-family refresh scheduling to avoid a recovery loop.

Images follow the same ownership rules. Mounted image readers share authenticated
Blob bytes through a catalog query, including album-cover routes whose URL stays
the same when the cover changes. Each renderer owns its object URL and revokes it
on replacement or unmount. Authorization resets remove the old bytes from the
view; confirmed denial also hides a retained image during the retry delay.
Palettes derive from those bytes, reject obsolete extraction results, and clear
with the other account-derived mirrors. Refreshing artwork does not replace the
playback queue.

The web shell shows no live-update status during routine refreshes; it reports
only a live-update outage. An outage starts when freshness becomes degraded and
ends only when the browser's live data is current again. Connecting and refreshing
continue an outage but do not start one, so a reconnect from a current state starts
an outage only if the ready deadline expires. The client counts an outage only while
the tab is visible and the device awake; in the desktop app, whose page stays
visible for playback, the window must also be shown and not minimised. After 15
seconds of that time it raises one warning toast; after 2 minutes it also adds an
entry to the notification bell and the admin bell. The entry exists only in that tab. Recovery closes the toast and
removes the entry without a message of its own. A refresh that is slow but never
fails is not an outage and shows nothing. A ready socket or successful recovery
snapshot alone does not mean the required resource reads finished.
The ready deadline is 10 seconds; health expires after 15 seconds without a valid
message. While visible and degraded, the client attempts HTTP recovery every
30 seconds and retries failed recovery with jittered backoff from 1 to 30 seconds.
These deadlines detect loss of freshness; they are not delivery guarantees.

A missing ready message or expired health deadline replaces the shared socket.
Swoole can retain a connection across worker reloads while losing the worker's
authentication and subscription maps. Sending another subscription on that
connection cannot restore its authentication. A new connection obtains a fresh
ticket and subscription identity. Explicit degraded-health messages keep the
existing connection alive while publication recovers.

## Inspecting the runtime

The existing server statistics HTTP endpoint and `app:server:stats --json` expose
`live_updates` for each worker. The per-worker operation reads in-memory diagnostics
without acquiring database services or disclosing subscription identities. The full
statistics request also observes Redis and can borrow pooled services; compare
warmed baselines through the same observer path.

| Field | Meaning |
| --- | --- |
| `projector_enabled` | This worker started the projection timer. |
| `last_successful_projection_check_age_ms` | Age of the last successful check, including empty or busy returns; it does not prove revisions advanced. |
| `last_successful_reconciliation_age_ms` | Age of the last successful authorization and revision read. |
| `max_subscription_read_age_ms` | Oldest successful read among this worker's current subscriptions. |
| `backlog_observed` | Whether a successful snapshot has observed the inbox. |
| `last_observed_oldest_pending_age_ms` | Backlog age at that observation; null means empty only when `backlog_observed` is true. |
| `projection_error_count`, `read_error_count` | Failures since this worker started. |
| `active_subscriptions` | Current subscriptions on this worker. |
| `pending_send_count` | Pending coalesced frames, excluding a send already in progress. |
| `slow_peer_close_count` | Connections closed for delivery overload. |

Null check or read ages mean no successful operation has been recorded. The
backlog observation is historical and does not advance with the clock. Use these
fields together: a recent empty-or-busy projection check cannot establish that
pending changes have been published.

## Verification

Run the frontend coverage and protocol suites with
`yarn --cwd ui/web test tests/live-updates`. Run the backend contract suites through
the [disposable test runner](../testing/backend-runners.md) with
`php scripts/test.php run backend tests/Unit/Shared/LiveUpdates`.
The shared fixtures must pass on both sides before a protocol change is integrated.

The AST census in `coverage.test.ts` checks actual query and direct-reader calls,
including import aliases, constant keys, generated overrides, and infinite variants.
It rejects both unclassified consumers and stale inventory entries. Each inventory
row records sources, audiences, mirrors, response-cache policy, key variants,
dependencies, and a nonempty `unitProofs` list. The test rejects empty
proof lists and verifies that the referenced proofs exist; it does not establish
end-to-end behavior by itself. Browser and capacity qualification remain separate
checkpoints in the [testing guide](../testing/live-updates.md#live-update-qualification).

The browser scenarios cover cross-client permissions and notifications, interrupted
delivery and wake, managed reload/restart, a real scan and worker ingestion, retained
song pages and the complete Timeline walk. Preview evidence and production-mode
capacity are distinct: the CI-image runner serves the built frontend with the real
login limiter and requires its own passing receipts. Follow the testing guide's
commands and evidence boundaries before claiming qualification.

The browser draft/audio scenario keeps newer local text while the user's own PATCH
is pending and an unrelated notification refreshes, then reconnects delivery. Remote
metadata conflict/deletion and preference conflict use component/coordinator and
hook proofs. Do not describe those as browser conflict scenarios or infer complete
coverage from an inventory row.

For a new stored source, also verify rollback, deletion, ownership changes, and
bulk writes against disposable PostgreSQL. For a new reader, verify local mutation
feedback, remote changes, inactive variants, recovery, and access removal. Editors must retain drafts; refreshing a profile
list must not apply a profile or restart playback.
