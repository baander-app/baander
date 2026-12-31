---
title: EPUB books - Plan
type: feat
date: 2026-12-31
topic: epub-books
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
status: reviewed
---

# EPUB books - Plan

## Goal Capsule

- **Objective.** A member reads EPUB books in the web app, the desktop app and the Android app, in the design of their publisher: their place on every device, bookmarks, highlights with notes, search, and the text size they need.
- **Means.** The server checks a book at the import and rebuilds it from a list of what is allowed. One reading engine, written once, lays its chapters out in a browser view of each app.
- **Authority.** The owner decided on 2026-12-31: books keep the publisher's design, shown in a browser view, with a browser engine in the desktop app. Requirements win on product behavior. `AGENTS.md`, `ui/DESIGN.md` and `.agents/rules/` bind both. Nothing is written into a book or a media folder.
- **Execution profile.** Three phases that land one by one: server and web app, desktop app, Android app.

---

## Product Contract

### Problem Frame

The reading library takes PDF files and comics, whose pages are pictures. A book in the EPUB format has no pages: it is a small website in a ZIP archive, and its text flows into whatever space it gets. The owner's folder has none, so this plan is tried with free books.

### Words of this plan

- **Section:** a document of the book, by its number in the reading order of the package.
- **Chapter:** an entry of the book's contents. It begins at a place and ends where the next one begins, so a section can hold several chapters and a chapter several sections.
- **Place:** a section and a character in it.
- **Prepared form:** the files that the server writes from a book, and the only ones that a client gets.

### Requirements

**Library**

- R1. A new library type `book` takes `.epub` files. Title, authors, series with its number, language, year, publisher, description and cover come from the book itself, and from the file name where it says nothing.
- R2. Two files with the same text are one book. Files that name the same edition and differ in their text stay two, and the review list shows them to an administrator, who can join them.
- R3. A book that is protected against copying is listed with that reason and does not open. Fonts that are only scrambled, as the standard allows, are no protection and are restored. A damaged book says so. A missing picture or style makes no book damaged.
- R4. An administrator corrects title, authors, series and number, and the corrections stay through scans.

**Finding books**

- R5. The section Reading gets a page Books: what the member is reading first, then authors, series and all titles. The order can be title, author, or added last.
- R6. The general search finds a book by title, author and series. The search over all pages finds words inside of books, with the line and the chapter.

**Reading**

- R7. A book shows its publisher's fonts, colors, pictures and layout. It turns page by page, with two pages side by side where the window is wide, or scrolls through a chapter.
- R8. A member chooses the size of the text, also where the publisher sets sizes in pixels, wider margins and lines, the paper of the magazine reader (as printed, warm, dimmed, inverted), and "Simple text", which leaves the publisher's fonts and colors out. The device keeps the choice.
- R9. The contents lead to each chapter. The bar shows the chapter, the share of the book that is read, and about how many minutes are left in the chapter: 1,400 characters a minute, and 500 in Chinese, Japanese and Korean.
- R10. A member's place, bookmarks, highlights in four colors, notes and the way back after a jump work as in magazines, follow to every device, and stay at their words when the text size changes.
- R10a. The place is the first character in sight. After a jump it counts from the next turn or scroll. A book is read when the member reaches the part that it marks as its back matter, or else its last page, or marks it as read. A member can also love a book, find it under what to continue, see all marks in one list, and save the original file with the permission for downloads.
- R11. Links inside of a book jump. A link that the book marks as a note opens the note in a panel beside its number, with a way to go there; other links jump. A link to the web asks before it opens in the browser.
- R12. Books of right-to-left languages turn their way. Vertical Japanese text shows one page at a time, also in a wide window, and turns without movement. A book with a fixed layout, as picture books have, shows whole pages.
- R13. The text can be read by a screen reader, in its order and language, and every function has a key.

**Safety**

- R14. Nothing in a book runs code, opens another address or sees anything of the app or the account. A book that expands without end stops at a limit.

### Scope Boundaries

- Mobipocket, Kindle, FB2 and text files, and conversion between formats.
- Audio, video, forms, scripts and quizzes inside of books: their place shows the text that the book offers instead.
- Read aloud, dictionaries and translation.
- Reading without a connection, sending a book to an e-reader, and OPDS catalogs. Each needs a plan of its own.
- The TV modes.
- A library that mixes kinds. A folder belongs to one library, a `book` library takes `.epub` alone, and its scan says how many PDF files it left out.

