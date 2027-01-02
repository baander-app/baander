---
title: Seven Follow-ups for the Reader - Plan
type: feat
date: 2027-01-02
topic: reader-follow-ups
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Seven Follow-ups for the Reader - Plan

## Goal Capsule

- **Objective.** A member sees one reading progress for a book everywhere, hears a magazine in its own language, recognizes a bookmark by its words, and has a calmer page; a mouse finds what a row hides, and a keyboard reaches the content with one press.
- **Means.** Two forward migrations, two new API fields and one field with a wider meaning, one background round, and changes of the shared reader, rows and layout. Web app first, then the client core, the desktop app and the Android app.
- **Authority.** The Product Contract decides what the apps do; the owner settled it on 2 January 2027. `ui/DESIGN.md` changes in the same commit as the behavior it describes. `AGENTS.md` binds all units.
- **Stop conditions.** Stop and ask when a unit would remove a capability, change a route beyond the fields named here, or write to a media library.
- **Who finishes.** The session that owns this plan lands all units, looks after `baander.test`, and removes this file with the last one.

---

## Product Contract

### Summary

The seven points that the critique of the reader left to the owner are decided. Three need the server: where the screen ended is stored with a book's place, the language of a magazine is found in its text, and the words at a bookmark are sent. Four concern the apps: quieter ribbons, a quieter button on phones, arrows for rows, and a link past the navigation.

### Problem Frame

- The reader says 16 % where the page of the same book says 14 %. The reader counts to the last word in sight, and the server keeps the first one.
- Magazines have no language, so their text is announced without one, and a screen reader guesses.
- A bookmark without a note in a book is a chapter and a percentage on the page Bookmarks.
- Outlines for new bookmarks lie over printed page numbers. On a phone "Whole page" stays over the text while the bars rest. A row that scrolls sideways hides its end from a mouse. 17 presses of Tab lead to the first title.

### Requirements

**Server and API**

- R1. Every page and app shows the progress of a book up to the last word that was in sight, as the lower bar of the reader does.
- R2. A book opens where the screen began, as before. A look reports no place, and a read book stays read.
- R3. A title whose pages have words has the language of these words, once they say it clearly. Without a clear answer it has none.
- R4. An administrator can set the language of a title, and give it back to the server. What was set by hand is never changed by a scan.
- R5. Page text, "Read as text" and the words of a find carry the language in the web app. The Android app gives it to the screen reader. The desktop app waits for a way to do so (see Assumptions).
- R6. A bookmark in a book has the first words at its place in every list of bookmarks, unless it has a note.
- R7. Finding a language makes no member wait and holds no lock that reading, signing in or a scan needs.

**Reader, rows and layout**

- R8. The outline for a new bookmark shows only for a mouse near that corner of the page and for the focus. A ribbon that is set always shows.
- R9. A finger can still bookmark each page of a pair: a tap on its upper outer corner does it while the bars are shown, and the help by touch names it.
- R10. In an issue on a phone "Whole page" goes away with the bars, and a tap brings both back.
- R11. Every row of the web app that scrolls sideways has an arrow for a mouse on each side that hides something. Keys and fingers use the row as before.
- R12. "Skip to content" is the first stop of the Tab key on every page of the web app whose navigation is in sight, and leads to the content of that page.

### Acceptance Examples

- AE1. **Covers R1, R2.** Given a place from 14 % to 16 %, the card, the page of the book and Continue reading say 16 %, and the book opens at 14 %.
- AE2. **Covers R1.** Given a place stored before this change, the share of its first word is shown until the next report.
- AE3. **Covers R3.** Given a Danish magazine with English advertisements, its language is Danish. Given pages with fewer than 200 known words, it has none.
- AE4. **Covers R4.** Given a title set to Norwegian by hand, a round that reads Danish leaves it Norwegian. Giving it back starts a round, which decides.
- AE5. **Covers R9.** Given a pair on a tablet, a tap on the upper right corner bookmarks the right page, and no outline was drawn.

