---
title: Reading library for magazines and newspapers - Plan
type: feat
date: 2026-12-29
topic: reading-library
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Reading library for magazines and newspapers - Plan

## Goal Capsule

- **Objective.** A household points Bånder at a folder of PDF magazines and newspapers. Its members find an issue by title and date, read it in the web app, the desktop app or the Android app, and continue on another device at the page where they stopped.
- **Means.** A library type `publication`, a bounded context `Reading`, and page pictures that a confined worker process draws on demand and every client shows alike (KTD1, KTD2, KTD5).
- **Authority.** Requirements win on product behavior, Key Technical Decisions on mechanism. `AGENTS.md`, `ui/DESIGN.md` and `.agents/rules/` bind both. Reading files never writes to a media folder.
- **Execution profile.** One line of work, landed on `master` in verified checkpoints as `AGENTS.md` describes. U1 to U7 give a working server, U8 and U9 the web app, U10 to U12 the desktop app, the Android app and text search. The implementer runs every check and ships each checkpoint.
- **Stop conditions.** Stop and report if Debian's build of the PDF programs does not run under the confinement of KTD6, or if the licence review of the packaged programs fails. Without them there are no covers, page counts or pages. A trial on 2026-12-29 ran `pdfinfo`, `pdftotext` and `pdftoppm` of Poppler 26.12 under both barriers of KTD6 with a memory limit of 512 MB: they answered, and a second file, a Unix socket and a new process were refused.

---

## Product Contract

### Summary

Bånder gains a library type for things to read, starting with PDF magazines and newspapers. A scan reads the title and the issue from each file name, puts two copies of one issue together, and shows titles with their issues, newest first. A reader in each app shows the pages, remembers the page per member, and marks an issue as read. An administrator corrects what a file name got wrong.

### Problem Frame

Bånder scans no reading material. The scanner drops PDF files, no library type exists for them, and the Ebooks page in the web and desktop apps can only be empty: its endpoint answers nothing for that media type.

The owner has a folder of such files. Measured on 2026-12-29, it holds 55 PDF files of 20 titles (4.4 GB, 48 to 168 pages each), flat in one folder. None carries a title, author or subject inside. Two suppliers name their files in different ways: by date in numbers, by day and English month name, by week, by issue number with or without a year, and by month. Nine issues are there twice, once in each style, and the names do not say so: a Saturday date and the following week's number can be one issue, and so can a month and an issue number.

No comparable server has a working answer. Kavita's maintainer closed the request for a magazine type in March 2026 after two years; Komga makes a flat folder one series; both expect renamed files.

### Key Decisions

- **Magazines and newspapers first.** A single PDF without an issue in its name appears as a title with one issue. EPUB and comic formats come later. Governs R1, R5.
- **Recognize copies by content, not by name.** The names of the owner's nine double issues do not match each other. Governs R7.
- **Pictures of pages instead of the PDF in each client.** Every app shows the same pages, and no phone downloads 190 MB to open page 1. Governs R9, R10.
- **Corrections live in Bånder.** Files stay as they are, so a wrong name is fixed in the catalog and survives a rescan. Governs R3, R8.
- **The apps call it Reading.** The existing media type `ebooks` keeps its key in the API and shows the name Reading. Governs R12.

### Requirements

**Library and scan**

- R1. An administrator can create a library of type `publication` in the web app, the desktop app and on the command line. A scan reads the PDF files below its folder at any depth and ignores other files.
- R2. A scan of unchanged files writes nothing, keeps every reading position, and marks files that are gone as unavailable by the rules of the other libraries.
- R3. No part of the feature writes to, renames or deletes a file in the media folder.

**Titles and issues**

- R4. The scan reads from a file name the title and whatever the name says of the issue: a date, a week, an issue number, a month, a year. It accepts month names in Danish, English, German, Swedish and Norwegian, and drops suppliers' tags.
- R5. A file whose name has no readable issue part appears as a title with one issue, and an administrator finds it in a review list.
- R6. Spellings of one title that differ in case, separators or the writing of `æ`, `ø`, `å`, `ä`, `ö` and `ü` become one title, shown in the spelling with the original letters.
- R7. Files that hold the same issue appear as one issue with several copies. The reader opens the best copy, and another when that one is unavailable.
- R8. An administrator can change a title's name, change an issue's date and number, move an issue to another title, and separate or join copies. A rescan keeps these corrections.

**Reading**

- R9. The reader shows one page, or two pages side by side with the cover alone on a wide window. It fits the page or its width, zooms and pans, and turns pages by touch, mouse, keyboard and buttons.
- R10. The first page of an issue nobody opened before appears within 3 seconds on the owner's server, and the next pages are ready before the reader turns to them.
- R11. Bånder remembers the page per member and issue on every device, lists unfinished issues under Continue Reading, and marks an issue as read when its last page was shown or the member marks it.
- R12. Titles and issues appear under Reading in the web app, the desktop window and the Android app on phones and tablets. The entry appears only when a library of this type exists that the member can open. TV modes leave it out.
- R13. A member who may download can save the original file from the web app and the desktop window. A guest account, and a member whose setting **May download** is off, can read but not save.
- R14. Search finds titles and issues by name, and words inside issues that have a text layer. A result opens the issue at that page.
- R15. Screen readers get the text of the shown page and hear the page number on every turn.

**Safety and administration**

- R16. Only members with access to the library see its titles, covers, pages, text and files.
- R17. A PDF is untrusted input. The programs that open it run without network and without credentials, see only that file and a scratch folder, and stop at limits for time, memory and output.
- R18. Every administrator action in the apps has a console command.

### Acceptance Examples

