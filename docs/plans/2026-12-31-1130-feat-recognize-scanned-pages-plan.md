---
title: Recognize the words of scanned pages - Plan
type: feat
date: 2026-12-31
topic: recognize-scanned-pages
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Recognize the words of scanned pages - Plan

## Goal Capsule

- **Objective.** A page that is only a picture of words can be searched, selected, copied and highlighted like any other page of a magazine, in the web app, the desktop app and the Android app, without anybody doing anything for it.
- **Means.** The server reads the words of such pages with Tesseract in the background, stores them with their places, and answers the routes that clients use today from what it stored (KTD1 to KTD4).
- **Authority.** The owner asked for text recognition on 2026-12-31 after a question that named Tesseract. Requirements win on product behavior, Key Technical Decisions on mechanism. `AGENTS.md` and `.agents/rules/` bind both. Nothing is written into a PDF or a media folder.
- **Execution profile.** One checkpoint on `master`. The implementer runs every check and lands it.
- **Stop conditions.** Stop and report if Tesseract cannot run under the confinement of the PDF programs (KTD2). It must not run outside of it.

---

## Product Contract

### Summary

After an import the server looks for pages without any text, draws each one and reads its words. The pages of an issue become searchable one after another, the newest issues first. An administrator can switch it off, start it by hand and see how much is left.

### Problem Frame

The reader finds, selects and highlights words from the text layer of a PDF. In the owner's folder 749 of 5,828 pages have no text at all: scanned issues, pages whose letters were turned into drawings, and pages of photos and advertisements. A member who searches for a word that is printed on such a page does not find it, and a long press on it selects nothing.

Measured on 2026-12-31 with Tesseract 5.5.0 from Debian, one thread for each page, twelve pages at a time on 16 threads:

| What | Result |
|------|--------|
| Words of three or more letters found at 200 dpi with five languages, 47 pages with a text layer to compare with | 91% of all; 97% on the median page |
| Words found there that are right | 96% |
| Danish alone, or Danish, English, German, Norwegian and Swedish together | both find 90%; 3.8 and 5.4 s for a page |
| 200 or 300 dpi | 89% and 91% found; 4.2 and 5.1 s for a page |
| 60 pages without any text | 33 have more than 100 words, 13 fewer than 10; the slowest took 18 s |
| 60 pages with 1 to 40 words | recognition finds no more than the text layer has |
| Memory | works within 200 MB |
| Added to the images | 35 MB, 10 of them the detection of a page's direction, which Debian's package requires |
| Under the confinement of the PDF programs | the same words in the same time; `/etc/passwd` and a file outside of the folder are refused |

The two rows after these are for 48 pages: one more stands upside down in the magazine, and its words come out as nonsense.

### Requirements

- R1. A page without any text gets its words by itself after its issue is imported, and so do the pages of issues that are in a library already.
- R2. A recognized page is found by the searches, and its words can be marked, selected, copied and highlighted as on a page with a text layer.
- R3. A page with a text layer is never recognized and its text never replaced, also when it has few words.
- R4. Recognition gives way to everything else: one page at a time on the whole server, one thread, at the lowest CPU priority. Playback and page pictures do not wait for it. An import or another background job waits for one page at most.
- R5. The newest issues come first.
- R6. An administrator can switch it off. What was recognized stays. The switch is on by default, and it governs the rounds that nobody asked for.
- R7. An administrator can start a round at the console, also while the switch is off, and see how many issues wait.
- R8. Tesseract reads one picture that the server drew and writes to one empty folder, without network or other files. A server that cannot confine programs recognizes nothing.
- R9. A page that cannot be recognized does not hold up the others. A page that runs out of time is tried on three days, and a fault of the server is tried again a day later.
- R10. A file that changes loses the words of its former contents.
- R11. The reader stops saying that an issue has no searchable text once words of it were recognized, without a reload.

### Acceptance Examples

- AE1. A scanned issue is imported while no newer one waits. Some minutes later a search for a word on its page 4 lists the page, and the reader marks the word on the picture. (R1, R2)
- AE2. A page of 12 words with a text layer keeps those 12 words. (R3)
- AE3. A photo without letters costs one attempt and is not tried again. (R9)
- AE4. The switch goes off while a round runs: the page at hand is finished at most, and no other begins. (R6)
- AE5. The file of a half-recognized issue is replaced and scanned: no word of the former file is found any more, and the new pages are recognized. (R10)

### Scope Boundaries

- Other languages than the five that Bånder reads file names in. Tesseract has them as packages; a choice of languages waits until somebody asks.
- Words that stand on their side or upside down, handwriting, and pages whose text layer is nonsense.
- A list of the pages, a progress bar, and a correction of recognized words in the apps.
- Text in films' picture subtitles, which is another program's work.

---

## Planning Contract

### Key Technical Decisions

