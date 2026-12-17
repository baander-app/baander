---
title: Retire Favorites for Love - Plan
type: feat
date: 2026-12-16
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Retire Favorites for Love - Plan

## Goal Capsule

- **Objective:** Members can mark any song, album, artist or movie they can see as a favorite, in the web app and through one API that the planned native apps and third-party clients can build on. Every favorite and every loved song or movie stored today survives the upgrade, unless its item no longer exists. A mark follows its item through catalog merges and goes when its item or account goes. Baander keeps one way to love an item instead of two.
- **Means:** love moves out of play history into one table per type in Activity (KTD1). Catalog serves a per-type API shaped like the movie one (KTD4, KTD5). Stored favorites migrate into love and the Favorites context goes (KTD7). The web wires it under the label Favorites (KTD9).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A change would remove or narrow a capability, or change an API or scope contract, beyond what KD1 to KD4 and the answer to Open Question 1 allow: record it for the lead and skip it.
  - A migration test shows a favorite or loved play row whose item exists that did not become a love: do not land the migration that drops its source.
  - U6 confirms a deadlock whose remedy needs changes anywhere other than Activity, the Catalog merge services' call into Activity's lock (KTD10) and the account deletion's cascade lock, for example in Playlist: land the passing tests, send the lead the evidence, and change nothing else.
  - Movie, concert and OAuth code is groundwork for planned features: keep it correct. `ui/rn` and Essentia stay untouched, and no file under `docker/prod/` changes.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, whose message carries the unit's checks and their results, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow). Order: see Sequencing.
- **Who finishes:** `ce-work` implements and verifies, with the postgres specialist's profile (`.agents/agents/postgres.md`) on U1, U2, U4 and U6. `ce-simplify-code` runs after U4 and after U6. `ce-code-review` runs over the whole change before it is declared complete, and its justified findings are applied. The lead lands each unit and edits ROADMAP.md.

---

## Product Contract

### Summary

Baander retires the Favorites context. Love becomes the one per-member mark on a song, album, artist or movie, kept in one table per type and set or unset through a per-type API like the movie one. A forward migration turns stored favorites and loved play rows into loves before their storage goes. Merges move loves and deletions remove them, and the web app gets music Favorites.

### Problem Frame

Two systems mark the items a member likes, and neither covers the need.

- **Favorites** (`src/Favorites`, table `user_favorites`, `/api/favorites`) covers songs, albums and artists. It keys an item by public ID without a foreign key, so a deleted item leaves a dangling favorite (ROADMAP, "dangling favorites after outright deletion"). Its album merge moves rows in an order that deadlocks with account deletion (ROADMAP, "Artist merges"). No web or Electron code calls it.
- **Love** is a `love` column on `media_activities`, the play history.
  - A song can be loved only through a play row that already exists, with a toggle (`POST /api/activity/love/{publicId}`) that is not idempotent and checks no visibility.
  - Albums and artists cannot be loved.
  - Movie love works through Catalog's `/api/user/movies/loved` endpoints, which write love-only rows into play history.
  - The table has no key per member and item, so one song can be loved twice. `updated_at`, which the lists sort by, moves on every play.
- **The web** shows no music favorites. The song menu's Love item does nothing (`ui/web/src/features/catalog/hooks/use-context-actions.tsx`), and the sidebar's Favorites links for music, TV and concerts fall through to `/music`. Movies already show working Favorites built on love.

The owner decided on 2026-12-16 that "the favorite domain should be retired, in favor of the activity domain that has the love function that replaces it", and settled the four questions under Key Decisions.

### Key Decisions

- KD1. **Album and artist love are added, so nothing Favorites offers is lost:** explicit set and unset, a visibility check per type, and handling for merged and removed albums and artists. (session-settled: user-approved — chosen over carrying only song favorites into love: album and artist favorites would have had no equivalent.) Governs R1, R5, R6, R8.
- KD2. **Love gets a per-type set and unset API like the movie one, with a state lookup and a paginated list per type; the song toggle is retired.** (session-settled: user-approved — chosen over the toggle on play rows: native apps need an explicit, idempotent call.) Governs R2, R3, R10.
- KD3. **Stored favorites migrate into love before `user_favorites` is dropped, matched by public ID.** (session-settled: user-approved — chosen over dropping the rows with the table: AGENTS.md protects local user data.) Governs R8.
- KD4. **The web wires love for songs, albums and artists and labels it "Favorites", as Movies does; "love" stays the backend term.** (session-settled: user-approved — chosen over a backend-only retirement that leaves the no-op Love item and the dead links.) Governs R12, R13, R14.

### Requirements

**Love**

- R1. A member can love and unlove any song, album, artist or movie they can see, without having played it. A member holds at most one love per item, stamped with the time it was set.
- R2. Each type has `PUT` and `DELETE /api/user/{songs,albums,artists,movies}/loved/{publicId}`, `GET …/loved/state` for up to 100 items, and `GET …/loved`. The list is paged by `page` and `limit` (at most 100), carries `meta.total`, and holds the loved items the member can see, newest love first. The movie endpoints keep their paths and bodies.
- R3. A repeated or concurrent set answers 200 and leaves one love. An unset answers 200 whether or not a love existed. An item the member cannot see, or that no longer exists, answers 404. No race with another set, a merge, an item deletion or an account deletion answers 500.
- R4. A delegated token reaches every love endpoint with the `library` scope, the scope that covered favorites.

**Merges and deletions**

- R5. An album merge, a duplicate-song fold and an artist merge move the source's loves to the item that survives. A member who loved both keeps one love, with the survivor's time.
- R6. Deleting a song, album, artist or movie, an artist removal included, deletes its loves. Deleting an account deletes its loves.
- R7. A merge and the deletion of an account whose plays and loves the merge moves both complete, without a deadlock.

**Stored data**

- R8. The upgrade makes every favorite and every loved play row whose item exists a love, with the earliest time known for it. Only those whose item no longer exists are dropped, and the migration prints how many.
- R9. Play history keeps every play. A row that carried only a love leaves play history, and history and recent rows still report whether their song or movie is loved.

**Retirement**

- R10. The Favorites context, `/api/favorites`, `user_favorites` and `POST /api/activity/love/{publicId}` are removed with every reference: wiring, scopes, OpenAPI and the generated client, tests and documentation.
- R11. `GET /api/activity/loved` is retired with the song toggle in U2 (owner, 2026-12-16, Open Question 1 (a)); the per-type lists replace it.

**Web**

- R12. Song, album and artist menus, and the album and artist page headers, offer "Add to Favorites" and "Remove from Favorites". A menu reads the state when it opens, as the movie menu does.
- R13. `/music/favorites` lists the member's favorite songs, albums and artists, page by page, and the music sidebar's Favorites link opens it.
- R14. The TV and concerts Favorites links leave the server's default sidebars, and the concerts link leaves the web schema; the TV schema has none. Sidebars that members saved stay as they saved them.
- R15. A love change, or a change to a loved item's title or cover, refreshes the member's open Favorites views and menu state without a reload.

### Acceptance Examples

