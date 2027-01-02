# Bånder client core

The rules Bånder's native clients share, as a C++23 library without Qt: how a request is
signed and answered, how a session ends, what plays next, what a member may do. The Qt
client in `ui/qt` calls its C++ classes. Clients in other languages use its C interface, with
a layer on top of it for Swift and one for Kotlin on Android. The [developer guide](../../docs-book/part-2-developer-guide/development/client-core.md)
explains the layers, how an app supplies its services and how to add an operation.

## Build and test

CMake 3.25 and a compiler with C++23 and its standard library: GCC 14, Clang 18 with
libc++, Xcode 16 or Visual Studio 2022. The build takes the loudness meter
and the limiter from `packages/baander-audio-core`; there is nothing else to install. CMake
optimizes the sound chain in a debug build too, because it runs while music plays. SwiftPM
cannot, so an app plays processed music in a release build.

```sh
cmake -S packages/baander-client-core -B packages/baander-client-core/cmake-build -G Ninja
cmake --build packages/baander-client-core/cmake-build
ctest --test-dir packages/baander-client-core/cmake-build --output-on-failure
node packages/baander-client-core/scripts/check-includes.mjs
node packages/baander-client-core/scripts/check-api-routes.mjs
```

`-DBAANDER_CLIENT_SANITIZE=ON` adds the address and undefined-behaviour sanitizers.
The Qt client's build includes the library and its tests. `swift test` in this folder builds
the Swift package and runs its tests.

`kotlin` is the module `:client` of the Android client's Gradle build in `ui/android`:

```sh
cd ui/android
./gradlew :client:assembleDebug :client:testDebugUnitTest
```

Gradle builds the library for `arm64-v8a`, `armeabi-v7a` and `x86_64` with the NDK and the CMake that
`ui/android/gradle/libs.versions.toml` names. The tests need no device: a second build, with the
compiler, CMake and Ninja of the computer, makes the library that they load. It is a debug build, so
a call from a wrong thread ends the tests.

## Layout

| Path | Contents |
|---|---|
| `include/baander/client/base` | JSON, text, addresses, times, hashing, QR codes, the loop, timers, signals and scopes |
| `include/baander/client/platform` | What the app supplies, the player among it |
| `include/baander/client/auth` | DPoP proofs, the choice of a key store, the signed-in account and its sign-in, the sign-in of a shared device, stored sessions and members, pending logouts |
| `include/baander/client/api` | Requests to the server, tokens and failures |
| `include/baander/client/live` | The live connection and what a change on the server makes stale, and the servers that the local network announces |
| `include/baander/client/media` | What plays and how: movies and series, delivery and signing, tracks, subtitles, watched progress; for music the outputs, the equalizer's stages and the sound chain that applies them, loudness, lyrics, the order of a queue and recovery from an interruption |
| `include/baander/client/members` | The members of a shared device: their API clients and live sessions, who uses the device now, PINs, the choice of a member and signing one out, who watches together, and the progress reported for them |
| `include/baander/client/admin` | The administration of the server: its logs, spans, settings, jobs, scheduler, diagnostics and figures, media, parties and radio stations; what administrators enter for users, OAuth clients, libraries, genres and intros, checked by the server's rules; and what the rows and reports say |
| `include/baander/client/playback` | The music queue and its stored copy, music and video playback on the app's player, encoded streams, what a video player shows, the session that shares playback between devices and its recovery, who controls playback, and the titles of what plays |
| `include/baander/client/party` | The party the account takes part in: its state and requests, the server's clock, and playback that keeps to the party's position; what a party, a room and a recap show an account and let it do, and the sentence for each refusal |
| `include/baander/client/downloads` | Downloads: names, the stored list, transfers, progress made offline, and what one account sees; what the server prepares, joined with the files of this computer, the choices and presets for it, and the estimate of its size |
| `include/baander/client/settings` | What the settings pages and the equalizer's editor may change and send: checks, defaults, sidebars, profile files, and the device's limit for metered connections |
| `include/baander/client/app` | The client of one person and the one of a household, and the operations and states by name |
| `include/baander_client.h` | The C interface, which `src/c` implements |
| `include/baander/client/library` | The server's data by name: one value or a list that stays current, changes, pictures, and preferences with a version; the edits of an album, artist, song or movie, matches with MusicBrainz and video providers, and duplicate albums; magazines, newspapers and comics with the reader of an issue, and books with the reader of a book |
| `api-routes.json` | Each route the clients call, its method, the request fields they send and the response fields they read per status. A dotted field such as `data.artist.name` walks into nested objects and array items |
| `src` | The implementation, in the same areas |
| `Package.swift`, `swift` | The Swift package over the C interface, and its tests |
| `kotlin` | The Android library over the C interface: `src/main/kotlin` is what an app uses, `src/main/cpp` passes calls between Kotlin and C, and `src/test` has its tests |
| `tests` | doctest suites in the same areas; `tests/support` has the services in memory, `tests/stored` entries that an earlier client wrote |
| `third_party` | nlohmann/json 3.12.0, used only by `src/base/json.cpp`, Project Nayuki's QR code generator 1.8.0, used only by `src/base/qr_code.cpp`, the reference implementation of Argon2, used only by the native library of `kotlin`, and doctest 2.5.3, used only by the tests |

## Names

A client in another language calls an operation or watches a state by its name. Parameters
and values are JSON objects. Every operation can fail with `message`, a sentence to show, and
`code`; `status`, `reason` and `retryAfterSeconds` are there when they are known.

An app creates either the client of one person or the client of a device that a household shares.
`session` and the operations that begin with `session.` belong to the first, and the names that
begin with `members` or `together` to the second. Both have all others, except that a shared device has
no `spoken` and no name that begins with it, no `playback.devices`, `playback.moveTo`, `playback.startOn`, `playback.checkDevice`,
`playback.playHere`, `playback.playHereAnyway`, `playback.retryRecovery`, `party.playback`,
`party.messages`, `party.playHere` and `party.resolveStart`. Without a player the first client has no
`live.picture`, no `device.changed` and no names that play on the device, and the second none that begin with `playback`,
`queue`, `video` or `together`, nor `live.picture`, `device.changed`, `radio.play`, `radio.stop`, `members.send` and the
operations on a send. `playback.qualityLimit` and `playback.setQualityLimit` belong to the first client,
to one of the kind `mobile` with a player.

On a shared device `server.set`, `server.check`, `servers.nearby`, `servers.receive`, `live.pause`,
`live.resume`, `live.picture`, `device.changed`, `network.changed`, the names that begin with `members` or `together`, and the states `playback`,
`playback.position`, `playback.controls`, `playback.unavailableSettings`, `queue` and `video` belong to the device. A watch
of them goes on when the member changes. All others, the operations on what plays among them, belong to
the member who uses the device. They fail with `no_active_member` while nobody does. When that member's
turn ends, their calls and watches fail with `member_changed`, and nothing follows; the app watches
again for the next member. The server refuses the sign-in of a shared device the administration, the
account's own data, notifications, parties, movie collections, the search for movies, the sidebar, the
layout and the theme, so those names fail there with its answer.

### States

