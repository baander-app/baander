---
title: Every play counts once - Plan
type: fix
date: 2026-12-26
topic: lost-plays
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Every play counts once - Plan

## Goal Capsule

- **Objective:** A member's play counts match what they listened to, also when an app reports several plays at once and while an administrator merges albums or artists.
- **Means:** The database holds one play row per member and song, and each play is added while its row is locked (KTD1, KTD2).
- **Authority:** Requirements govern behavior, KTDs govern the mechanism, units override neither.
- **Execution profile:** One landing on `master`, one commit per unit, in order. The implementing agent runs the checks, the code review and the landing.
- **Stop conditions:** Stop and report if a race test shows a deadlock between a play, a merge and an account deletion that the lock order of KTD6 does not remove.

## Product Contract

### Summary

Plays of one song that arrive together are all counted, in one row per member and song.
A play recorded while its song or album is merged is either counted on the surviving item or refused, and never accepted and then lost.

### Problem Frame

A music app that was offline sends its stored plays when it reconnects, often several at a time.
On 2026-12-26, 20 plays of one song sent one after another to a preview raised its count by 20.
The same 20 sent ten at a time raised it by 14, and all 20 requests were answered with success.
The count feeds the most-played lists, the recommendations and the administrator's statistics.

`RecordPlayHandler` reads the member's row, adds one in PHP and writes the total back, so two plays that read the same total store it once.
Nothing forbids two rows for one member and song either: two first plays can create both, and later reads pick one.
A play that overlaps an album merge can overwrite the total the merge added up.

### Requirements

**Recording a play**

- R1. Every play that the server accepts raises the member's count of that song by one, however many arrive at the same time.
- R2. A member has one play row per song, and its ID and public ID stay the same from the first play on.
- R3. The last play, its platform and its player follow the rule of today: a play with an earlier time raises the count and leaves them as they are.
- R4. A play does not wait for a scan or an import that is writing the song.
- R5. A play of a song that no longer exists is refused: `POST /api/activity/play` answers 404, and `scrobble` leaves it out and records the others. A `scrobble` with no song left answers error 70, as one with only unknown songs does today. Today such a play is stored without a song.
- R6. A first play that names an album or artist which was deleted or merged meanwhile is counted. Its row then carries the song's current album, or no artist. A later play leaves the row's album and artist as they are.

**Merges**

- R7. A merge adds the plays of a duplicate song to the kept song, including a play of either song that commits while the merge runs.
- R8. A play recorded after an artist or album merge never brings back the merged artist or album.

**Existing data**

- R9. The migration combines the rows that a member already has for one song, as a merge combines them, before it forbids a second row.

### Acceptance Examples

- AE1. **Covers R1, R2.** Given a member without a play of a song, when 20 plays of it arrive ten at a time, then there is one row with the count 20.
- AE2. **Covers R3.** Given a last play at 12:00 on a phone, when a play from 11:00 in the browser arrives, then the count rises by one and the last play stays 12:00 on the phone.
- AE3. **Covers R7.** Given a member with three plays of a duplicate and none of the kept song, when their first play of the kept song commits while the merge moves the three, then the kept song has one row with the count 4.
- AE4. **Covers R5, R7.** Given a member without a play of a duplicate, when they play it while the merge holds it, then the play waits for the merge and is refused, and no row without a song remains.

### Scope Boundaries

- A play that a client reports twice counts twice. The protocol gives a play no identity that would tell the two apart.
- Plays of films. They already take turns under an advisory lock (`MovieActivityWrite`).
- A recommendation that names a deleted artist. Only a member's own `POST` can store one for an artist, the readers find no such artist and leave it out, and the generator writes songs only.

#### Deferred to Follow-Up Work

- The lock order of `WatchedMarkMove` against an account deletion, and of an item deletion against one. Both concern deadlocks between two deletions or moves and lose no play. The roadmap item keeps them.

## Planning Contract

### Key Technical Decisions

