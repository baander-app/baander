# Spoken Audio

The SpokenAudio context keeps audiobooks: the books, the audio files that hold them, the chapters of these, and where each member is in them. Library finds the files, Transcode measures and digests their audio, the `baander-media-metadata` package reads their tags, and Media stores the covers. Nothing in Catalog refers to a book, so books appear in no list, count or recommendation of music.

The rules that tell shows and episodes of a podcast library apart are here too (`ShowGrouping`, `EpisodeNameParser`), but nothing imports podcasts yet.

## Domain Models

| Model | Purpose |
|-------|---------|
| `Audiobook` | One recording of a book: its `BookFacts`, its length and its cover. A correction locks a `BookField` |
| `AudiobookFile` | An audio file with what the import read from it (`AudioFileContents`), its book, and its position among the files that play. A file that is gone or cannot be played has no position |

The chapters are rows of `audiobook_chapters`, as the file or its cue sheet lists them, with times from the beginning of the file. `BookChapters` makes the list of the book when it is read: it clips the chapters to their file, drops those shorter than 0.1 seconds, uses a list that every file repeats once, and makes a chapter of a file without one when the book has several files.

### Rules

| Service | Decides |
|---------|---------|
| `BookGrouping` | Which files are one book, from their paths and tags |
| `BookNameParser` | What the name of a folder or file says: title, series, place, year, narrator, ASIN |
| `PlayingOrder` | The order of a book's files |
| `FileMatching` | Which stored file each found one is |
| `BookDescriber` | What a book is, from the files beside the audio, then the tags, then the names |
| `NameKey` | Which spellings are one name: it ignores case, accents, spaces and signs, and writes `ø` like `oe` |
| `PositionTransfer` | Where members are after files changed their books |

`NameReading` holds the words for disc, part, chapter, volume, season and episode in five languages, which the rules share.

## Import

The scan publishes one message for each book folder together with its subfolders for discs and parts. `AudiobookScanner` asks `SpokenAudioFoldersInterface` for that folder, because the words are this context's. A subfolder that is named by a number alone is among them: only the tags tell whether it is a part. A folder with more than 100 files gives several messages.

[`AudiobookIngest`](../../../src/SpokenAudio/Application/Service/AudiobookIngest.php) implements Library's `LibraryFilesIngestInterface` for the type `audiobook`. For each message it

1. reads the files beside the audio, and each audio file whose contents no stored file has: length and codec through FFprobe, tags, chapters, and the digest of the audio;
2. finds out which stored files with the same audio left their paths;
3. opens the transaction, returns when a delete with files holds the library, takes the library's lock and checks the digests in the file index again;
4. files everything through [`BookFiling`](../../../src/SpokenAudio/Application/Service/BookFiling.php);
5. after the commit, looks for the cover of each book whose files changed. The picture is read then, because only then is it known which files are the book, and is stored in a transaction of its own.

`AudiobookRepositoryInterface::lockLibrary()` holds back every other writer of the library's books: the row of the library `FOR KEY SHARE`, then a transaction-scoped advisory lock. Two workers with parts of one book therefore take turns, and the second completes the book of the first.

### Which file is it?

A file is known by its digest, then by the digest of its audio, and last by its path.

The digest of the audio covers the packets of the stream without tags, pictures and chapters. It is needed because a tag program that also renames changes the file's digest and its path at once, and a new first part moves the names of all others on. Transcode's `AudioDigestPort` computes it with FFmpeg's `streamhash` over copied packets, once for each file. On 86 recordings of 31.6 hours that took 0.8 seconds for an hour of audio, and 1.2 seconds of processor time.

A stored file with the same audio is the found one only when its audio left its old path: nothing is there, other audio is, or a drive that ignores letter case answers to both names. Otherwise the found file is a copy, and a new file. While a folder may only be disconnected, its files stay where they are.

A stored file at whose path another one was found goes to where the file index has its contents now, and a file that it finds there gives way in turn. The unique key on library and path is deferred for that. When its contents are nowhere, it takes the new contents at its path, if no stored file has their audio, or it is removed.

### Which book is it?

[`BookShelves`](../../../src/SpokenAudio/Application/Service/BookShelves.php) loads all files of the folders and books that the message touches, groups them with `BookGrouping`, and gives each group a book:

- A group keeps the book that has most of its files there. Where several books have, the one with the most files in the group stays, and the others are emptied and removed.
- A group that no book claims becomes a book.
- A file that an administrator placed, by a join or a split, stays in its book. An unplaced file in such a group belongs to the book of the placed file that it follows in playing order.
- Files that are gone stay in their books without a position, so that they are known when they return, and so that one new file in place of all parts still belongs to the book.

It then sets the positions and the length, describes the book, and writes the rows that changed. The files of a joined book play group after group in the order of their folders, and the first group describes it. An unchanged folder writes nothing, also in a full rescan.

Files beside the audio describe a book only when it has its folder to itself. What they said is kept with the book (`described`), because a book is also described again when a message brings only other files.

### Files that cannot be played

A file that FFprobe cannot measure is kept as `damaged`, and one with another format as `unsupported`. Both have no position, are listed for review, and are read again by a full rescan. A file that cannot be opened, or a program that cannot run, fails the import of that file instead, and the next scan repeats it.

## Corrections

Each correction is a command that a controller and a console command share, and runs in one transaction under the library's lock.

| Command | Effect |
|---------|--------|
| `CorrectBookCommand` | Sets fields and locks them. The series and the place in it are one field |
| `SetBookCoverCommand` | Stores a picture as the cover and locks it |
| `JoinBooksCommand` | Places the files of both books in the first one and removes the other |
| `SplitBookCommand` | Places some files in a new book and the others in the old one |

