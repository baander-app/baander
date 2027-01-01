---
title: Podcast Feeds - Plan
type: feat
date: 2027-01-01
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Podcast Feeds - Plan

## Goal Capsule

- **Objective:** A household follows podcasts in Bånder by their address alone. New episodes appear by themselves, every episode can be played in the web app, the desktop app and the Android app, and nobody runs another program for it.
- **Means:** The server reads the feeds, fetches the episodes and keeps them in a podcast library that it runs itself (KTD1, KTD2).
- **Authority:** `AGENTS.md`, then this plan's requirements, then its technical decisions. Requirements win on behavior, decisions on mechanism.
- **Execution profile:** One branch, landed on `master` in verified checkpoints, no pull request. Units U1 to U7 are the server and come first. U8 to U11 are the clients and build on the contract of U7.
- **Stop conditions:** A fetch that could reach a private network address, a write into a media folder of the household, or a change to an existing route's answer that an installed client would not understand.
- **Who finishes:** The session that executes the plan lands it, brings baander.test and the installed desktop app to the new revision, and removes the plan with its last unit. The website is deployed only when the owner says so.

---

## Product Contract

### Summary

A member enters the address of a podcast. Bånder adds the show with its picture, description and episodes to a library that it keeps itself, looks for new episodes every hour, and fetches the newest ones ahead. An older episode is fetched when somebody plays it. What exists for podcasts today, such as places, marks, speed, order, search and Continue Listening, works the same for these shows.

### Problem Frame

Podcasts in Bånder are files that another program downloaded into a folder. A household without such a program sees "No podcasts yet" and the sentence that Bånder does not subscribe to podcasts itself. The import of files already keeps the address of the feed and the ID of each episode, for the step that this plan takes.

### Key Decisions

- **The server fetches the episodes, and the apps play them from it.** Places, chapters, conversion and the privacy of each listener then work as for every other recording; the publisher sees one server. Governs R12, R16, R20.
- **A show belongs to a library and not to one member.** Bånder's libraries are shared and access is given per library, so a show is seen by everybody who can open it. Governs R5, R18.
- **Every episode of the feed is listed, up to the newest 5,000, and only the newest few are fetched ahead.** A feed can have thousands of episodes, of which a household hears a few. Governs R12, R13.
- **Every account may subscribe until an administrator takes that away.** This is the rule for saving films offline too. Governs R7.

### Requirements

**Subscribing**

- R1. A member subscribes to a podcast by entering an address, in the web app, the desktop app and the Android app on phones and tablets. The address of a web page that names its feed works as well as that of the feed.
- R2. The show is there when the dialog closes, with title, author, description, picture and its newest episodes. Older episodes follow without another action.
- R3. An address whose feed the library has already leads to that show and adds nothing.
- R4. A refusal says what is wrong and what to do about it: no address, no answer, no podcast at the address, an address that needs a name and a password, a name without a public address, an account that may not subscribe, or one that has as many subscriptions as the server allows.
- R5. Before a member subscribes, the dialog says that everybody who can open the library will see the podcast.
- R6. The member who subscribed and every administrator can end a subscription. After a question, the show goes with its episodes, their files and everybody's places in them.
- R7. An administrator can take the right to subscribe from an account. Guests never have it.

**New episodes**

- R8. Bånder looks for new episodes by itself, every hour for a show that had one in the last 30 days, and more rarely for others.
- R9. An episode is known by the ID that its feed gives it. A change of its title, date, notes or file in the feed reaches Bånder and makes no second episode, and an episode that the feed no longer lists stays.
- R10. Bånder follows a feed that moved. One that does not answer is tried again in growing intervals, and the page of the show says since when it has not answered. A feed that its publisher took away is no longer asked, and the show stays.
- R11. What an administrator corrected stays when the feed changes.

**Playing**

- R12. Every episode can be played. When its file is not on the server, the player says that it is getting the episode, shows how far it is, and plays as soon as the file is there. Playing something else ends the wait.
- R13. The newest episodes of each show are fetched ahead. The number is a server setting, three at first.
- R14. Places, finished marks, speed, order, search and Continue Listening work for an episode whether its file is on the server or not.
- R15. An episode that cannot be fetched says why in the player and offers another try.

**Storage**

- R16. Bånder keeps the files in its own storage and never writes into a media folder. A server setting limits them, 50 GB at first. When the limit is reached, the files that nobody has heard for the longest time go; the episodes stay in the lists with everybody's places and are fetched again when somebody plays them.

**Administration and privacy**

- R17. The address of a feed is shown to administrators and to the member who subscribed, and to nobody else. No log, error message or other answer contains it, because the address of a paid podcast can hold the subscriber's key.
- R18. An administrator creates a podcast library that Bånder keeps itself, without naming a folder, in the web app, the desktop app or on the console. Access to it is given as to any other library. A scan of it looks for new episodes of all its shows at once. Deleting it deletes its files.
- R19. The administrators' pages of podcasts show each feed's state: when it was read last, when it is read next and what went wrong.
- R20. The server asks only public addresses over HTTPS, and tells them nothing about who listens.

### Acceptance Examples

