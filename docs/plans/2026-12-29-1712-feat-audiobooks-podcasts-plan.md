---
title: Audiobooks and podcasts from the library - Plan
type: feat
date: 2026-12-29
topic: audiobooks-podcasts
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Audiobooks and podcasts from the library - Plan

## Goal Capsule

- **Objective.** A household points Bånder at its folders of audiobooks and podcast episodes. Its members see books and shows instead of loose files, listen at the speed they like, and continue on any device at the second where they stopped.
- **Means.** A bounded context `SpokenAudio` with books and shows of its own, one playback kind for both, and one position per book or episode (KTD1, KTD2, KTD4).
- **Authority.** Requirements win on product behavior, Key Technical Decisions on mechanism. `AGENTS.md`, `ui/DESIGN.md` and `.agents/rules/` bind both. Nothing writes to a media folder.
- **Execution profile.** One line of work, landed on `master` in verified checkpoints. Audiobooks in the web and desktop app come first (U1 to U9), then podcasts on the same surfaces (U10), then the Android app (U11). The implementer runs every check and ships each checkpoint.
- **Stop conditions.** Stop and report if U1 shows that KTD6 reads chapters or lengths wrongly for a common format, if a player misses the two seconds of the Success Criteria and the stream copy of KTD10 does not help, or if a raised speed cannot hold in Safari (U7).

---

## Product Contract

### Summary

The library types `audiobook` and `podcast` start to work. A scan turns folders into books with authors, narrators, series, parts and chapters, and into shows with episodes in the order of their dates. Members browse both, play them with speed, skip and chapter controls, and find what they left unfinished under Continue Listening. Podcasts come from files that the household already has; subscribing to feeds is a later step.

### Problem Frame

An administrator can create both library types today. A scan of either ends as failed, both apps label the types "not scanned yet", and the podcast page can only be empty.

The usual way around it, an audiobook in a music library, does not work well either. Its chapter files land among the songs, in the listening history, in recommendations and in shuffle. Two books with one title become one album. No audio item has a position of its own: the account has one session with one cursor, so a book is lost as soon as a song plays.

Other servers show what decides the matter. Listeners complain about lost progress after a folder is renamed (Audiobookshelf issue 5379), about files in the wrong order, and about books split or merged by mistake; Jellyfin still shows a book of several files as several items (issue 10668).

### Key Decisions

- **Files first, feeds later.** The scan reads episodes that are on the disk. Downloading new episodes needs storage of its own beside the read-only library, a schedule and a privacy choice, so it gets its own plan. The scan keeps the feed address and episode ID that files carry, so that step can build on it. Governs R9, R10.
- **Books and shows are not music.** They appear in no album, artist, recommendation, shuffle or music history. Governs R12.
- **A book is one thing to play,** whether it is one file or forty. Governs R4, R14.
- **Starting a book leaves the music queue as it is.** Music can be continued afterwards, as after radio today. Governs R15.
- **Audiobooks get their own entry** beside Podcasts, because shows and books are browsed differently. Governs R13.

### Requirements

**Books**

- R1. A scan of an audiobook library reads the folder layouts `Author/Series/Title`, `Author/Title` and `Title`, with discs or parts in subfolders and with single-file books beside each other.
- R2. A book shows title, subtitle, authors, narrators, series with its place, publication year, publisher, description, length, chapters and cover, as far as tags, sidecar files or folder names give them.
- R3. Two recordings of one title by different narrators are two books.
- R4. A book of several files has one length, one list of chapters and one position. Its files play in the order of their disc and track numbers, or of the numbers in their names.
- R5. Chapters come from the file, from a cue sheet, or from the files themselves when each holds one chapter.
- R6. Renaming a folder or moving it within its library, retagging files, or adding a part keeps the member's position and finished mark, also when several of these happen between two scans.

**Shows**

- R7. A scan of a podcast library makes one show of each folder, with its seasons in subfolders if there are any.
- R8. An episode shows title, date, length, description and picture, as far as tags or sidecar files give them.
- R9. Episodes are listed newest first. A member can turn a show to oldest first, and the choice stays.
- R10. An episode whose date is only known from the file's own time says so to administrators, and its feed address and ID are kept when the file has them.

**Both**

- R11. Administrators correct titles, people, series, dates and descriptions, choose a cover, and join or split books. A rescan keeps the corrections. Every action has a console command.
- R12. Books and episodes appear in no list, count, suggestion or history of music.
- R13. Audiobooks and Podcasts appear as entries of their own in the web app, the desktop window and the Android app on phones and tablets, each only when the member can open such a library. TV modes leave them out for now.

**Listening**

