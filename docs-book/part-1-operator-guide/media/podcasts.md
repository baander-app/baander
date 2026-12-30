# Podcasts

A podcast library is a folder of episodes that another program downloaded. Bånder makes one show of each folder, reads the title, date and description of each episode, and keeps the order and the speed that each member chose for a show. Bånder never writes to the folder, and it does not download episodes itself.

Members listen to them in the web app, the desktop app and the Android app on phones and tablets under **Podcasts**, which appears once they can open such a library. The desktop app's TV mode shows them too: its search finds shows and episodes, and on the page of a show one press to the right of an episode leads to the button that marks it as finished. The Android app on a TV does not have podcasts.

## Set up a library

Create a library of the type `podcast` and scan it, on the admin library page or in the host shell with the `dc` function from [Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:library:create 'Podcasts' /media/podcasts podcast
dc exec web php bin/console app:library:scan podcasts
```

The scan finds the audio files below the folder and the [files that other programs write beside them](#files-that-describe-a-show-or-an-episode). The import that follows reads each audio file once, which takes about a second for an hour of audio. [app:podcast:list](../commands/app-podcast-list.md) shows the result. Scan the library again after new episodes arrived. Videos are left out.

## Folders

Each folder with episodes is a show:

| Layout | Example |
|--------|---------|
| Show | `Harbour Talk/2026-03-01 - The Old Pier.mp3` |
| Show and season | `Harbour Talk/Season 2/07 - The Old Pier.mp3` |
| Show and year | `Harbour Talk/2026/The Old Pier.mp3` |
| Publisher and show | `Coast Radio/Harbour Talk/The Old Pier.mp3` |

- **Seasons:** subfolders such as `Season 2`, `S02`, `2. sæson` or `Staffel 2` belong to the show above them, and so do subfolders that are named by a number or a year. Directly in the library's folder a number is the name of a show.
- **Loose files:** episodes in the library's own folder are one show with the name of that folder.
- **Album tags:** they name the show and never divide it. An episode with another album tag stays in the show of its folder.

The name of a file can hold the date, the season, the number and the name of the show beside the title, as in `Harbour Talk - 2026-03-01 - S02E07 - The Old Pier.mp3`.

## Where the details come from

For each detail the first of these sources counts that has it. A [correction](#corrections) comes before all of them.

| Detail | Sources, the first one first |
|--------|------------------------------|
| Title, season, number, description | The files beside the episode; its tags; its name |
| Date | The tag, when it states a day; the files beside the episode; the name; the year of the tag; the time of the file |
| Picture | The picture beside the episode; the one in the file. Without either, the episode shows that of its show |
| Title and author of a show | The files in its folder; the album and the artist that more than half of the episodes carry; the name of the folder |
| Picture of a show | `folder`, `cover` or `poster` in its folder; the picture that most episodes carry |

**Uncertain dates:** the time of a file changes when it is copied. [app:podcast:review](../commands/app-podcast-review.md) lists the episodes whose date nothing else tells. Members see only the year of such an episode. The time that Bånder saw first stays when the file changes later.

The address of the feed and the ID that it gives each episode are kept when the files have them. Only administrators see the address, because that of a paid podcast can hold the subscriber's key. Bånder takes it out of the titles, descriptions and chapters that members read, and a comment that is only a web address is no description.

### Files that describe a show or an episode

| File | Used for |
|------|----------|
| `<name of the audio file>.info.json`, as yt-dlp writes it | Title, date, season, number, description and ID of the episode |
| `<name of the audio file>.nfo`, as media centers read it | The same |
| `<name of the audio file>.jpg`, also as PNG or WebP | Picture of the episode |
| `podcast.nfo`, `tvshow.nfo` or `album.nfo` in the folder of the show | Title, author and description of the show |
| `folder.jpg`, `cover.jpg` or `poster.jpg` in the folder of the show, also as PNG or WebP | Picture of the show |

A change of them is found by the next scan. Text files may be in UTF-8, UTF-16 or Windows-1252. An `.info.json` may have 2 MB, any other text file 1 MB. A description is cut after 20,000 characters, and every other text after 500. HTML in descriptions becomes plain text.

## The order of the episodes

A show lists its newest episode first. Each member can turn a show around, for stories that are told in order.

The dates decide the order, and the season and the number that of the episodes of one day. As soon as the day of one episode is not known, season and number order the whole show. A corrected date brings the order by dates back, and so does the scan after the file was deleted. Files that cannot be played do not count.

## Changes on disk

Bånder knows an episode by its contents and by its audio, so it stays the same episode with its corrections and marks when you

- rename or move it, or change its tags, also both at once,
- rename the folder of its show, let two shows trade their folders, or put another show under the old name.

Scan the library afterwards. An episode that moves into the folder of another show belongs to that show. A copy of a folder is another show.

A new file under a known name takes the place of the old episode when it has the same ID or title, or none. That is a better recording. With another ID or title it is a new episode, and the old one is gone.

An episode whose file is gone is not listed. It returns, with its corrections and marks, when the file does.

## Corrections

A correction changes Bånder's catalog and not the files, and it stays when the library is scanned again.

| Correction | Command |
|------------|---------|
| Set the title, author or description of a show | [app:podcast:show:correct](../commands/app-podcast-show-correct.md) |
| Choose the cover of a show | [app:podcast:cover:set](../commands/app-podcast-cover-set.md) |
| Set the title, date, season, number or description of an episode | [app:podcast:episode:correct](../commands/app-podcast-episode-correct.md) |

[app:podcast:list](../commands/app-podcast-list.md) prints the public IDs that these commands take, and [app:podcast:review](../commands/app-podcast-review.md) lists episodes that cannot be played and those with an uncertain date.

In the web app and the desktop app an administrator makes the same corrections in the details of a show or an episode. The review list is on the admin library page, under **Metadata**.

## Listening

The start page shows the episodes to continue with, then the newest ones of all shows, then the shows. The page of a show lists its episodes under their seasons, 50 on a page. There a member searches the titles, turns the order around and sets the speed of the show. In the Android app the newest episodes come last on the start page, and both lists go on as you scroll.

The page of an episode has its chapters and its notes. Pressing a chapter plays from there. The notes are shown as plain text, in which web addresses are links.

The player has the same buttons as for [audiobooks](audiobooks.md#listening): 15 seconds back, 30 seconds forward, chapters, speed and the sleep timer. A speed that is set there also counts for the whole show. Some files are prepared before they play; [Audio transcoding](audio-transcoding.md#books-and-podcast-episodes) says which.

## What Bånder keeps for each member

- **The place in an episode**, whichever device played it. An episode is finished when play reaches its last minute, or when the member marks it. It then starts at the beginning when it is played again.
- **The order and the speed of a show.** Without a speed of its own a show plays at the member's default speed.
- **What to continue with:** episodes that were started. A show with the oldest episode first also offers the one that follows the last finished one.

Podcasts appear in no list, count or recommendation of music.
