# Reading

The Reading context keeps magazines, newspapers and other PDF files, and comics: titles, their issues, the files that hold an issue, where each member stopped reading, and the pages and passages they marked. Library finds the files, Transcode opens and draws them, Media stores the covers. Nothing in Catalog refers to an issue.

## Domain Models

| Model | Purpose |
|-------|---------|
| `Publication` | A title of a library. Its `titleKey` says which file names belong to it. A rename locks the title and leaves the key alone. `rightToLeft` is the direction it is read in, with a lock of its own. Its [language](#languages) is not part of the aggregate |
| `Issue` | One number of a publication, with its `IssueKind` and its `IssueDesignation`. A correction locks the designation, a move locks the publication. The kind never changes |
| `IssueCopy` | A file that holds an issue, with what the import found in it (`IssueContents`) |
| `PageMark` | A member's bookmark of a page, or highlight of a `Passage` on it, with an optional note |

An issue belongs to one library for good, that of its publication, so its row holds the library too: the live updates and the member reads use it.

`PublicationTitleKey` folds the spellings of one title, `ø` and `oe` among them, with `NameKey` of Shared. The vowel signs of scripts such as Thai stay, because there they tell words apart. `IssueDesignation` keeps date, week, number, year and the name of a story as separate fields and computes none from another; its `sortKey()` gives the two columns that order the issues of a title. A magazine goes by its date or week, and a number between 13 and 53 counts as a week. A comic goes by its number from the start of its year, whatever date it has, and by its date only without a number.

### Kinds

`IssueFileType` tells a PDF from a comic by the extension, and with it the kind of an issue, whether its words are read, and the media type of a download. The scan lets a file in only when its first bytes agree with its extension (`DocumentFormat`), so no rename changes the kind of an issue. `IssueFileReader` decides by the first bytes again, because it opens a resolved path, whose extension can differ from that of the link in the library.

### Names

[`IssueFileNaming`](../../../src/Reading/Domain/Service/IssueFileNaming.php) names the title and the issue of every file, for the import, for corrections and wherever an issue is named anew.

- **A PDF** is named by its file name alone. `IssueNameParser` splits it into title and designation. It reads statements from the right, so a title may start with a number, and it reports a name whose statement cannot exist, such as week 54, as unread.
- **A comic** is named by a [`StatedIssue`](../../../src/Reading/Domain/ValueObject/StatedIssue.php): what its `ComicInfo.xml` says, completed field by field from what `ComicNameParser` reads in its path below the library. The path counts because a file such as `012.cbz` has its title in the folder.

`issue_copies.stated` keeps the first of the two, since an issue is named again whenever a file of it is renamed, joined or removed, and none of that opens the file. `ComicInfoReader` takes it from the bytes that Transcode hands over. They are untrusted: a text that is damaged, larger than 1 MiB or declares a document type says nothing, and the import goes on with the file name.

A volume without a number is the number. Beside one it becomes part of the title, *Sample Tales, Vol. 2* or *Sample Tales (2016)*, as each volume counts from 1. It does not for a chapter: `StatedIssue::$isChapter` is set by a name that says so, such as `c021`, and by `Manga` with `Yes` or `YesAndRightToLeft`, since those numbers count on through the volumes that collect them. Only `YesAndRightToLeft` turns the title.

`StatedIssue` brings a number into one form: `#4` is 4, `12/24` is 12 and `1,5` is 1.5. One that is not whole has no place in the integer column and stands in front of the story's name. A comic is never ordered by weeks, so the week in the name of a weekly is its number. Without a number and a volume, a date outside of brackets is read as `IssueNameParser` reads it.

`GivenName` in Shared checks what a person types for a title or a story: it needs a visible character and no control character, and is kept in composed form (NFC), in which the search compares letters. `ComicInfoReader` uses it as well.

## Import

[`PublicationIngest`](../../../src/Reading/Application/Service/PublicationIngest.php) implements Library's `LibraryFilesIngestInterface` for the type `publication`. For each file it

1. looks for copies with the file's hash that this file may be: the one at its path, and those whose own path no longer holds these contents, because nothing is there, another file is, or a drive that ignores letter case answers to both names. A folder that may only be disconnected leaves its copies where they are;
2. unless one of them was read completely, reads page sizes, text and cover through Transcode's [document contract](transcode.md) and stores the cover's file, all before the transaction; a comic has no text, and its statement instead;
3. opens the transaction, returns when a delete with files holds the library, takes the library's lock and checks the hash in the file index again;
4. files it through [`IssueFiling`](../../../src/Reading/Application/Service/IssueFiling.php), which decides under the lock which copy the file is. When another import took that copy in the meantime, the file is read and the transaction runs once more;
5. removes the covers that no committed row uses.

A file is known by its hash first and by its path second. When a file takes the name of another one, `IssueFiling` asks the file index where the contents of that other copy are now and moves the copy there, and so on along a chain of names, so that swapped or shifted names carry their issues with the reading positions and marks along. The unique key on library and path is deferred for that. A copy whose contents are nowhere any more is removed when a known file took its path. A new file in its place replaces its contents and keeps the issue, unless another file of the issue still has the old contents: then it is a new issue.

`PublicationRepositoryInterface::lockLibrary()` holds back every other writer of the library's titles and issues: the row of the library `FOR KEY SHARE`, then a transaction-scoped advisory lock. No unique key could arbitrate two imports that find one issue, because what makes two files one issue is a comparison.

### Copies of one issue

Two files hold one issue when they have the same title, as many pages, and covers whose `CoverFingerprint` differs in at most 48 of 256 bits. The names cannot tell: suppliers name one issue by its Saturday, by the week that follows or by a number. On 55 files of 20 titles with nine issues in two copies each, copies differ in 0 to 7 bits, and different issues of one title in 80 or more. The chapters of a comic often share their first page and their length, so two comics must not contradict each other either: `IssueDesignation::isOtherComicThan()` compares their numbers, their years and the names of their stories. A story that begins with a digit or a fraction is taken for a number here, as `1.MU` or `½` are: two files that stay apart can be joined by hand, while a wrong join takes an issue off the list. A comic and a PDF never hold one issue. The text layer is no measure either, because two copies of one issue shared as little as 63 percent of their words.

The designation of an issue comes from all of its files, unless an administrator corrected it. For a magazine, `IssueFileNaming::designationOf()` completes the name of the oldest file from the others. For a comic it takes what the files state first and fills the gaps from their names. In both steps a file with a number goes first, because its year belongs to that number, and a date never stands beside another year. `IssueFiling::designate()` runs after every change to the files of an issue, and then turns the title when one of the files is read from right to left and no administrator set the direction. Nothing turns it back, because many files are not marked.

An issue with a single file follows that file to another title when the file gets another name, or when new contents state another series. A comic with several files follows once all of them name the same title.

### Files that cannot be read

A damaged, encrypted or oversized file, an archive without a picture, and every file on a server that cannot confine the programs, becomes an issue without pages. `CopyCondition` holds the reason. A readable file whose cover or text could not be read keeps its pages and is marked by `fully_read`. A later import of either reads the file again.

A file that is gone keeps its copy, issue, positions and marks; member reads leave out an issue while none of its copies is available in `library_file_index`, as they do for videos.

## The best copy

[`IssueCopyResolver`](../../../src/Reading/Infrastructure/Doctrine/Query/IssueCopyResolver.php) picks the copy that gives an issue its pages: one whose file is there, then a readable one, then one with a text layer of its own, then the larger file, then the older row. The lists, the page pictures and the original file all use its choice.

## Search

Two searches answer different questions, and neither is a part of the other.

### Titles and issues by name

The general search of the web app asks each kind of media for itself. For Reading it asks `GET /api/reading/publications?q=` for titles and `GET /api/reading/issues?q=` for issues. [`NameConditions`](../../../src/Reading/Infrastructure/Doctrine/Query/NameConditions.php) turns the words into SQL conditions:

- A title has to hold every word. Both sides are folded as `PublicationTitleKey` folds a title, so `aeroe` finds *Ærø* also after a rename, which leaves the stored key alone.
- For an issue every word is part of the title or of the story, or names the issue. At least one has to name it or stand in the story alone, so that a title finds the title and not all of its issues. A number may be the day, week, number or year; `week 52`, `no. 3` and dates in digits say which. `IssueNameParser` knows the names of the months.

These queries have no index of their own. A search for issues folds each title once and each story once. With 10,000 issues, half of them comics with a story, it took 4 to 48 ms on a computer that had other work, and up to 128 ms for a word that all 5,000 stories hold.

### Words on the pages

`GET /api/reading/search?q=` searches all issues, and `GET /api/reading/issues/{publicId}/search?q=` one. [`IssueTextSearch`](../../../src/Reading/Application/Service/IssueTextSearch.php) answers at most 50 pages, those with the most matches, and the number of all pages found.

- [`SearchedWords`](../../../src/Shared/Domain/ValueObject/SearchedWords.php) reads the query as terms, each a [`SearchedTerm`](../../../src/Shared/Domain/ValueObject/SearchedTerm.php) in all of its spellings. The index knows nothing of `ø` and `oe`; the query asks for both. A page has to hold every term.
- Words in quotation marks are one term. They are whole words, stand next to each other in that order and are spelled in one way throughout: `"roedgroed med floede"` finds *rødgrød med fløde*, and not *rødgrød med floede*. A line break between them does not count, punctuation does. Chinese, Japanese and Korean words are found anywhere in a text. A mark that is not closed is ignored, so that the results stay while somebody types.
- [`PageSearchQuery`](../../../src/Reading/Infrastructure/Doctrine/Query/PageSearchQuery.php) looks the words up in the PGroonga index of `issue_page_texts.searched`, then keeps the pages of the copy that `IssueCopyResolver` picks for an issue in the member's libraries. Page numbers belong to a copy, so a page of another copy would open the wrong one.
- [`FoundLine`](../../../src/Shared/Domain/ValueObject/FoundLine.php) cuts one line out of the page's text, where the most of the words stand together. The answer holds the line in pieces, each with a flag for a match, because the text of a PDF is untrusted and a client must not read markup from it. Characters that turn the direction of writing are left out.

[`WordIndex`](../../../src/Shared/Infrastructure/Doctrine/WordIndex.php), which the [search in books](books.md#search) uses too, runs the query with `enable_seqscan` and `enable_bitmapscan` off, without Groonga's match escalation and for five seconds at most, for its transaction only. On a table of a few pages the planner would otherwise compare each text by PGroonga's default rules, which differ from those of the index, and without a score. On a large one it would take a parallel bitmap scan, whose workers do not share the scores: most pages then have a score of 0 and the order is wrong. With its usual threshold Groonga falls back to the beginnings of words when no page holds a whole word, so a short word would find more in a small library than in a large one.

On 5,980 generated pages of 700 words, a search took 2 to 17 ms, and 26 ms for a word on every page. On 65,780 pages its SQL took 2 to 51 ms, and 186 ms for a word on every page. Custom and generic plans use the same index. The first search of a database connection takes about 0.1 s longer, because PostgreSQL loads PGroonga then. For an issue of 150 pages, storing the text takes about 0.1 s longer with the index than without it.

### Words where they are drawn

`GET /api/reading/issues/{publicId}/pages/{page}/words` gives the words of a page with their boxes, so that a reader can mark, select and copy them on the picture. Transcode's [`PageWordsInterface`](transcode.md#page-words) reads them from the file. [`PageWords`](../../../src/Reading/Domain/ValueObject/PageWords.php) makes of them what a client shows:

- Letters get one form and invisible characters go, as in a line of the search.
- A word that the end of a line divides stays two words with a box each. The first loses its hyphen and says that it continues. The hyphen stays between numbers and in names, where both sides differ in case, and nothing continues before a conjunction, as in *nord- og sydsjællandske*.
- With `q`, the words that a search finds carry the number of their find. A phrase and a divided word are one find. When the page lacks a term, nothing on it is a find, because the search does not answer the page either.

A page without stored text answers an empty list without a look at the file. In 55 magazines that was every seventh page before their words were recognized.

### Recognized pages

A page without text in its file gets the words that Transcode [recognizes](transcode.md#recognized-words) on its picture. They stand in the page's row of `issue_page_texts`: the `text`, which both searches read as they read any other, and the `words` with their boxes, which are null for a text from the file. `IssuePages::words()` answers from them without a job for the media worker. [`RecognizedText`](../../../src/Reading/Domain/ValueObject/RecognizedText.php) makes the text of the words as `PageWords` reads them, so that a search and the marks on the page agree about divided words.

[`RecognizePagesTurnHandler`](../../../src/Reading/Application/MessageHandler/RecognizePagesTurnHandler.php) works through the waiting pages in a round of turns on the `async` transport, a page in each. The smallest deployments have one consumer, and other messages come between two turns. [`WorkRounds`](../../../src/Shared/Application/Service/WorkRounds.php) keeps one round at a time. An import that filed a file starts one, and so do the hourly job **Recognize scanned pages** and `app:reading:recognize`. While `reading.recognize_text` is off, only the last of them works.

- **What waits:** pages of magazines, never those of a comic. [`PageRecognitionStore`](../../../src/Reading/Infrastructure/Doctrine/PageRecognitionStore.php) looks for the first page without a row in `issue_page_texts` behind the last page it looked at, in the best copy of the newest issue that has one. `issue_copy_recognitions` holds that page number for each copy. A turn looks into the issue of the turn before it first, because the newest issue is found by comparing all of them. A page of photos moves it on without leaving a text, so it is looked at once.
- **Failures:** a damaged page counts as looked at. A page that runs out of time or memory, or on whose picture Tesseract fails, lets its copy wait a day and is passed over after three attempts, because the server may have been busy or broken. A fault of the server lets the copy wait a day too. Five of these in a row end the round. A file that is away or has changed waits a day and does not count, so that a folder that is not mounted holds up no other library. A server that cannot confine Tesseract ends it at once and records nothing.
- **Changed files:** [`PageRecognition`](../../../src/Reading/Application/Service/PageRecognition.php) reads a page by the path of its file, where another file can stand by then. It compares size and modification time with the last scan before and after, and stores the words only while the file index and the copy still name the same contents for the path.
- **The copy:** every page with words moves `updated_at` of the copy, by which the search for [languages](#languages) knows that words have come. `has_text` speaks of the file alone, because a text layer has to win the choice of the [best copy](#the-best-copy). `has_recognized_text` is set with the first recognized word. The `hasText` of an issue is true for either, and as the column is captured for live updates, an open reader learns of it. Later pages send nothing; a client asks again for a page that had no words.

The write takes the library's lock, the row of the file index and then the copy `FOR NO KEY UPDATE`, as an import does. `PublicationRepository::replaceText()` removes recognized words, the page number and the flag together with the text of the former contents. `PageRecognitionRaceTest` lets an import replace the file while words of it are about to be stored.

On 31 December 2026 a worker went through 18 magazines beside test runs that kept the computer busy: 526 pages in 48 minutes, 4.5 seconds for a page on average and 55 at most. 486 of them had words, 339 a page, which take 7 KB each. No page reached a limit.

## Languages

`publications` holds the `language` of a title as a code of two letters, `language_locked` for one that an administrator set, and `language_read_at`, the last change of an issue or a file whose words have been counted. [`PublicationLanguageStore`](../../../src/Reading/Infrastructure/Doctrine/PublicationLanguageStore.php) alone writes the three. `PublicationRepository::save()` leaves them out, because an import saves a title that it read a while ago and would write an old language back.

[`TextLanguage`](../../../src/Reading/Domain/Service/TextLanguage.php) gives an answer only when it is clear. Greek, Hebrew, Japanese, Korean and Thai are told by their letters, of which a text needs at least 1,000, and 1.5 times as many as it has others. The other languages are told by the lists of [`FrequentWords`](../../../src/Reading/Domain/Service/FrequentWords.php):

- At least 200 words of the text are on the list of the language, and at least 15 percent of all words.
- Against each other language it has 1.5 times as many of the words that are on only one of the two lists. Danish and Norwegian share most of their frequent words and differ in `af` and `av`, `mig` and `meg` or `efter` and `etter`.

The share keeps out languages without a list. In the translations of installed programs, the list of a language held between 18 and 45 percent of the words. The Russian list held 8 percent of the Ukrainian words, the Finnish one 6 percent of the Estonian and the Spanish one 13 percent of the Romanian. Afrikaans, Bulgarian, Catalan, Galician and Macedonian pass it, with 19 to 30 percent of the words of a neighbour, and are taken for that neighbour.

[`FindLanguagesTurnHandler`](../../../src/Reading/Application/MessageHandler/FindLanguagesTurnHandler.php) works through the titles in a round of turns, as the recognition does. A turn takes one title and reads up to 60 pages of its newest issues. An import that filed a file starts a round, and so do the end of a round of recognitions, a title that was given back, and the hourly job, whatever `reading.recognize_text` says. A title waits while it has words, no language and no lock, and a file or an issue changed since `language_read_at`. An issue counts as well because one that moves to another title brings its words along.

A turn reads without a lock and writes in one statement, which takes the title's row with `SKIP LOCKED`. It does not take the library's lock, so it writes beside an import. While an import or a correction is writing the title, the turn leaves it, and the next one comes after five seconds. `PublicationLanguageRaceTest` holds each of these transactions open beside the other.

The API gives the `language` with every title and with the title of every issue, null while there is none. The live updates capture `language` and `language_locked`, so lists and details in an open app follow. A reader keeps the language that its issue had when it was opened, like all else of the issue.

## Reading Positions

`reading_positions` holds one row per member and issue: the page, the time of the report and the time the issue was read. The newest report wins, a report from the future counts as now, and a page past the end counts as the last one. The last page, like a mark by hand, sets the read time and clears the page, so the issue opens at its beginning. A mark as unread clears both and keeps its time, so that a report from before it, which arrives late, changes nothing.

A report locks the member's row `FOR SHARE`, then the issue's row, then the position. `FOR KEY SHARE` on the member, which video progress takes, would pass the lock an account deletion holds, and the deletion would then hold positions that the report waits for. [`ReadingAccountDeletionLock`](../../../src/Reading/Infrastructure/Doctrine/ReadingAccountDeletionLock.php) takes a deleted member's positions in the order of issues before the cascade reaches them.

[`MemberIssueWrite`](../../../src/Reading/Application/CommandHandler/MemberIssueWrite.php) is that transaction for every write of a member about an issue. It locks the account and the issue, answers 404 for an issue that the member cannot open, and hands the best copy to the write.

### All issues of a title

`PUT /api/reading/publications/{publicId}/read` marks the issues of a title as read that the member sees and has not read, in one transaction. [`MemberPublicationWrite`](../../../src/Reading/Application/CommandHandler/MemberPublicationWrite.php) locks the account `FOR SHARE` and the title `FOR KEY SHARE`; the issues follow `FOR KEY SHARE` and then the positions, both in the order of the issues, as in a join. Issues that are read already stay as they are, also when the member is reading them again.

Every issue that is marked in this way carries the same time, to the microsecond, as its read time and as the time of its report. The answer has that time and the pages that were lost, and it is the way back: `POST …/read/undo` takes it and makes exactly the issues unread again whose two times are still that one. Where the member opened or marked an issue since, one of the times differs and the newer state stays. The server keeps no list. A row that is undone gets the time of the undoing, so that a report from before the mark, which arrives late, changes nothing.

### Lists of a title

`GET /api/reading/publications/{publicId}/issues` lists the newest first. `sort=date_asc` is the same order from its other end, issues without a date included. The order also decides what `previous` and `next` of an issue are, so the next row of that list is always the next issue of the reader. `unread=true` leaves out what is read. An issue that is begun is unread; one that was read and is being read again is not. A title counts both, `unreadCount` and `startedCount`, for the question that a client asks before it marks everything.

### Loved titles

A member's love of a title is a kind of the [loves in Activity](activity.md). `SetPublicationLoveHandler` sets and removes it through `LovePortInterface` under the locks of `MemberPublicationWrite`, and `ReadingCatalogQuery` reads it there. A title says itself whether it is loved, and `sort=loved_desc` puts the loved ones first, each part by title. The love belongs to the title and not to its name, so it stays through a rename.

## Page Marks

`page_marks` holds the marks of members, each with an optional note. A mark without a passage is a bookmark, and a partial unique key allows one for each member, issue and page. A highlight has its passage besides: the text, a color, and a box for each of its lines in ten-thousandths of the page as it is drawn. The boxes fit every picture width. A page can have many highlights. A mark belongs to the issue and to a page number, not to a file, so it stays through a renamed file, another copy and a file that is away for a while. It goes with its issue. A shorter file can leave marks past the end; their page number stays as it is, and a client opens the last page for them.

| Route | Does |
|-------|------|
| `GET /api/reading/issues/{publicId}/marks` | Lists the member's marks of an issue by page |
| `PUT /api/reading/issues/{publicId}/bookmarks/{page}` | Sets a bookmark. A body without `note` leaves a stored note alone, so a device that has not seen the note cannot erase it; an empty one or null removes it. A repeated request changes nothing, the time of the change included. A page that the issue does not have answers 422, unless a shorter file left a bookmark there |
| `DELETE /api/reading/issues/{publicId}/bookmarks/{page}` | Removes it, and succeeds without one |
| `POST /api/reading/issues/{publicId}/highlights` | Adds a highlight; a repeated request adds another |
| `PUT /api/reading/marks/{publicId}` | Changes the note of a mark or the color of a highlight. What the body leaves out stays |
| `DELETE /api/reading/marks/{publicId}` | Removes a mark of either kind, and succeeds without one |
| `GET /api/user/reading-marks` | Lists the marks of all issues that the member can open now, the last changed first. The note and the passage together have to hold every word of `q`, and what stands in quotation marks as it stands |

Nobody sees another member's marks, administrators included. Marks in a library that the member can no longer open stay in the table and are answered again once the access is back.

A note has at most 2,000 characters, a passage 4,000 and 200 lines, and a member at most 2,000 marks in one issue. The requests and handlers check that for what a member sends. The text of a passage is what the client sends; the server does not compare it with the page, and a client shows it as text. The table has no such constraint, because a join keeps every mark and both notes. The limit of marks is not exact: the devices of one member share the lock on the account, so requests at the same moment can pass it by a few.

### Lock order

A write locks the member's row `FOR SHARE`, the issue's row `FOR KEY SHARE`, and then the mark. Two devices that set one bookmark meet at the unique key on member, issue and page. Whatever removes or empties an issue locks more than one mark of a member and takes the same order as the account deletion: the issues, then their positions, then their marks by member, issue and ID. `IssueFiling` takes all of these locks before its first change, because a changed position can take `FOR KEY SHARE` on the member's row, and the deletion takes that row `FOR UPDATE` last.

- A change or removal by the mark's ID looks its issue up first. When it waited for a join, the issue is gone and the mark in the other one, so `MemberIssueWrite::ofMark()` looks again.
- A join locks both issues. Highlights move as they are. Two bookmarks of one member on one page become one, with the older note first and a blank line between the two; equal notes stay one. The bookmark of the issue that stays keeps its ID.
- An import removes an issue when another known file takes the path of its last copy. The cascade of the `DELETE` alone would take the marks in the order of its scan.
- `ReadingAccountDeletionLock` takes the marks of a deleted member after the positions, by issue and ID.

`PageMarkRaceTest` makes each of these meet an account deletion or another write. The deletion of a library takes the library's lock and then some issues at a time `FOR UPDATE` in ID order, so a write of a mark waits at its issue. It and an account deletion take turns through [one lock](library.md#locks-of-a-deletion).

## Corrections

Each correction is a command that a controller and a console command share, and runs in one transaction under the library's lock.

| Command | Effect |
|---------|--------|
| `RenamePublicationCommand` | Names a title and locks the name, sets its direction or its language and locks that, or several of these. An empty language unlocks it and starts a round that looks for it |
| `CorrectIssueCommand` | Sets fields of the designation and locks it; also places the issue under another title of its library |
| `JoinIssuesCommand` | Refuses a comic and a magazine. Moves the copies, positions and marks of one issue into another and removes the emptied one. Where a member has a position in both, the later report stays and either read mark is kept; [marks](#page-marks) are all kept |
| `SeparateIssueCopyCommand` | Makes a copy an issue of its own, of the same kind and named after its file. The last copy of an issue cannot leave it |

An issue stays in its library, because the members of another one may not open its files. The review list leaves out a file whose name says nothing once its issue's designation is locked, also when the designation is empty.

## Pages and Files

`IssuePageController` serves page pictures, texts and [words](#words-where-they-are-drawn), `IssueFileController` the original, with the media type of its extension. Pages come from Transcode's `PagePicturesInterface`, which names them by a digest of the library and the file's hash, so that no library shows a picture drawn from another one's file; the text of a page comes from `issue_page_texts`. Besides the two widths for reading there is one of 240 pixels for an overview of all pages. The original needs the permission to download, which the [Download context](download.md) answers for the account.

An issue names the one before and the one after it (`previous`, `next`), in the order of its title's list and without those whose files are gone. An issue never leaves its library, so whoever can open one can open its neighbours.