- R14. Play continues at the member's position, on every device and in every app. Each member has their own.
- R15. The player offers skip back 15 seconds, skip forward 30 seconds, previous and next chapter, and a list of chapters, in place of shuffle, repeat and next song. The slider spans the current chapter, or the whole item when it has none, and the time within the whole item stands beside it. Starting a book or an episode keeps the music queue, and one control leads back to it.
- R16. Speed goes from 0.5 to 3 times in steps of 0.05 and keeps the pitch. It is remembered per book and per show, with a default per member.
- R17. After a pause, play goes back a little: 3 seconds after one minute, 10 after an hour, 20 after a day.
- R18. A sleep timer stops after 15, 30, 45 or 60 minutes or at the end of the chapter.
- R19. An item is finished when its last minute was reached or the member marks it. Finished items leave Continue Listening and start at the beginning when played again.
- R20. Crossfade, shuffle, repeat and the loudness measurement of whole files do not touch books and episodes. The equalizer and the volume do.
- R21. Play stops at the end of an episode. A show in oldest-first order then offers its next episode under Continue Listening; a show in newest-first order offers only episodes that were started.

### Acceptance Examples

- AE1. **Covers R4, R14.** **Given** a book of 40 files, **when** a member stops 12 minutes into file 17 on the phone, **then** the desktop app continues there and shows the time within the whole book.
- AE2. **Covers R6.** **Given** that position, **when** the folder is renamed and the library scanned, **then** the book continues at the same second.
- AE3. **Covers R1.** **Given** a folder `Author/Series` that holds two book folders and one loose audio file, **when** it is scanned, **then** the two books stay apart and the loose file is a third.
- AE4. **Covers R4.** **Given** files named `Part 1` to `Part 12` without track tags, **when** the book plays, **then** part 2 follows part 1, not part 10.
- AE5. **Covers R15.** **Given** a music queue at its fifth song, **when** a member plays an episode and then chooses Back to Music, **then** the queue stands at its fifth song and continues there.
- AE6. **Covers R19.** **Given** a book of 20 hours, **when** a member stops with an hour left, **then** the book is not finished.
- AE7. **Covers R16.** **Given** a book that plays at 1.5 times on the phone, **when** a member watches it on the desktop app's session view, **then** the shown time moves at the same pace.

### Success Criteria

- A set of at least ten public-domain books in the layouts of R1 (single file, chapter per file, discs, two narrators, a series) needs no correction for title, author, order and chapters.
- No listed position moves by more than two seconds through a rename, a retag or a change of device.

### Scope Boundaries

**Deferred for later**

- Subscribing to podcast feeds and downloading episodes.
- Data from Audible, Open Library or other services. Every lookup tells a third party what a household listens to, so it will need to be asked for, one book at a time.
- Podcast and bookmark methods of the Subsonic-compatible API. Those apps do not show the books of an audiobook library until then; the operator guide says so.
- Listening offline in the native apps, bookmarks, TV modes, watch parties and casting.

**Outside this work**

- Files with copy protection.
- Music that a podcast app would call an episode, such as mixes in a music library.

**Considered and not built**

