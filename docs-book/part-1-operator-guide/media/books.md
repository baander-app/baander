# Books

A book library is a folder of EPUB books. Bånder reads the title, the authors, the series and the text of each book, and members read them in the apps under **Reading**, beside the magazines and comics. The place a member stopped at follows them from device to device. Bånder never writes to the folder.

## Set up a library

Create a library of the type `book` and scan it, on the admin library page or in the host shell with the `dc` function from [Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:library:create 'Books' /media/books book
dc exec web php bin/console app:library:scan books
```

The scan finds every `.epub` file below the folder, in subfolders too, and the import that follows reads each of them once. [app:book:list](../commands/app-book-list.md) shows the result. Members other than administrators see the library once you [grant them access](../commands/app-library-member-grant.md).

A library of books reads no PDF files. The scan says how many it left out: in the output of `app:library:scan` and in the notice that administrators get when a scan ends. Put them into a [library of the type `publication`](reading.md), where each PDF becomes a title of its own.

## Where the details come from

For each detail the first of these sources counts that has it:

1. a [correction](#corrections);
2. what the EPUB file says about itself, the oldest file of the book first;
3. the name of the file, for a book whose files state no title or no author.

| In the file name | Understood as |
|------------------|---------------|
| `Fyrmesteren.epub` | The title |
| `Fyrmesteren (2019).epub` | The title and the year |
| `Ghita Nørby/Ghita Nørby - Fyrmesteren.epub`, `Ghita Nørby/Fyrmesteren - Ghita Nørby.epub` | The author and the title, because a folder has the author's name |
| `Ghita Nørby - Fyrmesteren.epub` | The title *Ghita Nørby - Fyrmesteren*, because nothing says which half is the author |

An author that calibre writes for a book without one, such as `Unknown` or `Ukendt`, counts as none.

## Files of one book

Two files with the same text are one book, whatever their names, covers and details say. Letters, digits and signs are compared, and pictures and spaces are not, so a file that calibre or another program has written anew stays with its book. A picture book with fewer than 1,000 letters is compared by the whole file instead.

Members read the file that Bånder has known longest. When it goes, the next one takes over.

Bånder knows a file by its contents and by its text. A book therefore keeps its corrections and the members' places and marks when you

- rename or move its file within the library,
- let two books trade their names,
- change its title, cover or other details in calibre, also together with the name,
- replace it with a corrected version under the same name, unless another copy of the old text is still in the library. The corrected file is then a book of its own, and the [review list](#the-review-list) names the two when both state the same identifier, such as an ISBN.

Scan the library afterwards. When the text changed, places and marks move to the same words in the new text. Where those words are gone, they stay at the old position.

A book whose files are gone is not listed. It returns with its corrections, places and marks when a file does.

## Corrections

Administrators correct books in the web app or at the console. A correction changes Bånder's catalog and not the file, and it stays when the library is scanned again.

| Correction | Command |
|------------|---------|
| Set the title, the authors or the series | [app:book:correct](../commands/app-book-correct.md) |
| Join two books that are one, such as two versions of an edition | [app:book:join](../commands/app-book-join.md) |
| Make a file a book of its own | [app:book:separate](../commands/app-book-separate.md) |

## The review list

The review list names what needs a look. The web app shows it to administrators, and [app:book:review](../commands/app-book-review.md) prints it with what helps in each case:

- **A book cannot be opened.** It appears in the list of books with its title and authors, as far as the file states them, but without a text and a cover.
- **A book has no author.** Set one, or confirm that there is none.
- **Two books name the same edition and have different texts.** Join them when one is a newer version of the other, or keep both.

A book that is protected against copying stays closed. Bånder does not remove such a protection.

Bånder opens books only in a separate process that the kernel keeps from other files, the network and new processes. On a server whose kernel cannot do that, every book is `unsupported`. After you moved to a server that can, or updated the kernel, read the files again:

```bash
dc exec web php bin/console app:library:scan books --rescan
```

After an update of Bånder that reads books in another way, the next scan reads all of them again without this option, also those that could not be opened. A book that somebody opens before that is read at once, and the reader waits for it.

## Reading, marks and search

A book opens in the design of its publisher, at the place where the member stopped. The menu **View** of the reader has the size of the text, the margins, the distance of the lines, the paper, and pages side by side or scrolling. Under **Typeface** a member can also read the text in a sans-serif or serif face, or in one whose letters are easier to tell apart. These choices count for all books, and each device keeps its own. A press on a picture or a wide table enlarges it.

- **Places:** each member has one place in a book, and the newest report wins, whichever device sends it. Its progress counts to the last word that was on the screen, in the reader, on its page and in every list. A book counts as read when the end of its text has been on the screen; notes and an index behind the text do not have to be opened. A member can also mark a book as read or unread by hand.
- **Marks:** a member sets bookmarks and marks passages in four colors, each with a note. Nobody else sees them, administrators included.
- **Search:** the words of all books that a member can open are searched at once, and those of one book by themselves. Upper and lower case and accents make no difference, and `oe` finds `ø`. In scripts without spaces between words, such as Japanese or Thai, a word is found anywhere. Words in quotation marks are found as they stand next to each other. Words that stand on more than about 100,000 pages of all books are refused as too common; a rarer word beside them helps.
- **The original file:** members who are [allowed to download](offline-downloads.md#who-may-download) get the EPUB file itself.

Deleting an account deletes its places, marks and favorites.
