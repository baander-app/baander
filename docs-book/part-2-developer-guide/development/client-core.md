# Client Core

`packages/baander-client-core` holds the rules that Bånder's native clients share. It is a
C++23 library without Qt. The Qt client uses its classes directly; the planned Apple TV app
and later native clients use the same rules through a C interface.

## What belongs in the core

A rule belongs in the core when a second client would need the same answer: how a request is
signed, when a token is refreshed, which track plays next, whether a member may do
something, and the sentence a failure shows. Drawing, navigation, input, windows, decoding
and everything the operating system supplies stay in the app.

Write a new client rule in the core, with its tests, and call it from the app. Do not add a
server route to QML or to a Qt class when the core can own the request.

## Platform services

The core opens no connection, reads no file and asks no clock. The app implements a small
interface for each of these and hands it over:

| Interface | The app supplies |
|---|---|
| `LoopHost` | a clock that counts sleep, the time of day, random bytes and a wake-up |
| `DpopKey` | a private key that signs, wherever the platform keeps it |
| `KeyStore` | one place that creates, loads and removes such keys, and says whether it works on this device |
| `Storage` | small named entries that only this user can read, such as `session.json` |
| `Log` | a line in the app's log, which never holds a token or a key |
| `InstallationLock` | whether this process is the first running one of the installation, which then recovers playback after a crash |
| `WebSocket` | one connection for text messages, with an origin and a size limit |
| `PinHasher` | Argon2id, for a client that several members share |
| `Http` | one request at a time, with its head before its body; a body can go to a sink of the app, such as a file or a player's buffer, without passing through the core |
| `Files` | the downloads folder, and a temporary folder for the films of a disc menu: sizes, free space, writing and hashing off the loop, and two Unicode operations; an app without lasting files has none |
| `Player` | plays the items that the core names by number, and says which optional abilities it has |
| `LoudnessMeter` | decodes a track away from the loop's thread and measures it with the core's `measureLoudness()` |

`ui/qt/src/core/bridge` has the Qt client's side, and the conversions between Qt's types and
the core's. Its players are `MpvMusicPlayer` and `MpvVideoPlayer` in `ui/qt/src/playback`.

## The player

The core decides which item plays, which one follows, how loud each is and what happens after
an interruption. The player opens the items it is told to and reports what becomes of them.
The core numbers the items, and each event carries the number of its item: an end that arrives
after the next item was opened changes nothing.

`PlayerAbilities` lists what not every player can do, such as playing one item right after
another, two at once, or the equalizer. The core reads it once and asks for nothing that is
missing. Without following items it opens the next one after the end. Without processing it
passes the loudness on as one gain, and `MusicPlayback::unavailableSettings()` names the
settings that have no effect; without a `LoudnessMeter` these include `normalization`. A player
for a new platform can therefore start with few abilities.

Media that needs the member's credentials for each request, such as a track the server
encodes, has no address for the player. The item names a buffer instead. The player asks for
the buffer's bytes when it opens the item, and the core sends the request and fills it.

The player opens every other address itself, outside the app's network. It must check the
server's certificate and name as the app's network does, against the same roots. libmpv checks
nothing unless the app turns the check on.

The core takes only whole `http` and `https` addresses from the server and from a radio station. libmpv
would also open a path on the device, or a device of its own such as `av://`.

A video uses the same interface. The player reports the tracks and chapters it found in the
file, whether it waits for data, and whether the picture is HDR. The core chooses the tracks of
an original file by their stream index and hands over a subtitle file as bytes with a name and
its fonts. A stream that the server made has one picture and one sound, numbered its own way,
so another sound needs another stream. The core asks for such streams again at the same position
when the sound, the subtitle or its timing changes, and when the member's API client is replaced.

Not every player knows FFmpeg's stream indexes. A `TrackChoice` therefore also has the place of
the stream among those of its kind, their number, the codec, the language and the channels. The
player refuses a choice that could mean two streams. When it has reported its tracks and refuses a
sound or a subtitle of pictures, the core asks the server for a stream with that one.

What a player does with subtitles decides how they reach it:

| Subtitle | `subtitles` and `styledSubtitles` | `subtitles` only | neither |
|---|---|---|---|
| Text without styles | from the original file, or as a WebVTT file | as a WebVTT file | in the picture |
| ASS and SSA | from the original file, or as an ASS file with its fonts | in the picture | in the picture |
| Pictures, such as PGS | from the original file, otherwise in the picture | the same | in the picture |