- **KTD1. The text goes where the import puts it, and the places beside it.** A recognized page gets a row in `issue_page_texts`, so both searches work as they are. A new column `words` holds its words with their boxes and is null for a text from the file. The cache of page words, which can be emptied at any time, is no place for something that takes five seconds to make. `PublicationRepository::replaceText()` deletes the texts of a copy, and with them the words, the progress and the flag of KTD6 (R10).
- **KTD2. Tesseract runs as the PDF programs do.** `baander-disc-menu confine` takes it as another program of the kind `COMMAND_PDF`: it reads one file and the system paths, writes to one folder, has 512 MB, no network and no second process, and starts at niceness 19. `NativeMediaCommand` admits it only there. The picture comes from `pdftoppm` as gray PGM of 200 dpi with the options of the page pictures, so that the boxes fit the pages as they are drawn; a page larger than 15 megapixels is drawn smaller. `OMP_THREAD_LIMIT=1` joins the fixed environment of native commands.
- **KTD3. Five languages at once, no detection.** `dan+eng+deu+nor+swe` finds as much on Danish pages as Danish alone and takes 1.6 s longer. Nothing has to know the language of a title.
- **KTD4. Rounds of turns with one page each.** `RecognizePagesMessage` reads a page, then queues itself. The smallest deployments have a single consumer, which also prepares subtitles, so a turn is as short as it can be. One round runs at a time. It starts after an import, every hour by the scheduler, and by hand. `SoundMeasuringRound` moves to `Shared` as `WorkRounds`, because this is its second user. Two requests in one moment can start two rounds; the older one ends at its next turn, and a page that both read is stored once.
- **KTD5. Progress belongs to the copy.** `issue_copy_recognitions` has the last page that was looked at, the attempts of the next one, and when to try again. A copy waits while it is readable and fully read, is the copy that members get for its issue, and has a page without a row in `issue_page_texts` behind that page. So a picture without words costs one attempt (AE3). Only a page that was read, or that is damaged, moves the number on; a limit does so at the third attempt. A server that cannot confine the program ends the round and records nothing.
- **KTD6. `has_text` keeps its meaning.** It ranks the copies of an issue, and a real text layer has to win over a recognized one. A second column, `issue_copies.has_recognized_text`, is set with the first recognized word. `hasText` of an issue is true for either; that of a copy speaks of the file. The column joins the live capture of the table. The readers read an open issue once, so they take over this flag from a live query, and they do not keep an empty answer for a page (R11). Later pages send no update: `catalog` would refresh five other families for each.
- **KTD7. Words below a confidence of 60 are left out.** On the 47 comparable pages that costs 0.3 points of what is found and makes 0.6 points more of it right. The text of a page is made of its words as the reader shows them, so that a search and the marks agree about divided words.
- **KTD8. A page is read by path and stored by contents.** Two files can swap their names between two scans. The file has to have the size and time of the last scan before and after the reading, and the file index and the copy have to name the same hash when the words are stored.

### Lock order

A page is stored in one transaction: the library's row `FOR KEY SHARE` and its advisory lock, both through `PublicationRepositoryInterface::lockLibrary()`, then the row of the file index, then the copy `FOR NO KEY UPDATE` with a check of its hash, then the text and the progress. An import takes the same locks in the same order. No row of an account is read or written, so an account deletion does not meet it. A deletion of the library waits for the key share or comes first, and then the copy is gone and nothing is stored.

### Assumptions

- The setting is on by default. The owner asked for the feature for their own library, and it gives way to other work.
- `app:reading:recognize` queues a round instead of running it in its process, unlike other long commands: a round takes hours and gives way only between the turns of the workers.

### Risks

- **Hours of work on large libraries.** 1,000 scanned issues of 100 pages take six days on one thread. Newest first and the switch are the answer; members see no difference meanwhile.
- **A worker is taken by a turn for up to three minutes** when a page reaches both time limits.
- **Wrong words.** One in 25 is wrong. A search then misses a page or shows an odd line; nothing else depends on the words.

---

### Sources and Research

Two reviews of the first draft on 2026-12-31 corrected KTD1 and KTD4 to KTD6 and added KTD8: an open reader never read `hasText` again, a page that met a busy server was lost for good, and files that swap names could have kept each other's words.

---

## Implementation Units

### U1. Tesseract in the image, confined

- **Goal.** The images hold Tesseract with the five languages, and only the launcher starts it. (R4, R8)
- **Files.** `Dockerfile`, `THIRD_PARTY.md`, `packages/baander-disc-runtime/src/menu.cpp`, `packages/baander-disc-runtime/src/command_confinement.h` (comments, traced paths), `packages/baander-disc-runtime/tests/command_confinement_test.c`, `packages/baander-disc-runtime/README.md`, `src/Shared/Infrastructure/Worker/NativeMediaCommand.php`, `tests/Unit/Shared/Infrastructure/Worker/NativeMediaCommandTest.php`.
- **Approach.** Debian's `tesseract-ocr` with `-dan`, `-deu`, `-nor` and `-swe` beside `poppler-utils`. Trace what it opens. Name licenses (Apache-2.0, Leptonica's BSD-2-Clause) and sources as for Poppler.
- **Tests.** The launcher starts it and refuses it a second file, a file outside of its folder and a socket. A bare command and one with two documents are refused in PHP.

