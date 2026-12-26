---
title: Ratings for Subsonic music apps - Plan
type: feat
date: 2026-12-26
topic: subsonic-ratings
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Ratings for Subsonic music apps - Plan

## Goal Capsule

- **Objective:** A member who gives stars to a song, an album or an artist in a Subsonic music app finds the same stars there later, on any device, and can list their best-rated albums.
- **Means:** Activity stores ratings beside the loves, and the Subsonic adapter in Catalog reads and writes them (KTD1, KTD5).
- **Authority:** Requirements govern behavior, KTDs govern the mechanism, units override neither.
- **Execution profile:** One landing on `master`, one commit per unit, in order. The implementing agent runs the checks, the code review and the landing.
- **Stop conditions:** Stop and report if the lock order of KTD4 cannot hold beside the existing merges and the account deletion.

---

## Product Contract

### Summary

`setRating` stores a member's rating of a song, an album or an artist, and 0 removes it.
Every entry the API writes for such an item carries the member's own rating.
The album list `highest` lists the albums the member rated, best first.

### Problem Frame

Subsonic apps show stars next to songs, albums and artists.
On a Bånder server a tap on them fails with an error, no item ever shows a rating, and the list of best-rated albums is always empty.
Hearts already work, because Bånder keeps a member's loves; it has no store for ratings.

### Requirements

**Rating an item**

- R1. `setRating` with a rating from 1 to 5 stores the member's rating of the song, album or artist that `id` names, in place of an earlier one.
- R2. `setRating` with 0 removes the member's rating, and succeeds when there is none.
- R3. A missing or non-numeric rating, or one outside 0 to 5, is refused with error 10 and changes nothing.
- R4. An item that does not exist, or that the member cannot see, is refused with error 70 and changes nothing.

**Reading ratings**

- R5. Each song, album and artist entry of the API carries `userRating` with the member's own rating, and no such field when the member has not rated the item.
- R6. The API carries no `averageRating`, and no answer tells one member what another member rated.
- R7. The album list `highest` holds the albums that the member rated and can see, the best rating first and the latest rating first among equals. Its pages neither repeat nor skip an album while no rating changes.

**Keeping ratings**

- R8. A merge of two artists or two albums, and the fold of a duplicate song, move ratings to the surviving item. A member who rated both keeps the rating of the surviving item.
- R9. Deleting an item or an account deletes its ratings.
- R10. Losing access to a library hides the ratings of its items, and they return with the access.

### Key Decisions

- **No average rating.** On a server with two members, an average tells each of them what the other rated. The protocol marks the field optional. Governs R6.
- **`highest` follows the member's own ratings.** The protocol only says "highest rated", and an average would again show other members' ratings. Governs R7.

### Acceptance Examples

- AE1. **Covers R1, R5.** Given a member who rates an album 4 and then 2, when another app of the same member reads the album, then it carries `userRating` 2, and another member's answer carries none.
- AE2. **Covers R8.** Given a member who rated a duplicate song 5 and the kept song 3, when an administrator merges the two albums, then the kept song has the rating 3. Without a rating of the kept song, it has 5.
- AE3. **Covers R7, R10.** Given albums rated 5, 5 and 3, the third in a library the member then loses, when the app reads `highest` in pages of one, then it gets the album that was rated 5 most recently, then the other one rated 5, then an empty page.

### Scope Boundaries

- Ratings in the web app, the Qt client and Bånder's own HTTP API. No screen shows them; loves stay the mark those clients use.
- Ratings of films, which the protocol's music part does not name.
- Ratings as an input to recommendations or smart playlists.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One table per kind, beside the loves.** `song_ratings`, `album_ratings` and `artist_ratings` in Activity hold the item, the member, a rating from 1 to 5 and the time it was set, with the item and the member as primary key and both foreign keys cascading. A nullable rating column on the love tables would tie a love's life to a rating's.
- KTD2. **The merge and lock statements are shared.** `LoveStore::move()` and `lock()` hold the savepoint, the repeated attempt and the row order that keep a merge free of deadlocks. Both stores use one class for them, given the table and its item column, so the reasoning stays in one place.
- KTD3. **A set replaces.** `ON CONFLICT … DO UPDATE` writes the new rating and its time. The caller holds the item's row lock as it does for a love, so a merge or deletion of the item commits first.
- KTD4. **Ratings are locked after all loves.** The account deletion locks plays, then song, album and artist loves; the ratings follow in the same order of kinds. Each merge locks its plays, its loves and then its ratings. No writer then holds a rating while it waits for a play or a love.
- KTD5. **Activity ranks the rated albums.** The query for `highest` joins the albums and filters by the member's library scope inside SQL, as `MemberPlaysReadQuery::playedAlbums()` does for `frequent`, so an offset counts only albums the member can see. The order is rating, time and album ID, all descending, which the index on the album ratings serves.
- KTD6. **Ratings publish no live update.** No page or native client shows a rating, so the capture manifest lists the three tables as excluded, like `saved_play_queues`.

