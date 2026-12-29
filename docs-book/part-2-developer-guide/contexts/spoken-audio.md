# Spoken Audio

The SpokenAudio context keeps audiobooks: the books, the audio files that hold them, and the chapters of these. Library finds the files, Transcode measures and digests their audio, the `baander-media-metadata` package reads their tags, and Media stores the covers. Nothing in Catalog refers to a book, so books appear in no list, count or recommendation of music.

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

## Queries

`AudiobookCatalogQuery` answers the administrators' list, one book and the review list. With 5,000 books of 20 files each, a page of 50 books took 133 ms, a page for two words 40 ms, the review list 41 ms and one book 2 ms, each with its count. The queries of an import use the indexes on book, digest, audio digest and import folder. The index on the import folder is ordered by bytes (`text_pattern_ops`), so that the question whether books lie below a folder is a range.

## Lock Order

| Transaction | Locks |
|-------------|-------|
| Import | Shared advisory lock of the library's imports; the library's row `FOR KEY SHARE`; the advisory lock of its audiobooks; the file-index rows of the message `FOR SHARE`, in the order of their paths; books; files; chapters |
| Cover | The library's row `FOR KEY SHARE`; the advisory lock; the new image; the book |
| Correction | The library's row `FOR KEY SHARE`; the advisory lock; books; files |

No transaction of this context locks a row that belongs to a member.