| Name | Value |
|---|---|
| `members` | `server`, `pins`, whether the device can keep any, and `members` with `id`, `account`, `name`, `avatar`, `active`, `hasPin`, `lockedForSeconds` and `asks`: `nothing`, `pin` or `approval`, what comes before the member can use the device. It reports again when a PIN locks and when that ends |
| `members.pair` | The sign-in of a member by code, which goes on while it is watched and shown. With `member` that member approves the device again, and with `forgetPin` loses their PIN by it. See below |
| `members.send` | What another device sent to a member here: `question`, `failure`, `playerOnly` and `pin`. See below |
| `together` | The group that watches together: `members`, their ids, `starter`, `playing`, `denied`, those with `id` and `name` who cannot see the title that is shown or plays, and the `warning` about them, or an empty one |
| `servers.nearby` | The `servers` found on the local network, each with `name`, `url`, `version`, `address` (where its answer came from) and `encrypted`. Name and version are what anybody on the network may have sent. See below |
| `session` | `server`, `signedIn`, `restoring`, `loading`, `account`, `secondFactorRequired`, `failure`, `notice`, `registration`, `emailChanged`, `guestSetup`, `device`, `access` |
| `live` | `status` (`off`, `connecting`, `current` or `degraded`), `connected`, `ready`, `families` |
| `playback` | What plays on this device or, with `remote`, on the one that has the account's playback: `kind` (`song`, `station`, `video`, `spoken` for a book or an episode, or empty for nothing), `id`, `title`, `subtitle`, `album`, `artworkUrl`, `live`, `playing`, `duration`, `volume`, `rate`, `canSkip` and `canSeek`. What is spoken has `episode`, whether it is one, and the chapter that plays: `chapter`, its name, empty without chapters, `chapterIndex`, `chapterStart` and `chapterLength` in seconds, which are those of the whole item when it has no chapters. `waiting` says that it should play and does not yet: it waits for data, or `playback.play` asks the server first where the person heard last. What plays on this device also has `reconnecting` (it was interrupted and is being connected again, see below) and `preparing` (the server copies or converts the file first, which can take minutes). An episode whose file the server has yet to get from its publisher is the item too, as `getting` of `spoken` tells: it is `preparing`, at the position 0 and with the `duration` 0. When the file does not come, it stands still and has the reason as its `message`. The music and the radio have `message`: why it stopped, which songs before this one were skipped and why, or that this one plays above the quality limit, see below |
| `playback.position` | `position` in seconds; of a book in the whole of it, however many files it has |
| `playback.controls` | What the system's media controls show: `playback`, except that of a book with chapters the chapter is what plays, with the book as its `album`, and `position`. It reports when that is not where playing on leads, so an app counts on from there at `rate` |
| `spoken` | What a player offers besides while a book or an episode is `open`, here or on another device: `chapters` with `name`, `start` and `length`, `rate` and the `slowest` and `fastest` one, the seconds of `skipBack` and `skipForward`, `sleep`, null or the `minutes` that were chosen and the `minutesLeft`, both null for the end of the chapter, the `sleepMinutes` to choose from, and `canReturnToMusic` while there is a queue to go back to. `getting` is null, or the episode whose file the server gets, see below: `item`, its ID, `title`, `show`, `coverUrl`, `percent` from 0 to 100 or null, `failed`, `message`, which is `Getting the episode…` or the sentence that says why it did not come, and `text`, the same with the percentage. A screen reader gets the `message`, which does not change with each percent. Nothing is `open` meanwhile |
| `playback.unavailableSettings` | `settings`: the sound settings that have no effect on this device, of `eq`, `compressor`, `stereo`, `crossfeed`, `loudness` (the loudness contour), `normalization` and `crossfade` |
| `playback.qualityLimit` | The most that this device streams over a metered connection: `on`, `video` (lines of the picture) and `music` (kilobits in a second), and as `videoChoices` and `musicChoices` what each can be, with `value` and `label`. See below |
| `playback.devices` | The `devices` that playback can move to, each with `id`, `name`, `kind`, `local`, `active`, `compatible` with what plays now, and `plays`, the kinds of media that it can play: `song`, `video` and `spoken`. A TV plays nothing spoken, so an app leaves it out for a book. It has whether this one is `connected` to the account's session, `activeName`, and what became of a move: `transfer` (`preparing`, `quiescing`, `starting`, `uncertain` or empty), `targetGone`, `unconfirmed`, `overridable`, `resumable`, `busy` and `message`, and in `failures` how many requests have failed so far, because the next one can fail with the same `message`. While the server is too old to know this kind of device, `message` says so, and the client asks it again at the next connection. `recovery` and `recoveryRetryable` are about playback that a crash left behind. `awaitsSpoken` is true after a start of the app while the book or the episode that was here last has yet to come back. Only the server has it, so this lasts until there is a connection. With each new one the client asks for it again. It ends without the book when the server has nothing, or when it answers several times with errors. The queue is there at once, and it is not what played last |
| `queue` | The music that plays and follows: `tracks`, `index`, `sourceId` and `name` of the album or list they are from, `shuffled`, `repeat` (`off`, `all` or `one`), and `canUndoClear` while `queue.undoClear` can put back the queue that `queue.clear` emptied |
| `video` | The video player: `open`, what it plays as `videoId`, `titleKind` and `titleId`, `title`, `error`, `state` (`idle`, `negotiating`, `loading`, `playing`, `paused`, `ended` or `error`), `waiting`, `reconnecting` while the server is away, `bufferedUntil`, the whole second up to which the player has the video, `audioTracks` and `subtitleTracks` with `key`, `label` and `language`, `audioTrack`, `subtitleTrack`, the `quality` that plays and the `qualities` to choose from, each with `key` and `label`, `delivery`, how the server sends the video in words, `canSkipIntro`, `notice`, `question`, a sentence while the video waits for a yes to play above the quality limit and otherwise an empty one, and `nextEpisode` with `title` and the `seconds` until it begins, or null |
| `library.albums` | A list, with the parameters of the server's: `q`, `sort`, `order`, `genre`, `artistId`. A row also has `artistName` and `artworkUrl` |
| `library.artists` | A list, with `q`, `sort`, `order`, `genre`. A row also has `artworkUrl` |
| `library.genres` | A list without parts: the genres that have no parent, or all of them with `flat` |
| `library.songs` | A list, with `q`, `sort`, `order`, `genres`, `artistId`, `albumId`, `publicIds`. A row also has `artworkUrl`, `lengthText` and `bitrateText`. It has no numbered parts: `value` names the end of a part as `next_cursor`, and with that as `cursor` a list begins there |
| `library.song`, `library.album`, `library.artist` | The one with `publicId`, and `facts` about it as `code`, `label` and `value`. An album also has `playable`, `detailText`, and as `accentColor` the strongest color of its cover, such as `#6d8ac6`, or an empty text; its songs are those of a list |
| `library.mediaTypes` | `types` to offer, in their order: `music`, `movies`, `tv`, `podcasts` and `audiobooks`, each when the account can see a library of them, and `ebooks` when it can see one of publications or books. The apps call that one Reading. The server has no libraries of concerts yet. With the parameter `filled` also `filled`: those of them that the account can see a library of, or null until the libraries have been read. With the parameter `reading` also `reading` with `issues` and `books`: which of the two there is to read, and issues alone without a library of either |
| `library.artistPerson` | The person behind the artist `publicId`; the failure has the status 404 when there is none |
| `library.albumDuplicates` | Albums that look like `publicId`, with that one first |
| `library.timeline` | Every album: rows with a decade as `label` and its `years`, each with `label` and `albums` |
| `library.playlists` | A list, whole with `all`. A row also has `songsText`, `detailText` and `artworkUrls`, four covers, or one, or none, and `isOwned`, `isShared` and `takesSongs` as they are for the member `viewer` |
| `library.playlist` | The playlist `publicId`, with `detailText`, `artworkUrls`, `playable`, and `isOwned`, `isCollaborator`, `mayEditSongs` and `mayLeave` for `viewer`. Its songs are those of a list, with `numberText` and `creditText` |
| `playlists.rules` | What a rule of a smart playlist can be made of: `fields` and `operators`, each with `value` and `label`; an operator also with `needsValue`. `most` rules fit into a playlist, which `full` says, and `longest` characters into a value |
| `lyrics.song` | The lyrics of the song `publicId`: `plainLyrics`, `source`, `isInstrumental`, `hasText`, and `lines` with `timestamp` in seconds, `timeText` and `content` |
| `radio.countries` | The countries with stations, subscribed ones first: `code`, `name`, `stationsText`, `subscribed`, `sourceId`. The value has the `subscribed` codes, as `awaited` those whose stations the server has not fetched yet, and `subscriptionsKnown` and `subscriptionsFailure` for when only the subscriptions could not be read |
| `radio.stations` | A list, with `country` and `q`. A row also has `streamText`, `formatText` and `placeText` |
| `radio.starred` | The starred stations, each with its `stationId` |
| `radio.starredStations` | The same as rows of `radio.stations` |
| `notifications.list` | A list, the newest first. A row also has `openKind` and `openId`, which say what it leads to: a `party`, a `podcastEpisode`, or the `podcastShow` of several new episodes. Both are empty for every other notification |
| `notifications.unreadCount` | `count` |
| `notifications.arrived` | One message about the unread notifications that have come since the watch began, or since the message before: `count`, `title` and `text`. It says nothing before the first, and goes on while its screen is hidden |
| `notifications.kinds` | A list, one row for each kind of notification that the member chooses: `kind`, `title`, `about` and `channels`, each with `channel` (`in_app`, `push` or `email`), `label` and `isOn`. A channel that would do nothing for this member is left out, and so is a kind without channels. `value.pushNote` says which browsers get push notifications, and is empty where push is not offered. A choice shows at once, and one that the server refuses goes back |
| `recommendations.forYou` | Suggested songs, at most `limit`: `song`, `explanation` |
| `recommendations.bySource` | Rows with `key`, `title` and `items`; an item has the `target` it recommends and its `target_type` |
| `activity.history` | A list of the music that was played: `title`, `song`, `album`, `playedAt`, `playsText` |
| `activity.periods` | The same in rows with `label` and `items`, from today on back. `utcOffset` is that of the clock of the device, in minutes |
| `activity.recent` | What was played last in `mediaType`, at most `limit`: `title`, `subtitle`, `artworkUrl`, `openKind` and `openId` |
| `activity.notPlayed` | At most 20 albums that the member has not played for 90 days, the most played first, in rows like those of `activity.recent` |
| `favorites.state` | `favorite` of the song, album, artist or movie with `kind` and `publicId` |
| `favorites.songs`, `favorites.albums`, `favorites.artists` | Lists of 48 rows in a part |
| `search.music` | `artists`, `albums` and `songs` for the words `q`, at most as many as the parameters of these names say, or 20. It is loading until all three are there; a failure of one leaves the others |
| `search.movies` | `movies`, `people`, `franchises` and `collections` for the words `q` |
| `search.audiobooks` | `books`, `authors` and `series` for the words `q`, at most as many as the parameters of these names say, or 12. It is loading until all three lists are there. An app has this in its general search when `library.mediaTypes` has `audiobooks` |
| `search.podcasts` | `shows` and `episodes` for the words `q`, at most as many as the parameters of these names say, or 12 and 50. It is loading until both lists are there. `message` is the sentence to show below the episodes when there are more, and otherwise empty. An app has this in its general search when `library.mediaTypes` has `podcasts` |
| `search.books` | `books`, `authors` and `series` for the words `q`, at most as many as the parameters of these names say, or 12. It is loading until all three lists are there. `message` is the sentence for a search that has found none of them. An app has this in its general search when there are books to read |
| `search.reading` | `titles` and `issues` whose names match the words `q`, at most as many as the parameters of these names say, or 12. Words find an issue only when they name its date, week, number or story. It is loading until both lists are there. `message` is the sentence to show in place of missing issues, and otherwise empty. An app has this in its general search when `library.mediaTypes` has `ebooks` |
| `search.kinds` | The kinds of items that a search asks for one by one, in the order of their rows, for an app that is operated from across the room: those that the account can see a library of, and the radio stations. When the libraries could not be read, it is all of them. A row has its `id`, a `title`, the `kind` of its items (`album`, `artist`, `song`, `movie`, `series`, `show`, `episode`, `book`, `author`, `bookSeries` or `station`) and the `shape` of its pictures: `square`, `poster`, or `station` for a card with the name beside a small one |
| `search.found` | At most 20 items for the words `q`, of the kind with the `id` that the parameter `kind` gives. Each kind is a watch of its own, so that none waits for another, and one that fails is tried again alone. An album, artist, song, movie or series is a tile: `kind`, `publicId`, `title`, `subtitle` and `artworkUrl`, which is empty where there is no picture; a song also has the members that `music.tracks` takes. All others are the rows of their own lists, such as `radio.stations` |
| `library.libraries` | A list without parts: the libraries that the account can see |
| `admin.users` | A list, with `role`, `disabled`. A row also has `label`, `roleLabels`, `admin`, `superAdmin` |
| `admin.settings` | A list without parts: the server's settings |
| `admin.userPermissions` | `createUsers`: whether the server lets administrators who are no super admins create users |
| `admin.userSettings` | A list without parts, of the user `publicId`. A row also has `choice`: the option that the user has chosen, or null when the server's default applies |
| `admin.libraryAccess` | A list without parts: each library, and whether the user `userId` may see it |
| `admin.oauthClients` | A list without parts. A row also has `typeLabel`, `authMethodLabel`, `canRotateSecret`, `canReplaceKeys`, `canRevoke` |
| `admin.loginBlocks` | A list |
| `movies.discovery` | The start page of the movies: `featured`, `recentlyAdded`, `genres`, `franchises` |
| `movies.list` | A list, with `q`, `genre`, `year`, `watched`, `sort` |
| `movies.movie`, `movies.credits` | The movie `movieId`, and a list of its cast and crew |
| `movies.recent`, `favorites.movies` | Lists of the movies that the member watched last and of the favorites |
| `movies.genres`, `movies.allGenres` | The genres as a list, and all of them at once |
| `movies.franchises`, `movies.collections` | Lists, with `q` |
| `movies.franchise`, `movies.collection` | One, by `collectionId`, with its movies as rows |
| `movies.directors`, `movies.people` | Lists of people, with `q` |
| `movies.director`, `movies.directorMovies` | The person `personId`, and a list of the movies the person directed |
| `series.list` | A list, with `q`, `library` |
| `series.libraries` | The libraries with series |
| `series.series` | The series `seriesId` with `nextEpisode`, the member's episode in progress of it, a row of `viewing.continueWatching`, or else the one to watch next, a row of `viewing.upNext`, and `opensAt`, the key of the tab a page opens at; that is null until all of it is read |
| `series.episodes` | A list of the episodes of `seriesId` in the tab `season` |
| `series.episode`, `series.credits`, `series.episodeCredits` | The episode `episodeId`, and lists of the cast and crew of a series or an episode |
| `series.introSegments` | Where the intro of the video `videoId` of `episodeId` is |
| `people.list` | A list, with `q` |
| `people.person`, `people.credits` | The person `personId`, and a list of the works of a `kind`, with `q` |
| `viewing.continueWatching` | A list of what the member has begun, with `kind` for movies or episodes only. A row goes when its time runs out |
| `viewing.upNext` | A list of the next episodes to watch |
| `audiobooks.continueListening` | A list of the books that the member has begun, the last heard first |
| `audiobooks.books` | A list of the books, with `q` for words in the title, the series and the names of authors and narrators, `library`, `author`, `series` and `sort`: `title_asc`, `author_asc` or `added_desc`. Without a `sort` the books of an `author` stand under their series and those of a `series` in its order. `except` leaves one out, for the choice of another |
| `audiobooks.authors`, `audiobooks.series` | A list of the authors or series by name, with `q` and `library` |
| `audiobooks.book` | The book `audiobookId` with its `chapters` |
| `audiobooks.administered` | The same book for an administrator, who sees its files, those that do not play included |
| `audiobooks.review` | A list of the files that do not play and the books without an author, each with its `audiobook`, `path`, `reasonText`, and `lacksAuthor`, whether `audiobooks.leaveWithoutAuthor` applies |
| `podcasts.continueListening` | A list of the episodes to continue with: those that were begun, and the next one of a show with the oldest first |
| `podcasts.episodes` | A list of the episodes of all shows, the newest first, with `q` and `library` |
| `podcasts.shows` | A list of the shows, with `q`, `library` and `sort`: `title_asc`, `title_desc` or `latest_desc` |
| `podcasts.show` | The show `showId`, with the member's `choice`: `oldestFirst`, `speed`, which is null for their default one, and `notify`, whether they get messages about new episodes. With the parameter `administrator`, which says whether the account is one, `mayEnd` says whether it may end the subscription. `dates` and `utcOffset`, the minutes that the member's clock is ahead of UTC, are for the day in `unansweredText` |
| `podcasts.subscriptions` | Whether the member `maySubscribe` to podcasts, the `libraries` that take them, each with `publicId`, `name` and `sharedText`, which says who will see a podcast in it, and their own `subscriptions` as the server has them. A page offers to subscribe while `canSubscribe` is true, which takes the right and a library. `emptyText` is what a page without podcasts says. The parameter `administrator` says whether the account is one; `canCreateLibrary` is true for an administrator while no library takes podcasts, and the page leads to the libraries then. `canExport` says whether the member has subscriptions to save. The `list` is what is left of the lists from other apps: how many podcasts are `waiting` with the sentence `waitingText`, those `refused`, each with `name` and `message`, with the sentence `refusedText`, and `refusedAction`, the words of the button that shows them. Each of the three texts is empty without such podcasts |
| `podcasts.episodesBySeason` | The episodes of `showId` in the member's order, 50 in a part, with `q` for words of a title. A row is a season with `key`, `season`, `label` and `episodes`. An episode without a season stays among those around it, and a `label` is empty before the first season |
| `podcasts.episode` | The episode `episodeId` with its `chapters` |
| `podcasts.administeredShow`, `podcasts.administeredEpisode` | For an administrator, the episode `episodeId` with its file, and the show `showId` with its `folder` and its `feed`, which is null for a show from a folder. A feed has its `address`, `failureText`, which says what went wrong at the last reading, and `lines` about when the server reads it. Each has a `text` and `at`, the moment that an app writes behind the text in the words of the device, or null where the text is complete |
| `podcasts.review` | A list of the episodes that do not play or have an uncertain date, each with its `episode`, `reasonText`, and `isCorrectable`, whether a correction can settle it |
| `books.continueReading` | A list of the EPUB books that the member has begun, the last read first |
| `books.books` | A list of the books, with `q`, `library`, `author`, `series`, `loved` and `sort`: `title_asc`, `title_desc`, `author_asc`, `added_desc` or `number_asc`. Without a `sort` it goes by title, and within a series by number. `except` leaves one out, for the choice of another. `value.message` stands in the place of books when there are none |
| `books.authors`, `books.series` | A list of the authors or series by name, with `q`, `library` and the same `message` |
| `books.book` | The book `bookId` with its `chapters` |
| `books.administered` | The same book for an administrator, with its `files` |
| `books.review` | A list of the books that an administrator should look at, each with its `book`, `file` and `reasonText` |
| `books.search` | A list of the books that have the words `q` in their text, those with the most passages first: `book`, up to three `finds`, and `allText` when there are more. Without words it finds nothing. `value.message` says how many books, that there are none, or that the words are too common to be searched |
| `books.reader` | The open book `bookId`, for as long as it is watched. See below |
| `books.contents`, `books.readerSearch` | The chapters of the open book, and the search in it, which `books.find` begins. See below |
| `books.marks` | The member's bookmarks and highlights in the book `bookId`, in its order. It has the members of every read, but no parts. `keys` is as for `reading.marks`, also for the next one. See below |
| `books.allMarks` | A list of the member's bookmarks and highlights in all books, the last changed first, with `q`: the note or the passage has to hold each of its words |
| `reader.lastSearches` | What the account searched for in open issues and books on this device: the `title` above the list, at most ten `words`, the last ones first, and `forgetText` for the button that calls `reader.forgetSearches` |
| `reading.continueReading` | A list of the issues that the member has begun, the last read first |
| `reading.begunIssue` | The issue of the title `publicationId` that the member read last. `value.offer` is null or has its `issueId` and the `text` of the button that goes on with it, `Continue 31 December 2026, page 12`. It also takes the `startedCount` of that title and asks the server for nothing while that is 0. The server tells the last 100 issues that were read, so one behind these is not offered |
| `reading.publications` | A list of the magazines, newspapers and comics by title, with `q` and `library`. `lovedFirst` puts those first that the member loves. `except` leaves one out, for the choice of another |
| `reading.publication` | The title `publicationId` |
| `reading.issues`, `reading.issuesByYear` | The issues of `publicationId`, the newest first, or the oldest with `order` `oldest`; with `unread` those that are not marked as read. The first is a list, from which `except` leaves one out and `kind` those of the other kind, and the second the same as rows with `year`, `label` and `issues`. The issues without a year come last, and first where the oldest do. `value.message` is the sentence in the place of rows when there are none |
| `reading.issueView` | How the account looks at these lists on this device, for the `kind` of the title: `order` (`newest` or `oldest`) and `unread`, which an app gives on to them, with `orderChoices` and `unreadLabel` for the controls. Comics have an order of their own and begin with the oldest, and the filter holds for all titles |
| `reading.issue` | The issue `issueId`, for administrators with its `copies` |
| `reading.review` | A list of the files that an administrator should look at, each with its `issue`, its `copy` and `reasonText` |
| `reading.search` | The pages of all issues that have the words `q`. Without words it finds nothing, and only their first 200 characters count. See below |
| `reading.reader` | The open issue `issueId`, for as long as it is watched. With `page`, which a search result gives, it opens at that page, and without one where the member stopped. `q` has the words of that search, whose finds the pages mark, and `markId` the highlight that a list of marks leads to. With `scrolls` an app says that it can show the layout `scroll`, which the member can choose then. See below |
| `reading.readerSearch` | The search in the open issue, which `reading.find` begins. See below |
| `reading.overview` | Every page of the open issue `issueId`, for small pictures of them. See below |
| `reading.marks` | The member's bookmarks and highlights in the issue `issueId`, by page. It has the members of every read, but no parts. See below |
| `reading.allMarks` | A list of the member's bookmarks and highlights in all issues, the newest change first, with `q`: the note or the passage has to hold each of its words. See below |
| `downloads.list` | The downloads that the server prepares or keeps, those that ended without reaching a device and the files of this computer, the newest first and one row for each, see below. `more` reads the next page of those that did not arrive. `value` has `devices`, each with `publicId`, `name` and `isThis`, and `problem`, a sentence when a finished file could not be fetched by itself. Offline it has the files of this computer. While an account is signed in, the core reads the list without a watch as well, to fetch what the server has finished for this computer |
| `downloads.storage` | `folder`, `storedText`, `freeText` |
| `downloads.presets` | The presets of the device `deviceId`, or of this computer without one. `value` has `devices` and the `defaultPreset`, or null |
| `downloads.estimate` | For `video` and `selection`: `text`, `estimatedBytes`, `qualityText`, and `spaceText`, a sentence when the folder has no room for it. While it is `loading`, `text` says how far the server is |
| `admin.libraries` | A list without parts. A row also has `typeLabel`, `scanLabel`, `scanning`, `matched` (its titles are matched with video providers), `hasIntros`, `placeText`, its path, or that the server gets the files itself, as `kept` says, `scanText` for the question before a scan, and `deletionText`, which says what goes with it. It is read every three seconds while a library is scanned |
| `admin.library` | The library `id`, with the members of a row of `admin.libraries` |
| `admin.libraryStats` | What the library `id` holds, also as `facts` with `code`, `label` and `value` |
| `admin.genres` | A list without parts, in the server's order. A row also has `detailText`, and for a tree its `depth` and its `treePlace` among all rows |
| `admin.lyricsCoverage` | The server's counts, and `percentageText`, `level` (`good`, `fair` or `poor`), `facts`, and `sources` with `source` and `countText` |
| `admin.lyricsSync` | The server's counts, and `facts` about them and in `latestRun` |
| `admin.metadataSync` | The server's counts, and `coverageText` |
| `admin.metadataProviders` | A list without parts. A row also has `statusText` and `waitText`: what waits while it is off |
| `admin.albumReviews` | A list of the albums that were not matched. A row also has `detailText` |
| `videoMatches.providerOrder` | `providers` (ids) of the library `library`, and `details` by id with `label` and `statusText`, which is empty when `admin.metadataProviders` says it |
| `videoMatches.rematchPreview` | The server's counts for the library `library`, and `titlesText` and `filesText` |
| `intros.settings` | `enabled` and `seasons` of the library `libraryId`. A season also has a `label` |
| `intros.season` | A list without parts: the files of the episodes in `seasonId` of `libraryId`, each also with `key`, `title` and `statusText` |
| `live.changes` | `families` of data to read again. It reports nothing before the first change |
| `settings.listeningSpeed` | The `speed` of the books and shows that have none of their own, or null until it is known |
| `settings.list` | The keyed settings with their definitions, values and choices |
| `settings.themeMood`, `settings.accentColor` | `mood` or `color` |
| `settings.player`, `settings.audio`, `settings.layout` | A document, see below |
| `account.passkeys` | A list; `value` has `onlyWayIn`, whether the account has no other way to sign in than the one passkey |
| `account.appKeys` | A list of the keys that sign the member's music apps in to the Subsonic-compatible API |
| `account.connections` | A list of the account's API connections |
| `devices.registered`, `devices.signedIn`, `devices.companions` | Lists |
| `sidebar.sections` | `sections` of the sidebar for `mediaType`, the default ones while the server has none |
| `equalizer.profiles`, `equalizer.outputs` | Lists of the sound profiles, and of the outputs that use one |
| `party.session` | The party `publicId`: what the server says, and for this account `kindLabel`, `hostName`, `isHost`, `hasControl`, `me`, `steppedOut`, `current`, `waiting`, `canStart`, `canCancelCountdown` and `readyCheck` (`ready`, `of`, `everyoneReady`, `starting` and `text`, or null). Each of `members` has `isSelf`, `stateLabel`, `mayBecomeHost` and `mayBeRemoved`, and each item of the queue `mark` and `addedByLine` |
| `party.playback` | How the party that the account follows plays here: `mode` (`idle`, `standby`, `following`, `stepped-out` or `elsewhere`), `playsHere`, and `heldStart` with `title`, `kind` and `addable`: a start that waits for `party.resolveStart`, or null |
| `party.countdown` | The countdown of the party `publicId` to its next item, or null: `title`, `seconds` and `text`, by the server's clock |
| `party.current` | The party the account takes part in, or null: `publicId`, `kind`, `roomId`, the number of `members` and of `requests` to join it, and both as a `label` |
| `party.news` | What happens in that party: `kind`, `publicId` and `text`. An `event` is a small change, for a screen reader for example, a `request` waits for the host, a `notice` concerns everybody, after a `farewell` the account has no part in the party any more, and a party that has `ended`, which can be `byAdministrator`, has a recap. It reports nothing before the first one |
| `party.messages` | `text` to show once, and whether it is an `error`. It reports nothing before the first one |
| `party.preview` | The party `publicId` as its link shows it, with `status`, `kindLabel`, `hostLine`, `message`, `hint`, and `mayDecline` for an invitation without an answer |
| `party.invitations` | A list of the account's invitations, with `kindLabel` and `hostLine` |
| `party.joinRequests` | A list of who asked to join the party `publicId` |
| `party.sentInvitations` | A list of who was invited to the party `publicId` and is not in it, for its host, with `declined` and a `mark` |
| `party.recap` | What the party `publicId` played, with `mark` and `addedByLine`; `value` has `kindLabel` and `canSave` |
| `party.rooms`, `party.room` | A list of the account's rooms, and the room `publicId`, with `running` and `statusLabel` |
| `party.roomMembers`, `party.roomRecaps` | Lists of the people the room `publicId` remembers, and of its past parties |
| `party.hosting` | `mayHost`, `guest`, and `refusal`, the sentence for an account that may not host |
| `party.people` | A list of the accounts whose name has `q`, at least 2 characters; with the party `publicId`, `inParty` says who is a member of it, and `invited` who holds an invitation without having declined it, as the last `party.sentInvitations` had it |
| `metadata.forms` | The form for each kind of item that can be edited (`album`, `artist`, `song`): `label`, and `sections` whose `fields` have `name`, `label`, `type` (`text`, `textarea`, `number`, `select` or `toggle`), `options` and `readOnly` |
| `metadata.draft` | The edits of the item that `metadata.receive` named, or an empty `kind`: `publicId`, `title`, `fields`, `lockedFields`, `locks`, `conflicts`, `saving`, `saveError` |
| `metadata.news` | What became of a save: `kind`, `item` with the saved values or null, `message` and `tone` (`success`, `warning` or `error`). It reports nothing before the first one |
| `duplicates.library`, `duplicates.album` | A list without parts, with `libraryId` or the `publicId` of an album: groups with `key`, `confidenceLevel` (`veryHigh`, `high`, `medium` or `low`), `confidenceText`, and `albums` with `details` and `coverUrl` |
| `musicMatch` | The match of an item with MusicBrainz: `title`, `artist`, `searching`, `searchError`, `candidates`, `nothingFound`, `candidate`, `comparing`, `comparisonError`, `compared`, `notice`, `ticks`, `artistActions`, `applying`, `applyError`, `stale` |
| `musicMatch.rows` | The comparison as rows, by `kind`: `section`, `heads`, `note`, `track`, `change` and `action` |
| `videoMatches.words` | `reasons` and `extraKinds`, each with `value` and `label` |
| `videoMatches.reviews` | A list, with `kind`, `library` and `reason`. Its `value` has the `pausedProviders` |
| `videoMatches.files`, `videoMatches.episodes` | One page of the files or episodes of a title, with `kind`, `publicId` and `page` |