### Assumptions

- `userRating` is left out of an unrated album as well. OpenSubsonic asks servers to return its added fields with a default value, but the documented range is 1 to 5, and the adapter already leaves out a field without a value.
- `ArtistID3` carries `userRating` too. The documentation's example shows it, and its field table does not.

### Risks

- **A deadlock between a merge and an account deletion.** `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md` records how the loves met it. KTD2 and KTD4 carry its two rules over, and U2 extends the races that prove them.
- **More work for each list.** An entry list gains one indexed query. U3 measures it for 10,000 songs.

---

## Implementation Units

### U1. Store a member's ratings

- **Goal:** Ratings can be set, removed, read for a list of items, and listed for albums.
- **Requirements:** R1, R2, R7, R9, R10; KTD1, KTD2, KTD3, KTD5, KTD6
- **Dependencies:** none
- **Files:**
  - create a forward migration, `src/Activity/Application/Port/RatingPortInterface.php`, `src/Activity/Application/Port/RatingKind.php`, `src/Activity/Infrastructure/Doctrine/RatingStore.php`, the class shared with `LoveStore`, and `SongRatingEntity.php`, `AlbumRatingEntity.php`, `ArtistRatingEntity.php` in `src/Activity/Infrastructure/Doctrine/Entity/`
  - modify `src/Activity/Infrastructure/Doctrine/LoveStore.php`, `src/Activity/Infrastructure/Doctrine/ActivityForeignKeys.php`, `deptrac.yaml`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `tests/Integration/ReferentialIntegrityTest.php`
  - test `tests/Integration/RatingStoreTest.php`, `tests/Integration/LoveStoreTest.php`
- **Approach:** Each table gets an index that leads with the member: the album table's holds the rating, the time and the album (KTD5), the other two only the item, for the account deletion. A check constraint holds the range. The port gets a Deptrac contract layer like the one of `LovePortInterface`.
- **Patterns to follow:** `LoveStore`, `AlbumLoveEntity`, `Version20261225041500` for a table without captures, the database naming page.
- **Test scenarios:**
  - A set stores the rating with its time, and a second set replaces both.
  - Removing a rating that does not exist changes nothing.
  - Reading a list returns only the member's own ratings, by item.
  - The table refuses 0 and 6.
  - Deleting a song, an album, an artist or a member removes the ratings.
  - Rated albums come best first, then latest first, then by ID, and pages of one join to the whole list.
  - Albums outside the member's libraries are left out and do not shift a page.
  - A set for a deleted item and for a deleted member fail with the exceptions that a love's set has.
- **Verification:** Schema comparison, foreign key and capture inventories pass with the three tables.

### U2. Keep ratings through merges and account deletions

- **Goal:** Ratings follow the item that survives, and neither a merge nor an account deletion can deadlock over them.
- **Requirements:** R8, R9; KTD2, KTD4
- **Dependencies:** U1
- **Files:** `src/Activity/Infrastructure/Doctrine/AlbumActivityMerge.php`, `ArtistActivityMerge.php` and `ActivityAccountDeletionLock.php` in the same directory, the docblocks of `src/Activity/Application/Port/AlbumActivityMergePortInterface.php` and `ArtistActivityMergePortInterface.php`; test `tests/Integration/ArtistMergeTest.php`, `tests/Integration/AlbumMergeRaceTest.php`, `tests/Integration/ArtistMergeRaceTest.php`, `tests/Integration/AccountDeletionMergeLockTest.php` with their fixtures
- **Approach:** Each place that locks or moves loves does the same for the ratings of that kind, after the loves.
- **Execution note:** Extend the race tests first and see them fail without the lock.
- **Test scenarios:**
  - Covers AE2. A fold with ratings on both songs keeps the kept song's rating; with one on the duplicate only, it moves with its time.
  - An album merge and an artist merge move the ratings of the source in the same way.
  - A rating of the target that another session commits during the move is kept.
  - A merge and the deletion of a member with ratings on both items finish in both orders of the cascades.
