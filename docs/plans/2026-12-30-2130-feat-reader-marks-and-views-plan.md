---
title: Bookmarks, page overview and highlights in the reader - Plan
type: feat
date: 2026-12-30
topic: reader-marks-and-views
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Bookmarks, page overview and highlights in the reader - Plan

## Goal Capsule

- **Objective.** A member who reads a magazine in Bånder can do what a reader of e-books in calibre is used to: set bookmarks with notes, find their way with an overview of all pages, go back after a jump, choose how the pages look, mark passages, copy words, and find phrases. It works alike in the web app, the desktop app and the Android app on phones and tablets.
- **Means.** One kind of record for bookmarks and highlights in the Reading context (KTD1), small page pictures and word places from the worker that draws pages today (KTD2, KTD3), and one side panel in the reader (KTD6).
- **Authority.** Requirements win on product behavior, Key Technical Decisions on mechanism. `AGENTS.md`, `ui/DESIGN.md` and `.agents/rules/` bind both. Nothing is ever written into a PDF or a media folder.
- **Execution profile.** Three phases that land on `master` one by one, each usable without the next. The implementer runs every check and ships each checkpoint.
- **Stop conditions.** Stop and report if the word places of a page that is turned in the PDF do not fall on its picture, because marked passages would then lie beside the words. Phase 1 does not depend on that.

---

## Product Contract

### Summary

The reader gets a side panel with small pictures of all pages, the member's bookmarks and highlights, and the search. One key or one press bookmarks a page, and a bookmark can carry a note. A list on the Reading pages shows the marks of all issues. Later phases mark found words on the page, let a member highlight and copy text, and give the lists of titles and issues a filter, an order and favourites.

### Problem Frame

The owner reads magazines in Bånder and knows calibre. On 2026-12-30 they wrote: "We are missing a lot of features in magazines that are nice in calibre, like bookmarks etc." An inventory of the three readers on the same day confirms it. No client, route or table has bookmarks, notes or highlights. A member finds a page only by its number or by a word on it. The page layout, the fit and the zoom start afresh with every issue, and at the last page nothing leads to the next issue.

calibre's viewer has a table of contents for this. It would be empty here: none of the 55 files in the owner's folder has one. The files have a text layer, about 400 to 600 words on a page.

### Key Decisions

- **An overview of small pages instead of a table of contents.** A magazine is recognized by its pages, and no file of the owner has contents to show. This reverses the decision of the reading library plan against an overview, which named requests from members as the reason to change it. Governs R4.
- **A bookmark belongs to the issue and the page.** It survives a renamed file and another copy of the issue, as the reading position does. Governs R1, R3.
- **Marks are the member's own.** Nobody else sees them, also not an administrator. Governs R3, R14.
- **View choices belong to the device.** A phone and a wide screen need different ones. Governs R6.
- **Photos keep their colours unless the member asks otherwise.** Two of the paper choices only tint the page. Governs R7.

### Requirements

**Bookmarks**

- R1. A member can bookmark the shown page with one press or one key, sees on the page that it is bookmarked, and removes the bookmark the same way.
- R2. A bookmark can have a note. The panel lists the bookmarks of the issue in the order of its pages, and a press opens the page.
- R3. Bookmarks appear on the member's other devices while the reader is open there, and stay when the file is renamed, replaced, joined with another copy or away for a while. They go only with their issue, when another known file takes the path of its last copy.

**Finding the way**

- R4. The panel shows small pictures of all pages with their numbers. The shown pages are marked, bookmarked pages carry the sign of a bookmark, and a press opens a page.
- R5. After a jump, one press leads back to the page before it, and further back through earlier jumps. On the last page the reader offers the next newer issue of the title, and on the first page the issue before.
- R6. A member can choose one page, two pages, or two where they fit, and page or width. The reader keeps these choices for all issues on that device.
- R7. A member can choose the paper: as printed, warm, dimmed or inverted. The choice is kept as in R6.

**Words on the page**

- R8. Words that a search found are marked on the picture of the page.
- R9. A member can select words on a page and copy them, and highlight them in one of four colours, with a note. Highlights stand in the panel among the bookmarks.
- R10. Words in quotation marks are found only where they stand next to each other in that order.

**All issues**

