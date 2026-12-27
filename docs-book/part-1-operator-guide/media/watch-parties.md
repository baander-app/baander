# Watch Parties

A party lets a group play the same queue together, each member on their own device and in their own player. A party is a **watch party**, which plays videos and episodes, or a **jam**, which plays songs and albums; its kind is fixed when it starts. The server holds the party's queue and its timeline, the position every member's player follows, and reaches members through authenticated HTTP APIs and the application's WebSocket connection. A client must create or join the party and apply its playback updates.

In the web app, a user who may host parties starts a jam from a song's or album's menu and a watch party from a movie's or episode's menu, or turns what is playing into a party with **Invite people** in the player. The party's link opens a page where an invited user joins or declines, another user asks to join and waits for the host's answer, and a user the party keeps out reads why. **Party invitations**, at `/party/invitations`, lists the invitations the user has not answered, each with **Join** and **Decline**. Join on a Party notification opens the party's link. Joining or starting a party while taking part in another asks first, and leaves the other party only once the user agrees.

A party does not replace access to source media, [transcoding](transcoding.md), or its independent worker. Establish ordinary playback first, then investigate party membership and synchronization separately.

## How It Works

1. The **host** creates a session from an item, or from what they are playing now, and members add to its queue
2. The host **invites** each user who may join, by the user's public ID, found by name with the people search, and shares the session's link
3. Invited users **join** the session, through the HTTP API or the `party.join` WebSocket message; a user with the link and no invitation **asks to join**, and the host admits or declines the request
4. Playback is **synchronized**: the server holds the session's timeline, the host plays, pauses and seeks it (every member can while the host shares control), every connection in the party's room receives the new state, and each member's player reports how it follows
5. Each member can adjust their own audio and subtitle preferences independently

## Creating a Session

```
POST /api/party/sessions/
```

