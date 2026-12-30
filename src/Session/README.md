# Session

Coordinates an account's playback destination, media selection, music queue and
playback position. Browser adapters execute media commands; Session records the
intent and accepts acknowledgements from the endpoint that owns each command.
Each browser tab registers and runs its own playback endpoint. Local music and
video playback require no casting companion or companion pairing.

Video media may carry optional `viewing` metadata with `titleKind` (`episode`,
`movie` or `extra`) and the opened title's `titleId`; `publicId` still identifies
the exact video file. [PlaybackMedia](Domain/Model/Playback/PlaybackMedia.php)
carries this metadata, and [PlaybackStore](Infrastructure/Doctrine/PlaybackStore.php)
persists it in the existing media JSON. Snapshots and command payloads retain it.
Contextless loads clear it, including loads of the same file;
audio selections cannot carry it. A matching recovery checkpoint retains the
stored context even when an older client omits it
([ListeningSession](Domain/Model/ListeningSession/ListeningSession.php)). Session
authorizes the selected video through Media's playback access port; the opened
title remains subject to Activity's progress access and association checks
([PlaybackCoordinator](Application/Service/PlaybackCoordinator.php),
[RecordVideoProgressHandler](../Activity/Application/CommandHandler/RecordVideoProgressHandler.php)).

## Domain Concepts

- **ListeningSession** — One aggregate per user, enforced by unique `user_id`.
  It holds a selection, music queue, current track index, source-time position,
  rate, desired and observed playback states, selected destination, active
  endpoint incarnation and revision. The selection is a song, a video or a spoken
  item, which is a book or a podcast episode.
- **Device** — A registered browser device identified by its client-generated
  `device_id` and owner. A device's first registration supplies its name, and later
  ones only its history; endpoint registration supplies the authority to execute
  playback commands. Renaming a device also renames its destinations, except those
  registered under a name of their own. Forgetting a device removes its registration
  while an existing playback endpoint retains its own lifecycle.
- **Playback destination and incarnation** — A destination identifies a browser
  tab, a TV, or a phone or tablet, and its registration names its kind, `browser`
  (the default), `tv` or `mobile`; the server treats the three kinds alike. Each
  connection registers a fresh incarnation, epoch and capability.
  Presence and capabilities describe whether that incarnation is available.
  A disconnected or expired incarnation can still have unconfirmed playback.