### U2. The words of a page from its picture

- **Goal.** `PdfDocumentPortInterface::recognize()` gives the words of one page with their boxes, lines and blocks. (R2, R8)
- **Files.** `src/Transcode/Application/Port/Pdf/PdfDocumentPortInterface.php`, `src/Transcode/Infrastructure/Pdf/PopplerDocument.php`, new `src/Transcode/Infrastructure/Pdf/RecognizedWords.php` (reads the TSV), `src/Transcode/Infrastructure/FFmpeg/ProcessExecutor.php` (niceness of a command), tests beside `PopplerDocumentTest` in `tests/Unit` and `tests/Integration`.
- **Approach.** `pdfinfo` for the size, `pdftoppm` for the picture, Tesseract with a limit of 120 seconds and `--psm 3 tsv`. Boxes in ten-thousandths of the page. An empty list for a page without words; a limit reached or a damaged page is an outcome, a launch failure an exception.
- **Tests.** A drawn page of known words in Danish with `æ`, `ø` and `å`, a turned page and one with a crop box: the boxes lie on the words of `pdftotext` for the same page made with text. TSV with a missing column, a low confidence, a word of spaces and more than 5,000 words. The caller stops the run.

### U3. Storage, rounds and the switch

- **Goal.** Pages without text are recognized in the background, newest issues first. (R1, R3 to R7, R9, R10)
- **Files.** A migration, `src/Reading/Infrastructure/Doctrine/Entity/`, `ReadingForeignKeys.php`, new `src/Reading/Application/Port/PageRecognitionStoreInterface.php` with its Doctrine store, `Application/Message/RecognizePagesMessage.php`, `Application/MessageHandler/RecognizePagesTurnHandler.php`, `Application/Command/RecognizePagesCommand.php` (schedulable) and its handler, `Application/Settings/ReadingSettingDefinitions.php`, `Infrastructure/Messaging/ReadingMessagePayloadCodec.php`, `Interface/Console/RecognizePagesConsoleCommand.php` (`app:reading:recognize`, with `--status`), `config/packages/messenger.php`, `src/Reading/Application/Service/PublicationIngest.php` (starts a round after files were filed), `src/Shared/Application/Service/WorkRounds.php`, the Recommendation classes that use it, `deptrac.yaml`, `tests/Fixtures/LiveUpdates/capture-sources.json`, and the lists in `MessengerRoutingTest`, `MessagingCodecWiringTest`, `AsyncWorkloadWiringTest` and `InitialSchemaMigrationTest`.
- **Approach.** KTD1 and KTD4 to KTD7. The scheduler row at minute 45. The handler checks the switch and the cancellation before each page. After five faults of the server in a row a round ends.
- **Tests.** The store against PostgreSQL: what waits, the order, a finished copy, a changed hash, a new version, a copy that is not the best, one page stored with text and words, a replaced file. A race of an import that replaces the file with a page being stored, which has to fail without the lock. The handler with fakes: AE2 to AE4, a broken page, a broken server. Migration, codec, routing, inventory and lock-order tests.

### U4. The answers of the server

- **Goal.** The routes answer from the stored words. (R2, R11)
- **Files.** `src/Reading/Application/Service/IssuePages.php`, `src/Reading/Application/Port/IssuePageTextInterface.php` and its query, `ReadingCatalogQuery.php`, `IssueCopyResolver.php`, `Interface/Resource/IssueDetailResource.php`, `Interface/Controller/IssuePageController.php`, `ReadingSearchController.php`, `openapi.json` and the generated clients.
- **Tests.** The words of a recognized page with a search in it, with a divided word and without a job for the media worker. `hasText` for one recognized page. A live update when the flag changes.

### U5. The clients and the documents

- **Goal.** Nothing in the clients contradicts the new state, and the manuals describe it. (R11)
- **Files.** The open issue, the words of pages, the search and their texts in `ui/web/src/features/reading`, and in the core `issue_reader`, `reader_selection`, `page_words` and `page_search`; `docs-book/part-1-operator-guide/media/reading.md`, `docs-book/part-1-operator-guide/commands/app-reading-recognize.md` with its index, the settings reference, `docs-book/part-2-developer-guide/contexts/reading.md`, `transcode.md`, the threat model, `CONCEPTS.md`, `ui/site/features/reading.php` with its sources, `ROADMAP.md`.
- **Tests.** The reader with an issue whose `hasText` turns true while it is open, in the web app and the core.

---

## Verification

- The complete backend suite, the static gates, the disc runtime's suite in the image, `vitest`, the core's and the Qt suite, the browser suite of the reader.
- A trial in the preview with copies of 18 of the owner's magazines: a round to its end, its time and the CPU use beside playback, the search for a word on a scanned page, a highlight on it in the web app and the desktop app.
- After the landing, the hourly job on `baander.test` fills in the owner's folder. Report how many pages have words then.

## Definition of Done

R1 to R11 hold with the tests named above, the trial was made, the documents say what the server does, and this plan is gone with the commit that lands the last unit.