### Scope Boundaries

- Comics have no words and get no language.
- Books keep the language that their files name.
- In books an enlarged picture keeps "Whole page" in sight on a phone, because the bars stay away there and any press leads back.

#### Deferred to Follow-Up Work

- The other open points in `ROADMAP.md` under "The reader after its critique".

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The place keeps how many characters were in sight, not a second place.** (session-settled: user-approved — the count to the last word, chosen over counting to the first word and over leaving two numbers.) `book_positions` gets `characters_in_sight`. A place is found again by the words around it when a book gets another text; a length then still fits, while a second place would need its own anchor.
- KTD2. **`reading.progress` changes its meaning and keeps its name.** It is the share before the end of the sight. All clients show it already, so no client needs a second field, and the three apps cannot disagree.
- KTD3. **The server finds the language with lists of frequent words and with scripts, without a new dependency.** A whole issue has thousands of words, where such counting is reliable, and it says how sure it is. The best one needs 200 hits from its whole list. Against each other language it needs 1.5 times the hits when only the words count that stand in one of the two lists, because Danish and Norwegian share most of their frequent words and differ in `af`/`av`, `mig`/`meg`, `efter`/`etter`. Counted over the whole lists, a Danish text has only 1.13 times as many Danish hits as Norwegian ones.
- KTD4. **The language belongs to the title, with the pattern of the reading direction.** `publications` gets `language`, `language_locked` and `language_read_at`, as `right_to_left` and `direction_locked` stand there. (session-settled: user-approved — detected with a correction per title, chosen over a setting alone and over leaving it out.)
- KTD5. **A round of its own finds languages, a title in each turn.** It follows an import of files, the end of a recognition round, a title that was given back, and the hourly job, which starts it whether or not `reading.recognize_text` is on. Due are titles that have words, no language and no lock, and a copy that changed since `language_read_at`; giving a title back clears that time. `PageRecognitionStore::keep()` moves `updated_at` of the copy with every page whose words it stores, since a round can come after the first page of a scanned issue. A turn reads the text without a lock and writes one row in a statement of its own, guarded by `NOT language_locked`. `PublicationRepository::save()` leaves the three columns out, so an import that read the title before writes no old language back; the correction has a statement of its own as well.
- KTD6. **`BookMarkResource` gets `words`,** the words that `Anchor` keeps behind the place, cut at the last whole word, null for a highlight. (session-settled: user-approved.)
- KTD7. **Near a corner means within 96 px of it,** the distance that brings the bars near an edge. The reader knows the pointer already (`use-resting-controls.ts`, `ReaderHands.qml`), so nothing invisible lies over the words.
- KTD8. **One row component has the arrows,** and the three rows of their own become that component. An arrow scrolls by 85 % of the width, is hidden from the Tab key and screen readers, and shows while the mouse is over the row.

### Assumptions

- The corner tap of R9 keeps what a finger can do today; only the drawn outline goes.
- QML in Qt 6.12 offers no language for accessible text: `Accessible` has no property for it, and the item answers with the locale of its window. The desktop part of R5 therefore goes into the roadmap.

### Risks & Dependencies

- Two migrations land beside another session that works on deletions of accounts. They add columns to `book_positions` and `publications` and recreate the capture triggers of live updates on both, whose lists of columns are fixed (`Version20261231200000`, `Version20270102050000`). `characters_in_sight`, `language` and `language_locked` are captured, `language_read_at` is not, and the delete trigger of `publications` stays the statement trigger. The other session hears the names and the triggers before the landing. `composer check:migration-order` runs after the last fetch.
- A wrong language is worse than none. U2 is tried on the real titles of the preview before it lands. If a threshold has to change, KTD3, AE3 and the tests change with it.
- A change of `HorizontalScrollRow` reaches the home pages of all media. The styling and layout suites run before it lands.