- AE1. Covers R3. Races with a set, and what they leave:

  | Racing writer | The set answers | Afterwards |
  |---|---|---|
  | Another set of the same item | 200, as does the other | One love |
  | Album merge; the set names the source album | 404 | No love of the deleted album |
  | Album merge; the set names the target | 200 | One love; the merge completes |
  | Duplicate-song fold; the set names the kept song | 200 | One love; the fold completes |
  | Duplicate-song fold; the set names the duplicate, loved or not | 404 | No love of the deleted song; the fold completes |
  | Artist merge or removal; the set names the source or removed artist | 404 | No love of the deleted artist |
  | Song, album or movie deletion | 404 when the delete commits first; 200 when the set does | No love; the cascade removes one stored first |
  | Deletion of the member's account | 401 | Nothing |

- AE2. Covers R5. A member loved album A on day 1 and album B on day 3. A is merged into B. The member holds one love of B, dated day 3. Another member who loved only A now loves B, dated as their love of A.
- AE3. Covers R8. A member favorited song S at T1 and loved a play row of S that last changed at T2, later than T1. After the upgrade the member loves S once, dated T1. A favorite of a song deleted before the upgrade is counted in the migration's output and not carried over.
- AE4. Covers R9. A member loved movie M, then played it. Before the upgrade M has one play row typed `'love'`. Afterwards the row reads `'play'`, keeps its plays, and reports `love: true` in the history.

### Scope Boundaries

- TV series, episodes and concerts get no love. R14 removes their dead links instead.
- The lists filter by type through their paths and take no text filter.
- The movie API keeps its paths, bodies and field names, `favorited` included.
- Recommendation, smart playlists and analytics do not start reading love.
- The `skip` activity type, which nothing writes, stays as it is.

Considered and not built:

- **An unset that races a merge of its item deletes nothing, and the moved love stays on the survivor.** Re-resolving the item after an unset that deleted no row would need another read. The member sees the survivor in Favorites and can unset it. A member confused by it would reopen this.
- **A merge whose third attempt still meets a concurrent set fails**, as `ArtistFavoriteMerge` does today. Each retry needs another member to love the target within milliseconds of the merge. A logged failure would reopen this.
- **The lists walk the member's loves in batches to count the visible ones**, as the movie list does, instead of joining Activity's table in Catalog SQL. A list measured as slow for a large member would reopen this.
- **Saved sidebar configurations keep any TV or concerts Favorites link.** The editor lets members add any route, and rewriting their saved items would change their data.

#### Deferred to Follow-Up Work

- The contract audit of the remaining `->created(` call sites, whose OpenAPI 201 schema wraps a flat body (batch seven, Open Question 5). The favorites call site leaves with U4.
- Playlist rows in the account deletion's cascade order against an album merge, if U6 finds that a deadlock reaches them. Playlist owns those writes.
- The TV sidebar defaults' other links that have no route: networks, genres, watchlists and recommended.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One love table per type, owned by Activity.** `song_loves`, `album_loves`, `artist_loves` and `movie_loves` each hold `(<item>_id, user_id, loved_at timestamptz)`. Each has primary key `(<item>_id, user_id)`, one index `idx_<table>_user_id_loved_at_<item>_id`, and `ON DELETE CASCADE` foreign keys to the item and to `users`. The entities are read-only mappings with scalar `uuid` ids, declared in primary-key order. Their foreign keys are declared in `ActivityForeignKeys`. Every write is a DBAL statement, so nothing in the unit of work goes stale (`docs/solutions/runtime-errors/doctrine-cannot-update-a-loaded-entity-keyed-by-its-association-under-the-strict-uuid-type.md`). Movie love moves too, and `media_activities` loses `love`. Rejected:
  - Love columns on `media_activities`: no key per member and item, item keys that `SET NULL` and leave a love of nothing, and every love routed through play-history capture.
  - One table with an exclusive arc, as `watched_marks` has: viable, but it needs a surrogate key, nullable columns, a CHECK and partial indexes for per-type lists.

  The choice was close but needed no bake-off: both viable designs were already worked out, and what separates them is judgment, not further development.
- KTD2. **A set locks the item row before it inserts.** Catalog, which owns the item tables, opens the set's transaction, reads the visible item, and locks its row: a song `FOR SHARE`, an album, artist or movie `FOR KEY SHARE`. Activity then inserts with `INSERT … ON CONFLICT (<item>_id, user_id) DO NOTHING`.
  - A row missing under the lock answers 404.
  - A song needs the stronger lock because an album merge holds its songs only `FOR NO KEY UPDATE` (`SongPortInterface::lockInIdOrder`), which `FOR KEY SHARE` passes. A set of a duplicate the member already loves would then wait on the love row the fold moved, while the merge waits on the set's lock to delete the song: a deadlock. `FOR SHARE` waits for the merge instead and finds the duplicate gone. Whatever deletes an album, artist or movie locks its row `FOR UPDATE` first, so `FOR KEY SHARE` suffices there.
  - A foreign-key violation (23503) on the user means the account was deleted while the set waited, and answers 401, as a member's change of their own email address does in that case.
  - The foreign-key check alone comes too late: the love row exists before the check takes its lock, and an artist merge that locked the item in that gap would deadlock with the set.
  - The set needs no re-read and no 409, because its answer carries no stored row.
  - An unset reads the visible item as a set does, so an item the member cannot see answers 404, as the movie endpoint's `DELETE` does today. It then deletes by item and member, without a lock.
- KTD3. **Merges move loves with a delete and an update, never an insert.** One statement deletes the source's loves of members who also love the target, and the next points the rest at the target. Both run in a savepoint, retried up to three times on the table's primary-key violation, as `ArtistFavoriteMerge` does.
  - An `UPDATE` that leaves `user_id` unchanged queues no foreign-key check on `users`, unless the same transaction already modified that row (PostgreSQL 18, `RI_FKey_fk_upd_check_required` in `ri_triggers.c`). So a merge never waits on a member's row, provided it modifies each love row at most once.
  - An `INSERT … SELECT` would take `KEY SHARE` on each member's row and bring back the deadlock with account deletion that the ROADMAP records for `AlbumFavoriteMerge`.
  - The statements live in Activity's existing adapters, `AlbumActivityMerge::merge` and `::foldSong` and `ArtistActivityMerge::merge`. They run after the plays statements and before Catalog deletes the source.
  - Removals and deletions rely on the cascades and need no statement.
- KTD4. **Catalog serves the per-type API and owns visibility.** `MemberMovieLove` becomes one Catalog service for the four kinds. Activity pages a member's loved item ids through `LovePortInterface`; Catalog keeps the visible ones and builds the type's resource, as the movie list does today.
  - Songs use `SongPortInterface::findVisibleByUuids`. The Album and Artist ports gain the same method, the artist one through `CatalogReadScopeQuery`. `MovieDiscoveryReadInterface` gains a lookup by ids.
  - The scope comes from `LibraryReadScopeProviderInterface::current()`, which is unrestricted for an administrator, as Favorites' check was.
- KTD5. **The music endpoints copy the movie shapes.**
  - `PUT` and `DELETE` answer `{data: {<type>PublicId, favorited}}`.
  - The state lookup takes `<type>Ids`, at most 100 comma-separated public IDs, and answers `{data: {<publicId>: bool}}` for the visible ones.
  - The list answers a `PaginatedResponse` of `SongResource`, `AlbumResource` or `ArtistResource`.
  - Every answer carries `Cache-Control: private, no-store`.
  - Routes are named `member_<type>_love_{index,state,set,remove}` and map to the `library` scope, so no scope contract changes.

  One shape across the four kinds lets a client share its code.
