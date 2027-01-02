# Spoken Audio

The SpokenAudio context keeps audiobooks and podcasts: the books and shows, the audio files that hold them, the chapters of these, and where each member is in them. Library finds the files, Transcode measures and digests their audio, the `baander-media-metadata` package reads their tags, and Media stores the covers. Nothing in Catalog refers to a book or an episode, so they appear in no list, count or recommendation of music.

This page describes audiobooks first. [Podcasts](#podcasts) says what is different for them.

## Domain Models

| Model | Purpose |
|-------|---------|
| `Audiobook` | One recording of a book: its `BookFacts`, its length and its cover. A correction locks a `BookField` |
| `AudiobookFile` | An audio file with what the import read from it (`AudioFileContents`), its book, and its position among the files that play. A file that is gone or cannot be played has no position |

The chapters are rows of `audiobook_chapters`, as the file or its cue sheet lists them, with times from the beginning of the file. `BookChapters` makes the list of the book when it is read: it clips the chapters to their file, drops those shorter than 0.1 seconds, uses a list that every file repeats once, and makes a chapter of a file without one when the book has several files.

A book loads at most 10,000 chapters, because the tags of a crafted file of a few kilobytes can hold as many. `BookTimelineQuery` counts them before it loads any: it takes the lists of the files in playing order until the next one would pass the limit. Each file from there on is one chapter, so all of them can be reached. A list that every file repeats counts once.

An import has the same limit in mind. A message brings up to 100 files, and `AudioPreparation` hands them on in portions: as soon as the files of one hold 20,000 chapters, they are filed in a transaction of their own. A crafted cue sheet of 1 MiB states 10,000 chapters: a message with 50 such books took 124 MiB of memory in one portion, and takes 25 MiB in this way. A worker has 256 MiB.

Texts from outside are cut: a description to 20,000 characters, every other text of a book to 500. The index on the title needs a limit, and corrections that are longer are refused. Descriptions are plain text: `OutsideText::prose()` takes HTML out of those in tags and in files beside the audio. A JSON file with more than 50,000 lists and objects is not read, because decoding one of 2 MB would take more memory than the 128 MiB of a worker in the smallest profiles.

### Rules

| Service | Decides |
|---------|---------|
| `BookGrouping` | Which files are one book, from their paths and tags |
| `BookNameParser` | What the name of a folder or file says: title, series, place, year, narrator, ASIN |
| `PlayingOrder` | The order of a book's files |
| `FileMatching` | Which stored file each found one is |
| `BookDescriber` | What a book is, from the files beside the audio, then the tags, then the names |
| `PositionTransfer` | Where members are after files changed their books |

`NameReading` holds the words for disc, part, chapter, volume, season and episode in five languages, which the rules share.

## Import

The scan publishes one message for each book folder together with its subfolders for discs and parts. `SpokenAudioScanner` asks `SpokenAudioFoldersInterface` for that folder, because the words are this context's. A subfolder that is named by a number alone is among them: only the tags tell whether it is a part. A folder with more than 100 files gives several messages.

The first message goes out when every folder is in the file index ([Library](library.md#titles-that-are-known-by-their-contents)). An import that finds a file can then ask where the one went that was there before.

[`AudiobookIngest`](../../../src/SpokenAudio/Application/Service/AudiobookIngest.php) implements Library's `LibraryFilesIngestInterface` for the type `audiobook`. For each message it

1. reads the files beside the audio, and through `AudioPreparation` each audio file whose contents no stored file has: length and codec through FFprobe, tags, chapters, and the digest of the audio;
2. finds out which stored files with the same audio left their paths;
3. opens the transaction, returns when a delete with files holds the library, takes the library's lock and checks the digests in the file index again;
4. files everything through [`BookFiling`](../../../src/SpokenAudio/Application/Service/BookFiling.php);
5. after the commit, looks for the cover of each book whose files changed. The picture is read then, because only then is it known which files are the book, and is stored in a transaction of its own.

`lockLibrary()` of the repository holds back every other writer of the library's titles: the row of the library `FOR KEY SHARE`, then a transaction-scoped advisory lock. Two workers with parts of one book therefore take turns, and the second completes the book of the first.

### Which file is it?

A file is known by its digest, then by the digest of its audio, and last by its path.

The digest of the audio covers the packets of the stream without tags, pictures and chapters. It is needed because a tag program that also renames changes the file's digest and its path at once, and a new first part moves the names of all others on. Transcode's `AudioDigestPort` computes it with FFmpeg's `streamhash` over copied packets, once for each file. On 86 recordings of 31.6 hours that took 0.8 seconds for an hour of audio, and 1.2 seconds of processor time.

A stored file with the same audio is the found one only when its audio left its old path: nothing is there, other audio is, or a drive that ignores letter case answers to both names. Otherwise the found file is a copy, and a new file. While a folder may only be disconnected, its files stay where they are.

[`FileRecognition`](../../../src/SpokenAudio/Application/Service/FileRecognition.php) decides this for books and episodes alike. It asks the caller one question: whether a new recording at a known path is of another title.

A file with the digest of a stored one is not read, and takes its contents, its chapters and its picture. `copyChapters()` runs before any file gets new chapters: when somebody edits a file and keeps a copy of the former one, both come in one message, and the row of the edited file still has what the copy needs.

A stored file at whose path another one was found goes to where the file index has its contents now, and a file that it finds there gives way in turn. The unique key on library and path is deferred for that.

The index knows digests of files, not of their audio. It does not have the contents when the tags changed together with the name, when a later message brings the file, or when the file is gone. Then

- a new recording at the path takes the row, when its album tag does not name another book. That is a better copy of the same book, and positions and corrections stay with it;
- otherwise the row stays without a path. It is in its book as a file that is gone, and the import that brings its audio finds it.

An import never deletes the row of a file, because a member's position may be in it.

### Which book is it?

[`BookShelves`](../../../src/SpokenAudio/Application/Service/BookShelves.php) loads all files of the folders and books that the message touches, groups them with `BookGrouping`, and gives each group a book:

- A group keeps the book that has most of its files there. Where several books have, the one with the most files in the group stays, and the others are emptied and removed.
- A group that no book claims becomes a book.
- A file that an administrator placed, by a join or a split, stays in its book. An unplaced file in such a group belongs to the book of the placed file that it follows in playing order.
- Files that are gone stay in their books without a position, so that they are known when they return, and so that one new file in place of all parts still belongs to the book. They name no book and share no folder with one.

It then sets the positions and the length, describes the book, and writes the rows that changed. The files of a joined book play group after group in the order of their folders, and the first group describes it. An unchanged folder writes nothing, also in a full rescan.

Files beside the audio describe a book only while it has its folder to itself. What they said is kept with the book (`described`) also when another book joins the folder, because a book is described again when a message brings only other files. Text files are read in the encoding that their byte order mark names, as UTF-8, or as Windows-1252.

### Files that cannot be played

A file that FFprobe cannot measure is kept as `damaged`, and one with another format as `unsupported`. Both have no position, are listed for review, and are read again by a full rescan. A file that cannot be opened, or a program that cannot run, fails the import of that file instead, and the next scan repeats it.

## Corrections

Each correction is a command that a controller and a console command share, and runs in one transaction under the library's lock.

| Command | Effect |
|---------|--------|
| `CorrectBookCommand` | Sets fields and locks them. The series and the place in it are one field |
| `SetBookCoverCommand` | Stores a picture as the cover and locks it |
| `JoinBooksCommand` | Places the files of both books in the first one and removes the other |
| `SplitBookCommand` | Places some files in a new book and the others in the old one |

A book stays in its library, because the members of another one may not open its files.

## Listening Positions

`listening_positions` holds one row per member and book or episode: the file, the offset in it, the time in the whole item, the time of the report, the time the item was finished, and the member's speed for a book in hundredths. For a member, each book is new, started or finished: a started one has a place, a finished one a finished time, and no row has both.

The file and the offset are the place. The time serves only while the file does not play, because it was deleted, is gone or is damaged. [`BookTimeline`](../../../src/SpokenAudio/Domain/ValueObject/BookTimeline.php) is the files that play now, one after the other, and `locate()` finds a stored place in it. Every answer to a member holds the place that this gives, so a client does not have to know the rule.

[`ListeningProgress`](../../../src/SpokenAudio/Application/CommandHandler/ListeningProgress.php) decides what a report means, for a book and an episode:

- The newest report wins, and one from the future counts as now.
- In the last minute the book is finished. The place is cleared, so the book opens at its beginning.
- The first 30 seconds of a book without a place store nothing. A later place of a finished book makes it a started one again.

A mark as not finished clears the place and the finished time and keeps the time of the report, so that a report from before it, which arrives late, changes nothing.

The member's default speed is the user setting `spoken_audio.speed_percent`, which clients read and write like every other one at `/api/user/settings`.

### When files move

[`PositionsOfBooks`](../../../src/SpokenAudio/Application/Service/PositionsOfBooks.php) runs in each import, join and split that changes which files a book has or how they play. It holds the books and their positions before the first file is written, and writes the positions afterwards. `PositionTransfer` decides:

- A position goes to the book that has its file. A member who already has a position there keeps both rows.
- A book that went into another one is a part of it. The member finished the whole when they finished every part. Otherwise their place in the first unfinished part that they started is kept. A member who finished a part and started no other one continues where the first unfinished part begins. For everyone else the book is new.
- The time in the book is computed again.

A new file is no part in this sense: a finished book to which a file is added stays finished.

## Podcasts

| Model | Purpose |
|-------|---------|
| `PodcastShow` | The folder of its episodes, or what a [feed](#podcasts-from-feeds) lists: its `ShowFacts` and its cover |
| `PodcastEpisode` | One audio file with what the import read from it, its `EpisodeFacts` with the source of the date, and its cover. Its public ID also names its file |

| Service | Decides |
|---------|---------|
| `ShowFolders` | Which folder is the show, and what the name of an episode says, with the season of its folder |
| `EpisodeNameParser` | Date, season, number and title in the name of a file |
| `EpisodeDescriber` | What an episode is, from the files beside it, then its tags, then its name; of the dates, the full one of the tag comes first |
| `ShowDescriber` | What a show is, from the files in its folder, then from what more than half of the episodes carry, then from the folder's name |

[`PodcastIngest`](../../../src/SpokenAudio/Application/Service/PodcastIngest.php) and [`EpisodeFiling`](../../../src/SpokenAudio/Application/Service/EpisodeFiling.php) follow the steps of an audiobook import. What a show is comes from one query over all of its episodes that are there and play (`survey()`), so a message loads only its own files, whatever size the show has.

### Which show is it?

[`ShowPlacement`](../../../src/SpokenAudio/Application/Service/ShowPlacement.php) decides it from the whole folder. A message brings a part of it, which can be new files alone. The file index knows all of them, because the scan indexes every folder before it publishes the first message.

- A show keeps its folder, and with it its corrections and the members' choices, while one of its episodes is there.
- Otherwise the show takes the folder whose episodes are now there and not in its own folder any more: that one was renamed. When its episodes went into several folders, it goes with most of them.
- A show whose episodes are in another folder now loses this one, and waits without a folder (`folder` is null) for the message of the other. New files then make a new show.

The scan records the absence of files only after it has published everything, so the import looks at the paths of the shows in question before its transaction. It begins with one episode of the show that has the folder. That one is there in a normal import, and no other path is looked at.

The index knows digests of files, not of their audio. When the folder was renamed and all of its files were retagged too, the audio of the files in the message tells whose they are. A first message that brings only new files then makes a new show.

A show that lost all episodes to another one is removed. The row of an episode is never deleted by an import.

### Order and dates

`published_at` orders the episodes of all shows. Within a show the day comes first (`published_on`, as the source states it, whatever its time zone), then season, number and time. When the date of one episode is a year alone or the time of its file, the days are left out of the order of the whole show. Only episodes count that members see. Each list asks for this anew (`PodcastRows::UNDATED`), because a scan that finds a file gone publishes no message, and no import would renew a stored answer.

The time of a file is taken once and stays when the file changes. The members' routes answer no day (`publishedOn` is null) for such an episode, only the year. The administrators' routes answer the day of the file with its source (`dateSource`).

### Covers

Most programs write the picture of the show into every episode. [`PodcastCovers`](../../../src/SpokenAudio/Application/Service/PodcastCovers.php) keeps one image for each different picture of a show: an episode stores the digest of its picture (`cover_hash`), and episodes with the same digest share the image. An image is removed when no episode and no show shows it any more. A picture that cannot be stored is logged and tried again with the next import of the show; the others and the import go on.

`CoverPicture` refuses pictures with a side over 30,000 pixels or more than 100 million, because a header can state any size.

### What members choose

`podcast_show_choices` holds one row per member and show with the order and the speed. The speed in the answer about an episode is that of its show.

Continue Listening for episodes is a route of its own, because an item of it can be an episode that was not started: a show with the oldest episode first, of which no episode is started, offers the one behind the episode that the member finished last (`isNext`).

### The address of a feed

The address that the files of a show name is kept (`feed_url`). Only administrators' routes answer it, because the address of a paid feed can hold the subscriber's key.

Download programs also write it into other tags. `WebAddress::withoutFeed()` therefore takes the address that a file names out of every text of that file, its chapters and the files beside it, whatever scheme stands before it. A comment, description or subtitle that is nothing but web addresses counts as none, because some formats keep the comment and lose the address of the feed. Books follow the same rules.

## Podcasts from Feeds

A show can come from a feed that a member subscribed to. It lives in a [kept library](library.md), has no folder, and its episodes are in the lists before their files are here.

| Model | Purpose |
|-------|---------|
| `PodcastFeed` | The address of a show's feed, who added it, when it was read last and is read next, and how long it has not answered |
| `podcast_enclosures` | One row per episode: the address of its file, how far the server is with it (`FileState`), and the part that it holds. Only SQL in `EpisodeQueue` and `PodcastFeedStore` reads and writes it |

An episode without a file has the condition `awaited`, no path and no digest. Its length is the one that the feed states, 0 in the table and null in the answers when it states none.

### Reading a feed

[`FeedDownload`](../../../src/SpokenAudio/Infrastructure/Feed/FeedDownload.php) fetches through `PublicDownload` of `baander-http-client`: HTTPS alone, each redirect resolved and checked again, 32 MiB after decompression and 15 seconds. An address whose answer is a web page is followed once, to the feed that its first `link rel="alternate"` names.

`FeedFile` reads with `XMLReader`, without a document type and without the network. It reads the dates of up to 20,000 entries first and gives out the newest 5,000, one at a time. [`FeedRepair`](../../../src/SpokenAudio/Infrastructure/Feed/FeedRepair.php) mends what strict XML refuses, such as `&nbsp;`, part by part. `FeedRepair::toUtf8()` comes before everything else: it writes the file in UTF-8 and without its declaration. libxml then reads the bytes that were measured, and not what an encoding such as UTF-7 or UTF-16 makes of them. UTF-16 and the encodings of its list, such as ISO-8859-1 and Shift JIS, are converted, and every other one is refused. Five limits keep a crafted feed from taking a worker:

- **No tree.** `XMLReader::expand()` and `readString()` build one, and libxml takes 75 MiB for each MiB of small elements, outside of the count of `memory_limit`. Texts are put together from the nodes.
- **A tag has at most 8 KiB and 200 attributes.** libxml 2.9, which Debian has, compares each attribute with all others: 40,000 of them take 2 seconds, and 32 MiB would take hours.
- **Tags stand in at most 40 others, and those below the channel declare at most 5 namespaces each.** For each name with a prefix libxml looks through all that the tags around it declare: with 24,000 of them it took 9 seconds for 1 MiB.
- **A text has at most 50,000 entities, and a feed 1 million tags and attributes.** libxml measures a text again for each entity that it adds.
- **The reading pauses** for a millisecond every 100 elements, so that a web worker answers others while a member subscribes.

`FeedRepair::cutCrafted()` ends the file before the first place that passes a limit, and the feed then breaks off there. Some space stands behind the end of every feed, without which libxml keeps up to five entries of one that breaks off to itself. `CraftedFeedTest` reads crafted files of up to 32 MiB, each in a process of its own, because PHP does not see the memory of libxml. Eight feeds of real publishers were read in a trial; the largest has 20 MB and 3,084 episodes and took 1.1 seconds.

[`FeedFiling`](../../../src/SpokenAudio/Application/Service/FeedFiling.php) writes them in portions of 150 with one statement per table. `FeedMatching` decides which entry is which episode: by the ID that the feed gives it, then by the address of its file, then by title and day when the former ID is not in the feed any more. Entries without a date keep the order of the feed. A show keeps at most 10,000 episodes. What the feed does not say stays as the file or an administrator said it.

The address of a feed can hold a key. No message, log entry or exception contains one, and the routes that answer it are first-party routes. Texts go through `withoutFeed()` for every address that led to the feed and for that of the episode's file, also those in the tags of an arrived file. Beside the address itself it removes a word that holds a key from it, which is a value of the query of 16 characters or a long part of the path.

`ReadDueFeedsCommand` runs every 15 minutes and sends one message for each feed whose time has come. [`FeedSchedule`](../../../src/SpokenAudio/Domain/Service/FeedSchedule.php) says when the next time is. A reading writes only when the feed still has the time with which it began, so a message that is delivered twice files once.

The end of a subscription removes the podcast while the request waits, in transactions of about 20 ms with a pause after each ([`PodcastRemoval`](../../../src/SpokenAudio/Application/Service/PodcastRemoval.php)). The feed goes first. From then on no reading files an episode again, and the podcast can be added anew beside the removal. The episodes follow, up to 500 at a time, and the show is last. The files and pictures of a part go right after its commit, because nothing leads to the pictures once the episodes are gone. A show of a kept library without a feed is one whose removal broke off: the next run of `ReadDueFeedsCommand` finishes it. That also holds for the shows that an interrupted deletion of their library left, but not while a deletion holds the library's claim. With 10,000 episodes the request took 2 s, and nobody who reported a place, added another podcast or signed in waited for more than 20 ms (PostgreSQL 18, 2027-01-02).

[`FeedReading`](../../../src/SpokenAudio/Application/Service/FeedReading.php) files each portion in a transaction of its own, so that nobody waits for a feed with thousands of episodes:

1. The first transaction writes what the feed says of the show and moves the next reading two minutes ahead, and so does each portion. No other worker takes the feed meanwhile, and one whose worker was killed is read again then. After a deadlock the feed is due at once, for the next delivery of the message.
2. The next ones file the known episodes, the older ones and those without news. The file is read between them, while nothing is locked.
3. The newest of the new episodes come last, in one transaction with the news of them and the end of the reading. So a reading that breaks off leaves that news to the next one, and the news comes once.
4. Episodes beyond the limit of a show go afterwards, 150 in each transaction. An episode that somebody begins to listen to meanwhile stays.

### Messages about new episodes

Whoever files episodes asks [`EpisodeNews`](../../../src/SpokenAudio/Application/Service/EpisodeNews.php) before that when the newest episode of the show came out, and tells it afterwards: `FeedReading` for a feed, and `EpisodeFiling` for a folder, behind `ShowPlacement`, which alone knows a show whose folder was renamed. What was created since and did not come out before that one is new: many files have a day and no time, and some only a year. It writes one `NewEpisodesArrived` into the outbox for each member with the choice `notify` who can open the library, in the transaction of the filing.

A show without an episode is new itself and brings no message, and neither does a feed that has not been read to its end once, because a worker files its older episodes. Only episodes that members can play count, before and after: a file that nobody can play has the day of the file, and would stand before all later ones. A day in the future does not count either, which is a mistake in the tags of a file. The [notification context](notification.md) makes the message.

### Lists from other apps

`POST /api/podcasts/subscriptions/list` takes an OPML file. [`OpmlFile`](../../../src/SpokenAudio/Infrastructure/Feed/OpmlFile.php) goes through its tags once, from the front to the back. It does without libxml, because OPML has its texts in attributes, and a tag of 4 MiB takes libxml 26 seconds. An ampersand that is not written as one and a file that breaks off lose nothing that way, and entities that a file declares are never looked up. The name of a podcast is its `title`, else its `text`, else the host of its address.

What the library does not have goes into `podcast_awaited_subscriptions`, where it waits or was refused. An address that `FeedAddress` does not accept can hold a password, so its row has the reason and no address. `SubscribeFromListHandler` works through the rows in a round of `WorkRounds` for each account, one podcast in each message, with six seconds in between. That is the pace of ten attempts a minute that a member has who enters addresses, and lets other work of a single consumer come in between.

[`ListSubscribing`](../../../src/SpokenAudio/Application/Service/ListSubscribing.php) takes the row whose turn has come longest ago, counts a try and moves the next one ten minutes ahead, all in one transaction. Then it sends `SubscribeToPodcastCommand` with the libraries that the member can open at that moment, and ends the row or records the refusal in a second transaction. A worker that dies in between leaves a row whose turn comes again. After three tries without an outcome a row is refused with `no_answer`, whatever ended them. A refusal of the account or of the library ends the other rows that it concerns too, without asking their publishers. `ReadDueFeedsCommand` starts a round for accounts whose rows are due and that have none.

Triggers announce changes of these rows to the account alone, in the family `catalog`. A try changes no column that they watch.

### Fetching files

A round is a chain of messages with one token (`WorkRounds`), and one runs at a time on the installation. Each message is a turn on one file: first of those that a member asked for, then of those to have ahead, each time the one whose last turn is longest ago.

- **45 seconds** is the length of a turn. The part stays, and the next turn goes on with it when the publisher still has the same version (`If-Range`). A turn that brings less than 1 MiB was in vain.
- **A publisher that sends no parts** is known when a turn had to begin anew although a part was there. Its file then gets one turn of 12 minutes.
- **After three turns in vain** the file has failed with its reason. A refusal, such as status 404, and something that is no audio fail at once. When a member asks again, it begins anew. What failed for a passing reason, such as no answer, is tried again each hour for three days.
- **Room** is made before each turn. The limit counts kept files and parts. What goes first is the file that nobody has heard for the longest time, and nothing goes when all that may go would not be enough. A file that turns out larger than its feed says gets another turn with more room.
- **One turn at a time** holds a lock on the file `.turn` beside the folders of the libraries. The token of a round alone does not exclude a second one, and two turns on one file would mix its parts.
- **An arrived file** is read as an import reads files, gets the episode's public ID as its name, and is filed in one transaction: the state, the file index, the episode and its chapters. The transaction files nothing when the feed has another address for the file by now.

Every statement about a turn names the address with which it began and the state `fetching`. A worker that dies leaves the state; the next round takes the file up again, and files it without a request when it was complete. What is left in the folder without a row goes after a day. Whatever else ends a turn counts as an attempt, so that no file is tried for ever.

`GET /api/spoken-items/{publicId}` answers 409 with the reason `file_awaited` for an episode without a file. A player then asks `POST /api/podcasts/episodes/{publicId}/file`, and `GET` on the same path about once a second. The progress is no live update, because only the one who waits wants to see it.
## Members' Reads

[`MemberAudiobookQuery`](../../../src/SpokenAudio/Infrastructure/Doctrine/Query/MemberAudiobookQuery.php) and [`MemberPodcastQuery`](../../../src/SpokenAudio/Infrastructure/Doctrine/Query/MemberPodcastQuery.php) answer members. Each query takes the member's `LibraryReadScope`, leaves out books of which no file is there and plays, and answers no path. An episode is listed when its file is there and plays, and also when the server can get it (`PodcastRows::LISTED`). Administrators see a book also when all of its files are damaged. Lists do not load the descriptions.

| Route | Answer |
|-------|--------|
| `GET /api/audiobooks` | Books by title, author, date or place in the series; `q`, `library`, `author` and `series` narrow the list |
| `GET /api/audiobooks/authors`, `GET /api/audiobooks/series` | The authors or series with the number of their books |
| `GET /api/audiobooks/{publicId}` | One book with its chapters and the files that play |
| `GET /api/user/continue-listening` | Started books, the last played first |
| `PUT /api/audiobooks/{publicId}/position`, `/finished`, `/speed` | The member's state in the book |
| `GET /api/podcasts/shows` | Shows by title, or with the newest episode first; `q` and `library` narrow the list |
| `GET /api/podcasts/shows/{publicId}`, `/episodes` | One show with the member's choices, and its episodes in the member's order |
| `PUT /api/podcasts/shows/{publicId}/order`, `/speed`, `/messages` | The member's choices for the show |
| `GET /api/podcasts/episodes` | The episodes of all shows, the newest first; `q` and `library` narrow the list |
| `GET /api/podcasts/episodes/{publicId}` | One episode with its description and chapters |
| `PUT /api/podcasts/episodes/{publicId}/position`, `/finished` | The member's state in the episode |
| `GET`, `POST /api/podcasts/episodes/{publicId}/file` | How far the server is with the file of the episode, and the request to get it |
| `GET`, `POST /api/podcasts/subscriptions` | The member's subscriptions with the libraries that take another one, and a new one. First-party apps only |
| `GET`, `POST /api/podcasts/subscriptions/list` | The member's subscriptions as an OPML file, and a list from another app. First-party apps only |
| `DELETE /api/podcasts/subscriptions/list/{part}` | Stops what is still to come of the lists (`waiting`), or removes the note about what could not be added (`refused`). First-party apps only |
| `DELETE /api/podcasts/shows/{publicId}/subscription` | Ends a subscription. First-party apps only |
| `GET /api/user/continue-listening/episodes` | Started episodes, and the next ones of shows with the oldest episode first |

An author or a series has no ID. Its name in any spelling is the filter, because both sides are folded by `NameKey` in Shared, which ignores case, accents, spaces and signs and writes `ø` like `oe`. The repository stores the keys with the book (`search_key`, `author_keys`, `series_key`), so no query folds a row. The general search of an app can ask the first three routes with `q`.

### Query plans

Measured with 20,000 books of 10 files each and 50,000 episodes in 480 shows, one of which has 3,000. Each of 20 members has 300 started books and has heard 40 shows with the oldest episode first. Pages have 50 rows, and other tests ran on the machine.

| Books | Time | Episodes | Time |
|-------|------|----------|------|
| By title, first or last page | 220 to 260 ms | Shows by title | 34 ms |
| By author, or the last added | 220 to 240 ms | Shows with the newest episode first | 69 ms |
| Two words | 40 ms | The newest episodes of all shows | 85 ms |
| The books of one author or series | 6 ms | Episodes of all shows with three words | 100 ms |
| Authors | 590 ms | The episodes of the largest show | 82 ms |
| Series | 120 ms | That show itself | 19 ms |
| Continue Listening | 15 ms | Continue Listening | 43 ms |
| One book | 1 ms | One episode | 2 ms |

Custom and generic plans pick the rows of a page in the same way and differ only in how they join these.

Almost all of the time goes into the question whether a file of each title is there: `library_file_index` knows that, and a book costs about 10 µs. Each list therefore answers its rows and its total from one pass over the titles (`count(*) OVER ()`). Two queries took up to 470 ms for the books by title or author, and 830 ms for the authors. Only a page behind the last one, which has no row, asks for the total again.

The list of shows by their newest episode reads the newest one of each show from `idx_podcast_episodes_show_id_published_at`. That takes 12 ms. `max()` over the episodes of each show took 640 ms.

A search without words adds no condition: with an empty list of patterns the planner expects few rows.

Episodes of feeds cost less, because nobody has to ask for the file of an awaited one. With 50,000 episodes in 480 shows, of which 48,000 were awaited and the largest show had 3,229, on a machine that did little else: the newest episodes of all shows took 33 ms, three words 31 ms, the largest show 9 ms, the shows 9 to 14 ms and Continue Listening 16 ms. The sums of the storage limit took 5 and 8 ms.

## Queries

`AudiobookCatalogQuery` answers the administrators' list, one book and the review list. `PodcastCatalogQuery` answers the same for podcasts. With the data of the [query plans](#query-plans) above, the list of books took 204 ms, that of shows 55 ms, the episodes of the largest show 24 ms and the review list of podcasts 36 ms. The queries of an import use the indexes on book, digest, audio digest and import folder. The index on the import folder is ordered by bytes (`text_pattern_ops`), so that the question whether books lie below a folder is a range.

## Lock Order

| Transaction | Locks |
|-------------|-------|
| Import | Shared advisory lock of the library's imports; the library's row `FOR KEY SHARE`; the advisory lock of its audiobooks; the file-index rows of the message `FOR SHARE`, in the order of their paths; the books whose files change `FOR UPDATE`, in the order of their IDs; the positions in them, in the order of books and members; books; files; positions; emptied books; chapters |
| Cover | The library's row `FOR KEY SHARE`; the advisory lock; the new image; the book |
| Correction | The library's row `FOR KEY SHARE`; the advisory lock; the book; a join or a split as an import from the changed books on |
| Import of podcasts | The same up to the file-index rows; then the shows; the episodes; the chapters; the emptied shows, in the order of their IDs, each with the choices for it |
| New subscription | The library's row `FOR KEY SHARE`; the advisory lock; the member's row `FOR SHARE`; the advisory lock of the member's subscriptions; the show; the feed; the episodes; their enclosures |
| Bringing a list | The library's row `FOR KEY SHARE`; the advisory lock; the member's row `FOR SHARE`; the advisory lock of the member's subscriptions; the awaited subscriptions |
| Turn of a list, its outcome, and its end | The member's row `FOR SHARE`; the advisory lock of the member's subscriptions; the awaited subscriptions. A statement for several of them passes those that the deletion of their library holds |
| Reading a feed, each part | The library's row `FOR KEY SHARE`; the show `FOR NO KEY UPDATE`; the episodes; their enclosures; the feed |
| A feed that moved to another address | The library's row `FOR KEY SHARE`; the advisory lock; the show `FOR NO KEY UPDATE`; the feed |
| Arrival of a file, or its removal for room | The library's row `FOR KEY SHARE`; the show `FOR NO KEY UPDATE`; the enclosure and the episode; the file index; the chapters |
| Correction of a show or an episode | The library's row `FOR KEY SHARE`; the advisory lock, shared and only when the server does not keep the library; the show `FOR NO KEY UPDATE`; the episode |
| End of a subscription, its feed | The [lock of the deletions](library.md#locks-of-a-deletion), shared; the library's row `FOR KEY SHARE`; the advisory lock; the show `FOR NO KEY UPDATE`; the feed |
| End of a subscription, each part | The lock of the deletions, shared; the library's row `FOR KEY SHARE`; the show `FOR NO KEY UPDATE`; some episodes `FOR UPDATE`, in the order of their IDs; the file index; the cascade of the episodes. The last part takes the show `FOR UPDATE` instead, and its cascade |
| Position, finished mark, speed | The member's row `FOR SHARE`; the book or the episode `FOR KEY SHARE`; the position |
| Choice for a show | The member's row `FOR SHARE`; the show `FOR KEY SHARE`; the choice |
| Part of the library's [deletion](library.md#deletion-in-parts) | The [lock of the deletions](library.md#locks-of-a-deletion); the library's row `FOR KEY SHARE`; the advisory lock; some books, episodes or emptied shows `FOR UPDATE`, in the order of their IDs; the feeds; the cascade of those titles |
| Account deletion | The member's row; the member's positions, in the order of their books and then of their episodes; the member's choices, in the order of the shows; the feeds that the member added, in the order of the shows |

- `FOR KEY SHARE` on the member would pass the lock that an account deletion holds, and the deletion would then hold positions that the report waits for.
- An import takes the changed books `FOR UPDATE` before their files and positions. A report holds its book while it waits for a position, and for the row of a file when its foreign key is checked. The import locks that row against the check when it gives the file another path, because the path is part of a unique key.
- An import adds no position. An insert checks the foreign key to the member and would wait for a deletion that waits for the positions.
- An import of podcasts locks no position, because an episode takes its positions with it. A report holds one episode and then waits for nothing that the import holds.
- Who adds or moves a podcast locks the library before the member. A sign-in locks the member's row too, and would otherwise wait as long as the request waits for the library.
- A job that works on one show of a library that the server keeps locks that show and not the library (`PodcastRepositoryInterface::lockShow()`), so members subscribe meanwhile. In a library of files an import moves episodes between shows, and `lockShow()` shares the advisory lock there.
- [`SpokenAudioAccountDeletionLock`](../../../src/SpokenAudio/Infrastructure/Doctrine/SpokenAudioAccountDeletionLock.php) takes a deleted member's positions and choices before the cascade does, whose order no plan promises.

`AccountDeletionSpokenAudioLockTest` lets a report, a join and a deletion meet in pairs, and a report the import of a renamed folder. `AccountDeletionPodcastLockTest` does the same for reports in episodes, choices, and imports that rename or remove a show, `AccountDeletionSubscriptionLockTest` for a new subscription and the end of one, and `AccountDeletionPodcastListLockTest` for a list, its turns and its end.