- R11. The Reading pages have a list of the member's bookmarks and highlights in all issues, newest first, with a filter by words in the note or the passage.
- R12. The issues of a title can be shown oldest first, and unread issues alone. All issues of a title can be marked as read at once.
- R13. A member can love a title. Loved titles stand first on the Reading home page.

**Access**

- R14. Marks are only returned to the member who made them, and only for issues in libraries that the member can open. Marks of other issues are kept and return with the access.

### Acceptance Examples

- AE1. **Covers R1, R3.** **Given** an issue is open in the web app and on the tablet, **when** the member bookmarks page 40 on the tablet, **then** the web app shows the bookmark without a reload.
- AE2. **Covers R3.** **Given** bookmarks on the pages 10 and 40 of one copy and on page 10 of another issue, **when** an administrator joins the two issues, **then** the issue has bookmarks on 10 and 40, and the notes of both on page 10 are kept.
- AE3. **Covers R5.** **Given** a member reads page 12 and opens page 60 from the overview, **when** they press "Back to page 12", **then** page 12 is shown and the control is gone.
- AE4. **Covers R8, R10.** **Given** a search for `"climate change"`, **when** a result opens, **then** both words are marked where they stand together and nowhere else on the page.
- AE5. **Covers R14.** **Given** a member loses access to a library and gets it back, **when** they open the list of all marks in between and afterwards, **then** the marks are missing in between and there afterwards.
- AE6. **Covers R9.** **Given** a highlight over two lines in the web app, **when** the issue is opened in the desktop app, **then** the same two lines are highlighted.

### Success Criteria

- On the owner's server, a member who opens the overview of an issue of 100 pages for the first time and scrolls through it sees every small picture within 10 seconds of the opening, and at once afterwards.
- A bookmark is set with one key, or with one press while the controls are in sight, without the panel.

### Scope Boundaries

**Deferred for later**

- Tables of contents. The panel gets a tab for them once a file with one is there.
- Tags, ratings, own shelves and saved searches as in calibre. The owner has 20 titles; R11 to R13 cover those.
- Read aloud, a dictionary, and export of marks.
- EPUB books and comics, which have a roadmap entry of their own.
- Reading and marking without a connection. The Android app is an online app by the owner's decision; for the desktop app it is open.

**Outside this work**