- **Page identity** — A random UUID that a browser document creates once, keeps
  in memory and sends as `pageId` with every registration. It is never stored, so
  a reload, a duplicated tab or a restored browser session gets a new one, while a
  page restored from the back/forward cache keeps its own. The incarnation row
  holds it in `page_id`; no snapshot carries it. With the tab, it tells a new page
  from a live page that registers again (see
  [Pages that register again](#pages-that-register-again)).
- **PlaybackTransfer** — A handoff with an attempt identity, source and target
  incarnations, retained cursor and desired state. It moves through `preparing`,
  `quiescing` and `starting`, then commits or enters failure or uncertainty.
- **Disclosed command** — A command that was included in a snapshot built for its
  own incarnation. That snapshot is the only way a command leaves the server, and
  `playback_commands.disclosed_at` records the first time it happened, in the same
  transaction. A command without the mark cannot have been executed.
- **Receiver media grant** — A short-lived delivery capability scoped to one
  account, playback session, destination and media item. Its opaque token is
  stored only as a hash and appears in receiver delivery URLs; delivery resolves
  the grant and checks the session still names its media and is not stopped, or
  that an open transfer starts that media at the grant's destination.
  Renewal and revocation require the owning account and recheck library access.
- **Companion association** — A paired local companion bound to one account and
  one device row. A one-use pairing code creates it and yields a credential stored
  only as a hash server-side. Its dedicated channel tickets carry the companion
  scope, which may register only DLNA or Cast destinations on its own device,
  answer their playback commands and issue receiver grants for their destinations.
  Revoking the association marks it inactive and revokes its destination grants;
  existing sockets fail their next authority check.
  Pairing and revoking lock the account's row `FOR KEY SHARE` before any other row,
  so an account deletion waits before its cascade reaches theirs.

## Ports

| Interface | Implementation | Purpose |
|-----------|---------------|---------|
| `ListeningSessionRepositoryInterface` | `ListeningSessionDoctrineRepository` | Persist listening-session aggregates |
| `DeviceRepositoryInterface` | `DeviceDoctrineRepository` | Persist device registrations |
| `DevicePortInterface` | `DeviceAdapter` | Register, list, rename and forget devices |
| `PlaybackCoordinationInterface` | `PlaybackCoordinator` | Apply controls, endpoint registration, transfers, acknowledgements, observations and reconciliation |
| `PlaybackStoreInterface` | `PlaybackStore` | Lock session state and persist destinations, incarnations, transfers, command intent and request identity |
| `PlaybackConnectionsInterface` | `PlaybackCommandRelay` | Bind authenticated WebSocket connections and replay snapshots and pending commands |
| `PlaybackClientPresenceInterface` | `PlaybackClientPresence` | Tell Transcode, in one read, which of the given browser tabs, each named by an endpoint identity, have held no available registration for a given time, so the media streams those tabs requested can end |
| `ListeningSessionInteractionInterface` in Shared | `ListeningSessionInteractionAdapter` | Connect the shared WebSocket controller to playback coordination and connection binding |
| `ReceiverPlaybackGrantInterface` | `ReceiverPlaybackGrantCoordinator` | Issue, renew, revoke and resolve scoped receiver delivery grants |
| `ReceiverPlaybackGrantStoreInterface` | `ReceiverPlaybackGrantStore` | Persist receiver grants and read their session context |
| `CompanionAssociationInterface` | `CompanionAssociationCoordinator` | Pair companions, issue channel tickets and validate companion endpoint/destination authority |
| `CompanionAssociationStoreInterface` | `CompanionAssociationStore` | Persist pairing codes and associations and read companion-owned destinations |

`PlaybackCoordinator` validates media through Media's
`PlaybackMediaAccessInterface` and commits state with command intent through
Shared's `TransactionPortInterface`.

## Persistence

Every table of the context has a Doctrine entity under
`Infrastructure/Doctrine/Entity/`: `ListeningSessionEntity`, `DeviceEntity`, the
four playback coordination entities `PlaybackDestinationEntity`,
`PlaybackDestinationIncarnationEntity`, `PlaybackTransferEntity` and
`PlaybackCommandEntity`, `ReceiverPlaybackGrantEntity`,
`CompanionPairingCodeEntity` and `CompanionAssociationEntity`. These entities are
`readOnly` and hold every reference to another table as a scalar `Uuid`. Each of their foreign keys references `(id, user_id)`,
which an ORM association cannot target, so `PlaybackSessionSchemaListener` declares
the eight composite keys and `SessionForeignKeys` the owner keys to `users`.
Migrations create the tables and their check constraints; schema comparison checks
everything else against the mappings.

`PlaybackStore` runs under the account's advisory lock and the session row lock.
Its statements take three forms:

- **Insert.** A new row is persisted, flushed and detached in the method that
  creates it. A later read of the same operation therefore finds the row, and no
  managed entity outlives the call.
- **Update.** One DQL `UPDATE` whose predicate is the guard. No entity is loaded.
- **Read.** DQL hydrated to plain rows keyed by column name, never to managed
  entities. The coordinator reads an endpoint before it holds the lock, and the
  relay serves every socket of a worker through one entity manager; a managed copy
  would go stale behind both.

The database clock stamps every stored instant except a recovery credential's
expiry, which the PHP clock sets thirty days ahead. An update stamps in its
statement. An insert takes the transaction's `CURRENT_TIMESTAMP`, read with a row
the method needs anyway.

`playback_destination_incarnations.page_id` holds the page identity of the
registration that created the row. It is nullable and has no index, constraint or
default. Only a registration compares it, on the
rows of the incarnations the session names; a row without one names no page.

Three guarded updates serve the releases and the succession described below.
`retireIncarnation` ends a registration without renewing its presence and keeps
the first retirement time; it records `stopped` and a cursor only when the caller
passes them, and changes nothing on a row that is already retired and `stopped`.
`succeedIncarnation` addresses an incarnation's unanswered commands to its
successor and the successor's epoch, keeping their disclosure mark, and
names the successor in each role the earlier incarnation holds in an open
transfer. `reportCursor` records a cursor and renews presence, and leaves the
reported playback state alone.

Five statements stay SQL:

| Statement | Reason |
|-----------|--------|
| The account advisory lock in `lockSession` | DQL has no advisory lock, and this lock serializes the first insert of a session row |
| The insert of a missing session row, `ON CONFLICT (user_id) DO NOTHING` | It absorbs a row created outside the account lock, where a unit-of-work insert would fail and close the entity manager. It runs only when the locked read finds no row |
| `retireConfirmedPausedBrowser` | The proof is one predicate over the session's whole command ledger, with `UPDATE … FROM … RETURNING`, a JSON operator and the database clock. It also derives the revision that later queue edits and volume changes left |
| `retireConfirmedStoppedBrowser` | The same statement shape, so the two proofs stay in one form |
| The recovery expiry check in `localRecovery` | It compares against `clock_timestamp()`, the clock as it stands after the transaction waited for its locks. DQL offers only the transaction's start time |

`PlaybackSnapshotCostTest` holds the number of statements a relayed snapshot and a
control may send, because the relay builds a snapshot once per second for every
bound socket. The ceilings are 6 for a snapshot to an unbound socket while the
runner plays, 9 for a bound socket while the runner rests, 10 for the snapshot that
first shows a command to its runner, and 21 for a control that issues one command.

## Events

| Event | Trigger | Payload |
|-------|---------|---------|
| `DeviceRegistered` | Recorded by `Device::create()` when a device is first registered; no code drains and dispatches it | `user_id`, `device_id`, `occurred_at` |

Playback commands and complete snapshots use the coordination ports and durable
command ledger.

## Interactions

1. A browser registers its device, then registers an endpoint for its tab and
   connection, naming its page. The returned capability stays in tab memory.
   A web page sends no control until it holds an answered registration. A
   control issued while its registration is in flight waits for the answer, for at
   most 15 seconds; one issued while the socket is closed and no registration is in
   flight is refused at once. Reconnecting creates a fresh incarnation, and the old
   capability stays valid for the old one. A page whose socket closed stops its
   players at the close.
   Unless one of them still plays, it then sends a
   [close report](#close-report) for its earlier incarnation with the old
   capability before it registers again. A page whose socket was replaced without
   a close keeps playing and registers again as the same page.
2. Controls carry a request identity and expected session revision. The available
   actions are `load`, `play`, `pause`, `seek`, `stop`, `volume`, `queue`,
   `subtitle` and [`rate`](#books-and-episodes). A control that brings media is
   refused with `The destination cannot play this media kind.` when the active
   destination does not name the kind among its capabilities, as a transfer is.
   Loading supplies the media selection; queue edits preserve the current media,
   position and playback state. Volume is a fraction from zero to one and requires
   destination support. A load that changes the media and names no position starts
   at zero: the session has one cursor and no resume position per media.
   While a video is selected, that cursor is the video's, although the snapshot
   still carries the music queue: a client that shows the queue's current song
   keeps the song's position itself and names it when it loads the song again.
3. Session commits the control and its command intent in one transaction. An
   identical repeated request returns the original command result. The control
   response exposes that result as `requestResult`, including a pending or settled
   outcome; general snapshots omit it. Supplying `incarnationId` with its
   `X-Baander-Playback-Endpoint` capability also returns that endpoint's pending
   commands after commit. The browser executes them without waiting for the relay
   timer. Delivery identity does not change the logical request or its saved target.
4. A transfer prepares the target without playing, quiesces the source and captures
   its final cursor, then starts the target. A matching acknowledgement commits the
   active destination. Rejection before quiescence leaves the source unchanged;
   uncertain startup leaves it recoverably paused while reconciliation requests
   a target stop. A transfer that runs out of time is uncertain only when its start
   was disclosed to the target. Otherwise it fails: a target that was never shown a
   start cannot be playing.
   A target answers its prepare once its player is ready to play; for a video,
   once its stream is ready, which can take longer than the 20-second command
   lifetime. A prepare and a preparing transfer therefore wait 120 seconds, and
   every later step waits the command lifetime. A preparing transfer fails at once
   when its target's registration lapses or is retired, so a closed or crashed tab
   does not hold the session for the whole 120 seconds. A quiescing transfer fails
   the same way when its source's registration does: the target is never started
   beside a source that may still be playing. A tab whose listener leaves
   the title page before playback starts refuses its own prepare, which fails the
   transfer. A destination refuses a prepare with one of two reasons of its own:
   `declined_at_destination` when nobody accepted the send at a TV, and
   `destination_busy` when a TV was already asking about another send, when nobody
   can see the TV, and when a phone that shows no picture is sent a video. The
   phone refuses the `load` of a video the same way. The sender reads the reason in
   the transfer's result, and the web client's playback destination control then
   reads "The destination declined." or "The destination is busy." until its menu
   is opened again.
   A transfer can bring the title that its target starts: the media, and optionally
   its queue, index, position and whether it plays or waits. The rules of a load
   decide whether the member and the target can play it. `prepare` and `start` carry
   the title to the target. The session keeps what it holds, its source is asked to
   quiesce that, and the title replaces it in the transaction that commits the
   transfer. A refused or expired start therefore leaves nothing to restore. The
   active runner can be the target too. It is then prepared like any other, nobody
   is asked to quiesce, and a refusal leaves its own playback as it was. A phone
   plays what its listener chooses at once when the session's runner is not playing,
   and then sends this request with itself as the target. It answers `prepare` and
   `start` for what it already plays, and the earlier runner is asked to quiesce.
   The web client reads a transfer's state again, under the same request identity,
   whenever the session revision changes. A read that the network dropped or that
   timed out settles nothing: the client reads again after one second, and gives
   the transfer up only when its reads have gone unanswered for 30 seconds. A read
   cut off because the page disconnected still fails the transfer at once; a
   transfer waiting to be read again is read once the page has registered again.
   Failing the transfer on a dropped read would report a playback as failed while
   the server still carries it out, and the page would then play it without its
   player view.
   A failed transfer sends its target nothing further. The browser lets go of a
   player it only prepared once the session names the page neither as the runner
   nor in a transfer, so the preparation does not keep its stream alive. In the
   same case it silences a player that is still playing, once, without
   acknowledging anything: another tab has taken the session over. A paused or
   stopped player is left alone, because the session may have released a paused
   tab that is still open, and a stop would close its movie.
5. The destination executes commands and acknowledges their command, attempt,
   revision, incarnation and epoch. Observations report actual playback state,
   position and supported volume. They renew presence but do not commit transfers.
6. `PlaybackCommandRelay` checks bound connections once per second and sends
   changed complete snapshots or pending commands. HTTP snapshot recovery uses
   the same coordinator; the web client no longer reads `GET /api/session/snapshot`,
   because the socket and the answer to each of its session requests carry every
   snapshot it uses. A stop retains the media, queue and cursor, and remains
   unconfirmed until the destination acknowledges it.

Receiver delivery runs through `ReceiverPlaybackGrantInterface`. Issuing a grant
requires the destination to belong to the account, the requested media to be the
session's current media while playback is not stopped, and current library access.
A companion asks for a grant already when its receiver is told to `prepare` and
again for `start`, and the session does not yet hold a title that the transfer
brings. Issuing, renewing and resolving therefore also accept that title while the
transfer is open, only for the destination it goes to, and whether or not the
session is stopped. A transfer that was refused, that failed or whose step ran out
of time no longer counts, nor does one that waits for its target to confirm a stop.
From the commit on, the session's media decides again.
The receiver fetches track, video or HLS manifests and children from `/api/receiver/`
with the opaque token; the media and transcode adapters validate the grant, the
media identity and the execution generation on every delivery. Resolving a grant
otherwise fails once the session stops or selects another item, and renewal or
revocation stays with the owning account.

Changing tracks on the active device is an ordinary control. The selected media
is authorized on load, play and seek. Queue entries are rechecked when the queue
changes; an unchanged queue adds no repeated access lookups. Both immediate HTTP
delivery and relay delivery use the same command identity and execution guards.

## Books and episodes

Media of the kind `spoken` names a book or a podcast episode by its public ID,
whatever number of files it has. It stands beside the music queue, as a video
does: the queue and its index stay as they are. The session's position is the time
in the whole item. `GET /api/spoken-items/{publicId}` lists the files with their
start in the item, and a client maps a time to a file and an offset with it. The
end of a file is the beginning of the next one.

`rate` says how fast the item plays, from 0.5 to 3 in steps of 0.05
([PlaybackRate](Domain/Model/Playback/PlaybackRate.php)). A song and a video play
at 1. Snapshots carry the rate, and a client that shows the time of another device
moves it at that pace. Where a snapshot or a command has no rate, it is 1.

- A `load` or a transfer with media may bring a rate. Without one the item that the
  session holds keeps its rate, and another one begins at 1.
- The `rate` control sets it on the active destination. The session takes the rate
  with the answer, not with the request. The answer is `applied` with the `rate`
  that the player has and the `position` where it changed, from which the other
  clients count on. A device that names `spoken` among its capabilities takes a
  rate; there is no capability for it.
- While no device runs, the control changes the session at once and closes as
  `retained`.
- An observation of the active destination may carry the rate, so a change that the
  listener makes on the device itself arrives with it.

A rate can neither start nor stop playback. Everything this page says about an
unanswered or later volume change holds for a change of the rate too.

## Browser-local recovery

Eligible local adapters can recover after a reload or closed tab. Before executing,
the browser acquires an exclusive Web Lock and commits a separate recovery
credential to IndexedDB. Its lifecycle fence pauses owned media elements and
prevents delayed callbacks from restarting them. Music also fences graph output
without changing the listener's EQ or volume settings. Releasing a lock alone does
not establish that playback stopped. The release by a registration from another
page of the same tab still rests on the lock: the web client claims a tab identity
only while it holds that tab's lock, and a page gives the lock up only by ending or
by entering the back/forward cache, after it has fenced its players at `pagehide`.
A second page of the tab therefore registers only after the first has gone (see
[Pages that register again](#pages-that-register-again)).

A page recovers its own tab's record only when its players are silent. A page whose
socket was replaced without a close, or whose player still plays after a
disconnect, keeps its own record, because a recovery would tell the server that a
playing tab had stopped. Records of other tabs are recovered as before.

`POST /api/session/recover-local` requires the authenticated owner and a credential
bound to the previous incarnation and tab. It retires that incarnation and retains
the media and queue paused when the recovered browser was the active runner. A
saved cursor is accepted only when its media, queue position and revision still
match. Recovery during a transfer preserves any unconfirmed execution on the other
endpoint. Replaying a consumed credential returns its recorded result without
changing a later transfer.

The server stores only the credential hash. This credential cannot execute
commands or authorize media delivery; the normal execution capability remains in
memory. Browsers without the required storage, locks or qualified stop behavior
retain ordinary playback with automatic recovery unavailable. External receiver
routes require their own stop confirmation.

For its active, available endpoint, the browser reuses presence confirmed within
the current heartbeat interval. The freshness window starts when registration or
observation begins, so a delayed response cannot extend it. Otherwise the browser
renews presence before playback. If its endpoint has been retired, it fences the
old execution and waits for a fresh registration.
The destination chooser lists available targets and reports unconfirmed previous
playback separately from unavailable device history.

Closing a video view carries the browser incarnation and video identity into the
command queue. It stops playback only if that browser still owns the same video
and no transfer is pending. During an uncertain transfer the browser silences its
own video and the view closes without a control; the session stays fenced for
every tab until the transfer settles. Closing a remote view leaves its playback
unchanged; the explicit Stop control still targets the selected destination.

## Unanswered commands and gone runners

A registration holds for 30 seconds after the last report of its runner. A runner
that is asked something has to be heard from sooner: a control or a `stop` shortens
its registration to three seconds, and the next observation or answer, however late,
renews it to 30. A runner that went away without a word is therefore unavailable
about three seconds after somebody wants something from it, and every client sees that
in its next snapshot. A `quiesce` leaves the runner six seconds, because a lapse there
ends the transfer for the first reader. An endpoint is never judged as gone in its own
request: a source that quiesces late still hands playback over while the step has time
and nobody else has ended the transfer. A runner that needs longer than a second for a
command, as for a title that loads over a slow connection, reports meanwhile. The web
client does so each second until the server has accepted one report, and the client
core once, over its socket. `prepare` and `start` shorten nothing, because a target may
need long to load a title. An external receiver keeps its 30 seconds: its companion
reports nothing while it carries out a command, and it cannot be overridden.

Unavailable means that the runner does not answer, and it proves nothing about its
playback. Nobody takes the session over, and the command stays open until it is
answered or its 20 seconds are over. The client that sent it stops waiting: it ends
the request and refuses what waits behind it with "The other device does not answer,
and it may still be playing. Stop it there, or choose Play here anyway." The web
client shows the name of the device and the button "Play here anyway" above the
player bar and in the film player. For a receiver that cannot be overridden the notice
has no such button, and can be closed; the destination menu still says it. The desktop
and Android apps offer "Play here anyway" in the message that carries the refusal,
where they name the device. When the runner answers after all, the message goes and
playback continues there.

While a control is open, the server refuses every other one but a stop, and every
transfer, with `The device that has playback has not answered the last request yet.
Try again in a moment.` A control for an unavailable runner without an open one is
refused with `The device that has playback does not answer, and it may still be
playing.` The clients of Baander show their own sentence in both cases once the
runner is unavailable.

A control that expires unanswered leaves the session unknown, with a stop owed to
the runner, whenever the runner may have acted on it. It settles without a stop
only when the control cannot have changed anything. That requires a browser, TV
or mobile runner that the session and the runner's own last report both hold stopped or
paused, and a control that was never disclosed or is itself a stop or a pause.
The command then closes with the outcome `never_effective` and the session wants
the confirmed state again. Each such command records the session revision its
settlement left, in `playback_commands.settled_revision`.

Two more kinds of unanswered control close as `never_effective`, and neither
changes what the session wants. A control that a stop replaces closes that way
when it was never disclosed to its browser runner, or when it is a stop or a
pause on a runner confirmed stopped or paused. A volume change or queue edit that
expires closes that way when it was never disclosed; one the runner was shown may
have been applied and closes as superseded.

A disclosed `play`, `load` or `seek` that expires may have run. The session turns
unknown and the runner's own report is marked unknown too, so neither the stop
that follows nor any later stop can settle. A stop that supersedes a disclosed
pending `play`, `load` or `seek` marks the runner the same way; a superseded
pause, stop, volume change or queue edit cannot have started anything and leaves
a confirmed runner confirmed.
An expired presence lease is no part of either proof: a tab that was shown a play
and then cut off keeps playing. None of what ends the unknown state is a timer:
the runner's own answer, a [local recovery](#browser-local-recovery) of its
incarnation, the [close report](#close-report) of its page, a registration of its
tab [from another page](#pages-that-register-again), or the listener's
[override](#play-here-anyway).

A browser, TV or mobile runner that is unavailable can be released after a confirmed
pause or a confirmed stop. The paused release requires the runner's acknowledgement of a
pause, a quiesce or a stop, or of a start whose command wanted the paused state,
for its incarnation and epoch, with consistent paused state, no later command that
counts, no pending command and no unfinished transfer. A start that wanted
playback is no such acknowledgement. The acknowledgement must be the last thing
that could have moved playback, so the session must stand at the revision after
the acknowledged command's. Two kinds of later command do not count, and each
moves that expected revision:

- A command that closed as `never_effective` cannot have changed the runner.
  After one, the session must stand at the revision the last such settlement
  recorded.
- A queue edit or a volume change cannot start or move playback, whether the
  runner applied it, rejected it or let it expire. Each leaves the session exactly
  one revision past its own once it is answered or expires, so the session must
  stand one past the highest revision among them.

When both kinds follow the acknowledgement, the session must stand at the later of
the two revisions. Any other movement fails the comparison and keeps the runner,
and every other later command counts, a superseded one included. A queue edit or
volume change that is still unanswered is pending: it holds the release until it
is answered or expires, within the 20-second command lifetime. The stopped release requires the runner's own stop
report, consistent stopped state, and no pending command or unfinished transfer.
It has no later-command clause, so a queue edit or volume change after the stop
never held it. The web video player keeps its stop report true through a volume
change: on a stopped player a `volume` command keeps the value for the next video
it opens and answers with the stopped observation, without opening the movie
again.
Retirement and release share the session transaction and retain
the media, queue and cursor. An expired presence lease alone is insufficient; this
recovery does not apply to external receivers.

A queue edit's answer, applied or rejected, records the cursor it reports, renews
the runner's presence and advances the revision once. It says nothing about
playback, so the session's observed state and the runner's own last report stand:
a rejected queue edit does not turn a confirmed paused session unknown, and an
applied one does not make an unknown session look confirmed.

A runner's observation that it is paused is no such acknowledgement. While the
session wants playback the runner may resume without another command, so a
paused report made in that state is not its last word, and a runner that goes
away after it stays held. This includes the state a stop leaves when it expires
unanswered on such a runner: the session then reads paused, without an
acknowledgement behind it. A browser that stops playing for good, as at the end
of its media, has to ask for the pause or stop through the session and
acknowledge it.

The release check runs wherever its proof can first hold: on a snapshot, on an
endpoint registration in the transaction that retires the tab's previous
incarnation, on a control or a transfer after its revision and transfer guards,
and on a close report and an override. A reloaded tab therefore sees its own
paused or stopped runner released in the answer to its registration, and a
transfer that follows a lapse starts its target without a source.

A failed transfer does not hand the session back to a runner already recorded
gone. When a transfer fails, by expiry, by its target's answer or because its
target went away, and the runner it would fall back to is retired with its own
last report `stopped`, the session is released from that runner instead, and an
unknown state settles as paused.

### Releasing an incarnation that has gone

Local recovery, a registration from another page, a close report and an override
release the session from one incarnation through the same routine. The
incarnation's unanswered commands are superseded. When the incarnation is the
runner, or the source of a transfer whose target was not yet asked to start, the
session is left paused without a runner. When it is a transfer's target, the
transfer fails, and the source keeps the session unless the source is itself
retired with its own last report `stopped`. When it is the source of a transfer
whose target was asked to start, nothing changes and the transfer goes on. The
callers differ in their authority, their cursor and what they record about the
incarnation:

| Caller | Authority | Cursor | Incarnation afterwards |
|--------|-----------|--------|------------------------|
| Local recovery | Account and recovery credential | The checkpoint, when its media, queue position and revision match the session | Retired and `stopped`, recovery result stored |
| Registration from another page | Account, tab and a different page identity | The last recorded | Retired by the registration and `stopped` |
| Close report | That incarnation's capability | The reported checkpoint, on the same match | Retired and `stopped` at the reported position |
| Override | The asking tab's capability; nothing proves the destination silent | The last recorded | Retired, observed state unchanged, capability kept |

### Pages that register again

A registration names its tab (device and endpoint) and, when the client sends one,
its page. When the session still names an earlier incarnation of the same tab, as
its runner or as the source or target of its open transfer, the two page
identities decide what the registration does. Inside the registration's
transaction the order is fixed: the transfer and control expiries, `register()`,
the succession, the existing proofs, then the release.

- **Another page.** A tab holds one live document at a time (see
  [Browser-local recovery](#browser-local-recovery)), so a different page identity
  proves the earlier page gone, whatever the session last knew about it, a runner
  confirmed playing and a transfer participant included. The session is released
  from that incarnation as the table above states, and the incarnation is recorded
  as stopped. The answer to the registration already shows the result, so the
  reloaded page's first Play is not refused. The existing proofs run first: a
  confirmed stopped runner with nothing outstanding still ends stopped.
- **The same page.** One live document registered again, as after a socket
  replaced without a close. The new incarnation takes the earlier one's place as
  the runner and in the open transfer, and the earlier incarnation's unanswered
  commands move to the new incarnation and epoch with their identity, attempt,
  revision and disclosure mark. Nothing is released and the revision does not
  change, because an answer is accepted only at its command's own revision.
  Answered commands stay with the earlier incarnation, so its pause or stop proves
  nothing for the new one, and an answer that still names the earlier incarnation
  is refused as stale. An answered quiesce is the exception: a transfer attempt
  asks only its source to quiesce, so the answer counts for whichever incarnation
  of that page now holds the source's role.
- **No page identity**, on the registration or on the earlier incarnation, proves
  nothing. Only the existing proofs apply.

A registration of another tab releases nothing beyond what the existing proofs
release.

The shared live transport replaces a socket without closing it after 15 seconds
without a live message. A web page whose endpoint is still bound when the new
socket opens keeps its players playing. It fences nothing, posts neither a local
recovery nor a close report for its own incarnation, and registers again with its
page identity. On this path a
registration that fails before it is sent, or is refused, is sent again after one
second, and one still unanswered is sent again after 15 seconds, for as long as
the socket stays open; `retry()` sends one whenever the current socket carries no
answered registration. A page whose new socket has carried no answered
registration 20 seconds after it opened, the command lifetime, can no longer be
commanded. It then stops its players and takes the path of a closed socket:
it reports its earlier incarnation closed and registers again. A command delivered
again under the new incarnation is answered from the effect the runner already had
for that command identity, with the incarnation and epoch of the delivery it
answers. A socket close still stops the page's players.

### Close report

`POST /api/session/close` is an endpoint's own report that it is going away and its
players have stopped. It takes `incarnationId` and a checkpoint of the shape local
recovery takes, and it requires that incarnation's `X-Baander-Playback-Endpoint`
capability, checked before the session lock. It carries no expected revision and
no request identity, because a page that is going away cannot retry. In one
transaction, after the expiries, the incarnation is retired and recorded `stopped`
at the reported position without renewing its presence, the existing proofs run,
and the release routine runs for whatever still names the incarnation. Its
destination is unavailable at once, so the next tab does not wait for a lapse. The
answer is the snapshot, without commands. A report for an incarnation the session
does not name, whether it never was named or was succeeded, changes only that
incarnation's row and gets the same answer. A repeated report changes nothing,
whatever cursor it carries. A close report and a local recovery for the same incarnation
release the session once: whichever comes second changes nothing, and a local
recovery still answers `recovered`.

A page can register again as itself after it prepared its report, and the report
can then reach the server after a successor has taken the page's place at the same
revision. While the session still stands at the revision of the report's
checkpoint, nothing has run since the page stopped, and the report speaks for the
successor too: the successor is retired and recorded `stopped` at the reported
position, and the session is released from it as from the reporting incarnation.
A successor that acted since has advanced the revision and keeps its place.

The web client sends the report on two occasions:

- **At `pagehide`.** Every API request carries a DPoP proof, and signing one is
  asynchronous, which a `pagehide` handler cannot wait for. The page therefore
  keeps a request prepared ahead: the URL, the authorization, the proof
  and the capability header of one `POST /api/session/close`. It prepares one after
  each registration answer and each successful presence observation (every ten
  seconds), and again when the access token changes, so the proof stays inside the
  60 seconds the server accepts; a page whose timers the browser throttled can
  hold an older proof, which the server refuses. The handler adds the runner's
  cursor, sends the request once with `fetch` and `keepalive`, then fences the
  players. The request bypasses the API client: it gets no nonce retry or token
  refresh, and nothing reads its answer. A tab that is only hidden sends nothing,
  because it keeps playing music by design and `visibilitychange` cannot tell
  hiding from leaving.
- **After a disconnect.** Before it registers again, a page whose socket closed
  posts the report for its earlier incarnation with the old capability and the
  cursor it held when it stopped. This replaces the snapshot, `observe` and
  acknowledgement steps it used to send. When one of its players still plays, it
  posts nothing, and its registration succeeds the earlier incarnation. A failed
  report is logged and does not stop the registration. A page that comes back as
  the runner while it holds no player reports `stopped` at once and in every later
  presence observation, and the server's branch for a runner's own stop report
  releases the session.

A page restored from the back/forward cache reports again through the second path
before it registers with its page identity; once either report was accepted, the
registration finds nothing to succeed. A crash, a killed browser, a discarded
mobile page and a network that failed first send no report. The next tab is then
refused and continues through [Play here anyway](#play-here-anyway) once the
registration has lapsed: three seconds after a tab asked the runner for something,
or 30 seconds after its last presence report when nobody did.

### Play here anyway

`POST /api/session/override` ends the hold of a browser, TV or mobile destination that is
no longer registered, on the listener's word: the session's runner when no transfer
is open, or the target of an uncertain transfer. Nothing proves that destination
silent, so the guard is the one fact the server has: while the destination still
reports, the server can reach it and cannot tell a crashed tab from a playing one.
The request takes `requestId`, `expectedRevision` and the asking tab's
`incarnationId`, with that tab's capability. The guards run in this order, and a
refusal changes nothing:

1. The capability, checked before the session lock:
   `An endpoint capability is required.` or `Endpoint authority is invalid.`
2. The request identity. One already used for another payload is refused with
   `The playback request identity has already been used for another payload.`
   A repeat of the same request returns its recorded result.
3. The revision: `Playback revision conflict.`
4. The asking tab must be registered: `Connect this browser before playing here.`
5. The existing proofs run. A runner they release in this request was held when
   the request arrived, so the override succeeds for it.
6. A transfer open in another state than uncertain:
   `Playback controls wait for transfer reconciliation.`
7. Nothing held, or a destination of another kind than `browser`, `tv` or `mobile`:
   `No playback is waiting to be overridden.`
8. A destination that is still registered:
   `The destination is still connected. Stop playback there.`

An accepted override runs the release routine for the destination. A failed
transfer's source keeps the session while it is registered; a source that is not
registered either is released in the same request. Each overridden incarnation is
retired, so a late presence report cannot make it available again. It keeps its
capability, so its returning page can still read its commands and send its reports,
and it is not recorded as stopped, because nothing proved it silent. The override
is one row in the command ledger: a `stop` addressed to the overridden incarnation
that carries the override's `requestId` as both its command identity and its
request identity, stored already settled with the outcome `overridden`. The row
gives the request its replay
and its `requestResult`, and no proof counts it as an acknowledgement. The request
digest leaves out `incarnationId`, so the same request sent after the asking tab
registered again is still a replay.

The web client offers the override as "Play here anyway" at the controls and in the
playback destination menu while no transfer is open and the session's runner is
unavailable or missing from the destination list. While a transfer is uncertain and
its target is unavailable or missing, only the menu offers it. The item is disabled
while the tab is disconnected, busy or recovering. The status line above it names the
destination and the consequence: "`<name>` does not answer. It may still be playing.
Play here anyway ends its hold; if it is still playing, it continues until it
reconnects." For an uncertain transfer, the existing transfer status gains "It is
unavailable." and the same consequence. Pressing the item makes sure the tab's own
registration holds, then posts the override with a new request identity through the
intent queue. An accepted override closes the menu; a refusal keeps it open with the
server's reason in its alert.

After an accepted override that leaves no runner and no transfer, the tab issues
again the request that got no answer or was last refused for unconfirmed playback,
when that request was a `play` or a selection of a song, book or episode that wanted
playing and the refusal is at most 120,000 ms old by the wall clock. A seek or a
transfer to this tab while the session wanted playing counts as a `play`. An older
refusal, or one the clock places in the future, only takes over. A refused movie
selection is not held: the movie starts from its own Play button. The held request is
also dropped by a pause or a stop, when the session stops being unconfirmed by other
means, as when the device answers after all, when a later request from the tab
succeeds, and when the tab disconnects or registers a new incarnation. The client core
of the desktop and Android apps follows the same rules, except that it also holds a
movie. A refused override keeps the request for the next press.
