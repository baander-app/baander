# Books

The Books context keeps EPUB books: titles with their authors and series, the files that hold a book, its text, where each member stopped reading, and what they marked. Library finds the files, Transcode opens and prepares them, Media stores the covers. Nothing in Catalog, Reading or SpokenAudio refers to a book.

## Domain Models

| Model | Purpose |
|-------|---------|
| `Book` | A book of a library with its `BookFacts`: title, authors, series, number, year, publisher, language and description. A correction locks a `BookField`; the series and its number are one |
| `BookFile` | A file that holds a book, with what the import found in it (`FileContents`). An administrator who joins or separates files makes them *placed*, and no import moves such a file to another book |
| `BookMark` | A member's bookmark, or highlight of a passage, with an optional note |

A book belongs to one library for good. Its row and those of its files hold the library, which the live updates and the member reads use.

`BookFacts` come from all files of a book, the oldest first, and then from their names. [`StatedFacts`](../../../src/Books/Domain/Service/StatedFacts.php) makes them of what a package states, which anybody can have written: one line without control characters for each name, no author that calibre writes for a book without one, `2` for `2.0`. [`BookFileName`](../../../src/Books/Domain/Service/BookFileName.php) takes the halves of `Ghita Nørby - Fyrmesteren` for author and title only when a folder has the name of one of them, because people also write the title first.

### Sections and places

