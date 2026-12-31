---
title: Comics - Plan
type: feat
date: 2026-12-31
topic: comics
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
status: ready
---

# Comics - Plan

## Goal Capsule

- **Objective.** A member reads comics in the web app, the desktop app and the Android app, with what the magazine reader has today: their place on every device, bookmarks with notes, the page overview, zoom, papers, favorites, the next issue.
- **Means.** A comic is an issue whose file is an archive of pictures. It goes through the import, the page pictures and the readers that exist (KTD1).
- **Authority.** The owner decided on 2026-12-31: comics first; EPUB books after them, and those in the publisher's design. Requirements win on product behavior. `AGENTS.md`, `ui/DESIGN.md` and `.agents/rules/` bind both. Nothing is written into a comic or a media folder.
- **Stop condition.** None is left for the owner. A choice that comes up is taken by recommendation and named in the report.

---

## Product Contract

### Problem Frame

The reading library takes PDF files alone. Comics come as CBZ, CBR and CB7 files: ZIP, RAR and 7-Zip archives with one picture for each page. The owner's folder has none, so this plan is tried with free comics.

### Requirements

**Files**

- R1. A library of the type `publication` also takes `.cbz`, `.cbr`, `.cb7` and `.cbt` files. Any of the four archive kinds may stand behind any of the four extensions, because many `.cbr` files are ZIP archives; a PDF behind one of them is left out, as an archive behind `.pdf` is. The texts of the library type, empty pages, search hints and review reasons name comics too.
- R2. The pages are the pictures of the archive in the order that a reader of comics expects: by their names, with numbers in them compared as numbers. JPEG, PNG, WebP, GIF, AVIF, BMP, TIFF and JPEG XL count as pictures. Hidden files and those of macOS do not.
- R3. An archive that needs a password is listed as encrypted, and one without a page as damaged, as PDF files are.
- R4. A page that cannot be drawn says so and leaves every other page readable, those beside it included.

**Names**

- R5. Title, number, year and the name of the story come from the file name. `Series 012 (2019).cbz`, `Series #12.cbz`, `Series v01 (2003).cbz` and `Series - 05 - Name.cbz` are read. A file that starts with its number takes the title from its folder, unless that is the folder of the library.
- R6. `ComicInfo.xml` in the archive wins over the file name in every field that it fills: series, number, volume, title of the story, date. That holds through renames, scans and joins. A comic that is tagged later moves to the series that the tag names.
- R7. A comic is ordered by its number within its year, never by a week, and by its date only when it has no number. Its label is `No. 12, 2019` with the story beside it; without a number the story is the name, then the date, then the title. The search for issues finds the story.
- R8. An administrator corrects title, number and name, and the correction stays through scans.

**Reading**

- R9. A comic opens in the magazine reader. What needs words is not there: no search button, no tab for it, no selecting with the mouse, a finger or Enter, and nothing that says words are still to come. The server does not recognize the words of comics.
- R10. A title that is read from right to left turns that way: the next page comes from the left, two pages stand with the first one on the right, and keys, swipes, taps at the edge, buttons, slider and overview follow. `ComicInfo.xml` decides, and an administrator can change it for a title.
- R11. A member can choose the direction for a title on their device.
- R12. In the web app and the desktop app, a download saves the original file under its own kind. The Android app saves no originals today, and that stays.
- R13. The issues of a comic title stand with the first one on top. The member's choice of order is kept for comics apart from magazines.

**Safety**

- R14. An archive is opened only by a confined program without network, which reads that file and writes to one scratch folder. An archive that expands without end stops at a limit.

### Scope Boundaries

- EPUB books. They get a plan of their own after this one; the owner chose the publisher's design, shown in a browser view of each app.
- The words in speech bubbles, reading panel by panel, and looking comics up in a database.
- Plain `.zip` and `.rar` files, archives in several parts, and folders of pictures.
- The TV modes and reading without a connection.

---

## Planning Contract

### Key Technical Decisions