- Writing marks into the PDF, or reading marks that are in it. Media folders are read-only.
- The TV modes, which leave Reading out.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One table `page_marks` holds bookmarks and highlights.** A bookmark is a mark without a passage; a partial unique key on member, issue and page allows one for each page. A highlight adds the passage: its text, its colour and its lines as boxes in ten-thousandths of the page, so that it fits every copy and every picture size. The colours are `yellow`, `green`, `blue` and `pink`, stored by these names. Two tables would need two lists, two lock orders and two kinds of live updates for what the panel shows as one list. Bounds: 4,000 characters of passage, 200 lines, 2,000 characters of note, 2,000 marks in one issue. They are checked on what a member sends. A join keeps every mark and both notes even beyond them, so the table has no check constraint at these numbers.
- KTD2. **The overview uses pictures of 240 pixels from the page picture worker.** Measured on 2026-12-30 with 48 pages from six of the owner's files: 0.035 s and 20 KB a page, against 0.375 s and 455 KB at 1,600 pixels. A batch at this width holds 24 pages, so an issue of 100 pages takes five jobs of about 1.2 to 1.8 s, of which 0.4 to 1.0 s is the start of the job as the Transcode page of the developer guide measured it. Scaling the large pictures down in the client would download 45 MB. Drawing small pictures during the scan would do it for issues that nobody opens.
- KTD3. **Word places are made on demand by the same worker and kept beside the pictures.** `pdftotext -bbox-layout` took 0.006 s a page and gives 4 KB compressed. It runs with `-cropbox`, as the pictures are drawn. On a page that is turned by a quarter its boxes are turned already while the page's width and height are not, so the two are swapped before the boxes become shares of the page; tried with Poppler 26.12 on a generated file. In the database they would need a table, a backfill and a rule for replaced files; in the cache their key is the file's hash, which already names the pictures. The server marks the found words, because the rules for spellings are in `SearchedWords`.
- KTD4. **Marks follow the lock order of reading positions:** the member's row `FOR SHARE`, the issue's row `FOR KEY SHARE`, then the mark. A join of issues locks the issues, the positions, then the marks in the order of member, issue and mark, and `ReadingAccountDeletionLock` takes a deleted member's marks after their positions in the same order. Two bookmarks that meet on one page become one with both notes.
- KTD5. **Setting a bookmark is a `PUT` on issue and page,** so that a repeated request changes nothing. A request without a note leaves the stored note as it is, so that a device that has not seen the note cannot erase it; an empty note removes it. A highlight has an address of its own after its `POST`. The answer for an issue gains the fields `previous` and `next`, the list of a title's issues gains optional parameters for its order and for unread issues, and a title gains the field for its love. No present field changes.
- KTD6. **One side panel with the tabs Pages, Bookmarks and Search** takes the place of today's search list, with its width, its rules for narrow windows and its keys. The toolbar keeps one row at 390 pixels: Back, the names, Pause while something plays, Bookmark, Search, the panel, and a menu "View" that holds the page layout, Shift pairs, the fit, the paper, the download and full screen in a narrow window. A wide window also shows Download and Full screen as now.
  The rules that every client follows:
  - **The buttons.** The panel button and `O` open the panel at Pages or Bookmarks, whichever was shown last on this device, and at Pages the first time. Search opens it at Search with the focus in the field. A button is on while one of its tabs is shown; a press on the button that is on closes the panel, and a press on the other changes the tab.
  - **The bookmark** concerns the page whose number stands in the page field, also when two pages are shown. The button's name says it: "Bookmark page 40", "Remove the bookmark of page 40". Each page of a pair shows its own sign: a ribbon of one fixed size at the upper outer corner, inside the visible part of the page and below the upper bar while that is shown. It stays when the controls rest, takes no press, and is drawn after the paper in `primary` with an edge of `background`. The announced name of the page ends with "bookmarked".
  - **A note** is written in a dialog, on a phone in a sheet, with the page's number as its title, a field of several lines, Save and Cancel. It opens from the notice "Page 40 is bookmarked" with the action "Add a note", from the menu of a mark in the panel, and from Note in the bar over a selection. Cancel and Escape keep the note as it was.
  - **"Back to page 12"** is a labelled button on `card`, above the lower bar at its start edge, at every width. It rests and returns with the other controls. The slider, the page field, Home, End, a page of the overview, a mark and a search result are jumps when they show other pages; a turn is none and does not remove the button. The jumps are forgotten when the issue closes. Android's Back closes the panel and then the issue, and never leads back a page.
  - **The next issue** is a labelled button above the lower bar at its end edge on the last page, with the words "Next issue" and the issue's name, and "Previous issue" on the first page. The controls come into view on the last page. Keys, swipes and taps at the edge still end there. The new issue takes the place of the old one in the history, opens where the member stopped in it, and keeps full screen.
  - **The overview** has two columns in the panel and more where it covers a wider window. It opens with the shown page in the middle and follows a turn that leaves its view, unless the member has scrolled it since. A picture that is on its way or has failed keeps its place with the page's proportions and its number, and can be pressed.
  - **Android** has no Pause in the toolbar, and its menu has neither the download nor full screen: the system's media controls pause, the reader has the whole window, and the app saves no originals.
- KTD7. **Rules that the native apps share are in the client core:** the way back after jumps, the marks of the open issue, the view choices, the overview's order of loading, and the selection of words. The web app has its own implementation of the same rules, as for the reader today, with the same test cases. After a jump the reader reports no position until the member turns a page, as it does today for a page that a search result opens; otherwise a look at the last page would mark the issue as read.
- KTD8. **Paper is a colour operation in each client,** defined once in `ui/DESIGN.md` with values from `ui/design-tokens`: warm and dimmed multiply the page with a colour, inverted turns lightness round and keeps the hue. No picture is drawn twice for it. Highlights and found words are drawn after it, with token values for light and for inverted paper. A highlight also has a line of its colour below the words, which shows on dark and coloured pages; a found word has an outline and no fill. The colour buttons and the entries of the panel say the name, such as "Yellow highlight, page 40".
- KTD9. **A love for a title is a new kind of the present loves** in Activity, with its own table as the other kinds have, and appears in Reading through a published contract. A second concept beside the heart of songs and movies would confuse.

### High-Level Technical Design

How the panel gets its pictures and words:

```mermaid
flowchart TB
  R[Reader in any client] -->|page at width 240| P[IssuePageController]
  R -->|words of a page, with q| W[IssuePageController]
  P --> B{In the cache?}
  W --> B
  B -->|yes| R
  B -->|no| Q[Batch in the runtime table]
  Q --> M[Media worker, confined Poppler]
  M -->|pictures or word places| C[Folder keyed by the file's hash]
  C --> R
```

A mark from one device to the other:

```mermaid
sequenceDiagram
  participant T as Tablet
  participant S as Server
  participant W as Web app
  T->>S: PUT bookmark on page 40
  S->>S: member, issue, mark locked and written in one transaction
  S-->>T: the mark
  S-->>W: change in the family `activity`
  W->>S: GET marks of the open issue
```

Routes, all with the scope `library`:

| Route | Does |
|---|---|
| `GET /api/reading/issues/{id}/marks` | The member's marks of an issue, by page |
| `PUT`, `DELETE /api/reading/issues/{id}/bookmarks/{page}` | Sets a bookmark with an optional note, removes it |
| `POST /api/reading/issues/{id}/highlights` | Adds a highlight |
| `PUT`, `DELETE /api/reading/marks/{id}` | Changes a highlight's note and colour, removes it |
| `GET /api/user/reading-marks` | The marks of all visible issues, with `q`, in pages |
| `GET /api/reading/issues/{id}/pages/{page}/words` | The words with their boxes; with `q` the found ones are flagged |
| `PUT /api/reading/publications/{id}/read` | Marks the issues of a title as read |
| `PUT`, `DELETE /api/user/publications/loved/{id}` | Loves a title, or no longer |

### Assumptions

- "Magazine mode" in the owner's message means the reader; its player bar is gone since `b659f54ec`.
- The owner wants calibre's reading features, not its editing of files and its conversion of formats.
- A page's text layer matches its picture. A scanned page without one offers no words to select, and the reader says so when asked.

### Sequencing

Phase 1 is U1 to U6, phase 2 is U7 to U10, phase 3 is U11. U1 and U2 can be built side by side, and so can the three clients once the routes are fixed. Each phase ends with the documentation, the roadmap and a landing.

---

## Implementation Units

| Unit | What | Depends on |
|---|---|---|
| U1 | Marks on the server | - |
| U2 | Small pictures, neighbours | - |
| U3 | Web: panel, bookmarks, overview, view | U1, U2 |
| U4 | Core: the same rules for native apps | U1, U2 |
| U5 | Desktop app | U4 |
| U6 | Android app | U4 |
| U7 | Words, highlights, phrases on the server | U1 |
| U8 | Web: found words, selection, highlights | U3, U7 |
| U9 | Core and desktop app: the same | U5, U7, U8 |
| U10 | Android app: the same | U6, U9 |
| U11 | Order, filter, loves in all apps | U3, U5, U6 |

### U1. Marks on the server

- **Goal.** A member's bookmarks are stored, listed and kept through corrections of issues (R1, R2, R3, R11, R14; KTD1, KTD4, KTD5).
- **Files.** `src/Reading/Domain/Model/PageMark.php`, `src/Reading/Application/Port/PageMarkStoreInterface.php`, `src/Reading/Infrastructure/Doctrine/PageMarkStore.php`, its entity, commands and handlers beside `ReportReadingPositionCommand`, `src/Reading/Interface/Controller/PageMarkController.php`, `ReadingAccountDeletionLock.php`, `ReadingForeignKeys.php`, `src/Reading/Application/Service/IssueFiling.php`, whose `join()` both an administrator's join and a scan use, a migration with the capture triggers of live updates, `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `openapi.json` and the generated clients.
- **Approach.** `ReadingPositionStore` is the pattern for the locks, the scope check and the join. The table holds what a bookmark needs; U7 adds the columns for passages.
- **Test scenarios.** `tests/Integration/Reading/PageMarkTest.php`: set twice gives one row; a second request with a note replaces it, one without a note keeps it, and an empty one removes it; removing one that is not there succeeds; setting one on a page outside of the issue answers 422, while one that a shorter file has left past the end can be removed and opens the last page; an issue of a library that the member cannot open answers 404 for every route; the list of all marks leaves such issues out and has them again afterwards (AE5); the filter finds a word of the note without regard to case. Join: AE2, marks of a member who has none in the target, two notes that are longer together than the bound, and a scan that joins a renamed file's issue with another one. `tests/Integration/Reading/PageMarkRaceTest.php`: a mark against an account deletion, a join against an account deletion, and two devices that set the same bookmark; each fails without its lock. The capture of live updates names the member alone.
- **Verification.** The complete backend run, which compares the lock orders.