- AE1. **Covers R1, R2.** Given a feed of 900 episodes, when a member subscribes with its address, then the show opens with its newest 200 episodes, and all 900 are listed after the next minutes.
- AE2. **Covers R1.** Given the address of a podcast's web page with a link to its feed, when a member subscribes with it, then the show of that feed is added.
- AE3. **Covers R9.** Given an episode whose title the publisher corrected and whose file has a new address, when the feed is read, then the same episode has the new title, and a member's place in it is unchanged.
- AE4. **Covers R12.** Given an episode without a file, when a member presses Play, then the player shows "Getting the episode…" with a percentage and plays from the member's place when the file is there.
- AE5. **Covers R16.** Given a limit of 1 GB that is reached, when a new episode is fetched, then the file goes that nobody has heard for the longest time, its episode stays listed, and a place in it is still there after it was fetched again.
- AE6. **Covers R17.** Given a member who did not subscribe, when they open the show, then no answer that their app gets contains the address of the feed or of an episode's file.
- AE7. **Covers R4, R20.** Given the address `https://media.baander.app/feed` whose name leads to 192.168.1.10, when a member subscribes with it, then the server asks nothing there and says that it found no public address under this name. A name that leads nowhere gets the same answer, so that nobody learns which names exist inside.
- AE8. **Covers R10.** Given a feed that answers 404 for a week, when a member opens the show, then it says since when the feed has not answered, and its episodes with files still play.

### Success Criteria

- From pressing Subscribe to hearing the newest episode of a show takes less than 30 seconds on a connection of 50 Mbit/s and an episode of 50 MB, with an idle worker.
- A server with 100 subscriptions that have nothing new makes at most 100 small requests an hour and does no other work for them.

### Scope Boundaries

#### Deferred to Follow-Up Work

- **Following the feed of a show on the disk.** The show would have files in the household's folder and others in Bånder's storage, with two sources for its description. It needs rules for both, and subscribing to the same feed beside it works meanwhile.
- **A list of subscriptions from another program (OPML).** Useful when somebody moves to Bånder; it only repeats what one address does.
- **Searching a directory of podcasts.** A directory tells another company what the household looks for. The owner decides that.
- **Chapters and transcripts that a feed links to.** The chapters inside of the audio files are read already.
- **Notifications about new episodes, and listening offline on a device.**
- **Sharing an address from another Android app to Bånder.** It can be pasted into the sheet.
- **Subscribing in the TV modes.** Shows that are there play in the desktop app's TV mode. Typing an address with a remote is a poor way to add one.
- **Podcasts for Subsonic clients**, which see no podcast today.

#### Considered and not built