A list or another state read from the server has these members. It reads again when the server
tells of a change, while its screen is shown and does not hold it. The server does not tell of
changes to parties, so the states of `party` read again after each operation on a party, except
`party.people`, and those of a running party, the rooms and the invitations every 5 seconds.
`party.session` comes from the live connection for the party the client follows.

| Member | Value |
|---|---|
| `loading`, `loadingMore` | whether the first answer or the next part of a list is on its way |
| `rows`, `value` | the rows of the parts that are shown, and what the answer says besides them |
| `total`, `page`, `pages`, `complete` | the rows on the server, the first part that is shown, how many parts there are, and whether nothing follows |
| `failure`, `moreFailure` | why there is nothing to show, and why the next part did not come |
| `refreshing`, `refreshFailure` | whether a person has asked for a read again that is on its way, and why the last read again failed |
| `outdated`, `newerHeld` | whether the last read again failed, and whether the server has newer data that a hold keeps back |

Reads of movies, series, people and what is being watched add these members to the server's, in
the words that every app shows. A length reads `1:05` or `1:02:05`, an episode `S01 E02`, and the
season 0 is `Specials`.

| Row | Members |
|---|---|
| A movie or an episode | `playsVideoId`, the version it plays, with that one's `lengthText`, `positionSeconds`, `positionText`, `resumes` and `unavailableText`. Each of its `videos` has `label`, `lengthText`, `positionText`, `resumes` and `unavailableText`, a sentence for one that cannot play. Those of a movie also have `discMenus`: the `name`, `format` and `videoId` of each disc whose menu the page offers, the version's own first |
| A movie | `runtimeText`, `cardLine`, `listLine`, `detailLine`, `minutesLine`, `genreLine`, `gridLine` |
| An episode | `displayName`, `label`, `numberText`, `placeLine`, `stateText`, `seasonKey`, `fileName` |
| A series | `tabs` in their order, each with `key`, `label`, `number`, `ownedCount` and `countText`; `episodeCountText`, `seasonCountText` |
| An extra of a movie or a series | `label`, `discName` when there are several discs, `fullName`, `resumes`, `progress` |
| A genre, a franchise, a collection or a person | `countText` |
| The cast and crew | `castLine`, `roleLine` |
| `people.person` | `facts` as `label` and `value`, `creditKinds` as `key` and `label`, and `creditKind`, the one to open |
| `people.credits` | `roleLine` |
| What is being watched | `label`, `positionText`, `resumes`, `resumeText`, `resumeLine`, `fileName`; for a card with a few short lines `cardTitle`, the series of an episode or the movie, and `cardLine`, the episode |

The reads of audiobooks and podcasts add these members. A length reads `9 h 42 min`.

| Row | Members |
|---|---|
| A book or an episode | `lengthText`, and `leftText`, which is empty for one that was not begun, both empty while nobody knows how long an episode is; `progressText`, which is `5 h 3 min left` for one that was begun, `Finished`, or the length; `isStarted` and `isFinished`; `playText`, `Play` or `Continue` for the button that plays it; and `marks`, each with `label` and `finished` for `audiobooks.setFinished` or `podcasts.setFinished` |
| `audiobooks.book`, `podcasts.episode` | `chapterIndex`, the chapter that the member stopped in, or null. Each of the `chapters` has `number`, `name`, `start` in seconds for `spoken.start`, and `startText` |
| A book | `authorsText` and `narratorsText`, the names in one line; `fullName` with title and authors; `placeText` such as `Book 2.5` for the page of its series, and `seriesText` such as `Tides, book 2.5` for the page of its author; `factsText` with length, year, publisher and what is left |
| `audiobooks.administered` | `filesText`, how many files there are, and in each of its `files` `name` and `factsText`: the length or why nothing plays, the size and the folder |
| An author or a series | `authorsText`, `booksText` |
| A show | `episodesText` |
| An episode | `dateText` with its day, or its year where nothing states the day; `placeText` such as `Season 2, episode 7`; `fullName` with title and show; `lineText`, the date in short and the number for a list of one show, and `showLineText`, the show and the date for a list of several; `factsText`. The `progressText` of an episode to continue with that was not begun is `Up next, 58 min` |
| `podcasts.show` | `mayEnd`, and `unansweredText` such as `Not reached since 24 December`, which is empty while its feed answers |
| `podcasts.show`, `podcasts.episode` | `notes`, the description in parts with `text` and `address`, which is null for all but a web address. The text comes from outside: it is no markup, and only an `address` is a link |
| `podcasts.administeredEpisode` | `sizeText`, and `dateDoubt`, a sentence when its date is no fact |

While the player has the book or the episode open, `playback` tells its chapter and whether it plays, and a page shows that
instead of where the member stopped.

The reads of episodes, and of magazines, newspapers and comics, take `dates`, how the device writes a date: `day` and `month`,
patterns of Unicode's locale data such as `d MMMM y` and `LLLL y`, and `months`, `monthsAlone` and `shortMonths`, the names
that `MMMM`, `LLLL` and `MMM` stand for, January first. What is missing is English, except that a device without
`shortMonths` has its `months` in the short dates too. The reads of issues and titles add these members:

| Row | Members |
|---|---|
| An issue | `language`, that of its title and its words, a code such as `da`, or an empty text where nobody knows it; `name`, its day, week, month or number, or its title when none is known; `caption`, what else is known. An issue of the `kind` `comic` has its number with the year as `name` and its story as `caption`, and without a number the story, the date or the title as `name`; `issueLine`, the name unless it is the title; `designationLine`, that line and the caption; `storyLine`, for a place that has one line: the line of a magazine, and that of a comic with its story; `fullName` with title and name; `progressText`, `factsLine`, `openText` for everything that opens it, `Read`, `Continue` or `Read again`, `isRead`, `problemText`, why it cannot be read, and `readMarks`, each with `label` and `read`. An issue with a `fileType` has a `fileName` for its original file |
| An issue for administrators | `copiesTitle`, and in each of its `copies` `factsText` and `separable` |
| A title | `language`, as of an issue; `kind`, `magazine` or `comic`, that of its issues; `issueCountText`, `countsText`, `unreadText`, `newestLine`, `isRead`, and `opensIssueId`, its only issue or an empty text; `favorite`; and `readAll`, null when all issues are read, otherwise the words of the choice that marks them: `label`, and `title`, `message` and `confirm` of the question that comes first. `message` says how many places are lost, or is empty |

`reading.reader` reads the issue when the watch begins, and reports the page where the member stands one second after
the last turn, at the end of the watch and when its screen is hidden. A page that the server has not taken is sent
again every 30 seconds, the oldest first. It is also kept in the storage for the account, so it is sent after a new
start of the app, and the issue opens at it unless the server has heard of a later one. Only the reader that was
opened last hears the operations. The command `retry` reads an issue again that could not be opened.

| Member | Value |
|---|---|
| `status` | `opening`, `reading`, `failed` when the issue could not be loaded, or `unreadable` |
| `issue`, `busy` | the row of an issue, or null; whether it is being read |
| `message`, `mayRetry` | why there are no pages, and whether asking again makes sense |
| `page`, `pageCount`, `shownText` | the page that the reader stands at, how many there are, and `Pages 2 and 3 of 64`, which also says what is bookmarked |
| `pageText` | what the page field shows while nobody types in it: `20`, or `20–21` for a pair |
| `step`, `stepCount` | where the slider stands, counted from 1, and how many steps it has: each pair is one, and each page that stands alone. While it is dragged `reading.nameStep` names the step, and `reading.goTo` goes there |
| `before`, `after` | whether there is something to turn to |
| `direction`, `rightToLeft` | `leftToRight` or `rightToLeft`, as the member reads the title, and whether it is the second |
| `leftTurn`, `rightTurn` | what the button at the left and at the right does: the `step` for `reading.turn`, its `label`, `Next page` or `Previous page`, and whether it is `possible` |
| `offersSearch` | whether the issue has words or may get them. It is false for a comic, and an app then has no button, no tab and no keys for the search |
| `turned` | whether the member turned to the shown page, or has looked at it for 20 seconds, see below. It is false when the issue opens and after a jump. Once it is true an app no longer asks for the `page` of a search result when it opens the issue again, for example from its history |
| `returnPage`, `returnLabel` | the page that `reading.goBack` leads to, 0 for none, and `Back to page 12` |
| `nextIssue`, `previousIssue` | on the last page the next newer issue of the title, on the first page the one before: `issueId`, `name` and `label`, such as `Next issue: 24 December 2026`. Otherwise null |
| `titleEnd` | on the last page of the newest issue its `text`, `This is the newest issue.`, with the `label` of a button, `All issues`, and the `publicationId` that the button leads to. Otherwise null |
| `findStrip` | while a search has finds, what leads through them: its `text`, `12 pages`, or `3 of 12 pages` once somebody has stepped to one, and `hasPrevious` and `hasNext` for `reading.stepFind`, which are true, since the steps go round at the ends. Otherwise null |
| `noteOffer` | null, or the offer beside a bookmark that was just set: its `page`, the `label` of the button, `Add a note`, and after how many milliseconds of `rest` the app calls `reading.endNoteOffer`. That time waits while the button has the focus or a mouse |
| `placeProblem` | `Your place could not be saved yet.` while three reports of the position in a row have failed, otherwise empty |
| `bookmark` | about the `page` that the reader stands at, also when two are shown: whether it is `set`, its `note`, the `label` of the button, and whether the change is `pending` at the server |
| `layout`, `fit`, `paper`, `panel` | the view that the member chose with `reading.setView`. They are there in every status |
| `zoomText` | `156 %` while a page is enlarged, otherwise empty. `viewHeadings.fit` is `Size, 156 %` then, and an app shows no entry of `fit` as chosen. Each of them leads back, the chosen one too |
| `offersText`, `text` | whether the words can be read in the place of the pages with `reading.readAsText`; and null, or those words, see below |
| `viewChoices`, `viewHeadings` | the entries for `layout`, `fit` and `paper`, each with `value` and `label`, and the word above each. Where the member can choose the `direction` of the title, its entries are there too, for `reading.setDirection`. `fit` has none in the layout `scroll` and while text is read |
| `noteLimit` | how many characters a note may have |
| `selection`, `wordCursor`, `barAsked` | what is selected on the pages, whether the word cursor of the keyboard is there, and how many presses of Enter have asked for the bar over the selection, see below |
| `highlightColors` | the colors of a highlight in the order of the bar, each with `value` and `label` |
| `spoken`, `notice` | the last sentence for a screen reader, and the last one to show to everybody. `count` grows with each |
| `twoPages`, `shifted`, `fitsWidth`, `zoom` | whether two pages stand side by side where they can, whether the pairs begin with the cover, whether the page fits the width instead of the whole area, and the zoom over that |
| `movable`, `settles` | whether a page is larger than the area; whether the last change moves there, in 120 ms, or is there at once |
| `scroll` | null, or in the layout `scroll` the strip of all pages: its `width` and `height`, and where the area has to stand in it, `top` and `left`, when `orders` has grown, see below |
| `sheets` | the pages of the spread before, the shown one and the one after, each with `key`, `side` (-1, 0 or 1) in the order of reading, `offset`, where its area begins, which is at the left of the shown one for the next pages of an issue from right to left, `left`, `top`, `width` and `height` in that area, and `pages`. Two pages that could both not be loaded have `problemText`, `mayRetry` and `retryLabel` here, where they are empty or false otherwise |
| `sheets[].pages` | `page`, whether it is `bookmarked`, its `label` for a screen reader, `noted`, `ribbonButton` and `bookmarkLabel`, see below, its `left` and `width` in the sheet, `ribbonAtLeft`, whether the ribbon of a bookmark stands at its left corner instead of the right one, `picture` and `sharpPicture`, the widths to ask `reading.picture` for or 0, `smallPicture`, 240 or 0, `waitingText`, `problemText`, `mayRetry` and `retryLabel`, see below, for a shown page its `text` for a screen reader, and what is drawn over it: `highlights`, `finds`, `findsChosen`, whether somebody has stepped to these finds, which are marked more strongly then, `selected` and `cursor`, see below |
| `taps` | how many single taps there were, each of which shows or hides the controls |
| `wakes` | how often the controls had a reason to come back by themselves: the last page, and each step to a find |
| `controlsRest` | after how many milliseconds without input the controls go away |

The bookmark of a page shows as a ribbon at its corner. `noted` is null, or that bookmark as a row of `reading.marks` when it has
a note, and the ribbon then shows that it has one. Where `ribbonButton` is true, the corner is a button named `bookmarkLabel`. A
press there opens the note of `noted` and removes nothing, or without one sets or removes the bookmark of the page. Each of two
pages side by side has that button, and a page that stands alone only for a note. While the page of `bookmark` has
no note, it does the same as the button in the upper bar, and an app leaves it out for the Tab key and for a screen reader.

