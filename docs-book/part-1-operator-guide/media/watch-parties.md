# Watch Parties

Watch parties coordinate video playback through authenticated HTTP APIs and the application's WebSocket connection. A client must create or join the party and apply its playback updates. The current web application has no watch-party creation or joining screen; these endpoints are for clients that implement the party workflow.

A party does not replace access to source media, [transcoding](transcoding.md), or its independent worker. Establish ordinary playback first, then investigate party membership and synchronization separately.

## How It Works

1. The **host** creates a session from an item, or from what they are playing now, and members add to its queue
2. The host **invites** each user who may join, by the user's public ID, and gives them the session's public ID
3. Invited users **join** the session, through the HTTP API or the `party.join` WebSocket message
4. Playback is **synchronized**: the server holds the session's timeline, the host plays, pauses and seeks it (every member can while the host shares control), every connection in the party's room receives the new state, and each member's player reports how it follows
5. Each member can adjust their own audio and subtitle preferences independently

## Creating a Session

```
POST /api/party/sessions/
```

The host names the party's kind, a watch party for videos and episodes or a jam for songs and albums, and an optional member limit. The limit defaults to 10 and accepts 2 through 50. The party starts from one of these:

- **An item**: a video, an episode, a song or an album. The party stays stopped on it until a member with control starts it. An album queues its songs in track order. An episode queues the series' following episodes after it, once, when the party is created, including episodes the host has already watched.
- **The host's current playback**: the item they play, the position they are at and the queue after it. The party plays at once from that position.