- **KTD1. A comic is an issue, and the issue knows its kind.** `publication_issues.kind` is `magazine` or `comic`, set when the first file is filed; every existing issue is a `magazine`. The kind decides the order (R7), whether words are recognized, and what the readers offer.
  - Two files join by themselves only when their kinds agree. Two comics also need numbers that do not contradict each other (equal, or one is missing), because chapters of one series often share their first page and their page count.
  - An administrator's join of a magazine and a comic is refused with 422 and a reason of its own. A separated file keeps the kind of its issue.
- **KTD2. An own small program opens the archives.** `baander-comic` in `packages/baander-disc-runtime` uses libarchive, whose library is in the runtime image already; the Dockerfile names it from now on. `list` writes a number, a size and the name in hexadecimal digits for each entry; `extract` writes the entries of given numbers, or their first bytes, as files that it names by the number. Names from the archive never become paths or arguments. A damaged entry costs only itself where the archive can be read on.
  - *Not chosen:* `bsdtar`, which selects by name pattern and prints names that do not come back as the same bytes.
- **KTD3. FFmpeg makes the page picture.** It reads every format of R2 and writes a JPEG at the asked width, never wider than the page, on white where the page is transparent. The launcher gets the option `--document`, which runs FFmpeg with the limits, the syscall filter and the narrow paths that the PDF programs have. `NativeMediaCommand` and `ProcessExecutor` decide by that mode and not by the program's name who gets the admission rules and the clean environment.
  - Measured on 2026-12-31 under these rules: 0.12 s for a page of 2,024 by 2,892 pixels at 1,600; pages up to 8,000 by 12,000 pixels stay within the 512 MiB.
- **KTD4. Pages are unpacked in parts that fit.** The list gives each size, so a run unpacks as many pages as fit into the scratch folder, draws and publishes them, deletes them and goes on. A page over 64 MiB is not drawn. Unpacking gets two minutes, because a solid archive is read from its start. A page that cannot be drawn is remembered, and the batch goes on with the others before it ends as failed; the executor does that for comics, and PDF files keep their rule.
- **KTD5. The page sizes come from the first bytes of each picture**, read with PHP's `getimagesize`. TIFF and JPEG XL, which that cannot read from a part or at all, are measured with ffprobe in the mode of KTD3. A page that nothing can measure stays a page, with the usual shape. The sizes of a comic are pixels.
- **KTD6. The extension says what a file is** for the scan, the kind of the issue and the name of a download; one class says it. The scan checks that the first bytes agree, so a rename cannot change the kind of an issue. The programs decide between PDF and archive by the first bytes, because they get resolved paths.
- **KTD7. What a file says of itself is stored with it.** `issue_copies.stated` (jsonb) holds series, number, volume, story, date and direction from `ComicInfo.xml`. One function names a copy from its relative path and that column, field by field, and every place that names a copy uses it: adding, updating, designating, joining, separating. A copy whose series changed with its contents moves as a renamed one does.
- **KTD8. The name of a story is part of the designation.** `IssueDesignation` gets `name`, stored in `publication_issues.name`.
- **KTD9. Numbers and volumes.** A number that is not whole (`12.5`, `1A`) stays out of `number` and stands in front of the name. Without a number the volume is the number (`v01` is No. 1). Beside a number the volume belongs to the title: `Batman v2 012` is No. 12 of `Batman, Vol. 2`, a volume of four digits is a year (`Batman (2016)`), and volume 1 adds nothing.
- **KTD10. The direction belongs to the title.** `publications.right_to_left` with `direction_locked`, as the title has. Any file that is marked right to left turns a title that is not locked, and no import turns it back. An administrator changes it with the title.
- **KTD11. The choice of R11 is an absolute direction** (`leftToRight` or `rightToLeft`), kept by account and title beside the view choices and not in them. Choosing the title's own direction removes it.
- **KTD12. Pages, spreads, positions and the names of pages keep the reading order.** The state logic turns in `reader-state.ts` and in `ReaderPages`. The stage of each client, the side and icon of the turn buttons, the slider, the overview, the outer corner of a bookmark's ribbon and Android's taps at the edge turn too. The offset of a swipe stays physical; only the neighbour that it opens changes. `ui/DESIGN.md` states these rules before the clients are built.

### API changes