The core does not know where the picture goes. The screen, its refresh rate and the window or
render context are the app's.

In C the player is the table `baander_player`. The app leaves out the functions of abilities that
its player lacks, and reports with `baander_client_player_event()`. An HTTP request that fills a
buffer names it: after the head, `http_receive` says whether the body goes into the buffer.

## The sound chain

`soundStages()` turns a member's audio preferences into stages, and the core gives every item of
the player its own. `SoundChain` (`media/sound_chain.h`) applies them to decoded samples. The
Android app and the Qt client both use it, so a setting sounds the same in both. An app in
another language reaches it through `baander_sound_chain_create()` and the functions beside it.

- It takes interleaved 16-bit integers or 32-bit floats and any number of channels, and
  computes in 64-bit floats. The app says which channel lies on the other side of each one,
  because decoders order the channels differently.
- Its output is 5 ms late whatever the sound is, because the limiter looks that far ahead.
  `process()` holds the first 5 ms of a song back and `end()` writes them, so a song keeps its
  length. The chain then goes on with the song that follows without a gap. A jump needs a new
  chain.
- `set()` fades to another sound within a tenth of a second.
- The limiter is that of Bånder Audio Core. It gets the loudest channel of each frame, and the
  chain applies its gain to all of them.
- The compressor follows `CompressorCurve`, the curve of the browsers'
  `DynamicsCompressorNode`, because the web app and the native apps share the settings.

Android runs the chain in an audio processor of ExoPlayer. libmpv has no such place, so the Qt
client's FFmpeg has a [filter that hands the samples over](../../../docker/ffmpeg/client/README.md).

## Outages

`StreamRecovery` in `src/media` brings back what the network interrupted. It asks the server whether it
answers, waits longer after each silence, and has the player open the stream again at the position it had.
In an app of the C interface music, radio and films wait for up to ten minutes, for one person as for a
household; the Qt client's music waits for two, and its films and its TV mode do not wait. After that
playback stops until somebody plays it again. A pause ends the wait, so nothing starts by itself afterwards.

A song or a book that brings no sound for ten seconds counts as interrupted too. A player that can tell says with
`PlayerHandlers::loading` that bytes arrive, and the ten seconds begin again, for up to ten minutes without a sound. A
long book in one MP4 file needs that on a slow connection: at 40 hours the table at its end has 25 MB, all of which comes
before the first sound, and each new attempt would read it from the beginning. Android's player says so. libmpv knows how
fast it reads only once a file is open, and the Qt client does not pass that on.

A player that finds no places in a file cannot begin in the middle of it and ends the item with `PlayerEnd::NoPlaces`. The
core then asks the server for another version. Where there is none, a song plays from its beginning. A book fails instead
and keeps its place, because playing from the beginning would overwrite it.

`network.changed` ends a wait at once. A stream that breaks after it counts as interrupted by the change,
and the core does not take the file for one that the player cannot read. A film that waits for a yes because
of the quality limit goes on waiting for it.

## Reports that wait

`OfflineReportQueue` in `src/members` holds the plays, the watched progress and the places in books of one
account and sends them one after another. It writes each report to storage before it sends it and
removes it when the server has answered, so a report also survives the end of the app. The client of one
person and the desktop window of the Qt client keep them in `reports.json` with `AccountReports`, which names
the account by server and user, and the client of a household in an entry for each member. The members in the Qt
client's TV mode keep theirs only while the app runs.

- A report goes out only for its own account and while that one is signed in. After a sign-in that the server
  has ended the reports wait for the same account.
- They are deleted when the account signs out, when another account signs in on a device of one person, and
  when a member is removed.
- A report carries the time at which it was made. A play also has an id, by which the server counts it once
  if it is sent again.
- A report with `PUT` states how things are, such as the place in a book or its speed. It takes the place of an
  earlier one about the same thing that still waits.
- A refusal settles a report, except for one that the sign-in or the device's clock causes.
- Only an answer in the form of a Bånder server settles a report or ends a sign-in. In another network a
  router or a login page can have the server's address, and a proxy before the server has error pages of its own.

## Video playback

Three classes in `src/playback` build on each other, and an app uses the last two:

- `EncodedSession` is a stream that the server encodes: it signs, waits until the stream is
  ready, keeps the session alive, moves it and releases it.
