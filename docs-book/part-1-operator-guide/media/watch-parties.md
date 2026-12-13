# Watch Parties

Watch parties coordinate video playback through authenticated HTTP APIs and the application's WebSocket connection. A client must create or join the party and apply its playback updates.

In the web app, a user who may host parties starts a jam from a song's or album's menu and a watch party from a movie's or episode's menu, or turns what is playing into a party with **Invite people** in the player. The party's link opens a page where an invited user joins, another user asks to join and waits for the host's answer, and a user the party keeps out reads why. **Party invitations**, at `/party/invitations`, lists the invitations not yet joined. Join on a Party notification opens the party's link. Joining or starting a party while taking part in another asks first, and leaves the other party only once the user agrees.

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

The host names the party's kind, a watch party for videos and episodes or a jam for songs and albums, and an optional member limit. The limit defaults to 10 and accepts 2 through 50. The party starts from one of these:

- **An item**: a video, an episode, a song or an album. The party stays stopped on it until a member with control starts it. An album queues its songs in track order. An episode queues the series' following episodes after it, once, when the party is created, including episodes the host has already watched.
- **The host's current playback**: the item they play, the position they are at and the queue after it. The party plays at once from that position.

A host may start the party in one of their [party rooms](#party-rooms) by naming its public ID as `roomId`. A successful creation returns `201` and the whole session, with its public ID; the host is automatically a member. Use that public ID in subsequent routes, not an internal UUID. The public ID alone admits no one: the host [invites](#invitations) each user who may join, or admits their [request to join](#requests-to-join). A user takes part in one party at a time: a host who takes part in another party gets `409 Conflict` with the reason `party_in_another_party` and leaves it first.

The host must be able to see each item in their own libraries: administrators see every library, other users only the libraries they have access to. A first item that does not exist or that the host cannot see returns `404 Not Found`, and items of the current queue that the host cannot see stay out of the party. An item of the other kind, such as a song for a watch party, returns `422`. Deleting an item's media does not end the session; the item stays in the queue without its media and is skipped when its turn comes.

## Party Rooms

- **Open a room**: `POST /api/party/rooms`, with a `name` of 1 to 100 characters
- **Your rooms**: `GET /api/party/rooms` — the rooms you own, oldest first, each with the party running in it as `runningPartyId`
- **Rename**: `PATCH /api/party/rooms/{publicId}`, with a `name`
- **Delete**: `DELETE /api/party/rooms/{publicId}`
- **Room link preview**: `GET /api/party/rooms/{publicId}/preview`
- **Remembered people**: `GET /api/party/rooms/{publicId}/members` and `DELETE /api/party/rooms/{publicId}/members/{userPublicId}`
- **Past parties**: `GET /api/party/rooms/{publicId}/recaps`

A party room is a named room with a permanent link, in which its owner starts parties one after another, as `POST /api/party/sessions/` with the room's public ID as `roomId`. Only a user who may host parties opens a room, and a user who lost that permission keeps their rooms but starts no party in them (`409 Conflict` with the reason `party_may_not_host`). Only the owner starts a party in their room; anyone else gets `403 Forbidden`. One party runs in a room at a time: a start while a party runs there, even one the owner has left and another member now hosts, returns `409 Conflict` with the reason `party_room_busy`. Only the owner renames or deletes a room and manages the people it remembers; anyone else gets `403 Forbidden`. The room list shows each user only their own rooms. Every read of a party and every `party.state` message names the room it runs in as `roomId`, with the room's current name as `roomName`; both are null for a party outside a room and once the room is deleted.

The room remembers everyone who held an invitation to one of its parties, except its owner. They join the room's later parties straight from the link, without a new invitation, and their link preview of such a party shows `invited`. Anyone else asks to join, as for any party. A host's or an administrator's removal from one of the room's parties, and a revoked invitation, take the person off the list; a declined request to join does not. The owner can also take a person off the list. An invitation the person holds to a party that runs already stays until the host revokes it.

The room's link preview answers any signed-in user with the room's name, its owner's display name and the party running in it, as that party's own [link preview](#joining-and-leaving) shows it to the caller. While no party runs, the room shows `waiting` with no party, and there is nothing to ask to join.

A room keeps the recaps of its parties for as long as it exists, past the 30 days after which the [purge](#after-a-party-ends) deletes other parties. Its past parties list the ended parties whose recap the caller reads, the latest first. Deleting a room deletes its list of remembered people and its ended parties with their recaps; a party running in it plays on without the room, and the purge deletes that party 30 days after it ends. Deleting the owner's account deletes their rooms in the same way.

In the web app, a user who may host parties reaches **Party rooms**, at `/party/rooms`, from the sidebar footer. There they open rooms, rename them, delete one after a confirmation, copy a room's link, and forget a person a room remembers; a user who may no longer host still manages the rooms they own there. An owner of rooms also finds **Start a jam in a room…** or **Start a watch party in a room…** in the menus that start parties, which asks for the room; a room with a party running in it refuses the start with its reason. A room's link, `/party/rooms/{publicId}`, names the room and its owner. While no party runs, the page waits: it reads the room again every 5 seconds while it is open and visible, and when the window takes focus, and the owner reads how to start a party in it. While a party runs, the page offers what that party's own link offers, and a member gets the party itself. The page lists the past parties whose recap the user reads, each of which opens its recap. The party panel names the room a party runs in and links to it.

## The Queue

- **Add**: `POST /api/party/sessions/{publicId}/queue` — any member adds a video, episode, song or album that they can see in their own libraries to the end of the queue. Media the member cannot see returns `404 Not Found`, as missing media does
- **Move**: `POST /api/party/sessions/{publicId}/queue/{itemId}/move` — the host moves an item that waits for its turn to another place among the waiting items
- **Remove**: `POST /api/party/sessions/{publicId}/queue/{itemId}/remove` — the host deletes an item that waits for its turn

Each change carries a request ID that the client picks; a change sent again with the same request ID changes nothing. Members other than the host get `403 Forbidden` from move and remove. The current item, and items that played or were skipped, return `409 Conflict` from move and remove; the host skips the current item with the `skip` playback command. A queue holds at most 500 items, counting those that played and were skipped. An add past that returns `409 Conflict` with the reason `party_queue_full`, and a creation keeps the first 500. Each item keeps its title, its artist or series and the name of the member who added it, so the queue still shows an item whose media was deleted. When the last item ends, the party stays open and stopped until someone adds an item and a member with control starts it.

## Invitations

- **Invite**: `PUT /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **Revoke**: `DELETE /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **List invitations**: `GET /api/party/sessions/{publicId}/invitations/`
- **Remove a member**: `DELETE /api/party/sessions/{publicId}/members/{userPublicId}`
- **Find people to invite**: `GET /api/party/people?q=` — at most 10 enabled accounts that have not expired, guests included, whose display name contains the query, from 2 characters, people you took part in parties with first. Email addresses are never searched or shown, and a user who may not host parties gets `409 Conflict`
- **Your pending invitations**: `GET /api/party/sessions/invitations` — the live parties that invited you and that you have not joined, newest first

The host decides who may join. An invitation names one user by public ID, and only the session's current host can invite, revoke or list. A member who is not the host gets `403 Forbidden` from all three routes. When the host role moves to another member, the new host manages every invitation of the session, including those an earlier host issued.

Invite and revoke return `204 No Content`. Inviting a user who is already invited changes nothing, and so does revoking a user who holds no invitation. A public ID that belongs to no user returns `404 Not Found` with the message `User not found.`, and the host cannot invite or revoke themself: that returns `422 Unprocessable Entity`. A new invitation to a running party gives the invited user a notification in the **Party** category, which a new account receives in the app and by push and not by email. That notification names the party by its public ID as `party`, and its Join opens the party's link. The list has one entry per invited user, oldest first, with the user's public ID as `userId` and the time of the invitation as `invitedAt`.

An invitation lasts until the host revokes it, or until its session or its user is deleted. An invitation to a party in a [party room](#party-rooms) also puts the user on the room's list. Joining and leaving do not use it up: an invited user who leaves can join again without a second invitation. The session's creator holds an invitation from the session's creation, so a creator who hands the host role to another member and then leaves can also join again. Ending the session removes neither its members nor its invitations, and the invitation routes keep working afterwards, until the [purge](#after-a-party-ends) deletes the session 30 days after its end.

Revoking the invitation of a user who has joined removes that user from the session, and so does removing them as a member. Their membership ends, their WebSocket connections get a `removed` notice and leave the session's room, and the remaining members receive a leave event with the reason `removed`. A removed user cannot join or ask to join again until the host invites them again. Revoking the invitation of a user who has not joined, or who has left, only withdraws it; they may still ask to join. A user an [administrator removed](#administrators) cannot be invited back by a host: the invite returns `409 Conflict` with the reason `party_invitee_removed_by_administrator`.

Invitations have these limits:

- An invited user sees only the session's link preview before joining it: the session list shows only sessions the caller hosts or has joined.
- An invitation is not checked against library access. The host can invite a user who cannot see the session's video in their own libraries; once joined, that member plays it [through the party](#playing-through-the-party).
- The number of invitations per session is not capped. The member limit bounds how many users are in the session at once.

## Requests to Join

- **Ask to join**: `POST /api/party/sessions/{publicId}/requests/`
- **Withdraw the request**: `DELETE /api/party/sessions/{publicId}/requests/me`
- **List pending requests**: `GET /api/party/sessions/{publicId}/requests/` (host only)
- **Admit or decline**: `POST /api/party/sessions/{publicId}/requests/{userPublicId}/admit` and `.../decline` (host only)

A signed-in user with the session's link who holds no invitation asks to join. A request stays pending for 15 minutes or until the session ends; after that the user may ask again. The host is told of each request over the WebSocket. Admitting a request invites the user, who is told and gets a Party notification, and is refused with `409 Conflict` while the session is full. Declining a request keeps the user from asking or joining again until the host invites them.

## Joining and Leaving

- **Link preview**: `GET /api/party/sessions/{publicId}/preview` — the host's name, the session's kind and where you stand: `member`, `invited`, `can_ask`, `requested`, `barred` with who barred you, or `ended`, with `recap` saying whether you read the party's [recap](#after-a-party-ends) and `endedByAdministrator` whether an [administrator](#administrators) ended it
- **Join**: `POST /api/party/sessions/{publicId}/join`, with an optional `deviceId`
- **Leave**: `POST /api/party/sessions/{publicId}/leave`
- **List sessions**: `GET /api/party/sessions/` — only the active parties you host or have joined

Parties are invite-only. A user joins a session as an existing member, as a person the session's [party room](#party-rooms) remembers, or with an [invitation](#invitations), and a successful join creates or reconnects the member; a join with a `deviceId` makes that device the one that plays the party for the member. A refused join returns `409 Conflict` with the first reason that holds: the session has ended (`party_ended`), the host declined the user's request (`party_join_declined`) or removed them (`party_removed_by_host`), an administrator removed them (`party_removed_by_administrator`), neither the party's room remembers them nor do they hold an invitation (`party_not_invited`), parties are switched off, the session is full (`party_full`), or they take part in another party (`party_in_another_party`), which they leave first. A full session takes back a member who has not left it, such as one whose connection dropped. A session that does not exist returns `404 Not Found`. Joining a party is separate from opening a media stream.

The host and members read `GET /api/party/sessions/{publicId}` to inspect session state and its members. For any other signed-in user, that route and every other route that names a session, except the preview, the join, the requests to join and the [recap](#after-a-party-ends), return the `404 Not Found` of a session that does not exist. A leave, a playback command, a step out or return, or a report from a user who is not a member changes nothing and reaches no member.

## During a Session

- **Playback commands**: `POST /api/party/sessions/{publicId}/commands` — play, pause, seek, skip, start the next item, cancel the countdown, or change a setting. Each command carries a request ID that the client picks, and a command sent again with the same request ID changes nothing
- **Step out and return**: `POST /api/party/sessions/{publicId}/step-out` and `POST /api/party/sessions/{publicId}/return` — play on your own, then follow the party's live position again
- **Playback reports**: `POST /api/party/sessions/{publicId}/reports` — clients report their player's sync health and position, and whether it has loaded or finished the item. The sync health is in sync (`in_sync`), catching up (`catching_up`), buffering (`buffering`) or without a stream (`no_stream`), and every member reads each member's latest one in the session state
- **Clock sample**: `GET /api/party/time` — the server time that the party timeline runs on
- **Transfer host**: `POST /api/party/sessions/{publicId}/members/transfer-host` — the host can transfer control to another member who may host parties and is not away. When the host leaves, is removed, or the host's player has not reported for 60 seconds, the host role passes to the earliest-joined member who is still present and may host parties, if there is one.
- **Member preferences**: `PATCH /api/party/sessions/{publicId}/members/me` — adjust audio/subtitle settings
- **End session**: `DELETE /api/party/sessions/{publicId}` — only the host can end a session; a super admin can end any session [as an administrator](#administrators)

The host controls playback, and every member does while the host shares control. A member without control who plays, pauses or seeks steps out instead: their own player goes its own way, and the party plays on. Skipping, starting the next item and cancelling the countdown answer such a member with `403 Forbidden`, and only the host changes the two settings, shared control and wait for everyone. The playback routes answer an ended session with `409 Conflict`.

A session started from an item stays stopped on it until a member with control starts it. Each new item starts once the players of all members following the party have loaded it, or after 10 seconds. When an item ends and another is queued, a countdown of 10 seconds runs before it starts. While the host has wait for everyone on, a member whose player buffers pauses the party for up to 30 seconds; a member still buffering when the 30 seconds run out holds the party no more during that item. A member whose player has not reported for 60 seconds is away, and the party no longer waits for them. When the host leaves and no present member may host, a playing party finishes its current item and then ends, and any other party ends at once. A session also ends 10 minutes after its last present member became away.

## Playing Through the Party

A member plays the party's current item and the items waiting in its queue whatever libraries they can see. The party grants that playback while the member takes part: the member has joined and not left, the host has not removed them, and the party has not ended. Items already played or skipped, and media the party does not play, stay under the member's own library access.

A client names the party on each request for the item's media: the `party` field of `POST /api/stream/sign`, `POST /api/transcode/sessions/` and `POST /api/stream/delivery`, and the `party` query parameter of `GET /api/stream/track`, the playback information and timeline preview routes, and the subtitle sign route. The URLs these routes return carry the party inside their signature, so a client follows them as it gets them. A request that names no party plays only from the caller's own libraries, as before, and a request that names a party it does not take part in is refused as media the caller cannot see.

The grant is checked again on every fetch: each live HLS segment and playlist, each completed-video file and each range request of the original file. A member who leaves, is removed or loses their account is refused on their next fetch. A leave, a removal, the end of the party and the party moving on from an item also end the transcodes that the party no longer grants.

Members encode under a limit per party, the **Transcode slots per party** setting (`party.max_transcode_slots`, default 4). One member playback takes one slot however many quality tiers it encodes, and a stream copy takes one as an encode does; members never share an encode. Music and direct play of an original file take no slot. A start past the limit is refused with `409 Conflict` and the reason `party_no_stream_free`; the members already encoding keep playing. The refused member's player then reports that it has no stream, which the other members see; unlike a member who buffers, it does not pause the party. A slot frees when its member stops, leaves or is removed, and when the party moves to another item.

`GET /api/party/sessions/{publicId}/items/{itemPublicId}` shows a member an item's title, artist or series and artwork as the item recorded them when it was added, for the current item, the queue and the recap. The artwork URL is the party's own `.../items/{itemPublicId}/artwork` for a song's album cover or a video's imported artwork, and a provider's URL otherwise. Both routes answer anyone who is not a member with `404 Not Found`.

## Watch History

A party writes its members' watch history itself, and only when an item plays to its end. Each member who was following the party at that moment, neither stepped out nor away, gets the item in their history if their **Count party playback in history** setting is on (the default) and the item is in one of their own libraries. A movie or episode is marked watched, which clears its resume position as marking it watched by hand does. A song counts as a play. History is written once the [outbox relay](../workers/background-work.md) delivers the item's end, so a stopped relay delays it.

Nothing else from a party reaches a member's history. An item that is skipped, or that the party ends before it ends, records nothing, and no member's resume position changes. The server drops a member's own progress reports and plays for the item the party is playing.

## After a Party Ends

- **Recap**: `GET /api/party/sessions/{publicId}/recap` — what the party played and skipped, in queue order, with each item's title, its artist or series and the name of the member who added it
- **Save as playlist**: `POST /api/party/sessions/{publicId}/recap/playlist`, with a `name` — a jam's recap becomes a private playlist of the caller's

Everyone who took part in a party reads its recap for 30 days after it ends, or for as long as its [party room](#party-rooms) exists, whether they stayed to the end or left before. A member the host or an administrator removed does not. For anyone else, and after the 30 days, the recap route returns the `404 Not Found` of a session that does not exist, and the link preview shows only that the party ended. The recap leaves out the item the party stood on when it ended and the items still waiting. An item whose adder's account was deleted keeps the name the adder had; its `addedBy` is null, and clients show the adder as a former member.

Saving a jam's recap creates a playlist with the songs the caller can see in their own libraries, each once, in the order the jam reached them. The response lists the other items as unavailable: songs another member added from a library the caller cannot see, and songs whose media was deleted. A watch party's recap does not save as a playlist and returns `422`. The new playlist counts against the caller's limit of 1000 playlists; a caller at the limit gets `409 Conflict` with the reason `playlist_limit`.

A daily job deletes every party outside a party room that ended 30 or more days ago, with its queue, members, invitations and requests to join. Playlists saved from its recap stay. After that, every route that names the party, its link preview included, returns `404 Not Found`. [app:party:purge](../commands/app-party-purge.md) runs the same purge at once and describes its schedule.

## Real-Time Communication

Watch parties use the application's single WebSocket connection: a client obtains a single-use ticket from `POST /api/ws/tickets` and upgrades at `/api/ws`. The web server refuses an upgrade on any other path. Clients send `party.join` with the session public ID to establish membership and join its broadcast room, even when they already joined over HTTP, and may name the device that plays the party with `deviceId`. A refused `party.join` gets an error whose `reason` carries the code the HTTP join returns, and a `party.join` for a session that does not exist gets the error `Invalid public identity`. After `party.joined`, the connection receives the session's state. From then on, each change to the session's timeline, including joins, leaves and members stepping out, sends every connection in the room a `party.state` message with the session's state and revision. A member whose participation ends, by their own leave, a removal or the end of the party, gets a `party.notice` naming the reason before their connections leave the room, and a user who joins or starts a party gets a `party.notice` on each of their connections outside its room, so another open tab can follow it. The host's connections get a `party.notice` when a user asks to join or withdraws the request, and the asker's when the host admits or declines it. Once a second, HTTP worker 0 settles parties whose deadline has passed and sends the rooms what a console process changed, so a lone member whose player stops reporting turns away when the presence lease runs out, and the party ends 10 minutes later without a request. Playback commands, step out and return, reports and clock samples also travel over the socket as `party.command`, `party.step`, `party.return`, `party.report` and `party.time`. A connected socket alone does not establish that a client is applying the session's state or playing media. If updates fail, check session membership, client behavior and the WebSocket connection through [Monitoring](../operations/README.md) and [Troubleshooting](../operations/troubleshooting.md). See the [Real-Time Patterns](../../part-2-developer-guide/architecture/real-time-patterns.md) page in the Developer's Guide for implementation details.

## Administrators

Super admins oversee every party without taking part in it. Ordinary administrators get `403 Forbidden` from these routes, as other users do.

- **List running parties**: `GET /api/admin/parties` — the parties that have not ended, the oldest first
- **Show a party**: `GET /api/admin/parties/{publicId}` — a running or ended party
- **End a party**: `DELETE /api/admin/parties/{publicId}`
- **Remove a member**: `DELETE /api/admin/parties/{publicId}/members/{userPublicId}`
- **List party rooms**: `GET /api/admin/party-rooms` — every room, the oldest first, with its owner and the party running in it
- **Delete a party room**: `DELETE /api/admin/party-rooms/{publicId}` — as the owner's deletion, whoever owns the room; the owner is not told

Each party shows its host, the [party room](#party-rooms) it runs in as `roomId` and `roomName`, its kind, the current item, its members with their roles and states, its member limit, its start and end, whether an administrator ended it, how long it has run, and the transcode slots in use. Slots are counted as the [per-party limit](#playing-through-the-party) counts them: one per member playback, however many quality tiers it encodes. Reading a party does not make the reader a member, and the members see no change.

An administrator's end works as the host's end, except that the party records it: every member gets the `party_ended_by_administrator` notice instead of `party_ended` and may read the recap, and the party's link preview shows `endedByAdministrator`. Ending a party that has ended already changes nothing. An administrator's removal ends the member's participation and their transcodes, withdraws their invitation and bars them for good: they cannot join or ask to join again, and no host can invite them back. Their connections get the `removed_by_administrator` notice, and the other members get a leave event with the reason `removed_by_administrator`. No notice, leave event or preview names the administrator; the server log records who acted. Both routes return `204 No Content`.

In the web app, the admin panel's **Parties** page shows super admins each running party with its host, its room, current item, members and transcode slots. It reads the list again every 5 seconds while it is open and visible, and it ends a party or removes a member after a confirmation. Below the parties it lists every party room with its owner and whether a party runs in it, reads that list every 5 seconds as well, and deletes a room after a confirmation. Ordinary administrators see no Parties entry in the sidebar, and the page's address takes them to the admin overview.

The console commands [app:party:list](../commands/app-party-list.md), [app:party:show](../commands/app-party-show.md), [app:party:end](../commands/app-party-end.md), [app:party:member:remove](../commands/app-party-member-remove.md), [app:party:room:list](../commands/app-party-room-list.md) and [app:party:room:delete](../commands/app-party-room-delete.md) do the same without an administrator account. The web server tells the members of a change made at the console within about a second.

## Notes

- Only authenticated users can create sessions, and only invited users, and the people a party room remembers, can join them; other users with the link ask to join
- The host controls playback — other members follow along, and every member controls it while the host shares control
- Each member's audio/subtitle preferences are independent