- KTD1. **A unique index on member and song.** `uniq_media_activities_user_id_song_id` covers `user_id` and `song_id`. Rows without a song stay unlimited, because PostgreSQL treats missing values as different. The index leads with the member, so it replaces `idx_media_activities_user_id`.
- KTD2. **Lock the row, then add in PHP.** The handler opens a transaction, reads the member's row `FOR UPDATE` past the entity manager's copy, calls `MediaActivity::recordPlay()` and saves. One statement that adds in SQL would save a round trip and repeat the rule of R3 in a second language.
- KTD3. **A first play inserts and yields.** Without a row, the repository inserts one with `ON CONFLICT (user_id, song_id) DO NOTHING`. If another session was first, nothing is inserted and the handler starts again with the row that session committed. After three attempts it gives up with an error, as the merges do.
- KTD4. **No lock on the song.** A play of a song with a row touches only that row. A first play takes `FOR KEY SHARE` on the song through its foreign key, which passes the `FOR NO KEY UPDATE` of scans, imports and album merges.
- KTD5. **The insert names what still exists.** The statement takes the album and the artist from their tables, and the song's own album when the named one is gone. A merge that commits between that read and the foreign key check makes the insert fail; it runs in a savepoint and is repeated once the constraint names the album or the artist. The constraint of the song becomes `NotFoundException`, that of the member `MemberGoneException`.
- KTD6. **An album merge locks its duplicates `FOR UPDATE` after the playlists and before the first fold.** It deletes them later and needs that lock then anyway. Taken here, it makes a later first play of a duplicate wait and fail at the foreign key, where today the row is stored and the deletion clears its song. The fold reads the plays after it, so a first play that committed before it is counted. The order is albums, songs `FOR NO KEY UPDATE`, plays, loves, ratings, playlists, duplicates `FOR UPDATE`. Any earlier, the lock would deadlock with a playlist save, which holds the playlist while its new entry asks for the song (`AlbumPlaylistMerge::lock()`).
- KTD8. **A party locks its followers' rows first.** `RecordPartyHistoryHandler` records the plays of all followers in one transaction. It first locks the rows they have for the song in one statement in ID order, the order of the merges. Taken one follower after another, the rows could deadlock with a merge, and the outbox would deliver the record again when the merged song is gone.
- KTD7. **A fold repeats when the member's first play of the kept song commits.** The update that points the duplicate's row at the kept song waits for that play at the unique index and fails once it commits. Like `MemberItemTable::move()`, the fold runs in a savepoint and repeats up to three times; the next attempt locks and adds the new row.

### Risks

- **A deadlock between a play, a merge and an account deletion.** A single play holds one play row and asks for nothing the others hold, or holds a new row and asks for shared locks on its parents. A party holds the rows of several members, which KTD8 orders. `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md` records the cases that went wrong before. U2 and U3 race each pair.
- **Tests that store two rows for one song.** `AlbumActivityMergeTest` does so on purpose, and others may by accident. U1 finds them with the whole backend suite.

## Implementation Units

### U1. Hold one play row per member and song

- **Goal:** The database refuses a second play row of a member for a song, and existing second rows are combined.
- **Requirements:** R2, R9; KTD1
- **Dependencies:** none
- **Files:** create a forward migration; modify `src/Activity/Infrastructure/Doctrine/Entity/MediaActivityEntity.php`; test `tests/Integration/PlayRowMigrationTest.php` (new), `tests/Integration/StaleAlbumsReadQueryTest.php`, `tests/Functional/Activity/Infrastructure/Doctrine/AlbumActivityMergeTest.php`
- **Approach:** The migration locks the table against writes, combines the rows per member and song by the rule of `AlbumActivityMerge::foldSong()` (oldest row stays, counts added, latest play with its platform and player), creates the unique index and drops the member's index. Going back restores the indexes and leaves the rows combined.
- **Patterns to follow:** the naming page `docs-book/part-2-developer-guide/development/database-naming.md`, the other migration tests in `tests/Integration/`.
- **Test scenarios:**
  - Three rows of one member and song with counts 2, 3 and 1 become the oldest row with the count 6 and the latest play's time, platform and player.
  - Rows of another member, of another song, and two rows without a song stay as they were.
  - A second row for a member and song is refused by the named index.
- **Verification:** The schema comparison finds no difference, and the member's plays are still read through an index.

### U2. Record a play under its row's lock

- **Goal:** Plays that arrive together all count.
- **Requirements:** R1, R2, R3, R4, R5, R6, R8; KTD2, KTD3, KTD4, KTD5, KTD8
- **Dependencies:** U1
- **Files:**
  - modify `src/Activity/Application/CommandHandler/RecordPlayHandler.php`, `src/Activity/Application/CommandHandler/RecordPartyHistoryHandler.php`, `src/Activity/Domain/Repository/MediaActivityRepositoryInterface.php`, `src/Activity/Infrastructure/Doctrine/Repository/MediaActivityRepository.php`, `src/Activity/Application/Exception/MemberGoneException.php`, `src/Activity/Interface/Controller/ActivityController.php`, `src/Activity/Application/Port/PlaybackActivityRecorderInterface.php`, `src/Catalog/Application/Service/SubsonicCatalogService.php`
  - test `tests/Integration/PlayRaceTest.php` (new) with a child process in `tests/Fixtures/`, `RecordPlayHandlerTest.php` and `RecordPartyHistoryHandlerTest.php` in `tests/Unit/Activity/Application/CommandHandler/`, `tests/Functional/Controller/ActivityControllerTest.php`, `tests/Functional/Controller/SubsonicControllerTest.php`
- **Approach:**
  1. The repository gets a read that locks the rows of one or more members for a song in ID order, and an insert that reports whether it stored the row.
  2. The handler runs the song path in a transaction: read under the lock, or insert, or start again.
  3. `scrobble` leaves out a play whose song is gone, goes on with the next one, and reports whether it recorded any.
  4. The party handler locks the followers' rows before it records the first play (KTD8).