An app passes on each finger, the left button of a mouse and the wheel, and decides nothing about them:

- A tap of a finger within an eighth of the width of one page, and at least 48 points, of the left or right edge does what the
  arrow key of that side does, at once. So an enlarged page moves first, and two quick taps turn twice. Any other tap waits
  300 ms for a second one, and then counts in `taps`. So does a tap at an edge where nothing follows, or after a rest of half
  a second. A mouse does not turn at an edge.
- Two taps, or two clicks, fit the column of text under them to 92 % of the width, with the line under the finger in the middle.
  The column is the paragraph there with those above and below it whose sides agree. Without words, or while they are on their
  way, and where the column would hardly grow, they zoom to 250 %. Two more lead back.
- A notch of the wheel turns one page, and so does a swipe on a touchpad, which ends when nothing has come for 140 ms. A page
  that is larger than the area moves with the wheel and never turns.

In the layout `scroll` all pages stand one below the other, 8 points apart and as wide as the area, 960 points at most. The app
moves them with the physics of its toolkit:

- `sheets` has the pages in sight with `side` 0 and four more on each side, one in each sheet. Their `left` and `top` count in
  the strip and not in the area.
- While a hand or a fling moves the strip, the app tells `reading.scrolled` about ten times in a second where the area stands,
  and once more when it rests or a finger comes down. The page in the middle of the area becomes `page`.
- When `orders` has grown, the core has gone somewhere, by a key, a jump, the zoom or another size. The app brings the area to
  `top` and `left`, with a movement where `settles` is true, and tells nothing until it is there.
- It hands on the fingers as for single pages, and a `cancel` as soon as it scrolls with one. The core moves the strip under a
  mouse that drags and under the wheel, if an app passes that on.

Arrows move the strip by a quarter of the area, `pageDown`, `pageUp` and `reading.turn` by 85 %. The issue counts as read once
the end of its last page was in sight.

`reading.readAsText` puts the words of the shown pages in the place of the pages. `text` then has the `size` of the type in
points, which the member chose for books, `pages`, and a `message` for pages without words. Each of `pages` has:

| Member | Value |
|---|---|
| `page`, `title` | its number, and `Page 12` |
| `paragraphs` | each with its `pieces`, which have `text` and `match`, true for what a search found, and `headline`, true for one that an app shows larger and as a heading. The core closes the lines, gives an initial back to its word, puts the columns in the order of reading, and leaves out the running head and the number of the page |
| `findsChosen` | whether somebody has stepped to the finds of this page. An app brings the first of them to the middle of the window then |
| `message` | while there are no words, that they are on their way or could not be read |

A turn passes over a page without words, and a jump stays at it. The app scrolls the text and begins each page at its top. It tells `reading.press` whether the text stands at its start or
its end: the answer says by which share of the window the text moves, or the page has turned.

`text` also has what the group of its size shows, as `books.reader` has it: `sizeHeading`, `Text size, 110 %`, and `sizeSteps`.
`books.setView` with their `size` changes it, for the books too, and so do the keys `zoomIn`, `zoomOut` and `zoomReset`.

`reading.touch` means the text as long as it is there. A tap of a finger at an edge turns, as on the pages, and a sideways swipe
turns when the finger leaves, without a movement before. Every other tap counts in `taps` at once, one of a mouse included. The
page behind the text stays as it is. The app passes on the finger from the beginning, and a `cancel` as soon as the text
scrolls with it.

The core holds the pictures of the shown pages, two before them and four after them, and the small ones that are there. It
forgets all others. The server draws one page after the other and counts every request as a reader who waits, so the core asks
for the shown pages first, two at a time. Until each of them is there or has failed, the pages around them keep the pictures
that they have, and their requests are given up.

Until its `picture` is there, a page has at most one of these:

- `smallPicture`, once the small picture is there. An app enlarges it in the place of the page, on the same paper. The core asks
  for it together with the shown page, unless the overview has it. The member goes to 0 in the report that has the `picture`.
  An app that decodes that one first shows the small one meanwhile, and `reading.picture` still has its bytes.
- `waitingText`, `Drawing page 61…`, on a shown page that has had neither for one second. Before that an app shows an empty
  place.
- `problemText`, why the page could not be loaded: `This page could not be loaded.`, or the sentence of the issue, such as
  `Damaged file`. With `mayRetry` a button `Retry` calls `reading.retryPage`, and `retryLabel` is its name for a screen reader,
  `Retry page 2`.

When neither page of a pair could be loaded, these members of both pages are empty. The sheet then has them once, with
`These pages could not be loaded.` and `Retry pages 2 and 3`, and its button calls `reading.retryShown`. A small picture that
failed is told in the overview alone.

`reading.goTo`, and `home` and `end` of `reading.press`, jump. A jump that shows other pages leaves the page before it for
`reading.goBack`, and several jumps lead back one after the other. The way back shows the page as large as it was before the
jump and at the same place.

Where a jump or a `page` at the opening has led, the member only looks. The core reports no position there until they turn a
page or have looked for 20 seconds. Those do not count while the app is hidden or something covers the pages, which the app
tells with `reading.cover`, and not while the last page is in sight, which would mark the issue as read. The way back
restores the place of a member who has read elsewhere since the jump. Where it leads to a page that was only looked at, that
is a look again. A turn is no jump and keeps the way back, and so does the other page of a shown pair, which only becomes the
page that the reader stands at. With the fifth turn after a jump, or after five heights of the area where the pages scroll,
all ways back are gone.

The pages with finds follow one another in the order of the issue. `reading.stepFind` leads to the next one, or to the first one
in sight or behind it once somebody has turned. `reading.goToFind` is the same for a row of the list. All steps in a row are one
jump, so one way back leads to where the search began. On pages that are larger than the area the first find comes into sight,
unless the member has moved the page before its words were there. Where a whole page would show the line of the find lower than
9 points, as on a phone, its column fills the width instead, with the line in the middle. That is still a look.

An issue is read from left to right or from right to left. Pages, spreads, `step`, `before`, `after`, `page` and `shownText` keep
the order of reading. From right to left the next pages stand at the left, the first page of a pair at the right, and an enlarged
page opens at its upper right corner. The keys `right` and `left` and a finger mean the side, `pageDown` and `pageUp` the
reading. An app mirrors its slider and its overview when `rightToLeft` is true, and works out no place itself.

The title has a direction, which an administrator can change. A member can choose the other one with `reading.setDirection`, for
the account on this device and that title alone. The choice is the direction itself, so it stays right after a correction, and
choosing the title's own direction takes it back. It is offered for comics, and for any title that is read from right to left.

A comic has no words. The core then selects nothing, asks for no words, does not wait for any, and takes neither `enter` nor
`escape`. It asks for the picture of a page in 2400 pixels only when the page itself is wider than 1600.

The view belongs to the account on this device and holds for all issues. `layout` is `automatic`, which shows two pages from
880 points of width on, `one`, `two` or `scroll`. `fit` is `page` or `width`. `paper` is `printed`, `warm`, `dimmed` or
`inverted`, and the app colours the pages. `panel` is the tab that the panel of an app showed last, `pages` or `bookmarks`.

`reading.overview` has `loading`, `current`, the page that the reader stands at, `rightToLeft`, as the reader has it, `paired`, and
`pages`, one row for each page at once. While the reader shows two pages, `paired` is true. An app then shows the rows in an even
number of columns, so that the two of a pair stand beside each other, and a row with the `page` 0 and its `key` alone is a place
that stays empty: before a cover that stands alone, and after any other page that does.

| Member | Value |
|---|---|
| `key`, `page`, `number`, `label` | the page, its number as text, and `Page 40, bookmarked` for a screen reader |
| `aspect` | the width of the page divided by its height, for a place that does not change when the picture comes |
| `shown`, `bookmarked`, `hasNote` | whether the reader shows the page, whether it has a bookmark, and whether that has a note |
| `picture`, `failed` | 240, the width to ask `reading.picture` for, once the small picture is there, or 0; whether it could not be loaded |

`reading.overviewSight` says which pages an app shows of it. The core loads the small pictures of those first and of twelve
more on each side, four at a time, while no page of the reader waits. It gives up one that goes out of sight on its way, and
the other requests too when a shown page is not there. When nobody watches the overview any more it loads none. What is there
stays until the issue closes, and a picture that failed is asked for again when its page comes back into sight.

The server recognizes the words of scanned pages after the import, one page after the other. While a magazine without any
words is open and in sight, a live update of the family `catalog` makes the core read it again. It takes over `hasText`
and nothing else, and stops once that is true. The words of later pages come without a live update, so an empty page is
asked for again when it or the reader comes back into sight, when the member tries to select on it, and when a search is
made again.

The core reads the words of the shown pages once their pictures are there, and decides what a hand or a key does with them.
An app draws boxes over the pages, the bar and two handles, and gets no words but the ones to copy. A box has `left`, `top`,
`width` and `height` as shares of its page, so it stays right in every zoom. A page has:

| Member | Value |
|---|---|
| `highlights` | those of the member, also on the pages beside the shown ones: `key`, `markId`, `color`, `boxes` with one for each line, `label`, and `chosen` while its bar is open |
| `finds` | those of the search on a shown page, each with `key` and `boxes` |
| `selected` | the boxes of the selected words |
| `cursor` | the box of the word cursor, or null |

A mouse that drags from a word selects, and so does a finger that has rested on one for half a second. Every other drag moves
or turns the page as before. A press on a highlight opens the bar over it, ahead of the controls, and of several highlights the
smallest. A press elsewhere ends the selection and does nothing else. `enter` puts the word cursor on the first word in sight,
the arrows, `home` and `end` move it, and with `extends` they select. A second `enter` asks for the bar, and `escape` ends the
selection and then the cursor. A selection lies on one page and ends when that page leaves the sight. `selection` is null or has:

| Member | Value |
|---|---|
| `kind`, `page` | `words`, or `highlight` for one whose bar is open |
| `moving` | whether a hand is changing it. The bar comes when it rests |
| `box` | around all of it, for the place of the bar |
| `handles`, `start`, `end` | whether a finger made it, which then takes its ends along, and where the handles stand: `x`, `top` and `height` |
| `count` | how many words |
| `key`, `markId`, `issueId`, `color`, `note` | of the highlight, empty for words |
| `noteLabel`, `removable` | the word on the button for the note, and whether there is something to remove |
| `problemText` | why these words cannot be highlighted, or an empty text. They can still be copied |

The rows of `reading.marks` and `reading.allMarks` have:

| Member | Value |
|---|---|
| `key` | stays the same from the press on, also when a highlight gets its id |
| `markId` | the server's id, empty until the server has answered |
| `issueId`, `page`, `kind`, `note` | the kind is `bookmark` or `highlight` |
| `color` | of a highlight, otherwise empty |
| `title`, `text`, `label` | `Page 40`; the passage of a highlight, or the note of a bookmark; and all of it for a screen reader |
| `openPage` | the page for `reading.goTo`. A shorter file can leave a mark past the end, which opens the last page |
| `shown` | in `reading.marks`, whether the reader shows that page |
| `showsPage`, `aspect`, `picture`, `failed` | in `reading.marks`, whether the row has the small picture of its page, as a bookmark without a note does, which nothing else tells from the others; and the other three for it, as in `reading.overview` |
| `issueName`, `coverUrl`, `issue`, `language` | in `reading.allMarks`, whose `label` begins with the name of the issue |
| `pictureUrl` | in `reading.allMarks`, the address of the picture beside the row: that of its page for a bookmark without a note, otherwise the cover. The server can answer 503 for a page that it has yet to draw, with the time after which to ask again |

`reading.marksSight` says which rows an app shows of `reading.marks`. The core loads the pictures of those and of four more on
each side, as for the overview, and none any more when nobody watches the list.

The server adds a highlight for each request. When the answer to one is lost, the core reads the marks and looks whether it is
there, and sends nothing else before it knows. A highlight that was refused selects its words again.

`value.message` is the sentence in the place of rows when there are none. An app that gives `keys`, because there is a mouse and
so most likely a keyboard, has the key `B` named in it. A change of this device shows at once in the
reader, the overview and the marks of the issue, and a removed row leaves `reading.allMarks`. When the server refuses the
change it goes back, and the operation fails with the reason. The core believes no answer that the server may have given
before the change. The marks of the member's other devices come through the live updates while the issue is watched.

An app searches the pages when the person submits the words, not while they type. The server answers with the best 50
pages at most. The `value` of `reading.search` has:

| Member | Value |
|---|---|
| `message` | `8 pages in 3 issues`, `The best 50 of 312 pages. Add a word to find fewer.`, or that there are none |
| `issues` | each `issue`, a row as above, with its `pages`; the issue with the best page is the first |
| `issues[].pages` | `page`, the number to open the issue at, `pageText`, and `line`, the text around the found words in pieces with `text` and `match` |

`reading.readerSearch` belongs to the reader that was opened last. It keeps the words and the pages until that reader
closes, so an app can close and open its list. It is an empty object before the pages of the issue are there.

| Member | Value |
|---|---|
| `searchable` | whether any words of the issue can be searched, which can change while it is open. Without them there is no field, and `message` says so, except for a comic |
| `words` | what `reading.find` was given last, for the field, or an empty text |
| `loading`, `failed` | whether the answer is on its way, and whether it did not come. `reading.find` with the same words asks again, also after an answer |
| `message` | how many pages were found, that there are none, or what went wrong; empty without words and while it loads |
| `pages` | as those of `reading.search`, each also with `shown`, whether the reader shows that page, and `chosen`, whether somebody has stepped to it. `reading.goToFind` opens one |

The pieces of a `line` come from the file of an issue and are untrusted. An app joins them as plain text and never reads
markup in them.

The reads of books add these members:

| Row | Members |
|---|---|
| A book | `authorsText`; `fullName` with title and authors; `numberText` such as `Book 2.5` for the page of its series, and `seriesText` such as `Havnen, book 2.5` for the page of its author; `isReadable`, and `problemText`, why it cannot be opened; `isBegun`, `isRead`, which are both true for a book that is read again, `progress` from 0 to 1, up to the last word that was in sight, and `progressText`, `34 % read`; `stateText`, one of the last three in words; `factsText` with year, publisher and progress; `openText` for everything that opens it, `Read`, `Continue` or `Read again`; `readMarks`, each with `label` and `read` for `books.setRead`: a book that was begun and never read is marked as read or as not started; `sharesText`, `Begins at`, what the shares of its chapters mean, or empty where none has one; `favorite`; and `fileName` for its original file |
| `books.book` | in each of the `chapters` `index`, `level` from 0 to 3 for the indent, `shareText`, where it begins, which is empty for a heading that leads nowhere and below 1 %, and `current`, whether the member stopped in it |
| `books.administered` | `filesTitle`, and in each of the `files` `factsText` and `separable` |
| An author or a series | `authorsText`, `booksText` |
| `books.review` | `reasonText`; `lacksAuthor`, whether `books.leaveWithoutAuthor` applies; and `namesTwo`, whether `other` names the same edition, which `books.join` or `books.keepApart` settle |

#### The reader of books

An engine in a browser view of the app lays the pages out. The package [`ui/book-view`](../../ui/book-view/README.md) has it,
and describes its commands and events. The core decides what the engine shows, and the app carries the messages between them:

1. The app opens its browser view with the engine's `host.html`, and watches `books.reader` with `bookId` and `address`.
   `address` is an address in the browser view, with a slash at its end, below which the app answers with the files of books.
2. It hands each event of the engine to `books.hear`, as `event`. The core waits for `ready` and may also have to wait for the
   server, which prepares a book when it is first opened. Each watch waits for a `ready` of its own, while the engine sends the
   event once. An app that keeps its browser view for another book or place therefore hands the same event on again, or the
   book stays blank.
3. When `commands` in the state has grown, the app calls `books.takeCommands`, which answers within the call with a list, and
   sends each of them to the engine in their order.
4. For each request below `address`, the app hands the rest of the path to `books.fileHead`, which has the `type` and the
   `headers` to answer with, and then to `books.file`, which has the bytes. It answers every other request of the browser view
   with a refusal, but for the engine's own page. The core refuses any path that is no file of the open book, asks for the files
   with the member's token, and replaces an address that has run out. The small cover of a book that begins with a picture is
   among these files, and the engine shows it until the large one is there.