- AE1. **Covers R4, R7.** **Given** two files of one title with the same page count and the same cover, one named by a Saturday date and one by the following week, **when** the library is scanned, **then** the title shows one issue that carries the date and the week, with two copies.
- AE2. **Covers R7.** **Given** two issues of one daily with the same page count and different front pages, **when** the library is scanned, **then** they stay two issues.
- AE3. **Covers R8.** **Given** an administrator set an issue's date, **when** the library is scanned again, **then** the date stays.
- AE4. **Covers R11.** **Given** a member stopped at page 40 on the phone, **when** they open the issue in the web app, **then** it opens at page 40.
- AE5. **Covers R2, R11.** **Given** a member stopped at page 40, **when** the file is renamed or its other copy is deleted, **then** the issue still opens at page 40.
- AE6. **Covers R17.** **Given** a PDF that makes the program run beyond its limits, **when** it is scanned, **then** the issue appears without a cover, the review list names the reason, and the scan of the other files goes on.

### Success Criteria

- All 55 files of the owner's folder appear as 46 issues under the right titles, without a correction by hand for titles and copies.
- On the owner's server a first page that nobody opened before is shown in 3 seconds, and turning to a page that is ready takes less than 0.2 seconds.

### Scope Boundaries

**Deferred for later**

- EPUB books, CBZ and CBR comics, and right-to-left turning.
- Reading offline in the apps, and saving the original on Android, which is an online app by the owner's decision.
- Loves, ratings, recommendations and playlists for issues.
- Providers of magazine data. No provider with data for single issues was found.

**Outside this work**

- Editing, annotating or converting PDF files.
- Reading on a television: small print is too small at that distance.

**Considered and not built**

- A thumbnail overview of all pages. A page field and a slider lead to any page; the pictures would cost as much as the issue. Requests from members would change this.
- Drawing all pages during the scan. For the owner's folder that is about one CPU hour and 3.6 GB for pages that nobody may open.

**Deferred to Follow-Up Work**

- The images contain Ghostscript 10.05 as a dependency of the `imagick` extension, which no code in `src` uses. Removing both would shrink the image and its attack surface. The owner decides.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A bounded context `Reading` owns titles, issues, copies, page text and positions.** Nothing in Catalog refers to an issue, and `FilesDiscoveredHandler` has 1,545 lines already. The context gets its own Deptrac layers, its own tables, and published contracts only for the ingest (KTD3) and search. Running the PDF programs and drawing pages is media work and belongs to Transcode, which publishes two contracts for it, as it does for audio probes and renditions.
- KTD2. **`LibraryType::Publication` with the value `publication`.** The value needs no migration, because `libraries.type` has no list constraint. About 20 places pin the list of types; U2 names them. PDF does not join `MediaContainer`: that table builds FFmpeg's input whitelists.
- KTD3. **One scan loop and one ingest service per library type.** `MusicScanner` and `MovieScanner` hold the same loop, and `FilesDiscoveredHandler`, `LibraryDiscovery` and `TitledFiles` switch on the type. A preparatory unit extracts the loop with a file filter and lets each type register its ingest. This also settles the entry "Library tight coupling" in `STRATEGY.md`, whose claims no longer hold: `src/Library` imports nothing from Metadata or Catalog.
- KTD4. **A file is known by its hash, then by its path; an issue by its title and content.** Matches stay within one library. This is the rule for songs. The rule for videos, which are unique by hash, would lose a reader's place when a file changes. Positions belong to the issue, never to a copy.
- KTD5. **The server draws pages with Poppler's programs as separate processes.** Measured with `pdftoppm` 26.12 on three files of the owner: 0.3 to 1.1 s and 0.4 to 0.75 MB for a page 1,600 pixels wide, 0.6 to 1.8 s and 0.8 to 1.3 MB at 2,400 pixels, below 100 MB of memory. PDF.js in the browser needed 5 to 7 MB in up to 104 requests before page 1, and Qt PDF opens local files only. Poppler is GPL, so it is run and never linked. MuPDF is AGPL, and PDFium builds bring no program that PHP could start.
- KTD6. **PDF programs run only under `baander-disc-menu confine`.** `NativeMediaCommand` admits `pdfinfo`, `pdftotext` and `pdftoppm` under the launcher and refuses them bare, as it does for disc inputs. For these programs the launcher adds two things to its Landlock domain: the syscall filter that the disc probe already has (`filter_syscalls()` in `confinement.h`), and limits for memory and file size. Landlock alone leaves UDP and Unix sockets open, and TCP too before ABI 4, so a crafted PDF could reach the database or the native execution daemon; the filter refuses every socket and every new process on each kernel. Imports run in queue workers, which start programs themselves and not through the daemon, so that path applies the same admission and replaces the environment with `PATH`, `LANG` and `LC_ALL`, as `NativeDiscProbe` does. Text and pictures go to a scratch folder, because output is capped at 1 MiB. Without Landlock ABI 3 the server refuses to open PDF files, and the review list says why. Debian lists open memory faults in Poppler, so the confinement is a requirement, not an extra.
- KTD7. **Pages are drawn in batches on request and kept in a bounded cache.** A request for a page admits one job for the batch of eight pages that holds it and, when the reader is in its last two pages, the next batch. A job draws from the requested page to the end of the batch, then the pages before it, so that continuing at page 40 waits as long as page 1 does. The message bus has no lane for this: scans and imports share its one ordinary consumer. The web request therefore commits the batch in a runtime table, the media worker claims it as it claims an audio rendition (`AudioRenditionCache`), and the web server waits for the page. The job runs on one page slot that every deployment has, remux included. The slot is a constant and no setting, and takes nothing from the video, audio and copy slots. Batches are keyed by file hash, width and batch number and live under `CONVERT_STORAGE_PATH` in a folder of their own, which the sweep of video conversions neither counts nor clears. The batches unread for longest go when that folder passes its limit. Widths are 1,600 and 2,400 pixels, JPEG at quality 80.
- KTD8. **Two files are copies of one issue when title, page count and cover agree.** The cover agrees when a 256-bit difference hash of page 1 differs in at most 48 bits. In the owner's folder the nine true pairs differ in 0 to 37 bits, and the nearest pair of different issues, two front pages of one daily, in 79. The text layer does not decide it: two true pairs share only 63 and 83 percent of their words, because the suppliers made the files differently.
- KTD9. **What a name says is stored as separate fields.** Date with its precision, week, number and year each have a column, and none is computed into another. A sort date is derived: the date, else the Monday of the week, else the first of the month, else, for a number from 13 to 53 with a year, the Monday of that week. Any other number with a year sorts by number after the dated issues of that year, and a number without a year sorts by number after all dated issues. Copies complete each other's fields.
- KTD10. **Corrections are locked fields.** Titles and issues carry `locked_fields`, as albums do. A joined or separated pair of copies is stored as a decision that the copy rule of KTD8 respects.
- KTD11. **One row per member and issue holds page, page count, report time and read time.** `resume_positions` counts seconds of a video and its rules do not fit pages. The writer takes the member's row `FOR SHARE`, then the issue's row, then the position. `FOR KEY SHARE`, which video progress takes, is too weak here: it passes the deletion's lock on the member, and the deletion then holds positions that the writer waits for. A lock for account deletions takes a member's positions in issue order, and joining two issues locks the positions of both in that order before it moves them.
- KTD12. **Reading is not playback.** The reader takes no playback session, and the player bar stays. A route `/reading/issues/:id` in the main area holds the reader, with full screen as a choice.
- KTD13. **Page pictures keep the image rule `private, no-store`.** Each client holds the current page, two before it and four after it in memory, which covers turning back.