---

## Planning Contract

### Key Technical Decisions

- **KTD1. The server prepares a book, and no app ever opens an EPUB file.** The confined program that unpacks comics lists and unpacks the archive, after a check that it is a ZIP. Reading and rebuilding run in a PHP child process with a limit on time and memory, because the memory of the XML library is outside of PHP's own limit and a hostile file can end the process. Its end means "damaged" for that book and touches nothing else.
  - Limits: 10,000 entries, 4 MiB for a text file and 64 MiB for all of them, 64 MiB for a picture or a font.
  - *Measured on 2026-12-31:* 4 MiB of `<b/>` takes 129 MiB outside of a limit of 128 MiB, and 4 MiB of `<b></b>` ends PHP's HTML parser without an exception.
- **KTD2. The import keeps facts, the first opening writes files.** The import stores the contents, the length of each section, the text for the search and the cover, and throws the prepared files away. The first opening prepares the whole book in the media worker, on the slot that draws pages, into a folder that is renamed into place at the end. Its name holds the library, the digest of the file and the version of the rules. Until it is there the answer is 503 with `Retry-After`, as for page pictures, and the app shows cover and title. The cache has a limit and loses the books first that were read longest ago.
- **KTD3. A section is built anew from allowed nodes.** The server never cleans in place: it copies what a list allows into a new document, writes that as XML and serves it as `application/xhtml+xml`, so no browser repairs it in its own way.
  - Elements and attributes have lists for XHTML, SVG and MathML. `id`, `lang`, `dir`, `role` and `epub:type` stay. Scripts, event attributes, forms, frames, embedded objects, processing instructions, document types, unknown namespaces and animated addresses do not.
  - Named entities become characters before the parsing. A file that is no well-formed XML is read by the HTML parser. The encoding comes from the byte order mark, then the XML declaration, then UTF-8.
  - Styles go through a tokenizer after CSS Syntax 3 and are written anew from its tokens. An address survives only as a `url` token that names a file of the book. `@import` is replaced by the sheet it names; `image-set()`, `src()` and typed `attr()` are left out. *Measured:* escaped names such as `\75\72l(…)`, `image-set()` and SVG's `<set>` fetch in browsers and pass a search for `url(`.
  - Sizes of type and line height in absolute units become `rem`, names with the prefix `-epub-` the standard ones, page breaks column breaks, and viewport units shares of the variables `--book-width` and `--book-height`, which the engine sets.
  - A link out of the book keeps its address in `data-outside` and has no `href`.
- **KTD4. The prepared form** is a folder with `<section>.xhtml`, `s/<number>.css` and `r/<number>.<extension>`. All addresses in it are relative. Contents, sections with their length and layout, direction and language come from the API and not from the folder.
- **KTD5. Two walls stand behind the list.** Every file is sent with `default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin`, and stands in a frame with `sandbox="allow-same-origin"`. Neither allows scripts.
  - *Measured on 2026-12-31* with a section full of scripts, event attributes and outside addresses: nothing ran and nothing was fetched in Chromium, Firefox and WebKit. WebKit hands the page around such a frame no clicks or keys, so the engine puts a transparent layer over the frame, which takes them in all three.
- **KTD6. How the files reach the view.**
  - *Web:* from `/api/books/files/{book}/{revision}/…`, with a cookie that the server sets when a member who may read the book opens it: signed, for the files of this one book by its `Path`, `HttpOnly`, `SameSite=Strict`, and valid as long as the signed delivery address of a video. It is a bearer capability like that one, and it stands in no address, so no log of the app or of a proxy holds it. A relative address in a style sheet would lose a query, and a frame cannot send a token. The files get `X-Frame-Options: SAMEORIGIN`. *Measured* in Chromium, Firefox and WebKit: sections, styles, pictures and fonts in the sandboxed frame carry the cookie, and it opens no other book. `blob:` addresses were tried and are out: the frame inherits the policy of the app instead of KTD5's, outside pictures were fetched, and WebKit refuses the frame.
  - *Desktop:* through the scheme `baander-book:`, which answers from the client core, which fetches the files with the member's token.
  - *Android:* through an `https` address of its own that `shouldInterceptRequest` answers and that never reaches the network. With a scheme of its own the WebView refuses styles, pictures and fonts.
  - Every other request of the view is refused.