A successful creation returns `201` and the whole session, with its public ID; the host is automatically a member. Use that public ID in subsequent routes, not an internal UUID. The public ID alone admits no one: the host [invites](#invitations) each user who may join.

The host must be able to see each item in their own libraries: administrators see every library, other users only the libraries they have access to. A first item that does not exist or that the host cannot see returns `404 Not Found`, and items of the current queue that the host cannot see stay out of the party. An item of the other kind, such as a song for a watch party, returns `422`. Deleting an item's media does not end the session; the item stays in the queue without its media and is skipped when its turn comes.

## The Queue

- **Add**: `POST /api/party/sessions/{publicId}/queue` — any member adds a video, episode, song or album that they can see in their own libraries to the end of the queue. Media the member cannot see returns `404 Not Found`, as missing media does
- **Move**: `POST /api/party/sessions/{publicId}/queue/{itemId}/move` — the host moves an item that waits for its turn to another place among the waiting items
- **Remove**: `POST /api/party/sessions/{publicId}/queue/{itemId}/remove` — the host deletes an item that waits for its turn

Each change carries a request ID that the client picks; a change sent again with the same request ID changes nothing. Members other than the host get `403 Forbidden` from move and remove. The current item, and items that played or were skipped, return `409 Conflict` from move and remove; the host skips the current item with the `skip` playback command. A queue holds at most 500 items, counting those that played and were skipped. An add past that returns `409 Conflict` with the reason `party_queue_full`, and a creation keeps the first 500. Each item keeps its title, its artist or series and the name of the member who added it, so the queue still shows an item whose media was deleted. When the last item ends, the party stays open and stopped until someone adds an item and a member with control starts it.

## Invitations

- **Invite**: `PUT /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **Revoke**: `DELETE /api/party/sessions/{publicId}/invitations/{userPublicId}`
- **List invitations**: `GET /api/party/sessions/{publicId}/invitations/`

The host decides who may join. An invitation names one user by public ID, and only the session's current host can invite, revoke or list. A member who is not the host gets `403 Forbidden` from all three routes. When the host role moves to another member, the new host manages every invitation of the session, including those an earlier host issued.

Invite and revoke return `204 No Content`. Inviting a user who is already invited changes nothing, and so does revoking a user who holds no invitation. A public ID that belongs to no user returns `404 Not Found` with the message `User not found.`, and the host cannot invite or revoke themself: that returns `422 Unprocessable Entity`. The list has one entry per invited user, oldest first, with the user's public ID as `userId` and the time of the invitation as `invitedAt`.

An invitation lasts until the host revokes it, or until its session or its user is deleted. Joining and leaving do not use it up: an invited user who leaves can join again without a second invitation. The session's creator holds an invitation from the session's creation, so a creator who hands the host role to another member and then leaves can also join again. Ending the session removes neither its members nor its invitations, and the invitation routes keep working afterwards.

Revoking the invitation of a user who has joined also removes that user from the session. Their membership ends, their WebSocket connections leave the session's room, and the remaining members receive the same leave event as when a member leaves.

Invitations have these limits:

- The server does not tell a user about an invitation, and an invited user cannot see the session before joining it: the session list shows only sessions the caller hosts or has joined. The host gives the session's public ID to the invited users by other means.
- A revoked user's open connections receive no message about the removal. They stop receiving the session's events.
- An invitation is not checked against library access. The host can invite a user who may not play the session's video. That user can join the session, but opening its media stream is authorized separately for each viewer.
- The number of invitations per session is not capped. The member limit bounds how many users are in the session at once.

## Joining and Leaving

- **Join**: `POST /api/party/sessions/{publicId}/join`
- **Leave**: `POST /api/party/sessions/{publicId}/leave`
- **List sessions**: `GET /api/party/sessions/` — only the active parties you host or have joined

Parties are invite-only. A user joins a session as an existing member or with an [invitation](#invitations), and a successful join creates or reconnects the member. A join by a user who holds neither returns `404 Not Found`, the answer for a session that does not exist, whether the session is active, ended or full. A member or invited user gets `409 Conflict` from joining an ended session. A full session answers an invited user with `409 Conflict`, but takes back a member who has not left it, such as one whose connection dropped. Joining a party is separate from opening a media stream.

The host and members read `GET /api/party/sessions/{publicId}` to inspect session state and its members. For any other signed-in user, that route and every other route that names a session return the `404 Not Found` of a session that does not exist; the one exception is a join by an invited user. A leave, a playback command, a step out or return, or a report from a user who is not a member changes nothing and reaches no member.

## During a Session

- **Playback commands**: `POST /api/party/sessions/{publicId}/commands` — play, pause, seek, skip, start the next item, cancel the countdown, or change a setting. Each command carries a request ID that the client picks, and a command sent again with the same request ID changes nothing
- **Step out and return**: `POST /api/party/sessions/{publicId}/step-out` and `POST /api/party/sessions/{publicId}/return` — play on your own, then follow the party's live position again
- **Playback reports**: `POST /api/party/sessions/{publicId}/reports` — clients report their player's sync health and position, and whether it has loaded or finished the item
- **Clock sample**: `GET /api/party/time` — the server time that the party timeline runs on
- **Transfer host**: `POST /api/party/sessions/{publicId}/members/transfer-host` — the host can transfer control to another member. When the host leaves, or the host's player has not reported for 60 seconds, the host role passes to the earliest-joined member who is still present and may host parties, if there is one.
- **Member preferences**: `PATCH /api/party/sessions/{publicId}/members/me` — adjust audio/subtitle settings
- **End session**: `DELETE /api/party/sessions/{publicId}` — only the host can end a session

The host controls playback, and every member does while the host shares control. A member without control who plays, pauses or seeks steps out instead: their own player goes its own way, and the party plays on. Skipping, starting the next item and cancelling the countdown answer such a member with `403 Forbidden`, and only the host changes the two settings, shared control and wait for everyone. The playback routes answer an ended session with `409 Conflict`.

A session started from an item stays stopped on it until a member with control starts it. Each new item starts once the players of all members following the party have loaded it, or after 10 seconds. When an item ends and another is queued, a countdown of 10 seconds runs before it starts. While the host has wait for everyone on, a member whose player buffers pauses the party for up to 30 seconds; a member still buffering when the 30 seconds run out holds the party no more during that item. A member whose player has not reported for 60 seconds is away, and the party no longer waits for them. When the host leaves and no present member may host, a playing party finishes its current item and then ends, and any other party ends at once. A session also ends 10 minutes after its last present member became away.

## Watch History

A party writes its members' watch history itself, and only when an item plays to its end. Each member who was following the party at that moment, neither stepped out nor away, gets the item in their history if their **Count party playback in history** setting is on (the default) and the item is in one of their own libraries. A movie or episode is marked watched, which clears its resume position as marking it watched by hand does. A song counts as a play. History is written once the [outbox relay](../workers/background-work.md) delivers the item's end, so a stopped relay delays it.

Nothing else from a party reaches a member's history. An item that is skipped, or that the party ends before it ends, records nothing, and no member's resume position changes. The server drops a member's own progress reports and plays for the item the party is playing.

## Real-Time Communication

Watch parties use the application's single WebSocket connection: a client obtains a single-use ticket from `POST /api/ws/tickets` and upgrades at `/api/ws`. The web server refuses an upgrade on any other path. Clients send `party.join` with the session public ID to establish membership and join its broadcast room, even when they already joined over HTTP, and may name the device that plays the party with `deviceId`. A `party.join` from a user who is neither a member nor invited gets the error `Invalid public identity`, the answer for a session that does not exist. After `party.joined`, the connection receives the session's state. From then on, each change to the session's timeline, including joins, leaves and members stepping out, sends every connection in the room a `party.state` message with the session's state and revision. A member whose participation ends for a reason other than their own leave, such as a revoke or the end of the party, gets a `party.notice` naming the reason before their connections leave the room. Once a second, HTTP worker 0 settles parties whose deadline has passed and sends the rooms what a console process changed, so a lone member whose player stops reporting turns away when the presence lease runs out, and the party ends 10 minutes later without a request. Playback commands, step out and return, reports and clock samples also travel over the socket as `party.command`, `party.step`, `party.return`, `party.report` and `party.time`. A connected socket alone does not establish that a client is applying the session's state or playing media. If updates fail, check session membership, client behavior and the WebSocket connection through [Monitoring](../operations/README.md) and [Troubleshooting](../operations/troubleshooting.md). See the [Real-Time Patterns](../../part-2-developer-guide/architecture/real-time-patterns.md) page in the Developer's Guide for implementation details.

## Notes

- Only authenticated users can create sessions, and only invited users can join them
- The host controls playback — other members follow along, and every member controls it while the host shares control
- Each member's audio/subtitle preferences are independent