- **Execution note:** Write the race of two plays first and see it lose one on the current code.
- **Patterns to follow:** `RecommendationRepository::insertUnlessStored()`, `MemberItemTable::store()` for the constraint names, `LoveSetRaceTest` for a child process that waits.
- **Test scenarios:**
  - Covers AE1. Two sessions record a play of a song with the count 5; the second waits for the first, and the count is 7.
  - Covers AE1. Two sessions record a member's first play; the second waits at the unique index, and one row has the count 2 and the first session's ID.
  - A first play that waits for another session's insert, which then rolls back, stores its own row with the count 1.
  - Covers AE2. An earlier play raises the count and keeps the last play.
  - A play commits while another session holds the song `FOR NO KEY UPDATE`.
  - A play of a song deleted meanwhile stores nothing and answers 404.
  - A `scrobble` of a deleted song and another one stores the other; a `scrobble` of the deleted song alone answers error 70.
  - A first play that names an album merged meanwhile is stored with the song's album, and one that names a deleted artist without an artist.
  - A play that waits for an artist merge keeps the surviving artist on its row.
  - A play for a member whose account deletion commits first is refused, and both sessions complete.
- **Verification:** 20 plays sent ten at a time to a preview raise the count by 20. The commit message records the median time of 200 single plays, which was 9.3 ms before the change.

### U3. Merge albums beside plays

- **Goal:** A merge counts or refuses a play that overlaps it.
- **Requirements:** R7, R8; KTD6, KTD7, KTD8
- **Dependencies:** U1, U2
- **Files:** modify `src/Activity/Infrastructure/Doctrine/AlbumActivityMerge.php`, `src/Catalog/Infrastructure/AlbumMergeService.php`, the song port and repository that hold `lockInIdOrder()`, the docblocks of `src/Activity/Application/Port/AlbumActivityMergePortInterface.php`; test `tests/Integration/AlbumMergeRaceTest.php`, `tests/Integration/AccountDeletionMergeLockTest.php`, `tests/Unit/Catalog/Infrastructure/AlbumMergeServiceTest.php`, `tests/Functional/Activity/Infrastructure/Doctrine/AlbumActivityMergeTest.php`
- **Approach:** `foldSong()` wraps its lock and its statement in the savepoint of KTD7. The merge locks the duplicates `FOR UPDATE` in ID order between the playlists and the first fold (KTD6). Comments that explain several rows per member and song go.
- **Execution note:** Extend the races first and see them fail.
- **Test scenarios:**
  - Covers AE3. The merge waits for the first play of the kept song and then adds the duplicate's plays to it.
  - The first play of the kept song rolls back while the merge waits, and the duplicate's row becomes the kept song's.
  - Covers AE4. A first play of a duplicate waits for the merge and is refused.
  - A play of a duplicate that has a row waits for the merge and is refused, and the kept song's count is the sum.
  - A play of the kept song recorded by the handler while the merge holds its row adds one to the combined count.
  - A playlist save that holds a playlist with one duplicate adds a second one while the merge runs, and both complete.
  - A party records a duplicate for one follower who has a play of it and one who has none while the merge runs. Both complete, and both plays count on the kept song.
  - An album merge that folds plays and a deletion of the same member's account both complete, in both cascade orders.
- **Verification:** Without the savepoint AE3 fails, and without the `FOR UPDATE` lock AE4 fails.

### U4. Document how plays are recorded

- **Goal:** The pages describe one row per member and song, and the roadmap keeps what is still open.
- **Requirements:** R1 to R9
- **Dependencies:** U3
- **Files:** `docs-book/part-2-developer-guide/contexts/activity.md`, `docs-book/part-2-developer-guide/contexts/catalog.md` (its lock order and the paragraph on a first play beside a merge), `docs-book/part-1-operator-guide/media/subsonic-api.md` if it describes `scrobble`, `openapi.json` if the 404 is not listed, `ROADMAP.md`
- **Approach:** The roadmap item "Artist merges" keeps the deferred lock orders and the member's own artist recommendation, each named with its writer.
- **Test expectation:** none -- documentation.
- **Verification:** The link check passes, and no page says that a member may have several rows for one song.

## Verification Contract

| Check | Applies to |
|---|---|
| `php scripts/test.php run backend` with the test files of the unit | U1, U2, U3 |
| The whole backend suite, once before landing | all, because the unique index can meet fixtures in any context |
| `make phpstan`, `composer check:imports`, Deptrac, the OpenAPI export and the tooling suite | U1, U2, U3 |
| The migration forward and back on the preview's database | U1 |
| 20 plays of one song ten at a time against a preview, and the median time of 200 single plays | U2 |
| `git diff --check` and the link check | U4 |

## Definition of Done

- Every requirement has a passing test that names its behavior, and the races of U2 and U3 fail without the lock or savepoint they cover.
- The plan file is removed and the roadmap narrowed by the commit that lands the last unit.
- No code of an abandoned attempt stays in the diff.
- `baander.test` runs the landed revision with the migration applied.