- `VideoPlayback` plays one title. It asks for the delivery, asks again when the address or the
  session expires, reports the position and says what holds the picture.
- `VideoSession` is what a player's screen shows: the tracks, qualities and chapters of the title,
  the choices saved for the series, the intro, and the countdown to the next episode.

`DiscMenu` beside them is the menu of a DVD or a Blu-ray, which the server runs. It follows the
menu on the live socket and over HTTP, stores its films and button pictures as files, and sends
the viewer's keys. The app plays the file in `film()`, lays the picture in `highlight()` over it,
and gives `titleRequest()` to `VideoSession` when `changed` says that the disc started a title.

## Watching together

`WatchTogether` in `src/members` is the group of members who watch on a shared device.
`WatchTogetherReporter` sends the progress of the member who started to the others. The device belongs
to the starter's turn, so the group ends when the starter leaves it, signs out or has to approve the
device again.

`WatchTogetherAccess` asks the server for a title with the account of each member. `look()` is for the
page of a title and `beforeStart()` for its start, which waits for the answers. `warning()` then names
the members who cannot see the title, and the reporter leaves them out. A member cannot see it when the
server answers 403 or 404. After any other failure the member is not named, and the next look asks again.

## A send to a shared device

A member can send playback from their phone to a shared device that another member uses.
`SendArbitrator` in `src/members` decides what the send does:

| Sender | Result |
| --- | --- |
| The member who uses the device | It plays at once |
| A member of the group that watches together | It plays at once, and the sender becomes the starter |
| Anybody, while nobody uses the device | It plays at once, and the sender uses the device |
| Any other member | The device asks. A yes ends the group and hands the device to the sender |

`question()` is what the device asks, and `accept()` or `decline()` answers it. No answer within 30
seconds is a no. While the question is open, and after a yes until the title is ready to play, every
other send is refused as busy. The question ends by itself when the server gives the transfer up or the
sender's sign-in ends.

While the app of the shared device is hidden and its music goes on, nobody would see a film or the
question. `HouseholdPlayback::setShowsPicture(false)` refuses every send as busy then, and an open
question too.

When an accepted send does not play, `failure()` says so. It also holds what the send interrupted, if
something played. `resume()` gives the device back to that member and emits `resumed`, and
`HouseholdPlayback` then goes on with the film, or with the queue and its song, at the last position. A
member who had come in by a send and whose PIN nobody entered owes it again.

A send does not ask for the sender's PIN, so it opens only the player, and `showsOnlyPlayer()` is true
for a sender who has one. `duePin()` has that PIN as soon as nothing covers the sender's pages any more:
when the player has closed, when its media has ended, and when the send did not play. `setPlayerOpen()`
says whether a player covers them. Before the app closes the player it calls `leavePlayer()`. When that
returns false, the player closes once `enterPin()` returns true. `cancelPin()` goes back to the player,
or ends the member's turn when none is open.

## Which player plays

Music, a radio station, a book, a film, a disc's menu, a party and a player on another device compete for
one listener. `DevicePlayers` names the players of this device, and five classes in `src/playback`
decide between them:

- `PlaybackCoordinator` starts what the listener chooses. Music that starts closes the film, and a
  film stops the music and keeps its queue. While the device follows a party, a start waits until the
  listener has chosen to leave the party, to add the song to it, or to cancel. The coordinator also
  knows whose playback it is: `setAccount()` ends what the account before was playing and reports it
  to that account.
- `PlaybackCommands` carries out what the account's playback session asks of this device, and refuses
  what this device cannot play before anything stops. A film counts as that while the app shows no
  picture, as on a phone in a pocket.
- `DevicePartyPlayer` plays the item of a party beside the listener's own queue.
- `NowPlaying` describes what plays, here or on another device: its kind, title, subtitle, cover and
  times, and whether it can be skipped or moved in. The player bar, the full-screen page and the
  system's media controls all read this description, so they show the same. The system shows the chapter
  of a book as what plays, which is `controlsItem()`.
- `SpokenControls` has what a listener does with a book or an episode besides, here or on another device: it
  starts one where the member stopped, goes back a little after a pause, skips, changes the chapter or the
  speed, and stops at the end of the sleep timer.
- `EpisodeFile` has the server get the file of a podcast episode and asks once a second how far it is.
  `SpokenControls` waits for it as a part of the start, so what ends a start ends the wait too.
  `NowPlaying` shows the episode meanwhile, in place of what played before, which stands paused.

