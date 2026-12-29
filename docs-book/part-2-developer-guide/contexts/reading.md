# Reading

The Reading context keeps magazines, newspapers and other PDF files: titles, their issues, the files that hold an issue, and where each member stopped reading. Library finds the files, Transcode opens and draws them, Media stores the covers. Nothing in Catalog refers to an issue.

## Domain Models

| Model | Purpose |
|-------|---------|
| `Publication` | A title of a library. Its `titleKey` says which file names belong to it. A rename locks the title and leaves the key alone |
| `Issue` | One number of a publication, with its `IssueDesignation`. A correction locks the designation, a move locks the publication |
| `IssueCopy` | A file that holds an issue, with what the import found in it (`IssueContents`) |

An issue belongs to one library for good, that of its publication, so its row holds the library too: the live updates and the member reads use it.

`IssueNameParser` splits a file name into title and designation. It reads statements from the right, so a title may start with a number, and it reports a name whose statement cannot exist, such as week 54, as unread. `PublicationTitleKey` folds the spellings of one title, `ø` and `oe` among them. `IssueDesignation` keeps date, week, number and year as separate fields and computes none from another; its `sortKey()` gives the two columns that order the issues of a title.

## Import

[`PublicationIngest`](../../../src/Reading/Application/Service/PublicationIngest.php) implements Library's `LibraryFilesIngestInterface` for the type `publication`. For each batch of ten files it

1. looks for the copy a file is already: the one at its path, else one with its hash whose old path is confirmed gone. A readable copy with the same hash is not read again;
2. reads page sizes, text and cover through Transcode's [PDF contract](transcode.md) and stores the cover's file, all before the transaction;
3. opens the transaction, returns when a delete with files holds the library, takes the library's lock and checks the hashes of the file index again;
4. files each PDF through [`IssueFiling`](../../../src/Reading/Application/Service/IssueFiling.php);
5. removes the covers that no committed row uses.

`PublicationRepositoryInterface::lockLibrary()` holds back every other writer of the library's titles and issues: the row of the library `FOR KEY SHARE`, then a transaction-scoped advisory lock. No unique key could arbitrate two imports that find one issue, because what makes two files one issue is a comparison.

### Copies of one issue

Two files hold one issue when they have the same title, as many pages, and covers whose `CoverFingerprint` differs in at most 48 of 256 bits. The names cannot tell: suppliers name one issue by its Saturday, by the week that follows or by a number. On 55 files of 20 titles with nine issues in two copies each, copies differ in 0 to 7 bits, and different issues of one title in 80 or more. The text layer is no measure either, because two copies of one issue shared as little as 63 percent of their words.

The designation of an issue is completed from the names of all of its files, the oldest first, unless an administrator corrected it.

### Files that cannot be read

A damaged, encrypted or oversized PDF, and every PDF on a server that cannot confine the PDF programs, becomes an issue without pages. `CopyCondition` holds the reason. A later import of the same file reads it again.

A file that is gone keeps its copy, issue and positions; member reads leave out an issue while none of its copies is available in `library_file_index`, as they do for videos.

## The best copy

[`IssueCopyResolver`](../../../src/Reading/Infrastructure/Doctrine/Query/IssueCopyResolver.php) picks the copy that gives an issue its pages: one whose file is there, then a readable one, then one with a text layer, then the larger file, then the older row. The lists, the page pictures and the original file all use its choice.

## Reading Positions

`reading_positions` holds one row per member and issue: the page, the time of the report and the time the issue was read. The newest report wins, a report from the future counts as now, and a page past the end counts as the last one. The last page, like a mark by hand, sets the read time and clears the page, so the issue opens at its beginning. A mark as unread deletes the row.

A report locks the member's row `FOR SHARE`, then the issue's row, then the position. `FOR KEY SHARE` on the member, which video progress takes, would pass the lock an account deletion holds, and the deletion would then hold positions that the report waits for. [`ReadingAccountDeletionLock`](../../../src/Reading/Infrastructure/Doctrine/ReadingAccountDeletionLock.php) takes a deleted member's positions in the order of issues before the cascade reaches them.

## Corrections

Each correction is a command that a controller and a console command share, and runs in one transaction under the library's lock.

| Command | Effect |
|---------|--------|
| `RenamePublicationCommand` | Names a title and locks the name |
| `CorrectIssueCommand` | Sets fields of the designation and locks it; also places the issue under another title of its library |
| `JoinIssuesCommand` | Moves the copies and positions of one issue into another and removes the emptied one. Where a member has a position in both, the later report stays and either read mark is kept |
| `SeparateIssueCopyCommand` | Makes a copy an issue of its own, named after its file. The last copy of an issue cannot leave it |

An issue stays in its library, because the members of another one may not open its files. The review list leaves out a file whose name says nothing once its issue's designation is locked, also when the designation is empty.

## Pages and Files

`IssuePageController` serves page pictures and texts, `IssueFileController` the original. Pages come from Transcode's `PagePicturesInterface`, keyed by the hash of the file; the text of a page comes from `issue_page_texts`. The original needs the permission to download, which the [Download context](download.md) answers for the account.