- Books as typed songs and albums. Almost no read of music looks at the library type, so each list, search, recommendation, measurement and match would need a filter, and one that is missed puts chapters into music.
- A separate player for spoken audio. Speed, sound processing, media keys and outputs would exist twice.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A bounded context `SpokenAudio` owns books, shows, episodes, their files, chapters and positions.** It has tables of its own and reaches Library, Session, Media and search through published contracts.
- KTD2. **One new playback kind, `spoken`, whose item is a book or an episode.** Reusing `song` would be smaller and would make the contract untrue. The kind touches Session, grants, delivery, the web parser and the core at once, because the web parser refuses a kind it does not know. A destination that does not declare the kind refuses it. Today the server compares kind and capabilities only for a transfer, so U6 adds the same check to `load`, before the session changes. The web parser rejects a whole snapshot in which any device declares a capability it does not know, so a tab that was loaded before U6 has to be reloaded once a browser declares `spoken` in U7. The pre-release policy rules out a compatibility layer for it. The string `podcast` stays what the tests use for an unknown kind.
- KTD3. **The spoken item plays in the music player beside the queue,** as radio and a party's song do. While it plays, shuffle, repeat, crossfade and measurement are off, and the player has chapter and skip commands and a rate.
- KTD4. **A position is a file and an offset, together with the time in the whole book.** The file keeps the place when a part is added before it; the time serves when the file is gone. One row per member and item holds position, report time and finished time, and for a book its speed. One row per member and show holds the show's speed and its order. The default speed is a preference of the member. `resume_positions` belongs to videos and its rule of 90 percent would leave two hours of a 20-hour book.
- KTD5. **A file is known by its hash, then by the hash of its audio, then by its path; a book by its files.** The second hash covers the audio packets without tags, because a tag tool that also renames changes both the file's hash and its path, and a new first part shifts the names of all others. The path decides only for a file whose audio no stored file holds. Matches stay within one library. A match is a move only when the old path is confirmed missing or is the same file under a new name, as `FilesDiscoveredHandler::canMoveSource()` decides for songs; otherwise the file is a copy and follows KTD8. When the files of one book now lie in several book folders, the folder with most of them keeps the book, the others become books, and each member's position goes with its file. A join by an administrator overrides this.
- KTD6. **Tags, chapters and lengths come from the project's own readers, checked against FFprobe.** FFprobe 8.1.3 does not report the MP4 narrator, publisher and series atoms or the ID3 series and feed frames, returns ID3 chapters in storage order, takes the count of a `chpl` list modulo 256, reads no cue sheet, and gave 4,216 seconds for an hour of MP3 without a length header. `packages/baander-media-metadata` already keeps the raw atoms and frames of most of these. For MP3 files without a length header the length is the number of packets, which FFprobe counts with `-count_packets`, times the length of one frame. Listing the packets would pass the probe's output limit of 1 MiB after a few minutes of audio.
- KTD7. **Sources in order:** corrections by an administrator, `metadata.json` and OPF files, `desc.txt` and `reader.txt`, tags, folder names. The author is the album artist, then the artist without the narrators; the narrator is the narrator tag, then the composer. A tag in lower case with underscores, such as `the_raven`, is a file name and gives way to the folder name, and `(version 10)` behind a title is dropped, as recordings of LibriVox carry both. A show's facts are the value that most of its episodes carry.
- KTD8. **What makes a folder a book.** Album tags decide where there are any: the files of a folder with one album tag are one book, with several tags one book each. Files without an album tag are one book when their names differ only in a track, part or chapter number; otherwise each is a book. Names that begin with different numbers counting from 0 or 1 are the chapters of one book too, whatever titles follow and even when a number is missing; years do not count as such numbers. Numbered M4B files stay a book each unless the number is all that differs, because that container holds a whole audiobook. The same holds for loose files beside book folders. A subfolder named as a disc, part or chapter belongs to the book above. A subfolder named only by a number belongs to it when a numbered sibling has the same album tag, or when none of them has an album tag and there are at least two; otherwise it is a book, such as a title that is a year. The rules look at all audio files of a folder, the stored ones included, although a scan delivers only new and changed ones.
- KTD9. **Chapters are rows, not JSON.** A rescan compares and writes only what changed. Chapters shorter than 0.1 seconds are dropped, lists that every file repeats are used once, and each chapter is clipped to its file.
- KTD10. **Original files are played directly.** AAC, MP3, Opus and FLAC cover the browsers and the native players. Another format uses today's audio conversion, which converts a whole file within one hour and cannot seek before it is complete; U6 measures how long a file may be. A file beyond that says in the app that it cannot play there. While a converted file cannot be sought to the member's position, the player shows Preparing, does not play and reports no progress, so the stored position stays. By their sources, Chromium and FFmpeg seek an MP3 file of variable bit rate through a table whose steps are 1/256 of the file, about 14 seconds in an hour. Measured in U1 over an hour, Chromium, Firefox and Media3 miss a place by up to 8.4 seconds, WebKit and mpv do not; without a length header all but mpv miss by minutes. A stream copy in MP4 is within 0.1 seconds everywhere. So browsers and Android get that copy, made as today's AAC copies are, of every MP3 file with a variable bit rate or without a length header. mpv plays the original, although it reads the file from the beginning.
- KTD11. **The rate is part of the session.** Observations and snapshots carry it, because every client projects another device's time at rate 1 today and would drift. A control `rate`, limited to 0.5 to 3 and to spoken items, sets it from another device, as `volume` does. The list of controls is closed in the server, in a database check and in the web parser, and U6 opens all three anyway.
- KTD12. **Progress takes the member's row `FOR SHARE`, then the item's row, then the position,** and writes no play in the same transaction. `FOR KEY SHARE` would pass the deletion's lock on the member, and the deletion would then hold positions that the writer waits for. A lock for account deletions takes a member's positions in item order and the rows of their shows after them; joining books locks the positions of both in that order.
- KTD13. **`ViewingProgress` becomes generic over its title.** Its rules (a report every 30 seconds of play, on pause, seek and end, order by time, sending later when offline) serve both videos and spoken audio in the core; the web's reporter takes the same shape.
- KTD14. **The media type `audiobooks` is new; `podcasts` exists.** The web switcher shows Audiobooks, Podcasts and Reading only when the member can open such a library. Its width fits six buttons, so a member with all seven types gets a second row.

### High-Level Technical Design

From files to a book:

```mermaid
flowchart TB
  A[New and changed files, with the stored files of their folders] --> B{Does a book of this library hold this file or its audio?}
  B -->|yes, at its old place or moved from there| C[That book]
  B -->|no, or this one is a copy| D{Folder named as disc or part, or numbered beside siblings of the same album?}
  D -->|yes| E[Book of the folder above]
  D -->|no| F{One album tag, or none and names that differ only by number?}
  F -->|yes| G[Book of this folder]
  F -->|no| H[One book per album tag, or per file without one]
  C --> I[Order files, read chapters, merge facts by source]
  E --> I
  G --> I
  H --> I
```

Playing on one device and watching from another:

```mermaid
sequenceDiagram
  participant Phone
  participant Server
  participant Desktop
  Phone->>Server: play book, kind spoken
  Server-->>Phone: position, rate, files with lengths
  Phone->>Server: observation: time in the book, rate 1.5
  Server-->>Desktop: snapshot with rate 1.5
  Desktop->>Desktop: show the time at rate 1.5
  Phone->>Server: progress: file 17, 12:00
  Phone->>Server: pause
  Desktop->>Server: play here
  Server-->>Desktop: file 17, 12:00
```