`books.reader` also takes the `place` that a search result or a mark leads to, the words `q` of that search, whose finds the
pages mark, `simpleFont`, the font families of simple text, and `systemTextSize`, the size of text on the device in percent.
`typefaces` has the font families of `serif` and `readable`, as far as the app declares them on the page around the engine.
The member can choose between those that are there. With `enlarges` a hand can enlarge pictures, wide tables and
whole pages, for an app that shows the way back in `enlarged`. Without a `place` the book opens where the member stopped.
While the account has chosen no view on this device, `view.size` is the size of the row that is nearest to `systemTextSize`.
Once anything is chosen, the kept view counts. When the size of text on the device changes, `books.setSystemTextSize` gives
it to the open book, which stays where it is.

An engine asks for all pictures of a section at once. `books.file` gets six of them at a time, or fewer in an app with fewer
connections, and the others wait. Sections, styles and fonts do not. A file that the engine no longer wants is to be
cancelled, since it takes the place of another one.

The pages themselves say in the place of a picture that it is on its way or has failed, with a button that tries again. When
pictures in sight fail, the core asks the server once for another address of the files and then lets the engine try them
again. `spoken` says once what became of them.

When the server has another text of the book than the one that is open, the core loads the book again, opens it where the
member's place is in the new text, and says so in `notice`. A bookmark or highlight that was refused for it says so in its own
failure, and the member sets it once more.

The core reports the place where the member reads one second after the last turn or scroll, at the end of the watch and when
its screen is hidden. A place that the server has not taken is kept as the page of an issue is: it survives the end of the
app, and the book opens there unless the server has heard of a later one or has another text. Only the reader that was opened
last hears the operations. The command `retry` opens a book again that has failed.

| Member | Value |
|---|---|
| `status` | `opening` until the book is known, `preparing` until its files are there, `reading`, `failed`, or `unreadable` |
| `book`, `busy` | the row of a book, or null; whether the server has yet to answer |
| `message`, `mayRetry`, `openingText` | why there are no pages, whether asking again makes sense, and the sentence below the cover until they are there |
| `commands` | how many commands there have been for the engine |
| `offersSearch` | whether the book has words. One of pictures alone has none, and an app then has no button, no tab and no keys for the search. It is true until the book is known |
| `chapterText`, `shareText`, `timeLeftText` | the lower bar: the chapter of the character that the engine holds on to, which after a jump is its target, the share up to the last word in sight, and how long the rest of the chapter takes. The first and the last can be empty. `findStrip`, and after it `wayOn`, stand in the place of the last |
| `findStrip` | as in `reading.reader`, for `books.stepFind`, with the text `48 finds` or `3 of 48` |
| `wayOn` | once the text has ended, in front of its notes and the like, what the end leads to: the `label`, `Next book`, with the `bookId`, the `name` and the `language` of the next book of the series in this library that can be read; or `All books` with an empty `bookId`. Otherwise null |
| `noteOffer` | as in `reading.reader`, with the number of the page in `pages` and the `mark`, a row of `books.marks`, for `books.endNoteOffer` and `books.changeMark` |
| `enlarged` | null, or the `part` of a page that is enlarged, `picture`, `table` or `page`, with the `label` of the button for `books.shrink`, `Whole page`. The controls stay away meanwhile |
| `placeProblem` | as in `reading.reader` |
| `share`, `placeText` | the value of the slider from 0 to 1, which is the share up to the last word in sight, and the name of the place with that share, `The Road North, 38 %` |
| `shownText`, `shownCount` | what a screen reader hears at a turn, which also says that the page is bookmarked. The count grows with each turn and jump, and an app says the text again then, also when it is the same as before |
| `pages` | each page in sight with its place in the browser view, `left`, `top`, `width` and `height`, its `text` for a screen reader, whether it is `bookmarked`, `noted`, `ribbonButton` and `bookmarkLabel`, as in `reading.reader`, for a button that opens the note or calls `books.switchBookmark` with the number of this page, and `ribbonAtLeft`. That one is right for a page that stands alone beside an empty one only where the app tells `books.resize` |
| `rightToLeft`, `leftTurn`, `rightTurn` | as in `reading.reader`, for `books.turn` |
| `bookmark` | about the page that has the character that the engine holds on to: its number in `pages` as `page`, whether one is `set`, and the `label` of the button that calls `books.switchBookmark` |
| `returnLabel`, `returnStart`, `returnEnd` | `Back to The Road North, 38 %`, for `books.goBack`, with the `shareText` that was shown there, or an empty text. Before the first chapter it has the share alone, and `Back to the beginning` for the first pages. The other two are its parts, `Back to The Road North,` and ` 38 %`: an app cuts the first where there is no room, and never the second |
| `turned` | whether the member has read on from where the book opened, or has looked at a place for 20 seconds. From then on an app no longer asks for the `place` when it opens the book again, for example from its history |
| `view` | what the member chose with `books.setView`, for all books of the account on this device: `pages` (`fitting`, `one`, `two` or `scroll`), `size` in percent, `typeface` (`printed` for the fonts of the publisher, or `sans`, `serif` or `readable`), `margins`, `lines`, `paper` and `panel` (`contents` or `bookmarks`) |
| `viewChoices`, `viewHeadings` | the entries for `pages`, `typeface`, `margins`, `lines` and `paper`, each with `value` and `label`, and the word above each. Of the typefaces there are those that the app has. `size` has a heading alone |
| `sizeSteps` | the entries for the size of the text, each with the `size` to choose, `label` and `possible` |
| `fixed` | whether the publisher laid out every page. An app then offers nothing for size, typeface, margins and lines |
| `selection` | null, or the selected words or the highlight whose bar is open: `kind` (`words` or `highlight`), `bookId`, `key`, `markId`, `title`, `text`, `color`, `note`, `box`, where it stands in the browser view, `moving`, `noteLabel`, `removable` and `problemText` |
| `note` | null, or the note that was pressed: `title`, its `paragraphs` as the engine has them, `box`, where its number stands, and `goText` for the button that calls `books.goToNote` |
| `link` | null, or the question about a link out of the book: `title`, `address` and `confirm`. The app opens the address in the browser of the device, or does not, and calls `books.closeLink` |
| `failedText` | why a part in sight is missing, for a notice with a button that calls `books.retrySections`, or an empty text |
| `wordCursor`, `barAsked`, `spoken`, `notice`, `highlightColors`, `noteLimit`, `taps`, `controlsRest` | as in `reading.reader` |
| `wakes` | how often the controls had a reason to come back by themselves, as at the end of the book and at each step to a find |

A jump leaves the place before it for `books.goBack`, whether an operation, a link or a key made it, and several jumps lead
back one after the other. The fifth turn after a jump takes them away, and so do five heights of the window where the text
scrolls. All steps to finds in a row are one jump. Where a jump or a `place` at the opening has led, the member only looks.
The core reports no place there until they turn, scroll, or have looked for 20 seconds while they can see the pages, which
`books.cover` is about, and nothing is enlarged. A look at the last page of the text, at the back matter behind it or at a section
that only a link leads to never counts, because the server would call the book read. The way back reports the place before the
jump again, if anything was reported and that place was not itself a look.

A bookmark and the way back stand at the character that the engine names as `held` in its `place` event, or at the first one
in sight without that. It stays in sight when a panel beside the pages changes their width. A press beside an open
note or highlight closes it and does nothing else.

`books.contents` has `loading`, `message` when the book has no chapters, `current`, the index of the chapter in sight or null,
`sharesText` of the book, and `rows`: the `chapters` of `books.book`, whose `current` follows the pages, each with a `key`. `place` of a row goes to
`books.goTo`.

`books.readerSearch` has `words`, `loading`, `failed` and `message` as `reading.readerSearch`, and `finds`: each with `key`,
`title`, the chapter and the share, `place`, `line` in pieces with `text` and `match`, `shown`, whether the pages in sight
have it, `chosen`, whether somebody has stepped to it, and `index` for `books.goToFind`. The core asks for at most 500 finds,
and `message` says how many there are. Where a find has all sought words one after the other, as they were entered, it is that
phrase, and the same small words beside it are not marked.

The rows of `books.marks` and `books.allMarks` have `key`, `markId`, `bookId`, `kind`, `color`, `note` and `label` as those of
issues. `title` is the chapter and the share, and `text` the passage of a highlight. `words` are the first words at a bookmark
without a note, which `label` has as well, and empty for any other mark. `place` goes to `books.goTo` or opens the book, and
`noteText` and `removeText` are the words of the menu. In `books.marks` `shown` says whether the place is in sight, and in
`books.allMarks` a row also has `book`, `bookName`, `coverUrl` and `language`, that of the title and the words, or an empty
text.

A row of `downloads.list` has these members. It leaves the list at once when it is deleted or
hidden, and returns when the server refuses to delete it.

| Member | Value |
|---|---|
| `id`, `title`, `deviceId` | the download, the name to show, and the public id of the device it is for |
| `state`, `stateText`, `statusText` | `queued`, `preparing`, `paused`, `failed`, `cancelled`, `released`, `toFetch` or `elsewhere` for the server's part; `transferring`, `verifying`, `transferPaused`, `transferFailed`, `missing` or `saved` for the file here; its words, and what there is to say of it |
| `failed`, `progress` | whether `statusText` is about a failure, and a number from 0 to 1, or null |
| `factsText`, `addedAt`, `keptUntil` | its size, choices, quality and device, and two times; `keptUntil` is empty when the server names none |
| `actions` | what can be done, each with `name` and `label`: `play`, `reveal` and `pause` are the app's; `fetch`, `resume` and `retryTransfer` are `downloads.fetch`; `retry`, `dismiss` and `delete` are the operations below |
| `cancels`, `deleteText` | whether deleting it stops the server's work, and the sentence that asks before |
| `busy` | whether an operation on it is on its way |

The parameters of a list are `limit`, the size of a part, `page`, the part to begin with, and
those of the server's list. A call instead of a watch gives the first answer.

A document is a setting that several devices edit. It holds what is shown until the server has
it, and a change that another device overtook waits for `keep` or `adopt`. It starts empty when
another account signs in.

| Member | Value |
|---|---|
| `payload`, `version` | the whole document with this device's unsaved change, and the server's version of it |
| `loading`, `loaded`, `saving` | whether a read is on its way, whether one was answered, and whether a change is on its way |
| `empty` | whether the server has no document yet, so that `payload` is the default |
| `conflict` | the version another device saved in the meantime, or null |
| `failure` | why the last read or save that was asked for did not succeed |

To find the servers of the local network, the app sends the datagram `BAANDER_DISCOVER` to UDP port 41234
each second while its list is shown. It hands each datagram that it receives to `servers.receive`, whatever is
in it. The core keeps at most 64 servers and drops one that has not answered for five seconds. It lists a server
with `https`, and one with `http` only on a private or loopback address or a `.local` name.

`server.check` belongs before the first sign-in at an address: it asks whether a Bånder server is there and shows
it nothing of an account. It follows no redirect, because a sign-in would not. `localNetwork` is true for a private
or loopback address and for a `.local` name, which work only in this network. Another name can lead to a private
address too, which the core cannot see: the app resolves it and gives the IP addresses that it found as `resolved`.
`notice` is a sentence to show before a sign-in there, and `noticeAbout` says what it is about: `network` when the
address works only in this network, or may do so because its name leads there now, and `encryption` when nothing
encrypts the connection to a name or a public address. Both are empty when there is nothing to say. A server tells its
name only to a search of the local network, so `name` is empty unless `servers.nearby` has this address. Anybody in
the network can send such a name, so a page that asks for a password shows the address too.

`members.pair` has these members. A watch joins the sign-in that is under way, or begins one. A code
that expires is replaced. The end of the last watch ends the sign-in, and a watch with other
parameters takes the place of those before, which fail with `abandoned`. The command `retry` begins
again after a failure.

| Member | Value |
|---|---|
| `state` | `requesting`, `waiting`, `unreachable` (the server is asked again by itself), `otherAccount`, `failed`, `completed`, or `idle` for a call while nobody watches |
| `code` | null or `userCode`, `address`, `addressWithCode` and `qr`, the QR code of that address as rows of modules: true is dark, and the light border is part of it |
| `member` | the id of the member who has signed in |
| `otherAccount` | the name of the account that approved in place of the expected one |
| `error`, `notice` | why there is no sign-in, and that a request was denied |

`members.send` has these members, each of them null or false when there is nothing to do.

| Member | Value |
|---|---|
| `question` | A send to somebody who does not use the device waits for a yes or a no: `member`, `name`, the sentences `title` and `message`, and `secondsLeft` |
| `failure` | A send that was accepted and does not play: `name`, `message`, and `interrupted`, what it ended, with `member`, `name`, `position` and `resumeText` for a button. That is null when nothing played. It goes when nobody uses the device any more |
| `playerOnly` | The member came in by a send and has a PIN that nobody has entered: show the player and none of their pages |
| `pin` | That PIN is asked for now: `member` and `name`. `members.unlock` answers it |

`account` in `session` is null or has `id`, `name`, `email`, `admin`, `superAdmin`, `guest`, `hasPassword`,
`totpEnabled`, `awaitsVerification`, `pendingEmail` and `guestExpiresAt`. The other members of
`session` that hold a step of their own:

| Member | Value |
|---|---|
| `registration` | `open`, and `checked` once the server was asked |
| `guestSetup` | `status` (`idle`, `checking`, `ready`, `refused` or `unreadable`), `name`, `refusal` (`invalid`, `used` or `expired`), `expiresAt` |
| `device` | `state` (`idle`, `lookingUp`, `confirm`, `approved` or `denied`), `error`, `reason`, and `request` with `userCode`, `clientName`, `scopes` and `expiresAt` |
| `access` | `state` (`idle`, `loading`, `consent`, `leaving`, `rejected`, `failed` or `unsafeRedirect`), `error`, `code`, `redirectUri`, and `request` with `clientName` and `scopes` |

### Operations