---

## Implementation Units

| Unit | Title | Depends on |
|---|---|---|
| U1 | Progress to the last word | - |
| U2 | The language of a title | - |
| U3 | Words at a bookmark | - |
| U4 | Quiet corners and a quiet button | - |
| U5 | Arrows for rows, and a link past the navigation | - |
| U6 | The client core and both apps | U1 to U4 |

U1, U2 and U3 change `openapi.json` and the generated client and land together, in this order. U4 and U5 share `ui/DESIGN.md`.

### U1. Progress to the last word

- **Goal:** one number for one place.
- **Requirements:** R1, R2; AE1, AE2; KTD1, KTD2.
- **Files:** `migrations/` (new), `src/Books/Infrastructure/Doctrine/{BookPositionStore.php,Entity/BookPositionEntity.php,Query/BookCatalogQuery.php}`, `src/Books/Application/{CommandHandler/ReportBookPlaceHandler.php,Port/{BookPositionStoreInterface,StoredPosition}.php,Service/MemberReading.php}`, `src/Books/Interface/Resource/{BookProgressResource,BookReadingResource}.php`, `openapi.json`, `ui/web/src/shared/api-client/gen/`, `docs-book/part-2-developer-guide/contexts/books.md`, `tests/Fixtures/LiveUpdates/capture-sources.json`; tests `tests/Functional/Books/{BookPositionTest,BookCatalogTest}.php`, `tests/Unit/Books/`.
- **Approach:** the handler stores the characters between place and end in the order of reading. Lists add the new column to the existing `characters_before`; the state adds it to the place that was found again. Joining two books and forgetting a place carry the column along. A report that moves the end alone is captured for the open pages.
- **Test scenarios:**
  - Covers AE1. A report from a place to an end gives the share of the end in the state, in the list and in Continue reading, and the place stays the first word.
  - Covers AE2. A row without the new value gives the share of the place.
  - A book that got another text shows the share of the place found again plus the stored length, at most 100 %.
  - When two books are joined, the later place keeps its length. Marking as unread forgets it.
- **Verification:** the web app shows the same number on the card, on the page of the book and in the reader.

### U2. The language of a title

- **Goal:** a magazine is announced in its language.
- **Requirements:** R3, R4, R5 (web), R7; AE3, AE4; KTD3, KTD4, KTD5.
- **Files:** `migrations/` (new), `src/Reading/Domain/Service/TextLanguage.php` (new), `src/Reading/Domain/Model/{Publication,PublicationState}.php`, `src/Reading/Application/{Message,MessageHandler,Port,Service}/` (new round), `src/Reading/Application/{Command/RenamePublicationCommand,CommandHandler/RenamePublicationHandler,Service/PublicationIngest}.php`, `src/Reading/Application/CommandHandler/RecognizePagesHandler.php`, `src/Reading/Infrastructure/Doctrine/{PageRecognitionStore.php,Repository/PublicationRepository.php}`, `src/Reading/Infrastructure/Messaging/ReadingMessagePayloadCodec.php`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `src/Reading/Interface/{Request/RenamePublicationRequest,Resource/PublicationResource,Resource/IssueSummaryResource,Console/PublicationRenameCommand}.php`, `openapi.json`, `ui/web/src/features/reading/components/{corrections/CorrectTitleDialog,reader/PagePicture,reader/PageAsText}.tsx` and the lists of finds (the panel of the reader and the search of all issues), `docs-book/` (reading, contexts, the command); tests `tests/Unit/Reading/Domain/Service/TextLanguageTest.php`, `tests/Integration/Reading/`, `tests/Functional/Reading/`, the web tests beside the components.
- **Approach:** `TextLanguage` counts the frequent words of Danish, Norwegian, Swedish, German, English, Dutch, French, Spanish, Italian, Portuguese, Finnish, Polish and Russian, and tells Japanese, Korean, Greek, Hebrew and Thai by their letters. A turn takes up to 60 pages of the newest copies of one title. The round follows `RecognizePagesTurnHandler` and `WorkRounds`. In the API `language` is null or a code of two letters; the correction takes such a code, or an empty text that gives the title back to the server. "Correct title" gets a select "Language" with the names of the languages and "No language" while there is none. Its first entry, "Let the server find it", gives the title back. Only a changed value is sent, and the sentence of the dialog names the language too. The console command has the same as `--language`.
- **Patterns to follow:** the field for the direction in the API, the command and `CorrectTitleDialog.tsx`; `setDirection()` with `save()` is no pattern here (KTD5).
- **Test scenarios:**
  - Covers AE3. Danish with English advertisements is Danish; whole pages of Danish, Norwegian and Swedish are told apart; 100 known words, a list of numbers and an even mix give none.
  - Covers AE4. A lock holds against a round. Giving a title back starts one, also in a library without new files and with the recognition switched off.
  - A comic is never due. A title without a clear answer is due again after a new copy and after further pages were recognized, not before.
  - An import that had read the title before the round wrote leaves the language in place.
  - The round writes while another transaction holds the library's import lock, and nobody waits for it.
  - A second round that starts meanwhile ends without work.
  - The page text, "Read as text" and a find in the web app have `lang="da"`, and an empty one without a language.
  - An open page hears of a language that was found or corrected.