Life of an item for one member:

```mermaid
stateDiagram-v2
  [*] --> New
  New --> Started: more than 30 seconds played
  Started --> Finished: last minute reached or marked
  Finished --> Started: played again from the beginning
  Started --> New: progress reset by the member
```

### Assumptions

- The owner has no sample folder of audiobooks or podcasts yet. U1 builds one from public-domain recordings, outside the repository.
- Libraries keep the rule that roots do not overlap. An audiobook folder inside a music library's folder has to move before it can be a library of its own.
- Narrators and authors are names with links to their books in the first release, not entries of People.
- The hold in `STRATEGY.md` on new features of the Discovery and Social track does not apply: library types belong to the Library track.

### Sequencing

The shared scan loop and the ingest contract are U1 of the reading library plan (`git show 55e74561b:docs/plans/2026-12-29-1710-feat-reading-library-plan.md`); this plan starts after it. U2 and U3 follow U1 and can run side by side. U4 needs them. U5 to U7 follow in order. U8 and U9 bring the first release for audiobooks; U10 adds podcasts, U11 the Android app.

---

## Implementation Units

| Unit | Title | Main paths | Depends on |
|---|---|---|---|
| U1 | Sample set and format facts | a script in `scripts/`, fixtures | none |
| U2 | Tags, chapters and lengths | `packages/baander-media-metadata`, `src/Transcode` | U1 |
| U3 | Folder rules | `src/SpokenAudio/Domain` | U1 |
| U4 | Books: schema, import, corrections | `src/SpokenAudio`, `migrations` | U2, U3 |
| U5 | Positions and member reads | `src/SpokenAudio` | U4 |
| U6 | Playback kind, delivery and rate | `src/Session`, `src/Media`, `src/SpokenAudio` | U4 |
| U7 | Web: playing spoken audio | `ui/web/src/features/player` | U5, U6 |
| U8 | Web: audiobook pages | `ui/web/src/features/audiobooks` | U5, U7 |
| U9 | Core and desktop app | `packages/baander-client-core`, `ui/qt` | U7, U8 |
| U10 | Podcasts | `src/SpokenAudio`, `ui/web`, `ui/qt` | U8, U9 |
| U11 | Android phones and tablets | `ui/android` | U9, U10 |

### U1. Sample set and format facts

- **Goal:** Real files prove what the readers must handle before the schema depends on it.
- **Requirements:** R1, R2, R5; KTD6, KTD10.
- **Dependencies:** none.
- **Files:** `scripts/spoken-audio-samples.php`, `packages/baander-media-metadata/tests/Fixtures/`, `docs-book/part-2-developer-guide/testing/README.md`.
- **Approach:** The script fetches a fixed list of public-domain recordings into a folder outside the repository and arranges them in the layouts of R1. Small generated files cover each chapter and tag format for the repository's tests: M4B with a chapter track, M4B with `chpl`, MP3 with `CHAP`, MP3 with a cue sheet, Opus with `CHAPTER` comments, MP3 without a length header, and a one-hour MP3 of variable bit rate with audible time marks, once with and once without a length header. Each sample format is played from a known place in Chromium, Firefox, WebKit, mpv and Media3, and the distance between the requested and the heard time is noted.
- **Test scenarios:**
  - Each generated file has a listed length and chapter list, and the project's FFprobe either matches it or is named as wrong for that format.
- **Verification:** A table in the testing guide lists what FFprobe and the project's readers return for each format, and how far each player misses a requested place. The implementer names formats that never met a real file.

### U2. Tags, chapters and lengths

- **Goal:** The readers return every fact of R2, R5 and R8.
- **Requirements:** R2, R5, R8, R10; KTD6, KTD7.
- **Dependencies:** U1.
- **Files:** `packages/baander-media-metadata/src/Model/ExtractedMetadata.php`, `packages/baander-media-metadata/src/Parser/`, `packages/baander-media-metadata/src/Reader/`, `src/Transcode/Infrastructure/FFmpeg/FFprobeArguments.php`, `src/Transcode/Application/DTO/AudioProbeResult.php`; tests in `packages/baander-media-metadata/tests`, `tests/Unit/Transcode`.
- **Approach:** Add narrator, series and place, subtitle, publisher, long description, full date, ASIN, ISBN, season, episode number, feed address and episode ID. Accept dates as ISO and RFC 2822. Add a cue sheet parser. Take video's chapter normalization out of `VideoProbeResult` for both.
- **Test scenarios:**
  - An M4B with a narrator atom and an MP3 with the narrator as composer both give the narrator.
  - An MP3 with two authors in one ID3v2.4 frame gives both.
  - ID3 chapters stored out of order come back in order of time.
  - A cue sheet with three tracks gives three chapters, the last one to the end of the file.
  - An MP3 without a length header gives its true length, for 120 seconds and for one hour.
  - A date `Tue, 03 Mar 2026 06:00:00 GMT` gives that day.
  - Music files give the same values as before.