`SpokenPlayer` plays a book or an episode on `MusicPlayback`, beside the queue, and maps the time in the item to
one of its files and a place in it. The sources of these files differ from those of songs: each has a signed
address that the player opens itself. When the server has to copy the sound first, `TrackSources` asks for the
first byte of the address, which begins the copy, and hands the address to the player once the server answers. A
file that is being converted plays from its beginning only, so at another place `TrackSources` asks again until the
conversion is complete.

An app with one `Player` for everything gives it to `PersonalClient` or `HouseholdClient`.
`SharedPlayer` presents it to the core as one player for music and one for video, and `DevicePlayer`
keeps the four classes together. Two classes tell it whose playback it is: `PersonalPlayer` follows
the signed-in account, and `HouseholdPlayback` the member who uses a shared device. An app of one
person without a player is a remote control: it follows and controls the account's other devices, and
the names that would play on this one do not exist.

`TitlePages` in `src/library` has the pages of films and series that a television shows, and knows
which video belongs to the title that is open. A change of the member empties the pages and reads
them for the new one. `ShownTitle` in `src/app` has what the player says about the film that plays:
its name, the line below it, and the videos of the episodes before and after it.

## Requests

`ApiClient` sends every request to the server. It signs with a fresh DPoP proof, keeps the
server's next nonce, and refreshes an expired access token once for all requests that wait
for it. A request whose address belongs to another server gets no credentials. A request
with credentials or a body is never redirected: a 3xx answer is a failure that names the new
address, because a redirect would carry the token or the password there.

The hardware of a phone can take tens of milliseconds for a signature, and a page asks for many
pictures at once. A request with `canWait` therefore stands in a line: the client signs one of them at a
time, when the loop has nothing else to do. Whatever a person does goes first, and a picture that is
cancelled before its turn is never signed. `library.image` asks this way.

The pictures leave connections free as well. Otherwise the next page would wait until a slow server has
sent them. Requests of the line take at most two thirds of `Http::connections()`, and the next one goes
when one of them has ended. The Qt client has six connections to a server, so four pictures are on
their way at once. The Android app has 20, and so has the Qt client over HTTP/2, so there are 13.

The share comes from a measurement of the Qt client over HTTP/1.1. The server took 600 ms for a picture
and 400 ms for each of the two answers of the Movies page. With four pictures at once the page had both
answers 426 ms after the key, with five after 763 ms, and without a bound after 1380 ms. Thirteen
covers took 2.4 s with the bound and 1.8 s without it. On a server that sends a picture in 20 ms they
took 84 ms and 64 ms.

`failureOf` turns an answer that is not ok into a `Failure`: the server's message where it
gave one, else a sentence about what happened, with a code such as `server_unreachable`.
Every client shows that message.

## The server's data by name

A screen names what it shows, such as `library.albums`, and gets rows, states and failures. It
knows no route. `NamedRoutes` in `src/library` connects a name with a route of the server, and a
line in a file of `src/app` is enough for most of them:

```cpp
routes.read("library.albums", {.path = "/api/albums/", .parts = Parts::Page, .families = {"catalog"}});
routes.write("playlists.rename", "PATCH", "/api/playlists/{playlistId}");
routes.upload("albums.setCover", "/api/albums/{albumId}/cover", "cover");
```

- `read` adds a state. A `Resource` reads the value, or the rows of a list in numbered, offset or
  cursor parts. A change in one of its data families reads it again, but only while the screen is
  shown. The changes of 100 ms become one read, reads keep 500 ms between them, and a failed one
  is repeated after 1 second and then after ever longer waits, up to 30 seconds. The waits also
  grow for a later part that keeps failing while the parts before it can be read. What is shown
  stays until the whole answer is there. Only the newest read counts. `describeRow` and
  `describeValue` add what every client shows of the data, such as a length as text, and `arrange`
  groups or leaves out rows of the parts read so far. Pass a function instead when the request
  depends on the parameters.
- `write` adds an operation. A parameter in braces goes into the path, the others into the body.
- `upload` adds an operation that sends a picture as a form.
- `uploadFile` adds one that sends the bytes of any other file as they are, up to a size that the operation names.
- `document` adds preferences that clients save over each other with a version. One save runs at a
  time. When another client saved first, `conflict` in the state has the server's version, and the
  operations `<name>.keep` and `<name>.adopt` settle it for one side.