### U2. Small pictures and neighbours

- **Goal.** The server gives pictures of 240 pixels, and an issue names the ones before and after it (R4, R5; KTD2).
- **Files.** `src/Transcode/Application/Port/Pdf/PagePicturesInterface.php`, `src/Transcode/Application/DTO/PagePictureBatch.php` with its key pattern, `src/Transcode/Infrastructure/Doctrine/PagePictureBatches.php`, the job script that checks it, `src/Reading/Application/Service/IssuePages.php`, `IssuePageController.php`, `ReadingCatalogQuery.php`, `IssueDetail.php`.
- **Approach.** The batch size follows from the width: 24 pages at 240 pixels, 8 at the others. `pending()` takes batches that somebody waits for at the reading widths before those at 240 pixels. The neighbours use the order of the title's list and leave out issues that the member does not see.
- **Test scenarios.** `tests/Unit/Transcode/PagePictureBatchTest.php`: the batches of 100 pages at each width, and the key of each. `tests/Integration/Reading/`: the neighbours at both ends of a title, across years, and past an issue whose file is gone. A real PDF gives a picture 240 pixels wide. `tests/Integration/Transcode/PagePictureBatchesTest.php`: a page that is asked for after four batches of the overview is claimed first.
- **Verification.** The time for all small pictures of 100 pages right after the issue was opened, measured through the media worker. The batch size is set from it before the clients are finished.

### U3. Web: panel, bookmarks, overview and view

- **Goal.** The web reader has the panel, the bookmark, the way back, the neighbours and the view choices, and the Reading pages have the list of all marks (R1 to R7, R11).
- **Files.** `ui/web/src/features/reading/components/reader/` with `ReaderPanel.tsx`, `PageOverview.tsx`, `MarkList.tsx`, `ViewMenu.tsx`, `reader-state.ts`, `reader-view-store.ts`; `IssueSearchPanel.tsx` moves into the panel; `pages/ReadingMarksPage.tsx` with its route and its entry in the sidebar; `ui/DESIGN.md`.
- **Approach.** The overview asks only for pictures that are in sight or near it, at most four at a time, so that the page being read is not held up. The marks are a query of their own that follows the live updates, because the open issue is read once. A removed bookmark with a note can be brought back from the notice that says so. While an issue is open the reader takes `B`, `O` and Backspace everywhere outside of a text field, also with the focus in the panel, ahead of the global shortcuts. Backspace does nothing when no jump is left; Escape leaves the issue as today. The help of shortcuts names the keys. The list of all marks is called Bookmarks in every client. A row has the title and the issue, the page, the first two lines of the passage or the note, and the colour of a highlight; a press opens the issue at that page as a search result does. Without marks the page says: "No bookmarks yet. Press Bookmark while you read a page."
- **Test scenarios.** Unit tests of the reader state: the way back over several jumps, a turn by one page that adds none and keeps the one that is there, none left after its use; from page 12 to the last page and back the issue stays unread and at page 12; with 40 and 41 shown, the reader at 40 and a bookmark on 41, `B` adds one on 40 and leaves 41; the layout choices at 899 and 900 pixels. Component tests: set, note, remove, bring back; Backspace from an entry of the overview, and once more after the last jump; the panel at 767 pixels covers the pages and closes after a choice; the toolbar at 390 pixels keeps one row. Browser tests in Chromium, Firefox and WebKit: overview of 100 pages loads only what is in sight; AE1 with two pages; AE3; paper choices change no layout; everything by keyboard.

### U4. Core: the rules for native apps

- **Goal.** The native apps share the marks, the way back, the overview, the view choices and the neighbours (KTD7).
- **Files.** `packages/baander-client-core`: `library/issue_reader`, `library/reader_pages`, new `library/page_marks` and `library/reader_view`, `app/reading_names.cpp`, `api-routes.json`, `README.md`.
- **Approach.** `reading.reader` gains the return page, the neighbours, the marks of the shown pages and the view; new names are `reading.marks`, `reading.allMarks`, `reading.setBookmark`, `reading.removeMark`, `reading.goBack`, `reading.setView`. The view is stored per account on the device. A page picture of the overview goes through the line of pictures with less right of way than the pages themselves.
- **Test scenarios.** The cases of U3's state tests, in the same words; a bookmark that the server refuses is shown as before with the reason; a mark from another device arrives while the reader is open; the view survives a new start.