- KTD6. **Play history reports love from the love tables.** `ActivityEnrichmentService` looks up a page's songs and movies in `song_loves` and `movie_loves`, one query per kind. `ActivityView` carries the result, and `ActivityResource.love` keeps its name and meaning. The `'love'` activity type goes:
  - the migration deletes love-only rows (`activity_type = 'love'`, no last play, no plays);
  - it retypes the remaining `'love'` rows, which are movies played after being loved, to `'play'`;
  - `MediaActivity` stops accepting `'love'`.

  `activityType` is a plain string with no enum, and no reader filters on it.
- KTD7. **Three forward migrations, one per landing that changes storage.**

  | Migration | Lands with | Does |
  |---|---|---|
  | Love tables | U1 | Creates the four tables, their capture triggers, and the love lines of `query_live_capture` (KTD8) |
  | Love from play history | U2 | Copies loved play rows into `song_loves` and `movie_loves`, deletes love-only rows, retypes the remaining `'love'` rows, drops `media_activities.love`, and recreates `media_activities`' capture triggers without it |
  | Favorites into love | U4 | Copies `user_favorites` into `song_loves`, `album_loves` and `artist_loves` by public ID, prints the count it could not match, and drops the table |

  - Each migration sets `lock_timeout` to 2 s, locks its source tables first, and has an irreversible `down()`, as `Version20261129221500` does.
  - A migrated love takes the earliest time known for it. For a favorite, that is its `created_at`. For loved play rows, it is the latest `updated_at` among the member's loved rows of the item, the order the movie Favorites page shows today.
  - Copying favorites only when the table is dropped picks up every favorite stored until then.
- KTD8. **Love changes publish to the `activity` family.**
  - Each love table gets the three statement triggers `watched_marks` has (`query_live_capture_users_statement`, scope route `user`).
  - `query_live_capture` gains one fan-out line per love table, so a catalog change to a loved item reaches the members who love it, as it reaches the members who played it through `media_activities` today. The replacement starts from the latest body of the function, today `migrations/Version20261031120000.php`.
  - `user_favorites` stays in `tests/Fixtures/LiveUpdates/capture-sources.json` as `excluded`, with its cascade entry, as `user_accent_colors` did, because `CaptureCoverageTest` still parses the initial migration.
- KTD9. **One web hook loves songs, albums and artists.**
  - It follows `ui/web/src/features/movies/hooks/use-movie-item-actions.ts`: read the state when the menu opens, `PUT` or `DELETE`, refresh the love views, and toast on failure, with the labels "Add to Favorites" and "Remove from Favorites".
  - The album and artist page headers show a toggle at all times, for which the movie pages have no precedent. It reads the state when the page shows it, is disabled until the state has loaded and while a write runs, and exposes its state to assistive technology (`aria-pressed`).
  - It calls the generated client (`.agents/rules/frontend.md`).
  - The music Favorites page has one tab per type. The tab is a URL parameter (`?tab=songs|albums|artists`, songs by default), and changing tabs starts at page 1, so a short list never opens on a page it does not have.
  - The movie hook and page stay as they are.

  Text that members and operators read (the web, the operator guide, console output) says "favorites". Developer documentation, code and API paths say "love".
- KTD10. **A deletion and a merge take a member's rows in one order.** U6 proves with race tests whether an album or artist merge can deadlock with the deletion of a member whose rows it moves, in three ways:
  - through a play row that the album merge modifies twice, once in the fold and once in the album move, which re-runs that row's foreign-key checks, `users` included;
  - through the merge taking a member's rows in several statements (each duplicate's fold, then the album move; or each artist action of a match apply, which runs them in one transaction), while the deletion takes them in one pass;
  - through the order in which the deletion's cascades reach plays and loves.

  The rule that removes all three is ordered locking on both sides:
  - a merge modifies each play and love row at most once;
  - before its first write, a merge locks every play and love row it will modify, one statement per table, each ordered by the table's key (id for plays; item, then member, for loves): plays, then `song_loves`, `album_loves` and `artist_loves`. Activity offers the call, and the Catalog merge services make it: `AlbumMergeService` before its folds, and `ArtistMergeService` in `lock` and `merge`. A match apply locks all its artist actions through `lock` before the first one, so one call covers them all;
  - an Activity implementation of `AccountDeletionCascadeLockInterface` locks a deleted member's plays and loves the same way, table by table in the same order, before the user row's DELETE, as `TranscodeAccountDeletionLock` does (`docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`).

  Each side then takes rows in one global order, so neither holds a row the other needs while waiting for one it holds. A merge never waits on a `users` row: a locking read creates no row version, and with each row modified once, no foreign-key check on `users` runs (KTD3).

### High-Level Technical Design

Who calls whom once U4 has landed:

```mermaid
flowchart LR
  Web["Web: love hook, music Favorites page"] --> API["Catalog: Member love controllers (songs, albums, artists, movies)"]
  Native["Native and third-party clients (library scope)"] --> API
  API --> Service["Catalog: member love service (visibility, item lock)"]
  Service --> Items[("songs, albums, artists, movies")]
  Service --> Port["Activity: LovePortInterface"]
  Port --> Loves[("song_loves, album_loves, artist_loves, movie_loves")]
  Merges["Catalog: AlbumMergeService, ArtistMergeService"] --> Adapters["Activity: AlbumActivityMerge, ArtistActivityMerge"]
  Adapters --> Plays[("media_activities")]
  Adapters --> Loves
  History["Activity: history and recent"] --> Enrich["ActivityEnrichmentService"]
  Enrich --> Loves
  Items -. "ON DELETE CASCADE" .-> Loves
  Users[("users")] -. "ON DELETE CASCADE" .-> Loves
  Loves -. "statement triggers, activity family" .-> Live["Live updates"]
```

A set, and where each race in AE1 is decided:

```mermaid
sequenceDiagram
  participant C as Catalog member love service
  participant I as Item row
  participant A as Activity love store
  participant L as Love table
  participant U as users row
  C->>C: read the item visible to the member (404 if none)
  C->>I: lock a song FOR SHARE, another item FOR KEY SHARE (waits for a merge or delete that holds the row)
  alt row gone under the lock
    C-->>C: 404
  else row held
    C->>A: set(member, kind, item)
    A->>L: INSERT … ON CONFLICT DO NOTHING (waits for an uncommitted love of the same key)
    L->>U: foreign-key check takes KEY SHARE (waits for an account deletion)
    alt account deleted meanwhile (23503 on the user)
      A-->>C: 401
    else
      A-->>C: stored or already loved: 200
    end
  end
```

### Assumptions

- "A paginated, filterable list per type" is met by one list per type, with the path as the filter.
- The music endpoints answer `favorited`, as the movie ones do, although "love" is the backend term (KD4, KTD5).
- The time of a love migrated from play rows is approximate: a play after the love moved `updated_at`.
- A member loves at most a few thousand items of one type, so walking loves in batches of 100 to count the visible ones stays fast enough (Scope Boundaries).
- No artist merge chain (A into B, then B into C) runs in one transaction. `ApplyMatchHandler::applyArtistActions` skips a target as a source, but nothing proves a chain unreachable. A chain would modify a love row twice (KTD3).
- The storage design and the PostgreSQL behaviours it relies on come from the postgres specialist's read-only review of 2026-12-16, which read PostgreSQL 18's `ri_triggers.c` and `CREATE TRIGGER` documentation. Nothing has run against a database yet; U1's and U2's tests are the first evidence.