The host names the party's kind, a watch party for videos and episodes or a jam for songs and albums, and an optional member limit, `maxMembers`. The limit defaults to 10 and accepts 2 through 50; a join counts against the smaller of this limit and the server's **Largest party** setting (see [Limits](#limits-and-the-hosting-permission)). The party starts from one of these:

- **An item**: a video, an episode, a song or an album. The party stays stopped on it until a member with control starts it. An album queues its songs in track order. An episode queues the series' following episodes after it, once, when the party is created, including episodes the host has already watched.
- **The host's current playback**: the item they play, the position they are at and the queue after it. The party plays at once from that position.

A host may start the party in one of their [party rooms](#party-rooms) by naming its public ID as `roomId`. A successful creation returns `201` and the whole session, with its public ID; the host is automatically a member. Use that public ID in subsequent routes, not an internal UUID. The public ID alone admits no one: the host [invites](#invitations) each user who may join, or admits their [request to join](#requests-to-join). A user takes part in one party at a time: a host who takes part in another party gets `409 Conflict` with the reason `party_in_another_party` and leaves it first. A creation is also refused with `409 Conflict` while parties are switched off (`parties_switched_off`), when the host may not host parties (`party_may_not_host`), and while as many parties run as the server allows (`party_concurrent_limit`).

The host must be able to see each item in their own libraries: administrators see every library, other users only the libraries they have access to. A first item that does not exist or that the host cannot see returns `404 Not Found`, and items of the current queue that the host cannot see stay out of the party. An item of the other kind, such as a song for a watch party, returns `422`. Deleting an item's media does not end the session; the item stays in the queue without its media and is skipped when its turn comes.

## Party Rooms

- **Open a room**: `POST /api/party/rooms`, with a `name` of 1 to 100 characters
- **Your rooms**: `GET /api/party/rooms` — the rooms you own, oldest first, each with the party running in it as `runningPartyId`
- **Rename**: `PATCH /api/party/rooms/{publicId}`, with a `name`
- **Delete**: `DELETE /api/party/rooms/{publicId}`
- **Room link preview**: `GET /api/party/rooms/{publicId}/preview`
- **Remembered people**: `GET /api/party/rooms/{publicId}/members` and `DELETE /api/party/rooms/{publicId}/members/{userPublicId}`
- **Past parties**: `GET /api/party/rooms/{publicId}/recaps`

A party room is a named room with a permanent link, in which its owner starts parties one after another, as `POST /api/party/sessions/` with the room's public ID as `roomId`. Only a user who may host parties opens a room or starts a party in one; anyone else gets `409 Conflict` with the reason `party_may_not_host`, so a user who lost that permission keeps their rooms but starts no party in them. Only the owner starts a party in their room; anyone else gets `403 Forbidden`. One party runs in a room at a time: a start while a party runs there, even one the owner has left and another member now hosts, returns `409 Conflict` with the reason `party_room_busy`. Only the owner renames or deletes a room and manages the people it remembers; anyone else gets `403 Forbidden`. The room list shows each user only their own rooms. Every read of a party and every `party.state` message names the room it runs in as `roomId`, with the room's current name as `roomName`; both are null for a party outside a room and once the room is deleted.

The room remembers everyone who held an invitation to one of its parties, except its owner. They join the room's later parties straight from the link, without a new invitation, and their link preview of such a party shows `invited`. Anyone else asks to join, as for any party. A host's or an administrator's removal from one of the room's parties, and a revoked invitation, take the person off the list; a declined request to join does not. The owner can also take a person off the list. An invitation the person holds to a party that runs already stays until the host revokes it.

The room's link preview answers any signed-in user with the room's name, its owner's display name and the party running in it, as that party's own [link preview](#joining-and-leaving) shows it to the caller. While no party runs, the room shows `waiting` with no party, and there is nothing to ask to join.

A room keeps the recaps of its parties for as long as it exists, past the 30 days after which the [purge](#after-a-party-ends) deletes other parties. Its past parties list the ended parties whose recap the caller reads, the latest first. Deleting a room deletes its list of remembered people and its ended parties with their recaps; a party running in it plays on without the room, and the purge deletes that party 30 days after it ends. Deleting the owner's account deletes their rooms in the same way.

**Party rooms**, at `/party/rooms`, is in the sidebar's last section, **Yours**, for every media type, in the web app and in the desktop client. A guest account, which cannot own a room, finds **Party invitations** there instead. On the page of the rooms, a user who may host parties opens rooms, renames them, deletes one after a confirmation, copies a room's link, and makes a room forget a person; a user who may no longer host still manages the rooms they own there, and one who never could reads why. An owner of rooms also finds **Start a jam in a room…** or **Start a watch party in a room…** in the menus that start parties, which asks for the room; a room with a party running in it refuses the start with its reason. A room's link, `/party/rooms/{publicId}`, names the room and its owner. While no party runs, the page waits: it reads the room again every 5 seconds while it is open and visible, and when the window takes focus, and the owner reads how to start a party in it. While a party runs, the page offers what that party's own link offers, and a member gets the party itself. The page lists the past parties whose recap the user reads, each of which opens its recap. The party panel names the room a party runs in and links to it.

## The Queue

- **Add**: `POST /api/party/sessions/{publicId}/queue` — any member adds a video, episode, song or album that they can see in their own libraries to the end of the queue. Media the member cannot see returns `404 Not Found`, as missing media does
- **Move**: `POST /api/party/sessions/{publicId}/queue/{itemId}/move` — the host moves an item that waits for its turn to another place among the waiting items
- **Remove**: `POST /api/party/sessions/{publicId}/queue/{itemId}/remove` — the host deletes an item that waits for its turn

Each change carries a request ID that the client picks; a change sent again with the same request ID changes nothing. Members other than the host get `403 Forbidden` from move and remove. The current item, and items that played or were skipped, return `409 Conflict` from move and remove; a member with control skips the current item with the `skip` playback command. A queue holds at most 500 items, counting those that played and were skipped. An add past that returns `409 Conflict` with the reason `party_queue_full`, and a creation keeps the first 500. An add also returns `409 Conflict` while parties are switched off (`parties_switched_off`) and once the party has ended (`party_ended`). Each item keeps its title, its artist or series and the name of the member who added it, so the queue still shows an item whose media was deleted. When the last item ends, the party stays open and stopped until someone adds an item and a member with control starts it.

## Invitations

- **Invite**: `PUT /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **Revoke**: `DELETE /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **List invitations**: `GET /api/party/sessions/{publicId}/invitations/`
- **Decline your invitation**: `DELETE /api/party/sessions/invitations/{publicId}`
- **Remove a member**: `DELETE /api/party/sessions/{publicId}/members/{userPublicId}`
- **Find people to invite**: `GET /api/party/people?q=` — at most 10 enabled accounts that have not expired, guests included, whose display name contains the query, from 2 characters, people you took part in parties with first. Email addresses are never searched or shown, and a user who may not host parties gets `409 Conflict` with the reason `party_may_not_host`
- **Your pending invitations**: `GET /api/party/sessions/invitations` — the live parties that invited you and whose invitation you have neither joined nor declined, newest first

The host decides who may join. An invitation names one user by public ID, and only the session's current host can invite, revoke or list. A member who is not the host gets `403 Forbidden` from these three routes. When the host role moves to another member, the new host manages every invitation of the session, including those an earlier host issued.

Invite and revoke return `204 No Content`. Inviting a user who is already invited and has not declined changes nothing, and so does revoking a user who holds no invitation. A public ID that belongs to no user returns `404 Not Found` with the message `User not found.`, and the host cannot invite or revoke themself: that returns `422 Unprocessable Entity`. A new invitation to a running party gives the invited user a notification in the **Party** category, which a new account receives in the app and by push and not by email. That notification names the party by its public ID as `party`, and its Join opens the party's link. The list has one entry per invited user, oldest first, with the user's public ID as `userId`, their `displayName`, the time of the invitation as `invitedAt`, the time they declined it as `declinedAt`, which is null for everyone else, and `inParty`, whether they take part in the party now.

In the web app and the desktop client, the host reads this list in the party panel under **Invited**, without the people who are in the party. A person who declined is marked **Declined**, and **Withdraw** takes an invitation back. The list is read again every five seconds while it is shown.

An invited user who does not want to come declines, on **Party invitations** or on the party's link. The invitation then leaves their list, and the host sees the mark; nobody gets a notification. Declining bars nobody: the party's link still offers Join, a party room keeps the person on its list, and joining takes the decline back. When the host invites a person who declined, that counts as a new invitation, with a new time and a new notification. Declining twice changes nothing, and neither does a decline by a member of the party, by someone without an invitation, or after the party has ended.

An invitation lasts until the host revokes it, or until its session or its user is deleted. An invitation to a party in a [party room](#party-rooms) also puts the user on the room's list. Joining and leaving do not use it up: an invited user who leaves can join again without a second invitation. The session's creator holds an invitation from the session's creation, so a creator who hands the host role to another member and then leaves can also join again. Ending the session removes neither its members nor its invitations, and the invitation routes keep working afterwards, until the [purge](#after-a-party-ends) deletes the session 30 days after its end.

Revoking the invitation of a user who has joined removes that user from the session, and so does removing them as a member. Their membership ends, their WebSocket connections get a `removed` notice and leave the session's room, and the remaining members receive a leave event with the reason `removed`. A removed user cannot join or ask to join again until the host invites them again. Revoking the invitation of a user who has not joined, or who has left, only withdraws it; they may still ask to join. With `?unlessJoined=true`, which the apps send, the revoke spares a user who has joined meanwhile and answers `409 Conflict` with the reason `party_invitee_joined`. A user an [administrator removed](#administrators) cannot be invited back by a host: the invite returns `409 Conflict` with the reason `party_invitee_removed_by_administrator`.

Invitations have these limits:

- An invited user sees only the session's link preview before joining it: the session list shows only sessions the caller hosts or has joined.
- An invitation is not checked against library access. The host can invite a user who cannot see the session's video in their own libraries; once joined, that member plays it [through the party](#playing-through-the-party).
- A session holds at most 200 invitations, those of its members and the declined ones included. Inviting another user then returns `409 Conflict` with the reason `party_invitations_full` until the host revokes one. Admitting a request to join and inviting a person again who declined are not refused by this limit. The member limit bounds how many users are in the session at once.

## Requests to Join

- **Ask to join**: `POST /api/party/sessions/{publicId}/requests/`
- **Withdraw the request**: `DELETE /api/party/sessions/{publicId}/requests/me`
- **List pending requests**: `GET /api/party/sessions/{publicId}/requests/` (host only)
- **Admit or decline**: `POST /api/party/sessions/{publicId}/requests/{userPublicId}/admit` and `.../decline` (host only)

A signed-in user with the session's link who holds no invitation asks to join. A request stays pending for 15 minutes or until the session ends; after that the user may ask again. Asking again while a request is pending changes nothing, and so does asking as a member, as an invited user or as a person the session's [party room](#party-rooms) remembers. An ask is refused with `409 Conflict` when the session has ended (`party_ended`), when a decline or a removal bars the user (the bar's reason, as for a [join](#joining-and-leaving)), and while parties are switched off (`parties_switched_off`). The host is told of each request over the WebSocket. Admitting a request invites the user, who is told and gets a Party notification, and is refused with `409 Conflict` and the reason `party_full` while the session is full. Declining a request keeps the user from asking or joining again until the host invites them.

## Joining and Leaving

- **Link preview**: `GET /api/party/sessions/{publicId}/preview` — the host's name, the session's kind and where you stand: `member`, `invited`, `can_ask`, `requested`, `barred` with who barred you, or `ended`, with `invitation` saying whether the invitation you hold is `open` or `declined` (null without one), `recap` whether you read the party's [recap](#after-a-party-ends) and `endedByAdministrator` whether an [administrator](#administrators) ended it
- **Join**: `POST /api/party/sessions/{publicId}/join`, with an optional `deviceId`
- **Leave**: `POST /api/party/sessions/{publicId}/leave`
- **List sessions**: `GET /api/party/sessions/` — only the active parties you host or have joined

Parties are invite-only. A user joins a session as an existing member, as a person the session's [party room](#party-rooms) remembers, or with an [invitation](#invitations), and a successful join creates or reconnects the member; a join with a `deviceId` makes that device the one that plays the party for the member. A refused join returns `409 Conflict` with the first reason that holds: the session has ended (`party_ended`), the host declined the user's request (`party_join_declined`) or removed them (`party_removed_by_host`), an administrator removed them (`party_removed_by_administrator`), neither the party's room remembers them nor do they hold an invitation (`party_not_invited`), parties are switched off (`parties_switched_off`), the session is full (`party_full`), or they take part in another party (`party_in_another_party`), which they leave first. A session is full when its live members reach the smaller of its member limit and the **Largest party** setting. A full session takes back a member who has not left it, such as one whose connection dropped, and so do switched-off parties. A session that does not exist returns `404 Not Found`. Joining a party is separate from opening a media stream.

The host and members read `GET /api/party/sessions/{publicId}` to inspect session state and its members. For any other signed-in user, that route and every other route that names a session, except the preview, the join, the requests to join and the [recap](#after-a-party-ends), return the `404 Not Found` of a session that does not exist. A leave, a playback command, a step out or return, or a report from a user who is not a member changes nothing and reaches no member.

## During a Session

- **Playback commands**: `POST /api/party/sessions/{publicId}/commands` — play, pause, seek, skip, start the next item, cancel the countdown, or change a setting. Each command carries a request ID that the client picks, and a command sent again with the same request ID changes nothing
- **Step out and return**: `POST /api/party/sessions/{publicId}/step-out` and `POST /api/party/sessions/{publicId}/return` — play on your own, then follow the party's live position again
- **Playback reports**: `POST /api/party/sessions/{publicId}/reports` — clients report their player's sync health and position, and whether it has loaded or finished the item. The sync health is in sync (`in_sync`), catching up (`catching_up`), buffering (`buffering`) or without a stream (`no_stream`), and every member reads each member's latest one in the session state
- **Clock sample**: `GET /api/party/time` — the server time that the party timeline runs on
- **Transfer host**: `POST /api/party/sessions/{publicId}/members/transfer-host`, with the new host's public ID as `newHostUserId` — the host can transfer control to another member who may host parties and is not away. A member who may not host returns `409 Conflict` with the reason `party_may_not_host`; an away member returns `422` with the message `The new host is away. Hand the party over once they are back.`, and naming themself or a user who takes no live part in the session also returns `422`. When the host leaves, is removed, or the host's player has not reported for 60 seconds, the host role passes to the earliest-joined member who is still present and may host parties, if there is one.
- **Member preferences**: `PATCH /api/party/sessions/{publicId}/members/me` — adjust audio/subtitle settings
- **End session**: `DELETE /api/party/sessions/{publicId}` — only the host can end a session; a super admin can end any session [as an administrator](#administrators)

### Steering and Shared Control

The host controls playback, and every member does while the host shares control. A member without control who plays, pauses or seeks steps out instead: their own player goes its own way, and the party plays on. Skipping, starting the next item and cancelling the countdown answer such a member with `403 Forbidden`, and only the host changes the two settings, shared control and wait for everyone. The playback routes answer an ended session with `409 Conflict` and the reason `party_ended`.

A playback command names one `action`:

| Action | Effect |
|--------|--------|
| `play` | Resumes a paused party, from `position` when given; starts a stopped party as `start` does; seeks to `position` while playing |
| `pause` | Pauses a playing party, a party that waits for players to load, or one that holds for a buffering member |
| `seek` | Moves to `position` in the current item while it has not finished, keeping the play state |
| `skip` | Marks the current item skipped and moves to the next queued item, or stops when none is queued |
| `start` | Starts the item the party stands on, as [the ready check](#the-ready-check-and-each-new-item) describes |
| `cancel_countdown` | Cancels the countdown to the next item |
| `set_shared_control`, `set_wait_for_everyone` | Turns the setting on or off, as `enabled` says (host only) |

The web app calls shared control **Everyone controls playback** and offers both settings under **Controls** in the party panel. A member with control who steers the party, or a host who changes a setting, follows the party again after stepping out.

### Stepping Out and Back

A member steps out with `POST /api/party/sessions/{publicId}/step-out` or `party.step`, and by playing, pausing or seeking without control. A stepped-out member plays on their own: the party no longer moves their player, waits for it to load or holds for it, and their state reads `stepped_out`. **Back to the party**, `POST /api/party/sessions/{publicId}/return` or `party.return`, follows the party's live position again. When the party moves to a new item, every stepped-out member follows it again.

### The Ready Check and Each New Item

A session started from an item stays stopped on it until a member with control starts it: its ready check. Each member's entry in the session state says whether their player has `loaded` the item, and the web app's **Ready check** counts the following members who have loaded it, offering **Start** once all of them have and **Start anyway** before. A `start` in the ready check begins the wait for players: the item plays once the players of all members following the party have loaded it, or after 10 seconds, and a second `start` during that wait (**Start now**) plays it at once. A session started from the host's current playback plays at once and has no ready check.

Every later item waits for the players in the same way, without a start: it plays once the players of all members following the party have loaded it, or after 10 seconds. When an item ends and another is queued, a countdown runs first: 10 seconds in a watch party, 3 seconds in a jam. A member with control cancels the countdown with `cancel_countdown`, and the party then stays on the finished item until a member with control starts the next one. Queued items whose media was deleted are skipped when their turn comes. When the last item ends, the party stays open and stopped.

### Wait for Everyone

While the host has **Wait for everyone** on (`waitForEveryone` in the session state), a member following the party whose player reports `buffering` on the current item pauses a playing party for up to 30 seconds. The party plays on as soon as no following member with a hold left still buffers, or when the host turns the setting off. A member still buffering when the 30 seconds run out holds the party no more during that item and catches up while it plays. Stepped-out members never hold the party, and a player that reports `no_stream` does not hold it either.

### Sync Health

Each member's player reports how it follows the party; the [Playback reports](#during-a-session) route above lists the values. Only the member's following device speaks for them: the device a join named with `deviceId`, or else the first device that reports. A report from any other device changes nothing. The web app shows another of the member's devices **Play here**, which makes that device the following one with a `party.join` that names it. The People list in the party panel shows each member as In sync, Catching up, Buffering, No stream, Stepped out or Away.

### Away Members and the Host Role

Joining, naming a following device and every report from that device keep a member present for 60 seconds. A member whose player has not reported for 60 seconds is away, and the party no longer waits for them, until their following device reports again. The host role passes from a host who left, was removed or is away to the earliest-joined present member who may host parties; an away host keeps the role while no present member may host. When the host leaves and no present member may host, the party has no host and nobody controls it: a playing party, or one that holds for a buffering member, finishes its current item and then ends, and any other party ends at once. A session also ends when its last member leaves, and 10 minutes after its last present member became away.

### Sync Accuracy

The party browser checks (`ui/web/tests/e2e/party`) measure sync from the reports that members' players store on the server. Each member plays in a browser of their own against a development preview. On 2026-12-13, in Chromium and Firefox:

- Over about 60 seconds of steady playback, no member reported more than 0.1 seconds from the party's position, and two members' reports never differed by more than 0.19 seconds. The checks allow 0.5 seconds.
- A member who joined a playing party was within 0.5 seconds of it 0.5 to 3.9 seconds later. After a seek, members were back within it after 0.9 to 2.0 seconds, and after a stalled stream recovered, after 1.2 to 6.7 seconds. The checks allow 5 seconds: the 6.7-second recovery, in Chromium, failed that check, and its retry recovered in 1.2 seconds.
- A member who joined in the last second of an episode landed on the next one and was within the bound no later than 2.1 seconds after it started.

The server compares a report with its own timeline when the report arrives, so a report that is late in transit reads as drift there: single reports reached 0.66 seconds by that measure, while the median gap between the two measures stayed below 0.05 seconds. Safari and iOS have not been measured.

## Playing Through the Party

A member plays the party's current item and the items waiting in its queue whatever libraries they can see. The party grants that playback while the member takes part: the member has joined and not left, the host has not removed them, and the party has not ended. Items already played or skipped, and media the party does not play, stay under the member's own library access.

A client names the party on each request for the item's media: the `party` field of `POST /api/stream/sign`, `POST /api/transcode/sessions/` and `POST /api/stream/delivery`, and the `party` query parameter of `GET /api/stream/track`, the playback information and timeline preview routes, and the subtitle sign route. The URLs these routes return carry the party inside their signature, so a client follows them as it gets them. A request that names no party plays only from the caller's own libraries, as before, and a request that names a party it does not take part in is refused as media the caller cannot see.

The grant is checked again on every fetch: each live HLS segment and playlist, each completed-video file and each range request of the original file. A member who leaves, is removed or loses their account is refused on their next fetch. A leave, a removal, the end of the party and the party moving on from an item also end the transcodes that the party no longer grants.

Members encode under a limit per party, the **Transcode slots per party** setting (`party.max_transcode_slots`, default 4). One member playback takes one slot however many quality tiers it encodes, and a stream copy takes one as an encode does; members never share an encode. Music and direct play of an original file take no slot. A start past the limit is refused with `409 Conflict` and the reason `party_no_stream_free`; the members already encoding keep playing. The refused member's player then reports that it has no stream, which the other members see; unlike a member who buffers, it does not pause the party. A slot frees when its member stops, leaves or is removed, and when the party moves to another item.

`GET /api/party/sessions/{publicId}/items/{itemPublicId}` shows a member an item's title, artist or series and artwork as the item recorded them when it was added, for the current item, the queue and the recap. The artwork URL is the party's own `.../items/{itemPublicId}/artwork` for a song's album cover or a video's imported artwork, and a provider's URL otherwise. Both routes answer anyone who is not a member with `404 Not Found`.

## Watch History

A party writes its members' watch history itself, and only when an item plays to its end. Each member who was following the party at that moment, neither stepped out nor away, gets the item in their history if their **Count party playback in history** setting is on (the default) and the item is in one of their own libraries. The setting is the user setting `party.count_in_history`, which each user changes under **Settings → Party** in the web app or through `PUT /api/user/settings/party.count_in_history` ([User settings](../configuration/server-settings.md#user-settings)). A movie or episode is marked watched, which clears its resume position as marking it watched by hand does. A song counts as a play. History is written once the [outbox relay](../workers/background-work.md) delivers the item's end, so a stopped relay delays it.

Nothing else from a party reaches a member's history. An item that is skipped, or that the party ends before it ends, records nothing, and no member's resume position changes. The server drops a member's own progress reports and plays for the item the party is playing.

## After a Party Ends

- **Recap**: `GET /api/party/sessions/{publicId}/recap` — what the party played and skipped, in queue order, with each item's title, its artist or series and the name of the member who added it
- **Save as playlist**: `POST /api/party/sessions/{publicId}/recap/playlist`, with a `name` — a jam's recap becomes a private playlist of the caller's

Everyone who took part in a party reads its recap for 30 days after it ends, or for as long as its [party room](#party-rooms) exists, whether they stayed to the end or left before. A member the host or an administrator removed does not. For anyone else, and after the 30 days, the recap route returns the `404 Not Found` of a session that does not exist, and the link preview shows only that the party ended. The recap leaves out the item the party stood on when it ended and the items still waiting. An item whose adder's account was deleted keeps the name the adder had; its `addedBy` is null, and clients show the adder as a former member.

Saving a jam's recap creates a playlist with the songs the caller can see in their own libraries, each once, in the order the jam reached them. The response lists the other items as unavailable: songs another member added from a library the caller cannot see, and songs whose media was deleted. A watch party's recap does not save as a playlist and returns `422`. The new playlist counts against the caller's limit of 1000 playlists; a caller at the limit gets `409 Conflict` with the reason `playlist_limit`.

A daily job deletes every party outside a party room that ended 30 or more days ago, with its queue, members, invitations and requests to join. Playlists saved from its recap stay. After that, every route that names the party, its link preview included, returns `404 Not Found`. [app:party:purge](../commands/app-party-purge.md) runs the same purge at once and describes its schedule.

## Limits and the Hosting Permission

Four [server settings](../configuration/server-settings.md#settings-reference), in the **Parties** group of **Admin → Settings**, bound parties. Each is read when a command needs it, so a change applies from the next creation, join or encode and ends or removes nothing.

| Setting | Default | What it bounds |
|---------|---------|----------------|
| `party.enabled` (**Parties**) | `true` | While it is off, creations, joins of users who are not members, requests to join and queue additions are refused with `parties_switched_off`. Running parties play on until they end, and their members keep steering them. |
| `party.max_members` (**Largest party**) | `50`, from 2 to 50 | How many people one party admits, its host included. A join or an admission counts against the smaller of this and the party's own `maxMembers`; a lowered limit refuses the next join with `party_full` and removes nobody. |
| `party.max_concurrent` (**Parties at once**) | `10`, at least 1 | How many parties may run at the same time. A creation past it is refused with `party_concurrent_limit` until one ends. |
| `party.max_transcode_slots` (**Transcode slots per party**) | `4`, at least 1 | How many transcode slots the members of one party hold at once; see [Playing Through the Party](#playing-through-the-party). |

Whether a user may host is their user setting `party.may_host`, **May host parties**. It is on for every account by default, and only a super admin changes it: with the **May host parties** toggle in a user's action menu on the admin **Users** page, through `PUT /api/admin/users/{publicId}/settings/party.may_host`, or with [app:user:setting](../commands/app-user-setting.md). A [guest account](#guest-accounts) never hosts, whatever the setting says. A user who may not host gets `409 Conflict` with `party_may_not_host` when they start a party, open a [party room](#party-rooms), search for people to invite, or are named in a host transfer, and the host role never passes to them. The setting is read each time, so a change applies from the next of these; a host who loses the permission keeps the role in the party they host.

## Guest Accounts

A guest account lets a friend without an account on the server take part in parties. A super admin creates one with **Create guest** on the admin **Users** page, through `POST /api/admin/users/guests`, or with [app:user:guest:create](../commands/app-user-guest-create.md), giving a display name, an expiry of a day, a week, a month or never, and optionally libraries the guest may see. A guest needs no library to take part, because a party lets its members [play what it plays](#playing-through-the-party).

Creating the account returns a setup link of the form `APP_URL/guest-setup#token=…`, which works once and for 24 hours. The friend opens it and chooses a passkey, or a password with an email address, and is signed in; the web app then opens **Party invitations**. A new link, from **New setup link**, `POST /api/admin/users/{publicId}/setup-link` or [app:user:guest:link](../commands/app-user-guest-link.md), replaces the earlier one and the guest's sign-in, and signs the guest out everywhere.

After the setup, a guest signs in on the web login page as any user does. A guest who chose a passkey uses **Sign in with a passkey**, which [Account recovery](../administration/account-recovery.md#passkeys-webauthn) describes. A guest who chose a password logs in with the email address and password once they have opened the verification link the setup sent to that address. A guest who set up only a passkey and loses the device that holds it cannot sign in until a super admin issues a new setup link.

In a party, a guest takes part as any member does: the people search finds guests, and a guest joins with an invitation, from a party room's list, or once the host admits their request. A guest never hosts: it starts no party, opens no room and never takes the host role.

From the moment a guest's expiry passes, the guest gets a disabled account's answer: sign-in, token refresh, setup links, password resets, email verification links, new WebSocket connections, party joins and every API request are refused. The scheduled job **Disable expired guest accounts**, which runs every minute, then disables the account as an administrator's disable does. What the guest already has open, their WebSocket connections, media URLs signed for them and disc menu sessions, keeps working until that disable, though a party join sent over an open connection is refused. The job disables each expired guest on its own, so a guest it cannot disable is logged and does not keep the others enabled. A disabled guest leaves the party they are in with the leave reason `access_ended`, which the other members see in their leave event, and no bar follows. [app:user:guest:expire](../commands/app-user-guest-expire.md) runs the same check at once and exits with code 1, naming the guests it could not disable, when any disable failed. **Extend**, `POST /api/admin/users/{publicId}/extend` and [app:user:guest:extend](../commands/app-user-guest-extend.md) give a guest more time.

## Refusals

A refusal by a party rule answers `409 Conflict` with a stable code in the error body's `error.details.reason`, and a `party.*` WebSocket message that the same rule refuses gets an `error` message whose `reason` carries the code. The web app turns each code into a message that says what happened and what to do next.

| Reason | Refused |
|--------|---------|
| `party_ended` | A join, an ask, an admission or decline, a playback command, a step out or return, a report, a queue change or a host transfer after the party ended |
| `party_full` | A join or an admission while the party's live members reach the smaller of its member limit and **Largest party** |
| `party_join_declined` | A join or an ask after the host declined the user's request, until the host invites them |
| `party_removed_by_host` | A join or an ask after the host removed the user, until the host invites them |
| `party_removed_by_administrator` | A join or an ask after an administrator removed the user, for good |
| `parties_switched_off` | A creation, a join of a user who is not a member, an ask or a queue addition while **Parties** is off |
| `party_concurrent_limit` | A creation while as many parties run as **Parties at once** allows |
| `party_may_not_host` | A start, a party room's opening or a people search by a user who may not host, and a host transfer to such a user |
| `party_queue_full` | An add that would put more than 500 items in the queue |
| `party_in_another_party` | A creation or a join by a user who takes live part in another party |
| `party_not_invited` | A join by a user who holds no invitation and whom the party's room does not remember |
| `party_invitee_removed_by_administrator` | A host's invitation of a user an administrator removed |
| `party_invitations_full` | A host's invitation of another user while the party holds 200 invitations |
| `party_invitee_joined` | A revoke with `unlessJoined=true` of a user who has joined |
| `party_room_busy` | A start in a party room in which another party has not ended |
| `party_no_stream_free` | A transcode start for a party item, from `POST /api/transcode/sessions/` or `POST /api/stream/sign`, while the party's members hold every slot **Transcode slots per party** allows |

## Real-Time Communication

Parties use the application's single WebSocket connection: a client obtains a single-use ticket from `POST /api/ws/tickets` and upgrades at `/api/ws`. The web server refuses an upgrade on any other path. Clients send `party.join` with the session public ID to establish membership and join its broadcast room, even when they already joined over HTTP, and may name the device that plays the party with `deviceId`. A refused `party.join` gets an error whose `reason` carries the code the HTTP join returns, and a `party.join` for a session that does not exist gets the error `Invalid public identity`, with the `reason` `party_not_found`. Any other `party.*` message that names a session in which the sender has no member row gets that same error, and changes and broadcasts nothing.

| Message | Direction | Purpose |
|---------|-----------|---------|
| `party.join` | Client to server | Join the session as the HTTP join does, with its public ID as `sessionId` and optionally a `deviceId` that becomes the member's following device; answered with `party.joined`, then `party.state` |
| `party.leave` | Client to server | Leave the session, as `POST /api/party/sessions/{publicId}/leave` does |
| `party.command` | Client to server | A playback command with a `requestId`, an `action` and the `position` or `enabled` it needs; answered with `party.state` |
| `party.step`, `party.return` | Client to server | Step out, or return to the live position, with a `requestId`; answered with `party.state` |
| `party.report` | Client to server | A playback report, as the reports route takes it; answered with `party.state` |
| `party.time` | Both | A clock sample: the answer carries `serverTime` and echoes a numeric `clientTime` the client sent. It names no session |
| `party.joined` | Server to client | The join succeeded; carries `sessionId` and the member's `role` |
| `party.state` | Server to client and room | The session as `GET /api/party/sessions/{publicId}` returns it to the socket's user, with its revision; a client keeps the highest revision it has seen |
| `party.member_event` | Room | A member joined with `party.join` (`action` `join`) or left (`action` `leave`, with the leave reason as `reason`) |
| `party.notice` | One user's sockets | A `notice` about the user's own place in the party: `left`, `removed`, `removed_by_administrator`, `access_ended`, `party_ended` or `party_ended_by_administrator` before their sockets leave the room; `joined`, on their sockets outside the room after they join or start a party, so another open tab can follow it; `join_request` and `join_request_cancelled` to the host; `admitted` or `declined` to the asker |
| `error` | Server to client | A refused or failed message. Its `reason` is a [refusal](#refusals)'s code, or another stable code the developer guide's [Real-Time Patterns](../../part-2-developer-guide/architecture/real-time-patterns.md#error-frames) page lists. It echoes the `requestId` of the message it answers when that is a UUID |

From `party.joined` on, each change to the session's timeline, including joins, leaves and members stepping out, sends every connection in the room a `party.state` message with the session's state and revision. Once a second, HTTP worker 0 settles parties whose deadline has passed and sends the rooms what a console process changed, so a lone member whose player stops reporting turns away when the presence lease runs out, and the party ends 10 minutes later without a request. A connected socket alone does not establish that a client is applying the session's state or playing media. If updates fail, check session membership, client behavior and the WebSocket connection through [Monitoring](../operations/README.md) and [Troubleshooting](../operations/troubleshooting.md). See the [Real-Time Patterns](../../part-2-developer-guide/architecture/real-time-patterns.md) page in the Developer's Guide for implementation details.

## Administrators

Super admins oversee every party without taking part in it. Ordinary administrators get `403 Forbidden` from these routes, as other users do.

- **List running parties**: `GET /api/admin/parties` — the parties that have not ended, the oldest first
- **Show a party**: `GET /api/admin/parties/{publicId}` — a running or ended party
- **End a party**: `DELETE /api/admin/parties/{publicId}`
- **Remove a member**: `DELETE /api/admin/parties/{publicId}/members/{userPublicId}`
- **List party rooms**: `GET /api/admin/party-rooms` — every room, the oldest first, with its owner and the party running in it
- **Delete a party room**: `DELETE /api/admin/party-rooms/{publicId}` — as the owner's deletion, whoever owns the room; the owner is not told

Each party shows its host, the [party room](#party-rooms) it runs in as `roomId` and `roomName`, its kind, the current item, its members with their roles and states, its member limit, its start and end, whether an administrator ended it, how long it has run, and the transcode slots in use. Slots are counted as the [per-party limit](#playing-through-the-party) counts them: one per member playback, however many quality tiers it encodes. Reading a party does not make the reader a member, and the members see no change.

An administrator's end works as the host's end, except that the party records it: every member gets the `party_ended_by_administrator` notice instead of `party_ended` and may read the recap, and the party's link preview shows `endedByAdministrator`. Ending a party that has ended already changes nothing. An administrator's removal ends the member's participation and their transcodes, withdraws their invitation and bars them for good: they cannot join or ask to join again, and no host can invite them back. Their connections get the `removed_by_administrator` notice, and the other members get a leave event with the reason `removed_by_administrator`. Naming a user who is not a member withdraws their invitation, and the party's room forgets them, but bars nobody. No notice, leave event or preview names the administrator; super admins see who acted in the [record of administrator actions](../administration/user-management.md#administrator-actions). Both routes return `204 No Content`.

In the web app, the admin panel's **Parties** page shows super admins each running party with its host, its room, current item, members and transcode slots. It reads the list again every 5 seconds while it is open and visible, and it ends a party or removes a member after a confirmation. Below the parties it lists every party room with its owner and whether a party runs in it, reads that list every 5 seconds as well, and deletes a room after a confirmation. Ordinary administrators see no Parties entry in the sidebar, and the page's address takes them to the admin overview.

The console commands [app:party:list](../commands/app-party-list.md), [app:party:show](../commands/app-party-show.md), [app:party:end](../commands/app-party-end.md), [app:party:member:remove](../commands/app-party-member-remove.md), [app:party:room:list](../commands/app-party-room-list.md) and [app:party:room:delete](../commands/app-party-room-delete.md) do the same without an administrator account. The web server tells the members of a change made at the console within about a second.

## Notes

- Only authenticated users can create sessions, and only invited users, and the people a party room remembers, can join them; other users with the link ask to join
- The host controls playback — other members follow along, and every member controls it while the host shares control
- Each member's audio/subtitle preferences are independent
- A party has no chat and no voice; its members talk in an app of their own choice
- **Invite people** is not offered while a title plays that a disc's own menu started