### U5. Desktop app

- **Goal.** The desktop reader and its Reading pages have what U3 gave the web app.
- **Files.** `ui/qt/qml/desktop/screens/reading/`: `ReaderPanel.qml`, `PageOverview.qml`, `MarkList.qml`, `ReaderViewMenu.qml`, `IssueReaderPage.qml`, `ReadingMarksPage.qml`, the sidebar's model, `ui/qt/src/app/page_picture_provider.cpp`.
- **Approach.** The paper is part of a picture's address, and the provider colours the decoded picture on its own threads, for pages and overview alike. A shader would need Qt Shader Tools in every build and would not draw in the software renderer that the tests use.
- **Test scenarios.** `tst_desktop_reading.qml`: the panel by mouse, keys and screen reader names; the bookmark from the toolbar and with `B`; the overview keeps its place when a mark arrives; the paper with and without a graphics card. The audits of colours, names and type roles.

### U6. Android phones and tablets

- **Goal.** The Android reader has the same, with fingers.
- **Files.** `ui/android/app/src/main/kotlin/app/baander/reading/`: `ReaderPage.kt`, `ReaderPanel.kt`, `PageOverview.kt`, `MarkList.kt`, `ReaderView.kt`, `ReadingPages.kt`.
- **Approach.** On a phone the panel covers the pages, on a tablet it stands beside them. Back closes the panel before it leaves the issue.
- **Test scenarios.** `ReaderFlowTest`: set a bookmark, open it from the list, back after a jump, next issue; pictures of the panel on a phone and a tablet in both moods; the system's text size at 200 percent.

### U7. Words, highlights and phrases on the server

- **Goal.** The server gives the words of a page with their boxes, stores highlights and finds phrases (R8, R9, R10; KTD1, KTD3).
- **Files.** `PopplerDocument.php`, the page batch with the kind of its result, `PagePictureBatches.php` and its entity, `PagePictureFiles.php`, `IssuePageController.php`, `PageMarkController.php`, `SearchedWords.php`, `PageSearchQuery.php`, `PageLine.php`.
- **Approach.** One migration adds the passage, its boxes and its colour to `page_marks` and the kind of its result to `page_picture_batches`, whose key then names the kind too. Boxes are in ten-thousandths of the page as it is drawn, after its turn. At most 5,000 words of a page are given. The text of a highlight is what the client sends, checked for its bounds and stripped of control characters; it is shown as text and never as markup.
- **Test scenarios.** A PDF with a page that is turned by 90 degrees, with a crop box and with two columns: the boxes lie on the drawn words. Flags for `ø` and `oe`, for a word that is hyphenated over two lines, and for a phrase over a line break. A highlight with 201 lines, a box outside of the page and an unknown colour answers 422. A page without text answers an empty list. The programs run under the confinement of the reading library.

### U8. Web: found words, selection and highlights

- **Goal.** AE4 and AE6 in the web app, and copying (R8, R9).
- **Files.** `PageWords.tsx`, `word-selection.ts`, `HighlightBar.tsx`, `PageStage.tsx`, `use-page-gestures.ts`.
- **Approach.** A mouse selects by dragging over words and still moves an enlarged page everywhere else; a finger selects after a long press. The pointer is a text cursor over words and a hand elsewhere on a page that can move. A small bar over the selection offers Copy, four colours and Note. A press on a highlight opens the same bar over it, with its colour chosen, its note, and Remove; that press goes ahead of the controls and of the taps at the edge of the page. With the keyboard, Enter on the pages puts a word cursor on the first word in sight and announces it: arrows move it, Shift with the arrows selects ahead of the global shortcuts, Enter goes to the bar, and Escape ends the selection and then the cursor. A long press or Enter on a page without words says: "This page has no text to select." While the words are on their way, a drag moves the page as before.
- **Test scenarios.** Selection forwards, backwards, over columns and lines; a drag beside words moves the page; from the word cursor to a stored highlight with keys alone; a changed and a removed highlight, which can be brought back; highlights keep their place in every zoom, layout and paper; found words are announced as a number, not one by one.

### U9. Core and desktop app: words and highlights