- **Verification:** The package's tests pass with the formats of U1, and the import suites for music pass unchanged.

### U3. Folder rules

- **Goal:** A list of files with their tags becomes books or shows in a defined order.
- **Requirements:** R1, R3, R4, R7; KTD8.
- **Dependencies:** U1.
- **Files:** `src/SpokenAudio/Domain/Service/`; tests in `tests/Unit/SpokenAudio/Domain`.
- **Approach:** Pure functions over paths and tags. Book folders read a leading or trailing series place, a year, a narrator in braces and an ASIN in brackets.
- **Execution note:** Test-first from a table of layouts, with those of the common tools (Audiobookshelf, Libation, m4b-tool, the Plex guide) as rows.
- **Test scenarios:**
  - Covers AE3. Two book folders and a loose file give three books.
  - `Title/CD1` and `Title/CD2`, `Title/Disc 1 - Name`, and `Title/Part 1` each give one book.
  - Covers AE4. `Part 1` to `Part 12` sort by number.
  - Disc numbers count only when every file has one.
  - `Vol 2.5 - 2004 - Title {Reader}` gives place 2.5, the year, the title and the narrator.
  - Two folders with one title and different narrators give two books.
  - `Title` with files 01 to 40 and a subfolder `Bonus` gives one book of 40 files and one of the bonus files.
  - `Author/1984` is a book, and `Author/Series/1` to `3` with three album tags are three.
  - Two M4B files without album tags and with different names in one folder are two books.
  - A folder of episodes with names `2026-03-01-title` gives a show with dated episodes.
- **Verification:** Every layout of the sample set has a row, and the table passes.

### U4. Books: schema, import and corrections

- **Goal:** A scan of an audiobook library builds books, and administrators correct them.
- **Requirements:** R1 to R6, R11, R12; KTD1, KTD5, KTD7, KTD8, KTD9.
- **Dependencies:** U2, U3, and U1 of the reading library plan.
- **Files:** `src/SpokenAudio/`, a migration in `migrations/`, `config/services.yaml`, `deptrac.yaml`, `src/Library/Infrastructure/Scanner/` (sidecar rule), the shared scan loop in `src/Library/Application/Service/`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `CONCEPTS.md`, the operator pages for the commands; tests in `tests/Unit/SpokenAudio`, `tests/Functional/SpokenAudio`, `tests/Integration/SpokenAudio`.
- **Approach:**
  1. Let the scan keep `cover.jpg`, `folder.jpg`, `metadata.json`, `.opf`, `desc.txt`, `reader.txt` and `.cue` for this type.
  2. Give the shared scan loop a grouping parameter: one message per folder as today for the other types, and here one message per book folder with its disc and part subfolders, so that two workers do not import one book.
  3. In one transaction take all import keys in one sorted pass, find books by KTD5, group the remaining files together with the stored files of their folders by KTD8, and write files, chapters and facts that changed.
  4. Read a cover from the folder first, then from the first file that has one.
  5. Keep corrections as locked fields. Splitting and joining are decisions that a rescan respects.
- **Patterns to follow:** The import and corrections of the reading library; `docs/solutions/performance-issues/doctrine-rewrites-a-jsonb-array-field-on-every-flush-when-its-keys-come-back-reordered.md`.
- **Test scenarios:**
  - A book in two disc folders imports as one book while two workers run.
  - A second scan of unchanged files writes no row.
  - Covers AE2. A renamed folder keeps the book's ID, also when its files were retagged between the two scans.
  - A new first part, with all other files renumbered in names and tags, keeps each position in the same audio.
  - A second M4B with another album tag, added to a folder scanned before, becomes a second book, and the first keeps its ID and length.
  - One book in two libraries is two books, and a copied folder leaves the first book's files and positions alone.
  - Files of a wrongly merged folder that were sorted into two folders become two books.
  - An audiobook that moves from a music library by the steps of the operator page leaves no trace in music lists, search and recommendations.
  - A new part 41 extends the length and leaves earlier chapters as they are.
  - A corrected author survives a retag.
  - After the scan, music lists, counts, search, recommendations and the sound measurement have no new entry.
  - An album title shared by two folders with different authors gives two books.
- **Verification:** The sample set imports as listed in U1's table, the suites for music, movie and TV scans pass unchanged, and a complete backend run passes. The operator page names the steps for moving books out of a music library: move the folder, scan both libraries, then delete the albums that stay as unavailable with `app:album:delete`.

### U5. Positions and member reads