- **Verification:** all titles of the preview were run through, and each language was compared with its pages.

### U3. Words at a bookmark

- **Goal:** a bookmark is recognized by its words.
- **Requirements:** R6; KTD6.
- **Files:** `src/Books/Interface/Resource/BookMarkResource.php`, `src/Books/Domain/ValueObject/Anchor.php`, `openapi.json`, `ui/web/src/features/books/components/BookMarks.tsx`, `ui/web/src/features/books/lib/book-marks.ts`; tests `tests/Functional/Books/BookMarkTest.php`, `tests/Unit/Books/Domain/ValueObject/AnchorTest.php`, the web tests beside the component.
- **Approach:** the resource cuts the kept words at the last whole word and leaves line breaks out. A script without spaces keeps all characters. The open book in the web app keeps the longer words of its loaded text.
- **Test scenarios:**
  - A bookmark in the middle of a section has the words behind it, without half a word at the end.
  - A bookmark at the end of a section has null, and the list shows chapter and share alone.
  - A highlight has null; a bookmark with a note shows the note.
- **Verification:** the page Bookmarks shows the words of the sample books at 390 and 1440 px.

### U4. Quiet corners and a quiet button

- **Goal:** nothing lies on the page that nobody needs at that moment.
- **Requirements:** R8, R9, R10; AE5; KTD7.
- **Files:** `ui/web/src/features/reader/{components/RibbonControl.tsx,hooks/use-resting-controls.ts,lib/{pointer-way,gestures}.ts}`, `ui/web/src/features/reading/components/reader/{IssueReader,WayOn}.tsx`, `ui/web/src/features/books/components/reader/BookReader.tsx`, `ui/web/src/features/reading/pages/__tests__/IssueReaderPage.words.test.tsx`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/{reading,books}/marks.spec.ts`, `ui/web/tests/e2e/reading/view.spec.ts`.
- **Approach:** the pointer tells which corner it is near, and the control draws its outline for that or for the visible focus. It keeps its 44 px and its name either way. "Reading by touch" gets the line "Tap the upper corner of a page" for two pages side by side. The words test waits until the page takes presses.
- **Test scenarios:**
  - The outline is there 90 px from the corner and away at 110 px, and for the Tab key without a mouse. A set ribbon shows in all three cases.
  - Covers AE5. By touch no outline is drawn, and a tap at the corner sets the bookmark of that page. The help names it.
  - At 390 px by touch an enlarged page has no button while the bars rest, and a tap brings bars and button.
- **Verification:** pictures of a pair at 1440 px and of a phone show free page numbers.

### U5. Arrows for rows, and a link past the navigation

- **Goal:** a mouse sees that a row goes on, and a keyboard skips the navigation.
- **Requirements:** R11, R12; KTD8.
- **Files:** `ui/web/src/shared/components/horizontal-scroll-row.tsx`, `ui/web/src/features/catalog/components/{ExtrasRow,RecommendationCluster,TimelineYear}.tsx`, `ui/web/src/features/layout/components/AppShell.tsx`, `ui/web/src/features/admin/components/layout/AdminShell.tsx`, `ui/web/src/shared/components/skip-link.tsx` (new), `ui/DESIGN.md`; tests beside the components and `ui/web/tests/e2e/layout/`.
- **Approach:** the row watches its scroll position and size. The link is out of sight until it has the focus and then gives the focus to the page's `main`. It sets `tabindex="-1"` there when it is pressed and takes it away when `main` loses the focus, because `use-focus-behind-reader.ts` and others take a focus on the body to mean that nothing has it. It stays away while an open issue or book covers the navigation.
- **Test scenarios:**
  - A row that fits has no arrow. A longer one has the right one at its start, both in the middle and the left one at its end.
  - A press moves the row by 85 % of its width, without a movement when the system asks for less motion. Touch shows no arrow.
  - The first Tab on the home page, on an admin page and on the page of a title shows the link; Enter gives the focus to the content, and the next Tab reaches its first control.
  - In WebKit a book that was closed by mouse gives the focus back to its card.
- **Verification:** the styling and layout suites pass, and the home pages of two media were looked at with a mouse.

### U6. The client core and both apps

- **Goal:** the desktop app and the Android app have the same.
- **Requirements:** R1, R5 (Android), R6, R8, R9, R10; KTD6, KTD7.
- **Files:** `packages/baander-client-core/src/library/{books,book_reader,reading,issue_reader,member_marks}.cpp` with headers, tests and README, `ui/qt/qml/desktop/screens/{reading,books}/`, `ui/android/app/src/main/kotlin/app/baander/{reading,books}/`, their tests and pictures, `ui/DESIGN.md`, `ROADMAP.md`.
- **Approach:** the core passes the language and the words on, and both lists of bookmarks show the words. The corner rule uses the pointer that both apps hand to the core. Android gives the language to its text as a locale of the span. "Begins at", the search of picture books and the other open points of the apps stay in the roadmap.
- **Test scenarios:**
  - The core reads `language` and `words`, and a missing value of either changes nothing.
  - The outline rule holds in both apps with a mouse, and on Android a corner tap sets the bookmark without one.
  - On Android the text of a Danish page carries the Danish locale.
- **Verification:** the suites of the core and both apps pass, both device classes pass on an emulator, and new pictures were looked at.

---

## Verification Contract

- Server: `php scripts/test.php run backend tests/…` for the changed contexts, `make phpstan`, `composer check:imports`, `composer check:migration-order` after the last fetch, and one complete backend run before U1 to U3 land, because a new field, message and column meet inventory tests of other contexts.
- Web: types, ESLint, all unit tests, `yarn build` with `verify-build.mjs`, the suites `reading` and `books` in three browsers, and the styling and layout suites for U5.
- Native: the core suite, the whole Qt suite, `gradlew assembleDebug check`, both device classes.
- Each new rule is seen to fail without its change once.
- Heavy runs rest while `baander.test` updates.

## Definition of Done

- All requirements hold in the web app, and R1, R5, R6, R8, R9 and R10 in both native apps, apart from what U6 names for the roadmap.
- `openapi.json`, the generated client, `ui/DESIGN.md` and the pages of `docs-book` describe the new state.
- The entry of `ROADMAP.md` loses the points that are built, and this file goes with the last unit.