- **Verification:** The races fail when the rating lock is taken out of either side.

### U3. Rate and read through the Subsonic API

- **Goal:** Apps can rate items, see their ratings and list the best-rated albums.
- **Requirements:** R1 to R7, R10; KTD5
- **Dependencies:** U1, U2
- **Files:**
  - create `src/Catalog/Application/Port/MemberRatingInterface.php`, `src/Catalog/Infrastructure/MemberRating.php`
  - modify `src/Catalog/Application/Service/SubsonicCatalogService.php`, `SubsonicEntryWriter.php` and `SubsonicEntryMapper.php` in the same directory, `src/Catalog/Interface/Controller/Subsonic/SubsonicController.php`, `src/Catalog/Infrastructure/MemberLove.php`
  - test `tests/Functional/Controller/SubsonicControllerTest.php`
- **Approach:**
  1. `MemberRating` finds the item among those the member can see, takes the item's row lock and sets the rating, as `MemberLove` does. What both need of an item (finding it by public ID and locking its row) moves into one class.
  2. The entry writer reads the ratings once per list, next to the stars.
  3. `getMusicDirectory` for an album takes `userRating` into the fields it copies.
  4. `highest` reads the ranked page from Activity.
- **Patterns to follow:** `star` and `frequent` in the same classes.
- **Test scenarios:**
  - Covers AE1. A rating shows on the song, album and artist in XML and in JSON, as a number in JSON.
  - The rating shows in `getAlbum`, `getSong`, `getArtist`, `getArtists`, `getIndexes`, `getMusicDirectory`, `search3`, `getStarred2`, `getPlaylist` and `getPlayQueue`.
  - An unrated item has no `userRating`, and no answer holds `averageRating`.
  - Rating 0 removes the rating, also twice.
  - A rating of 6, of -1, of `good` and a missing one answer error 10, and the stored rating stays.
  - An unknown ID and an item in a library the member cannot see answer error 70.
  - Covers AE3. `highest` in pages of one, for both album lists.
- **Verification:** An album list of 500 albums and a playlist of 10,000 songs take no more than 10 % longer than before on the disposable database with 100,000 songs. Feishin sets and shows a rating against a preview in Chromium.

### U4. Document ratings

- **Goal:** Operators and developers find ratings where they find loves.
- **Requirements:** R1 to R10
- **Dependencies:** U3
- **Files:** `docs-book/part-1-operator-guide/media/subsonic-api.md`, `docs-book/part-2-developer-guide/contexts/activity.md`, `docs-book/part-2-developer-guide/contexts/catalog-inventory.md`, `docs-book/part-2-developer-guide/contexts/auth-account-security.md` where it names the lock order, `src/Activity/README.md`, `src/Catalog/README.md`, `CONCEPTS.md`, `ROADMAP.md`
- **Approach:** The operator page moves ratings from its limits to its method table and says that a rating is private. `CONCEPTS.md` gets an entry for the rating beside the love. The roadmap keeps the open qualification with mobile and desktop apps.
- **Test expectation:** none -- documentation.
- **Verification:** The link check passes, and no page still says that Bånder has no ratings.

---

## Verification Contract

| Check | Applies to |
|---|---|
| `php scripts/test.php run backend` with the test files of the unit | U1, U2, U3 |
| The whole backend suite, once before landing | all, because new tables and an API method trip inventories in other contexts |
| `make phpstan`, `composer check:imports`, Deptrac and the tooling suite | U1, U2, U3 |
| A migration on a copy of a filled database, forward and back | U1 |
| Feishin against a preview in Chromium: rate a song and an album, reload, open the best-rated albums | U3 |
| `git diff --check` and the link check | U4 |

---

## Definition of Done

- Every requirement has a passing test that names its behavior, and the races of U2 fail without the locks.
- The plan file is removed and the roadmap narrowed by the commit that lands the last unit.
- No code of an abandoned attempt stays in the diff.
- `baander.test` runs the landed revision with the migration applied.