- **Goal:** Members get books, Continue Listening, their positions, speeds and finished marks.
- **Requirements:** R6, R13, R14, R16, R19; KTD4, KTD12.
- **Dependencies:** U4.
- **Files:** `src/SpokenAudio/Application/`, `src/SpokenAudio/Interface/Controller/`, `src/SpokenAudio/Infrastructure/Doctrine/SpokenAudioAccountDeletionLock.php`, `openapi.json`, search indexes in a migration; tests in `tests/Functional/SpokenAudio`, `tests/Integration/AccountDeletionSpokenAudioLockTest.php`.
- **Approach:** The member's default speed is stored with the member's preferences, where every client reads it. A joined book is finished for a member only when every part was. Otherwise the position is the member's place in the first unfinished part in playing order, or that part's beginning, and the time in the whole book is computed again.
- **Patterns to follow:** `ResumePositionRepository::record()`; `RacesAccountDeletion`; `docs/solutions/performance-issues/a-limited-batch-select-on-a-rare-predicate-scans-the-whole-table-unless-ordered-by-an-index-key.md` for the lists.
- **Test scenarios:**
  - A report older than the stored one changes nothing; one in the future counts as now.
  - A position whose file is gone falls back to the time in the book.
  - Covers AE6. An hour before the end is not finished, 50 seconds before the end is.
  - Playing 10 seconds does not put a book into Continue Listening.
  - Joining a finished first half with an unstarted second half opens at the beginning of the second half and is not finished.
  - An account deletion that meets a report, and one that meets a join, both complete; both tests fail without the lock. The deletion starts between the report's lock on the member and its write of the position.
- **Verification:** A complete backend run reports no new lock conflict, and the lists have recorded query plans.

### U6. Playback kind, delivery and rate

- **Goal:** The server plays a book or an episode in a session, delivers its files and carries the rate.
- **Requirements:** R14, R15, R16; KTD2, KTD3, KTD10, KTD11.
- **Dependencies:** U4.
- **Files:** `src/Session/Domain/Model/Playback/PlaybackMedia.php`, `src/Session/Infrastructure/`, `src/Session/Interface/`, `src/Media/` (delivery and grants), `src/Transcode/Application/DTO/`, `openapi.json`, `ui/web/src/features/session/` (parser), `packages/baander-client-core/src/playback/`; tests in `tests/Unit/Session`, `tests/Functional/Controller`, `ui/web/tests`, `packages/baander-client-core/tests/playback`.
- **Approach:** Every place that names the two kinds learns the third in this unit, on the server, in the web parser and in the core, so no client meets a kind it cannot parse. The item's answer lists files with lengths and chapters with times in the book. The `load` control checks the kind against the capabilities of the active device before it changes the session, with the message of a transfer.
- **Execution note:** Measure a conversion of a 10-hour and a 20-hour file first, and record the longest file that finishes within the limit.
- **Test scenarios:**
  - A destination without the kind refuses the item with today's message, once for a transfer and once for a load on the active device, and the session keeps its media and state.
  - A snapshot without a rate reads as rate 1.
  - A seek to a time in the book opens the right file at the right offset, also exactly on a file's end.
  - A member without access to the library gets no file.
  - A rate set from a second device reaches the playing device and comes back in the snapshot; a rate for a song is refused.
- **Verification:** The Session, Media and Transcode suites, the web's protocol tests and the core's playback tests pass together.

### U7. Web: playing spoken audio

- **Goal:** The web player plays books and episodes with speed, chapters, skips and a sleep timer.
- **Requirements:** R14 to R20; KTD3, KTD10, KTD11, KTD13.
- **Dependencies:** U5, U6.
- **Files:** `ui/web/src/features/player/`, `ui/web/src/shared/hooks/use-media-session.ts`, the web's settings pages (default speed), `ui/DESIGN.md` (the transport for spoken audio), `ui/web/tests/e2e/audio-graph/`; tests beside the sources.
- **Approach:** The transport keeps its five places: previous chapter, back 15, play, forward 30, next chapter. Speed, chapters and the sleep timer are three icon buttons beside the volume and the device, each with a name and a popover or list; the party invitation is hidden for spoken items. Below 768 pixels they move into one More menu. Back to Music appears while a queue is kept: it saves the position, closes the spoken item and shows the queue, paused, at its current song. A book that is started while the active device does not play spoken items starts on the member's own device. The media keys and the lock screen move by chapter and skip 15 and 30 seconds. The rate is set again at every load and swap of the two audio elements, and the pitch is preserved.
- **Execution note:** Check first in WebKit that an MP3 without a length header plays to its end at 1.5 times; a test comment in the repository says it does not. If it fails, name Safari's limit in the app before the rest is built.
- **Test scenarios:**
  - Covers AE1. A book of 40 files continues in file 17 at 12:00 and shows the time in the book.
  - Covers AE5. Back to Music after an episode shows the queue at its fifth song.
  - Resuming hours into a file that is still being converted shows Preparing, and the stored position does not change meanwhile.
  - A resume at 50:00 of the one-hour MP3 of variable bit rate plays that mark within two seconds in each browser.
  - A headset's next button during a book moves by chapter and leaves the song queue alone.
  - Next chapter at the end of a file opens the next file.
  - Covers AE7. A second browser shows the time at 1.5 times.
  - After a pause of two hours play goes back 10 seconds, not across the beginning.
  - "End of chapter" stops there also when the speed changes meanwhile.
  - Crossfade is on for music and does not happen between two files of a book.
  - Times above one hour show hours.
- **Verification:** The unit tests and the audio graph suite pass in Chromium, Firefox and WebKit.

### U8. Web: audiobook pages