- **KTD7. A place counts characters by one rule.** Taken are the text nodes below `body` in document order, without the contents of `rt` and `rp`. A run of U+0009, U+000A, U+000C, U+000D and U+0020 counts as one, also across nodes and inside `pre`, and as none at the start of `body`. Each `img`, outermost `svg` and outermost `math` counts as one, and what is in it as none. Every other code point counts as one, without normalization. `\s` is never used, since PHP and JavaScript mean different characters by it. A place stands before a character, and a passage is `[start, end)`.
  - *Measured* without the rule for pictures: equal counts in PHP, Chromium and Firefox for the 33 sections of a book and a difficult sample.
  - A stored place also keeps up to 32 characters before and after it, and a highlight its text. When the file or the version of the rules changes, the server finds the places again by these words and keeps the old number where it finds nothing.
- **KTD8. One engine for three apps.** `ui/book-view`, a TypeScript package without dependencies, shows a section, splits it into pages with CSS columns, finds the page of a place and the place of a point, selects whole words, and draws the selection, its handles and the marks. It lays out the next and the previous section ahead. The web app uses it directly. The desktop and Android apps load it as one page in their browser view. All three speak to it by the same messages. It holds no network access, no account and no rules about reading: those stay in the web app and in the client core. It supports Chromium 133, which the Android image of CI has, and later.
  - It sets the root's size, columns, overflow, margins and position inline with `important`. The browser's own selection is off.
  - A pair of pages with a fixed layout is two frames. A section ends its spread. A section on its way shows a blank sheet, and a failed one says so with Retry.
  - *Measured on this computer:* 300,000 characters were laid out in 19 to 48 ms, so long sections are not split.
  - *Not chosen:* `foliate-js`, which does most of this under the MIT license. It calls itself unstable, has no releases, reads EPUB files in the browser and leaves the safety to its user.
- **KTD9. Browser views.** The web app uses a frame, Android the system's WebView. The desktop app uses Qt WebEngine, about 305 MB on this computer, in a shared module of its own that the app loads with the first book. The app itself does not link the engine, because the desktop and the TV mode are one program and the TV package must not require it. On Linux the module is a package of its own; where it is missing, a book says how to install it. On macOS and Windows it is part of the bundle.
  - *Measured:* 0.4 to 0.5 s for the first book, nothing of the engine in memory before it, about 150 MB after it without the engine's own processes.
- **KTD10. Books are a context of their own**, `App\Books`, with `Book`, its authors and series after the pattern of the audiobooks, `BookFile`, and the member's place and marks. Library scans for it, Transcode unpacks and prepares, Media keeps the covers. To Shared move the colors and the text rules of marks, the search terms and the builder of the PGroonga query, the check of given names, and the key that folds the spellings of a name, which exists twice today. The rule of the newest position stays with each context.
- **KTD11. The text for the search** lies in rows that end at a paragraph and repeat the last 200 characters of the row before, so that a phrase and a word stay whole. The search over all books answers books with their number of finds and the best three. The finds in one book come from the text of its sections and carry their places.
- **KTD12. Joins.** Files with the same text in the same order are one book, however they divide it. The identifier in a book joins nothing: the standard asks publishers to keep it for corrected texts. An administrator's join and separation stay.
### API

New, under `/api/books`: the list, authors, series, one book with its contents and sections, the opening of its files, the place, the finished mark, marks, what to continue, all marks of a member, search, and the original file under the permission for downloads. Books can be loved. Every member route goes through the read scope of the libraries and `ScopeRouteMap`. For administrators: corrections, joining, separating, review. The console gets the same. The library type `book` appears wherever types are listed.

### Locks

The import and the administrator's changes hold the library's lock and an advisory lock of the books of that library, as the reading library does. A member's place and marks lock the account `FOR SHARE`, then the book `FOR KEY SHARE`, then the place, then the mark. The account deletion, a join and a removal take places and then marks in the order of the books. Each pair with an account deletion gets a race test.
### Risks

