# Real-Time Patterns

Bånder has one real-time transport: a WebSocket connection served by Swoole at `/api/ws`. It carries `live.*` live-update subscriptions and change hints, watch-party sync, playback state and member events, playback-session coordination, transcode position reports, and server pushes to a user's open connections. Notifications and admin views do not hold dedicated SSE streams open; they refresh through WebSocket `live.changed` hints and coordinated HTTP reads, as [Delivery without a stream](#delivery-without-a-stream) and [Live Updates](live-updates.md) describe.

## WebSocket

WebSocket connections are managed through Swoole's process mode. The `WebSocketController` extends `AbstractWebSocketController` from SwooleBundle and handles the full connection lifecycle: open, message, close.

### Connection Registry

`WebSocketConnectionRegistry` uses Swoole's shared-memory `Table` to track connections across all worker processes. It keeps three tables:

| Table | Purpose | Key format |
|-------|---------|------------|
| `connections` | Maps file descriptor to `user_id`, `access_token_id`, `worker_id`, and `connected_at` | `{fd}` |
| `roomMembers` | Maps room membership (for broadcasting) | `{room}\0{fd}` |
| `fdRooms` | Reverse index: which rooms a connection belongs to | `{fd}\0{room}` |

`access_token_id` binds the connection to its authorizing token chain so logout, token revocation, and `RevokedSocketReconciler` can close affected connections across workers. Each user is limited to 10 concurrent WebSocket connections. The controller's close handler removes a connection's entries with `removeConnection()`. `cleanupOrphans()` can also sweep entries whose underlying TCP socket has closed, given a liveness callable such as `Swoole\Server::isEstablished()`, but no production code calls it.

### Message Pushing

`WebSocketPusher` provides three sending strategies:

| Method | Target | Use case |
|--------|--------|----------|
| `pushToConnection(fd, payload)` | Single connection by file descriptor | Replies, error messages, `session.snapshot` pushes, a party's `party.state` to each socket in its room, and a `party.notice` to a user's sockets outside a party's room |
| `push(userId, payload)` | All connections for a user | A party's `party.notice` to one user |
| `broadcast(room, payload)` | All members of a room | Party member events |