All are additions, except that `title` becomes optional in one request.

| Where | Field | Meaning |
|---|---|---|
| Issue (summary), previous and next issue | `kind` | `magazine` or `comic` |
| Designation | `name` | The name of the story, or null |
| `publication` of an issue, title | `rightToLeft` | How the title is read |
| Issue (detail) | `fileType` | `pdf`, `cbz`, `cbr`, `cb7` or `cbt`, for the name of a download |
| `PATCH /api/admin/reading/publications/{id}` | `title`, `rightToLeft` | One of them at least; else 422 |
| `PATCH /api/admin/reading/issues/{id}` | `name` | Beside `number`; the body stays flat |
| Page picture | `width` | For a comic, the picture is at most this wide |

The console gets the same: `--name` in `app:reading:issue:correct`; `--right-to-left`, `--left-to-right` and an optional title in `app:reading:publication:rename`.

### Locks

The import and the administrator's changes write `publications`, `publication_issues` and `issue_copies` under the library lock, as today; the new columns add no table and no order.

### Risks

- libarchive reads most RAR files, not all: archives in several parts and some old compression methods fail. Such a comic is listed as damaged.
- Some archives hold small copies of their pages behind the real ones, as one of the samples does. They show as pages, as in other comic readers.

### Implementation Units

| Unit | Holds | Requirements | Files |
|------|-------|--------------|-------|
| U1 | `baander-comic`, the mode `--document`, the image, admission and environment | R14 | `packages/baander-disc-runtime`, `Dockerfile`, `NativeMediaCommand`, `ProcessExecutor` |
| U2 | The archive as a document: pages, order, sizes, `ComicInfo.xml` as bytes, cover, drawing in parts | R2 to R4 | `src/Transcode/Application/Port`, `src/Transcode/Infrastructure/Comic`, `PagePictureExecutor` |
| U3 | Scan, names, `ComicInfo.xml`, kind, order, direction, corrections, search, console, API, migration with the capture triggers and their fixture, the review list, `ui/DESIGN.md` | R1, R5 to R10, R12 | `src/Library`, `src/Reading`, `migrations`, `openapi.json` |
| U4 | The web app | R1, R7 to R13 | `ui/web` |
| U5 | The client core and the desktop app | R1, R7 to R13 | `packages/baander-client-core`, `ui/qt` |
| U6 | The Android app | R1, R7, R9 to R11, R13 | `ui/android` |
| U7 | Manuals, vocabulary, website text, roadmap, trial with real comics in the three clients | all | `docs-book`, `CONCEPTS.md`, `ui/site`, `ROADMAP.md` |

The API and `ui/DESIGN.md` are written first, after which U1 with U2, U3, U4 and U5 run side by side; U6 follows the core part of U5.

### Verification

- **U1.** The program's own tests: archives of each kind, an encrypted one, a cut one, names with `../`, line breaks and foreign bytes. The launcher's tests hold the mode `--document` to the rules of the PDF programs.
- **U2.** Tests against the real programs with small archives of every kind, RAR 4 and RAR 5 included, and every picture format; a broken page that is the requested one, with good pages on both sides; an overview of 24 pages that together do not fit the scratch folder; pages named `1`, `2`, `10`; an entry that expands to more than its limit.
- **U3.** Tests of the name parser with the forms of R5 and names from real collections; `ComicInfo.xml` that is damaged, huge or declares entities, and its survival of a rename and a re-designation; two chapters with the same first page; order of numbers 9 to 60 in one year, with and without a month; joins across kinds; a corrected number that keeps the name; the migration on a filled database; the complete backend run with its lock orders.
- **U4 to U6.** The existing reader tests in both directions: keys on a fitted and an enlarged page, swipe, two pages, a wide page, buttons, slider, overview, return after a jump. For a comic: no search button and tab, no sentence about words after Enter, a long press or in the empty list of bookmarks, and no repeated requests for words. Screenshots in light and dark.
- **U7.** A CBZ, a CBR and a CB7 with free contents, one of them read from right to left, opened in the web app, the desktop app and the Android emulator against a preview.

---

## Open Questions

None for the owner.
