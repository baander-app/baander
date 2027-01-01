---
title: The Reader after Its Critique - Plan
type: feat
date: 2027-01-01
topic: reader-critique
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# The Reader after Its Critique - Plan

## Goal Capsule

- **Objective.** A member who opens a magazine, a comic or a book sees the page and little else on every screen, gets each page without a silent wait, and finds the same gestures in all three kinds and in all three apps.
- **Means.** The 63 findings of the critique of 1 January 2027, built in five stages, each in the web app first and then in the desktop app and the Android app (KTD1).
- **Authority.** The Product Contract decides what the reader does. The Planning Contract decides how. `ui/DESIGN.md` changes in the same commit as the behavior it describes. `AGENTS.md` binds all units.
- **Execution profile.** Local commits on a short-lived branch. Each unit that passes its checks is a checkpoint that goes to `master` and both remotes; there are no pull requests. Units of one stage that change Android pictures record them once, at the end of the stage.
- **Stop conditions.** Stop and ask when a unit needs a new or changed route or field of the HTTP API, when a member would wait longer for a page than before, or when a unit would write to a media library.
- **Who finishes.** The session that owns this plan lands all units, updates the persistent instance and the installed desktop app after each stage, and runs the critique again at the end.

---

## Product Contract

### Summary

The reader gives the window to the page on phones, draws the page that somebody waits for before anything else, and answers taps, wheel and slider alike in magazines, comics and books. Its controls stop covering text. It gains what a good reader has: the next find, an end for a book, a column that fills the screen, scrolling comics, enlarged pictures, and marks that can be copied out.

### Problem Frame

The critique scored the reader 24 of 40. The engine that lays out and turns the pages was its strength. The losses came from what surrounds the page.

- On a phone the app's icon strip takes 56 of 390 px beside the page. On a phone held sideways the sidebar takes 224 of 844 px. On an upright tablet an open panel leaves 276 px for the page, and the title gets no width.
- A page that nobody has opened took 3.8, 4.3 and 6.8 seconds on a busy computer, and 0.1 seconds the second time. Meanwhile the reader shows a dark rectangle and says nothing. The server's own measurement of 29 December 2026 gives 1.0 to 1.3 seconds for a page that does not wait behind others.
- A tap at the edge turns a book and not a magazine. The wheel turns a book and not a magazine. The slider of a magazine takes a press on a line of 4 px, that of a book on 32.
- Both bars come back for a movement of 1 px. "Back to …" covers 3 to 8 words of a book until it is used. The menu View of a book has 18 to 20 rows.

### Key Decisions

- **All 63 findings in stages** (session-settled: user-approved — chosen over the five priority issues alone and over the 48 defects alone: the missing capabilities belong to the same reader). Governs R1 to R41.
- **The reader covers the window only on phones and in low windows** (session-settled: user-approved — chosen over covering tablets too and over covering every window: tablet and desktop keep the navigation, and `F` gives full screen). Governs R1.
- **Each stage is tried in the web app first, and its shared part follows in the desktop app and the Android app** (session-settled: user-approved — chosen over landing all apps together and over the web app alone: a gesture is built three times only once it feels right). Governs R41.
- **No change of the HTTP API.** Every feature uses routes and fields that exist. Governs R4, R5, R22, R23, R24, R26, R35.

### Requirements

**Room and time**

- R1. In a window narrower than 768 px or lower than 480 px an open issue or book covers the app's navigation, and Back leads out. (F1, F51)
- R2. The panel stands beside the pages only where at least 560 px stay for them, and covers them otherwise. (F2)
- R3. Two pages stand side by side from 880 px of the reader's own width. (F19)
- R4. The server draws the page that a member waits for before all work that nobody waits for, which includes the rest of a batch that is running and the pages that the member has left. (F7)
- R5. A page that is being drawn shows its small picture enlarged as soon as there is one, and after one second says which page is being drawn. (F7)
- R6. A pair of pages that fails says so once, with one Retry for both. (F31)

**The same hand in every reader**

- R7. A tap at the outer edge turns to that side in magazines, comics and books. The edge is 12.5 % of the width of one page, at least 48 px. (F3)
- R8. One notch of the wheel, or one swipe on a touchpad, turns one page where the page has no room to move. (F4)
- R9. The slider takes a press over the full height of its row, 32 px with a mouse and 44 px with a finger. (F53)
- R10. A place reached by a jump is remembered once its page has been in sight for 20 seconds, except where that would mark the issue or book as read. (F13)
- R11. A bookmark stays in sight when the panel opens or closes, and a second press never stores a second one for the same page. (F52)
- R12. The bar and the way back name a place by the same share. (F26)

**Controls that stay off the text**

- R13. The bars come back for a mouse near the upper or lower edge or after a movement of 40 px, and stay while the pointer is on a control. (F12, F54)
- R14. A button that turns the page shows for a mouse near its edge, for the keyboard focus and for a screen reader. (F8)
- R15. The way back covers no text of a book, never loses its share to a cut, and goes away after five turns, or after five heights of the window where the pages scroll. (F9, F6)
- R16. Nothing of the lower bar is drawn over an open panel. (F5)
- R17. The menu View is a panel with choices side by side and samples of the paper, in the order and words of the Android app. (F17, F24, F49)
- R18. While a page is enlarged, View shows the percentage and no fitted size as chosen. (F18)
- R19. From 880 px of the reader's width the buttons of the upper bar are words, except Back and the ribbon of the bookmark, and every tooltip names its key. (F21)
- R20. The name of the chapter in the lower bar gets up to 28 rem where there is room. (F25)
- R21. The paper "Inverted" of magazines and comics says in its name that it takes in the photos. (F39)

**What a good reader has**

- R22. `Ctrl+F` opens the search of the open issue or book, and a strip leads to the next and the previous find with its number of all, the chosen find being marked more strongly. (F10, F11)
- R23. The end of a book offers the next book of its series, or the way to the library where there is none; the newest issue says that it is the newest. (F37, F50)
- R24. The page of a title offers "Continue" with the issue and page where the member stopped, and every button for that action has the same verb. (F47, F35)
- R25. A double tap on a magazine page fits the column under the finger to the window. (F40)
- R26. A magazine page can be read as text. (F40)
- R27. Comics and magazines have the choice "Scroll" that books have. (F38)
- R28. A picture, drawing, table or fixed page of a book can be enlarged and moved. (F41)
- R29. Narrow columns of a book are hyphenated where its language is known. (F42)
- R30. A double click selects a word in a book. (F43)
- R31. A page that holds one picture shows no background of the publisher's wrapper around it. (F29)
- R32. Each page of a pair can be bookmarked at its own corner. (F20)
- R33. A note shows the passage it belongs to while it is written, and a new bookmark offers its note at the ribbon instead of in a notice over the page. (F22, F36)
- R34. Selected words can be searched in the open issue or book, and an empty search shows the last searches. (F44, F48)
- R35. All marks of an issue or book can be copied as text with their places. (F45)
- R36. Simple text offers a sans-serif, a serif and an easily read wide face. (F46)

**Keyboard, help, touch and polish**

- R37. The help of shortcuts that opens over a reader begins with the keys of reading, those that turn included, leaves out keys that do something else there, and gives the focus back to the reader. (F14, F15)
- R38. The pages show the keyboard focus after Tab alike in magazines and books, and every focus ring reaches 3:1 against the page below it. (F27, F55)
- R39. The focus never falls to the document: it returns to the button behind a cancelled note and to the card behind a closed reader, and the contents of a book are one stop of Tab. (F58, F59, F60)
- R40. Names and states are told: a place that could not be stored, the open title in the browser tab, the right entry in the sidebar, the key in the empty list of bookmarks, headings in sentence case, and no tab "Edit" without something to edit. Controls for a finger are 44 px high, and the small visual faults F28, F61 and F63 are gone. (F16, F23, F28, F30, F32, F33, F34, F56, F57, F61, F62, F63)

**All apps**

- R41. What holds in the desktop app or the Android app, by the table in the Appendix, lands there in the same stage. The narrow title and the high bars of the Android app (F1, F51) come with the bars in stage 3.

### Acceptance Examples

- AE1. **Covers R1.** Given a phone of 390 x 844, when a member opens a book, then the page has 390 px and no icon strip stands beside it. When the phone is turned to 844 x 390, the same holds.
- AE2. **Covers R4.** Given a batch of pages 1 to 8 that is being drawn after page 1 was delivered, when the member jumps to page 61, then the worker puts the batch back and page 61 is the next page that is drawn.
- AE3. **Covers R4.** Given a member who leafs from page 1 to 40 and lets go there, then no page that was left behind is begun before page 40, and a batch that is running for none of them gives way at once.
- AE4. **Covers R7.** Given a magazine page that fits a window of 390 px, when a finger taps at x = 370, then the next page comes at once. When it taps at x = 200, the bars come or go.
- AE5. **Covers R10.** Given a book at 12 %, when the member chooses a chapter at 40 % and reads there for 20 seconds without a turn, then Continue Reading leads to 40 %. When they look at the notes behind the last chapter for a minute, it still leads to the place before.
- AE6. **Covers R11.** Given a book with the contents open beside the page, when a bookmark is set and the panel closes, then its ribbon is in sight and the button says "Remove the bookmark".
- AE7. **Covers R15.** Given a jump and five turns after it, then the way back is gone. Given a second jump after two turns, then both ways back are there.
- AE8. **Covers R22.** Given a search with 48 finds in a book, when the member presses F3 twice and then Backspace, then the reader is back at the page before the first find.
- AE9. **Covers R23.** Given the first of three books of a series, when the last chapter ends, then the second book is offered by its name, also when a licence text follows the chapter.