- **Playing while the file still arrives.** The player would wait for parts that are not there, and a conversion needs the whole file. The newest episodes are there before anybody asks. Evidence that members wait for long would change this.
- **Feeds with a name and a password.** They are rare beside addresses that hold a key, and storing passwords needs its own design.
- **Asking a feed at the press of a button.** An hourly look is enough for episodes that come once a week; an administrator has the scan.
- **A limit per show and a limit per publisher's server.** One worker asks one feed after the other.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A library that the server keeps.** `libraries` gets the column `kept` (false for all others). Such a library is of type `podcast`, and its folder is `<storage volume>/podcasts/<public ID>`, which the server makes. Playing confines every file to the folder of its library and asks the file index whether it is there, so fetched files need no second way to be found, signed or converted. A second root for an ordinary library would need one in each of these places.
- KTD2. **An episode without a file is an episode.** `AudioCondition` gets `awaited`. Such a row has no path, an empty digest and the size 0, which a check holds to this condition alone. Its `length_ms` is the one that the feed states, or null when nobody states it; once a file was measured, that length stays when the file goes. One row per episode keeps places, marks, search, order and live updates as they are. A table of feed entries beside the episodes would need a union in every list and a move of places when a file comes.
- KTD3. **Two new tables in SpokenAudio.** `podcast_feeds` has one row per show: address, member who added it, ETag, last modification, last and next reading, failures in a row, since when it fails, reason, whether it was taken away. `podcast_enclosures` has one row per episode of a feed: the feed's ID for it, address, type, stated size, and the state of its file (`none`, `asked`, `fetching`, `kept`, `failed`) with bytes, attempts, reason, and when it was asked for and kept. Unique keys: a feed's address within a library, as the SHA-256 of its normalized form, and an episode's ID within a show, as the SHA-256 of it. An entry without an ID is known by the address of its file.
- KTD4. **Downloads in `baander-http-client`.** A new class follows up to ten redirects, because the files of podcasts usually pass several counting services, and sends each hop through `PublicDestinationPolicy` with the hop's own host. It writes to a file under a limit of bytes and time and hands out the final address and the validators. A name that leads nowhere and one that leads inside are one refusal, as `PublicDestinationPolicy` has it. It goes on with a part at the address that answered last (`Range` with `If-Range`), because another way through the counting services can lead to a file with other advertisements, and begins anew when that address has no such file any more. It turns `http:` into `https:` and asks nothing else of an address that has no HTTPS. `PublicHttpClient` and its limit of 30 seconds stay as they are.
- KTD5. **Feeds are read with `XMLReader` from a temporary file.** At most 32 MiB after decompression, no document type declaration, no network access, the newest 5,000 entries. Memory stays the same for a feed of any size. A show keeps at most 10,000 episodes: beyond that the oldest go that have no file and no place of a member, since a feed can give its entries new IDs at each reading. Texts pass `OutsideText` and the limits that files have. The reader is a plain class with the feed's bytes as input and facts as output, tested with fixtures alone. Of a web page only the first MiB is read, by a class of its own that looks for links and builds no tree.
- KTD6. **Subscribing reads the feed within the request.** It has 15 seconds and files the newest 200 episodes in one transaction, so that R2 holds without a state for shows that do not exist yet. A message reads the rest. Only a reading that filed every entry stores the ETag and the last modification, so this message gets the whole feed and not the answer that nothing changed. The picture is fetched after the commit and its failure is logged, not answered.
- KTD7. **Due feeds come from one scheduled job.** It runs every 15 minutes, takes feeds whose `next_check_at` has passed in the order of an index, and sends one message for each. The next reading is after 1 hour when the newest episode is at most 30 days old, 6 hours up to 180 days, and 24 hours otherwise, each shifted by up to a tenth so that feeds do not stay in step. Conditional requests spare the body, and one reading takes at most 15 seconds. After a failure the interval doubles up to 24 hours. Status 410, or 404 since 30 days, ends the readings; a scan asks once more. A permanent redirect and `itunes:new-feed-url` change the stored address when a podcast answers there.
- KTD8. **Files are fetched one after the other in turns.** A message with a round token (`WorkRounds`) works on the file that a member waits for, then on those to have ahead, for at most 45 seconds, and sends the next turn, so that scans and mail are not held up for the length of a large file. Among the files that members wait for, and then among the others, a turn takes the one whose last turn is longest ago. A turn that brings less than 1 MiB counts as a failed attempt, so a publisher that trickles ends with the reason `too_slow` and does not hold the queue. Some hosts answer each request with another file and send no part of one. When a turn had to begin anew although a part was there, that file gets one turn of up to 12 minutes, which is less than the 15 minutes for which a round is held, and running out of it counts as a failed attempt. During a turn the partial file is locked, so two rounds never write into it. A turn that finds nothing ends its round and looks once more, and the job of KTD7 starts a round when asked files are there and none runs. The partial file keeps its bytes between turns. A file counts as kept only in the transaction that also changes its episode, and that transaction checks that the row still has the state and the address with which the turn began.
- KTD9. **An arrived file goes through the import's own readers.** `AudioPreparation` measures it, reads chapters and the embedded picture, and computes both digests before the transaction. The feed wins over tags for every fact; tags give what the feed does not say. An arrival stores the picture of its episode alone: the cover of a show with a feed is that of the feed or the one that an administrator chose, never the one that most episodes carry, so `PodcastCovers` leaves such a show out. Within the transaction the order is the import's: library row `FOR KEY SHARE`, advisory lock, file index, show, episode, chapters.
- KTD10. **Room is made before each file.** The limit counts kept and partial files. Files go in the order of the last time that somebody heard, asked for or received them. One that was heard within the last day stays, and one that a member asked for stays for an hour after it came; one that was fetched ahead has no such time. When nothing may go, the round ends, a member who waits is told that the storage is full, and the job of KTD7 tries again. One GiB of the disk always stays free. A file may have at most 2 GiB.
- KTD11. **A new contract beside the old one.** The answers about episodes get `file` with its state, and lists contain episodes that have none. `POST /api/podcasts/episodes/{publicId}/file` asks for it and `GET` answers state and percentage. `GET /api/spoken-items/{publicId}` answers 409 with the reason `file_awaited` for such an episode. A client asks, samples once a second while a member waits, and then starts as today. Progress is not a live update, because only the one who waits sees it. A member can start 30 fetches an hour, so that nobody fills the storage alone. The answer about a show gets the day since which its feed has not answered. The sampling and the texts belong to the client core.
- KTD12. **Settings.** `podcast.subscribe` per account (administrators edit it, true at first), `podcast.storage_gib`, `podcast.ahead` and `podcast.max_subscriptions` (per account, 100 at first) for the server. The last is checked in the transaction that subscribes, under an advisory lock for the member, as for playlists. The check of the right is a service like `DownloadPermission`.
- KTD13. **Locks.** Subscribing and ending a subscription lock the member's row `FOR SHARE` before anything else, then follow KTD9. Before it deletes the show, ending one locks the episodes of the show `FOR UPDATE` in the order of their IDs, the places in them by episode and member, the choices for the show, and the feed's row. Who subscribed is read without a lock. `podcast_feeds.added_by` is set to null when the account goes, so the deletion of an account locks those rows too, in `SpokenAudioAccountDeletionLock` behind the choices and in the order of shows. Each pair that can meet gets a race test. The shows that the account added stay, because others hear them; the question before the deletion and the operator guide say so, and that an administrator can end them.

### High-Level Technical Design

```mermaid
flowchart LR
  subgraph Clients
    W[Web] --- C[Client core: desktop, Android]
  end
  subgraph Web server
    S[Subscribe: read feed, file newest 200]
    A[Ask for a file, answer state]
    P[Play as today]
  end
  subgraph Worker
    J[Job every 15 min: due feeds] --> R[Read feed, file entries]
    R --> Q[(enclosures asked for)]
    T[Fetch turn, 45 s] --> Q
    T --> M[Make room]
    T --> N[Arrival: measure, digest, file]
  end
  Clients --> S & A & P
  S --> R
  A --> Q
  R -->|conditional GET| F[Publisher]
  T -->|Range GET| F
  N --> D[(storage/podcasts)]
  P --> D
```

State of an episode's file:

```mermaid
stateDiagram-v2
  [*] --> none: entry in the feed
  none --> asked: among the newest, or somebody plays it
  asked --> fetching: its turn
  fetching --> asked: turn over, the part stays
  fetching --> kept: measured and filed
  fetching --> failed: refused, too large, not audio, or attempts used up
  failed --> asked: somebody tries again
  kept --> none: room needed, or the file is gone
```

### Assumptions

- The owner wants podcasts to work without an outside account, directory or program, as the rest of Bånder does.
- Members of a household may see each other's podcasts, as they see each other's music. Who wants a podcast apart asks an administrator for a second library.
- Most feeds and files are reachable over HTTPS, also those that still state `http:`.
- The volume `storage` is writable in the web server and in the worker in each deployment profile.