| Name | Parameters | Value |
|---|---|---|
| `server.set` | `address`, or an empty one for no server | `message` |
| `server.check` | `address`, and `resolved`, a list of the IP addresses of its name | `address` as `server.set` would save it, `name`, `localNetwork`, `encrypted` and `notice`, which the text above the operations explains. It fails with `server_address` for a text that is no address and with `no_baander_server` when something else answers there |
| `servers.receive` | an answer to the search as the bytes of the call, and its `sender` | nothing: `servers.nearby` shows what follows |
| `members.choose` | `member` | nothing. It fails with `pin_needed` for a member with a PIN |
| `members.unlock` | `member`, `pin` | nothing. The member uses the device as after `members.choose`. A wrong PIN fails with `pin_wrong`; the fifth one in a row and all others for a minute fail with `pin_locked` |
| `members.leave` | | nothing. Nobody uses the device then |
| `members.acceptSend`, `members.declineSend` | | nothing. A yes ends what plays, and the device is the sender's |
| `members.resumeInterrupted` | | nothing. The device goes back to the member whose playback a failed send ended, which goes on from its last position |
| `members.dismissSendFailure` | | nothing. `failure` is null then |
| `members.leavePlayer` | | nothing. It closes the video player and lets music go on. While `playerOnly` is true it fails with `pin_needed` instead, and `pin` is set |
| `members.cancelPin` | | nothing. The player goes on, or the member's turn ends when none is open |
| `together.start` | `members`, a list with `member` and, for those who have one, `pin`; `starter`, whose pages are shown, or the first one | nothing. A failure about one member has their id as its `reason` |
| `together.leave`, `together.end` | `member` | nothing. A group without its starter ends |
| `together.look` | `titleKind` and `titleId` of the page that is shown | nothing: `together` says who cannot see it |
| `members.setPin` | `pin`, and `current` when there is one | nothing. It is the PIN of the member who uses the device |
| `members.signOut` | `member` | nothing. The member's sign-in ends at the server, and what is stored of them goes |
| `session.login` | `email`, `password`, and `secondFactor` once `secondFactorRequired` is true | `message` |
| `session.logout`, `session.refresh` | | `message` |
| `session.register` | `name`, `email`, `password` | `message` |
| `session.requestPasswordReset` | `email` | `message` |
| `session.resetPassword` | `token`, `password` | `message` |
| `session.verifyEmail` | `token` | `message` |
| `session.resendVerificationEmail` | | `message` |
| `session.inspectGuestSetup` | `token` | `message`, the guest's name |
| `session.finishGuestSetup` | `token`, `email`, `password` | `message` |
| `session.verifyDevice` | `userCode` | `message` |
| `session.decideDevice` | `userCode`, `approve` | `message` |
| `session.inspectAccess` | `clientId`, `requestUri` | `message` |
| `session.decideAccess` | `clientId`, `requestUri`, `approve` | `message` |
| `session.checkRegistration`, `session.resetDevice`, `session.resetAccess`, `session.retry`, `session.dismiss` | | nothing: `session` shows what follows |
| `live.pause`, `live.resume` | `live.pause`: `standby`, whether the whole device is switched off | nothing. An app calls them when the system puts it to sleep and wakes it. For one person `live.pause` answers once the server knows what stands here and that this device goes, see below. In a household it answers once senders have their answer and the server has heard that playback ended; an app that exits waits for that too. With `standby` nobody uses the shared device any more from the call on, except its only member when they have no PIN. It works also after a `live.pause` without it |
| `live.picture` | `shown`, whether a film can be seen on this device | nothing. An app says no when it is hidden and goes on with its music. A phone then refuses films from other devices as busy and takes music, and a shared device refuses everything that is sent. It is yes from the start, and holds through `live.pause` and `live.resume` |
| `device.changed` | `video`, what the player plays of videos with the screen and the sound output that the device has now, as in the description of the device | nothing. The next video is asked for with it, and one that plays stays as it is |
| `network.changed` | `metered`, whether the use of the connection costs something | nothing. An app calls it once it has a connection, when the device moves to another one, and when the present one begins or ceases to be metered. The live connection, the music or film that waits and the reports that could not be sent then use the new connection at once. Before the first call the connection counts as not metered |
| `playback.play`, `playback.pause`, `playback.toggle`, `playback.next`, `playback.previous` | | nothing: the states show what follows, as for all names of `playback`, `queue`, `radio.play` and `video` |
| `playback.seek`, `playback.setVolume` | `position` in seconds; `volume` from 0 to 1 | nothing |
| `playback.seekBy`, `playback.seekControls` | `seconds`, negative for back; `position` in what `playback.controls` shows | nothing |
| `playback.moveTo`, `playback.checkDevice` | `device`, an `id` of `playback.devices`; nothing for asking an uncertain device to stop | nothing |
| `playback.startOn` | `device`, an `id` of `playback.devices`, and a title: what `queue.start` or `video.open` is given | nothing. The title starts on that device and is never loaded on this one, also while this one or a third one plays, which then stops. When the device refuses, everything goes on as it was, and `message` in `playback.devices` says why. With this device's own `id` the title plays here, also while another one is playing |
| `playback.playHere`, `playback.playHereAnyway`, `playback.retryRecovery` | | nothing. The second one ends the hold of a device that is gone |
| `spoken.start` | `item`, the ID of a book or an episode, and `position` in seconds, or none for where the person stopped | nothing, once it is open here or the device that has the account's playback was asked. One that is open goes on where it is, at the `position` if there is one. On a telephone or a tablet a book that another device has open and paused plays here instead, at the place that the server knows. While a start still waits for the server, `playback.play`, `playback.pause` and `playback.toggle` are about it: a pause also silences what plays now, and the item opens paused. Anything else that the person does ends the start, which then fails with `overtaken`; an app says nothing of it. An episode whose file the server has yet to get takes the place of what plays at once: the call has its answer then, and `getting` of `spoken` tells the rest |
| `spoken.startOn` | the same, and `device`, an `id` of `playback.devices` | as for `playback.startOn` |
| `spoken.skipBack`, `spoken.skipForward` | | nothing |
| `spoken.playChapter` | `chapter`, its place in `chapters` | nothing. It plays from there, also when the book is paused |
| `spoken.setRate` | `rate`, which is rounded to a twentieth | nothing. The book keeps the speed, or the show of the episode |
| `spoken.followShow` | `show`, the ID of one whose speed was changed | nothing. An episode of it that is open takes the speed. `podcasts.setSpeed` calls it |
| `spoken.sleepAfter`, `spoken.sleepAtChapterEnd`, `spoken.stayAwake` | `minutes`, one of `sleepMinutes`; nothing for the others | nothing |
| `spoken.returnToMusic` | | nothing. The queue stands paused where the book took its place. It does nothing while no book is open |
| `spoken.stopGetting` | | nothing. It ends the wait for the file of an episode, or puts away that the file did not come. What played before stands paused |
| `podcasts.tryAgain` | | nothing. It asks for the file again after a failure, as `playback.play` does. Without one it fails with `not_possible` |
| `playback.setQualityLimit` | what changes of `on`, `video` and `music`, each one of the choices | nothing |
| `queue.start` | what `music.tracks` answers | nothing |
| `queue.playAt`, `queue.remove`, `queue.move` | `index`; `from` and `to` | nothing |
| `queue.add` | `tracks`, and `next` for right after the one that plays | `message`, how many songs were added and how many the queue had already |
| `queue.clear`, `queue.toggleShuffle`, `queue.toggleRepeat` | | nothing |
| `queue.undoClear` | | nothing. The cleared queue is back and its music goes on where it was, unless something else plays now |
| `radio.play`, `radio.stop` | `station`, a row of `radio.stations` | nothing |
| `video.open` | `videoId`, `titleKind` (`movie` or `episode`), `titleId`, `title`, and the `position` to begin at | nothing |
| `video.close`, `video.retry`, `video.skipIntro`, `video.cancelCountdown` | | nothing |
| `video.playAnyway` | | nothing. It answers `question` with a yes, which holds for that title. A no is `video.close` |
| `video.selectAudio`, `video.selectSubtitle`, `video.selectQuality` | `key` of a track, an empty one for no subtitles; `quality` | nothing |
| `party.playHere` | | nothing. This device plays for the member from now on |
| `party.resolveStart` | `choice`: `leave` the party for it, `add` it to the party, or `cancel` | nothing |
| `library.image` | `address` from a row of the server, and `pixels`, the width that it is shown in, for the smallest size of the server that is as wide | bytes with their media type |
| `music.tracks` | What to play: `kind` (`song`, `album` or `artist`) with the `item` as a state has it, or `songs` with the list, its `name`, its `sourceId` and `from`, the names its songs lack. `index` or `songId` is the song to begin with, `shuffle` mixes them, and `queue` says that they join the queue | `sourceId`, `name`, `tracks`, `index` of the first one to play, and `notice`, a sentence to show or an empty one |
| `library.albumArtist` | `album` as a state has it | `publicId` of its first artist, or null for an album without one |
| `favorites.set` | `kind` (`song`, `album`, `artist`, `movie`, `book`, or `publication` for a title of magazines), `publicId`, `favorite` | `favorite` and `message`. Every state that shows the item has the change at once |
| `favorites.setAll` | `kind`, `publicIds`, `favorite` | the same for several items. It stops at the first one that is refused, and the failure says how many went before it |
| `music.describeSongs` | `songs` as a state has them | `count`, how many they are, `text`, also how long, and `playable` |
| `music.describeQueued` | how many songs were `added` to the queue, and how many were `wanted` | `message` |
| `playlists.create` | `name`, `description`, `songIds`, and `isSmart` with its `smartRules`, each with `field`, `operator` and `value` | `message`, the `playlist`, and a `notice` when it is there and its songs could not be added |
| `playlists.update` | `publicId`, and what changes of `name`, `description`, `isPublic` and `isCollaborative` | `message` |
| `playlists.delete` | `publicId` | `message` |
| `playlists.addSongs` | `publicId`, `songIds` | `message`, which also says how many songs were in the playlist already, and the ids of the `added` ones |
| `playlists.removeSongs` | `publicId`, `songIds` | `message` and the ids of the `removed` ones. Songs that were removed before one was refused count as well; the message says why the rest stayed, and `refusal` has the `code` of that failure |
| `playlists.restoreSongs` | `publicId`, the removed `songIds`, and the `order` of all songs from before | `message`. The songs are back in their places as far as the playlist still has the others |
| `playlists.moveSongs` | `publicId`, the `songIds` that move together, the present `order` of all songs, the `gap` they go to, counted from 0, and its `expectedRevision` | as `playlists.reorder`. Nothing is sent when the order stays |
| `playlists.reorder` | `publicId`, `songIds` with every song in the new order, and the `expectedRevision` that order was made from | `message`. When the playlist is a newer one, the call fails and the states show that one |
| `playlists.addCollaborator`, `playlists.removeCollaborator` | `publicId`, `userPublicId` | `message` |
| `playlists.leave` | `publicId`, `viewer` | `message` |
| `lyrics.search` | `q`, at least two characters | `rows`, each also with `detailText` and `excerpt` |
| `lyrics.fetch` | `publicId` of the song | `found` and `message` |
| `lyrics.apply` | `resultId` from a search, `songPublicId` | `found` and `message` |
| `radio.subscribe` | `countryCode` | nothing |
| `radio.unsubscribe` | `countryCode`, `sourceId` | nothing |
| `radio.updateStations` | `countryCode`, `name` | `message` |
| `radio.star`, `radio.unstar` | `stationId` | nothing |
| `notifications.markRead`, `notifications.delete` | `publicId` | nothing |
| `notifications.markAllRead` | | nothing |
| `notifications.setKind` | `kind`, `channel`, `isOn` | nothing |
| `genres.create` | `name`, `slug`, `parentId`, `mbid` | the genre |
| `genres.update` | `genre` (its present slug), and what `genres.create` takes | the genre |
| `genres.delete` | `slug` | the server's |
| `genres.addSong`, `genres.removeSong` | `slug`, `songId` | the server's |
| `genres.addAlbum`, `genres.removeAlbum` | `slug`, `albumId` | the server's |
| `genres.slug` | `name` | `slug` to offer |
| `users.create` | `email`, `name`, `password`, `roles` | the user |
| `users.createGuest` | `name`, `expiry`, `libraries` (ids) | the setup link, which no state has |
| `users.update` | `user` (its row), `name`, `email`; `languageSetting` (its row) and `language`, or null for the server's default | the user |
| `users.setRoles` | `publicId`, `admin`, `superAdmin` | the server's |
| `users.setLibraries` | `userId`, `libraries`: the changed ones, each with `libraryId`, `name`, `granted` | nothing. A failure names the libraries that were not saved |
| `users.resetPassword` | `publicId`, `password`, `confirmation` | `message` |
| `users.extendGuest` | `publicId`, `expiry` | the server's |
| `users.renewSetupLink` | `publicId` | the setup link, which no state has |
| `users.toggleHosting` | `publicId` | `mayHost` |
| `users.setSetting` | the setting's row with the new `value`, and `publicId` | the setting |
| `users.resetSetting` | `publicId`, `key` | the setting |
| `users.delete`, `users.resetTotp`, `users.verifyEmail`, `users.enable`, `users.disable` | `publicId` | the server's |
| `oauthClients.create` | `name`, `type`, `redirectUris` (text, one address per line), `authMethod`; `jwksUri` or `jwks` (text) for signing keys | the client, with a `clientSecret` that no state has |
| `oauthClients.rotateSecret` | `clientId` | `clientSecret`, which no state has |
| `oauthClients.replaceKeys` | `clientId`, `jwksUri` or `jwks` (text) | the client |
| `oauthClients.revoke` | `clientId` | the server's |
| `loginBlocks.delete`, `loginBlocks.deleteAll` | `publicId`, or nothing | the server's |
| `settings.save`, `settings.reset` | `key`, and `value` | the setting |
| `settings.saveThemeMood`, `settings.saveAccentColor` | `mood` or `color` | the same |
| `settings.player.save`, and of `audio` and `layout` | `payload` | nothing: the state shows what follows |
| `settings.player.change`, and of `audio` and `layout` | the members to change | nothing |
| `settings.player.keep`, `settings.player.adopt`, and of `audio` and `layout` | | nothing; the choice in a conflict |
| `account.rename` | `name` | `message` |
| `account.changeEmail` | `email`, `currentPassword`, `totpCode` | `message` |
| `account.changePassword` | `newPassword`, `repeatedPassword`, `currentPassword`, `totpCode` | `message` |
| `account.startTotpSetup` | `currentPassword` | what the authenticator app needs, given once: `secret`, `key` (the secret in groups of four), `provisioningUri` and `qr`, the rows of its QR code |
| `account.enableTotp` | `code`, the first of the app | `message` |
| `account.disableTotp` | `currentPassword`, `totpCode` | `message` |
| `account.deletePasskey` | `publicId`, `currentPassword`, `totpCode` | the server's answer |
| `account.createAppKey` | `name`, `currentPassword`, `totpCode` | what the music app asks for: `server`, `user` and the `key`, given once; and the new row's `publicId`, `name` and `createdAt` |
| `account.revokeAppKey` | `publicId` | nothing |
| `account.createConnection`, `account.revokeConnection` | `name`; `publicId` | the connection; the server's answer |
| `devices.register` | `deviceId`, `name` | `device` and all `devices` |
| `devices.rename`, `devices.forget` | `publicId`, and `name` | the server's answer |
| `devices.signOut` | `chainId` | the server's answer |
| `devices.createPairingCode`, `devices.unpairCompanion` | nothing; `id` | `code` and `expiresAt`, given once; nothing |
| `sidebar.save`, `sidebar.reset` | `mediaType`, and `sections` | `sections` |
| `sidebar.defaults` | `mediaType` | `sections`, without asking the server |
| `sidebar.shown` | `sections`, whether the account is a `guest`, and the member's `tvLibraries` | `sections` as the navigation shows them |
| `sidebar.place` | the `path` of a page | the `path` whose entry of the navigation stands for it. An open issue belongs to `All Titles` |
| `sidebar.pinned` | whether the account is an `admin` | `links` at the bottom of the sidebar, in their order |
| `sidebar.addItem` | `sections`, `sectionId`, `item` with `type`, `label`, `icon`, and `route` or `tab` | `sections` with the item |
| `equalizer.change` | `settings`, `change` | `settings` after it, and whether they `changed` |
| `equalizer.save` | `settings`, and `overwrite` to keep them in a conflict | nothing: `settings.audio` shows what follows |
| `equalizer.curve` | `settings`, `frequencies`, `sampleRate` | the gain in decibels at each frequency |
| `equalizer.createProfile` | `name`, `icon`, `settings` | the profile |
| `equalizer.importProfile` | `text` of a file, `name` for one without | the profile |
| `equalizer.exportProfile` | `profile`, `format` (`baander` or `apo`) | `text`, `fileName` |
| `equalizer.saveProfile` | `publicId`, `baselineRevision`, `settings` | `profile`, `message` |
| `equalizer.editProfile`, `equalizer.deleteProfile` | `publicId`, and `name`, `icon` | the profile; the server's answer |
| `equalizer.activateProfile` | `profile` | `settings` to play with, or null, and `message` |
| `equalizer.assignOutput`, `equalizer.changeOutput` | `devicePublicId` or `publicId`, `outputKey`, `label`, `profilePublicId` | the assignment |
| `equalizer.checkOutput` | the same | nothing, or what `equalizer.assignOutput` would refuse |
| `equalizer.removeOutput` | `publicId` | the server's answer |
| `series.neighbours` | `episode` as a state has it | the episodes beside it that have a video: the `previous` one, or null, and a list of those `following` it in its season. At the end of a season these are the episodes of the next one, and at its start the last episode of the season before is the previous one. The specials and the episodes without a season stand in no order with the seasons |
| `audiobooks.setFinished` | `audiobookId`, `finished` | the member's place and mark. Without a mark the book has no place either |
| `audiobooks.form` | `book` as `audiobooks.administered` has it; `fields` with what was entered as text: `title`, `subtitle`, `authors` and `narrators` with one name on each line, `series`, `seriesPlace`, `year`, `publisher` and `description` | `fields` for the form, `problems` with a sentence for each wrong field, `changes`, and whether it is `ready`, without asking the server |
| `audiobooks.correct` | `audiobookId`, `book`, `fields` | the book, as for the next four rows |
| `audiobooks.leaveWithoutAuthor` | `audiobookId`. The book leaves the review list, and no scan gives it an author | |
| `audiobooks.join` | `audiobookId`, and `audiobook`, a book of the same library whose files and places move into it | |
| `audiobooks.split` | `audiobookId`, and the ids of the `files` that become a book of their own | the new book |
| `audiobooks.setCover` | `audiobookId`, and the bytes of the picture with their media type | |
| `audiobooks.splitForm` | `files` as `audiobooks.administered` has them, and the `chosen` ids | `leavingText` such as `2 files, 1 h 30 min`, `stayingText`, and whether the split is `ready`, without asking the server |
| `podcasts.setFinished` | `episodeId`, `finished` | as for `audiobooks.setFinished` |
| `podcasts.subscribe` | `address`, that of the feed or of a page that names it, and `library`, one of the `libraries` of `podcasts.subscriptions` | `show`, the ID of the show, also when the library has the podcast already. It can take 15 seconds, because the server reads the feed first. A refusal has a finished sentence for the field, and its `reason`. The lists are read again |
| `podcasts.bringList` | `library` as for `podcasts.subscribe`, and the bytes of an OPML file of at most 4 MiB, or none when the app cannot read it | `message`, the sentence that says what becomes of the podcasts. The server adds them one after the other, and `podcasts.subscriptions` says how far it is. The lists are read again |
| `podcasts.endList` | `part`: `waiting` ends what is still to come, and `refused` removes the note about what could not be added | nothing |
| `podcasts.exportList` | | the bytes of an OPML file with the member's own subscriptions. An address in it can hold their key |
| `podcasts.endQuestion` | `show` as `podcasts.show` has it, and the `libraries` of `podcasts.subscriptions` | `question`, `text`, `confirmText` and `cancelText`, without asking the server |
| `podcasts.endSubscription` | `showId` | nothing. The show is gone with its episodes, their files and everybody's places in them |
| `podcasts.setOrder` | `showId`, `oldestFirst` | the member's choice for the show |
| `podcasts.setMessages` | `showId`, `notify` | the same |
| `podcasts.setSpeed` | `showId`, `speed`, or null for the member's default one | the same. An episode of the show that is open in the player goes on at that speed |
| `podcasts.showForm`, `podcasts.episodeForm` | `show` or `episode` as `podcasts.administeredShow` or `podcasts.administeredEpisode` has it; `fields` with what was entered as text: `title`, `author` and `description`; or `title`, `date` as `2026-12-17`, `season`, `number` and `description` | as for `audiobooks.form`. A date that only the time of the file tells is empty in the form |
| `podcasts.correctShow`, `podcasts.correctEpisode` | `showId`, `show`, `fields`; or `episodeId`, `episode`, `fields` | the show; the episode |
| `podcasts.setCover` | `showId`, and the bytes of the picture with their media type | the show |
| `books.setRead` | `bookId`, `read` | the server's. Without the mark the book has no place either |
| `books.form` | `book` as a state has it; `fields` with what was entered as text: `title`, `authors` with one name on each line, `series` and `seriesNumber` | as for `audiobooks.form` |
| `books.correct` | `bookId`, `book`, `fields` | the book, as for the next four rows |
| `books.leaveWithoutAuthor` | `bookId`. The book leaves the review list, and no scan gives it an author | |
| `books.keepApart` | `bookId`, and its `title`. The book leaves the review list, and the other one that names the same edition stays beside it | |
| `books.join` | `bookId`, and `book`, one of the same library whose files, places and marks move into it | |
| `books.separate` | `bookId`, and the id of the `file` that becomes a book of its own | |
| `books.hear` | `event`, an event of the engine | nothing: `books.reader` shows what follows, as for the next rows without another answer |
| `books.takeCommands` | | within the call the commands for the engine that were not taken yet |
| `books.fileHead` | `path`, what follows the `address` | within the call the `type` and the `headers` of the file. It fails for a path that no book has |
| `books.file` | `path` | the bytes with their media type. An app that calls the core from C++ can give a `sink`, which takes the bytes as they arrive. In C `baander_client_call_for_file()` does the same, and in Kotlin `receive` |
| `books.cover` | `covered`, as for `reading.cover` | |
| `books.resize` | the `width` of the browser view, and `roomBelow`, what the controls take of its lower edge, with the space above them. The words of a page end above it | |
| `books.shrink` | | |
| `books.turn` | `step`, 1 or -1 | |
| `books.goTo` | `place`; or `share` from 0 to 1, for a slider that was let go; or `by`, a share to move by, for a key on the slider, which passes the pages in sight in any case | |
| `books.nameShare` | `share` | within the call the `text` of the label at the slider while it moves |
| `books.goBack` | | |
| `books.press` | `key`: `right`, `left`, `down`, `up`, `pageDown`, `pageUp`, `home`, `end`, `enter` or `escape`; `zoomIn`, `zoomOut` and `zoomReset` for the size of the text; and `extends`, as with Shift, to select | whether the key was `taken` |
| `books.setView` | any member of `view` | nothing. It works without an open book, and fails with `invalid_view` for a value that is no choice |
| `books.setSystemTextSize` | `size`, that of the device in percent | nothing. It works without an open book, and changes one only while the account has chosen no view |
| `books.setStill` | `still`: true turns without a movement, false with one, and null as the browser view has it | |
| `books.retrySections` | | |
| `books.find` | `q` | |
| `books.enterSearch` | `q`, as somebody sends it from the field. The same words as before lead to the next find | within the call whether it `stepped` to one |
| `books.findSelected` | | within the call the `words`. It searches for what is selected, in one line, and ends the selection |
| `books.stepFind` | `step`, 1 or -1 | within the call whether it `stepped` to a find |
| `books.goToFind` | the `index` of a find | |
| `books.marksText` | | within the call all marks as one `text` to copy and a `message` |
| `books.endNoteOffer` | | |
| `books.clearSelection` | | |
| `books.selectedText` | | within the call the `text` to copy and a `message` |
| `books.closeNote`, `books.goToNote`, `books.closeLink` | | |
| `books.switchBookmark` | `page`, the number of one of the `pages`, or none for the one that `bookmark` is about | `message`, and when it has set a bookmark its `mark`, for the offer to add a note, otherwise `restore` |
| `books.highlight` | `color`, and `note` for one with a note. It takes the selected words | `markId`, and `message`, which is empty without a note |
| `books.changeMark` | `bookId`, `markId` or `key`, and `color`, `note` or both. What is missing stays. An empty `markId` counts as missing | `message`, which is empty for a color |
| `books.removeMark` | `bookId`, `markId` or `key` | `message`, and `restore`, the parameters with which `books.restoreMarks` brings the mark back |
| `books.restoreMarks` | that `restore` | `message` |
| `reader.gestures` | `kind`: that of an issue, `book`, or `pictureBook` for a book without words; and `twoPages`, whether two stand side by side, each of which takes a bookmark at its upper corner | within the call the `title` of the help for a finger, `Reading by touch`, and its `rows`, each with the `hand`, such as `Swipe`, and its `effect`, `Turn the page` |
| `reader.forgetSearches` | | nothing: `reader.lastSearches` shows what follows |
| `reader.pointer` | the place `x`, `y` of a mouse over the pages of an issue or a book, their `width` and `height`, the `time` of the event in milliseconds, and `corners`: for each page with a `ribbonButton` its `page` and the place `x`, `y` of the upper outer corner of what is in sight of it, below the upper bar | within the call whether it `wakes` the controls, which takes 40 points within a second, or any movement within 96 points of the upper or lower edge; and `near`, `left` or `right` in the outer eighth of a side, where the button for the turn shows, or an empty text; and `corner`, the `page` whose corner is within 96 points, or null. The outline for a new bookmark shows there and for the focus. A ribbon that is set always shows |
| `reader.pointerLeft` | | nothing. The mouse has left the pages |
| `reading.setRead` | `issueId`, `read` | the member's position and mark. Without a mark the issue has no position either |
| `reading.markAllRead` | `publicationId` | `message`, and `restore` for the way back, null when there was nothing to mark. A later call has no way back to an earlier one |
| `reading.undoAllRead` | that `restore` | `message`. Issues that the member has opened or marked since stay as they are |
| `reading.setIssueView` | `order` for the `kind` of the title, `unread` or both | nothing: `reading.issueView` shows what follows |
| `reading.designationForm` | `kind` and `designation` as a state has them; `fields` with what was entered as text | `inputs`, the fields of the form in their order, each with `name`, `label` and `example`: `date`, `week`, `number` and `year`, and for a comic `name`, `number`, `year` and `date`. `fields` with their texts, `problems` with a sentence for each wrong field, `changes`, and whether it is `ready`, without asking the server |
| `reading.correctIssue` | `issueId`, `kind`, `designation`, `fields` | the server's |
| `reading.titleForm` | `publication` as an issue has it; the entered `title` and `direction` | `fields` with both, `directionChoices`, `changes`, and whether it is `ready`, without asking the server |
| `reading.renamePublication` | `publicationId`, `publication`, and the entered `title`, `direction` or both. It sends what differs from `publication` | the server's, as for the next three rows |
| `reading.moveIssue` | `issueId`, and `publication`, the id of a title in the same library, or `newPublicationTitle` | |
| `reading.joinIssue` | `issueId`, and `issue`, whose files and positions move into it | |
| `reading.separateCopy` | `issueId`, `copy` | |
| `reading.resize` | `width` and `height` of the area for the pages, and `pixelRatio`, the pixels of the screen for each point | nothing: `reading.reader` shows what follows, as for the next rows without another answer |
| `reading.cover` | `covered`, whether something of the app lies over all of the pages, as a panel does in a narrow window. It is false until an app says otherwise | |
| `reading.turn` | `step`, 1 or -1 | |
| `reading.nameStep` | `step`, where the slider is dragged to | within the call the first `page` of that step, what the page field shows for it as `pageText`, and its name as `shownText`, `Pages 4 and 5 of 7` |
| `reading.goTo` | `page`, or the `step` of the slider, and `jump`: with false it goes there as a turn does, for an app that opens an issue again after the system has ended it; and the `markId` of a highlight to bring into sight | |
| `reading.scrolled` | `top` and `left`, where the area stands in the strip | |
| `reading.readAsText` | `on` | |
| `reading.goToFind` | the `page` of a find | |
| `reading.endNoteOffer` | | |
| `reading.goBack` | | |
| `reading.press` | `key`: `right`, `left`, `down`, `up`, `pageDown`, `pageUp`, `home`, `end`, `zoomIn`, `zoomOut` or `zoomReset`, which move within a page that is larger than the area and turn at its edge; `enter` for the words of the pages, and `extends`, as with Shift, to select; `escape`, also for the Back of the system, which ends what is selected, then the text in the place of the pages, and then the zoom of a page. Once it is not `taken`, it leaves the issue; and `atStart` and `atEnd` of the text that is read in the place of the pages | whether the key was `taken`, and `textBy`, the share of its window that this text moves by |
| `reading.shiftPairs` | | |
| `reading.setDirection` | `direction` by the values in `reading.reader`, for the title of the open issue | It fails with `invalid_view` for a value that is no choice |
| `reading.zoom` | `factor`, and the point `x`, `y` that stays where it is | |
| `reading.touch` | A finger or the left button of a mouse: `phase` (`down`, `move`, `up` or `cancel`), its `id`, `x`, `y`, the `time` of the event in milliseconds, and `mouse` | |
| `reading.wheel` | `x`, `y`, how far the wheel went `right` and `down` in points, of which a notch has 100, whether it `zooms`, as with Ctrl, and the `time` of the event in milliseconds, or none for now | |
| `reading.retryPage` | `page` | |
| `reading.retryShown` | | |
| `reading.setView`, `reading.switchFit` | any of `layout`, `fit`, `paper` and `panel` by the values in `reading.reader`; nothing for the other fit, which text in the place of the pages does not have | nothing. It works without an open issue, and fails with `invalid_view` for a value that is no choice |
| `reading.setBookmark` | `issueId`, `page`, and `note` when it is to change. An empty note goes, and without the parameter it stays | `page` and `message`, a sentence for a notice |
| `reading.removeMark` | `issueId`, and `page` for a bookmark or `markId` or `key` for either. `note` is the one that the row has, for an issue that is not open | `page`, `message`, and `restore`, the parameters with which `reading.restoreMark` brings the mark back |
| `reading.changeMark` | `issueId`, `markId` or `key`, and `color`, `note` or both. What is missing stays | `page` and `message`, which is empty for a color |
| `reading.restoreMark` | the `restore` of `reading.removeMark` | `page` and `message` |
| `reading.highlight` | `color`, and `note` for one with a note. It takes the selected words, or those that were refused last while their page is out of sight | `page`, `markId`, and `message`, which is empty without a note |
| `reading.select` | a handle: `handle` (`start` or `end`), `phase` (`down`, `move`, `up` or `cancel`), and the point `x`, `y` of the finger | nothing: `reading.reader` shows what follows, as for the next two rows |
| `reading.clearSelection` | | |
| `reading.openHighlight` | `markId` or `key` of a highlight on a shown page | |
| `reading.pointAt` | `x`, `y` | within the call what is `over` there (`word`, `highlight`, `page` or `none`) and the `cursor` of a mouse (`text`, `pointer`, `hand` or `arrow`) |
| `reading.selectedText` | | within the call the `text` to copy, whose divided words are whole and whose lines are closed, and a `message` |
| `reading.marksSight` | `first` and `last`, the rows in sight, both inclusive and counted from 0, or nothing for none | nothing: `reading.marks` shows what follows |
| `reading.overviewSight` | `first` and `last`, the pages in sight, both inclusive, or 0 for none | nothing: `reading.overview` shows what follows |
| `reading.find` | `q`, what the person looks for in the open issue. An empty text ends the search | nothing: `reading.readerSearch` shows what follows |
| `reading.enterSearch` | `q`, as somebody sends it from the field. The same words as before lead to the next page with finds | within the call whether it `stepped` to one |
| `reading.findSelected` | | within the call the `words`. It searches for what is selected, in one line, and ends the selection |
| `reading.stepFind` | `step`, 1 or -1 | within the call whether it `stepped` to a page |
| `reading.marksText` | | within the call all marks of the issue as one `text` to copy and a `message` |
| `reading.picture` | `issueId`, `page`, and `width` as the state has it | the bytes of the picture with their media type, within the call. It fails with `not_possible` once the page is out of reach |
| `viewing.setWatched` | `kind` (`movie`, `episode`, `season` or `series`), `publicId`, `watched` | what the server answers. Every state that shows the title has the change at once |
| `downloads.fetch` | `downloadId` | nothing. It saves the file to this computer, or goes on with a paused or failed transfer at the address that the server names now |
| `downloads.hide` | `downloadId` | nothing. The row stays away until the next sign-in or the next time the list opens |
| `downloads.retry` | `downloadId` | `id`, another one when the source has changed |
| `downloads.delete` | `downloadId` | nothing. It deletes the file here and the server's copy. Signed out it deletes only the file, and does not fetch by itself what the server still has |
| `downloads.choices` | `video` | what the server offers this computer |
| `downloads.form` | `choices`; `form` as it was, or nothing for a new one; `preset` to fill it, `change` with the members that a person changed | the form, see below, without asking the server |
| `downloads.create` | `video`; `selection` or `presetId`; `deviceId` for another device; `title`, `titleKind`, `titleId` | `id`, `message` to show or an empty one, and whether it is a `problem`. This computer is registered with its first download. The same request after one without an answer has its `requestId`, so that the server starts one download |
| `downloads.savePreset` | `name`, `isDefault`, `choices` (the `presetChoices` of a form), `deviceId` for another device | the preset |
| `downloads.changePreset` | `presetId`, `name` or `isDefault`, `deviceId` for another device | the preset |
| `downloads.deletePreset` | `presetId`, `deviceId` for another device | nothing |
| `movies.createCollection` | `name` | the collection |
| `movies.renameCollection` | `collectionId`, `name` | the collection |
| `movies.orderCollection` | `collectionId`, `revision`, `movieIds` | the collection. It fails with the status 409 when the collection has changed since that revision |
| `movies.deleteCollection` | `collectionId` | |
| `movies.addToCollection`, `movies.removeFromCollection` | `collectionId`, `movieId` | what the server answers |
| `libraries.checkPath` | `path` | `resolvedPath`. A path that cannot hold a library fails with `path_invalid` |
| `libraries.create` | `name`, `path`, `type`, `slug`; or for the type `podcast` `kept` in place of the `path`, for a library whose files the server gets from the feeds and keeps itself | the library |
| `libraries.draft` | `library`, the row that the form began with; `fresh`, the same library as the server has it now; `name` and `sortOrder` as entered | `name` and `sortOrder` for the form: `fresh` where nothing was entered |
| `libraries.update` | `id`, `name`, `sortOrder` (a number or text) | the library |
| `libraries.scan` | `id`, `rescan` | the library |
| `libraries.scanAll` | | `message` |
| `libraries.delete` | `id` | the server's |
| `lyrics.fetchMissing` | | `message` |
| `metadata.sync` | `source`: `genres`, or none for all metadata | `message` |
| `metadata.setProvider` | `provider`, `name`, `enabled` | the provider |
| `videoMatches.setProviderOrder` | `library`, `providers` (ids) | what `videoMatches.providerOrder` has |
| `videoMatches.rematch` | `library`, `force` | `message` |
| `intros.setEnabled` | `libraryId`, `enabled` | what `intros.settings` has |
| `intros.analyze` | `libraryId`, `seasonId` | the server's |
| `intros.checkCorrection` | `noIntro`, or `startSeconds` and `endSeconds` (numbers or text) | the correction to send |
| `intros.correct` | `libraryId`, `seasonId`, `episodeId`, `placementId`, and what `intros.checkCorrection` takes | `saved`, `message`, `intro`. After a refusal by the server `intro` is what it has now, or null, and `gone` says that the file is no longer one of the episode |
| `party.choices` | `type` of a song, album, movie or episode | what its menu offers: `kind`, `kindLabel`, `mayHost`, `rooms`, and `addTo`, the party to add it to or an empty string |
| `party.start` | `type`, `id`, `videoId`, or `playback` with `current`, `position` and `queue`, of which the first 500 items count; `roomId`, `maxMembers`, `leaveOther` | `publicId`, `message` |
| `party.join` | `publicId`, `deviceId`, `leaveOther` | `publicId`, `message` |
| `party.link` | `publicId` of a party, or `roomId` | `address` |
| `party.end`, `party.leave`, `party.askToJoin`, `party.cancelRequest`, `party.declineInvitation`, `party.stepOut`, `party.return` | `publicId` | `message` |
| `party.admit`, `party.decline`, `party.invite`, `party.withdrawInvitation`, `party.removeMember`, `party.transferHost` | `publicId`, `userId` | `message` |
| `party.startItem`, `party.skipItem`, `party.cancelCountdown` | `publicId` | `message` |
| `party.shareControl`, `party.waitForEveryone` | `publicId`, `enabled` | `message` |
| `party.addItem` | `publicId`, `type`, `id`, `videoId` | `message` |
| `party.moveItem`, `party.removeItem` | `publicId`, `itemId`, and `index` among the waiting items | `message` |
| `party.createRoom` | `name` | the room, `message` |
| `party.renameRoom`, `party.deleteRoom` | `publicId`, and `name` | `message` |
| `party.forgetPerson` | `publicId` of a room, `userId` | `message` |
| `party.saveRecap` | `publicId`, `name` of the playlist | the playlist, `message` |

