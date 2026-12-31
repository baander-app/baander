# Magazines page claim sources

This ledger covers `reading.php`. `RD` stands for the operator guide's page
[Reading](../../../docs-book/part-1-operator-guide/media/reading.md).

| Page copy | Source and corroboration |
| --- | --- |
| Name, summary, headline and lead: PDF files and comics sorted into titles and issues; reading on from the same page on another device | `RD`, opening, "File names" and "Reading positions"; [README](../../../README.md), "Read magazines and newspapers" |
| Opening observation that magazines pile up | Reader framing; no claim about application behavior |
| Title and issue from the file name; date, month, week or number; five languages | `RD`, "File names" |
| Two files of one issue become one entry, and the better copy opens | `RD`, "Copies of an issue" |
| Comics: CBZ, CBR, CB7 and CBT; series, number and story from the file name or `ComicInfo.xml`; reading from right to left, stated by the file or set for a title | `RD`, "Comics"; [design contract](../../DESIGN.md), "Right to left" |
| EPUB books have a library of their own | The operator guide's page [Books](../../../docs-book/part-1-operator-guide/media/books.md), "Set up a library" |
| Continue Reading; the last page marks an issue as read; marking by hand | `RD`, "Reading positions" |
| Bookmarks with a note, listed beside the pages and for all issues; the overview of all pages; "Back to page 12" | `RD`, "Bookmarks" and "The reader" |
| Search over the pages of all issues; each result shows its line and opens the page | `RD`, "Search" |
| Scanned pages: words read off the picture in five languages, one page after another in the background | `RD`, "Scanned pages"; [`PopplerDocument`](../../../src/Transcode/Infrastructure/Pdf/PopplerDocument.php), `LANGUAGES` |
| One page or two, page or width, zoom up to four times, paper as printed, warm, dimmed or inverted, kept on each device | `RD`, "The reader"; [design contract](../../DESIGN.md), "Reader" |
| Guide: library type, scan in batches, access, turning pages, corrections | `RD`, "Set up a library" and "Corrections"; [app:library:member:grant](../../../docs-book/part-1-operator-guide/commands/app-library-member-grant.md) |
| Limits: no words of comics; about one word in ten missed on scanned pages, and none read that stand on their side; no reader in the TV mode and on Android TV; files stay closed on a server that cannot confine the programs for documents | `RD`, "Comics", "Scanned pages" and "Files that cannot be read"; [Native Client](../../../docs-book/part-2-developer-guide/development/native-client.md), "What the two modes offer" |
| Pictures: pages of magazines from a private library, shown with permission | The owner, 2026-12-30 |

"About one word in ten" is 100 − 91.3 percent of the words found on 47 pages ([Recognized Words](../../../docs-book/part-2-developer-guide/contexts/transcode.md#recognized-words)), rounded up. "Up to four times" is the zoom limit of 400 %.