### Sequencing

U1 and U2 are independent. U3 needs neither. U4 needs all three, U5 and U6 need U4, U7 needs U3 and U6. The clients start when U7 has the OpenAPI description, U8 and U9 at once, U10 and U11 after U9. U12 closes.

### Risks

| Risk | What keeps it small |
|---|---|
| A member uses the server to reach something | Every hop passes `PublicDestinationPolicy`; refusals do not tell what answered; the redirect tests include a public host that points inside |
| A crafted feed or file | Limits of KTD5 and KTD10, no document type, texts cut as for files, FFprobe runs as for files of a library |
| A long file, or a slow publisher, holds the only worker | Turns of 45 seconds that go around, and an end for those that bring nothing (KTD8) |
| A publisher's file reaches FFprobe and the tag readers without anybody's action | They read it as they read files of a library, with its list of formats and without network protocols; the threat model names the difference that nobody of the household chose the file |
| Lists become slow, because episodes without a file count | Measured with the 50,000 episodes of the last measurement, before and after (U7) |
| Advertisements that the publisher inserts change the length of a file that is fetched again | Places are kept as time; the file's own length is measured each time |
| A publisher gives all episodes new IDs | An entry whose ID is unknown takes the episode of the same show with the same file address, then with the same title and day, when that one is not in the feed any more |

---

## Implementation Units

| Unit | Title | Main places | Needs |
|---|---|---|---|
| U1 | Downloads from public addresses | `packages/baander-http-client` | - |
| U2 | Libraries that the server keeps | `src/Library`, migrations, admin console | - |
| U3 | Feeds and episodes without a file | `src/SpokenAudio`, migrations | - |
| U4 | Subscribe and end a subscription | `src/SpokenAudio` | U1, U2, U3 |
| U5 | New episodes | `src/SpokenAudio`, scheduler | U4 |
| U6 | Fetching and storage | `src/SpokenAudio` | U4 |
| U7 | What members read and play | `src/SpokenAudio`, `src/Media`, `openapi.json` | U3, U6 |
| U8 | Web app | `ui/web` | U7 |
| U9 | Client core | `packages/baander-client-core` | U7 |
| U10 | Desktop app | `ui/qt` | U9 |
| U11 | Android app | `ui/android` | U9 |
| U12 | Manuals, website, roadmap | `docs-book`, `ui/site` | U8, U10, U11 |

### U1. Downloads from public addresses