`BookLayout` holds the sections of a file with their lengths, the chapters, and the place where its back matter begins. A `Place` is a section, counted from 1, and a character in it, counted from 0. Transcode defines [how characters are counted](transcode.md#places-and-characters), and the text of a section in `book_section_texts` is the text that was counted.

The numbers of a place belong to one text. A member's place and marks are therefore stored as an [`Anchor`](../../../src/Books/Domain/ValueObject/Anchor.php): the place, the 32 characters on either side of it, the `numbering`, a hash of the texts of all sections, and the share of all characters before it. While the file that members read has the same numbering, the numbers count. Otherwise [`PlaceFinder`](../../../src/Books/Domain/Service/PlaceFinder.php) looks for the words, and of several places with the same ones it takes the nearest to the old share. The first characters of a section are often those of every other, such as the title of the book, so an anchor there keeps 160 characters behind the place. A passage in which something was corrected lies between the words before and behind it. Where the words are gone, the old numbers stay, as far as the book has them.

That happens whenever a place is read, and nothing is rewritten. An import that replaces the text of a file so needs no lock on the rows of the members, a file that comes back finds the places that were made in it, and a change of the counting rules needs no migration.

## Import

[`BookIngest`](../../../src/Books/Application/Service/BookIngest.php) implements Library's `LibraryFilesIngestInterface` for the type `book`. It works as the [import of Reading](reading.md#import) does: it reads a file through Transcode's `BookDocumentPortInterface` before the transaction, takes the library's lock, checks the hash in the file index again and lets [`BookFiling`](../../../src/Books/Application/Service/BookFiling.php) decide which book the file is.

A file is known by its hash, then by its text, and last by its path. The text comes second because calibre writes the whole package anew when somebody corrects a title in it, often together with the name.

| What the import finds | What it does |
|-----------------------|--------------|
| A hash that a file has whose path no longer holds it | Moves the file. Names that were swapped or moved on by one are followed through the chain |
| A new hash with the text of such a file | Moves the file and replaces its contents |
| Another file at a known path | Replaces the contents, and the book stays with its places and marks. When another file of the book still has the old text, the new one is a book of its own. A copy that was deleted has no say in this, although its row stays with the book |
| A new file with the hash or the text of a known one | Adds it to that book |
| Anything else | Adds a book |

`BookText::digest()` is what makes two texts one: letters, digits and signs without spaces, pictures and invisible characters. Below 1,000 letters it is null, since the volumes of a picture book share the few words that they have; such files are one book only with equal hashes.

The database cannot arbitrate two imports of one book, because an administrator can decide otherwise than the text says. `BookRepositoryInterface::lockLibrary()` holds back every other writer: the row of the library `FOR KEY SHARE`, then a transaction-scoped advisory lock.

On 31 December 2026 the import went through 298 free sample books: those of Project Gutenberg and Standard Ebooks, the samples of the EPUB 3 project and the tests of the W3C. One of them was damaged. The 36 of Project Gutenberg took 39 seconds in a row beside other work on the computer, 1.1 seconds for a book on average and 3.7 for the slowest.

### Files that cannot be read

`BookCondition` keeps why a file has no text: `damaged`, `protected` or `unsupported`. The book is listed with what its package states. An import reads such a file again: that of `app:library:scan --rescan`, and that of the next scan after the rules became newer.

### Older rules

`book_files.rules_version` is the `PreparedBooksInterface::VERSION` that a file was read by. A file with an older one counts its places in another way than the prepared form does, so it is read again, as is one that older rules could not read: the scan publishes such files although they have not changed (`OutdatedBookFilesInterface`), and `BookFiles::address()` queues the file of a book that somebody opens and answers 503 until it is read. [`WorkRounds`](../../../src/Shared/Application/Service/WorkRounds.php) keeps that to one message for each file.

## The file that members read

[`BookFileResolver`](../../../src/Books/Infrastructure/Doctrine/Query/BookFileResolver.php) picks it: one that is there, then a readable one, then the oldest. The oldest, unlike in Reading, because the places count its text; a better file that arrives later would move every place through the search for words. Lists, texts, places, the prepared form and the original file all use this choice.

## Prepared files

`GET /api/books/{publicId}/files` prepares the book through Transcode's [`PreparedBooksInterface`](transcode.md#the-prepared-form) and answers the address of its folder, `/api/books/files/{publicId}/{revision}/`. It waits while the book is prepared; when that takes too long, it answers 503 with `Retry-After`.

A client shows the sections in a frame or a web view, which sends no token. The answer therefore sets the [book cookie](../../../CONCEPTS.md#book-cookie), whose value is an expiry and the signature of the address by `StreamAuthPortInterface`. The browser sends it with every file below the address and with nothing else. A signature in the path would reach the access logs of every proxy in front, and one in the query is lost at the first relative address in a style sheet.

- **Expiry:** between 12 and 24 hours. All cookies of one half day end together, so that a book that is opened again keeps what the browser has stored.
- **Revision:** a hash of the library, the file's hash and the version of the rules. A changed book has another address, so its files can be cached as `immutable`; a former address answers 404.
- **Rights:** the route is public in the firewall and takes the cookie or a member's token. Everything that opens nothing is a 404. The cookie is bound to a book and a revision, and to no member or session, as a [signed delivery URL](../../../CONCEPTS.md#signed-delivery-url) is.
- **Headers:** a Content-Security-Policy of its own, which allows no script, no frame and no address outside of the server, `nosniff`, and `private` for caches.

`GET /api/books/{publicId}/file` sends the original under the permission to download, which the [Download context](download.md) answers. It also works for a book that cannot be opened.

## Search

### Books by name

`GET /api/books?q=` finds books whose title, authors and series hold every word. Both sides are folded by `NameKey`, which writes `ø` like `oe`, and the folded text is stored as `books.search_key`. The filters `author` and `series` compare folded names, because an author or a series has no ID.

### Words in the text

`GET /api/books/search?q=` searches all books that a member can open, and `GET /api/books/{publicId}/search?q=` one. Both read the query as [Reading](reading.md#words-on-the-pages) does, with `SearchedWords`.

[`SearchPassages`](../../../src/Books/Domain/Service/SearchPassages.php) cuts a text into passages of at most 2,000 characters that end where a paragraph ends, if they can, and repeat the last 200 characters of the one before. All words of a query have to stand in one passage. A passage knows its span in the section, whose text has other lengths.

`ReadableText` is the text of a passage as a person reads it: letters in one form (NFKC), no soft hyphens or other invisible characters, which PGroonga's normalizer keeps, and a line break between paragraphs, so that the last word of one and the first of the next stay two words. It knows for each of its characters where it stands in the section. Words are compared without accents (`UnaccentedText`), so that `cafe` finds *café*; `å`, `ä`, `ö` and `ü` are letters of their own.

A search in Chinese, Japanese, Korean, Thai, Lao, Khmer or Burmese finds a word anywhere in a text, because these scripts put no space between words, or add particles to them. PGroonga's tokenizer does the same for the first three. A text of the others it divides at the marks inside of syllables, so [`IndexedText`](../../../src/Shared/Infrastructure/Doctrine/IndexedText.php) stores their characters one by one in `book_passages`, and a word of them is searched as a phrase.

- **All books:** [`PassageSearchQuery`](../../../src/Books/Infrastructure/Doctrine/Query/PassageSearchQuery.php) counts the passages of each book in the index and answers the books with the most first. For the best three passages of each book on the page, `Finds` then looks for the words in the text of the section and gives them their places.
- **Common words:** when more than 100,000 passages hold the words, the answer is 422 with the reason `words_too_common`, and nothing is counted. `WordIndex` ends every search after five seconds besides, with the reason `query_time_limit` that holds for all queries.
- **One book:** the server goes through the text of all sections and leaves the index alone. The finds come in the order of the book, each with its places, its chapter and a line around it. A passage repeats the end of the one before it, and words that were listed there are left out.

A client marks a find by its places. It does not search on its own, since the words of the server's text and those on the screen are counted alike.

Measured on 31 December 2026, on a desktop with 16 threads that ran other jobs, with 1,000,000 generated passages in 4,000 books of half a million characters. The table took 1.4 GB, the index 2.1 GB, and building the index 3.5 minutes.

| Query over all books | Time |
|----------------------|------|
| A word in 10 passages | 6 to 9 ms |
| A word in 75,000 passages, in all books | 0.5 to 0.6 s |
| A phrase of three common words | 0.9 to 1.0 s |
| A word in more than 100,000 passages, until it is refused | 0.8 to 1.3 s |

The time grows with the number of passages that hold the words, because each is read from the table for its book. A web worker answers nobody else in that time, so a client searches when the member confirms the query and not with each letter.

Within one book of 500,000 characters a search took 35 to 75 ms, and 0.2 s for *og*; with 6,000,000 characters 0.4 to 0.9 s, and 2.5 s. A single section of 4,000,000 characters took 0.3 to 0.6 s, and 1.7 s for *og*. With 10,000 books the lists took 20 to 60 ms, the list of authors 130 to 190 ms and the review list 95 ms.

## Reading Positions

`book_positions` holds one row per member and book. A report names two places: the first character in sight, where the book opens again, and `end`, the place behind the last one. The newest report wins, and one from the future counts as now.

The progress of a book counts to that end, as the reader's own bar does. The row keeps the number of characters between the two places (`characters_in_sight`) and not the second place: when the book gets another text, the first one is found again by its words, and a number still fits behind it.

A book is read when `end` leaves no text before its back matter, or before the end of its last section in reading order when nothing says where the back matter begins (`BookLayout::isReadAt()`). The last page of the text is therefore enough. Notes, which are often a section outside of the reading order, never end a book. Back matter that only a link reaches says nothing about that and is ignored. A read book has no place, so it opens at its beginning. A mark as unread keeps its time, so that a report from before it, which arrives late, changes nothing.

`GET /api/user/continue-reading/books` lists the books with a place, the last one first, also those that a member reads for the second time.

A client counts places in the text that it has loaded. A report, a bookmark and a highlight can name its `revision`; when the book has another one by now, the answer is 409 with the reason `book_changed`, and the client loads the book again.

## Marks

`book_marks` holds bookmarks and highlights of all members. A bookmark stands before a character, and a partial unique key allows one for each member, book, numbering and place. A highlight has a passage, one of four colors and its text, which the server takes from the section: a client sends a start and an end.

| Route | Does |
|-------|------|
| `GET /api/books/{publicId}/marks` | Lists the member's marks of a book in its order, at the places where they stand now |
| `PUT /api/books/{publicId}/bookmarks/{section}/{character}` | Sets a bookmark. A body without `note` leaves a stored note alone; an empty one or null removes it. A repeated request changes nothing |
| `POST /api/books/{publicId}/highlights` | Adds a highlight; a repeated request adds another |
| `PUT /api/books/marks/{publicId}` | Changes the note of a mark or the color of a highlight. What the body leaves out stays |
| `DELETE /api/books/marks/{publicId}` | Removes a mark of either kind, and succeeds without one |
| `GET /api/user/book-marks` | Lists the marks of all books that the member can open now, the last changed first. The note and the passage together have to hold every word of `q` |

`MarkText` in Shared holds the limits, which are those of Reading: 2,000 characters for a note, 4,000 for a passage, and 2,000 marks of a member in one book. The devices of one member share the lock on the account, so requests at the same moment can pass the last one by a few.

A member's love of a book is a kind of the [loves in Activity](activity.md).

## Lock Order

Every write of a member runs in [`MemberBookWrite`](../../../src/Books/Application/CommandHandler/MemberBookWrite.php): the account `FOR SHARE`, the book `FOR KEY SHARE`, then the place or the mark. Whatever joins or removes books locks the books, then all places in them, then all marks, before its first change. [`BooksAccountDeletionLock`](../../../src/Books/Infrastructure/Doctrine/BooksAccountDeletionLock.php) takes those of a deleted member in the same order: the places by book, the marks by book and ID.

- `FOR SHARE` on the account, because an account deletion holds that row `FOR NO KEY UPDATE` while it collects the member's rows, which `FOR KEY SHARE` passes.
- A change of a mark looks up its book first. When it waited for a join, the book is gone and the mark in the other one, so `MemberBookWrite::ofMark()` looks again.
- The loves need no order of their own. A join changes one for each member, after the places and the marks.

`BookRaceTest` makes each of these meet an account deletion, a join or an import, and fails without the lock in question.

## Corrections

Each correction is a command that a controller and a console command share, and runs in one transaction under the library's lock.

| Command | Effect |
|---------|--------|
| `CorrectBookCommand` | Sets the title, the authors or the series and locks what it sets |
| `JoinBooksCommand` | Moves the files, places, marks and loves of one book into another and removes the emptied one. Where a member has a place in both, the later one stays, and either read mark is kept. Bookmarks at one place of one text become one with both notes |
| `SeparateBookFileCommand` | Makes a file a book of its own. Places and marks stay where they were made. The last file of a book cannot leave it |

The review list names files that cannot be read, books without an author, and pairs of the same edition: two books of one library with the same identifier and the same title whose texts differ. A pair leaves the list when an administrator joins or separates it, or sets the title of one, also to what it is. Two books with the identifier alone in common are not named, because makers of e-books copy it from one volume to the next.