`read` and `write` also take rules, `ReadRules` and `WriteRules`, for what a route needs besides
its line. `prepare` checks the parameters before the server is asked and refuses them with a
sentence. `refused` says the server's refusal in other words. `complete` and `accepted` add to
the value what the answer leaves out. For data that has no family, such as parties, a read names
the signals in `readsAfter` after which it reads again, and `sampleEvery` sets the seconds
between two reads.

Write a class of its own when an operation needs a rule: when it depends on an answer, changes
several things or has states between. Add it to the `Registry` with `addOperation` or `addState`.

When a screen shows data that it also changes, send the changes through an `OwnChanges` and pass its
`follow` to `read`. The states that follow it take no answer while a change is being saved, since the
server may have given that answer before the change. They have the new data before the operation reports.
Such a screen neither sets `held` during its writes nor reads again after them. `addChange` makes an
operation of a change.

A change that has to show before the server has answered needs a class of its own. `PageMarks` does this for
the bookmarks of an open issue. It keeps the marks that were read apart from the changes that wait for an
answer, and shows the marks with those changes made. A read that is on its way when the member presses is
dropped and made again after the change. When the server refuses, the change goes and the marks are read
again, because the change may have been made and only its answer lost. An `OwnChanges` sends the requests, so
they arrive after the screen has gone and two changes of one page keep their order.

A request that adds something each time must not be repeated when its answer is lost. A highlight is one.
`PageMarks` reads the marks first and compares them with what it sent. A new mark with the same page, color
and lines was made by that request; without one the change has failed, and only then may the member's next try
go out.

`PageMarks` for issues and `BookMarks` for books share these rules in `MemberMarks`, which knows no page and no
chapter: each of the two says how its marks are read, sent and compared.

The words of a page never reach an app. `PageWords` reads them, `word_selection.h` has the rules of a selection
as plain functions, and `ReaderSelection` decides what a hand or a key means. An app draws the boxes that the
state of the reader has, in shares of the page, and forwards what is touched and pressed. The web app has the
same rules in `word-selection.ts` with the same test names, so change both together.

A book is laid out by an engine in a browser view of the app, the package `ui/book-view`, and `BookReader`
decides what it shows. The app carries messages between the two and draws the bars, the ribbons and the panels
that the state describes. It hands every event of the engine to `books.hear`, takes the commands with
`books.takeCommands` when their count in the state has grown, and answers the view's requests for files with
`books.fileHead` and `books.file`. The core refuses a path that is no file of the open book. Shares of a book
count the characters of the sections that belong to its reading order, as the server and `Book` in the engine
count them. `BookOutline` has that rule for the core; change the three together.

A choice that belongs to an account on one device stays in the app's `Storage` instead of on the server.
`ReaderViews` keeps the page layout, the fit and the paper of the reader there, and the order and the filter
of the issue lists, in one entry for each account. `BookViews`
does the same for the look of books. `addServerNames` therefore takes the `Storage` and the `Log`.

`api-routes.json` in the package lists each route the clients call, with the fields they send and
read. A new name for a new route needs its entry there:

```sh
node packages/baander-client-core/scripts/check-api-routes.mjs
```

In QML, `ClientRead` shows a state of this kind and `ClientActions` calls operations. Declare a
`ClientRead` as a direct child of its page, because it tells the core whether the page is shown:

```qml
ClientRead { id: albums; client: root.client; name: "library.albums"; parameters: ({ sort: "title" }) }
ClientActions { id: actions; client: root.client }
```

Set `held` during unsaved edits, and during the page's own writes unless the core holds its states
meanwhile; nothing changes under them then.
`node ui/qt/scripts/check-domain-routes.mjs` fails when QML or a Qt class names a route itself.

A page test puts a `ScriptedClient` between the page and its fake server, so it covers the name,
the route and how the answer is read.

## Signing in

`AccountSession` is the account of a client that one person uses, such as the desktop app. It
restores the stored session, signs in with a password and a second factor, registers an
account, resets a password, verifies an email address, sets up a guest, approves devices and
other apps, and signs out. Its commands take plain values and return nothing. The state
changes, a signal tells which part, and `finished` reports how an operation ended.

A sign-in uses a key and an API client of its own until the server accepts it. The running
session goes on when the server refuses. When it accepts, the new account takes the place of
the old one, and the old session ends like a logout.

`DeviceFlow` signs in a member of a shared device, such as a television. It shows a code and
its QR code, polls at the interval the server asks for, and stores the member who approves.
It replaces a code that expires, waits while the server cannot be reached, and does not poll
while the app has set it inactive.