### Roadmap and Batch Seven

For the lead's ROADMAP.md edits when the units land:

- "Favorites race" closes: `90ada5f64` fixed it, and U4 removes the code.
- In "Artist merges", the favorites clauses close: love rows have foreign keys, and merges never insert (KTD3). The recommendations clause and the pre-merge play write stay. U6's outcome decides what remains of the account deletion clause.
- "Dangling favorites after outright deletion" closes through the cascades (KTD1).
- Batch seven's Open Question 4, a favorite added for an album or artist that a merge is deleting, is absorbed: a set locks the item first and answers 404 (KTD2, U3).
- Batch seven's Open Question 5 narrows to the remaining `->created(` call sites (Deferred to Follow-Up Work).

### Risks & Dependencies

| Risk | Mitigation |
|---|---|
| An album merge and an account deletion deadlock across plays and loves, as favorites and plays can today | U6 proves it with race tests and fixes what it confirms (KTD10) |
| Another session adds a migration or replaces `query_live_capture` while this work is open | Take each version timestamp at landing, base the function on its latest body, and announce edits to the shared hot spots AGENTS.md lists: `migrations/`, `openapi.json`, the generated client, `deptrac.yaml`, `config/services.yaml`, `tests/Fixtures/`, `CONCEPTS.md` |
| A migration's locks queue behind a scan or block imports and sign-ins | `lock_timeout` 2 s; the migration fails and is rerun |
| A list walks every love of a large member | Accepted (Scope Boundaries); a slow list reopens it |
| The generated client changes in U2, U3 and U4, and conflicts with other sessions' regenerations | Regenerate once per unit, from the integrated tree, after `openapi.json` |

### Sequencing

```mermaid
flowchart LR
  U1 --> U2 --> U3 --> U4
  U3 --> U5
  U2 --> U6
  U4 --> U6
```

U1 to U4 land in order. U5 needs U3's endpoints and generated client and can be built alongside U4. U6 runs once U4 has removed favorites from the merge fixtures.

---

## Implementation Units

### U1. Love tables, love store and merges

**Goal:** Activity has the four love tables, a store that sets, unsets, reads and pages loves, and merge adapters that move loves. No production code writes loves yet.

**Requirements:** R1, R3, R5, R6, R7, R15; KTD1, KTD2, KTD3, KTD7, KTD8.

**Dependencies:** none.

**Files:**
- `migrations/Version<timestamp>.php` (new: the love tables migration)
- `src/Activity/Infrastructure/Doctrine/Entity/SongLoveEntity.php`, `AlbumLoveEntity.php`, `ArtistLoveEntity.php`, `MovieLoveEntity.php` (new)
- `src/Activity/Infrastructure/Doctrine/ActivityForeignKeys.php`
- `src/Activity/Application/Port/LovePortInterface.php`, `src/Activity/Application/Port/LoveKind.php` (new)
- `src/Activity/Infrastructure/Doctrine/LoveStore.php` (new)
- `src/Activity/Infrastructure/Doctrine/AlbumActivityMerge.php`, `ArtistActivityMerge.php`, and the docblocks of `src/Activity/Application/Port/AlbumActivityMergePortInterface.php` and `ArtistActivityMergePortInterface.php`
- `config/services.yaml`; `deptrac.yaml` (an `'Activity Love Contract'` layer for the port and the kind, allowed in Activity Infrastructure and Catalog Infrastructure)
- `tests/Fixtures/LiveUpdates/capture-sources.json` (four sources, eight parent cascades, the love tables in the first dependency rule)
- `tests/Integration/ReferentialIntegrityTest.php` (the eight delete rules)
- `tests/Integration/LoveStoreTest.php` (new), `tests/Integration/LoveSetRaceTest.php` (new)
- `tests/Functional/Activity/Infrastructure/Doctrine/AlbumActivityMergeTest.php`, `tests/Integration/ArtistMergeTest.php`, `tests/Integration/AlbumMergeRaceTest.php`, `tests/Integration/ArtistMergeRaceTest.php`, `tests/Fixtures/Catalog/AlbumMergeRace.php`, `tests/Fixtures/Catalog/ArtistMergeRace.php`
- `docs-book/part-2-developer-guide/contexts/activity.md`
- `.agents/skills/postgres-remediation/references/doctrine.md` (the lock and vendor now record Doctrine Migrations 3.10.0, not 3.9.9)

**Approach:**
1. The migration creates the tables, indexes and foreign keys with the names KTD1 gives, the triggers, and the replaced `query_live_capture` (KTD8).
2. The entities follow `PartyRoomMemberEntity` (composite key, scalar ids, read-only), and the foreign keys go into `ActivityForeignKeys`.
3. `LovePortInterface` takes a `LoveKind` (song, album, artist, movie) and offers set, unset, the loved ids among a list of ids, and a page of loved ids ordered by `loved_at` descending, then item id descending. Its docblock states KTD2's precondition: the caller holds the item's row lock in the open transaction. The store maps a 23503 on the user's key to an unauthenticated answer and one on the item's key to not found.
4. The merge adapters gain KTD3's statements through one savepoint-and-retry helper that matches the table's primary-key name on the violation's first line, as `ArtistFavoriteMerge::violatesOneFavorite` does. `foldSong` keeps `bool_or(love)` on play rows until U2.

**Patterns to follow:** `migrations/Version20261128122300.php` (the `watched_marks` table and triggers); `src/Favorites/Infrastructure/Doctrine/ArtistFavoriteMerge.php` (savepoint retry); `src/Catalog/Infrastructure/Doctrine/Repository/AlbumMatchStateRepository.php` (DBAL-only writes); `tests/Integration/FavoriteAddRaceTest.php` and `tests/Integration/AccountTokenLockOrderTest.php` (two-session races on a disposable schema).

**Test scenarios:**
- A set of an unloved item stores one row stamped with the set's time. A second set leaves the row and its time unchanged.
- A set waits on an uncommitted set of the same key in another session. After that commits, the waiting set stores nothing and the table holds one row. After a rollback instead, the waiting set stores its own row.
- An unset removes the row. An unset of an item that was never loved raises nothing.
- A set whose item row was deleted answers not found. A set waiting on a deletion of its member's account fails on the user's key and maps to unauthenticated.
- A page of loved ids follows `loved_at` descending, breaks a tie by item id, and honours offset and limit.
- Album merge (Covers AE2): a member who loved only the source now loves the target with the source love's time; a member who loved both keeps the target's love; no love names the source once it is deleted.
- Duplicate-song fold: the same for song loves. Two duplicates folding into one kept song leave one love per member.
- Artist merge: the same for artist loves. An artist removal deletes the artist's loves through the cascade.
- A set of the target that commits while an album merge runs: the merge retries, completes, and leaves one love.
- An account deletion of a member while an album merge holds that member's moved love row: both complete after the merge commits, with no 40P01. This is the love case of the ROADMAP's account deletion clause.
- Capture: a set and an unset each dirty the `activity` family for the member, and renaming a loved album dirties the members who love it (`tests/Integration/LiveUpdates/CommittedCaptureTest.php` checks the installed triggers).

**Verification:** the tests above pass. `DatabaseNamingConventionTest`, `ReferentialIntegrityTest`, `CaptureCoverageTest` and `CommittedCaptureTest` pass, and schema comparison is clean.