- **Goal:** One class that fetches a public address into a file, across hosts and with limits.
- **Requirements:** R20, R12, R4.
- **Dependencies:** none.
- **Files:** `packages/baander-http-client/src/PublicDownload.php` and its result and failure types, `packages/baander-http-client/tests/PublicDownloadTest.php`, `packages/baander-http-client/README.md`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`.
- **Approach:** KTD4. The failure type names its kind (not public, no answer, status, too large, time used up) and never an address. Only `Accept` and `User-Agent` are sent beside the validators.
- **Patterns to follow:** `PublicHttpClient::request()` for pinning and time budgets, `ClientJwksFetcher` for an address that somebody typed, the package's fake DNS resolver in tests.
- **Test scenarios:**
  - A file arrives through three redirects over three hosts, and its final address and validators are in the result.
  - Each hop is resolved and pinned: a second hop that leads to 127.0.0.1, 10.0.0.1, 169.254.169.254, `::1` or an IPv4-mapped address is refused and nothing is sent there.
  - The eleventh redirect, a redirect without `Location`, one to `ftp:` and one to another port are refused.
  - `http:` is asked as `https:`, also as the target of a redirect.
  - A body longer than the limit ends at the limit, with and without `Content-Length`, and the partial file is not larger.
  - A second call with 1,000 bytes there asks the last address for `Range: bytes=1000-` with `If-Range`. An answer 206 is appended; an answer 200 begins anew; a 206 with another range, a 403 and a 404 say that the file has to be fetched from its first address.
  - The time budget ends a transfer that goes on slowly, and the bytes that came stay.
  - A 304 answer to validators leaves the target file alone.
- **Verification:** The package's tests pass, and no message of a failure contains a part of an address.

### U2. Libraries that the server keeps

- **Goal:** An administrator creates a podcast library without a folder; the server makes, scans and deletes it.
- **Requirements:** R18, R16.
- **Dependencies:** none.
- **Files:** `migrations/` (column `kept`), `src/Library/Domain/Model/Library.php` and `LibraryState.php`, `CreateLibraryCommand` and its handler, `ScanLibraryHandler`, `DeleteLibraryHandler`, a new port `KeptLibraryInterface` in `src/Library/Application/Port`, `CreateLibraryRequest`, library resources, `src/Library/Interface/Console/CreateLibraryCommand.php`, `tests/Unit/Library`, `tests/Functional/Library`, `tests/Integration/AdminCliParityTest.php`.
- **Approach:** KTD1.
  1. `CreateLibraryRequest` takes `kept: true` without a path, and refuses it with a path or with another type. The console command has `--kept`.
  2. The handler makes the folder before it saves the row, with a mode that the worker can write.
  3. `ScanLibraryHandler` hands a kept library to the port under the same claim, and never to the directory scanner, which would file its files a second time.
  4. The deletion removes the folder after the commit. A folder that stays because a process ended is removed when the next kept library is created or deleted.
- **Patterns to follow:** `setIntroAnalysisEnabled()` for a rule that holds for one type, `LibraryImagesInterface::deleteFiles()` for files after a commit.
- **Test scenarios:**
  - Creating one makes the folder and answers `kept: true` with no path that a member can see.
  - `kept` with a path, or with the type `music`, is refused with 422.
  - A scan calls the port once and leaves the file index unchanged.
  - Deleting it removes the folder; a rolled back deletion does not.
  - An ordinary library inside of the storage folder is refused, as overlapping roots are.
  - `app:library:create 'Podcasts' podcast --kept` does the same as the route.
- **Verification:** `tests/Functional/Library` and the parity test pass, and a kept library can be created and deleted on a trial server.

### U3. Feeds and episodes without a file

- **Goal:** The schema, the model and the reader that turn a feed into a show with episodes.
- **Requirements:** R9, R11, R14, R17.
- **Dependencies:** none.
- **Files:** `migrations/` (KTD2, KTD3, the sources `feed` and `seen` of a date, triggers with the new columns), entities and `SpokenAudioForeignKeys`, `src/SpokenAudio/Domain/Model/PodcastFeed.php`, `PodcastEnclosure.php`, `PodcastEpisode.php`, `src/SpokenAudio/Infrastructure/Feed/FeedReader.php`, `src/SpokenAudio/Domain/Service/FeedMatching.php`, `src/SpokenAudio/Application/Service/FeedFiling.php`, `PodcastRepository`, `tests/Fixtures/Podcasts/feeds/`, `tests/Unit/SpokenAudio`, `tests/Integration/SpokenAudio`, `tests/Fixtures/LiveUpdates/capture-sources.json`.
- **Approach:** `FeedReader` gives `FeedFacts` with a list of entries; `FeedMatching` says which entry is which episode (R9 and the last row of the risks); `FeedFiling` writes show, episodes and enclosures in one transaction with the locks of KTD9, as one statement per table and not one per episode. A show of a feed has no folder. Every text goes through `WebAddress::withoutFeed()` for each address that can hold a key: the one that was typed, the one behind the redirects, the one before a move, the one that the feed names for itself, and that of the entry's file.
- **Execution note:** Write the fixtures and the reader's tests first. Use sample feeds of our own with Danish names, and the shapes that real feeds have.
- **Test scenarios:**
  - RSS 2.0 with the iTunes tags: title, author, description without markup, picture, and per entry title, date, season, number, length in the forms `3723`, `62:03` and `1:02:03`, notes, ID, file address, type and size.
  - `content:encoded` is taken when it is longer than `description`. An entry without a file, and one whose file is a video or a PDF, is left out.
  - A feed in ISO-8859-1, one with a byte order mark, and one with `&nbsp;` in a text.
  - A document type declaration, an entity that expands, an external entity, and a document that ends in the middle: refused, or read up to there, with no request and no more memory than for a small feed.
  - An Atom feed and an HTML page are told apart from a podcast.
  - **Covers AE3.** A new title, date and file address of a known ID change the episode and keep its public ID.
  - All IDs change at once: episodes are found by file address, then by title and day.
  - An episode that left the feed stays. An entry whose date is missing or more than a day in the future gets the time at which it was first seen, with the source `seen`. It takes the days out of the order of its show no more than any other, and is no case for review.
  - A corrected title stays when the feed's title changes.
  - 5,000 entries are filed within a second in PostgreSQL, and the 5,001st is left out.
  - Neither the address of the feed nor that of the episode's file is in a stored text whose original names them.
  - A feed whose entries have new IDs, files and titles at each reading leaves at most 10,000 episodes, and those with a place stay.
- **Verification:** The migration runs up and down on a copy with data, and the live-update capture tests know the new columns.

### U4. Subscribe and end a subscription

- **Goal:** The two actions with their rules, and the right to use them.
- **Requirements:** R1, R2, R3, R4, R5, R6, R7, R17.
- **Dependencies:** U1, U2, U3.
- **Files:** `SubscribeToPodcastCommand`, `EndPodcastSubscriptionCommand`, `ReadPodcastFeedCommand` with codec, and handlers, `config/packages/messenger.php`, `src/SpokenAudio/Application/Service/FeedAddress.php`, `src/SpokenAudio/Infrastructure/Feed/FeedLink.php`, `SubscriptionPermission.php`, `SpokenAudioSettingDefinitions`, `src/SpokenAudio/Interface/Controller/PodcastSubscriptionController.php`, `ScopeRouteMap`, `SpokenAudioAccountDeletionLock`, `docs-book/part-1-operator-guide/configuration/server-settings.md`, `tests/Functional/SpokenAudio/PodcastSubscriptionTest.php`, `tests/Integration/SpokenAudio/PodcastSubscriptionRaceTest.php`.
- **Approach:** KTD6, KTD12, KTD13.
  1. `GET /api/podcasts/subscriptions` answers the member's own subscriptions with address and state, whether the member may subscribe, and the kept libraries that they can open.
  2. `POST` takes address and library. It normalizes the address (`feed:`, `pcast:`, `itpc:` and a missing scheme become `https:`), fetches, and when the answer is a page, fetches the feed that its first `link rel="alternate"` with the type of a feed names, once and through `PublicDownload`.
  3. It answers 201 with the show, or 200 with the show that has the feed already.
  4. `DELETE /api/podcasts/shows/{publicId}/subscription` ends it. Files go after the commit. It and the list look at the member's present access to the library first: a show outside of it answers 404, also to the one who subscribed.
  5. The three routes are first-party routes in `ScopeRouteMap`, because they answer and take addresses that can hold a key. An app with the scope `library` gets `insufficient_scope`.
  6. Each refusal has a code of its own, which the clients turn into a sentence. Ten attempts a minute and member.
- **Patterns to follow:** `DownloadPermission`, `MetadataSearchController::spend()` for the limit, `RacesAccountDeletion` in `tests/Fixtures`.
- **Test scenarios:**
  - **Covers AE1.** The answer has the show, and 200 of 900 episodes are there; the message for the rest is sent. After it was handled all 900 are there, also from a server that sends an ETag and answers 304 to it.
  - **Covers AE2.** A page with a link to its feed; a page with two takes the first; a page that links to a page is refused, and so is one that links to a private address, without a request there. A page of 32 MiB with a million nested elements takes no more memory than a small one.
  - **Covers AE7.** A name with a private address is refused, and no request is sent.
  - The same feed twice, also with another spelling of its host and with `http:`, leads to one show. Two members at the same moment get the same show.
  - A member without the right, a guest, a member without access to the library and a library that is not kept are refused, each with its own code.
  - Ending it: by the one who subscribed, by an administrator, and not by another member. Places, marks and files are gone. One who subscribed and lost access to the library gets 404, and the show stays.
  - The 101st subscription of an account is refused, also when two are sent at once.
  - A delegated token with the scope `library` is refused on the three routes.
  - **Covers AE6.** No answer to another member, no log line and no failed message has the address.
  - Races: subscribing and ending against the deletion of the account and against a reading of the feed.
- **Verification:** The functional and race tests pass, and the race tests fail without the locks.

### U5. New episodes

- **Goal:** Feeds are read by themselves.
- **Requirements:** R8, R9, R10, R18, R19.
- **Dependencies:** U4.
- **Files:** `ReadDueFeedsCommand` with codec and handler, the handler of `ReadPodcastFeedCommand` from U4, `src/SpokenAudio/Domain/Service/FeedSchedule.php`, a migration that inserts the job, the implementation of `KeptLibraryInterface`, administered show resource and `app:podcast:show`, `tests/Unit/SpokenAudio/FeedScheduleTest.php`, `tests/Integration/SpokenAudio/FeedReadingTest.php`.
- **Approach:** KTD7. `FeedSchedule` is a pure rule: what happened and when gives the next time. New entries among the newest `podcast.ahead` are asked for in the same transaction. The picture is fetched again only when its address changed.
- **Patterns to follow:** `SyncDueRadioCountriesCommand`, `Version20261231110000.php` for the job.
- **Test scenarios:**
  - A 304 answer changes only the times, and sends nothing to clients.
  - A new entry appears in the list, and its file is asked for.
  - The intervals of KTD7 at 29, 31, 179 and 181 days; the doubling after failures and its end at 24 hours; the return to normal after a success.
  - Status 301 and `itunes:new-feed-url` change the address only when a podcast answers there. A new address that another show has leaves both as they are and is logged without addresses.
  - **Covers AE8.** 404 for 30 days and 410 end the readings, and a scan asks once more.
  - A scan makes all feeds of the library due and ends its claim when the messages are sent.
  - A message that is delivered twice reads the feed once within its turn.
- **Verification:** On a trial server with a local sample feed, an entry that is added appears without an action.

### U6. Fetching and storage

- **Goal:** Files come, count and go.
- **Requirements:** R12, R13, R15, R16.
- **Dependencies:** U4.
- **Files:** `FetchEpisodesTurnCommand` with codec and handler, `src/SpokenAudio/Application/Service/EpisodeArrival.php`, `EpisodeStorage.php`, `src/SpokenAudio/Infrastructure/EpisodeFiles.php`, `PodcastCovers.php`, `ShowDescription.php`, `tests/Unit/SpokenAudio/EpisodeStorageTest.php`, `tests/Integration/SpokenAudio/EpisodeArrivalTest.php`.
- **Approach:** KTD8, KTD9, KTD10. The file name is the episode's public ID with an extension of its measured format, so nothing of a feed is in a path. A partial file has its own extension and is removed after a day without a turn. Asking for a file starts a round when none runs. Subscribing asks for the newest `podcast.ahead` episodes as a later reading does.
- **Patterns to follow:** `RecognizePagesTurnHandler` with `WorkRounds`, `StorageRoom`, `PodcastIngest` from preparation to covers.
- **Test scenarios:**
  - An asked file is fetched in three turns and filed once: file index, both digests, length, chapters, cover.
  - The feed says title and date, the tags say others: the feed's are kept. The tags have chapters: they are there.
  - The one that a member waits for comes before those to have ahead.
  - A host that always answers 200 with another ETag and needs longer than one turn: the file arrives in one long turn.
  - The show keeps the feed's picture after an arrival with another embedded picture, and after one without any.
  - The worker dies within a turn: the job starts a round after the former one has lapsed. A file that is asked for while the last turn ends is fetched.
  - The file address changes in the feed during a fetch: the turn files nothing and begins with the new address.
  - The worker ends between the download and the transaction: the next turn files the file and does not fetch it again.
  - Not audio, damaged, larger than 2 GiB, status 403 or 404: the state is `failed` with its reason at once. No answer, a server error and a turn without progress: after three attempts. Asking again begins anew.
  - A server that trickles beside one that answers: the files of the other one arrive in between.
  - A member who asked for more than the storage holds: a second member still gets an episode.
  - **Covers AE5.** The limit: the file heard longest ago goes, one heard today stays, and with nothing to remove the fetch waits with the reason `storage_full`.
  - A kept file that is no longer on the disk makes its episode `awaited` again when somebody plays it.
  - Races: a file that is removed while it is asked for, and an arrival against the end of the subscription.
- **Verification:** A file of 300 MB from a local server that sends 5 MB a second arrives, and a scan that was queued meanwhile runs between two turns.

### U7. What members read and play

- **Goal:** Lists, details, playing and places know episodes without a file.
- **Requirements:** R10, R12, R14, R15, R17, R19.
- **Dependencies:** U3, U6.
- **Files:** `PodcastRows.php`, `MemberPodcastQuery.php`, `PodcastCatalogQuery.php`, `EpisodeTimelineQuery.php`, `PlayableItems.php`, `src/Media/Application/Port/SpokenItemsInterface.php`, episode resources and controllers, `ScopeRouteMap`, `openapi.json`, generated client, `tests/Functional/SpokenAudio`, `tests/Fixtures/LiveUpdates/capture-sources.json`.
- **Approach:** KTD11. One constant says which episodes a member sees: awaited ones of a feed, and readable ones that the file index has. A place in an episode without a file is accepted with the length that the feed states. An episode whose length nobody states has none in the answers, and gets its last minute only from the file. The two routes for a file need the scope `library`, as playing does.
- **Test scenarios:**
  - Shows, episodes, Continue Listening and search list awaited episodes in the order of the others, and a show that has no other.
  - A library on the disk answers as before, byte for byte but for the new field.
  - **Covers AE4.** Asking answers 202 and then the percentage, 409 `file_awaited` until the file is there, and the item afterwards.
  - Marking an awaited episode as finished and as not finished.
  - An episode whose length nobody states answers none, in a list and with a place.
  - Who may not open the library gets 404 for state and request alike.
  - The 31st fetch that a member starts within an hour is refused with 429; asking for one that is on its way does not count.
  - **Covers AE8.** The show answers the day since which its feed has not answered, and nothing after a success.
  - Lists with 50,000 episodes of which 48,000 are awaited stay within twice the times in `docs-book/part-2-developer-guide/contexts/spoken-audio.md`.
- **Verification:** The OpenAPI drift check and the generated client are current, and the measured times are in the developer guide.

### U8. Web app

- **Goal:** Subscribe, see the state, wait for a file, end a subscription.
- **Requirements:** R1 to R7, R10, R12, R15, R18, R19.
- **Dependencies:** U7.
- **Files:** `ui/web/src/features/podcasts` (`SubscribeDialog`, `services/play-episode.ts`, pages, `lib/podcast-text.ts`, live descriptors and coverage), the player's loading state in `ui/web/src/features/spoken-audio`, the dialog that creates a library and the administrators' pages in `ui/web/src/features/admin`, tests beside them, `ui/web/tests/e2e/audiobooks/podcasts.spec.ts`.
- **Approach:** The header of Podcasts has the button "Subscribe" with a word and no icon, for who may subscribe and has a kept library. The dialog has one field, "Address of the podcast", a choice of the library when there are several, and the sentence of R5. The page of a show says "Not reached since 24 December" only when that is so, and has "End subscription" in its menu. Empty pages say how to subscribe, or that an administrator creates the library.
- **Patterns to follow:** `CorrectionDialog` for a field with a refusal beside it, `redirect-uri-rules.ts` for a hint before the server decides, `ui/DESIGN.md` and `ui/ICON-GUIDE.md`.
- **Test scenarios:**
  - Each refusal of R4 has its sentence at the field, and what was typed stays.
  - Subscribing closes the dialog and opens the show; for a known feed too.
  - **Covers AE4.** Play on an awaited episode shows the wait with a percentage, plays when it is there, and another choice ends the wait. Two quick presses ask once.
  - A failed fetch offers "Try again". A full storage says so.
  - An episode without a length shows none, and not one minute.
  - No button for a guest, for a member without the right, and without a kept library.
  - Ending asks first and names what goes.
  - The dialog and the wait are read out by a screen reader, and the focus returns to the button.
  - In Chromium, Firefox and WebKit: subscribe to the sample feed, play its newest and an old episode.
- **Verification:** Unit, type and lint checks pass, and the audiobooks browser suite passes in three browsers.

### U9. Client core

- **Goal:** The same rules once for the native apps.
- **Requirements:** R1, R4, R6, R10, R12, R14, R15, R18, R19.
- **Dependencies:** U7.
- **Files:** `packages/baander-client-core/src/app/podcast_names.cpp`, `src/library/podcasts.cpp`, `src/library/listening.cpp`, `src/admin/libraries.cpp`, `src/playback/spoken_player.cpp` and neighbours, `api-routes.json`, `README.md`, `tests/app/podcast_names_test.cpp`, `tests/playback`, `docs-book/part-2-developer-guide` page of the core.
- **Approach:** New names: the state `podcasts.subscriptions` (right, libraries, own subscriptions), the operations `podcasts.subscribe`, `podcasts.endSubscription`, and `podcasts.tryAgain`. `spoken.start` gets the state `getting` with the percentage and its sentence; starting something else, or stopping, ends it. The sentences for the refusals are the core's. `libraries.create` takes `kept` for the type `podcast` and sends no path then.
- **Test scenarios:**
  - Start of an awaited episode: asks, samples each second, and plays from the member's place.
  - Another start, a stop, a sign-out and a lost connection during the wait; the answer that comes late starts nothing.
  - An episode without a length, new and started.
  - A kept library is created without a path, and any other still needs one.
  - Each refusal's sentence. A subscription that succeeds has the lists read again.
  - The next episode of Continue Listening is awaited: the wait is announced, and playing goes on by itself.
- **Verification:** Both test programs, the boundary check and the route check pass.

### U10. Desktop app

- **Goal:** The pages of U8 in the desktop app, and the wait in its TV mode.
- **Requirements:** R1 to R7, R10, R12, R15, R18, R19.
- **Dependencies:** U9.
- **Files:** `ui/qt/qml/desktop/screens/podcasts`, the administrators' library dialog, the player bar, `ui/qt/qml/screens` for the wait on a TV, `ui/qt/tests/qml/tst_desktop_podcasts.qml`, `tst_tv_listening.qml`, `ui/qt/README.md`.
- **Approach:** `DesktopDialog` with `DesktopTextField`. The player bar shows the wait where it shows loading today. The TV mode shows the sentence on the page of the player, without a way to subscribe.
- **Test scenarios:** the scenarios of U8 that are not about browsers; keyboard and screen reader for the dialog; the wait in TV mode, ended with Back.
- **Verification:** All desktop test groups pass in the image with fonts, and a trial with the installed app plays an awaited episode.

### U11. Android app

- **Goal:** The pages of U8 on phones and tablets.
- **Requirements:** R1 to R7, R10, R12, R15.
- **Dependencies:** U9.
- **Files:** `ui/android/app/src/main/kotlin/app/baander/listening`, `strings.xml`, `ui/android/app/src/test/kotlin/app/baander/listening`, stored pictures.
- **Approach:** A `Sheet` with a `Field`, as the one for a new playlist.
- **Test scenarios:** the scenarios of U8 that are not about browsers; the wait in the notification and on the lock screen; the sheet with the largest text size.
- **Verification:** The complete Android check passes, and the emulator subscribes to the sample feed and plays from it.

### U12. Manuals, website, roadmap

- **Goal:** What people read is true.
- **Requirements:** R16 to R20.
- **Dependencies:** U8, U10, U11.
- **Files:** `docs-book/part-1-operator-guide/media/podcasts.md`, `media/library-management.md`, `commands/app-library-create.md`, `configuration/server-settings.md`, `getting-started/storage-and-data.md` and `maintenance/backup-and-recovery.md` (the fetched episodes can be left out of a backup), `docs-book/part-2-developer-guide/contexts/spoken-audio.md` and `library.md`, `CONCEPTS.md` (podcast show, podcast episode, kept library, podcast feed), `ui/DESIGN.md` (the sentence that Bånder subscribes to no feed), `README.md`, `PRODUCT.md`, `STRATEGY.md`, `ROADMAP.md`, `ui/site/features/libraries.php` and its sources.
- **Approach:** The operator guide says what the server asks, when, what publishers see, and that the podcasts of a deleted account stay. The website's copy follows the sources rule of `prose-fix`.
- **Test expectation:** the website build, its tests and the link checks.
- **Verification:** No page says any more that Bånder does not subscribe, and the plan is removed with this unit.

---

## Verification Contract

| Gate | Command | Applies to |
|---|---|---|
| Package tests | `php vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php packages/baander-http-client/tests` | U1 |
| Server tests of an area | `php scripts/test.php run backend <paths>` | U2 to U7 |
| Complete server run with lock orders | `php scripts/test.php run backend` | once before each landing of server units |
| Static checks | `make phpstan`, `vendor/bin/deptrac analyse`, `composer check:imports`, `composer check:tooling-format`, `composer check:tooling-architecture` | all PHP |
| Contract | `app:export-openapi-spec --check`, `yarn generate:check` | U7 |
| Web | `yarn typecheck`, `yarn lint`, `yarn test`, `yarn test:audiobooks` in three browsers | U8 |
| Core | both test programs, boundary check, route check | U9 |
| Desktop | all test groups in the CI image's package set with fonts | U10 |
| Android | `./gradlew check` and the emulator | U11 |
| Website | `php scripts/build-website.php` and the website's tests | U12 |
| Trial | A trial server with a sample feed from a local HTTPS address, through a resolver of the test, and one public feed that its publisher offers to everybody | U4 to U11 |

## Definition of Done

- Every requirement is shown by a test or by a trial that the landing commit names.
- A code review of the server units and of each client is done and its justified findings are fixed.
- The race tests of KTD13 exist and fail without the locks.
- No abandoned attempt is left in the diff.
- baander.test runs the revision, the desktop app of it is installed, and `ROADMAP.md` keeps only what the scope boundaries defer.
- What could not be tried is named: real phones, screen readers, Safari on a Mac, macOS and Windows.

---

## Sources

- `docs-book/part-2-developer-guide/contexts/spoken-audio.md`: the import, its locks, and the address of a feed that is kept "for a later import of feeds".
- The plan of audiobooks and podcasts, `git show '16308e13f^:docs/plans/2026-12-29-1712-feat-audiobooks-podcasts-plan.md'`: "Downloading new episodes needs storage of its own beside the read-only library, a schedule and a privacy choice".
- `packages/baander-http-client/src/PublicDestinationPolicy.php` and `PublicHttpClient.php`: what may be asked today.
- `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`, `docs/solutions/architecture-patterns/state-set-when-work-is-queued-on-swoole-task-must-expire.md`, `docs/solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md`, `docs/solutions/performance-issues/a-limited-batch-select-on-a-rare-predicate-scans-the-whole-table-unless-ordered-by-an-index-key.md`.
- [Apple's requirements for podcast feeds](https://podcasters.apple.com/support/823-podcast-requirements), the [PSP-1 specification](https://github.com/Podcast-Standards-Project/PSP-1-Podcast-RSS-Specification) and the [podcast namespace](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/1.0.md): the tags that the reader knows.
