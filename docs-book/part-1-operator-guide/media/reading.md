# Reading

A reading library is a folder of PDF magazines, newspapers and other documents. Bånder sorts the files into titles and issues by their names, and members read them in the apps under **Reading**, which appears once they can open such a library. The page a member stopped at follows them from device to device. Bånder never writes to the folder.

## Set up a library

Create a library of the type `publication` and scan it, on the admin library page or in the host shell with the `dc` function from [Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:library:create 'Magazines' /media/magazines publication
dc exec web php bin/console app:library:scan magazines
```

The scan finds every `.pdf` file below the folder, in subfolders too. The import that follows reads the pages, the text and the cover of each file, which takes seconds for a large one, so the issues of a full folder appear one batch after another. Members other than administrators see the library once you [grant them access](../commands/app-library-member-grant.md).

## File names

The title and the issue come from the file name; folders do not matter. A name starts with the title and ends with what names the issue. Dots, spaces, underscores and hyphens may separate the words.

| Part | Examples | Understood as |
|------|----------|---------------|
| Day | `Sample Weekly 2026-12-17.pdf`, `Sample.Weekly.17.12.2026.pdf`, `Sample Weekly 17 December 2026.pdf`, `Sample Weekly December 17, 2026.pdf` | 17 December 2026 |
| Month | `Sample.Monthly.January.2027.pdf` | January 2027 |
| Week | `Sample.Weekly.Week.52.2026.pdf`, `Sample Weekly KW52 2026.pdf`, `Sample Weekly 2026-W52.pdf` | Week 52 of 2026 |
| Number | `Sample Comics #1281.pdf`, `Sample.Monthly.Nr.3.2026.pdf` | No. 1281, and no. 3 of 2026 |

- **Languages:** month names and the words for week and number are read in Danish, English, German, Norwegian and Swedish.
- **Several parts:** a name may state more than one, such as a number and a date.
- **Double issues:** of a range, such as `Nr. 51-52`, the first counts.
- **Endings of releases:** what follows the issue, such as `DANiSH.WEB.PDF`, is dropped.
- **Spellings of a title:** case, accents and separators make no difference, and `ø` counts as `oe`, `å` as `aa`. `SAMPLE.WEEKLY` and `Sample Weekly` are one title.

A PDF without such a part, such as `Collected Essays.pdf`, becomes a title with one issue.

Issues are listed newest first. A week counts from its Monday and a month from its first day. A number between 13 and 53 with a year is taken for the week of that number; any other number follows the dated issues of its year, and a number without a year follows all dated issues.

## Copies of an issue

Two files of one title that have as many pages and the same cover are copies of one issue, whatever their names say about it. The issue takes the date, week and number from all of their names. Bånder knows a file by its contents, so an issue keeps its corrections and the members' pages when its file gets another name, also when another file takes the old one. The apps show the best copy that is there: a readable one first, then one with a text layer, then the larger file.

An issue keeps its place, its corrections and the members' pages when you rename, move or replace its file and scan again. When a file is gone, another copy takes over; an issue without any file disappears from the apps and returns with its file.

## The reader

An issue opens at the page where the member stopped. Arrow keys, the space bar, the buttons at the sides and a swipe turn pages. The player bar is away while an issue is open; a button in the reader's upper bar pauses what plays, and on Android the system's media controls do.

A panel beside the pages leads to any of them. On a narrow window and on a phone it covers the pages until one is chosen. It has three tabs:

- **Pages** shows a small picture of every page, with a sign on those that are bookmarked.
- **Bookmarks** lists the member's bookmarks and highlights in the issue.
- **Search** looks for words in the issue. The pages outline what it found.

After a jump to another page, **Back to page 12** leads to where the member was reading, and again to the place before that. Such a look at another page does not move the reading position until the member turns a page there. On the last page the reader offers the next issue of the title, and on the first page the issue before it.

The menu **View** has these choices. They count for all issues, and each device keeps its own:

| Choice | Values |
|--------|--------|
| Pages | Two where they fit, one page, two pages |
| Size | The whole page, or its width |
| Paper | As printed, warm, dimmed or inverted. Warm and dimmed tint the page. Inverted makes light paper dark, photos included |

With two pages the cover stands alone. **Shift pairs** moves the pairs by one page for an issue whose double pages do not fall together. Zoom reaches four times the size that fits.

In the web app and the desktop app `B` sets or removes a bookmark, `O` opens and closes the panel, Backspace leads back after a jump, and `F` switches full screen.

## Bookmarks

**Bookmark** in the upper bar marks the page whose number the page field shows, and removes the mark again. A bookmark can carry a note. Bookmarks belong to the member who set them: nobody else sees them, administrators included. A device that has the issue open shows a bookmark from another one at once.

The page **Bookmarks** under **Reading** lists the bookmarks of all issues, the last changed first, and finds them by the words of their notes. A note can be edited and a bookmark removed there too. Bookmarks of an issue that the member cannot open at the moment are kept and come back with it.

A bookmark belongs to a page number of the issue, not to a file, so it stays when the file gets another name or another copy takes over. When a file is replaced by one with other pages, the bookmarks keep their numbers. When an administrator joins two issues, the bookmarks of both stay; two on one page become one with both notes. Deleting an account deletes its bookmarks.

## Highlights

A member can mark a passage in yellow, green, blue or pink, write a note to it, or copy its text. Dragging the mouse over the words selects them; beside the words a drag moves an enlarged page as before. On a touch screen a long press selects a word, and two handles move the ends. With the keyboard, Enter puts a cursor on the first word in sight, the arrow keys move it, Shift with the arrow keys selects, and Enter leads to the bar with the colors.

A press on a highlight opens the same bar, to change its color or note or to remove it. A removed highlight can be brought back while the notice about it shows. Highlights stand among the bookmarks, beside the pages and on the page **Bookmarks**, which finds them by the words of the passage and of the note. What holds for bookmarks above holds for them too: they are the member's own, belong to the page and not to the file, and are never written into the PDF.

A highlight has at most 4,000 characters, and a member at most 2,000 bookmarks and highlights in one issue. A page that is only a picture has words to select once the server has [recognized](#scanned-pages) them.

Marks that another program has written into a PDF do not show in the reader. The downloaded original has them.

## Search

The search of the web app, the desktop app and the Android app finds titles and issues by name. A title is found by any words of it. An issue is found by its title together with its date, week or number, as in `sample weekly week 52`, `sample 17 december 2026` or `sample no. 3`. Months and the words for week and number are understood in the languages of the [file names](#file-names).

The field on the page **Reading** searches the pages themselves. It lists each page that holds all of the words, under its issue and with a line of its text; the page opens from there. The reader has the same search for the open issue.

- **Longer words:** a word of three or more letters also finds the words that begin with it, so `coffee` finds `coffeehouse`. Shorter words and numbers have to match as a whole.
- **Phrases:** words in quotation marks are found only where they stand next to each other, so `"rød grød"` does not find a page that has the two words apart. Each of them has to match as a whole. The end of a line between them does not matter.
- **Spellings:** `ø` counts as `oe`, `å` as `aa`, `ä` as `ae` and so on, as in titles.
- **Long lists:** the best 50 pages are listed. Another word narrows the search.
- **Scanned pages:** a page that is only a picture is found once the server has [recognized](#scanned-pages) its words. Until then the reader says that no words of such an issue can be searched so far.

Members find only issues of libraries they can open.

## Scanned pages

Some PDF files hold only a picture of each page, and some have single pages of that kind. Bånder reads the words of such pages with [Tesseract](https://github.com/tesseract-ocr/tesseract) and keeps them in its database, so that they can be searched, selected and highlighted like others. The file stays as it is. This needs no action: it starts after an import, looks for pages without text every hour, and works through the issues from the newest to the oldest.

- **Languages:** Danish, English, German, Norwegian and Swedish.
- **Accuracy:** on 47 magazine pages whose text is known, it found nine of ten words, and 96 percent of what it found was right. A search can therefore miss a word, or show a line with an odd one. Large letters over photos, and words that stand on their side or upside down, are read badly or not at all.
- **Load:** the server reads one page at a time, on one processor core and at the lowest priority. On a desktop computer a page took five seconds on average, and up to 18. A hundred scanned issues of 100 pages take most of a day. An import or another background job waits for one page at most.
- **Pages with text:** a page that has any words in the file keeps them and is not read again.

A page that takes longer than two minutes, or more memory than Bånder allows, is tried on three days and then left as it is. A server that cannot open PDF files safely recognizes nothing; see [Files that cannot be read](#files-that-cannot-be-read).

To switch it off, turn off **Recognize text on scanned pages** in the admin settings, or set `reading.recognize_text` with [app:settings:set](../commands/app-settings.md). Words that were recognized before stay. [app:reading:recognize](../commands/app-reading-recognize.md) shows how many issues wait, and starts a round also while the setting is off.

## Corrections

Administrators correct titles and issues in the web app, in the desktop app or at the console. A correction changes Bånder's catalog and not the file, and it stays when the library is scanned again or the file gets another name.

| Correction | Command |
|------------|---------|
| Rename a title | [app:reading:publication:rename](../commands/app-reading-publication-rename.md) |
| Set the date, week, number or year of an issue | [app:reading:issue:correct](../commands/app-reading-issue-correct.md) |
| Move an issue to another title of the library | [app:reading:issue:move](../commands/app-reading-issue-move.md) |
| Join two issues that are copies of one | [app:reading:issue:join](../commands/app-reading-issue-join.md) |
| Make a wrong copy an issue of its own | [app:reading:issue:separate](../commands/app-reading-issue-separate.md) |

[app:reading:list](../commands/app-reading-list.md) prints the public IDs that these commands take.

## The review list

The review list names the files that need a look. The web app and the desktop app show it to administrators, and [app:reading:review](../commands/app-reading-review.md) prints it.

- **The name does not say which issue it is.** Set the date, week or number. If the PDF has none, save its issue without any, or run `app:reading:issue:correct` with `--none`; the file then leaves the list.
- **The file cannot be read.** See below.

A file that you delete leaves the list with the next scan.

### Files that cannot be read

Such a file still appears as an issue, but without a cover and, except for `incomplete`, without pages. The review list gives the reason:

| Reason | Meaning | What to do |
|--------|---------|------------|
| `damaged` | The PDF is broken, or reading it takes more time, memory or pages than Bånder allows | Replace the file and scan the library |
| `encrypted` | The PDF opens only with a password | Replace it with a file that opens without one, and scan the library |
| `unsupported` | The server could not open PDF files safely when it imported the file | Fix the server, then scan with `--rescan` |
| `incomplete` | The pages can be read, but drawing the cover or reading the text took more time or memory than Bånder allows | Scan with `--rescan` to try again |

Bånder opens PDF files only in a separate process that the kernel keeps from other files, the network and new processes. On a server whose kernel cannot do that, every PDF is `unsupported`. After you moved to a server that can, or updated the kernel, read the files again:

```bash
dc exec web php bin/console app:library:scan magazines --rescan
```

A rescan reads the files that could not be read, or not fully, and leaves the others, the corrections and the members' pages as they are. A file that can be read now joins the issue it is a copy of.

## Reading positions

Each member has a page per issue. The newest report wins, whichever device sends it, also when a device was offline and reports later. The last page marks the issue as read, and a member can mark an issue as read or unread by hand. An issue that was opened and not finished is listed under **Continue Reading**. Deleting an account deletes its positions.

The page of a title lists its issues with the newest or the oldest first, and on request the unread ones alone. **Mark all as read** marks every unread issue of the title that the member can see. It asks first and says in how many of them the member loses their place. **Undo** in the notice makes the same issues unread again and brings the places back; once the notice is gone there is no way back.

A title can be a favorite. Favorites stand first on the start page of **Reading**; the page of all titles stays in the order of the names. They belong to the member, as the favorites of songs and movies do.