`downloads.form` answers with everything that a dialog shows:

| Member | Value |
|---|---|
| `form` | the entries: `original`, `resolution`, `videoCodec`, `rateMode`, `qualityLevel`, `bitrateText`, `sizeText`, `keepHdr`, `audioStreams`, `subtitles` (the keys of the tracks to put in the file, the default one first), `burnInSubtitle` (a key, or an empty text), and `presetId` while a preset is in use. A change that does not name `presetId` empties it |
| `rateMode` | the one in use, which is another than the form's when the codec does not allow that |
| `resolutions`, `codecs`, `rateModes`, `qualityLevels`, `burnInTracks` | options with `value`, `label` and `available`. `burnInTracks` has every subtitle and begins with none; it is empty when the video has no subtitles. `resolutionsNotes`, `codecsNotes` and `rateModesNotes` have a line for each reason why some are refused |
| `audioTracks` | each with `streamIndex` and `label` |
| `subtitleTracks` | the text subtitles, each with `key` and `label`. `subtitleTracksNotes` names those that can only be burned in |
| `originalAvailable`, `originalNote`, `hdrAvailable`, `hdrNote` | whether the choice can be made, and what to say of it |
| `selection`, `problem` | what `downloads.create` and `downloads.estimate` take, or null and what is missing |
| `presetChoices` | what a preset would save, or null |