### U2. Play-history love moves to the love tables

**Goal:** movie love and the love state of history rows read and write the love tables. `media_activities` loses `love`, its love-only rows and the `'love'` type, and the song toggle is retired.

**Requirements:** R1, R2 (movies), R3, R9, R10, R11; KTD2, KTD6, KTD7.

**Dependencies:** U1. Open Question 1 is answered: U2 retires `GET /api/activity/loved` (R11).

**Files:**
- `migrations/Version<timestamp>.php` (new: love from play history)
- `src/Activity/Domain/Model/MediaActivity.php`, `src/Activity/Domain/Repository/MediaActivityRepositoryInterface.php`, `src/Activity/Infrastructure/Doctrine/Entity/MediaActivityEntity.php`, `src/Activity/Infrastructure/Doctrine/Repository/MediaActivityRepository.php`
- `src/Activity/Application/Command/ToggleLoveCommand.php`, `src/Activity/Application/CommandHandler/ToggleLoveHandler.php` (deleted)
- `src/Activity/Infrastructure/Doctrine/MovieLove.php`, `src/Activity/Application/Port/MovieLovePortInterface.php` (deleted; `LovePortInterface` replaces them)
- `src/Catalog/Infrastructure/MemberMovieLove.php` (the love port, and the movie row lock in the set's transaction), with the movie lock method on the Catalog movie port and repository
- `src/Activity/Infrastructure/Doctrine/AlbumActivityMerge.php` (the fold no longer reads `love`)
- `src/Activity/Infrastructure/ActivityEnrichmentService.php`, `src/Activity/Application/DTO/ActivityView.php`, `src/Activity/Interface/Resource/ActivityResource.php`
- `src/Activity/Interface/Controller/ActivityController.php`, `src/Activity/Application/Port/ActivityPortInterface.php`, `src/Activity/Infrastructure/ActivityService.php`
- `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`
- `config/services.yaml`, `deptrac.yaml` (the `'Activity Movie Love Contract'` layer goes)
- `openapi.json`, `ui/web/src/shared/api-client/gen/`
- `tests/Fixtures/LiveUpdates/capture-sources.json` (`media_activities` without `love`; `movie_loves` replaces `MovieLove.php` among its readers); `ui/web/src/features/catalog/live-coverage.ts` (the movie love views read `movie_loves`)
- `tests/Integration/LoveFromPlayHistoryMigrationTest.php` (new)
- `tests/Functional/Controller/ActivityHistoryMovieLoveTest.php`, `tests/Functional/Controller/ActivityControllerTest.php`, `tests/Integration/MemberMovieFeaturesPersistenceTest.php`, `tests/Functional/Activity/Infrastructure/Doctrine/AlbumActivityMergeTest.php`, `tests/Functional/Activity/Infrastructure/Doctrine/ListeningHistoriesTest.php`, `tests/Unit/Activity/Domain/Model/MediaActivityTest.php`, `tests/Unit/Activity/Interface/Resource/ActivityResourceTest.php`, `tests/Unit/Activity/Interface/Controller/ActivityControllerSecurityTest.php`, `tests/Unit/Activity/Application/CommandHandler/ToggleLoveHandlerTest.php` (deleted), `tests/Unit/Catalog/Interface/Controller/MemberMovieLoveControllerTest.php`, `tests/Unit/Shared/Infrastructure/Security/MutationRouteInventoryTest.php`
- Every other test that writes or reads `love` on play rows; search `tests/` for `love` and `setLove`.
- `docs-book/part-2-developer-guide/contexts/activity.md`, `src/Activity/README.md`, `docs-book/part-2-developer-guide/architecture/context-map.md`, `CONCEPTS.md` ("Movie Love" points at the love store)

**Approach:**
1. The migration follows KTD7's second row. It drops and recreates `media_activities`' two capture triggers around the column change, as `migrations/Version20261130175000.php` does for another table, and the capture triggers of `song_loves` and `movie_loves` around the copy, as `Version20261129221500` does for `user_settings`, so the move publishes nothing.
2. `MemberMovieLove` keeps the movie API's paths, bodies and answers. Its list now orders by `loved_at`, so a play no longer moves a movie up the Favorites page.
3. `ActivityResource.love` comes from the enrichment service (KTD6).
4. The toggle's route, command and handler go, and so does `GET /api/activity/loved` (R11); `ScopeRouteMap` and `MutationRouteInventoryTest` follow the routes that remain.

**Patterns to follow:** `migrations/Version20261129221500.php` with `tests/Integration/AccountPreferenceConsolidationMigrationTest.php` (an irreversible data move, with triggers dropped and recreated).

**Test scenarios:**
- The migration test seeds a disposable schema migrated up to the previous version:
  - two loved play rows of one song with different `updated_at`;
  - a love-only movie row;
  - a movie row typed `'love'` that has plays (Covers AE4);
  - an unloved love-only row;
  - a loved row whose song and movie are both NULL.

  After the migration, `song_loves` and `movie_loves` hold exactly the expected rows, each with the latest `updated_at` to the microsecond. The love-only rows are gone, the played `'love'` row reads `'play'` and keeps its counts, `media_activities.love` is gone, and the move published nothing to `query_change_inbox`.
- A member loves a movie without playing it, loves it again, and unloves it. The answers and the state match the movie API before the change, and no play row is written.
- A member loves a movie and plays it: history lists one row, typed `'play'`, with `love: true`. Unloving it flips `love` and leaves the play.
- A loved, unplayed movie stays out of `/api/activity/history` and its `meta.total` (`ActivityHistoryMovieLoveTest`).
- The movie Favorites list orders by love time. Playing a loved movie leaves the order unchanged.
- `POST /api/activity/love/{publicId}` no longer routes, and `openapi.json` no longer lists it.
- A duplicate-song fold still sums plays and keeps the latest last play without a `love` column.

**Verification:** the tests above, the Activity unit and functional tests, and the album merge tests pass. `openapi.json` and the generated client are regenerated and checked.

### U3. Member love API for songs, albums and artists

**Goal:** songs, albums and artists have the per-type love endpoints, served by one Catalog member love service for all four kinds.

**Requirements:** R1, R2, R3, R4; KD1, KD2; KTD2, KTD4, KTD5.

**Dependencies:** U2.

**Files:**
- `src/Catalog/Application/Port/MemberMovieLoveInterface.php` and `src/Catalog/Infrastructure/MemberMovieLove.php`, generalized into one member love port and service (renamed)
- `src/Catalog/Interface/Controller/MemberSongLoveController.php`, `MemberAlbumLoveController.php`, `MemberArtistLoveController.php` (new); `MemberMovieLoveController.php` (shares the parsing of the state lookup's ids)
- `src/Catalog/Application/Port/AlbumPortInterface.php`, `ArtistPortInterface.php` and their services and repositories (visible lookup by ids); `src/Catalog/Application/Port/MovieDiscoveryReadInterface.php` and `src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php` (lookup by ids); a row lock for love on the song, album, artist and movie ports
- `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`
- `config/services.yaml`, `deptrac.yaml`
- `openapi.json`, `ui/web/src/shared/api-client/gen/`
- `tests/Unit/Catalog/Interface/Controller/MemberSongLoveControllerTest.php`, `MemberAlbumLoveControllerTest.php`, `MemberArtistLoveControllerTest.php` (new)
- `tests/Functional/Controller/MemberMusicLoveTest.php` (new)
- `tests/Integration/LoveSetRaceTest.php` (the set's races through the service)
- `tests/Functional/Controller/PageParameterTest.php`, `tests/Unit/Shared/Infrastructure/Security/MutationRouteInventoryTest.php`
- `docs-book/part-2-developer-guide/contexts/catalog.md` (a love section beside the movie endpoints), `docs-book/part-2-developer-guide/development/api-reference.md`, `CONCEPTS.md` ("Love" replaces "Movie Love": a member's mark on a song, album, artist or movie, which the web calls Favorites)

**Approach:**
1. The service resolves the item under the member's scope, opens a transaction, locks the item row and calls the love port (KTD2). The list and state follow `MemberMovieLove`'s batching.
2. A song resource is built as `SongController::index` builds it, an album resource as `AlbumController::index` does, and an artist resource as `ArtistResource` does.
3. Each controller mirrors `MemberMovieLoveController`: its OpenAPI attributes, `QueryParameters::page`, the state lookup's 100-id and pattern checks, and `privateResponse`.

**Test scenarios:**
- `PUT` of a visible song answers 200 `{data: {songPublicId, favorited: true}}`, and a second `PUT` answers the same and leaves one love. The same holds for an album and an artist.
- `PUT` of a song in a library the member cannot access answers 404; so does a public ID that names no song.
- `DELETE` answers 200 `{…, favorited: false}`, whether or not the item was loved. `DELETE` of an item the member cannot see answers 404, as the movie endpoint does.
- The state lookup maps each visible id to its love state and omits invisible ones. 101 ids, or a malformed id, answers 400.
- The list pages by `page` and `limit`, newest love first, with `meta.total`. After the member loses access to a library, its items leave both the items and the total. An administrator sees every loved item.
- Artist visibility: an artist credited only on an album or song in an accessible library is visible; one with no visible credit answers 404.
- A delegated token with the `library` scope reaches every love route; one without it gets 403 `insufficient_scope`.
- Covers AE1: a `PUT` of an album that a merge is deleting answers 404 and leaves no love; a `PUT` of a duplicate song the member already loves, while an album merge folds it, answers 404 and the merge completes; a `PUT` during the deletion of the member's account answers 401; concurrent `PUT`s answer 200 and leave one love.
- Every answer carries `Cache-Control: private, no-store`.

**Verification:** the tests above, `ScopeRouteInventoryTest`, `MutationRouteInventoryTest`, `PageParameterTest`, and the movie love tests pass. `openapi.json` and the generated client are regenerated and checked.

### U4. Favorites retired

**Goal:** stored favorites become loves, and the Favorites context, its table, routes and every reference to them are gone.

**Requirements:** R8, R10; KD3; KTD7, KTD8.

**Dependencies:** U3.

**Files:**
- `migrations/Version<timestamp>.php` (new: favorites into love)
- `src/Favorites/` (deleted, all 22 files)
- `src/Catalog/Infrastructure/AlbumMergeService.php`, `src/Catalog/Infrastructure/ArtistMergeService.php` (the Favorites ports go), with the docblocks and text that name favorites in `src/Catalog/Application/Port/AlbumMergePortInterface.php`, `ArtistMergePortInterface.php`, `SongPortInterface.php` and `src/Catalog/Domain/Repository/SongRepositoryInterface.php`
- `config/services.yaml`, `config/packages/nelmio_cors.yaml`, `config/packages/monolog.yaml`, `src/Shared/Infrastructure/Logging/BoundedContextLoggerPass.php`
- `deptrac.yaml`: the Favorites layers, graph group and ruleset, the Catalog Infrastructure allowances, and with them the two unused `'Favorites Interface'` allowances
- `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php` (the favorites routes and the comment that lists them)
- `openapi.json`, `ui/web/src/shared/api-client/gen/`
- `tests/Fixtures/LiveUpdates/capture-sources.json` (`user_favorites` excluded, its cascade entry kept); `ui/web/src/features/catalog/live-coverage.ts` and `ui/web/src/features/layout/live-coverage.ts` (`user_favorites` leaves every list)
- Deleted: the 13 Favorites test files under `tests/Unit/Favorites/`, `tests/Functional/Favorites/`, `tests/Functional/Controller/FavoritesControllerTest.php`, `tests/Integration/FavoriteAddRaceTest.php` and `FavoriteAddRequestRaceTest.php`, and the fixture `tests/Fixtures/Favorites/favorite-add.php`
- Changed: `tests/Functional/Controller/AlbumMergeTest.php`, `tests/Integration/AlbumMergeRaceTest.php`, `tests/Integration/ArtistMergeTest.php`, `tests/Integration/ArtistMergeRaceTest.php`, `tests/Fixtures/Catalog/AlbumMergeRace.php`, `ArtistMergeRace.php`, `MatchApplyRace.php`, `tests/Unit/Catalog/Infrastructure/AlbumMergeServiceTest.php`, `tests/Unit/Catalog/Application/CommandHandler/Artist/DeleteArtistHandlerTest.php`, `tests/Integration/ReferentialIntegrityTest.php` (the `user_favorites` entries and its user-deletion case), `tests/Integration/CoveredIndexPersistenceTest.php`, `tests/Functional/Controller/PageParameterTest.php`, `tests/Unit/Shared/Infrastructure/Security/MutationRouteInventoryTest.php`, `tests/Unit/Auth/Infrastructure/Security/OAuth/DpopProofValidatorTest.php` (its sample URL), `scripts/backend-test-weights.json`
- `tests/Integration/FavoritesToLoveMigrationTest.php` (new)
- Documentation: `docs-book/part-2-developer-guide/contexts/favorites.md` (deleted), `contexts/README.md`, `contexts/activity.md`, `contexts/catalog.md`, `contexts/catalog-inventory.md`, `contexts/catalog-matching.md`, `architecture/overview.md`, `architecture/context-map.md`, `getting-started/phpstorm.md`, `testing/conventions.md`, `testing/README.md`, `testing/worker-runner-setup.md`, `development/adding-a-feature.md`, `src/Catalog/README.md`, `STRATEGY.md` (Track 3's context list), `CONCEPTS.md` ("Duplicate song": plays and loves move)

**Approach:**
1. The migration follows KTD7's third row. A favorite of an item already loved keeps the earlier of the two times (`ON CONFLICT … DO UPDATE` with `LEAST`). Taking `ACCESS EXCLUSIVE` on `user_favorites` and the love tables first means no concurrent writer meets its inserts' foreign-key locks.
2. The merge services lose their Favorites ports; Activity's adapters already move loves (U1).
3. The testing pages pick a new worked example. The member love controller and its race test have the same shape as the favorites ones and suit it.
4. The operator guide's "favorites" stays wherever it describes what members see (KTD9). Pages that name the Favorites context, its ports or `user_favorites` change.

**Test scenarios:**
- The migration test seeds a disposable schema migrated up to the previous version:
  - a song favorite at T1 of a song the same member already loves at T2, later than T1 (Covers AE3);
  - an album favorite and an artist favorite;
  - a favorite whose public ID matches no item.

  Afterwards the love tables hold exactly the expected rows: the song love dated T1, and the album and artist loves dated by their `created_at`. The unmatched favorite is gone, the printed count is 1, and `user_favorites` is gone.
- An album merge, a duplicate-song fold and an artist merge pass their existing tests with loves in place of favorites.
- `/api/favorites/` no longer routes, and `openapi.json` names no favorites operation or schema.
- Deptrac, `CaptureCoverageTest`, `CommittedCaptureTest`, the web live-coverage tests, `ReferentialIntegrityTest`, `ScopeRouteInventoryTest` and `MutationRouteInventoryTest` pass without any Favorites entry.

**Verification:** the tests above and the full Catalog merge suites pass. `git grep -n -F -e 'App\Favorites' -e user_favorites -e /api/favorites -- src config tests` finds only the excluded capture entry. The docs build (`make docs`) succeeds.

### U5. Music Favorites in the web app

**Goal:** members add and remove favorite songs, albums and artists from their menus and headers, and browse them on a music Favorites page.

**Requirements:** R12, R13, R14, R15; KD4; KTD9.

**Dependencies:** U3 (endpoints and generated client).

**Files:**
- `ui/web/src/features/catalog/hooks/use-love-actions.ts` (new) and its test
- `ui/web/src/features/catalog/hooks/use-context-actions.tsx` (the no-op `toggleLove` goes) and `hooks/__tests__/use-context-actions.test.ts`
- `ui/web/src/features/catalog/components/menus/SongContextMenu.tsx`, `AlbumContextMenu.tsx`, `ArtistContextMenu.tsx`, and their tests under `menus/__tests__/`
- `ui/web/src/features/catalog/components/AlbumHeader.tsx`, `ui/web/src/features/catalog/pages/ArtistDetailPage.tsx`
- `ui/web/src/features/catalog/pages/MusicFavoritesPage.tsx` (new) and its test; `ui/web/src/features/layout/routes.tsx`
- `ui/web/src/features/layout/schemas/concerts-sidebar.ts` (its Favorites link goes); `src/UserPreference/Infrastructure/SidebarConfigAdapter.php` (the TV and concerts Favorites defaults go); `tests/Functional/Controller/SidebarConfigControllerTest.php` (pins the music, TV and concerts defaults)
- `ui/web/src/features/catalog/live-descriptors.ts`, `ui/web/src/features/catalog/live-coverage.ts`, `ui/web/tests/live-updates/descriptors.test.ts`
- `ui/web/tests/e2e/catalog/favorites.spec.ts` (new) and its fixture

**Approach:**
1. The hook takes a kind and a public ID and follows KTD9. The song menu's item calls it in place of `toggleLove`. The album and artist menus gain the item, and the album header and the artist page's action row gain a toggle.
2. The page follows `ui/web/src/features/movies/components/MemberMoviesPage.tsx` for paging and empty text, with one tab per type and the catalog's existing song rows, album cards and artist cards (`ui/DESIGN.md`).
3. The new query keys join the `activity` family matcher, and the `catalog.activity` live-coverage entry gains the three love tables, the readers and the consumers.

**Execution note:** read `.agents/rules/frontend.md` and `ui/DESIGN.md` first. Check text wrapping of the new labels in the fallback font as well as the web font.

**Test scenarios:**
- Opening a song menu reads the song's state once. The item reads "Add to Favorites", turns into "Remove from Favorites" after a successful `PUT`, and the love views refresh. A failed write shows "Could not update Favorites. Try again." and leaves the label.
- The item is disabled until the state has loaded and while a write runs.
- The album and artist menus do the same for their kind.
- The album header's and the artist page's toggle reads the state when the page renders, stays disabled while it loads, and sets `aria-pressed` once it has. A failed lookup leaves it disabled. A change made from the menu updates the toggle without a reload.
- `/music/favorites` shows the three tabs. Each pages through its list and shows its empty text when the member loves nothing of that type. Opening `/music/favorites?tab=albums&page=2` shows the second page of albums; switching to songs shows their first page.
- The music sidebar's Favorites link opens `/music/favorites`. The server's default TV and concerts sidebars carry no Favorites link.
- The descriptor test matches each new key to exactly one family. The coverage test accepts the new source tables.
- End to end, against the preview: a member favorites a song, an album and an artist, finds each on `/music/favorites`, and removes one from its menu; a member without access to the library sees the empty texts.

**Verification:** the unit tests above, `yarn typecheck`, `yarn lint`, the live-update tests, and the new end-to-end spec against `make preview-url` pass.

### U6. Merges and account deletion take a member's rows in one order

**Goal:** an album or artist merge and the deletion of a member whose plays and loves it moves both complete, with no 40P01.

**Requirements:** R7; KTD3, KTD10.

**Dependencies:** U2, U4.

**Files:**
- `tests/Integration/AccountDeletionMergeLockTest.php` (new)
- `src/Activity/Infrastructure/Doctrine/AlbumActivityMerge.php`, `ArtistActivityMerge.php`, with the lock call on `src/Activity/Application/Port/AlbumActivityMergePortInterface.php` and `ArtistActivityMergePortInterface.php`
- `src/Catalog/Infrastructure/AlbumMergeService.php`, `src/Catalog/Infrastructure/ArtistMergeService.php` (the call into that lock before the first write)
- `src/Activity/Infrastructure/Doctrine/ActivityAccountDeletionLock.php` (new, once any case is confirmed), with the wiring that lets `PartyAccountDeparture` call more than one `AccountDeletionCascadeLockInterface`
- `docs-book/part-2-developer-guide/contexts/auth-account-security.md` (the account writers' lock order)

**Execution note:** test-first. Each scenario must fail before its fix. A scenario that cannot be made to fail stays as a regression test, and its path changes no code.

**Approach:**
1. Race the deletion of a member who played only a duplicate song against the album merge that folds it, while the merge holds the play row it has modified twice (KTD10, first case).
2. Race the deletion of a member who has a play of a folded duplicate and a play of a song the album move carries, with their ids in both orders, while the merge is paused between the folds and the album move. Race a match apply that merges two artists whose plays and loves the deleted member holds, with the deletion between the two merges (KTD10, second case).
3. Race the deletion of a member whose plays and loves an album merge moves, once with the merge paused after its plays statements and once after its loves statements (KTD10, third case). The cascades reach the tables in the order of their triggers' names, which carry OIDs and differ between installations, so a pass must not depend on this installation's order.
4. Fix each confirmed case with KTD10's ordered locking, in Activity and the Catalog merge services' call into it.

**Patterns to follow:** `src/Transcode/Infrastructure/Doctrine/TranscodeAccountDeletionLock.php` with `tests/Integration/AccountDeletionTranscodeLockTest.php`.

**Test scenarios:**
- A member played only the duplicate song. Their account deletion runs while the album merge holds the folded play row: both complete, the merge's plays land on the kept song, and the member's rows are gone.
- A member has a play of a folded duplicate and a play of a song the album move carries, with their ids in either order. The account deletion runs while the merge is paused between the folds and the album move: both complete.
- A match apply merges two artists whose plays and loves the member holds. The account deletion runs between the two merges: both complete.
- A member's play and love rows are moved by an album merge. The account deletion runs between the merge's plays and loves statements: both complete.
- The same for an artist merge.
- An album merge with no member being deleted keeps today's results (the existing merge suites).

**Verification:** the new race tests pass repeatedly (at least 20 runs each), and the album merge, artist merge and account deletion suites pass.

---

## Verification Contract

| Units | Commands and evidence |
|---|---|
| U1 | `php scripts/test.php run functional tests/Integration/LoveStoreTest.php tests/Integration/LoveSetRaceTest.php tests/Integration/AlbumMergeRaceTest.php tests/Integration/ArtistMergeRaceTest.php tests/Integration/ArtistMergeTest.php tests/Integration/ReferentialIntegrityTest.php tests/Integration/DatabaseNamingConventionTest.php tests/Integration/LiveUpdates/CommittedCaptureTest.php tests/Functional/Activity/`; `php scripts/test.php run unit tests/Unit/Shared/LiveUpdates/CaptureCoverageTest.php tests/Unit/Activity/` |
| U2 | `php scripts/test.php run functional tests/Integration/LoveFromPlayHistoryMigrationTest.php tests/Integration/MemberMovieFeaturesPersistenceTest.php tests/Functional/Controller/ActivityHistoryMovieLoveTest.php tests/Functional/Controller/ActivityControllerTest.php tests/Functional/Controller/AlbumMergeTest.php tests/Functional/Activity/`; `php scripts/test.php run unit tests/Unit/Activity/ tests/Unit/Catalog/ tests/Unit/Shared/`; the OpenAPI export's `--check` (`docs-book/part-1-operator-guide/commands/app-export-openapi-spec.md`) and `yarn --cwd ui/web generate:check` |
| U3 | `php scripts/test.php run functional tests/Functional/Controller/MemberMusicLoveTest.php tests/Integration/LoveSetRaceTest.php tests/Functional/Controller/PageParameterTest.php`; `php scripts/test.php run unit tests/Unit/Catalog/ tests/Unit/Auth/Infrastructure/Security/OAuth/ tests/Unit/Shared/Infrastructure/Security/`; the OpenAPI `--check` and `yarn --cwd ui/web generate:check` |
| U4 | `php scripts/test.php run functional tests/Integration/FavoritesToLoveMigrationTest.php tests/Functional/Controller/AlbumMergeTest.php tests/Integration/AlbumMergeRaceTest.php tests/Integration/ArtistMergeTest.php tests/Integration/ArtistMergeRaceTest.php tests/Integration/ReferentialIntegrityTest.php tests/Integration/CoveredIndexPersistenceTest.php tests/Integration/LiveUpdates/CommittedCaptureTest.php`; `php scripts/test.php run unit tests/Unit/`; `yarn --cwd ui/web test tests/live-updates`; the OpenAPI `--check`, `yarn --cwd ui/web generate:check`, `make docs` |
| U5 | `yarn --cwd ui/web test` on the changed hooks, menus, pages and `tests/live-updates`; `yarn --cwd ui/web typecheck`; `yarn --cwd ui/web lint`; `php scripts/test.php run functional tests/Functional/Controller/SidebarConfigControllerTest.php`; after `make preview-up` (in the background, without `timeout`), `E2E_BASE_URL="$(make preview-url)"` with the new favorites spec and `tests/e2e/movies/movie-experience.spec.ts` |
| U6 | `php scripts/test.php run functional tests/Integration/AccountDeletionMergeLockTest.php` failing before each fix and passing after, 20 runs; the album merge, artist merge and account deletion integration tests |
| Every unit with PHP under `src/` or `tests/` | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'`, `composer check:imports`, `composer deptrac` |
| Every unit with a migration | `doctrine:schema:validate` on the migrated test database; the migration's test on PostgreSQL 18 in the CI image |

## Definition of Done

- U1 to U6 have landed on `master` and are pushed to both remotes. Each passed its verification above on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit message names the checks and their results.
- `GET /api/activity/loved` is gone with the song toggle (R11).
- No favorite or loved play row whose item existed was lost: the migration tests show it, and on the persistent instance the migrations' printed counts are reported to the owner with the upgrade.
- Code, tests, comments and docblocks cite no plan ids; they state behaviour in plain words.
- No experiment or abandoned attempt remains in the diff.
- `ce-simplify-code` ran after U4 and after U6, and `ce-code-review` over the whole change; their justified findings are applied.
- `ce-compound` ran for each verified learning that qualifies, at least the merge rule of KTD3 once U1's race tests confirm it, and whatever U6 proves.
- The lead's ROADMAP.md edits follow "Roadmap and Batch Seven".

## Open Questions

1. **`GET /api/activity/loved`, which lists the member's loved play rows unpaginated.** The owner retired the song toggle but did not decide this endpoint, and once love leaves `media_activities` it must either go or be served another way. No web or Electron code calls it; the web only invalidates its cache key. Options:
   - (a) retire it with the toggle in U2. The per-type lists replace it, and they also cover albums, artists and songs never played.
   - (b) keep it, served from the love tables: the member's play rows whose song or movie is loved, as today.

   Recommended: (a). Its rows are play history, so it cannot list album or artist love, nor a song loved before being played, and keeping it leaves two ways to read the same state.

   **Answered by the owner on 2026-12-16: (a).** U2 retires it with the toggle.

## Sources

- Owner decisions of 2026-12-16 (Key Decisions); `docs/plans/2026-12-16-1942-fix-roadmap-batch-seven-plan.md` (Open Questions 4 and 5; U5's favorites race fix, `90ada5f64`).
- Favorites: `src/Favorites/Infrastructure/FavoritesService.php`, `FavoriteTargetAccess.php`, `Doctrine/AlbumFavoriteMerge.php`, `Doctrine/ArtistFavoriteMerge.php`; `migrations/Version20261017000000.php` (`user_favorites`).
- Love: `src/Activity/Infrastructure/Doctrine/MovieLove.php`, `MovieActivityWrite.php`, `AlbumActivityMerge.php`, `ArtistActivityMerge.php`; `src/Activity/Interface/Controller/ActivityController.php` (`love`, `loved`); `src/Catalog/Infrastructure/MemberMovieLove.php`; `src/Catalog/Interface/Controller/MemberMovieLoveController.php`.
- Merges and locks: `src/Catalog/Infrastructure/AlbumMergeService.php`, `ArtistMergeService.php`; `CONCEPTS.md` ("Catalog lock order"); `docs-book/part-2-developer-guide/contexts/auth-account-security.md` (account writers' lock order, `f82e9f7c0`); `src/Shared/Application/Port/AccountDeletionCascadeLockInterface.php`.
- Live updates: `migrations/Version20261030210000.php`, `migrations/Version20261031120000.php`, `tests/Unit/Shared/LiveUpdates/CaptureCoverageTest.php`, `ui/web/tests/live-updates/coverage.test.ts`.
- Web: `ui/web/src/features/movies/hooks/use-movie-item-actions.ts`, `ui/web/src/features/movies/pages/MovieFavoritesPage.tsx`, `ui/web/src/features/layout/hooks/use-sidebar-config.ts`, `src/UserPreference/Infrastructure/SidebarConfigAdapter.php`.
- Learnings: `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`, `docs/solutions/runtime-errors/doctrine-cannot-update-a-loaded-entity-keyed-by-its-association-under-the-strict-uuid-type.md`, `docs/solutions/runtime-errors/doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md`.
- PostgreSQL 18: `src/backend/utils/adt/ri_triggers.c` (`RI_FKey_fk_upd_check_required`) and the `CREATE TRIGGER` reference, read by the postgres specialist on 2026-12-16.