### High-Level Technical Design

From a file to an issue:

```mermaid
flowchart TB
  A[Scan of a publication library] --> B[File index and outbox message per folder]
  B --> C[Ingest service of the type]
  C --> D[Parse the file name]
  C --> E[Confined worker: page count, text, cover]
  D --> F{Title known?}
  F -->|no| G[Create title under its import key]
  F -->|yes| H{Page count and cover match an issue?}
  G --> I[Create issue]
  H -->|yes| J[Add the file as a copy, complete the fields]
  H -->|no| I
  D -->|no issue part| K[Review list]
```

A page that nobody has opened yet:

```mermaid
sequenceDiagram
  participant App
  participant Web as Web server
  participant DB as PostgreSQL
  participant Worker as Media worker, page slot
  App->>Web: page 9, width 1600
  Web->>Web: check library access, resolve the copy
  Web->>DB: admit batch 9-16 unless it exists
  Worker->>DB: claim the batch
  Worker->>Worker: pdftoppm, confined, page 9 first
  Worker->>DB: publish each page when it is complete
  Web->>App: page 9 as soon as it is published
  App->>Web: pages 10-13 ahead
```

Tables of the context:

```mermaid
erDiagram
  libraries ||--o{ publications : holds
  publications ||--o{ publication_issues : has
  publication_issues ||--o{ issue_copies : "is held by"
  issue_copies ||--o{ issue_page_texts : contains
  publication_issues ||--o{ reading_positions : "is read in"
  users ||--o{ reading_positions : keeps
  images |o--o{ publication_issues : "is the cover of"
```

### Assumptions

- The type covers books in PDF as titles with one issue until EPUB support gives books their own pages.
- One page slot is enough for a household: a page takes 0.3 to 1.1 seconds, and readers of one issue share its batches.
- Danish, English, German, Swedish and Norwegian month names are enough for the first release. The parser reads its month names from a table, so a language is one entry.
- Members read on phones, tablets and computers. A tablet gets the phone's reader with two pages in landscape.
- The owner's files can serve as a private check on the owner's server. Fixtures in the repository use invented titles and generated PDF files, never files from that folder.

### Sequencing

U1 changes nothing that a user sees and lands alone, and so do U3 and U4, which can run beside it. U2 and U5 land as one checkpoint, so that no landed revision offers a library type whose scans fail. U6 and U7 follow in order. U8 and U9 need U7. U10 needs U9, because it follows the reader's behavior that the web app settles. U11 needs U10 for the core's part. U12 adds search to the pages of all three apps and comes last.

---

## Implementation Units

| Unit | Title | Main paths | Depends on |
|---|---|---|---|
| U1 | One scan loop and one ingest per type | `src/Library`, `src/Catalog` | none |
| U2 | Library type `publication` | `src/Library`, clients' type lists | U1 |
| U3 | Confined PDF programs | `Dockerfile`, `src/Transcode`, `src/Shared`, `packages/baander-disc-runtime` | none |
| U4 | Issue names | `src/Reading/Domain` | none |
| U5 | Titles, issues and copies | `src/Reading`, `migrations` | U1 to U4 |
| U6 | Pages, text and files | `src/Transcode`, `src/Reading` | U3, U5 |
| U7 | Positions, lists and corrections | `src/Reading` | U5, U6 |
| U8 | Web: Reading pages and administration | `ui/web/src/features/reading` | U7 |
| U9 | Web: the reader | `ui/web/src/features/reading` | U8 |
| U10 | Client core and desktop app | `packages/baander-client-core`, `ui/qt` | U9 |
| U11 | Android phones and tablets | `ui/android` | U10 |
| U12 | Search for issues and inside them | `src/Reading`, `ui/web`, `ui/qt`, `ui/android` | U6, U9, U10, U11 |

### U1. One scan loop and one ingest per type