- **Goal:** Members browse and find books in the web app, and administrators correct them.
- **Requirements:** R2, R11, R13; KTD14.
- **Dependencies:** U5, U7.
- **Files:** `ui/web/src/features/audiobooks/`, `ui/web/src/features/layout/` (routes, switcher, sidebar, icons, media types), `ui/web/src/features/library/api/library-api.ts`, `src/UserPreference/` (media types), `ui/web/src/shared/lib/shortcut-definitions.ts`; tests beside the sources and in `ui/web/tests`.
- **Approach:** Home with Continue Listening, authors, series and recently added; a book page with one header line and the list of chapters. Covers use a square cell that shows the whole picture, because both square and 2:3 covers occur. Join With… in a book's menu opens a dialog that searches the other book and names the title and cover that stay. Split… opens the book's files, where the administrator selects those of the new book and gives it a title. Both ask for confirmation and show a failure in the dialog. The label "not scanned yet" goes for audiobooks.
- **Test scenarios:**
  - A member without an audiobook library sees no entry, and one with all seven types sees every entry.
  - Joining two books and splitting one work by keyboard, and a refusal shows its reason in the dialog.
  - A series lists its books by place, 2.5 between 2 and 3.
  - A chapter list of 600 entries scrolls without drawing all of them.
  - Marking a book as finished takes it out of Continue Listening at once.
- **Verification:** The web gates pass, and screenshots of the pages in a light and a dark mood are checked against `ui/DESIGN.md`.

### U9. Core and desktop app

- **Goal:** The desktop window has the pages and the playing of the web app.
- **Requirements:** R11, R13 to R20; KTD3, KTD11, KTD13.
- **Dependencies:** U7, U8.
- **Files:** `packages/baander-client-core/src/playback/`, `packages/baander-client-core/src/media/`, `packages/baander-client-core/src/library/`, `packages/baander-client-core/src/settings/sidebar.cpp`, `ui/qt/qml/desktop/screens/audiobooks/`, `ui/qt/qml/desktop/screens/admin/library/LibraryListTab.qml` (the label for audiobooks), the desktop's settings pages (default speed), `ui/qt/src/playback/`, `ui/qt/src/platform/` (media controls with rate); tests in `packages/baander-client-core/tests`, `ui/qt/tests`.
- **Approach:** Speed, chapters, skips, rewind after a pause and the sleep timer are rules of the core with a clock it can be given. MPRIS and the other system controls report the rate and offer the skips. A book at a changed speed is not "bit-perfect". Back to Music, the slider over the chapter, and joining and splitting books follow the web app.
- **Test scenarios:**
  - The core maps a time in the book to file and offset and back for every boundary of a 40-file book.
  - Speed 1.5 with the equalizer and normalization on plays to the end in real mpv.
  - Closing the app while offline keeps the position and sends it later.
  - The full-file loudness measurement never starts for a book.
  - A resume at 50:00 of the one-hour MP3 of variable bit rate plays that mark within two seconds.
- **Verification:** The core's and the desktop client's test suites and audits pass, and the installed desktop app is rebuilt from the landed revision.

### U10. Podcasts

- **Goal:** Podcast libraries work on the server, in the web app and in the desktop window.
- **Requirements:** R7 to R13, R16, R19, R21.
- **Dependencies:** U8, U9.
- **Files:** `src/SpokenAudio/`, a migration, `ui/web/src/features/podcasts/`, `ui/qt/qml/desktop/screens/podcasts/`, `src/Activity/Interface/Controller/UserRecentController.php` (documentation of the media type), the operator pages; tests as in U4, U8 and U9.
- **Approach:** A show is its folder; its name, author and picture are what most episodes carry. An episode's date is the full date of its tag, a sidecar's, the one in the file name, the year, and last the file's own time, which is marked as uncertain. Sidecar files of common download tools (`.info.json`, `.nfo`, `folder.jpg`) are read. The row per member and show (KTD4) comes with this unit and holds speed and order. The label "not scanned yet" goes for podcasts in both apps.
- **Test scenarios:**
  - Episodes with RFC 2822 dates, ISO dates and dates in names sort together.
  - One episode with a different album tag stays in the show.
  - A show turned to oldest first stays so on another device, and Continue Listening offers its next episode; a show in newest-first order offers only started ones.
  - A speed set for a show holds for its next episode.
  - A folder with 3,000 episodes imports in batches, and the show's page opens within a second.
  - Deleting an episode file keeps the member's mark while the file is only unavailable.
- **Verification:** The gates of U4, U8 and U9 pass again, and the page that could only be empty shows the member's shows.

### U11. Android phones and tablets

- **Goal:** Members listen on phones and tablets, also with the screen off and in the car's controls.
- **Requirements:** R13 to R21.
- **Dependencies:** U9, U10.
- **Files:** `ui/android/app/src/main/kotlin/app/baander/listening/`, `ui/android/playback/`, `ui/android/app/src/main/kotlin/app/baander/library/Place.kt`, `packages/baander-client-core/kotlin/`; tests in `ui/android/app/src/test`, `ui/android/playback/src/test`.
- **Approach:** `PresentedPlayer` offers skip back, skip forward and speed for spoken items and names their media type. After a restart the notification offers the last book at its position.
- **Test scenarios:**
  - The notification of a book shows skip buttons, that of a song next and previous.
  - A phone call pauses the book and play goes back 3 seconds afterwards.
  - An Android TV shows neither entry.
  - A resume at 50:00 of the one-hour MP3 of variable bit rate plays that mark within two seconds.