- **Goal.** The same in the desktop app, with the rules in the core.
- **Files.** `library/page_words`, `library/word_selection`, `reading.words`, `reading.select`, `reading.highlight`, `reading.changeMark`; `ReaderWords.qml`, `ReaderStage.qml`.
- **Test scenarios.** The cases of U8 in the core; the system's clipboard gets the text with its line breaks closed.

### U10. Android app: words and highlights

- **Goal.** The same on phones and tablets.
- **Files.** `ReaderStage.kt`, `ReaderWords.kt`, `ReaderPage.kt`.
- **Test scenarios.** Long press, handles at both ends, the bar near the edges of the screen, a turn while something is selected.

### U11. Order, filter and loves

- **Goal.** R12 and R13 in all three apps.
- **Files.** `ReadingController.php`, `ReadingCatalogQuery.php`, a command that marks a title's issues as read, `LoveKind.php`, `LoveStore.php`, a table `publication_loves`, `src/Catalog/Infrastructure/MemberLove.php`, which refuses the new kind because Catalog knows no titles, `deptrac.yaml`, the Reading pages of each client, `reading.publications` and `reading.issues` in the core.
- **Test scenarios.** The order across years and issues without a date; the filter with an issue that is begun; marking 500 issues as read in one transaction against a report and against an account deletion; a love on a title that is renamed; the lock order of the loves. "Mark all as read" asks first and says what goes, such as "Mark 48 issues as read? You lose your place in 3 of them.", and leaves issues alone that are read already.

---

## System-Wide Impact

- **Live updates.** `page_marks` and `publication_loves` send `activity` to their member alone. `tests/Fixtures/LiveUpdates/capture-sources.json` names both.
- **Disk.** Small pictures and words count toward the limit of the page picture folder: about 2.5 MB for an issue of 100 pages, against 45 MB for its pages.
- **Subsonic** knows no reading and does not change.
- **Backup.** Marks are in the database and part of its backups.

## Risks and Dependencies

- **Wrong page after a change of the file.** When a file is replaced by one with other pages, marks stay on their page numbers, as positions do. The passage's text is stored, so a member still sees what was marked.
- **An issue that goes takes its marks along.** That happens when another known file takes the path of its last copy, whose contents are nowhere any more. Positions share this rule.
- **The overview competes with the pages for the one drawing slot.** Its batches are waited for too, so the queue takes batches at the reading widths first. Only a batch of small pictures that is already being drawn stays ahead of a page.
- **Copies can be cropped differently.** Two files count as one issue by title, page count and a similar cover, so highlights may lie a little beside their words when another copy becomes the best one. The stored text of the passage stays right.
- **Selecting and moving share one gesture.** U8 settles it first in the web app; the other apps follow the result.

## Verification Contract

- Each phase: the complete backend run with its lock comparison, the client core's suite with its boundary and route checks, the complete web unit suite with type check and lint, the reader's browser tests in three engines, the complete Qt suite, the Android check with compared pictures, and the static gates.
- Pictures of every new surface in both moods, wide and narrow, are looked at before a landing.
- Phase 1 is tried against the owner's kind of files in a preview: an overview of an issue with more than 100 pages within the time of the success criteria.
- Phase 2 is tried on at least five files from different suppliers: marked words lie on the words.

## Definition of Done

- All requirements are met in the web app, the desktop app and the Android app, or a phase that is not built stands in `ROADMAP.md`.
- `CONCEPTS.md` has **Page mark**; `docs-book` describes bookmarks for members and the tables, routes and locks for developers; `ui/DESIGN.md` has the panel, the marks and the paper.
- The entry "Magazines and newspapers" in `ROADMAP.md` is narrowed with each phase, and the last one removes this plan.

## Sources

- The owner's message and an inventory of the three readers, the core and the Reading context on 2026-12-30.
- calibre's manual, the pages about the [viewer](https://manual.calibre-ebook.com/viewer.html) and the [main window](https://manual.calibre-ebook.com/gui.html), read on 2026-12-30.
- Measurements on 2026-12-30 with Poppler 26.12 on the owner's folder: 55 files with 5,828 pages, none with an outline, ten with links.
- The reading library plan (`git show 55e74561b:docs/plans/2026-12-29-1710-feat-reading-library-plan.md`), whose decisions on copies, drawing and confinement stay in force.