- **Goal:** A library type is one file filter and one ingest service. Music, movies and TV behave as before.
- **Requirements:** R2; KTD3.
- **Dependencies:** none.
- **Files:** `src/Library/Application/LibraryDiscovery.php`, `src/Library/Application/MusicScanner.php`, `src/Library/Application/MovieScanner.php`, `src/Library/Application/TvScanner.php`, `src/Library/Application/Service/` (the shared loop), `src/Library/Application/Port/` (ingest contract), `src/Catalog/Application/CommandHandler/FilesDiscoveredHandler.php`, `src/Catalog/Application/Service/TitledFiles.php`, the missing-file check in `src/Library`, `STRATEGY.md`, `src/Library/README.md`, `deptrac.yaml`; tests in `tests/Unit/Library`, `tests/Unit/Catalog`, `tests/Functional/Library`.
- **Approach:**
  1. Extract the loop that both scanners hold: walk, renew the claim, hash, index, publish per folder. The file filter and the sidecar rule are its parameters.
  2. Publish an ingest contract that a context implements for the library types it owns. `FilesDiscoveredHandler` keeps the shared steps (delete claims, present files, recorded imports) and hands the files to the owner of the type.
  3. Let the missing-file check ask the type's filter which files are titles. It asks `MediaContainer` today, so a library of PDF files would have no known titles and its refusal of a scan on a disconnected drive would never apply.
  4. Correct the texts in `STRATEGY.md` and `src/Library/README.md` that describe couplings that are gone.
- **Execution note:** Start from the existing scan and import suites as characterization; add cases only where the extraction shows a gap.
- **Patterns to follow:** `docs/solutions/architecture-patterns/state-set-when-work-is-queued-on-swoole-task-must-expire.md` for the claim; `VideoFileIngest` as the shape of an ingest.
- **Test scenarios:**
  - A music folder with audio, a cover and a text file publishes the same message as before.
  - A movie folder with sidecars and a disc backup publishes the same message as before.
  - A type without an ingest service fails the scan with a message that names the type.
  - A scan that finds nothing the library knows, while the drive holds other files, is refused for each type.
- **Verification:** The suites for music, movie and TV scans pass unchanged, and a complete backend run passes.

### U2. Library type `publication`

- **Goal:** Administrators can create a library of publications, and the scan's filter finds its PDF files.
- **Requirements:** R1, R3, R12, R16; KTD2.
- **Dependencies:** U1.
- **Files:** `src/Library/Domain/ValueObject/LibraryType.php`, `src/Library/Interface/Controller/LibraryController.php`, `src/Library/Interface/Resource/LibraryResource.php`, `src/Library/Interface/Resource/LibraryAccessResource.php`, `src/Library/Interface/Console/CreateLibraryCommand.php`, `src/Library/Interface/Console/LibraryListCommand.php`, `src/Filesystem` (PDF signature), `deploy/compose/install.sh`, `packages/baander-dev-environment/src/Configuration/LocalConfiguration.php`, `openapi.json` and the generated client, `ui/web/src/features/library/api/library-api.ts`, `ui/qt/qml/desktop/screens/admin/library/LibraryListTab.qml`, `packages/baander-client-core/src/settings/sidebar.cpp`, `ui/site/features/libraries.php`, the operator pages for library commands and management; tests `tests/Unit/Library/Domain/ValueObject/LibraryTypeTest.php`, `tests/Functional/Library`, `packages/baander-deployment/tests/TurnkeyInstallScriptTest.php`, `packages/baander-client-core/tests/settings/sidebar_test.cpp`.
- **Approach:** A publication is a file whose name ends in `.pdf` and whose content starts with the PDF signature. The core maps the type to the media type `ebooks`. The installer offers the type in its list. Folders inside another library's root stay refused, and the operator page says so.
- **Test scenarios:**
  - Creating a library with type `publication` answers 201 and lists it with that type.
  - A folder with a PDF, an NFO file and a text file renamed to `.pdf` indexes the PDF alone.
  - A member without access to the library does not get the media type offered.
  - The installer accepts the type and refuses an unknown one.
- **Verification:** The scanner tests show that the filter indexes the PDF files of a folder alone, and the parity and inventory tests for commands and types pass. Until U5 registers its ingest, a scan of the type fails with the message of U1, which is why the two land together.

### U3. Confined PDF programs