### Success Criteria

- On the same busy computer the first visit of a page takes less than 2 seconds in the median of ten jumps to pages that were never drawn. The same measurement before the change is the baseline.
- No words of a book lie under a control that stands over them while the bars are shown, at 1440 x 900 and 390 x 844.
- A second critique with the same method scores the reader at 32 of 40 or better, without a P1.

### Scope Boundaries

**Deferred to Follow-Up Work**

- A dictionary for selected words, read aloud, and marks over all titles in one export.
- Hyphenation in the desktop app where Qt WebEngine brings no dictionaries (KTD13).

**Not built, with the reason**

- A second slot for drawing pages. Yielding solves the wait without two more database connections and the memory of a process in every deployment.
- A lower priority on the processor for batches that nobody waits for. A program that runs cannot be raised again when a reader begins to wait for its batch, so that reader would wait longer than today. Stutter in a film while small pictures are drawn would change this.
- Sparing photos on inverted magazine pages. Neither the PDF route nor the pictures say where photos lie; R21 says it in the name instead.
- A count of single finds in a magazine. The server answers with pages, so the strip counts pages there (KTD10).
- Touch sizes in the desktop app. It has one size for a mouse, and no rule for touch exists (F23, F24, F57, F62).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Stages land web first, except for changes in the EPUB engine.** `ui/book-view` is one source with a checked-in build that Qt and Android load, and CI fails on a stale `dist`. An engine change that alters behavior is therefore switched on by an optional field that only the web app sends until the native unit of the stage. New fields and events are safe, because the client core ignores what it does not know (`packages/baander-client-core/src/library/book_reader.cpp`). F29, F42, F43 and the narrower edge of KTD7 go to all apps at once: they take away nothing that a hand does today, except that a tap between 48 and 64 px from the edge of a book brings the bars instead of a turn.
- KTD2. **One width of 880 px decides three things:** two pages, the panel beside the pages (880 less the panel's 320 leaves 560), and words in the upper bar. At 1440 px the open panel leaves 896 px, so a pair stays a pair. The constants are `TWO_PAGES_FROM` in `ui/web`, the same value in `ui/book-view/src/look.ts`, and `kTwoPagesFrom` in the client core; the book of a member with a window between 880 and 899 px changes its layout in all apps.
- KTD3. **The reader covers the app through its own room, not through the browser's full screen.** `ReaderRoom` already has the fixed layer for full screen; the query `(max-width: 767px), (max-height: 479px)` switches the same layer on without `requestFullscreen`.
- KTD4. **Drawing gives way instead of getting a second slot.** Three changes, in this order:
  1. The queue knows each waiting request. Today a row holds one `requested_page` and one `requested_at`, which cannot say who still waits for what: a request that was answered leaves its mark for five seconds, and a second reader of the batch has none of their own. A forward migration replaces the two columns with one `jsonb` column that holds an entry per waiting request: its token, its page and its last mark. A request writes its entry also while the batch is running, and removes it when its page is there or when its client has gone. An entry without a mark for five seconds counts as gone.
  2. A running batch draws the pages that somebody waits for next. It gives way, at once and also between pages, when nobody waits for any of its missing pages and somebody waits for another batch. The way out exists: the publisher answers false, `draw()` answers null and `defer()` puts the row back. Two readers cannot keep each other from a page, because a batch with a waiting reader never gives way.
  3. A request ends its wait when its client has gone. Without this, every page that was leafed past is drawn before the one in sight.
  All of this stays single statements on `page_picture_batches`, with no lock that outlives a statement, as the rule "A busy database never makes a member wait" asks.
- KTD5. **The client says which page is in sight by asking for it first and alone.** Today the web app asks for four pages after and two before at once, and they count as waited for. The pages around are asked for only when those in sight are there.
- KTD6. **Small pictures are queued when a page is first asked for at a reading width** and the small picture of that page is missing, not when the details of an issue are read, because the details panel reads those too. They are batches ahead, rank last and give way by KTD4. This unit starts only after KTD4 has landed.
- KTD7. **The edge of a tap is 12.5 % of the width that one page has, at least 48 px, in every reader.** With two pages side by side that is the width of the pages divided by two. Android and the engine take 12.5 % of all pages and at least 64 px today. On a phone of 412 dp two zones of 64 take 31 % of the width, and on a pair at 956 px each zone would take a quarter of its page; both would swallow the double tap of R25 in the outer columns. A tap in the zone acts on release without the wait for a second tap, moves an enlarged page first, and is an ordinary tap on a highlight, during a selection and where no page is on that side.
- KTD8. **The counting of the wheel moves out of the engine's `Hands` into a class of its own** in `ui/book-view/src`, exported and used by the magazine reader, with its tests. The client core gets the same rule in C++. Magazines turn only when the page has no room in any direction, so that a swipe over an enlarged page never turns in its middle.
- KTD9. **A jump becomes a place by time in sight.** The timer counts only while the tab or window is visible. Left out are, in a book, a sight that ends behind `backMatter` or in a section outside the reading order, and in an issue every pair that shows the last page, because the server would call both read. The server's rule is `BookLayout::isReadAt()`; the field is in the answer of `GET /api/books/{id}`.
- KTD10. **Steps through finds are one jump.** The first find after other reading leaves a way back; the next ones replace each other. Books count finds ("3 of 48"), of which the client holds up to 500. Magazines count pages ("Page 3 of 12"), because the search of an issue answers with pages, at most 50.
- KTD11. **The engine says where its sight is held.** The `place` event gets `held`, the word that stays in sight whatever the layout does. Bookmarks and ways back use it instead of the first character of the page.
- KTD12. **What belongs to the lower edge has one place for each kind of reader.** The way back cuts its chapter with an ellipsis and its share never.
  - **Wide reader:** the way back is at the start of the lower bar, before the slider. The strip of finds and the offer at the end of a book take the place of the minutes at its end.
  - **Narrow book:** the lower bar has two rows that do not overlap, each 44 px high for a finger: the slider above and the words below. The second row shows one thing, the first that is there: the strip of finds, the way back, the offer at the end of the book, the chapter with its minutes. The share stays at its end. The bar keeps this height at all times, and the lower margin of the text follows it, so nothing stands over words and no page reflows.
  - **Narrow issue:** the strip of finds stands directly on the lower bar, and the way back and the offers of other issues in a row above it.
  - Everything there goes with the bars. A step to a find brings them, so that the next step is at hand.
- KTD13. **Hyphenation is the browser's.** The engine sets `hyphens: auto` on the body without `important` and `manual` on headings and code, in columns narrower than 30 times the type size. The server already writes the language of the book into each section. No characters are added, so places and marks stay. The Qt WebEngine of this computer has no dictionary files, so the desktop app probably does not hyphenate.
- KTD14. **The engine enlarges, not the app.** It scales the sheet under the hand, as it does for fixed pages, so pictures, drawings, tables and fixed pages work the same way in all apps. A tap on a picture or table within text, in the middle zone, enlarges it to the width of the reader. A picture that fills its sheet, such as a cover or a plate, and a fixed page are enlarged by a double tap or two fingers, and a single tap there brings the bars as on any page; without that, a phone would show no way out of a book of plates. An edge tap still turns; a turn, Escape or a second tap leads back. Showing a picture in a viewer of the app would leave out tables, drawings and fixed pages.
- KTD15. **The end of a book follows the server's sense of it.** The offer shows when the sight ends behind `backMatter`, or at the last page where the book names none. The next book is the first readable one behind this one in `GET /api/books?series=&library=&limit=100`, which is ordered by number.
- KTD16. **"Continue" on a title reads `GET /api/user/continue-reading`** and asks only where `startedCount` is above zero. An issue that fell behind the 100 last read is not offered; the page then looks as today.
- KTD17. **Scrolling is a stage of its own, not a mode of the spreads.** In the web app a list of pages at the width of the window scrolls natively and reports what is in sight. In the client core `scroll` becomes a layout whose sight the app reports; QML and Compose scroll with their own physics.
- KTD18. **The column comes from the words.** The block under the finger, joined with blocks above and below whose sides agree, gives the width. Without words on the page, as in comics, the double tap leads to 250 % as today, and it never waits for words that are on their way.
- KTD19. **The ribbon at the corner can be pressed only while the bars are shown and two pages stand side by side.** Its area of 44 px goes ahead of the edge tap there. At rest the corner belongs to the edge tap.
- KTD20. **Faces for simple text are Geist, Literata and Atkinson Hyperlegible Next**, the last with wider spacing; both new families are under the SIL Open Font License 1.1. The stored look gets a new field beside `simple`, and a stored look is merged with the defaults when it is read, since today a new field is undefined for every member with an old one.
- KTD21. **The filled part of a slider is told by its thickness.** Filled and empty part differ by 1.49 to 2.23:1, and no pair of colors in the four moods reaches 3:1 between them and against the bar. The filled part becomes 4 px high and the empty one 2 px, in the shared sliders of all apps.
- KTD22. **Rules that two native apps share go into the client core** in the same landing in which the app's own copy is removed. With edge taps in the core and in `ReaderStage.kt` at the same time, one tap would turn two pages.

### High-Level Technical Design

How a page reaches a member who jumps (R4, R5):

```mermaid
sequenceDiagram
  participant W as Web app
  participant S as Web server
  participant Q as page_picture_batches
  participant J as Page job
  Note over J: draws pages 1 to 8, page 1 is published
  W->>S: page 61 at 1600
  S->>Q: admit batch 57 to 64, requested page 61
  J->>Q: after the next page: does somebody wait elsewhere, and nobody here?
  Q-->>J: yes
  J->>Q: defer batch 1 to 8, finished pages stay
  Q->>J: claim batch 57 to 64
  J-->>S: page 61 is published first
  S-->>W: page 61
  W->>S: only now the pages around 61
```

What a press on the pages means, in the order of the questions (R7, R25, R28, R32):

```mermaid
flowchart TB
  A[Tap] --> B{On a highlight, or while words are selected?}
  B -->|yes| C[Opens or closes the bar of the words]
  B -->|no| D{On a ribbon while the bars are shown, two pages?}
  D -->|yes| E[Sets or removes the bookmark of that page]
  D -->|no| F{At the edge by R7, and a page is on that side?}
  F -->|yes| G[Moves an enlarged page, or turns]
  F -->|no| H{On a picture or table within the text of a book?}
  H -->|yes| I[Enlarges it]
  H -->|no| J{Second tap within 300 ms, on a magazine, a comic, a plate or a fixed page?}
  J -->|yes| K[Fits the column, or enlarges]
  J -->|no| L[Shows or hides the bars]
```

When the panel and the navigation give way (R1 to R3):

| Window | Navigation | Reader | Panel | Pages |
|---|---|---|---|---|
| 390 x 844, 844 x 390 | covered | whole window | covers the pages | one, or two from 880 |
| 820 x 1180 | sidebar | 596 | covers the pages | one |
| 1180 x 820 | sidebar | 956 | beside, 636 stay | two, one beside the panel |
| 1440 x 900 | sidebar | 1216 | beside, 896 stay | two in both cases |

### Assumptions

These were decided while planning, without a word of the owner. Each is named in the report of its stage.

- All buttons of the upper bar except Back and the ribbon become words in a wide reader, not only View and Pages. Icons and words side by side in one row would say two things.
- A place that a search opened counts after 20 seconds like any other jump.
- Touch has no turn buttons in any app. Taps, swipes, keys and screen readers turn.
- "Read as text" shows one page at a time, a paragraph for each block. Articles are not followed over pages, since the stored words do not say which blocks belong together.

### Sequencing

Stages run one after the other. Within a stage the server and engine units come first, then the web units, then the native one. U3 waits for U2 in `master`. Two workers can build web units of a stage in parallel where their files differ; the unit index names the files. `ui/DESIGN.md` has one writer at a time.

### Risks

| Risk | What is done |
|---|---|
| Yielding costs more than it saves when batches change often | U2 measures ten jumps before and after on the same files; finished pages stay, so no page is drawn twice |
| The server does not see that a client behind nginx has gone | U2 begins with a test through the real gateway; if the connection is not reported as closed, the older batch of the same file ranks behind the newer one that holds the page in sight |
| A swipe on a touchpad turns several pages | The rest of 140 ms from the engine is part of the shared class and of its tests |
| Nearly all of the 181 Android pictures of the reader change in stage 3 | They are recorded once, in the native unit of that stage, and looked at one by one |
| Another session works in `src/Transcode`, `src/Reading` and `src/Books` | It confirmed on 1 January 2027 that it leaves `PagePicture*` and all readers alone; a message goes out before each landing |
| Scrolling in the native apps stutters through the core's whole state per movement | KTD17 keeps the movement in the app; the native unit begins with a trial on an emulator |

---

## Implementation Units

### Unit Index

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | The room of the reader | `ui/web/src/features/reader`, `ui/book-view/src/look.ts` | - |
| U2 | The page in sight is drawn first | `src/Transcode/Infrastructure/PagePicture`, `PagePictureBatches.php`, a migration | - |
| U3 | Small pictures, and a page that says what it does | `PagePictures.php`, `features/reading/services` | U2 |
| U4 | Stage 1 in the native apps | client core, `ui/qt`, `ui/android` | U1, U3 |
| U5 | Edge taps, wheel and slider | `use-page-gestures.ts`, `PageChooser.tsx`, `ui/book-view/src/hands.ts` | U1 |
| U6 | Places that are kept | `ui/book-view/src/messages.ts`, `reading-state.ts`, `reader-state.ts` | U1 |
| U7 | Stage 2 in the native apps | client core, `ReaderStage.kt` | U5, U6 |
| U8 | Bars, buttons and the way back | `use-resting-controls.ts`, `TurnButtons.tsx`, `BookPlaceBar.tsx` | U6 |
| U9 | The View panel and the upper bar | `ViewMenuFrame.tsx`, `ReaderToolbar.tsx` | U1 |
| U10 | Stage 3 in the native apps | `ReaderFrame.qml`, `ReaderFrame.kt` | U8, U9 |
| U11 | Search that carries on | `SearchPanel.tsx`, `features/*/services` | U8 |
| U12 | Ends and beginnings | `BookReader.tsx`, `WayOn.tsx`, `PublicationPage.tsx` | U8 |
| U13 | The look of book pages | `ui/book-view/src/{look,fitting,hands}.ts` | U5 |
| U14 | Enlarged pictures and tables | `ui/book-view/src/sheet.ts` | U13 |
| U15 | The column and the text of a page | `word-selection.ts`, new `PageText` panel | U5 |
| U16 | Scrolling comics and magazines | new `ScrollStage.tsx` | U5, U9 |
| U17 | Marks: corner, passage, copy | `BookmarkSign.tsx`, `NoteDialog.tsx`, `MarkList.tsx` | U8 |
| U18 | Faces for simple text | `book-look-store.ts`, fonts | U9 |
| U19 | Stage 4 in the client core and the desktop app | client core, `ui/qt` | U11 to U18 |
| U20 | Stage 4 in the Android app | `ui/android` | U19 |
| U21 | Keyboard, focus, help and names | `shortcut-definitions.ts`, `ReaderRoom.tsx` | U17 |
| U22 | Touch sizes and small faults | `slider.tsx`, `NoteDialog.tsx`, `media-cards.ts` | U21 |
| U23 | Stage 5 in the native apps, and the second critique | `ui/qt`, `ui/android`, `ROADMAP.md` | U20, U22 |

### Stage 1: room and time

### U1. The room of the reader

- **Goal:** the page gets the window on phones and keeps at least 560 px beside a panel.
- **Requirements:** R1, R2, R3, R16; AE1; KTD2, KTD3.
- **Dependencies:** none.
- **Files:** `ui/web/src/features/reader/components/{ReaderRoom.tsx,PanelFrame.tsx,reader-frame.ts}`, `ui/web/src/features/reader/hooks/{use-room-of-shell.ts,use-panel.ts}`, `ui/web/src/features/reader/lib/thresholds.ts`, `ui/web/src/features/reading/components/reader/{IssueReader.tsx,reader-thresholds.ts}`, `ui/web/src/features/books/components/reader/{BookReader.tsx,NotePanel.tsx}`, `ui/book-view/src/look.ts` with `dist`, `packages/baander-client-core/include/baander/client/library/reader_pages.h`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/reading/reader.spec.ts`, `ui/web/tests/e2e/books/reader.spec.ts`, `ui/web/src/features/reading/components/reader/__tests__/reader-state.test.ts`, `ui/book-view/tests/browser/places.spec.ts`, `packages/baander-client-core/tests/library/reader_pages_test.cpp`.
- **Approach:**
  1. `ReaderRoom` switches its fixed layer on for the query of KTD3. Leaving full screen in such a window keeps the layer.
  2. The reader measures its own width and hands it to the panel, which covers the pages by that width; `COVERS_PAGES` stays only for what belongs to the window, such as sheets.
  3. `Pages` gets `isolation: isolate`, so nothing of it is drawn over the panel.
  4. The constant 880 replaces 900 in the web app, the engine and the client core in one commit.
- **Patterns to follow:** `data-full` in `ReaderRoom.tsx`; `useSize` in `features/reader/hooks`.
- **Test scenarios:**
  - Covers AE1. At 390 x 844 and 844 x 390 the reader begins at x = 0 and has the width of the window, for an issue and a book.
  - At 820 x 1180 the open panel covers the pages, and the title in the upper bar stays readable after it closes.
  - At 1440 x 900 an issue shows two pages with and without the panel.
  - At 1100 x 800 the panel covers the pages, since 876 px less 320 leave less than 560.
  - A dialog, the menu View and a notice stand above the reader that covers the window.
  - Back in a covering reader leads to the page the member came from, and the navigation is there again.
  - With touch at 390 px the contents of a book are not crossed by the slider.
- **Verification:** screenshots at the four sizes of the table above, for a magazine, a comic and a book.

### U2. The page in sight is drawn first

- **Goal:** a member who jumps waits for one page and not for the pages that others, or they themselves, no longer need.
- **Requirements:** R4; AE2, AE3; KTD4, KTD5.
- **Dependencies:** none.
- **Files:** `migrations/` (one new version after `20270101195959`), `src/Transcode/Infrastructure/PagePicture/{PagePictureExecutor.php,PagePictures.php,BatchWait.php}`, `src/Transcode/Infrastructure/Doctrine/PagePictureBatches.php` with its entity, `src/Transcode/Application/DTO/{PagePictureBatch,PagePictureWork}.php`, `src/Transcode/Application/Port/PagePictureBatchesInterface.php`, `ui/web/src/features/reading/services/page-pictures.ts`, `docs-book/part-2-developer-guide/contexts/transcode.md`, `docs-book/part-2-developer-guide/architecture/worker-runtime.md`; tests `tests/Integration/Transcode/PagePictureBatchesTest.php`, `tests/Integration/Transcode/PagePictureWaitTest.php`, `tests/Integration/Transcode/PagePictureWorkerJobTest.php`, `tests/Unit/Transcode/Infrastructure/PagePicture/{PagePictureExecutorTest,PagePicturesTest}.php`, `ui/web/src/features/reading/services/__tests__/page-pictures.test.ts`.
- **Approach:**
  1. Measure ten jumps to undrawn pages of three files in a preview, with the times from the queue and the worker's log, and keep the numbers for the commit message.
  2. Prove with a test through the gateway whether a closed client is seen.
  3. Build the three changes of KTD4 in their order, each with its test.
  4. Change the order of requests in the web app by KTD5.
  5. Measure the same jumps again.
- **Execution note:** begin with failing tests for AE2 and AE3 at the queue and the executor.
- **Technical design:** one question to the queue answers which of its missing pages a running batch is waited for, and whether somebody waits for another batch. It is a method of its own in `PagePictureBatchesInterface`, asked after each published page and about four times a second between pages. It is not part of `renew()`, whose contract is the lease. Words jobs count as waiting work only while a reader waits for them. A page that is waited for behind the one being drawn needs a new run of the program, as the executor already does for the pages before the requested one.
- **Patterns to follow:** the stop path of `testAStopPutsTheBatchBackAndKeepsThePagesItFinished`; the single statements of `PagePictureBatches`.
- **Test scenarios:**
  - Covers AE2. A claim of pages 1 to 8 with page 1 published gives way when batch 57 to 64 is waited for; pages that were finished stay, and the row is pending again.
  - A claim that nobody waits for gives way before its first page.
  - Of two batches that two readers wait for, the running one publishes the page of its reader first, and the other one follows at once.
  - A jump from page 1 to page 7 inside of a running batch is answered with page 7 before pages 2 to 6.
  - A request whose page has arrived no longer counts as waiting, also within its last five seconds.
  - An entry of a web worker that died is ignored after five seconds and goes with the next write.
  - A batch ahead gives way to a batch that is waited for, and comes back later.
  - Covers AE3. Requests whose clients have gone lose their mark, and the batch of the page in sight is claimed first.
  - A second reader of the same batch keeps its mark when the first one goes.
  - A batch of a book is never stopped halfway, since it has one result.
  - In the web app no page around the shown ones is asked for before those are there.
  - While a transaction of a deletion holds rows of `page_picture_batches`, a request for a page in another batch is admitted without waiting.
  - The migration keeps batches that are pending, and a job that was claimed before it ends without an error.
- **Verification:** the median of the ten jumps after the change meets the success criterion, and both series of numbers stand in the commit message.

### U3. Small pictures, and a page that says what it does

- **Goal:** the overview and a jump show something at once, and a wait has a name.
- **Requirements:** R5, R6; KTD6.
- **Dependencies:** U2.
- **Files:** `src/Transcode/Application/Port/Document/PagePicturesInterface.php`, `src/Transcode/Infrastructure/PagePicture/PagePictures.php`, `src/Transcode/Infrastructure/Storage/PagePictureFiles.php`, `src/Reading/Application/Service/IssuePages.php`, `ui/web/src/features/reading/services/{page-pictures.ts,small-pictures.ts,use-page-pictures.ts}`, `ui/web/src/features/reading/components/reader/{PagePicture.tsx,PageStage.tsx}`, `CONCEPTS.md` (Page picture), `docs-book/part-2-developer-guide/contexts/reading.md`; tests `tests/Unit/Transcode/Infrastructure/PagePicture/{PagePicturesTest,PagePictureFilesTest}.php`, `tests/Functional/Reading/IssuePageTest.php`, `ui/web/src/features/reading/services/__tests__/{page-pictures,small-pictures}.test.ts`, `ui/web/tests/e2e/reading/reader.spec.ts`.
- **Approach:**
  1. Measure the time and size of all small pictures of a magazine of 100 pages and of a comic.
  2. Queue them as batches ahead by KTD6.
  3. `PagePictures` in the web app holds a line of its own for the small picture of each shown page and gives it as a third layer below the usual one.
  4. After one second without any picture the page says "Drawing page 61…", also for screen readers, once.
  5. The eviction runs after batches at reading widths only, so that many small files do not lengthen the time the slot is held.
- **Patterns to follow:** `PagePictureBatch::following()`; the cover as the first layer in `PagePicture.tsx`.
- **Test scenarios:**
  - The first request for a page at 1600 queues every batch of small pictures of the issue once; a second one queues nothing.
  - Opening the details of an issue queues nothing.
  - A small picture that is there is shown enlarged until the usual one replaces it, and the page does not jump.
  - A page without any picture names itself after one second and not before.
  - The paper also colors the enlarged small picture.
  - A pair of failed pages has one sentence and one Retry, which asks for both again; a pair with one failed page shows the other.
  - With a full cache the page that is open is not evicted by small pictures of other issues.
- **Verification:** a jump in an issue whose small pictures are drawn shows a picture within the first frames; screenshots of the three states.

### U4. Stage 1 in the native apps

- **Goal:** the desktop app and the Android app give the page its room and its small picture.
- **Requirements:** R2, R5, R6, R41; KTD2, KTD22.
- **Dependencies:** U1, U3.
- **Files:** `packages/baander-client-core/src/library/{page_pictures.cpp,issue_reader.cpp}`, `packages/baander-client-core/README.md`, `ui/qt/qml/desktop/screens/reading/{ReaderFrame.qml,ReaderPicture.qml}`, `ui/android/app/src/main/kotlin/app/baander/reading/{ReaderFrame.kt,ReaderStage.kt,PagePicture.kt}`; tests `packages/baander-client-core/tests/library/page_pictures_test.cpp`, `packages/baander-client-core/tests/app/reading_names_test.cpp`, `ui/qt/tests/qml/tst_desktop_reading.qml`, `ui/android/app/src/test/kotlin/app/baander/reading/{ReaderFlowTest,ReadingScreenshotTest}.kt`.
- **Approach:** the core asks for the small pictures of the shown pages first in a line of their own, tells their width, the sentence after one second and one problem for a pair. QML splits `narrow` into "panel covers" and "toolbar has no room". Android measures the pages instead of the window.
- **Test scenarios:**
  - In the core a shown page without a usual picture names its small one, and its sentence comes after one second.
  - In the core the pages around are asked for only after the shown ones.
  - In the desktop app at 1100 px the panel covers the pages; at 1440 px it stands beside two.
  - On the upright tablet and on a phone held sideways the panel covers the pages, with a picture of each as a new sample.
  - A failed pair shows one Retry in both apps.
- **Verification:** the suites of both apps and the core pass, and the new pictures were looked at.

### Stage 2: the same hand

### U5. Edge taps, wheel and slider

- **Goal:** a hand that knows one reader knows all.
- **Requirements:** R7, R8, R9; AE4; KTD7, KTD8.
- **Dependencies:** U1.
- **Files:** `ui/book-view/src/{hands.ts,wheel-turns.ts,index.ts,book-view.ts}` with `dist`, `ui/web/src/features/reading/components/reader/{use-page-gestures.ts,PageStage.tsx,PageChooser.tsx,reader-thresholds.ts}`, `ui/DESIGN.md`; tests `ui/book-view/tests/unit/wheel-turns.test.ts`, `ui/book-view/tests/browser/hands.spec.ts`, `ui/web/tests/e2e/reading/{reader,comics}.spec.ts`, `ui/web/src/features/reading/components/reader/__tests__/PageChooser.test.tsx`.
- **Approach:** the class of KTD8 takes events and answers "turn on", "turn back" or nothing. The edge tap presses the same key as the arrow, so an enlarged page moves first. The slider of `PageChooser` stretches as that of `BookPlaceBar`.
- **Patterns to follow:** `ReaderStage.kt` for the edge tap; `turnWheel()` in `hands.ts`.
- **Test scenarios:**
  - Covers AE4. At 390 px a tap at x = 370 turns on and one at x = 200 shows the bars.
  - In a title from right to left a tap at the left edge turns on.
  - Two quick taps at the edge turn twice and never enlarge.
  - On the last page a tap at the right edge shows the bars.
  - A tap at the edge on a highlight opens its bar.
  - One notch of 100 px turns one page; two notches 30 ms apart turn two; a swipe of a touchpad with 30 events turns one.
  - On an enlarged page the wheel moves the page and never turns it.
  - A press 14 px above the line of the slider moves it in an issue.
- **Verification:** the suites of both readers in three browsers.

### U6. Places that are kept

- **Goal:** the reader remembers where somebody reads, and a bookmark is where it was set.
- **Requirements:** R10, R11, R12; AE5, AE6; KTD9, KTD11.
- **Dependencies:** U1.
- **Files:** `ui/book-view/src/{messages.ts,book-view.ts}` with `dist` and `README.md`, `ui/web/src/features/books/lib/reading-state.ts`, `ui/web/src/features/books/components/reader/BookReader.tsx`, `ui/web/src/features/books/services/use-book-position.ts`, `ui/web/src/features/reading/components/reader/{reader-state.ts,IssueReader.tsx}`, `ui/web/src/features/reader/hooks/use-time-in-sight.ts`, `ui/DESIGN.md`; tests `ui/book-view/tests/browser/places.spec.ts`, `ui/web/src/features/books/lib/__tests__/reading-state.test.ts`, `ui/web/src/features/reading/components/reader/__tests__/reader-state.test.ts`, `ui/web/tests/e2e/books/marks.spec.ts`.
- **Approach:** one hook counts visible time in sight for both readers and ends in the same report as a turn. Each jump remembers the name that the bar showed.
- **Test scenarios:**
  - Covers AE6. A bookmark set beside the open panel has its ribbon after the panel closes, and a second press removes it.
  - A bookmark set after a jump to the middle of a page keeps its ribbon when the panel opens.
  - Covers AE5. After 20 seconds on a jumped page the place is reported once; after 19 seconds and a hidden tab it is not.
  - A sight that ends behind the back matter, a section outside the reading order and a pair with the last page of an issue are never reported by time.
  - The way back after a jump from 58 % says 58 %.
- **Verification:** the same steps by hand in a preview with a book that has notes and a licence text.

### U7. Stage 2 in the native apps

- **Goal:** the same gestures and places in the desktop app and the Android app.
- **Requirements:** R7, R8, R10, R11, R12, R41; KTD7, KTD8, KTD9, KTD22.
- **Dependencies:** U5, U6.
- **Files:** `packages/baander-client-core/src/library/{reader_hands.cpp,issue_reader.cpp,book_reader.cpp}`, `packages/baander-client-core/src/app/reading_names.cpp`, `packages/baander-client-core/README.md`, `ui/qt/qml/desktop/screens/reading/ReaderStage.qml`, `ui/android/app/src/main/kotlin/app/baander/reading/ReaderStage.kt`; tests `packages/baander-client-core/tests/library/{reader_hands_test,reader_pages_test}.cpp`, `packages/baander-client-core/tests/app/book_reader_test.cpp`, `ui/qt/tests/qml/tst_desktop_reading.qml`, `ui/android/app/src/test/kotlin/app/baander/reading/{ReaderFlowTest,BarPlaceTest}.kt`.
- **Approach:** the edge tap moves from `ReaderStage.kt` into `ReaderHands::tap`, and the Kotlin goes in the same commit. `ReaderHands::wheel` gets the rule and the time of each event. Android sends its scroll events to the core. The timer of 20 seconds stands in `IssueReader` and `BookReader`.
- **Test scenarios:**
  - In the core a finger at the edge turns at once, a mouse at the edge does not, and a double tap in the middle still enlarges.
  - In the Android app one tap at the edge turns one page.
  - In the desktop app one notch turns one page of an issue, and an enlarged page moves.
  - In the core a jump counts after 20 seconds in sight and not while the window is hidden.
  - A bookmark of a book is stored at the held place.
- **Verification:** core, Qt and Android suites; the gestures by hand on an emulator and in the desktop app.

### Stage 3: controls off the text

### U8. Bars, buttons and the way back

- **Goal:** a hand that rests or moves a little does not cover the page.
- **Requirements:** R13, R14, R15, R20; AE7; KTD12.
- **Dependencies:** U6.
- **Files:** `ui/web/src/features/reader/hooks/use-resting-controls.ts`, `ui/web/src/features/reader/components/{ReaderControls.tsx,TurnButtons.tsx,BackOffer.tsx,way-on-styles.ts,reader-frame.ts}`, `ui/web/src/features/books/components/reader/{BookPlaceBar.tsx,BookReader.tsx}`, `ui/web/src/features/reading/components/reader/{IssueReader.tsx,WayOn.tsx,reader-state.ts}`, `ui/web/src/features/books/lib/reading-state.ts`, `ui/DESIGN.md`; tests `ui/web/src/features/reader/hooks/__tests__/use-resting-controls.test.ts`, `ui/web/tests/e2e/reading/reader.spec.ts`, `ui/web/tests/e2e/books/{reader,links}.spec.ts`.
- **Approach:** the hook takes the position of the pointer and adds up its way within one second. Within 96 px of the upper or lower edge any movement wakes the bars. A turn button shows while the pointer is in the outer eighth of its side. Turns after a jump are counted in the state of each reader, and the list of jumps is emptied after five; where the pages scroll, five heights of the window from where the jump landed count as much. The negative margin of the slider in `BookPlaceBar` goes, and the engine gets the lower margin of a narrow book by KTD12.
- **Test scenarios:**
  - A movement of 10 px in the middle leaves the bars away; one of 50 px brings them.
  - A movement of 3 px near the upper edge brings them.
  - With the pointer on a button the bars stay for 10 seconds, and its tooltip never stands alone.
  - In the middle of a spread no turn button shows; at the right edge the right one does; Tab reaches both.
  - Covers AE7. The way back goes after five turns, and a second jump keeps the first.
  - In a scrolled book the way back goes after five heights of the window.
  - At 390 px with touch a tap in the upper part of "Back to …" in a book leads back and does not move the slider.
  - At 390 px a long chapter in the way back ends with an ellipsis and its share is whole.
  - In a book no word in sight lies below a control, at 1440 x 900 and 390 x 844, with a way back.
- **Verification:** `coveredWords` in `ui/web/tests/e2e/books/book-page.ts` answers nothing in all states of the bars.

### U9. The View panel and the upper bar

- **Goal:** each choice is seen at a glance, with the page it changes beside it.
- **Requirements:** R17, R18, R19, R21.
- **Dependencies:** U1.
- **Files:** `ui/web/src/features/reader/components/{ViewMenuFrame.tsx,ReaderToolbar.tsx,IconControl.tsx,PaperSample.tsx}`, `ui/web/src/features/reader/lib/paper.ts`, `ui/web/src/features/books/components/reader/{BookViewMenu.tsx,BookToolbar.tsx}`, `ui/web/src/features/reading/components/reader/{ViewMenu.tsx,IssueToolbar.tsx}`, `ui/DESIGN.md`; tests `ui/web/src/features/books/pages/__tests__/BookReaderPage.test.tsx`, `ui/web/src/features/reading/pages/__tests__/IssueReaderPage.test.tsx`, `ui/web/tests/e2e/books/reader.spec.ts`, `ui/web/tests/e2e/reading/reader.spec.ts`.
- **Approach:**
  1. A popover of 22.5 rem at the end of the upper bar, and a sheet from below where the reader covers the window. Neither darkens the page.
  2. Groups and words in the order of the Android app: Pages, Text size, Margins, Lines, Paper, and Simple text as a switch. Magazines and comics: Pages, Shift pairs while two pages are shown, the reading direction where there is a choice, Size, Paper.
  3. Each group is a radio group whose arrows move the choice; a chosen one has the `selected` fill. Paper samples are discs of 16 px in the colors of `reader.paper`.
  4. While a page is enlarged, the heading says "Size, 156 %" and a button leads back to the fitted size.
  5. The words of the upper bar: Search, Pages or Contents, View, Download, Full screen. A tooltip adds the key, such as "Pages and bookmarks (O)".
- **Patterns to follow:** `BookViewSheet` in `ui/android/app/src/main/kotlin/app/baander/books/BookParts.kt`; `Popover` and `Sheet` in `ui/web/src/shared/components/ui`.
- **Test scenarios:**
  - At 1440 x 900 and 1366 x 650 the panel of a book shows every group without scrolling.
  - At 390 x 844 "Full screen" and "Download the file" are in sight without scrolling for a magazine, and all choices of a book can be reached.
  - The panel stays open after a choice, and the page behind it changes in sight.
  - By keyboard each group is one stop, arrows choose, Escape closes and the focus returns to View.
  - At 156 % no size is chosen and the percentage is shown.
  - With a finger every choice is at least 44 px high.
  - At 1216 px the bar has words; at 820 px it has icons whose tooltips name their keys.
- **Verification:** screenshots in the dark and a light mood, with the web font and with the fallback font.

### U10. Stage 3 in the native apps

- **Goal:** the desktop app and the Android app keep their controls off the text too.
- **Requirements:** R1, R13 to R15, R17 to R21, R41; KTD12, KTD22.
- **Dependencies:** U8, U9.
- **Files:** `packages/baander-client-core/src/library/{reader_pages.cpp,book_reader.cpp,issue_reader.cpp}`, `packages/baander-client-core/include/baander/client/library/papers.h`, `ui/qt/qml/desktop/screens/reading/{ReaderFrame.qml,ViewMenu.qml,ReaderViewMenu.qml,ReaderOffer.qml}`, `ui/qt/qml/desktop/screens/books/{BookViewMenu.qml,BookPlaceBar.qml}`, `ui/android/app/src/main/kotlin/app/baander/reading/{ReaderFrame.kt,ReaderView.kt}`, `ui/android/app/src/main/kotlin/app/baander/books/BookParts.kt`; tests the core, `tst_desktop_reading.qml`, `tst_desktop_books.qml`, `ReaderFlowTest.kt`, `ReadingScreenshotTest.kt`, `BooksScreenshotTest.kt`.
- **Approach:** the core counts the turns, names chapter and share of the way back apart, and tells the zoom as text. QML gets a popover with rows of choices on `DesktopPopup`. In the Android app the magazine's View takes the form of the book's, and turn buttons show only for a mouse, a keyboard or a screen reader. The title gets the room of the buttons that became part of the panel. In an Android window lower than 480 dp the lower bar has one row also for a book, and both bars are 44 dp high, so that they take 88 of 412 dp instead of 112 to 139.
- **Test scenarios:**
  - In the core the way back is empty after five turns and names its share apart from its chapter.
  - In the desktop app the View of a book fits a window of 650 px without scrolling.
  - In the desktop app a pointer that rests on a button keeps the bars.
  - In the Android app a finger sees no turn buttons, with pictures taken without a screen reader; with one they are there.
  - The View of a magazine in the Android app has the rows of the book's.
  - On a phone held sideways both bars together take at most 88 dp, in a book with its panel open too, with a picture of each as a new sample.
- **Verification:** all Android pictures of the reader are recorded once and looked at.

### Stage 4: what a good reader has

### U11. Search that carries on

- **Goal:** one search leads through all finds without the list.
- **Requirements:** R22, R34; AE8; KTD10.
- **Dependencies:** U8.
- **Files:** `ui/web/src/features/reader/components/{FindStrip.tsx,SearchPanel.tsx,HighlightBar.tsx}`, `ui/web/src/features/reader/stores/last-searches-store.ts`, `ui/web/src/features/reader/hooks/use-find-steps.ts`, `ui/web/src/features/books/components/reader/{BookReader.tsx,BookSearch.tsx,use-book-keys.ts}`, `ui/web/src/features/reading/components/reader/{IssueReader.tsx,IssueSearch.tsx,use-reader-keys.ts,WordMarks.tsx}`, `ui/book-view/src/{messages.ts,ink.ts}` with `dist`, `ui/design-tokens/tokens/reader.json`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/books/reader.spec.ts`, `ui/web/tests/e2e/reading/words.spec.ts`, `ui/web/src/features/reader/hooks/__tests__/use-find-steps.test.ts`, `ui/book-view/tests/browser/looks.spec.ts`.
- **Approach:** the strip stands in the place of KTD12 while a search has finds. It has a button that ends the finds, and Escape does the same when no panel and no bar of words is open. F3, Shift+F3 and Enter in the search field step. The last ten searches are kept for the account on the device. "Search this book" in the bar of selected words opens the search with them.
- **Test scenarios:**
  - Covers AE8. Two steps and Backspace lead to the page before the first find.
  - `Ctrl+F` opens the search with the focus in the field, for an issue and a book, and is left to the browser in a comic.
  - At 390 px a chosen find closes the panel and the strip offers the next one.
  - The strip of an issue says "Page 3 of 12", that of a book "3 of 48".
  - The step after the last find is disabled.
  - The chosen find differs from the others by more than its color.
  - Emptying the field, the button of the strip and Escape take the strip and the outlines away.
  - At 390 px, with finds, a way back and the last page of an issue in sight, strip, way back and offer stand apart and each can be pressed.
  - At 390 px in a book the strip lies over no words, and the way back is in its place when the finds end.
  - An account sees only its own last searches, and another account on the device sees none of them.
- **Verification:** both reader suites in three browsers.

### U12. Ends and beginnings

- **Goal:** the last page leads on, and the page of a title leads back in.
- **Requirements:** R23, R24; AE9; KTD15, KTD16.
- **Dependencies:** U8.
- **Files:** `ui/web/src/features/books/components/reader/{BookReader.tsx,BookWayOn.tsx}`, `ui/web/src/features/books/lib/book-end.ts`, `ui/web/src/features/books/api/hooks.ts`, `ui/web/src/features/reading/components/reader/WayOn.tsx`, `ui/web/src/features/reading/pages/PublicationPage.tsx`, `ui/web/src/features/reading/hooks/use-issue-actions.ts`, `ui/web/src/features/books/hooks/use-book-actions.ts`, `ui/DESIGN.md`; tests `ui/web/src/features/books/lib/__tests__/book-end.test.ts`, `ui/web/src/features/books/pages/__tests__/BookReaderPage.test.tsx`, `ui/web/src/features/reading/pages/__tests__/PublicationPage.test.tsx`.
- **Approach:** the offer of a book has the words of "Next issue" and the place of KTD12. The newest issue says "This is the newest issue." with the way to its title. The verb is "Continue" for what was begun and "Read" for what was not, in cards, menus, details and on the page of a title.
- **Test scenarios:**
  - Covers AE9. The offer comes at the end of the last chapter of a book with a licence text, and names the second book.
  - A book without a series, the last of a series and a series whose next book is damaged offer the way to the library.
  - A book with the number "2.5" stands between 2 and 3.
  - The next book takes the place of the open one in the history and keeps full screen.
  - A title with a begun issue offers "Continue No. 1, page 8"; one without begun issues asks no route and shows no button.
  - The newest issue says so on its last page.
- **Verification:** by hand with a series of three books in a preview.

### U13. The look of book pages

- **Goal:** narrow columns without holes, plates without boxes, and a word by double click.
- **Requirements:** R29, R30, R31; KTD1, KTD13.
- **Dependencies:** U5.
- **Files:** `ui/book-view/src/{look.ts,fitting.ts,hands.ts,section-document.ts}` with `dist`, `ui/book-view/tests/sample-book`, `docs-book/part-2-developer-guide/development/book-view.md`, `ui/DESIGN.md`; tests `ui/book-view/tests/browser/{looks,places,hands}.spec.ts`.
- **Test scenarios:**
  - A German and a Danish sample at 390 px are hyphenated in Chromium; the same text in a wide column is not.
  - A book without a language, a heading and a code sample are never hyphenated.
  - A highlight over a divided word covers both parts, and its stored text has no hyphen.
  - The wrapper of a one-picture page has no background; the background of a body stays.
  - A double click selects the word below it; on a link or a highlight it does what two clicks do today.
- **Verification:** the engine's suite in three browsers, and one look at a real book in the installed desktop app and on an emulator, since these changes reach all apps at once.

### U14. Enlarged pictures and tables

- **Goal:** what is too small on a page can be looked at closely.
- **Requirements:** R28; KTD1, KTD14.
- **Dependencies:** U13.
- **Files:** `ui/book-view/src/{book-view.ts,sheet.ts,hands.ts,messages.ts,enlarging.ts}` with `dist` and `README.md`, `ui/web/src/features/books/components/reader/BookReader.tsx`, `ui/web/src/features/books/services/use-book-view.ts`, `ui/DESIGN.md`; tests `ui/book-view/tests/browser/enlarging.spec.ts`, `ui/web/tests/e2e/books/reader.spec.ts`.
- **Approach:** a field of `open` switches the gesture on. The event `enlarged` says that and what is enlarged, so that the app offers a way back and keeps its bars away. Two fingers and Ctrl with the wheel change the size up to four times.
- **Execution note:** begin with a trial of a scaled sheet with a table of 900 px at 390 px, in Chromium, Firefox and WebKit.
- **Test scenarios:**
  - A tap on a picture in the middle enlarges it to the width of the reader; a second tap, Escape and a turn lead back.
  - On a cover at 390 x 844 a tap in the middle brings the bars, and a double tap enlarges it.
  - A tap at the edge on a plate that fills the page turns.
  - A linked picture follows its link.
  - A table that was made narrower is shown at its own width and can be moved.
  - A fixed page is enlarged by two fingers and keeps what lies between them.
  - Marks stay on their words while a sheet is enlarged, and no place is reported.
  - Without the field nothing changes.
- **Verification:** the suites, and the sample of fixed pages by hand.

### U15. The column and the text of a page

- **Goal:** a magazine can be read on a phone.
- **Requirements:** R25, R26; KTD18.
- **Dependencies:** U5.
- **Files:** `ui/web/src/features/reading/components/reader/{column-under.ts,reader-state.ts,use-page-gestures.ts,PageAsText.tsx,ViewMenu.tsx,IssueReader.tsx}`, `ui/DESIGN.md`; tests `ui/web/src/features/reading/components/reader/__tests__/column-under.test.ts`, `ui/web/tests/e2e/reading/words.spec.ts`.
- **Approach:** the double tap zooms so that the column with a margin of 4 % fills the width, with the tapped line in the middle. "Read as text" is a choice in View while the page has words. It opens the paragraphs of the page over the pages, in the role `body`, with the text size of the books, and the page is turned there too.
- **Test scenarios:**
  - On a page of three columns a double tap in the second one fits that column, and a second double tap leads back.
  - On a pair at 956 px a double tap in the first column of the left page fits that column.
  - A headline over all columns does not join them.
  - A page without words, a comic and words that are still loading lead to 250 %.
  - While a column is fitted, Page Down leads down the column and then to the next one.
  - The text of a page closes divided words and has one paragraph for each block.
  - A turn in the text leads to the next page with words, and the reading position follows.
  - In a comic the choice is not there.
- **Verification:** by hand at 390 x 844 with three magazines of different layout.

### U16. Scrolling comics and magazines

- **Goal:** pages can follow each other without turns.
- **Requirements:** R27; KTD17.
- **Dependencies:** U5, U9.
- **Files:** `ui/web/src/features/reading/components/reader/{ScrollStage.tsx,IssueReader.tsx,ViewMenu.tsx,page-spreads.ts,reader-state.ts}`, `ui/web/src/features/reading/stores/reader-view-store.ts`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/reading/comics.spec.ts`, `ui/web/src/features/reading/components/reader/__tests__/reader-state.test.ts`.
- **Approach:** a list of pages of at most 60 rem, 8 px apart, with the sizes the issue already names, so nothing jumps when a picture comes. The page that holds the middle of the window is the shown one. "Shift pairs" and "Size" are away, as in a scrolled book. A double tap, two fingers and Ctrl with the wheel enlarge as on single pages, the column of KTD18 included; the enlarged list moves sideways too, and a second double tap leads back to the width of the window.
- **Test scenarios:**
  - The choice opens at the page that was shown, and leaving it keeps the page.
  - Page Down moves by 85 % of the window, arrows by a quarter.
  - Only pages in sight and near it are loaded, and a page far behind lets go of its picture.
  - The slider, a bookmark, a find and the way back lead to their page.
  - Words can be selected and highlighted while the pages scroll.
  - A double tap in a column fits it, the list goes on scrolling at that size, and a second one leads back.
  - The last page that is wholly in sight marks the issue as read.
  - A title from right to left scrolls down like any other.
- **Verification:** a comic of 200 pages scrolls from first to last without a growing memory of pictures.

### U17. Marks: corner, passage, copy

- **Goal:** marks are set where they belong, seen while they are written, and can leave the app.
- **Requirements:** R32, R33, R35; KTD19.
- **Dependencies:** U8.
- **Files:** `ui/web/src/features/reader/components/{BookmarkSign.tsx,RibbonControl.tsx,NoteDialog.tsx,MarkList.tsx}`, `ui/web/src/features/reader/lib/marks-as-text.ts`, `ui/web/src/features/reading/components/reader/PageStage.tsx`, `ui/web/src/features/reading/hooks/use-page-marks.ts`, `ui/web/src/features/books/components/reader/BookRibbons.tsx`, `ui/web/src/features/books/hooks/use-book-marks.ts`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/reading/marks.spec.ts`, `ui/web/tests/e2e/books/marks.spec.ts`, `ui/web/src/features/reader/lib/__tests__/marks-as-text.test.ts`.
- **Approach:** a new bookmark shows "Add a note" as a small button at its ribbon for eight seconds. The notice stays only for an undone removal. The dialog of a note quotes at most four lines of its passage and does not blur the page. "Copy all" in the list of marks makes one text, each mark with its place, its passage and its note.
- **Test scenarios:**
  - On a pair the ribbon of the right page sets the bookmark of the right page, and the button names the left one.
  - At rest the corner turns the page; with the bars it sets the bookmark.
  - "Add a note" at the ribbon opens the dialog, and by keyboard it is the next stop after the bookmark button.
  - The dialog quotes a long passage with an ellipsis, and a bookmark has no quote.
  - The copied text lists bookmarks and highlights in the order of the pages, in an issue by page and in a book by chapter and share.
- **Verification:** both reader suites in three browsers.

### U18. Faces for simple text

- **Goal:** simple text can be set in a face that suits the reader.
- **Requirements:** R36; KTD20.
- **Dependencies:** U9.
- **Files:** `ui/web/package.json`, `ui/web/src/features/books/stores/book-look-store.ts`, `ui/web/src/features/books/services/use-book-view.ts`, `ui/web/src/features/books/components/reader/BookViewMenu.tsx`, `ui/book-view/src/{look.ts,messages.ts}` with `dist`, `THIRD_PARTY.md`, `ui/DESIGN.md`; tests `ui/web/src/features/books/stores/__tests__/book-look-store.test.ts`, `ui/book-view/tests/browser/looks.spec.ts`, `ui/web/tests/e2e/books/reader.spec.ts`.
- **Approach:** the choice "Typeface" with Sans-serif, Serif and Easy to read stands below the switch while simple text is on. The fonts load only when they are chosen.
- **Test scenarios:**
  - A look that was stored before the change gets the defaults for new fields.
  - Serif sets the text in Literata, and a Japanese book falls back to its own fonts.
  - "Easy to read" widens letters and words, and the page holds its first word.
  - No font file of the two families is loaded while simple text is off.
- **Verification:** the network log of a book with simple text off and on.

### U19. Stage 4 in the client core and the desktop app

- **Goal:** the desktop app has the features of U11 to U18.
- **Requirements:** R22 to R28, R32 to R36, R41; KTD10, KTD14 to KTD22.
- **Dependencies:** U11 to U18.
- **Files:** `packages/baander-client-core/src/library/{issue_reader.cpp,book_reader.cpp,book_finds.cpp,reader_pages.cpp,reader_hands.cpp,book_view.cpp,reading.cpp,books.cpp}`, `packages/baander-client-core/src/app/{reading_names.cpp,book_names.cpp}`, `packages/baander-client-core/README.md`, `ui/qt/qml/desktop/screens/{reading,books}`, `ui/qt/qml/desktop/shell/DesktopShell.qml`, `ui/qt/fonts`; tests the core's reader tests, `ui/qt/tests/qml/{tst_desktop_reading,tst_desktop_books}.qml`.
- **Approach:** the core gets `find` with `goToFind`, `nextBook` with the end of KTD15, the fitted column, the layout `scroll` with a reported sight, a bookmark for each page, the text of all marks, the last searches and the face of simple text. The desktop app's `Ctrl+F` asks the open page before the sidebar's search.
- **Execution note:** land the core's additions first, each with its tests; the C interface needs no new function, since calls and states carry names and JSON.
- **Test scenarios:**
  - In the core, steps through finds keep one way back.
  - In the core, a book with back matter ends where the server's rule ends it.
  - In the core, a column under a point is found as in the web app, with the same sample page.
  - In the desktop app `Ctrl+F` over an open book focuses its search, and elsewhere the sidebar's.
  - In the desktop app a comic scrolls with the wheel and with Page Down, and the slider follows.
  - In the desktop app a picture of a book is enlarged and Escape leads back.
- **Verification:** core and Qt suites; the features by hand in the installed app.

### U20. Stage 4 in the Android app

- **Goal:** the Android app has the same features by touch.
- **Requirements:** R22 to R28, R32 to R36, R41; KTD17, KTD19.
- **Dependencies:** U19.
- **Files:** `ui/android/app/src/main/kotlin/app/baander/{reading,books}`, `ui/android/design`, `ui/android/app/src/main/res/values/strings.xml`; tests `ui/android/app/src/test/kotlin/app/baander/{reading,books}`, `ui/android/app/src/androidTest/kotlin/app/baander/{reading/ReaderOnDeviceTest.kt,books/BookOnDeviceTest.kt}`.
- **Approach:** the strip of finds and the end of a book stand where the offers of other issues are. Scrolling is a list with Android's own throw. The ribbon at the corner is 48 dp.
- **Execution note:** try scrolling a comic of 200 pages on an emulator before the rest is built.
- **Test scenarios:**
  - The strip leads to the next find on a phone without the list.
  - The end of a book opens the next one in its place.
  - A double tap in a column fits it, and the edge still turns.
  - A comic scrolls with a throw, and the place is kept after the app was closed.
  - A picture of a book is enlarged with two fingers on a device test.
- **Verification:** `check` of the Android project, and the emulator tests of both readers.

### Stage 5: keyboard, help, touch and polish

### U21. Keyboard, focus, help and names

- **Goal:** a member without a mouse, and one who asks for help, is never lost.
- **Requirements:** R37, R38, R39, R40.
- **Dependencies:** U17.
- **Files:** `ui/web/src/shared/lib/shortcut-definitions.ts` and its dialog, `ui/web/src/features/reader/components/{reader-frame.ts,NoteDialog.tsx,ReaderRoom.tsx}`, `ui/web/src/features/reader/services/position-reporter.ts`, `ui/web/src/features/books/components/BookContents.tsx`, `ui/web/src/features/layout` (sidebar entry, context panel tabs, title of the document), `ui/web/src/shared/hooks/use-document-title.ts`, `ui/DESIGN.md`; tests beside each, and `ui/web/tests/e2e/{reading,books}`.
- **Approach:** the help knows which reader is open and orders its groups by it. The ring of a control over a page has an edge in `background`. The title of the document is set by every page of the web app, the open title first, since the fault is the app's and not the reader's. After three reports that failed, the lower bar says "Your place could not be saved yet."
- **Test scenarios:**
  - Over an open issue the help begins with Reading and lists arrows, Space and Escape; no entry says that Space plays music. Over an album it begins as today.
  - After the help closes, the next arrow turns the page.
  - A cancelled note gives the focus to the button that opened it, and a closed reader to the card.
  - Tab into the pages of an issue and of a book shows the same ring, and opening by a mouse shows none.
  - The ring on a turn button reaches 3:1 on white paper in all four moods.
  - In the contents of a book one Tab leaves the list, and arrows move in it.
  - The browser tab names the open issue, the open book and each page of the app.
  - An open issue marks "All titles" in the sidebar.
  - A place that fails three times is told once, and the line goes when a report succeeds.
- **Verification:** the reader by keyboard alone from the card to the last page and back.

### U22. Touch sizes and small faults

- **Goal:** nothing in and around the reader is too small for a finger or visibly off.
- **Requirements:** R40; KTD21.
- **Dependencies:** U21.
- **Files:** `ui/web/src/shared/components/ui/slider.tsx`, `ui/web/src/features/reader/components/{NoteDialog.tsx,SearchPanel.tsx}`, `ui/web/src/features/reading/pages/PublicationPage.tsx`, `ui/web/src/features/reading/pages/ReadingHomePage.tsx`, `ui/web/src/shared/components/media-cards.ts`, the empty state of the context panel in `ui/web/src/features/layout/components`, `ui/DESIGN.md`; tests `ui/web/tests/e2e/reading/titles.spec.ts`, `ui/web/tests/e2e/styling`.
- **Test scenarios:**
  - With a coarse pointer, Save, Cancel, Close, the search field, the thumb of the slider and the buttons of a title page take presses over 44 px.
  - The cover of a card has the same distance to its left and right edge, selected or not.
  - The filled part of every slider is thicker than the empty one, in the players too.
  - "Select an item to see details" reaches 4.5:1 in all four moods.
- **Verification:** screenshots of the players, the settings and the reader, because the slider is shared.

### U23. Stage 5 in the native apps, and the second critique

- **Goal:** the last findings hold nowhere, and the result is measured.
- **Requirements:** R37 to R41.
- **Dependencies:** U20, U22.
- **Files:** `ui/qt/qml/desktop/{shell,components,screens/reading}`, `ui/android/design`, `ui/android/app/src/main/kotlin/app/baander/reading`, `packages/baander-client-core/src/library/{reading_positions.cpp,page_marks.cpp,book_marks.cpp}`, `packages/baander-client-core/src/settings/sidebar.cpp`, `ROADMAP.md`; tests the suites of both apps.
- **Approach:** the overlay of the desktop app's shortcuts gets a filtered copy of the groups, because the order of `DesktopShortcuts.groups` also decides which entry runs. The window title names the open item. F60 stays as it is on Android, whose own check asks that Tab reaches every control. The commit that lands this unit removes this plan and narrows the roadmap's entries about the reader.
- **Test scenarios:**
  - The desktop help over an open book begins with Reading, and every shortcut still does what it did.
  - Rings over pages reach 3:1 in both apps.
  - The sentence about a place that could not be stored comes from the core in both apps.
  - Sliders of both apps show the filled part thicker.
- **Verification:** the critique runs again with the same two assessments and its score stands in the commit message.

---

## Verification Contract

| Gate | Command or check | Applies to |
|---|---|---|
| Web unit tests, types, lint | `yarn --cwd ui/web test`, `yarn --cwd ui/web typecheck`, `yarn --cwd ui/web lint` | every web unit |
| Readers in three browsers | `yarn --cwd ui/web test:reading`, `yarn --cwd ui/web test:books` | U1, U3, U5 to U18, U21, U22 |
| Engine | in `ui/book-view`: `yarn typecheck`, `yarn lint`, `yarn test`, `yarn test:browser`, `yarn build`, `yarn build:check` | U1, U5, U6, U11, U13, U14, U18 |
| Backend, focused | `php scripts/test.php run functional <files>`, `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`, `composer check:imports` | U2, U3 |
| Backend, complete | `php scripts/test.php run backend`, one run on this computer at a time | once before U2 and U3 land |
| Client core | CMake build and `ctest`, `check-includes.mjs`, `check-api-routes.mjs`, also with sanitizers | U1, U4, U7, U10, U19, U23 |
| Desktop app | CMake build and `ctest` of `ui/qt` with `-DBAANDER_QT_REQUIRE_BOOKS=ON`, `check-domain-routes.mjs` | U4, U7, U10, U13, U14, U19, U23 |
| Android app | `./gradlew assembleDebug check` in `ui/android`; pictures recorded with `recordRoborazziDebug` and looked at | U4, U7, U10, U13, U14, U20, U23 |
| Live check | a preview of this worktree with real magazines, comics and books, at 390 x 844, 844 x 390, 820 x 1180, 1440 x 900 and 2560 x 1440, with screenshots | every web unit |
| Time of a page | ten jumps to undrawn pages before and after, on the same files | U2, U3 |
| Phase boundary | `ce-simplify-code` on the stage, then `ce-code-review` | the end of each stage |

Media libraries are mounted read-only in every check. Screenshots and documents that are committed or published show none of the owner's magazines.

## Definition of Done

- Every finding of the Appendix is built in each app where it holds, or is listed under Scope Boundaries with its reason.
- `ui/DESIGN.md` describes the reader as it is, and no rule of the section Reader contradicts the code. The lines that change are those about 900 and 768 px, the double tap, the controls that return for the pointer, a jump that is no reading position, the bookmark of the page in the field, the ribbon that takes no press, the way back that stays, the keys in the help, photos on inverted paper, and "There is no zoom" for books.
- The success criteria are measured, and the numbers stand in the commit messages of U2, U8 and U23.
- No route, field or parameter of the HTTP API has changed: `openapi.json` is the same.
- The persistent instance and the installed desktop app run the last landed revision of each stage.
- Code of attempts that were given up is gone, and the client core has no rule that QML or Kotlin still holds a copy of.
- The commit that lands the last unit removes this plan, and the roadmap lists what stays open.

---

## Appendix

### Where each finding holds

"Core" is `packages/baander-client-core`, "engine" is `ui/book-view`. Read in the code of 1 January 2027; the native apps were not run.

| Finding | Severity | Web unit | Desktop app | Android app | Native fix in |
|---|---|---|---|---|---|
| F1 Navigation beside the page on a phone | P1 | U1 | no | the title is narrow | U10, app |
| F2 Panel leaves 276 px | P1 | U1 | partly | upright tablet, phone sideways | U4, app |
| F3 Edge tap | P1 | U5 | touch screens | has it, as its own copy | U7, core |
| F4 Wheel | P2 | U5 | yes | yes, nothing sends it | U7, core |
| F5 Slider over the panel | P2 | U1 | no | no | - |
| F6 Way back cut | P2 | U8 | share is cut | no | U10, core |
| F7 Silent page | P1 | U2, U3 | yes, with a moving skeleton | yes | U4, core |
| F8 Turn buttons on words | P2 | U8 | issues | yes, worst on a phone | U10, app |
| F9 Way back covers text | P2 | U8 | yes | while the bars show | U10, core |
| F10 No key for search | P2 | U11 | yes | yes | U19, U20, app |
| F11 No next find | P2 | U11 | yes | yes | U19, core |
| F12 Bars for 1 px | P2 | U8 | yes | mouse only | U10, app |
| F13 Jump is no place | P2 | U6 | yes | yes | U7, core |
| F14 Help begins with music | P2 | U21 | yes | has no help | U23, app |
| F15 Focus after the help | P2 | U21 | no | - | - |
| F16 Details and Edit alike | P2 | U21 | no | - | - |
| F17 Long View menu | P2 | U9 | yes | magazines and comics | U10, app |
| F18 Zoom not shown | P2 | U9 | yes | yes | U10, core |
| F19 Pair collapses at 896 px | P2 | U1 | yes | 900 to 1,219 dp | U1, core and engine |
| F20 Only the left page | P2 | U17 | yes | tablet | U19, U20 |
| F21 Icons without words or keys | P2 | U9 | partly | yes | U10, app |
| F22 Passage not seen | P2 | U17 | yes | yes | U19, U20, app |
| F23 Search field 32 px | P3 | U22 | no rule | no | - |
| F24 Menu rows 32 px | P3 | U9 | no rule | no | - |
| F25 Chapter cut at 14 rem | P3 | U8 | yes | from 720 dp | U10, app |
| F26 Two shares | P3 | U6 | yes | yes | U7, core |
| F27 No sign of focus | P2 | U21 | yes | yes | U23, app |
| F28 Cover off centre | P3 | U22 | no | no | - |
| F29 Grey box | P3 | U13 | yes | yes | U13, engine |
| F30 Place not stored | P3 | U21 | nobody is told | nobody is told | U23, core |
| F31 One alert per page | P3 | U3 | partly | tablet | U4, core |
| F32 Wrong sidebar entry | P3 | U21 | yes | - | U23, core |
| F33 "Press Bookmark" | P3 | U21 | yes | yes | U23, core |
| F34 Headings | P3 | U21 | yes | no | U23, app |
| F35 Three verbs | P3 | U12 | yes | yes | U19, core |
| F36 Notice over the page | P3 | U17 | yes | yes | U19, U20, app |
| F37 End of a book | P2 | U12 | yes | yes | U19, core |
| F38 No scrolling | P2 | U16 | yes | yes | U19, U20 |
| F39 Inverted photos | P2 | U9 | issues | yes | U10, core |
| F40 Text on a phone | P2 | U15 | double click | yes | U19, core |
| F41 Nothing enlarged | P2 | U14 | yes | yes | U19, U20, engine |
| F42 No hyphenation | P2 | U13 | yes, may have no effect | yes | U13, engine |
| F43 Double click | P3 | U13 | yes | mouse only | U13, engine |
| F44 Search selected words | P3 | U11 | yes | yes | U19, U20, app |
| F45 Marks cannot leave | P3 | U17 | yes | yes | U19, core |
| F46 One face | P3 | U18 | yes | yes | U19, U20 |
| F47 No Continue on a title | P3 | U12 | yes | yes | U19, core |
| F48 Blank search | P3 | U11 | yes | yes | U19, core |
| F49 No samples of paper | P3 | U9 | yes | has them | U10, app |
| F50 Newest issue | P3 | U12 | yes | yes | U19, core |
| F51 Sidebar on a phone sideways | P2 | U1 | no | bars take 27 % | U10, app |
| F52 Bookmark stored twice | P2 | U6 | yes | tablet, phone sideways | U7, core |
| F53 Slider of 4 px | P2 | U5 | no | no | - |
| F54 Bars leave a resting mouse | P2 | U8 | yes | mouse only | U10, app |
| F55 Ring at 2.72:1 | P2 | U21 | yes | yes | U23, app |
| F56 Tab always "Bånder" | P2 | U21 | window title | - | U23, app |
| F57 Small controls for touch | P3 | U22 | no rule | no | - |
| F58 Focus after a cancelled note | P3 | U21 | no | no | - |
| F59 Focus after leaving | P3 | U21 | no | no | - |
| F60 Every chapter a stop | P3 | U21 | no | its check asks for it | - |
| F61 Slider parts alike | P3 | U22 | yes | yes | U23, app |
| F62 Small controls around the reader | P3 | U22 | no rule | no | - |
| F63 Hint at 3.5:1 | P3 | U22 | no | no | - |

### Sources

- The critique of 1 January 2027: two separate assessments of the web app, one of the design and one with a detector and measurements, in a preview of `2336870cf`. Score 24 of 40.
- Page drawing: `src/Transcode/Infrastructure/PagePicture/PagePictureExecutor.php` (requested page first), `src/Transcode/Infrastructure/Doctrine/PagePictureBatches.php` (`pending()`, `WAITED_FOR`), `src/Transcode/Infrastructure/PagePicture/BatchWait.php`, and the section Page Pictures in `docs-book/part-2-developer-guide/contexts/transcode.md` with the times of 29 December 2026.
- Engine: `ui/book-view/src/{book-view,pages-flow,hands,look,fitting}.ts` and `docs-book/part-2-developer-guide/development/book-view.md`.
- The form of the View panel: `BookViewSheet` in `ui/android/app/src/main/kotlin/app/baander/books/BookParts.kt`, with its recorded pictures `BooksReaderView-*`.
- The earlier plan of the reader's marks and views: `git show 405429acf:docs/plans/2026-12-30-2130-feat-reader-marks-and-views-plan.md`.