All payloads are JSON-encoded before sending. A failed push (a disconnected client) is logged and skipped. `live.*` frames do not go through the pusher: `LiveFrameSender` writes them itself, under the delivery limits described in [Live Updates](live-updates.md#worker-delivery).

### Rooms

A room's members receive everything broadcast to it, so a connection joins a room only through the message that checks it may. A party's room here is the set of its live connections, not a [party room](../contexts/party.md#party-rooms), the standing room in which an owner starts parties. `WebSocketRoomPolicy` holds the join rules; the names come from `WebSocketRooms` in Shared Infrastructure, which `SwooleLivePartyRooms` also uses:

| Room | Joined by | Left by | Broadcasts |
|------|-----------|---------|------------|
| `party:{sessionUuid}` | `party.join` (client passes party `publicId` as `sessionId`; the controller resolves it to the party's internal UUID and joins the room after `JoinPartySessionCommand` accepts the user, which it does only for a member or a user the party's host has invited; any other user gets the refusal's code. After the room entry the controller reads the membership again and, when the user is no longer a member, takes the socket out of the room and answers `Invalid public identity`) | Every socket of a member who leaves the party, with `party.leave` or `POST /api/party/sessions/{publicId}/leave`; every socket of a member the host or an administrator removes, with `DELETE /api/party/sessions/{publicId}/invitations/{userPublicId}`, `DELETE /api/party/sessions/{publicId}/members/{userPublicId}` or `DELETE /api/admin/parties/{publicId}/members/{userPublicId}`; every socket of a user whose participation the [party room reconciler](#party-room-reconciler) finds ended; every socket when the party ends; one socket with `room.leave` or by closing | `party.member_event`, `party.state` |

A party room follows the party's membership. A leave, a revoke and a removal are turns on the party timeline ([Turns](#turns)), which dispatch `MemberLeft` for the member they took out. A turn that ends the party, whether the host's or an administrator's end, the last member's leave or a deadline it settles, dispatches `PartySessionEnded`. A turn that begins on an active party and changes what members see, or carries a command, dispatches `PartyTimelineChanged`. `LivePartyRoomListener` in Party Infrastructure hears all three and calls `LivePartyRoomsPortInterface`. Its implementation, `SwooleLivePartyRooms`, takes every socket of the member out of the room and sends the sockets left in it one `party.member_event` leave event with the participation's leave reason, empties the room when the party ends, or sends every socket in the room one `party.state` message. It reads the party only when the room holds a socket, and once, then sends each socket the message for the socket's user, because a member's own entry carries their following device and no other member's does. Before a member's sockets leave, the listener sends every socket of the member a `party.notice` naming the participation's leave reason: `left` when they left on their own, and none when their account was deleted; before the room of an ended party empties, every member the end took out gets `party_ended`, or `party_ended_by_administrator` when the party records that an administrator ended it. On `MemberJoined`, which a join or a creation dispatches for a user who was not a member, the listener sends the user's sockets outside the party's room the `party.notice` `joined`, so another of their open tabs can follow the party; a socket in the room follows it already. The listener also sends the host's sockets a `party.notice` when a user asks to join or withdraws the request, and the asker's sockets one when the host admits or declines it. The registry's tables are shared by every worker, so the worker that runs the turn reaches sockets on any worker. Outside an HTTP worker of the running server (a console command, a Messenger worker, a test kernel) the port does nothing, and the [party room reconciler](#party-room-reconciler) brings the rooms up to date with what such a process changed. Each event reaches the listener after its turn committed. The listener therefore logs a failure instead of throwing it at the request, which still answers with success, and the reconciler repairs the room at its next tick. The listener empties the room of an ended party only after the end's notices went out. The reconciler reaches only users with a socket in the room: a user without one learns of a leave or an end that the listener missed from their next read of the party over HTTP.

A removal holds against a concurrent `party.join`. `JoinPartySessionHandler` admits a user under the party's row lock, and the removal, under the same lock, deletes the user's invitation, ends their participation with the reason `removed` and bars them; a join that takes the lock after it finds the bar and is refused with `party_removed_by_host`. The turns dispatch `MemberLeft` after their transaction commits, so `SwooleLivePartyRooms` takes the user's sockets out of the room only once the participation's end is visible. A socket that enters the room after that would stay in it, so `WebSocketController` reads the membership again after the room entry, through `partyIdForMember()`, which counts a participation only while it is live or after it ended with the party. When the user is no longer a member, the controller takes the socket out and answers `Invalid public identity`. Once the removal has answered, the user is no longer a member and has no socket in the room. Each of the removed user's sockets gets a `party.notice` with `removed` before it leaves, and no broadcast of the party after that. A member who leaves gets `left` the same way, on every socket, the one that sent the leave included.

No other room exists. Pushes to one user's connections, such as `session.snapshot`, go to each connection through `pushToConnection(fd, payload)` and need no room. `room.join` joins nothing: it answers a party room with `Party rooms are joined with party.join` and any other name with `Unknown room`, and logs a warning. No client sends it. A new room kind gets its join rule in `WebSocketRoomPolicy` and a row here.

A room name may be at most 52 bytes long. Swoole keeps only the first 63 bytes of a table key, and a membership key adds a NUL and the connection's fd (up to 10 digits) to the name.

### WebSocket Message Protocol

The controller dispatches messages by `type` field:

| Message type | Direction | Description |
|-------------|-----------|-------------|
| `connected` | Server to client | Sent on successful handshake |
| `ping` / `pong` | Both | Keep-alive |
| `live.subscribe` | Client to server | Subscribe the connection to live-update hints; answered with `live.ready` |
| `live.ready` / `live.changed` / `live.reset` / `live.health` | Server to client | Live-update subscription baseline, family change hints, authorization reset, and pipeline health (see [Live Updates](live-updates.md#message-contract)) |
| `room.join` | Client to server | Refused for every room; see [Rooms](#rooms) |
| `room.leave` | Client to server | Leave a room the connection is in; answered with `room.left` |
| `party.join` | Client to server | Join a watch-party session as a member or as a user its host has invited; the sender is answered with `party.joined`, then `party.state`. A user who was not a member hears `party.notice` `joined` first, on this socket and on each of their other sockets outside the room. An optional `deviceId` names the device that becomes the member's following device. A refused join gets an `error` whose `reason` is the first that holds: `party_ended`; a bar's `party_join_declined`, `party_removed_by_host` or `party_removed_by_administrator`; `party_not_invited`; `parties_switched_off`; `party_full`; `party_in_another_party`. A disabled account, or a guest whose expiry has passed though the sweep has not disabled it yet, gets the `error` `Party operation refused` with the `reason` `party_operation_refused`. A member returning to a full or switched-off party is let in. A party that does not exist gets the error `Invalid public identity` with the `reason` `party_not_found` |
| `party.leave` | Client to server | Leave a watch-party session. A user without a member row gets `Invalid public identity`, the answer for a party that does not exist, and the room receives nothing |
| `party.command` | Client to server | Steer the party timeline with a `requestId` (a UUID the client picks), an `action` (`play`, `pause`, `seek`, `skip`, `start`, `cancel_countdown`, `set_shared_control` or `set_wait_for_everyone`), and the `position` or `enabled` the action needs; answered with `party.state`. A play, pause or seek from a member without control steps that member out. Skip, start or cancel countdown from a member without control, and a setting from anyone but the host, get `Party operation refused` with the `reason` `party_operation_refused`; an ended party gets `reason` `party_ended`. See [Commands](#commands) |
| `party.step` / `party.return` | Client to server | Step the sender out of the party timeline, or return them to its live position, with a `requestId`; answered with `party.state` |
| `party.report` | Client to server | Report how the sender's player follows the party: `deviceId`, `health`, and optionally `itemId`, `position`, `drift`, `loaded` and `ended`; answered with `party.state`. See [Reports and Clock Samples](#reports-and-clock-samples) |
| `party.state` | Server to client, and to room broadcast | The party as `GET /api/party/sessions/{publicId}` returns it to the socket's user, as `party`, with `sessionId` (the party's public ID); the party's revision is `party.revision`. Each member carries `displayName`, and the user's own entry alone carries `followDevice`, the `deviceId` of the device that plays the party for them; every other entry's is null. The answer to a command, step or return also carries its `requestId` and the `revision` it produced. Every socket in the party's room receives it, without a `requestId`, after each turn that changes what members see or carries a command, such as a command, a join, a leave or a step out, so the sender of a command hears the room's copy before its answer. A room can receive one revision more than once; a client keeps the highest revision it has seen |
| `party.notice` | Server to user | Sent to every socket of one user with `sessionId` (the party's public ID) and `notice`. Why the user's participation ended, before they leave the party's room: `left` (they left on their own, from this socket or another), `removed` (the host removed them), `removed_by_administrator` (a super admin removed them, through the admin API or `app:party:member:remove`; the notice names no administrator), `access_ended` (the account was disabled), `party_ended` (the host ended the party, or it ended on its own) or `party_ended_by_administrator` (a super admin ended it, through the admin API or `app:party:end`; the notice names no administrator); a deleted account, whose sockets close with it, gets none. To the user's sockets outside the party's room only: `joined` when they joined or started the party. To the host: `join_request` when a user asks to join, `join_request_cancelled` when they withdraw. To the asker: `admitted` or `declined` |
| `party.time` | Both | Clock sample. The client may send a numeric `clientTime`; the answer carries `serverTime` on the party clock and echoes `clientTime`. It names no party, and every signed-in connection may send it |
| `party.member_event` | Server to room broadcast | Member joined (from `party.join`) or left (from `SwooleLivePartyRooms`, for a leave over the WebSocket or HTTP, for a revoke or removal that took the member out, or for a participation the party room reconciler found ended). A leave carries the participation's leave reason as `reason`: `left`, `removed`, `removed_by_administrator`, `access_ended` or `account_deleted`, or null when no participation records one. The reason names no administrator |
| `session.endpoint` | Client to server | Register or refresh a playback endpoint; answered with `session.snapshot` |
| `session.transfer` | Client to server | Initiate a playback transfer to a destination; answered with `session.snapshot` |
| `session.ack` | Client to server | Acknowledge a playback transfer on the target endpoint; answered with `session.snapshot` |
| `session.control` | Client to server | Apply a playback control command (`play`, `pause`, `seek`, queue updates); answered with `session.snapshot` |
| `session.observe` | Client to server | Report observed playback state and position from the active endpoint; answered with `session.snapshot` |
| `session.reconcile` | Client to server | Reconcile an uncertain transfer or endpoint state; answered with `session.snapshot` |
| `session.snapshot` | Both | Request the current playback snapshot (client to server) or receive the updated playback snapshot (server to client reply and `PlaybackCommandRelay` push) |
| `session.error` | Server to client | Error reply for a `session.*` operation, with a `reason` and the echoed `requestId` as [Error frames](#error-frames) describes |
| `transcode.position` | Client to server | Report the playback position of a transcode session; answered with `transcode.position_ack` |
| `disc_menu.watch` | Client to server | Watch a disc menu session by `sessionId` and the `requestId` of the player that opened it; answered with its current `disc_menu.state`, or `disc_menu.watch_refused` for an unknown session or another player's |
| `disc_menu.state` | Server to client | The watched session as `GET /api/disc-menus/{id}` returns it, pushed by `DiscMenuPushRelay` each time its `revision` advances. The relay reads the revisions of the worker's watched sessions every 50 ms and stops watching a session after pushing its final state |
| `disc_menu.unwatch` | Client to server | Stop watching one session, or every session of the connection when `sessionId` is absent; closing the connection does the same |
| `error` | Server to client | Error reply with `message` and `reason`, and the `requestId` of the message it answers when that is a UUID; see [Error frames](#error-frames). When a party rule refuses a `party.*` command, `reason` names the rule with the same code the HTTP error body carries in `details.reason` |

Rate limiting is enforced per connection: 30 messages per second. Exceeding this returns an `error` with the `reason` `rate_limited`, and the excess messages are dropped.

The messages of one connection are handled in the order they arrive, one at a time, its upgrade first and the clean-up of its close last (`ConnectionTurns`). A close takes the connection out of the registry at once, so nobody sends to it any more, while messages that arrived before the close are still handled. When the server ends the session, as after a revoked sign-in, the waiting messages are dropped. Each message runs in a coroutine, so without these turns one that waits would be overtaken by the next. Connections do not wait for each other. While one message is handled, 32 more may wait; a further one is refused with `rate_limited`.

A `party.*` message that names a party, from a signed-in user without a member row, is answered as the same message is for a party that does not exist, and it changes and broadcasts nothing. The one exception is `party.join`, which admits a user the host has invited and tells any other user why it refused them. `party.leave`, `party.command`, `party.step`, `party.return` and `party.report` resolve the party through `WebSocketIdentityLookupInterface::partyIdForMember()`, a member-scoped lookup that returns nothing for a non-member, so the missing-party branch sends its text; a lookup that cannot tell a non-member from a missing party cannot leak the difference. A member whose participation ends before their message's turn gets the same `Invalid public identity`. Each message validates its whole payload before that lookup, so a malformed payload gets the same answer whether or not the party exists. The [Party context page](../contexts/party.md#answers-by-caller) gives the matching HTTP answers.

### Error frames

Every `error` and `session.error` frame carries `type`, `message` and `reason`. `reason` is a stable code a client matches on to tell errors apart; `message` is text for people.

A frame echoes the `requestId` of the message it answers when that message decoded to a JSON object whose `requestId` is a UUID string, so a client can match the error to the command it sent; any other `requestId` is not echoed. An `invalid_json` error never carries one, because such a frame decodes to nothing, and neither does the `rate_limited` of more than 30 messages in a second, which refuses a frame before decoding it. The `rate_limited` of a message behind 32 waiting ones does, so the client can send that message again: a party command keeps its `requestId` and is applied once.

| `reason` | Cause | `message` |
|----------|-------|-----------|
| `rate_limited` | More than 30 messages in one second, or 32 messages waiting behind one that is handled | `Rate limit exceeded`, `Too many messages are waiting` |
| `invalid_json` | The frame is not JSON | `Invalid JSON` |
| `invalid_message` | No `type` or an empty one; a field that is missing, empty or not a string, such as `sessionId` or `room`; a `transcode.position` whose `sessionId` is not a public ID; a party message, live subscription or transcode position that fails validation, including a malformed request ID | The field's own text, such as `party.join requires a "sessionId" field` or `Invalid sessionId format` |
| `not_authenticated` | The connection has no user | `Not authenticated` |
| `insufficient_scope` | A delegated connection sent a message its token's scopes do not cover (see [Identity](#identity)) | `The access token does not grant this message.` |
| `unknown_message_type` | No message has that `type` | `Unknown message type: "{type}"` |
| `unknown_room` | `room.join` for any room but a party's | `Unknown room` |
| `party_room_requires_party_join` | `room.join` for a party's room | `Party rooms are joined with party.join` |
| `room_limit_reached` | The registry's room membership table is full | `Room limit reached; try again later` |
| `party_not_found` | The party does not exist, the sender has no member row in it, or `sessionId` is not a public ID | `Invalid public identity` |
| `party_operation_refused` | A party handler refused without naming a code | `Party operation refused` |
| `party_join_failed` | A `party.join` failed | `Failed to join party session` |
| `party_leave_failed` | A `party.leave` failed | `Failed to leave party session` |
| `party_operation_failed` | A `party.command`, `party.step`, `party.return` or `party.report` failed | `Party operation failed` |
| `party_clock_unavailable` | The party clock could not be read for `party.time` | `Party clock unavailable` |
| `identity_lookup_unavailable` | The party, the user or the transcode session could not be looked up | `Identity lookup unavailable` |
| `transcode_session_not_found` | `transcode.position` names no transcode session the user owns | `Invalid sessionId format` |
| `transcode_position_failed` | A `transcode.position` failed | `Failed to update transcode position` |
| `playback_refused` | `session.error`: playback coordination refused the operation without naming a code | The refusal's text |
| `playback_failed` | `session.error`: playback coordination failed | `Playback coordination failed.` |

A refusal whose `ConflictException` names a code in `details.reason`, the field the HTTP error body carries, passes that code through as `reason` and keeps its text as `message`. On `error` the code is a party rule's, such as `party_ended`. On `session.error` it is a playback conflict's, such as `playback_control_stale_revision` for a `session.control` whose `expectedRevision` is behind the session's revision. Either frame can also carry `member_input_bound`, which the transaction port raises when the database refuses a value over its size limit. The enum `WebSocketErrorReason` in Shared Interface lists the reasons the controller names itself, the rows of the table above.

### Transcode position controls

`transcode.position` requires an owned `sessionId` and a finite, nonnegative `position` in seconds.
Its `action` is `seek` by default, or `pause`, `resume` or `progress`.
A native seek supplies the positive integer `generation` attached to the player so a delayed event cannot seek a replacement generation.
An explicit seek may omit it.
Progress requires both the current positive `generation` and `revision`; stale reports leave playback unchanged.

An optional UUID `requestId` identifies one control across retries, including reconnects.
Reusing it after another control has committed does not apply the earlier control again.
The WebSocket reply echoes a supplied identity and reports `status: "processed"`.
This means dispatch completed; a stale fence, replay or terminal session can still leave state unchanged.
It does not acknowledge worker execution.
Read the session's playback state separately for its current generation, revision, desired status and readiness.
The HTTP position endpoint accepts the same fields and echoes a supplied identity; its existing `status: "ok"` has the same processing meaning.

### Identity

A connection's user is fixed at its handshake, which redeems a ticket bound to the
user's access token (see [Authentication](#authentication)). No message changes it.
A client whose connection drops obtains a fresh ticket before reconnecting.

The ticket also carries the token's authority. A first-party token's connection sends
every message type. A delegated token's connection, such as a TV's, sends a message type
only when its scopes reach the type's HTTP counterparts: `session.*`,
`transcode.position` and `disc_menu.*` need the `library` scope, and every `party.*`
message is refused, as the party routes are first-party only. A refused message gets an
`insufficient_scope` error frame. A delegated connection's `live.subscribe` leaves out the
administration families, even for an administrator.

## Delivery without a stream

Server-sent event (SSE) endpoints for notifications and job monitoring were removed: their coroutines held pooled services for up to an hour each and exhausted the service pools. Each now refreshes through the WebSocket live-update protocol (`live.changed` hints) and coordinated HTTP reads (see [Live Updates](live-updates.md)):

- **Notifications** are stored, then read over HTTP when the view mounts or when a `live.changed` hint for the `notifications` family arrives. `CreateNotificationHandler` also dispatches a `SendPushCommand`, which delivers a Web Push message to each browser subscription the user registered, unless push is turned off for the server or the user turned off push for that category.
- **Admin pages** subscribe to their live-update families (`admin-jobs`, `admin-runtime`, `admin-users`, `admin-settings`, `admin-alerts`, `admin-security`, `admin-metadata`, `admin-media`, `deployment-definitions`, and the shared `activity` and `radio` families) through `LiveQueryCoordinator`. Committed writes to `job_monitors`, `scheduled_jobs`, and `failed_messages` push immediate `live.changed` hints, while live telemetry readers use bounded `sampleIntervalMs` sampling (5,000ms for job status and server stats, 10,000ms for spans, and 30,000ms for analytics) while visible and online.

## Party Sync Protocol

The server holds each party's timeline, and the player on every member's following device follows it. `PartyTimeline` in Party Domain holds the rules that move a timeline, and `PartyTimelines` in Party Application runs them in turns. `PartyPlaybackController` over HTTP and `PartySocketMessages` behind the socket's `party.*` messages dispatch the same commands, so a request ID replays and a refusal carries its code alike on both. `PartyQueueController` adds, moves and removes queue items over HTTP only, in turns with request IDs of their own.

### Timeline State

A party's timeline is stored on its `party_sessions` row:

| Column | Description |
|--------|-------------|
| `current_item_id` | The queue item the timeline stands on |
| `play_state` | `playing`, `paused` or `stopped` |
| `anchor_position`, `anchor_at` | The position in the current item, in seconds, at a database instant |
| `state_deadline_kind`, `state_deadline_at` | A pending wait for players to load a new item (`item_start`), countdown to the next item (`countdown`), hold for a buffering member (`hold`) or end of a party without a host (`tail_end`), and the instant it falls due |
| `deadline_at` | The earliest instant at which anything about the party falls due: the state deadline, the playing item's end, a member's lease expiry or the abandon instant |
| `revision` | Counts the changes members have seen |
| `control_shared`, `wait_for_everyone` | The host's two settings |

The position at an instant `t` follows from the anchor:

```
position(t) = anchor_position + (t - anchor_at)   while playing
position(t) = anchor_position                     while paused or stopped
```

Every instant on the timeline comes from the database clock: `DatabasePartyClock` reads `clock_timestamp()` through `PartyClockPortInterface`, so web workers and console processes agree on anchors, deadlines and leases whatever their own clocks say. Each member's `party_participants` row holds their member state (`following`, `stepped_out` or `away`), their following device, their presence lease, and what that device last reported: sync health, position, drift, whether it has loaded the current item, and whether the member's hold on that item is spent.

### Turns

Every change to a timeline is a turn, which `PartyTimelines::take()` runs in one transaction:

1. It locks the party's row with `lockByUuid` (`FOR UPDATE`) and reads the database clock once.
2. It settles the timeline: `PartyTimeline::settle()` applies everything that fell due up to that instant in instant order, each at its own instant, so the outcome does not depend on when the turn ran.
3. It applies the turn's change at the instant: a command, a report, a join, a leave, a queue change or the host's end. A command whose request ID the party accepted before applies nothing and answers with the revision it produced, from `party_command_receipts`.
4. It settles again at the same instant, stores the next `deadline_at`, advances `revision` once when members see a change or the turn carried a command, and records the command's receipt.
5. Still inside the transaction, it dispatches `PartyItemCompleted` for each item the turn played to its end while a member followed it, so the outbox captures the completion with the item's end. Activity writes the members' party history from it when the outbox relay replays it.
6. After the commit, it dispatches `MemberLeft` for a member who left, `PartyTimelineChanged` when the revision advanced on a party that was active when the turn began, and `PartySessionEnded` when the turn ended the party.

A refused change rolls the whole turn back. Turns on one party wait for each other on its row lock, so each applies to what the one before it committed, and the last accepted command wins. After every change a turn applies, the standing rules hold: the host role passes from a host who left or is away, an item starts once every following member has loaded it, a hold ends once nobody holds it, and a party without live members ends.

Once a party's `deadline_at` has passed, the [party room reconciler](#party-room-reconciler) takes a turn on it at its next tick; a turn that comes first applies what fell due itself. Reading the party is a turn, because `GET /api/party/sessions/{publicId}` and the `party.state` sent after a `party.join` dispatch `SettlePartyCommand`, a turn without a change. The party's and the room's link previews read it without a turn: `PartyTimelines::observe()` settles it in memory and stores nothing.

### Commands

`SteerPartyCommand` carries the client's request ID and one action. Control of playback belongs to the host, and to every member while the host shares control and the party has a host.

| Action | Effect |
|--------|--------|
| `play` | Resumes a paused party, from `position` when given, and ends a hold; acts as `start` on a stopped party; seeks to `position` while playing |
| `pause` | Pauses a playing party, or one that waits for players to load or holds for a buffering member |
| `seek` | Moves the position within a current item that has not finished, keeping the play state |
| `skip` | Marks the current item skipped and cues the next queued item, or stops when none is queued |
| `start` | Ends a wait for players to load at once; in the ready check, begins that wait; on a party stopped after its item, cues the next queued item, also during the countdown. A playing or paused party stays as it is |
| `cancel_countdown` | Cancels the countdown to the next item; the party stays on the finished item |
| `set_shared_control`, `set_wait_for_everyone` | Turns the setting on or off, as `enabled` says (host only) |
| `step_out`, `return` | The sender stops following the party, or follows its live position again; sent as `party.step` and `party.return`, or to their own routes |

A play, pause or seek from a member without control steps that member out, and the party plays on. Skip, start and cancel countdown from a member without control, and a setting from anyone but the host, are refused with `403`, which the socket sends as `Party operation refused`. A command to an ended party gets `409` with `party_ended`.

### Deadlines and Presence

- **Item start.** A cued item gives the players of following members up to 10 s to report it loaded (`item_start`). It plays once every following member has loaded it, or when the 10 s run out. A new party stands in its ready check, stopped on its first item without a state deadline, until a member with control sends `start` or `play`.
- **Item end and countdown.** A playing item ends at its catalogue length, which `CatalogPartyMediaDurations` reads through Catalog's contracts; an item without one ends when a following member's player reports `ended`. When another item is queued, a countdown of 10 s in a watch party or 3 s in a jam (`countdown`) then cues it, passing over items whose media is gone.
- **Hold.** While `wait_for_everyone` is on, a following member who has not spent their hold on the current item and whose player reports `buffering` on it pauses a playing party for up to 30 s (`hold`), unless a state deadline other than the tail is pending. The hold ends once no following member with an unspent hold still buffers, or when the setting is turned off. When the 30 s run out, the members still buffering spend their hold on this item, are recorded as catching up, and the party plays on.
- **Presence.** Joining, choosing a following device, and every report from that device extend the member's lease to 60 s from that instant. A member whose lease runs out is away: the party neither waits for their player to load nor holds for it, until their following device reports again or a `party.join` names a device.
- **Host succession.** When the host has left or is away, the earliest-joined member who is present, with a live lease, and who may host (`party.may_host`) takes the role. An away host keeps it while no present member may host. When the host has left, or the host's account is gone, and no present member may host, the party has no host and nobody has control: a party that plays or holds its item plays it out (`tail_end`, at the item's end) and then ends, and any other party ends at once.
- **Abandonment.** A party ends 10 minutes after the latest lease of its live members ran out.

### Party Room Reconciler

`PartyRoomReconciler` in Party Infrastructure runs once a second in HTTP worker 0, on a Swoole timer it starts when the worker starts and clears when the worker stops or the server drains. It skips a tick while the server drains, and skips a tick that would overlap the one before it, with a warning. Each tick:

1. Takes the sockets of every user who is no longer a live member out of each party's room. The user gets a `party.notice` for the participation's recorded leave reason, which is `party_ended_by_administrator` for a member of a party an administrator ended; while the party is active, the sockets left in the room get the `party.member_event` leave with that reason. The room of an ended party, or of a party that no longer exists, is emptied.
2. Settles every party whose `deadline_at` has passed on the database clock with `SettlePartyCommand`.
3. Sends `party.state` to the room of every party that has not ended and whose revision is newer than the last one the reconciler sent. It keeps that revision in worker 0's memory, so after the worker starts it sends every running party's state once.

A request in an HTTP worker still sends its change at once through `LivePartyRoomListener`. The reconciler covers what a console command, such as `app:party:end` or `app:party:member:remove`, or a Messenger worker changed, where the port does nothing, and deadlines that fall due with no request: a lone member whose reports stop turns away when their lease runs out, and the party ends 10 minutes later, each at the next tick. It also delivers what the listener could not after a request's change committed. The reconciler does not know what other workers sent, so a room can hear one revision twice. A client that reconnects reads the party over HTTP, which returns its current state whatever pushes it missed.

### Reports and Clock Samples

A player reports with `party.report` or `POST /api/party/sessions/{publicId}/reports`: its `deviceId`, its sync `health` (`in_sync`, `catching_up`, `buffering`, or `no_stream` after the server refused to start its stream with `party_no_stream_free`), and optionally the `itemId` it plays (the party item's public ID), its `position`, its `drift` from the party's position (positive when ahead), and the flags `loaded` and `ended`. Only the member's following device speaks for them. `party.join` with a `deviceId` makes that device the following one, and a member without one adopts the first device that reports; a report from any other device applies nothing. A report from the following device renews the lease and records the health, position and drift, and its `loaded`, `ended` and `buffering` count only when `itemId` names the current item. Reports carry no request ID, and the answer is the party's state.

The party state gives the position as `anchorPosition` at `anchorAt`, an instant on the server's clock. `party.time` and `GET /api/party/time` sample that clock: `serverTime` is the database instant in UTC with milliseconds, the format of `anchorAt`, and the socket echoes a numeric `clientTime`, for the client to measure its offset from the server clock. The party state also carries `currentPosition`, the position at its own `serverTime`.

### A Seek, Step by Step

1. A member with control sends `party.command` with `action: "seek"`, a `position` and a new `requestId`.
2. `WebSocketController` has `PartySocketInterface::validate()` check the payload, resolves the party through the member-scoped lookup, and hands the message to `PartySocketMessages`, which dispatches `SteerPartyCommand`.
3. `SteerPartyHandler` takes a turn: it locks the party's row, reads the database clock and settles, and `PartyTimeline::steer()` anchors the timeline at the position and the turn's instant, keeping its play state.
4. Closing the turn advances `revision`, records the request ID's receipt, stores the next `deadline_at`, and commits.
5. `PartyTimelineChanged` reaches `LivePartyRoomListener`, and every socket in the party's room receives `party.state` with the party at the new revision.
6. The sender receives its answer, `party.state` with the party, the `requestId` and the `revision`. The same seek sent again with that `requestId` changes nothing and answers with the same revision.

A member without control who sends this seek steps out instead. The timeline stays where it was, the member's state becomes `stepped_out`, and the room still receives `party.state`, because the turn carried a command.

## Authentication

The browser WebSocket API cannot set an Authorization or DPoP header on an
upgrade. The client first calls `POST /api/ws/tickets` through its authenticated,
DPoP-aware HTTP client. A delegated token needs the `live` scope for it. The response
contains `data.ticket` and `data.expiresAt` and is marked `Cache-Control: no-store`. The ticket authorizes one connection for
at most thirty seconds, bounded by the authorizing token's expiry.

The client opens `/api/ws?ticket=<ticket>` on the API origin. Every reconnect needs
a fresh ticket. Logout, unmount and replacement cancel pending issuance so a late
response cannot open a socket. The embedded player takes a host-provided
`getWebSocketTicket` callback; its existing party message vocabulary still differs
from this server protocol and remains unqualified.

### WsTicketAuthenticator

Swoole's upgrade handler checks GET `/api/ws`, WebSocket framing, an exact allowed
Origin and a single canonical ticket query before calling `WsTicketAuthenticator`.
The adapter calls the Auth ticket-redemption port. Redis atomically checks the
Origin/path binding and consumes the ticket; a fresh database query checks token
ownership, DPoP binding, expiry, revocation and enabled-user state, and, for a guest
account, that its expiry has not passed. Issuance runs the same query. Successful
redemption returns the user UUID, the access-token ID and the token's scope limit,
which is null for a first-party token, to the connection registry and the controller.

The Origin allowlist defaults to the serialized origin of `APP_URL`; an explicit
empty list denies all upgrades. Ticket issuance uses the same policy. Missing or
foreign Origins, raw OAuth query tokens, duplicate parameters and reused tickets
are rejected. Unavailable ticket storage or authorization state returns 503 with
Retry-After. A stolen unused ticket can still race its intended client; tickets do
not provide proof possession for later messages.

---

*See [Shared Kernel](shared-kernel.md) for Redis connection management and Swoole async primitives. See [Architecture](overview.md) for the bounded context overview.*