- **Goal:** A worker can ask for page count, text and pictures of an untrusted PDF and gets an answer or a reason, within limits.
- **Requirements:** R17; KTD5, KTD6.
- **Dependencies:** none.
- **Files:** `Dockerfile`, `docker/` package lists, `src/Shared/Infrastructure/Worker/NativeMediaCommand.php`, `src/Transcode/Infrastructure/FFmpeg/ProcessExecutor.php`, a published port in `src/Transcode/Application/Port/` with its adapter in `src/Transcode/Infrastructure/`, `packages/baander-disc-runtime/src/command_confinement.h`, `packages/baander-disc-runtime/src/menu.cpp` (the list of programs), `deptrac.yaml`, `THIRD_PARTY.md`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`; tests in `packages/baander-disc-runtime/tests`, `tests/Unit/Shared/Infrastructure/Worker/NativeMediaCommandTest.php`, `tests/Unit/Transcode`, `tests/Integration/Transcode`.
- **Approach:**
  1. Install `poppler-utils` in the worker's runtime stage and record its licence and source.
  2. Admit the three programs under the launcher only, with exactly one read path and one scratch folder.
  3. For these programs the launcher grants only the system paths they open, sets 512 MB of memory and a file size limit, and installs `filter_syscalls()` before it executes the program. The caller sets 30 seconds.
  4. Apply the same admission and the replaced environment in `ProcessExecutor`, which starts programs in queue workers.
  5. Return a closed set of outcomes: done, damaged file, encrypted file, limit reached, confinement unavailable.
- **Execution note:** Write the refusal tests first: a bare program, a second read path, a link as input.
- **Patterns to follow:** The confinement of disc inputs in `NativeMediaCommand` and its rows in the threat model.
- **Test scenarios:**
  - A generated three-page PDF answers three pages, the words of page 2 and a picture 1,600 pixels wide.
  - A truncated PDF answers "damaged file" and leaves no scratch files.
  - A password-protected PDF answers "encrypted file".
  - A program that needs more memory than allowed answers "limit reached" and the worker goes on.
  - A command that names `pdftoppm` without the launcher is refused by the daemon and by the local path of a queue worker.
  - The environment of a program that an import starts holds no variable of the worker.
  - On a kernel without Landlock ABI 3 the answer is "confinement unavailable", and no program starts.
- **Verification:** The runtime tests run in the built image. A program under the launcher cannot open a second file, create a socket of any family, reach the socket of the native execution daemon or start a process, also with Landlock's network rules left out as on ABI 3.

### U4. Issue names

- **Goal:** A parser turns a file name into a title and the fields of an issue, and says when it cannot.
- **Requirements:** R4, R5, R6; KTD9.
- **Dependencies:** none.
- **Files:** `src/Reading/Domain/Service/IssueNameParser.php`, `src/Reading/Domain/Service/PublicationTitleKey.php`, `src/Reading/Domain/ValueObject/`; tests in `tests/Unit/Reading/Domain`.
- **Approach:**
  1. Turn dots, underscores and runs of spaces into single spaces.
  2. Search from the right for the last issue part, so a title that starts with a number keeps it: numeric date, day with month name, month with year, week with year, number with year, number alone.
  3. Take what stands before the issue part as the title and drop what follows it.
  4. Without an issue part, drop known supplier tags at the end and report "no issue in the name".
  5. Build the title key from the title with case, separators and accents folded, and `ø`/`oe`, `å`/`aa`, `æ`/`ae`, `ä`/`ae`, `ö`/`oe`, `ü`/`ue` written alike.
- **Execution note:** Test-first, from a table of names in the forms that the owner's folder and other suppliers use, with invented titles.
- **Test scenarios:**
  - `The.Daily.17.12.2026.ENGLiSH.WEB.PDF-GROUP` gives the title "The Daily" and the date 2026-12-17.
  - `Sample.Weekly.Week.52.2026` gives week 52 of 2026 and no date; the same with `Uge` and `KW`.
  - `Sample.Weekly.Nr.51.2026` gives number 51 and year 2026.
  - `Sample.Comics.Nr.1281` gives number 1281 and no year.
  - `Sample.Monthly.Januar.2027` and `Sample.Monthly.January.2027` give the same month.
  - `9.Sample.Days.14.December.2026` keeps the 9 in the title.
  - `31.02.2026` and week 54 are no date and no week, and the name is reported as unread.
  - "SØNDAGSBLADET", "Soendagsbladet" and "Søndagsbladet" share one key, and the shown title keeps the `ø`.
  - Two issues on either side of New Year sort by week year, not by calendar year.
- **Verification:** The table passes, and every form counted in the Problem Frame has at least two rows.

### U5. Titles, issues and copies

- **Goal:** An import turns indexed files into titles, issues and copies, with covers.
- **Requirements:** R2, R5, R6, R7, R16; KTD1, KTD4, KTD8, KTD9, KTD10.
- **Dependencies:** U1, U2, U3, U4.
- **Files:** `src/Reading/Domain/Model/`, `src/Reading/Application/`, `src/Reading/Infrastructure/Doctrine/`, a migration in `migrations/`, `config/services.yaml`, `config/packages/` mappings, `deptrac.yaml`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `CONCEPTS.md`, `docs-book/part-2-developer-guide/contexts/reading.md`; tests in `tests/Unit/Reading`, `tests/Functional/Reading`, `tests/Integration/Reading`.
- **Approach:**
  1. Read page count, text and cover before the transaction.
  2. In one transaction take the import keys of all titles of the batch in one sorted pass, recheck the file's hash, find the title, then an issue by KTD8, else create it.
  3. A copy that joins fills empty, unlocked fields of the issue.
  4. Choose the best copy: available, with a text layer, larger file.
  5. Store the cover as an image of the library, as managed video artwork does, and the page text as one row per page.
  6. Hide an issue from member reads while none of its copies is available. Its positions, corrections and copy decisions stay and return with the file, as for movies and episodes. Neither a scan nor an import deletes an issue.
- **Patterns to follow:** `docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`; `TvLibraryIngest`; `ManagedVideoArtworkImporter`.
- **Test scenarios:**
  - Covers AE1. Two generated files with one cover, one named by date and one by week, become one issue with both fields and two copies.
  - Covers AE2. Two files of one title with equal page counts and different covers stay two issues.
  - A third copy joins the same issue; deleting the best copy makes another one the best.
  - Two workers that import two files of a new title at once create one title.
  - A second scan of unchanged files writes no row.
  - A replaced file with the same path keeps the issue and its positions.
  - All files of an issue go, a scan runs, the files return: the position and a corrected date are still there.
  - Covers AE6. A file whose pages cannot be read becomes an issue without a cover, with the reason in the review list, and the other files of the batch import.
  - Members without access to the library get no cover.
- **Verification:** A scan of a folder with generated PDF files ends `completed` with the right count. On the owner's server 55 files become 46 issues of the right titles. The implementer records the count and which pairs joined.

### U6. Pages, text and files

- **Goal:** A client gets any page as a picture, its text, and the original file.
- **Requirements:** R3, R9, R10, R13, R15, R16, R17; KTD7, KTD13.
- **Dependencies:** U3, U5.
- **Files:** a published port in `src/Transcode/Application/Port/`, the cache, its runtime table and its job in `src/Transcode/Infrastructure/`, `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php`, `bin/worker-media-job.php`, `src/Shared/Application/DTO/DeploymentProfile.php`, `src/Shared/Application/DTO/MediaSlotBounds.php`, `src/Transcode/Infrastructure/Storage/SegmentFileResolver.php`, a migration, `src/Reading/Application/Service/`, `src/Reading/Interface/Controller/`, a port in `src/Download` for the permission, a settings definition for the size limit, `docs-book/part-1-operator-guide/getting-started/storage-and-data.md`, `docs-book/part-1-operator-guide/configuration/deployment-profiles.md`, `docs-book/part-2-developer-guide/architecture/worker-runtime.md`; tests in `tests/Unit/Transcode`, `tests/Unit/Reading`, `tests/Functional/Reading`, `tests/Integration/Transcode`.
- **Approach:** Pages follow KTD7. The page slot gets a native client and a command limit in the deployment profile, its database connections in `MediaSlotBounds`, and the page folder joins `NON_VIDEO_DIRECTORIES`. The original goes out through `LibraryFileResponse` with byte ranges and the headers that originals have today: `attachment`, `no-store`, a sandboxed policy. Its route also asks the Download context whether the member may download; `DownloadEligibility` knows videos only, so the context publishes the account's part of that rule. An issue's answer says whether it can be opened and, if not, why: file damaged, file protected by a password, the server cannot open PDF files, file not available now. A console command shows the size of the page cache and empties it.
- **Patterns to follow:** `AudioRenditionCache` and `AudioRenditionRuntime` for admission, waiting, leases and expiry; `ImageController` for headers.
- **Test scenarios:**
  - A request for page 9 of a new issue answers a JPEG 1,600 pixels wide and leaves pages 9 to 16 ready.
  - A request for page 40 of a new issue is answered before pages 33 to 39 are drawn.
  - A page is drawn while a library scan keeps the ordinary consumer busy, and in a remux deployment.
  - Two members who ask for one page at once cause one job.
  - A page beyond the last answers 404, a width that is not offered 422.
  - A member who loses access to the library gets 404 for a page that is ready.
  - Passing the size limit removes the batches unread for longest and never one that is being sent.
  - A client that leaves while a page is drawn does not stop the batch for another member.
  - The original file answers a byte range and the whole file.
  - A guest and a member whose downloads are off get the pages and are refused the file.
- **Verification:** The time to a first page is measured on the owner's server with an empty cache for the smallest, the median and the largest file, at page 1 and at page 40, and meets R10.

### U7. Positions, lists and corrections

- **Goal:** Members get their lists and positions, administrators their corrections, over the API and the console.
- **Requirements:** R2, R8, R11, R12, R16, R18; KTD10, KTD11.
- **Dependencies:** U5, U6.
- **Files:** `src/Reading/Application/`, `src/Reading/Interface/Controller/`, `src/Reading/Interface/Console/`, `src/Reading/Infrastructure/Doctrine/ReadingAccountDeletionLock.php`, `tests/Fixtures/LockOrder/accepted.json` if needed, `openapi.json`, one operator page per command, `docs-book/part-1-operator-guide/media/reading.md`; tests in `tests/Functional/Reading`, `tests/Integration/AccountDeletionReadingLockTest.php`.
- **Approach:**
  1. Member reads: titles with their newest issue, a title with its issues, one issue, Continue Reading. All filter by library scope and page by cursor.
  2. The position writer stores the newest report by time, clamps a page beyond the page count and marks the issue as read when the last page was shown. A second write marks an issue as read or unread by hand.
  3. Administrator writes: rename a title, set an issue's date and number, move an issue, join and separate copies, list the names that could not be read. Moving and joining work within one library; a target in another library is refused, as for albums, because its members may not open the file.
  4. Positions reach the member's other devices through live updates.
- **Patterns to follow:** `ResumePositionRepository::record()` for the conditional write; `ActivityAccountDeletionLock` and `RacesAccountDeletion` for the lock and its race tests; `.agents/rules/admin-cli-parity.md`.
- **Test scenarios:**
  - Covers AE4. A position reported by one device is the opening page on another.
  - A report older than the stored one changes nothing.
  - Covers AE5. Renaming the file and rescanning keeps the page.
  - Reporting the last page marks the issue as read and takes it out of Continue Reading; opening it again starts at page 1.
  - Marking an issue as read by hand takes it out of Continue Reading; marking it as unread leaves no position.
  - Covers AE3. A corrected date survives a rescan, and the file's name no longer changes it.
  - Moving an issue to a title of another library is refused by the API and by the console command.
  - Separated copies stay separate after a rescan.
  - Joining two issues keeps the later position of a member who had read both.
  - An account deletion that meets a position report, and one that meets a join, both complete; both tests fail without the lock. The deletion starts between the report's lock on the member and its write of the position.
- **Verification:** The parity test finds a command for each administrator route, and a complete backend run reports no new lock conflict.

### U8. Web: Reading pages and administration

- **Goal:** Members browse titles and issues in the web app, and administrators correct them.
- **Requirements:** R1, R5, R8, R12; KTD12.
- **Dependencies:** U7.
- **Files:** `ui/web/src/features/reading/` (pages, hooks, live coverage), `ui/web/src/features/ebooks/` (replaced), `ui/web/src/features/layout/routes.tsx`, `ui/web/src/features/layout/schemas/ebooks-sidebar.ts`, `ui/web/src/features/layout/components/SidebarSelector.tsx`, `ui/web/src/features/layout/stores/media-mode-store.ts`, `ui/web/src/features/admin/` (review list), `ui/web/src/shared/lib/shortcut-definitions.ts`, the generated client; tests beside the sources and in `ui/web/tests`.
- **Approach:** The home shows Continue Reading and the titles. A title page lists its issues, newest first, grouped by year. Covers use the 2:3 cell and show the whole page on the card's color, because mastheads run to the edge. An issue's menu offers Mark as Read and Mark as Unread, also under Continue Reading, and a card shows and announces whether the issue was read. The switcher shows Reading only when the member can open such a library; the other types stay as they are.
- **Patterns to follow:** `features/tv` pages; the matching review list in Admin; `ui/DESIGN.md` for cells, rows and the context panel.
- **Test scenarios:**
  - A member without a publication library sees no Reading entry, and its keyboard shortcut does nothing.
  - A title with issues of two years shows two groups, newest first.
  - An issue with two copies shows one card and names both files in the details for administrators.
  - Correcting a date moves the issue to its place without a reload.
  - Mark as Read takes an issue out of Continue Reading at once, and its card says that it was read.
  - Opening a title with one issue leads to the issue.
- **Verification:** `yarn typecheck`, `yarn lint`, the whole test suite and `yarn build` pass, and screenshots of the three pages in a light and a dark mood are checked against `ui/DESIGN.md`.

### U9. Web: the reader

- **Goal:** A member reads an issue in the browser on a computer, a tablet and a phone.
- **Requirements:** R9, R10, R11, R13, R15; KTD7, KTD12, KTD13.
- **Dependencies:** U8.
- **Files:** `ui/web/src/features/reading/components/reader/`, `ui/web/src/features/reading/services/` (page loading, position reports), `ui/DESIGN.md` (a paragraph on the reader); tests beside the sources and `ui/web/tests/e2e/reading/`.
- **Approach:**
  1. One page below 900 pixels of width, two above, with the cover alone and a control that shifts the pairs by one page.
  2. Fit page or fit width; zoom at the pointer, by pinch and double tap; above the width of the smaller picture the reader asks for the larger one.
  3. Keys: arrows and Page keys turn, Home and End go to the ends, Space goes on, `+`, `-` and `0` zoom, `F` full screen, Escape leaves full screen and then the reader. When the page is larger than the window, arrows, Page keys and Space first move within it and turn at its edge. While the reader is open its keys win over the global ones, where Space pauses the music and `F` opens the lyrics.
  4. The position is reported one second after the last turn and when the page is left.
  5. The page's text stands beside the picture for screen readers, and a live region names the page.
  6. An issue that cannot be opened shows one line with the reason from U6 in place of the reader. Retry appears only when the file is not available now, and Download when a file exists and the member may save it.
- **Execution note:** Settle zoom and turning with a throwaway prototype on a phone and a tablet before the final components, because every later client copies the behavior.
- **Test scenarios:**
  - On a window 1,400 pixels wide, page 1 stands alone and pages 2 and 3 side by side.
  - The shift control pairs pages 1 and 2.
  - The right arrow on the last page stays there and marks the issue as read.
  - Turning quickly through ten pages sends one position report.
  - Covers AE4. Opening the issue shows the page that another device reported.
  - A page that fails to load offers Retry in its place, and turning still works.
  - A zoomed page can be read to its end with the keyboard alone, and the next key turns the page.
  - Space turns the page and the music goes on.
  - A damaged file shows its reason and no Retry.
  - Music that plays goes on, and the player bar stays reachable.
- **Verification:** A browser test turns, zooms and resumes in Chromium, Firefox and WebKit. The memory of a phone browser stays bounded over 60 turned pages of the largest file, checked on a real phone or named as not checked.

### U10. Client core and desktop app

- **Goal:** The desktop window has the pages, the reader and the corrections of the web app.
- **Requirements:** R1, R8, R9, R11, R12, R13, R15; KTD12, KTD13.
- **Dependencies:** U9.
- **Files:** `packages/baander-client-core/include/baander/client/library/`, `packages/baander-client-core/src/library/`, `packages/baander-client-core/src/settings/sidebar.cpp`, `packages/baander-client-core/api-routes.json`, `ui/qt/qml/desktop/screens/reading/`, `ui/qt/qml/desktop/screens/ebooks/` (replaced), `ui/qt/qml/desktop/screens/admin/library/` (review list and corrections), `ui/qt/qml/desktop/screens/DesktopRouteView.qml`, `ui/qt/qml/desktop/shell/DesktopRouter.qml`; tests `packages/baander-client-core/tests/library/`, `ui/qt/tests/qml/tst_desktop_reading.qml`.
- **Approach:** The core decides pairs of pages, the pages to load ahead, what a key does on an overflowing page, the report of a position, the reason why an issue cannot be opened and the texts of issues. QML draws, zooms and turns. The C interface gets the same names for the Android app.
- **Test scenarios:**
  - The core pairs an issue of 7 pages as 1, 2-3, 4-5, 6-7, and with the shift as 1-2, 3-4, 5-6, 7.
  - Leaving the reader while offline keeps the position and sends it later.
  - A library list without the type offers no Reading entry.
  - Keyboard and buttons reach every action, and each control has an accessible name.
  - An administrator corrects a date, and the issue moves to its place.
- **Verification:** The core's tests, the desktop client's tests and its audits pass. The installed desktop app is rebuilt from the landed revision.

### U11. Android phones and tablets

- **Goal:** Members read on phones and tablets.
- **Requirements:** R9, R11, R12, R15.
- **Dependencies:** U10.
- **Files:** `ui/android/app/src/main/kotlin/app/baander/reading/`, `ui/android/app/src/main/kotlin/app/baander/library/Place.kt`, `ui/android/design/`, `packages/baander-client-core/kotlin/`; tests in `ui/android/app/src/test`.
- **Approach:** A `Kind` for Reading on phones and tablets, none on TV. The menu on press and hold offers Mark as Read. The reader takes the whole window, turns by swipe and by tapping the edges, and zooms by pinch and double tap. No Material component is used.
- **Test scenarios:**
  - A server without such a library shows no Reading entry on a phone; an Android TV never shows it.
  - A tablet in landscape shows two pages, in portrait one.
  - The back gesture leaves a zoomed page first and then the reader.
  - Large text and TalkBack reach the page field and the turn buttons.
- **Verification:** Unit and picture tests pass, and the reader is tried on a phone and a tablet emulator with generated issues.

### U12. Search for issues and inside them

- **Goal:** Members find titles, issues and words inside issues in every app.
- **Requirements:** R14; KTD1.
- **Dependencies:** U6, U9, U10, U11.
- **Files:** `src/Reading/Infrastructure/Doctrine/Query/`, a migration with the PGroonga indexes, `src/Reading/Interface/Controller/`, `ui/web/src/features/reading/` and the search page, `packages/baander-client-core/src/library/search.cpp`, `ui/qt/qml/desktop/screens/SearchPage.qml`, `ui/android/app/src/main/kotlin/app/baander/search/SearchPage.kt`; tests in `tests/Functional/Reading`, `ui/web/tests`, `packages/baander-client-core/tests/library`, `ui/android/app/src/test`.
- **Approach:** Titles and issues join the general search. Words inside issues are a search of their own on the Reading page and in the reader, answered as issue, page and a line of text, one entry per page and at most 50.
- **Test scenarios:**
  - A word on page 12 of one issue answers that issue and page, and opening it shows page 12.
  - A word in both copies of an issue answers once.
  - Issues of a library without access never appear.
  - An issue without a text layer is not found, and the reader says that it has no searchable text.
- **Verification:** The query stays below 100 ms on 6,000 pages with a plan recorded for the custom and the generic form.

---

## System-Wide Impact

- **Import path.** U1 moves the ingest of every library type. Its tests are the existing suites; a complete backend run closes the unit.
- **Worker image.** U3 adds a package to the images, so CI, the development images and the published images change together.
- **Media worker.** U6 adds a fourth kind of job and one slot to every deployment profile, with its database connections.
- **Account deletion.** Positions join the rows that the deletion locks (KTD11).
- **Contracts.** The API gains routes and one library type. Nothing is removed. Clients that do not know the type show it in no list.

## Risks and Dependencies

| Risk | Effect | Answer |
|---|---|---|
| Poppler has open memory faults in the image's base | A crafted PDF runs code inside the confined process | KTD6, security updates of the base, a threat-model row that says what was not tested |
| A kernel without Landlock ABI 3 (before Linux 6.2) | No covers, page counts or pages | The review list and the operator page say so; disc backups have the same rule today |
| The copy rule was measured on one folder of 55 files | Two issues join, or a pair stays apart in another collection | R8 corrects both; the limit is one constant with its measurement beside it |
| Several members open different issues at once | They share one page slot, and the last one waits longer than 3 seconds | One job per batch, shared by all readers; U6 measures three readers, and the slot's number is one constant |
| Very small print on phones | The larger picture may still look soft | U9's prototype decides whether 2,400 pixels are enough before the size is fixed |

## Verification Contract

| Gate | Applies to |
|---|---|
| `make phpstan PHPSTAN_OPTIONS='--no-progress'`, `composer check:imports`, `vendor/bin/deptrac analyse --no-progress`, `composer check:tooling-architecture`, `composer check:tooling-format` | U1 to U7, U12 |
| Focused backend tests, then one complete backend run (`php scripts/test.php run backend`), which also compares lock orders | U1, U5, U6, U7, U12 |
| `make -C packages/baander-disc-runtime check` and the integration tests in the built image | U3 |
| In `ui/web`: `yarn typecheck`, `yarn lint`, `yarn test`, `yarn build`, `yarn generate:check` | U2, U8, U9, U12 |
| `ctest` for `packages/baander-client-core` and `ui/qt`, with their include, route, name and typography checks | U2, U10, U12 |
| In `ui/android`: `./gradlew assembleDebug check` | U11 |
| `php scripts/build-website.php` for the manual pages | U2, U3, U5 to U7 |
| The owner's folder on the owner's server: 46 issues, time to a first page | U5, U6 |

## Definition of Done

- Every requirement has a passing test or a recorded check, and what was not checked on a real device is named.
- The owner's folder shows 46 issues under the right titles, and an issue opened in one app continues in another.
- `CONCEPTS.md` defines publication, issue, issue copy and reading position. The operator guide has a page about reading libraries, and each command has its page.
- `ROADMAP.md`, `PRODUCT.md` and `STRATEGY.md` say what works and what is left.
- Code from abandoned attempts is gone, and this plan is removed with its last unit.

## Sources

- Server patterns: `src/Library/Application/LibraryDiscovery.php`, `src/Library/Application/MusicScanner.php`, `src/Library/Application/MovieScanner.php`, `src/Catalog/Application/Service/VideoFileIngest.php`, `src/Transcode/Infrastructure/Transcode/AudioRenditionCache.php`, `src/Shared/Infrastructure/Worker/NativeMediaCommand.php`, `packages/baander-disc-runtime/src/command_confinement.h`, `packages/baander-disc-runtime/src/confinement.h`.
- Learnings: `docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`, `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`, `docs/solutions/performance-issues/doctrine-rewrites-a-jsonb-array-field-on-every-flush-when-its-keys-come-back-reordered.md`.
- Magazine support elsewhere: [Kavita issue 2578](https://github.com/Kareadita/Kavita/issues/2578) and [discussion 2541](https://github.com/Kareadita/Kavita/discussions/2541); [Komga's web reader](https://komga.org/docs/guides/webreader-divina), the closest template for spreads, fit modes and keys.
- Rendering and safety: [Poppler in Debian's security tracker](https://security-tracker.debian.org/tracker/source-package/poppler), [Poppler's licence note](https://gitlab.freedesktop.org/poppler/poppler), [Qt PDF opens local files only](https://doc.qt.io/qt-6/qml-qtquick-pdf-pdfdocument.html), [OWASP on rendering documents on a server](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Document_and_Media_Rendering_Cheat_Sheet.html).