- **Verification:** Unit and picture tests pass, and a book plays for an hour on an emulator with the screen off.

---

## System-Wide Impact

- **Playback contract.** A third kind and a rate reach Session, delivery, grants, the web app, the core and through it the desktop and Android apps (U6). Party, Cast and TV destinations do not declare the kind and refuse it.
- **Music.** Nothing in music reads changes; a test in U4 proves that books stay out. A book that was in a music library stays there as an unavailable album until an administrator deletes it, by today's rule for missing files.
- **Account deletion.** Positions join the rows that the deletion locks (KTD12).
- **Subsonic clients.** Books that a household keeps in a music library today stay there until it moves them.

## Risks and Dependencies

| Risk | Effect | Answer |
|---|---|---|
| Folder rules meet a layout nobody thought of | Books split or merged | R11 corrects them; the rules are a table that grows by a row |
| WebKit stops at a raised speed | No speed in Safari for some files | U7 checks it first and names the limit |
| A conversion of a long file does not finish within an hour | A book in a rare format does not play in a browser | KTD10; the measurement in U6 decides whether a conversion per chapter is worth its own work |
| A tab that was loaded before U6 does not know the new kind | It shows an error for playback once a browser declares `spoken` | U6 lands the parsers before any client declares the kind; the landing report of U7 says that open tabs need a reload, and the installed desktop app is rebuilt first |
| Players miss a place in an MP3 of variable bit rate | A book continues seconds away from where it stopped | U1 measures it before U6 designs the delivery; KTD10 has the stream copy as the answer |
| No real podcast folder was seen | Dates and names of a tool are read wrongly | U1's samples, and the owner's own files when there are some |

## Verification Contract

| Gate | Applies to |
|---|---|
| `make phpstan PHPSTAN_OPTIONS='--no-progress'`, `composer check:imports`, `vendor/bin/deptrac analyse --no-progress`, `composer check:tooling-architecture`, `composer check:tooling-format` | U1 to U6, U10 |
| Focused backend tests, then one complete backend run (`php scripts/test.php run backend`), which also compares lock orders | U4, U5, U6, U10 |
| In `ui/web`: `yarn typecheck`, `yarn lint`, `yarn test`, `yarn build`, `yarn generate:check`; the audio graph suite in three browsers | U6, U7, U8, U10 |
| `ctest` for `packages/baander-client-core` and `ui/qt`, with their include, route, name and typography checks | U6, U9, U10 |
| In `ui/android`: `./gradlew assembleDebug check` | U11 |
| `php scripts/build-website.php` for the manual pages | U4, U5, U10 |
| The sample set on the owner's server | U4, U7, U9, U10 |

## Definition of Done

- Every requirement has a passing test or a recorded check, and formats and devices that were never tried are named.
- The sample set imports without corrections, and a book started in one app continues in another within two seconds of the same place.
- `CONCEPTS.md` defines audiobook, show, podcast episode, listening position and finished mark. The operator guide has a page on audiobooks and podcasts with the folder layouts, and each command has its page.
- `ROADMAP.md`, `PRODUCT.md` and `STRATEGY.md` say what works and what is left, among it feeds and Subsonic.
- Code from abandoned attempts is gone, and this plan is removed with its last unit.

## Sources

- Playback and session: `src/Session/Domain/Model/ListeningSession/ListeningSession.php`, `src/Session/Domain/Model/Playback/PlaybackMedia.php`, `packages/baander-client-core/include/baander/client/playback/music_playback.h`, `packages/baander-client-core/include/baander/client/media/viewing_progress.h`, `ui/web/src/features/player`.
- Import and tags: `packages/baander-media-metadata/src/Parser/Mp4Parser.php`, `packages/baander-media-metadata/src/Parser/Id3Parser.php`, `src/Transcode/Infrastructure/FFmpeg/FFprobeArguments.php`, `src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php`.
- Learnings: `docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`, `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`, `docs/solutions/best-practices/verify-aac-copy-after-normalizing-transport-framing.md`.
- Layouts and complaints elsewhere: [Audiobookshelf's directory structure](https://www.audiobookshelf.org/docs/documentation/libraries/book-library/directory-structure), [lost progress after a rename](https://github.com/audiobookshelf/audiobookshelf/issues/5379), [repeated chapter lists](https://github.com/audiobookshelf/audiobookshelf/issues/4655), [Jellyfin's books of several files](https://github.com/jellyfin/jellyfin/issues/10668), [tags in the Plex guide](https://github.com/seanap/Plex-Audiobook-Guide).
- Positions between devices: [how Voice compares them](https://github.com/PaulWoitaschek/Voice/blob/main/docs/playback.md).
