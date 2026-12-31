# Books page claim sources

This ledger covers `books.php`. `BK` stands for the operator guide's page
[Books](../../../docs-book/part-1-operator-guide/media/books.md), and `DC` for the section
"Books" of the [design contract](../../DESIGN.md).

| Page copy | Source and corroboration |
| --- | --- |
| Opening observation that no page is the same on a smaller screen with larger text | Reader framing; `DC` says the same of the application: "the number of pages changes with the size of the text" |
| Name, summary, headline and lead: EPUB books in the design of their publisher; the place is kept at the words and follows to another device | [README](../../../README.md), "Read books"; `BK`, opening and "Reading, marks and search", "Places" |
| In the browser, in the desktop app and in the Android app for phones and tablets | [README](../../../README.md), "Read books"; [PRODUCT](../../../PRODUCT.md), "Capabilities and Constraints"; `BK`, opening, "in the apps" |
| The Android app has no release yet | [Connecting a phone or TV](../../../docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md), "The Android app" |
| Title, authors and series from the book, then the file name | `BK`, "Where the details come from" |
| Two copies are one entry; place and marks stay after a file was moved or renamed and the library scanned | `BK`, "Files of one book" |
| Continue Reading, with the share that is read | [Books context](../../../docs-book/part-2-developer-guide/contexts/books.md), `GET /api/user/continue-reading/books`; [`BookShelvesPage`](../../web/src/features/books/pages/BookShelvesPage.tsx) and [`BookCard`](../../web/src/features/books/components/BookCard.tsx) |
| Fonts, pictures and colors of the publisher; text size, margins, lines, pages or scrolling, warm, dimmed or inverted paper, Simple text | [README](../../../README.md), "Read books"; `DC`, the table of the menu View and the list below it |
| "As large as you like" | [README](../../../README.md), "Read books", in these words; `DC` has the sizes up to 300 %. The limit about books with a fixed layout is on the page |
| No program in a book runs, and a book loads nothing from the internet | [README](../../../README.md), "Read books"; [Books context](../../../docs-book/part-2-developer-guide/contexts/books.md), "Prepared files"; [The Engine for Books](../../../docs-book/part-2-developer-guide/development/book-view.md), "Two walls around a section" |
| Bookmarks with one press; highlights in four colors; a note on either; both stay at their words; nobody else sees them | `BK`, "Reading, marks and search", "Marks"; [README](../../../README.md), "Read books"; `DC`, "Bookmarks stand at words and not at pages" |
| Search in one book and in all; accents make no difference; words in Japanese | `BK`, "Reading, marks and search", "Search" |
| Books from right to left with the arrow keys, swipes and the slider | `DC`, "Books of right-to-left languages follow", and "Right to left" above it |
| Vertical Japanese with the reading aids beside the characters | [The Engine for Books](../../../docs-book/part-2-developer-guide/development/book-view.md), "From a file to pages"; `DC`, "Words are selected" and "Vertical text shows one page at a time" |
| Guide: library type, folders below, access, corrections | `BK`, "Set up a library" and "Corrections"; [app:library:member:grant](../../../docs-book/part-1-operator-guide/commands/app-library-member-grant.md) |
| Guide: turning pages | `DC`, opening, which takes over "Reader" from the magazines |
| Limits: copy protection; a folder of their own; books laid out page by page; a server that cannot confine the program | `BK`, "The review list" and "Set up a library"; `DC`, "A book with a fixed layout" |
| Limits: no reader in the TV mode and on Android TV | [PRODUCT](../../../PRODUCT.md), "Capabilities and Constraints"; [Native Client](../../../docs-book/part-2-developer-guide/development/native-client.md), "What the two modes offer" |
| Limits: not tried on a real phone, in Safari on a Mac and in the desktop app on macOS and Windows | [ROADMAP](../../../ROADMAP.md), "EPUB books" |

## The books in the pictures

`FREE_BOOKS` in [`checks.mjs`](../scripts/capture/checks.mjs) has the address of each file.

| Picture | Shows | Rights |
| --- | --- | --- |
| `books-window`, `books-marks` | The Adventures of Sherlock Holmes, Arthur Conan Doyle (1859–1930), edition of [Standard Ebooks](https://standardebooks.org/ebooks/arthur-conan-doyle/the-adventures-of-sherlock-holmes) | The file: text and cover in the public domain in the United States |
| `books-view` | Flatland, Edwin A. Abbott (1838–1926), edition of [Standard Ebooks](https://standardebooks.org/ebooks/edwin-a-abbott/flatland) | The same |
| `books-vertical` | 草枕 (Kusamakura), Natsume Sōseki (1867–1916), text of [Aozora Bunko](http://www.aozora.gr.jp/cards/000148/card776.html), edition of the [EPUB 3 samples of the IDPF](https://github.com/IDPF/epub3-samples) | The text is in the public domain. The samples have the license [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/), which the caption names |
| `books-shelf` | Covers. Sherlock Holmes: Music, Thomas Eakins, 1904. Flatland: Rotterdam, Edward Wadsworth, 1914. War and Peace: 1807, Friedland, Ernest Meissonier. The colophons of the files name them | The files: public domain in the United States |
| `books-shelf` | Covers of the files from Project Gutenberg: Pride and Prejudice ([1342](https://www.gutenberg.org/ebooks/1342)), Frankenstein ([84](https://www.gutenberg.org/ebooks/84)), Ved Vejen ([13175](https://www.gutenberg.org/ebooks/13175)), The Gold Horns ([29124](https://www.gutenberg.org/ebooks/29124)), Le Fantôme de l'Opéra ([62215](https://www.gutenberg.org/ebooks/62215)) | The files: "Public domain in the USA". The file of Le Fantôme de l'Opéra does not name the painter of its cover |
