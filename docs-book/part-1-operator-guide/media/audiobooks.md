# Audiobooks

An audiobook library is a folder of audiobooks, each in one file or in many. Bånder finds out which files are one book, reads its title, authors, narrators, series and chapters, and keeps all of them together as one item with one length. Bånder never writes to the folder.

Members listen to them in the web app, the desktop app and the Android app on phones and tablets under **Audiobooks**, which appears once they can open such a library. The desktop app's TV mode shows them too, and its search finds audiobooks, authors and series. The Android app on a TV does not have audiobooks.

## Set up a library

Create a library of the type `audiobook` and scan it, on the admin library page or in the host shell with the `dc` function from [Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:library:create 'Audiobooks' /media/audiobooks audiobook
dc exec web php bin/console app:library:scan audiobooks
```

The scan finds the audio files below the folder and the [files that describe a book](#files-that-describe-a-book). The import that follows reads each audio file once, which takes about a second for an hour of audio. [app:audiobook:list](../commands/app-audiobook-list.md) shows the result.

## Folders

These layouts are read as they are:

| Layout | Example |
|--------|---------|
| Author, series and title | `Bodil Kjer/Tides/2 - Salt Road/01.mp3` |
| Author and title | `Bodil Kjer/Salt Road/01.mp3`, `Bodil Kjer/Salt Road.m4b` |
| Title | `Salt Road/01.mp3`, `Salt Road.m4b` |

- **Discs and parts:** subfolders such as `CD1`, `Disc 1 - Arrival`, `Part 1`, `Teil 1` or `1. del` belong to the book of the folder above them. The words for disc, part and chapter are understood in Danish, English, German, Norwegian and Swedish. Subfolders that are named by a number alone belong there too when they have the same album tag, or none.
- **Several books in one folder:** the album tag tells them apart. Without album tags, files are one book when their names differ only in a number, or when they begin with the numbers of chapters, as `01 - Arrival.mp3` and `02 - Winter.mp3` do. Other files, and numbered M4B files with different titles, are a book each.
- **Narrators:** two recordings of one title are two books when they lie in folders of their own, or when their narrator tags differ.

A folder or file name can say more than the title:

| Part | Example |
|------|---------|
| Place in the series | `2 - Salt Road`, `Vol 2.5 - Salt Road`, `Salt Road - Book 2`, `Salt Road [Tides 2]` |
| Year | `2004 - Salt Road`, `Salt Road (2004)` |
| Narrator | `Salt Road {Dirch Passer}` |
| ASIN | `Salt Road [B0SAMPLE01]` |

The files of a book play in the order of their disc and track tags, or of the numbers in their names when these tell more files apart. `Part 2` comes before `Part 10`.

## Where the details come from

For each detail the first of these sources counts that has it:

1. a [correction](#corrections);
2. a [file that describes the book](#files-that-describe-a-book);
3. the tags of the audio files. The author is the album artist, or else the artist; the narrator is the narrator tag, or else the composer;
4. the names of the folders and files.

A tag in lower case with underscores, such as `salt_road`, is taken for a file name and ignored. `(version 10)` and the author's name behind a title are dropped, because recordings of LibriVox carry them.

Chapters come from the audio file, or from a cue sheet beside it with the same name, such as `Salt Road.cue` for `Salt Road.mp3`. In a book of several files, a file without chapters is a chapter itself.

### Files that describe a book

| File in the folder of the book | Used for |
|--------------------------------|----------|
| `metadata.json` of Audiobookshelf, or an `.opf` file as Calibre writes it | Title, subtitle, authors, narrators, series, year, publisher, description, ASIN and ISBN |
| `desc.txt` | Description |
| `reader.txt` | Narrators |
| `cover.jpg` or `folder.jpg`, also as PNG or WebP | Cover; without one, the first picture in the audio files is the cover |

These files count only for a book that has its folder to itself. A change of them is found by the next scan. Text files may be in UTF-8, UTF-16 or Windows-1252.

A description is cut after 20,000 characters, and every other text after 500. HTML in descriptions becomes plain text.

## Changes on disk

Bånder knows a file by its contents and by its audio, so a book stays the same book with its corrections when you

- rename or move its folder within the library,
- change its tags, also together with the names,
- let two books trade their folders, or push a book on to the next folder with a new one,
- add a part, also a new first one that moves all other numbers on.

Scan the library afterwards. When you sort the files of one book into several folders, the folder with most of them keeps the book, and the others become books. A copy of a folder is another book. When you replace all parts by one file with the same album tag in the same folder, the book stays and plays that file.

A book whose files are gone is not listed. It returns, with its corrections, when the files do.

## Corrections

Administrators correct books in the web app, in the desktop app or at the console. A correction changes Bånder's catalog and not the files, and it stays when the library is scanned again.

| Correction | Command |
|------------|---------|
| Set the title, subtitle, authors, narrators, series, year, publisher or description | [app:audiobook:correct](../commands/app-audiobook-correct.md) |
| Choose a cover | [app:audiobook:cover:set](../commands/app-audiobook-cover-set.md) |
| Join two books that are one | [app:audiobook:join](../commands/app-audiobook-join.md) |
| Make some files of a book a book of their own | [app:audiobook:split](../commands/app-audiobook-split.md) |

[app:audiobook:list](../commands/app-audiobook-list.md) prints the public IDs that these commands take, and [app:audiobook:review](../commands/app-audiobook-review.md) lists files that cannot be played and books whose author nothing names. The admin library page of both apps has the same list. There a book without a known author can also be left so.

## Listening

The start page shows the books that a member has begun, then what was added last, the series and the authors. The page of a book lists its chapters, and pressing one plays from there.

The player has other buttons than for music: the previous and the next chapter, 15 seconds back and 30 seconds forward. Its slider covers the chapter, and the time in the whole book stands beside it. Three buttons beside the volume open:

- **Speed**, from 0.5× to 3×. Each book keeps its own; the speed for the others is in the settings.
- **Chapters**, with the time that each begins at.
- **Sleep timer**, which stops play after 15 to 60 minutes or at the end of the chapter.

After a pause of a minute or more a book continues a few seconds earlier. The music queue waits while a book is open, and **Back to music** leads to it.

Some files are prepared before they play, which the player shows as "Preparing…". [Audio transcoding](audio-transcoding.md#books-and-podcast-episodes) says which.

## Where members stopped

Bånder keeps the place where each member stopped in a book, whichever device played it. The place belongs to the file and not to its name:

- After you rename or retag files, or add a part, the book continues at the same second.
- When you join two books, a member who finished the first half continues where the second one begins. The joined book is finished for the members who finished both.
- When you split a book, the place goes with the file. The other book is not started for that member.
- When the file is gone, the book continues at the same time in what is left of it.

A book is finished when play reaches its last minute, or when the member marks it. It then starts at the beginning when it is played again.

## Move books out of a music library

Audiobooks in a music library appear as albums, their chapters as songs. To make them books:

1. Move the folders of the books from the folder of the music library to that of the audiobook library. The folder of one library must not lie inside that of another.
2. Scan both libraries:

   ```bash
   dc exec web php bin/console app:library:scan my-music
   dc exec web php bin/console app:library:scan audiobooks
   ```

3. The albums stay in the music library as unavailable. Delete each of them, without `--delete-files`:

   ```bash
   dc exec web php bin/console app:album:delete V1StGXR8_Z5jdHi6B-myT
   ```

[app:album:delete](../commands/app-album-delete.md) also removes the songs, and with them their place in playlists and in the listening history.