`PendingKey` removes the key of a sign-in that did not succeed. `serverAddress` checks the
address a person enters. The app stores the address and turns an international host name into
its ASCII form first. `ApiClient::checkServer` asks whether a Bånder server is at an address,
before anybody signs in there.

`ServerAnnouncements` in `src/live` lists the servers that answer a search of the local network.
The app has the socket and hands over what it receives. The class decides which answers count,
because anybody on the network can send one.

## Stored sign-ins

`KeyStorage` gets the app's key stores in the order they are preferred. A new key goes to the
first one that works, and to the last one when that fails. What uses a key stores the name of
the key's store beside its id.

`SessionStore` keeps the session of a client for one person, `MemberStore` the members of a
shared device. Both record the origin of the server that gave the tokens. After a change of
the server's address nothing of theirs is sent: the session and the members wait in storage
until the address returns. A sign-in at the new address ends the stored session it replaces.

`PendingLogouts` tells a server of a logout that happened without it. An entry that exists and
cannot be read is reported, and never replaced by an empty one.

`tests/stored` holds entries that a client from before the core wrote. The tests read them,
because a client that updates must stay signed in.

## The members of a shared device

Several members can be signed in on a television at the same time, and one of them uses it.
`MemberStore` holds them all. The classes in `members` that speak to the server take a
`MemberAccess`, which names that store and the platform services they share.

| Class | What it decides |
|---|---|
| `MemberApi` | the API client of one member: it stores new tokens, and marks the member when the server has ended the sign-in |
| `MemberLiveSessions` | which members have a `MemberLiveSession`, the live connection through which they can play on the device |
| `ActiveMember` | who uses the device now |
| `MemberPicker` | what the choice of a member shows, and what choosing one asks for |
| `PinStore`, `PinService` | the PINs, and clearing a forgotten one after its member has approved the device again |
| `MemberSettings` | the settings of one member |
| `MemberManager` | signing a member out at the server and removing what is stored of them |

`ActiveMember::switchTo()` releases the member before. Their session stops what it plays on
the device, reports that registration as closed and registers the device again. The next
member becomes active after that. When the connection of the member before is lost, the next
one waits five seconds for it at most, and the device registers whenever it is back. A second
switch is refused while one runs. `leave()` releases the member and leaves the device to
nobody. A device without capabilities plays nothing, so it is not registered and a release has
nothing to stop.

The sessions follow `MemberStore`. A session ends when its member is removed, has to approve
the device again, signs in with a new key, or belongs to another server than the current one.
An answer that arrives afterwards changes nothing.

`HouseholdClient` puts these classes together for a client in another language. It makes the
names of the server's data for a member when their turn begins, on the API client of their
session, because only one client may refresh a member's tokens. When the turn ends, every call
and watch fails with `member_changed`. A watch does not start over for the next member: its
parameters can name an album or a playlist that only the earlier one may see.

`HouseholdPlayback` gives the device's one player to the members. The Qt client's TV mode and
`HouseholdClient` both use it, so what follows holds for both:

- The player belongs to the member who uses the device. A change of the member ends what plays, and
  the position goes to the member who watched, also after their turn. A report that could not be sent
  [waits](#reports-that-wait) until their connection is back.
- `beforeStart()` starts a title once the server has been asked about each member of the group. The
  warning is about the title that plays, and about the page given to `look()` while none does.
- `leavePlayer()` closes the player, or asks for the PIN of a sender first.
- A group ends when somebody who did not start it uses the device.
- `suspend()` is for an app that sleeps or exits: senders get an answer, the last position is sent, and
  the server hears that playback has ended before `done` is called. `resume()` registers the device again.
  When a television is switched off, `HouseholdClient` then takes it from its member, because somebody else may
  switch it on. Only a single member without a PIN keeps it.

In `HouseholdClient` some names of playback belong to the device and others to a turn. A state that
shows what the device does, such as `playback`, `video` or `members.send`, keeps its watchers when the
member changes, because the player is the same and the next value is about the next member. The
operations on sends and on the group are the device's too, since they decide whose turn is next. An
operation on what plays, such as `playback.pause` or `video.open`, belongs to the turn: one that a
member called may not act on the next member's playback, so it fails with `member_changed`. Names for
other devices, such as `playback.moveTo`, do not exist: whoever stands at a shared device does not
control the phones of its members.

Without a player there are none of these names. The device then announces no endpoint, so the server
offers nobody to send to it.

The token of a member comes from the device sign-in, and the server refuses it some routes that a
person's own session may use. One is `/api/live/recovery`, which tells a client after a change of
rights what it may follow. `LiveUpdates` opens a new connection when it is refused there, since a
new subscription tells the same. It then does not ask that route again until the next `start()`.

## One thread and one loop

An app calls the core from one thread. `Loop` keeps the core's tasks and timers, and the app
calls `Loop::run()` when it was asked to. In the Qt client `QtLoopHost` does that from the
event loop. A debug build stops when another thread calls in.

- An answer never arrives inside the call that asked for it.
- An object makes its callbacks through its `Scope`. When the object goes, its callbacks do
  nothing.
- `Loop::run()` ends after 5 milliseconds, or after the one task that took longer, and asks to be called
  again at once. The app's own events get their turn in between.
- A repeating `Timer` whose periods passed while the computer slept runs once.
- A task may open a dialog that runs the app's event loop. The loop goes on inside it.

## Clients in other languages

`include/baander_client.h` is a C interface for Swift, Kotlin and C#. The app fills a table
with its own functions for the platform services and creates a client with it. It starts an
operation or watches a state by name and gets JSON back:

```c
int64_t albums = baander_client_call(client, name("library.albums"), json("{\"page\":1}"));
int64_t session = baander_client_watch(client, name("session"), json(""));
```

Each value or failure arrives as an event with the id that the call returned. An event can
carry bytes beside its JSON, such as a cover. A larger file goes past the core:
`baander_client_call_for_file()` starts an operation such as `books.file`, and the request that it
leads to names the id of the call as its `buffer`. After the head `http_receive` says whether the
body is the file or the words of a refusal. The app hands the file on as it arrives, and a slow
reader can hold the server back.

The table's `device` says in JSON how the account's other devices name this one, and what its
player can play. For loudness normalization the app fills in `measure_loudness`: it decodes a song on
a thread of its own, passes the samples to `baander_measure_loudness()`, which any thread may call, and
reports the result with `baander_client_loudness_measured()`.

- The core works inside `baander_client_run()` only. Every other function takes a note and
  asks for a wake-up, so an app may call it from inside a callback.
- An app reports what became of a request with the id the core gave it. A report for a
  request that has ended or was cancelled does nothing and says so.
- `baander_client_destroy()` cancels what is open and then releases the app's context, once.
  Inside a callback the release waits until the core's own functions have returned. It sends
  nothing, so an app with a player calls `live.pause` first and waits for its event.
- After `live.pause` has reported that a device of one person goes, the device registers with another page
  identity. The server applies a report that arrives late to later registrations of the same page only, so it
  cannot end the one of an app that is back.
- No C++ exception leaves the library. A fault of the core is an event with the code
  `internal_error`.

`baander_client_create()` makes the client of one person. A television that a household shares
calls `baander_client_create_for_household()`, which also takes the name of the device and a table
that hashes a PIN with Argon2id. The table is optional; without it the members have no PIN. All
other functions are the same for both clients.

`PersonalClient` puts together what one signed-in person needs and adds its names to a
`Registry`, and `HouseholdClient` does so for a shared device. The
[README of the package](../../../packages/baander-client-core/README.md#names) lists the names.
Those for the server's data come from `addServerNames`, which the Qt client's `DesktopClient`
calls too. The Qt client does not use the C interface.

`Package.swift` builds the library and a Swift layer over the C interface for macOS, iOS and
tvOS. The app implements `ClientServices` and uses `BaanderClient` on the main actor:

```swift
for try await session in client.watch("session", as: Session.self) { show(session) }

let albums = client.watch("library.albums", ["sort": "title"], as: AlbumList.self)
albums.more()       // when the end of the list comes into view
```

A television passes a `Household`. For PINs it has a `PINHashing`: the systems of Apple have
no Argon2id, so the app brings a library for it.

```swift
let client = BaanderClient(services: services, household: Household(pins: hasher))
for try await pairing in client.watch("members.pair", as: Pairing.self) { show(pairing.code) }
```

An app that plays has a `MediaPlaying`, and its `DeviceDescription` says what that plays. The
protocol has what every player does and none of the `PlayerAbilities`: the core opens each item after
the end of the one before it, and the server makes streams with the chosen sound and subtitles. The
package passes the body of a request on to the buffer that it fills, so `Networking` has nothing to
do for it. A `LoudnessMeasuring` beside it decodes songs, and `Loudness.measured` measures them.

The Swift layer holds no rule. `swift test` runs its tests on macOS, and also on Linux with
GCC 14's standard library installed.

`kotlin` is the same layer for Android, as the module `:client` of the Gradle build in `ui/android`.
The app implements `ClientServices` and creates a `BaanderClient` with a `Looper`. The core works on
that looper's thread and calls every service there. The functions of `BaanderClient` may be called from
any thread:

```kotlin
val client = BaanderClient(services, coreThread.looper)
client.watch<Session>("session").conflate().collect { show(it) }

val albums = client.watch<AlbumList, _>("library.albums", mapOf("sort" to "title"))
albums.more()       // when the end of the list comes into view
```

- Each collection of a `Watch` is a watch of its own and ends with its coroutine scope. It gets every
  value, however slowly it takes them. A screen that shows a state can `conflate()` it. The names that
  report changes, `live.changes`, `party.news`, `notifications.arrived` and `adminLogs.entries`, are
  collected as they are.
- `receive` gets a file and hands each part to a `FileReceiver` on the thread of the app's networking, which
  waits as long as the receiver takes. `Networking` may therefore not bring the body on the client's thread.
- A looper's timers stand still while the device sleeps, and the core's clock goes on. The app calls
  `deviceAwoke()` when the device wakes, and the core then does what has become due.
- `MediaPlaying` has every function of the C interface's player. The player lists its `abilities`, and the
  core calls only the functions that belong to them.
- An app that can decode songs has a `LoudnessMeasuring`. It passes the samples to `Loudness.measured` on a
  thread of its own, as 32-bit floats in direct buffers, and the core reads them there without a copy.
- Android has no Argon2id either, and the library has the reference implementation built in. A television
  passes `Household(Argon2)`.
- `SoundChain` applies the stages of `MediaPlaying.setSound` to 16-bit samples in direct buffers, for a player
  with the ability `PROCESSING`. [The sound chain](#the-sound-chain) describes what it does.
- A service that throws has failed. The core gets the reason when it waits for an answer, and the app's
  log gets it otherwise.
- The app closes the client before it ends the looper. Until then the core holds the services.

Text crosses between Kotlin and C++ as UTF-8 bytes, because JNI's own strings write emoji differently.
`java.cpp` lists the methods that native code finds by name, and `consumer-rules.pro` keeps them in an
app that R8 shrinks. The library exports `JNI_OnLoad` alone. When `BAANDER_CLIENT_INTERFACE` grows, an
assertion in `library.cpp` stops the build until the layer has been adapted.

The Kotlin layer holds no rule either. Its tests run on the computer that builds it, without a device.

## Portable C++

GCC with libstdc++, Clang with libc++, Apple Clang and MSVC build the library.
`scripts/check-includes.mjs` refuses headers and names that reach the operating system or
that Apple's standard library lacks, such as `std::move_only_function`. Reading a number with
a fraction goes through `Json`, because `std::from_chars` cannot do it on Apple's older
systems. MSVC cannot compile a raw string with a backslash inside a `CHECK` or another macro
that prints its argument, so such a text goes into a variable first.

MSVC also ends the temporaries in the range of a `for` loop before the body runs. GCC and
Clang keep them until the loop ends, so `for (auto part : split(json["x"].string(), ' '))`
works with them and reads freed memory on Windows. Put the value into a variable first. `Json`
is safe there: on a temporary, `[]`, `at()`, `items()` and `members()` move their part out.
`-DBAANDER_CLIENT_SANITIZE=ON` with GCC 15 or later turns that extension off, and the
address sanitizer then stops in such a loop when a test runs it.

JSON is the core's own `Json`. Reading the wrong type gives the default and a missing member
gives null, so an answer from the server can be read without a check at each step.

## Moving a rule into the core

A rule can still turn up in QML or in a Qt class. It moves together with its tests:

1. When the code does something on purpose that no test covers, write that Qt test first.
2. Write the rule in the core, with its cases as doctest cases. They use the services in
   `tests/support` and move the clock by hand, so no test waits.
3. Call the core from the app. A Qt class stays only where QML or other C++ needs its
   properties and signals, and it forwards to the core.
4. Delete the Qt tests whose cases the core now has. Name the core test in the commit.