A book stays in its library, because the members of another one may not open its files.

## Listening Positions

`listening_positions` holds one row per member and book: the file, the offset in it, the time in the whole book, the time of the report, the time the book was finished, and the member's speed for it in hundredths. For a member, each book is new, started or finished: a started one has a place, a finished one a finished time, and no row has both.

The file and the offset are the place. The time serves only while the file does not play, because it was deleted, is gone or is damaged. [`BookTimeline`](../../../src/SpokenAudio/Domain/ValueObject/BookTimeline.php) is the files that play now, one after the other, and `locate()` finds a stored place in it. Every answer to a member holds the place that this gives, so a client does not have to know the rule.

[`ReportListeningPositionHandler`](../../../src/SpokenAudio/Application/CommandHandler/ReportListeningPositionHandler.php) decides what a report means:

- The newest report wins, and one from the future counts as now.
- In the last minute the book is finished. The place is cleared, so the book opens at its beginning.
- The first 30 seconds of a book without a place store nothing. A later place of a finished book makes it a started one again.

A mark as not finished clears the place and the finished time and keeps the time of the report, so that a report from before it, which arrives late, changes nothing.

The member's default speed is the user setting `spoken_audio.speed_percent`, which clients read and write like every other one at `/api/user/settings`.

### When files move

[`PositionsOfBooks`](../../../src/SpokenAudio/Application/Service/PositionsOfBooks.php) runs in each import, join and split that changes which files a book has or how they play. `PositionTransfer` decides:

- A position goes to the book that has its file. A member who already has a position there keeps both rows.
- A book that went into another one is a part of it. The member finished the whole when they finished every part. Otherwise their place in the first unfinished part that they started is kept, and without one the book opens where the first unfinished part begins.
- The time in the book is computed again.

A new file is no part in this sense: a finished book to which a file is added stays finished.

## Members' Reads

[`MemberAudiobookQuery`](../../../src/SpokenAudio/Infrastructure/Doctrine/Query/MemberAudiobookQuery.php) answers members. Each query takes the member's `LibraryReadScope`, leaves out books none of whose files is there, and answers no path.

| Route | Answer |
|-------|--------|
| `GET /api/audiobooks` | Books by title, author, date or place in the series; `q`, `library`, `author` and `series` narrow the list |
| `GET /api/audiobooks/authors`, `GET /api/audiobooks/series` | The authors or series with the number of their books |
| `GET /api/audiobooks/{publicId}` | One book with its chapters and the files that play |
| `GET /api/user/continue-listening` | Started books, the last played first |
| `PUT /api/audiobooks/{publicId}/position`, `/finished`, `/speed` | The member's state in the book |

An author or a series has no ID. Its name in any spelling is the filter, because both sides are folded by `NameKey`. The repository stores the keys with the book (`search_key`, `author_keys`, `series_key`), so no query folds a row. The general search of an app can ask the first three routes with `q`.

### Query plans

Measured with 5,000 books of 20 files each, 20 members with up to 300 started books, and pages of 50, on a machine that ran other tests too. Custom and generic plans pick the books of a page in the same way and differ only in how they join the rows of these.

| Query | Time with its count |
|-------|---------------------|
| By title, first page | 98 ms |
| By title, last page | 102 ms |
| By author, or the last added | 99 to 112 ms |
| Two words | 24 ms |
| The books of one author or series | 5 ms |
| Authors | 103 ms |
| Series | 58 to 63 ms |
| Continue Listening | 28 ms |
| One book | 2 ms |

The page by title reads `idx_audiobooks_title_id` and takes 3 ms; the count takes the rest, because it looks up a file of each book in `library_file_index`, 14 µs a book. A search without words adds no condition: with an empty list of patterns the planner expected few rows, sorted all books, and took 118 ms for the page alone.

## Queries

`AudiobookCatalogQuery` answers the administrators' list, one book and the review list. With the 5,000 books of the [query plans](#query-plans) above, the review list took 41 ms, one book 2 ms, and the list by title about the time of a member's. The queries of an import use the indexes on book, digest, audio digest and import folder. The index on the import folder is ordered by bytes (`text_pattern_ops`), so that the question whether books lie below a folder is a range.

## Lock Order

| Transaction | Locks |
|-------------|-------|
| Import | Shared advisory lock of the library's imports; the library's row `FOR KEY SHARE`; the advisory lock of its audiobooks; the file-index rows of the message `FOR SHARE`, in the order of their paths; books; files; the books whose files changed `FOR UPDATE`, in the order of their IDs; the positions in them, in the order of books and members; removed files and books; chapters |
| Cover | The library's row `FOR KEY SHARE`; the advisory lock; the new image; the book |
| Correction | The library's row `FOR KEY SHARE`; the advisory lock; books; files; for a join or a split the changed books and their positions, as in an import |
| Position, finished mark, speed | The member's row `FOR SHARE`; the book `FOR KEY SHARE`; the position |
| Account deletion | The member's row; the member's positions, in the order of their books |

- `FOR KEY SHARE` on the member would pass the lock that an account deletion holds, and the deletion would then hold positions that the report waits for.
- An import takes the changed books `FOR UPDATE` before their positions, because a report holds its book while it waits for a position. It deletes files and books last for the same reason.
- An import adds no position. An insert checks the foreign key to the member and would wait for a deletion that waits for the positions.
- [`SpokenAudioAccountDeletionLock`](../../../src/SpokenAudio/Infrastructure/Doctrine/SpokenAudioAccountDeletionLock.php) takes a deleted member's positions before the cascade does, whose order no plan promises.

`AccountDeletionSpokenAudioLockTest` lets a report, a join and a deletion meet in pairs.