An app without a player is a remote control. It has the states `playback`, `playback.position`,
`playback.controls`, `playback.devices`, `queue` and `spoken`, and of the operations `playback.play`, `pause`,
`toggle`, `next`, `previous`, `seek`, `seekBy`, `seekControls`, `setVolume`, `moveTo`, `startOn` and `checkDevice`,
`queue.playAt`, and those that begin with `spoken` except `spoken.start`. The other names of playing are unknown to it. An operation that cannot be carried out now fails with `not_possible`.

A device of the kind `mobile` plays at its own volume. Its player stays at full level, whatever the volume and
the mute of the account are, and `playback.setVolume` changes the volume only while another device plays.
What the person chooses on it, with `queue.start`, `queue.playAt`, `video.open` or `spoken.start`, plays there
unless another device is playing. The player's own buttons, such as `playback.play`, lead the other device also
while that one is paused. On a device of any other kind a choice goes to the one that has the account's playback, also
when that one is paused. A phone can be without a connection while another device takes over the account's playback.
When its person has started its own music or book again before it is connected, that also goes on unless the other
device is playing.

A title that the device with the account's playback cannot play starts on this one, of whatever kind this one is, and
the other device pauses. A book that is chosen while a TV plays is such a title.

A song that the server refuses for itself is skipped: one that this device cannot play and the server does not
convert, or one whose file or access to it is missing. Once another song plays, `message` of `playback` names
the last one skipped, says how many more there were, and why. When no song is left, or after fifty skipped ones in a
row, playback stops with that message, and `playback.play` goes on from there. A server that cannot be reached or
answers with an error of its own skips nothing.

A book or an episode plays beside the queue, which stays as it is. `playback.next` and `playback.previous` go to
another chapter of it, and to the beginning of the present one after three seconds.

- **Where it goes on.** `spoken.start` and `playback.play` begin where the person heard last, in whatever app that was.
  After a pause of a minute, an hour or a day they begin 3, 10 or 20 seconds earlier. When the server cannot tell where
  the person is, `spoken.start` fails, because playing from the beginning would overwrite the place. After a minute's
  pause `playback.play` asks for up to three seconds, and `playing` and `waiting` are true meanwhile. `playback.seek`
  and `spoken.playChapter` play at once at their place then. The skips, `playback.seekBy`, `playback.next` and
  `playback.previous` wait too and count from the place that the answer gives. The two chapter wishes count from before
  the way back, which can lead out of the chapter. `playback.moveTo` and `playback.playHere` end the wait and drop what
  was pressed meanwhile: the item plays on the chosen device from the place that is shown. The server takes an item as
  finished in its last minute: one that stands open there goes on where it stood, and starts again from its page. One
  that was open when the app ended is there again after its next start, paused, as a song is.
- **What it reports.** The place goes to the server after every 30 seconds of play, on a pause, after a seek and at the
  end. Without a connection the last one waits in `reports.json` and is sent later, also after the app has ended.
- **Speed.** A book has its own, and one without has the person's setting `spoken_audio.speed_percent`. The pitch stays.
- **What does not touch it.** Shuffle, repeat, crossfade, the measurement of loudness, the play history and the
  quality limit. The equalizer and the volume do.
- **Preparing.** A file that the player cannot play is converted by the server. Until that is complete it plays from its
  beginning only: at another place `preparing` is true, `playing` too, and no place is reported. The position stands
  still, so a media panel that counts on by itself needs a rate of 0 meanwhile. A file that needs a copy waits in the
  same way. In `music` of the device, `findsPlacesInMp3` says that the player goes to any place of an MP3 file with a
  variable bit rate; without it the server sends such a file as a copy in MP4.
- **An episode without a file.** The server lists the episodes of a feed and may have the files of only some. For one
  without a file `spoken.start` asks the server to get it, pauses what plays, and then asks once a second how far the
  file is. The episode plays from the person's place once the file is there, or opens paused after a pause during the
  wait. The wait is part of the start: whatever else the person plays ends it, and so do `spoken.stopGetting`, a
  sign-out and something that begins to play on another device. Three questions in a row without an answer count as a
  lost connection. After a failure the episode and its sentence stay until something else plays, so that
  `podcasts.tryAgain` can ask once more.
  A party that plays here goes on and stays the item of `playback` meanwhile.
- **Its end.** It stands paused at its end, and `playback.play` begins it again.

On a metered connection a telephone or a tablet streams within `playback.qualityLimit`, which begins with 720 lines
and 160 kilobits a second. The device stores it, so it stays the same when another account signs in.

- **Music.** The song that plays goes on as it began. A later song with a higher or an unknown bitrate is requested in
  Opus within the limit, also one that the player already holds. When the server does not convert it, the original
  plays, and `message` says so with the first such song after the app has started or an account has signed in.
- **Video.** A title with more lines plays in its best quality within the limit. One that has begun changes to that
  quality at its position. When the server has no such quality, the title waits with `question`, wherever it is, and
  other devices see it paused. It goes on without an answer when the limit no longer holds.

A quality that the person picks in the player holds for its title, whatever the limit is. When the limit no longer
holds, the song and the title that play stay as they are, and it ends for those after them. Radio has no limit, because
its stream comes from the station.

The app adds the `downloads` names with `addDownloadNames`, because they need its `LocalDownloads`:
the files, their transfers and the folder. It adds `reading.saveFile` with `addReadingFileName` and `books.saveFile` with `addBookFileName`, which need its
`Files`: the operations store the original file of `issueId` or `bookId` at `path`. The C interface has none of them.

`live.pause` first waits until the server knows what stands here, for example a pause of a second ago. Then it
reports that this device goes, closes the connection and answers. All of it takes five seconds at most, and the
app has to run until then. After the report the device is no longer in the lists of the others, and one of them can
start at once where it was. No report goes out while something plays here or while playback moves to or from this
device. The player keeps what it has, so after `live.resume` the device registers again and `playback.play` goes on
at its position. When the system has ended the app meanwhile, the next start brings the song back, paused.

`music.tracks` reads the songs of an album or an artist that has none in its `item`, and leaves out the
ones that cannot be played. It fails with `song_unavailable`, `album_empty` or `nothing_playable`. One
that plays ends with `overtaken` when the next one is called before its songs are there; an app says
nothing of it.

`party.join` and `party.start` fail with the reason `party_in_another_party` for an account that is in
another party. With `leaveOther` they leave it first.

| `metadata.receive` | `kind`, `publicId`, `item` as the server gave it | nothing: `metadata.draft` shows what follows, as for the next two rows |
| `metadata.edit`, `metadata.lock` | `field`, and `value` or `locked` | nothing |
| `metadata.save`, `metadata.keep`, `metadata.adopt`, `metadata.leave` | | nothing |
| `albums.setCover`, `artists.setCover`, `albums.removeCover`, `artists.removeCover` | `publicId`, and the picture for a new cover | `publicId`, `coverImage` |
| `movies.update` | `movieId`, the `movie` that was edited, and the `edited` fields as text | the updated movie, or null when nothing has changed |
| `movies.setArtwork`, `movies.removeArtwork` | `movieId`, `kind` (`poster` or `backdrop`), `movie`, and the picture for new artwork | the movie with its new artwork |
| `albums.mergeChoice` | `albums`, `keptId` | `albums` with `details` and `coverUrl`, `mergedId` or null, `outcome` |
| `albums.merge` | `targetPublicId`, `sourcePublicId` | the album that was kept |
| `musicMatch.open` | `itemType` (`album`, `artist` or `song`), `publicId`, `title`, `artist` | nothing: `musicMatch` shows what follows, as for the next two rows |
| `musicMatch.search`, `musicMatch.pick`, `musicMatch.tick` | `title` and `artist`, `candidate`, or `key` and `on` | nothing |
| `musicMatch.compare`, `musicMatch.back`, `musicMatch.close` | | nothing |
| `musicMatch.apply` | | what was written, and `message` |
| `videoMatches.search` | `kind`, `publicId`, `title` | `providers` with `label`, `problem` and `candidates` |
| `videoMatches.apply` | `kind`, `publicId`, `provider`, `candidateId` | the match |
| `videoMatches.orderings` | `kind`, `publicId` | `orderings`, `current`, `problem` |
| `videoMatches.setOrdering` | `publicId`, `ordering` | the ordering |
| `videoMatches.assignFile` | `fileId`, `ownerKind`, `assignment` (`episodes` or a kind of extra), `episodePublicIds`, `episodesShown` | the assignment |

`metadata.draft` saves an edit 800 ms after the last one, with the edited fields only, and what is
left of it at `metadata.leave`. A field that was edited here and changed on the server is in
`conflicts` with `mine` and `theirs`. Nothing is saved until `metadata.keep` or `metadata.adopt`
settles it.

An operation of `session` fails with `busy` while another one keeps `loading` true, and with
`abandoned` when a logout, another account, another server or a newer call of the same name
ends it early.

### Administration of the server

Each state has the members of a state that is read from the server. The headers in
`include/baander/client/admin` say which texts and figures the core adds to a row or a value.

| State | Parameters | Value |
|---|---|---|
| `adminLogs.entries` | `range`, or `since` and `until`; `sources`, `levels`, `channels`, `search`, `correlationId` | see below |
| `adminLogs.entry` | `id` | one message in full |
| `adminLogs.sources` | | `available` and `unavailable` sources in groups, `channels`, `issues` |
| `adminSpans.list` | `limit` | spans, each with its place in the waterfall of its `trace` |
| `adminSettings.definitions` | | the settings in groups. `admin.settings` says what they are set to |
| `adminDiagnostics.stats`, `.coroutines`, `.workers`, `.health`, `.configuration`, `.rateLimiters`, `.alerts` | | what the server says of itself |
| `adminJobs.status`, `.summary`, `.timing`, `.failures` | `from` and `to`, except for `status` | figures of the background jobs |
| `adminJobs.list`, `adminJobs.job` | `status`, `name`, `queue`; `jobId` | the jobs, and one of them |
| `adminQueue.status`, `.failed`, `.failedMessage` | `id` for the last | the queue and the messages that it could not handle |
| `adminScheduler.jobs`, `.job`, `.commands` | `id` for one job | the scheduled jobs, and what can be scheduled |
| `adminMedia.storage`, `.missingImages`, `.transcodes`, `.downloads` | | images, conversions and the downloads of all members |
| `adminActivity.summary`, `.engagement`, `.topTracks`, `.topArtists` | `from`, `to` | what the members listened to |
| `adminRecommendations.coverage`, `.sourceQuality`, `.freshness`, `.jobs`, `.job` | `publicId` for one job | the recommendations and the runs that make them |
| `adminParties.list`, `adminParties.rooms` | | the parties that run, and the rooms |
| `adminRadio.stations`, `adminRadio.countries` | `q`, `country` | radio stations |

`adminLogs.entries` merges the history and the newest messages into one list of at most 5,000,
newest first, and reports what has changed in it instead of the list. `change` has `reset`,
whether the list begins empty, then `inserted`, places `at` with their `records` in the order
to insert them, and `count`, the length to cut the list to. `value` has `snapshot`, `complete`
with the `reasons` why messages may be missing, `count`, and `limited` once the list is full.

| Operation | Parameters | Value |
|---|---|---|
| `adminLogs.checkFilter` | those of `adminLogs.entries` | the filter with fixed times |
| `adminLogs.query` | `sql`, `allowPartial`, `filter` | `columns` and `rows` of texts |
| `adminSpans.checkDurations` | `min` and `max` in milliseconds, as typed | `min` and `max` in microseconds, `minError`, `maxError`, `valid` |
| `adminSpans.clear` | | nothing |
| `adminSettings.save` | the `definition` and the `value` as typed | the setting |
| `adminSettings.reset` | `key` | the setting |
| `adminDiagnostics.clearRateLimiters`, `adminQueue.flush` | | what was cleared |
| `adminJobs.range` | `hours`, or `from` and `to` | `from` and `to` |
| `adminJobs.retry`, `adminJobs.cancel` | `jobId` | the job that was made, or nothing |
| `adminQueue.retry`, `adminQueue.delete` | `id` | nothing |
| `adminScheduler.create`, `adminScheduler.update` | `name`, `command`, `expression`, `parameters` and more; `id` to update | the job |
| `adminScheduler.explain` | `expression` | `text`, the schedule in a sentence |
| `adminScheduler.pause`, `.resume`, `.enable`, `.disable`, `.trigger`, `.delete` | `id` | nothing |
| `adminMedia.pruneMissing` | | nothing: a job of the server does it |
| `adminMedia.discardDownload` | `download` | the download |
| `adminActivity.range` | `from`, `to` | the same, once both are there |
| `adminRecommendations.generate` | `mode` | the run |
| `adminRecommendations.cancel`, `adminRecommendations.requeue` | `publicId` | nothing, or the new run |
| `adminParties.end`, `adminParties.deleteRoom` | `publicId` | nothing |
| `adminParties.removeMember` | `publicId`, `userPublicId` | nothing |

An operation that checks what a person has entered fails before it asks the server, with
`invalid_filter`, `invalid_range`, `invalid_setting` or `invalid_job` and a sentence that names
the limit. `adminLogs.checkFilter`, `adminSpans.checkDurations`, `adminJobs.range`,
`adminActivity.range` and `adminScheduler.explain` answer within the call.