- Publishers' styles are wild: rules for fixed widths, for the whole page or for one e-reader. The engine overrides what breaks pages (heights, columns, positions of the root), tried on a wide set of free books. A book that still breaks has "Simple text".
- CSS columns differ between browser engines, and phones are slower. The trial of U3 measures a section of 300,000 characters on Android before the form is fixed.
- An open fault of Qt, QTBUG-125144, may silence screen readers while a browser view has the focus. The desktop app is tried with Orca at the start of phase 2.
- Qt WebEngine is a second browser to keep current. On Linux the distribution does that. A release for macOS has to follow Qt's security fixes, and one for Windows those of the MSYS2 port, because Qt's own does not build with that compiler. The view shows prepared files alone, which narrows what a fault can reach.

### Implementation Units

| Unit | Holds | Phase | Requirements |
|------|-------|-------|--------------|
| U1 | The reader of EPUB archives: package, contents (`nav`, NCX, or headings), facts, series (`belongs-to-collection`, `calibre:series`), protection and scrambled fonts; the rebuilding of sections and styles; the count of characters; the child process, the prepared form and its cache | 1 | R1, R3, R12, R14 |
| U2 | The context Books: scan, import, joins, authors, series, corrections, search, places, marks, loves, API, console, manuals | 1 | R1 to R6, R10, R10a |
| U3 | First the section Books of `ui/DESIGN.md` and a trial of one sample section in the web app, in Qt WebEngine and in an Android WebView. Then `ui/book-view`: pages, scrolling, places, selection, marks, links, notes, sizes, papers, fixed layout, directions; its tests in three browser engines | 1 | R7 to R14 |
| U4 | The web app: the page Books, authors, series, a book, the reader, corrections | 1 | R4 to R13 |
| U5 | The client core: lists, places, marks, contents, search, the messages of the engine; the desktop app with its module for books. On macOS the engine's process is signed with Qt's entitlements. The tests run as an ordinary user, with one system font | 2 | R5 to R13 |
| U6 | The Android app with its WebView, whose own text zoom is off: the first size follows the system's | 3 | R5 to R13 |
| U7 | Vocabulary, website, roadmap and a trial with free books in each phase | 1 to 3 | all |

U1, U2 and U3 run side by side: U3 needs only the prepared form of KTD3 and KTD4 and begins with written samples, and U2 begins with the names that U1 publishes in Transcode's document contract.

**`ui/DESIGN.md`, section Books.** The rules of the magazine reader name pages by their numbers, which flowing text does not have. The section settles: the tabs Contents, Bookmarks and Search; a slider over the whole book in shares; names of marks by chapter and share; a bookmark at the first character of the page, whose ribbon stands while that character is in sight, and the key `B`, which removes all bookmarks in sight; one page below 900 px; scrolling; the panel of a note; the inverted paper, which leaves pictures alone.

**Places that take the new type silently and do the wrong thing:** `MissingFileReconciliation::isTitle()` answers false for `.epub`, which switches off the guard against a disconnected drive; `SegmentFileResolver::NON_VIDEO_DIRECTORIES` has to name the new folder; `DocumentFormat::ofExtension()` must not learn `epub`, or the scan of a reading library takes books for comics; `deploy/compose/install.sh` refuses the type.
### Verification

- **U1.** At least 60 free books of Project Gutenberg, Standard Ebooks and the EPUB test suite of the W3C, in several languages, with footnotes, tables, SVG, embedded fonts, fixed layout and vertical text. Hostile books: scripts in every place that can hold one, outside addresses in styles, entities, names with `../`, archives that expand without end. No prepared file may hold anything off the list, and a browser that opens it without any policy fetches nothing.
- **U2.** As for the reading library: import, copies, corrections through scans, access by library, races with an account deletion, a search measured with 1,000,000 rows, the complete backend run.
- **U3.** The same place gives the same words at three sizes in Chromium, Firefox and WebKit, and the same count in PHP. Turning, two pages, marks over a page break, links, footnotes, keys, a section of 300,000 characters within a second, a link and a note with a screen reader.
- **U4 to U6.** Reader tests as for magazines, screenshots in light and dark, and a trial by hand with ten books in each app, on Android with an emulator.

---

## Open Questions

None for the owner. The look of the books and the browser engine are decided.
