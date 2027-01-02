# Reading

A reading library is a folder of PDF magazines, newspapers and other documents, and of comics. Bånder sorts the files into titles and issues by their names, and members read them in the apps under **Reading**, which appears once they can open such a library. The page a member stopped at follows them from device to device. Bånder never writes to the folder.

## Set up a library

Create a library of the type `publication` and scan it, on the admin library page or in the host shell with the `dc` function from [Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:library:create 'Magazines' /media/magazines publication
dc exec web php bin/console app:library:scan magazines
```

The scan finds every `.pdf`, `.cbz`, `.cbr`, `.cb7` and `.cbt` file below the folder, in subfolders too. The last four are [comics](#comics). A file whose contents are not what its name says, such as a PDF that is named `.cbz`, is left out, and the server's log names it.

The import that follows reads the pages, the text and the cover of each file, which takes seconds for a large one, so the issues of a full folder appear one batch after another. Members other than administrators see the library once you [grant them access](../commands/app-library-member-grant.md).

## File names

The title and the issue of a PDF come from the file name; folders do not matter. [Comics](#comics) have rules of their own. A name starts with the title and ends with what names the issue. Dots, spaces, underscores and hyphens may separate the words.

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

The issues of a magazine are listed newest first. A week counts from its Monday and a month from its first day. A number between 13 and 53 with a year is taken for the week of that number; any other number follows the dated issues of its year, and a number without a year follows all dated issues.

## Comics

A comic is an archive with a picture for each page. The four extensions stand for ZIP, RAR, 7-Zip and TAR, but any of these may be behind any of them, because many `.cbr` files are ZIP archives. The pages are the pictures of the archive in the order of their names, with the numbers in them compared as numbers. JPEG, PNG, WebP, GIF, AVIF, BMP, TIFF and JPEG XL pictures are read.

A comic opens in the same reader and has the same reading positions, bookmarks and favorites as a magazine. It has no words: its pages cannot be searched, nothing on them can be selected, and the server does not [recognize](#scanned-pages) what is in the speech bubbles.

### Names of comics

| Part | Examples | Understood as |
|------|----------|---------------|
| Number and year | `Sample Tales 012 (2019).cbz`, `Sample.Tales.012.2019.cbz` | No. 12 of *Sample Tales*, 2019 |
| Weekly | `Rasmus Rap 1995 uge 35.cbz`, `Rasmus Rap nr. 35 1995.cbz` | No. 35 of *Rasmus Rap*, 1995 |
| Date without a number | `Sample Tales Maj 2019.cbz`, `Sample Tales 12.05.2019.cbz` | May 2019, and 12 May 2019 |
| Number and story | `Sofus 05 - Den blå lygte.cbz`, `Sofus - 05 - Den blå lygte.cbz`, `Sofus T05 - Den blå lygte.cbz` | No. 5 of *Sofus*, "Den blå lygte" |
| Volume | `Sample Tales v01.cbz`, `Sample Tales bind 1.cbz` | No. 1 of *Sample Tales* |
| Volume and number | `Sample Tales v2 012.cbz` | No. 12 of *Sample Tales, Vol. 2* |
| First year and number | `Sample Tales (2016) 012.cbz` | No. 12 of *Sample Tales (2016)* |
| Chapter | `Sample Tales v03 c021.cbz`, `Sample Tales - Chapter 21.cbz` | No. 21 of *Sample Tales* |
| Number and folder | `Sample Tales/012 (of 24).cbz` | No. 12 of *Sample Tales* |

- **Folders:** a file that starts with its number takes the title from the folder it lies in, but not from the folder of the library itself. A folder that is named after a volume or a year, such as `Sample Tales/Vol. 2`, lies in that of the title.
- **Volumes:** without a number the volume is the number. Beside one it belongs to the title, since a second volume counts from 1 again. The first volume adds nothing, and four digits are the year in which the series began. The volume of a chapter or of a manga is left out of the title, because those numbers count on through all volumes.
- **Numbers that are not whole:** `12.5` and `1A` stand in front of the story, as in "12.5 The Return".
- **Remarks:** what else stands in brackets, such as `(Digital)` or the name of a group, is dropped. A number in brackets counts when the name has no other, as in `Sample Tales (001).cbz`.

Many comics hold a file `ComicInfo.xml` that a tagging program has written into them. What it says of the series, the number, the volume, the story, the date and the reading direction wins over the name of the file, each by itself. This also holds after you rename the file, and for an issue with several files: what one of them says wins over the names of all. A comic that you tag later moves with the next scan to the title that the tag names, and an issue with several files once all of them name that title. Bånder reads the file and never writes into it.

The first issue of a comic stands on top. Issues are ordered by their number within their year, and by their date only without a number.

### Right to left

A title is read from right to left once one of its comics says so in its `ComicInfo.xml`. The next page then comes from the left, and of two pages the first stands at the right. The buttons, the keys, swipes, the slider and the small pictures follow. Another comic of the title that says nothing does not turn it back.

An administrator sets the direction of a title for everybody, see [Corrections](#corrections). A member can choose another one in the menu **View** of the reader; it counts for that title on that device.

## Copies of an issue

Two files of one title that have as many pages and the same cover are copies of one issue, whatever their names say about it. Two comics stay apart when their numbers differ, when their years are more than one apart, or, without equal numbers, when their years or the names of their stories differ, because the chapters of a series often begin with the same page. A comic and a PDF are never copies of one issue. The issue takes the date, week, number and story from all of its files. Bånder knows a file by its contents, so an issue keeps its corrections and the members' pages when its file gets another name, also when another file takes the old one. The apps show the best copy that is there: a readable one first, then one with a text layer, then the larger file.

An issue keeps its place, its corrections and the members' pages when you rename, move or replace its file and scan again. When a file is gone, another copy takes over; an issue without any file disappears from the apps and returns with its file.

## The reader

An issue opens at the page where the member stopped. Arrow keys, the space bar, the mouse wheel, the buttons at the sides, a swipe and a tap at the left or right edge turn pages. The bars above and below go away after three seconds, and come back with a movement of the mouse or a tap in the middle. On a phone and in a low window the reader takes the whole window. The player bar is away while an issue is open; a button in the reader's upper bar pauses what plays, and on Android the system's media controls do.

A panel beside the pages leads to any of them. On a narrow window and on a phone it covers the pages until one is chosen. It has three tabs:

- **Pages** shows a small picture of every page, with a sign on those that are bookmarked.
- **Bookmarks** lists the member's bookmarks and highlights in the issue. **Copy all** puts them into the clipboard as one text.
- **Search** looks for words in the issue. The pages outline what it found, and two arrows in the lower bar lead from find to find.

After a jump to another page, **Back to page 12** leads to where the member was reading, and again to the place before that. Such a look at another page does not move the reading position until the member turns a page there. On the last page the reader offers the next issue of the title, and on the first page the issue before it.

A double click or a double tap on a column of text makes the column as wide as the window, and the next one shows the whole page again. Zoom reaches four times the size that fits.

The menu **View** has these choices. They count for all issues, and each device keeps its own:

| Choice | Values |
|--------|--------|
| Pages | Two where they fit, one page, two pages, or scrolling from one page to the next |
| Read as text | The words of the page without its layout, in a size of their own |
| Size | The whole page, or its width |
| Paper | As printed, warm, dimmed or inverted. Warm and dimmed tint the page. Inverted makes light paper dark, photos included |

With two pages the cover stands alone. **Move pairs by one page** is there for an issue whose double pages do not fall together. The menu also has the reading direction for a comic, and for any title that is read from [right to left](#right-to-left).

In the web app and the desktop app `B` sets or removes a bookmark, `O` opens and closes the panel, Ctrl+F searches the issue, F3 leads to the next find, Backspace leads back after a jump, and `F` switches full screen. `?` shows all keys.

## Bookmarks

**Bookmark** in the upper bar marks the open page, and removes the mark again. Of two pages it marks the first one, or the one that a jump led to; each page has a bookmark at its own corner as well. A bookmark can carry a note, which a new one offers for a few seconds; the bookmark then shows lines of writing, and a press on it opens the note. Bookmarks belong to the member who set them: nobody else sees them, administrators included. A device that has the issue open shows a bookmark from another one at once.

The page **Bookmarks** under **Reading** lists the bookmarks of all issues, the last changed first, and finds them by the words of their notes. A note can be edited and a bookmark removed there too. Bookmarks of an issue that the member cannot open at the moment are kept and come back with it.

A bookmark belongs to a page number of the issue, not to a file, so it stays when the file gets another name or another copy takes over. When a file is replaced by one with other pages, the bookmarks keep their numbers. When an administrator joins two issues, the bookmarks of both stay; two on one page become one with both notes. Deleting an account deletes its bookmarks.

## Highlights

A member can mark a passage in yellow, green, blue or pink, write a note to it, or copy its text. Dragging the mouse over the words selects them; beside the words a drag moves an enlarged page as before. On a touch screen a long press selects a word, and two handles move the ends. With the keyboard, Enter puts a cursor on the first word in sight, the arrow keys move it, Shift with the arrow keys selects, and Enter leads to the bar with the colors.

A press on a highlight opens the same bar, to change its color or note or to remove it. A removed highlight can be brought back while the notice about it shows. Highlights stand among the bookmarks, beside the pages and on the page **Bookmarks**, which finds them by the words of the passage and of the note. What holds for bookmarks above holds for them too: they are the member's own, belong to the page and not to the file, and are never written into the PDF.

A highlight has at most 4,000 characters, and a member at most 2,000 bookmarks and highlights in one issue. A page that is only a picture has words to select once the server has [recognized](#scanned-pages) them.

Marks that another program has written into a PDF do not show in the reader. The downloaded original has them.

## Search

The search of the web app, the desktop app and the Android app finds titles and issues by name. A title is found by any words of it. An issue is found by its title together with its date, week or number, as in `sample weekly week 52`, `sample 17 december 2026` or `sample no. 3`, and a comic also by the words of its story. Months and the words for week and number are understood in the languages of the [file names](#file-names).

The field on the page **Reading** searches the pages themselves. It lists each page that holds all of the words, under its issue and with a line of its text; the page opens from there. The reader has the same search for the open issue.

- **Longer words:** a word of three or more letters also finds the words that begin with it, so `coffee` finds `coffeehouse`. Shorter words and numbers have to match as a whole.
- **Phrases:** words in quotation marks are found only where they stand next to each other, so `"rød grød"` does not find a page that has the two words apart. Each of them has to match as a whole. The end of a line between them does not matter.
- **Spellings:** `ø` counts as `oe`, `å` as `aa`, `ä` as `ae` and so on, as in titles. Accents make no difference, so `cafe` finds `café`.
- **Scripts without spaces:** in a text of Japanese or Thai, for example, a word is found anywhere.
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

## Languages

A screen reader needs the language of a page to read it aloud. Bånder finds the language of a title in the words of up to 60 pages of its newest issues, and the web app announces the pages and the finds of a search in it. This needs no action: the search starts after an import, after scanned pages were recognized, and every hour, also while the recognition is switched off.

- **Found by their words:** Danish, Dutch, English, Finnish, French, German, Italian, Norwegian, Polish, Portuguese, Russian, Spanish and Swedish.
- **Found by their letters:** Greek, Hebrew, Japanese, Korean and Thai.
- **No clear answer:** a title with few words, or with as much text in one language as in another, has no language. It is looked at again when an issue comes or more of its pages are recognized.
- **Other languages:** a magazine in a language that is not in these lists usually gets none. Five are taken for a neighbour: Afrikaans for Dutch, Bulgarian and Macedonian for Russian, Catalan for Spanish and Galician for Portuguese. Set the language of such a title by hand.

A comic has no words on its pages and gets no language. Books have the language that their files name.

Administrators set the language with **Correct title** in the web app or with [app:reading:publication:rename](../commands/app-reading-publication-rename.md), also one that Bånder cannot find. No scan changes it then. **Let the server find it** gives the title back, and the server reads its pages again.

## Corrections

Administrators correct titles and issues in the web app, in the desktop app or at the console. A correction changes Bånder's catalog and not the file, and it stays when the library is scanned again or the file gets another name.

| Correction | Command |
|------------|---------|
| Rename a title, or set the direction it is read in or its language | [app:reading:publication:rename](../commands/app-reading-publication-rename.md) |
| Set the date, week, number, year or story of an issue | [app:reading:issue:correct](../commands/app-reading-issue-correct.md) |
| Move an issue to another title of the library | [app:reading:issue:move](../commands/app-reading-issue-move.md) |
| Join two issues that are copies of one | [app:reading:issue:join](../commands/app-reading-issue-join.md) |
| Make a wrong copy an issue of its own | [app:reading:issue:separate](../commands/app-reading-issue-separate.md) |

A comic and a PDF cannot be joined. [app:reading:list](../commands/app-reading-list.md) prints the public IDs that these commands take.

## The review list

The review list names the files that need a look. The web app and the desktop app show it to administrators, and [app:reading:review](../commands/app-reading-review.md) prints it.

- **The name does not say which issue it is.** Set the date, week, number or story. If the file has none, save its issue without any, or run `app:reading:issue:correct` with `--none`; the file then leaves the list.
- **The file cannot be read.** See below.

A file that you delete leaves the list with the next scan.

### Files that cannot be read

Such a file still appears as an issue, but without a cover and, except for `incomplete`, without pages. The review list gives the reason:

| Reason | Meaning | What to do |
|--------|---------|------------|
| `damaged` | The file is broken, a comic has no page, or reading it takes more time, memory or pages than Bånder allows | Replace the file and scan the library |
| `encrypted` | The file opens only with a password | Replace it with a file that opens without one, and scan the library |
| `unsupported` | The server could not open such files safely when it imported the file | Fix the server, then scan with `--rescan` |
| `incomplete` | The pages can be read, but drawing the cover or reading the text took more time or memory than Bånder allows | Scan with `--rescan` to try again |

Some comics are `damaged` although another program opens them: RAR archives in several parts, and those with some old kinds of compression, cannot be read. Pack their pictures into a ZIP archive and name it `.cbz`.

Bånder opens PDF files and comics only in a separate process that the kernel keeps from other files, the network and new processes. On a server whose kernel cannot do that, every one of them is `unsupported`. After you moved to a server that can, or updated the kernel, read the files again:

```bash
dc exec web php bin/console app:library:scan magazines --rescan
```

A rescan reads the files that could not be read, or not fully, and leaves the others, the corrections and the members' pages as they are. A file that can be read now joins the issue it is a copy of.

## Reading positions

Each member has a page per issue. The newest report wins, whichever device sends it, also when a device was offline and reports later. The last page marks the issue as read, and a member can mark an issue as read or unread by hand. An issue that was opened and not finished is listed under **Continue reading**. Deleting an account deletes its positions.

The page of a title lists its issues with the newest or the oldest first, those of a comic with the first one on top unless the member chooses otherwise, and on request the unread ones alone. **Mark all as read** marks every unread issue of the title that the member can see. It asks first and says in how many of them the member loses their place. **Undo** in the notice makes the same issues unread again and brings the places back; once the notice is gone there is no way back.

A title can be a favorite. Favorites stand first on the start page of **Reading**; the page of all titles stays in the order of the names. They belong to the member, as the favorites of songs and movies do.
