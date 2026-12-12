# Party

The Party context implements synchronized watch-party playback. A user creates a party session and becomes its host, the host invites the users who may join, and the members watch media together on a timeline the server holds, with WebSocket-based real-time state broadcasting. Only its members see a party. Every route and WebSocket message that names a party answers any other signed-in user as it answers for a party that does not exist, except that an invited user can join.

## Domain Models

| Model | Type | Purpose |
|-------|------|---------|
| `SyncedPartySession` | Aggregate Root | Party session with its kind, host, settings and timeline: current item, play state, anchor, deadlines and revision |
| `PartyParticipant` | Model | A user's participation in a party session, kept after it ends; holds the member's state, following device, presence lease and latest sync report |
| `PartyItem` | Model | A video or song in a party's queue, with the member who added it; queued until the timeline plays or skips it, and unavailable once its media is deleted |
| `PartyInvitation` | Model | The host's standing permission for one user to join one party session |
| `PartyBar` | Model | Keeps one user from joining or asking to join one party after a decline or a removal; no handler imposes one yet |
| `PartyJoinRequest` | Model | A pending request to join from a user without an invitation; no handler creates one yet |
| `MemberRole` | Value Object (enum) | Role within a party (`Host`, `Member`) |
| `MemberState` | Value Object (enum) | How a live participant relates to the timeline (`Following`, `SteppedOut`, `Away`) |
| `DeadlineKind` | Value Object (enum) | What the pending state deadline ends (`ItemStart`, `Countdown`, `Hold`, `TailEnd`) |
| `PartyAction` | Value Object (enum) | Timeline command (`Play`, `Pause`, `Seek`, `Skip`, `Start`, `CancelCountdown`, `SetSharedControl`, `SetWaitForEveryone`, `StepOut`, `Return`) |
| `PlaybackState` | Value Object (enum) | Current playback state (`Stopped`, `Playing`, `Paused`) |
| `SyncHealth` | Value Object (enum) | What a member's following device last reported (`InSync`, `CatchingUp`, `Buffering`) |
| `PartyNotice` | Value Object (enum) | What a `party.notice` tells a user whose participation ended (`Removed`, `RemovedByAdministrator`, `AccessEnded`, `PartyEnded`), by the participation's leave reason |
| `PartyTimeline` | Domain Service | The rules that move a party's timeline during one turn: what falls due, commands, reports, joins, leaves and the end |

`SyncedPartySession` and `PartyParticipant` keep their fields in the state objects `SyncedPartySessionState` and `PartyParticipantState`, which each model's private constructor, factory (`create()` or `join()`) and `reconstitute()` share, as the project's aggregate root convention requires. `PartyItem`, `PartyInvitation`, `PartyBar` and `PartyJoinRequest` follow the same convention with their own state objects; their factories are `queue()`, `issue()`, `impose()` and `ask()`, and an invitation never changes after it is issued. Each of the six models has its own repository, and the other five refer to the party.

## Domain Events

| Event | Purpose |
|-------|---------|
| `PartySessionCreated` | Emitted when a new party is created |
| `MemberJoined` | Emitted when a user joins a party |
| `MemberLeft` | Emitted when a member's participation ends: the member left, or the host revoked their invitation |
| `PartySessionEnded` | Emitted when a party is closed |
| `PartyTimelineChanged` | Emitted after a turn on an active party that changed what members see or carried a command; carries the new revision, the play state, the position at the turn's instant, the anchor position and that instant |
| `PartyItemCompleted` | Emitted when a turn plays the current item to its end while at least one member follows it; carries the item's video or song, the users following it then and the instant it ended. Activity writes [party history](#party-history) from it |

Invitations raise no events of their own.

## Commands and Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `CreatePartySessionCommand` | `CreatePartySessionHandler` | Create a watch party or a jam whose queue starts with an item, or with the creator's current playback; its creator becomes the host, with a participation and an invitation |
| `AddPartyItemCommand` | `AddPartyItemHandler` | Add a video, episode, song or album that the member can see to the end of the queue. A request ID makes it idempotent |
| `MovePartyItemCommand` | `MovePartyItemHandler` | Move a waiting item to another place among the waiting items (host only). A request ID makes it idempotent |
| `RemovePartyItemCommand` | `RemovePartyItemHandler` | Delete a waiting item from the queue (host only). A request ID makes it idempotent |
| `InvitePartyMemberCommand` | `InvitePartyMemberHandler` | Invite a user to a party (host only); inviting an invited user changes nothing |
| `RevokePartyInvitationCommand` | `RevokePartyInvitationHandler` | Delete a user's invitation and, when they are a member, end their participation as a removal (host only) |
| `JoinPartySessionCommand` | `JoinPartySessionHandler` | Add an invited user to an existing party as a member, or reconnect a returning member, which a full party still admits; an optional device ID becomes the member's following device |
| `LeavePartySessionCommand` | `LeavePartySessionHandler` | Take a member out of a party; the timeline's rules then pass the host role on or end the party |
| `SteerPartyCommand` | `SteerPartyHandler` | Apply a member's command to the party timeline: play, pause, seek, skip, start, cancel the countdown, change a setting, step out or return. A request ID makes it idempotent |
| `ReportPartyPlaybackCommand` | `ReportPartyPlaybackHandler` | Apply a sync report from a member's player |
| `SettlePartyCommand` | `SettlePartyHandler` | Apply everything due on the timeline and answer the party as it then stands; the party read, the `party.state` sent after a join and the party room reconciler use it |
| `TransferHostCommand` | `TransferHostHandler` | Transfer the host role to another member |
| `EndPartySessionCommand` | `EndPartySessionHandler` | Close and end a party session |

The join, leave, end, steer, report, settle, add, move and remove handlers each take one turn on the party timeline through `PartyTimelines`, as [Real-Time Patterns](../architecture/real-time-patterns.md#turns) describes.

### Membership Changes

Changes to a party's members, invitations and host are serialized on the party's row. `JoinPartySessionHandler`, `LeavePartySessionHandler`, `TransferHostHandler`, `InvitePartyMemberHandler` and `RevokePartyInvitationHandler` each run in `TransactionPortInterface::run` and begin with `PartySessionPortInterface::lockByUuid`. That call locks the `party_sessions` row with `FOR UPDATE` and returns the session as it is stored then, overwriting a copy the unit of work loaded before the lock. Two changes to one party therefore take turns, and the second decides on the host, the participations and the invitations that the first committed. `CreatePartySessionHandler` writes the session, its items, the host's participation and the host's invitation in one transaction without the lock: no other change can reach a party that is not committed yet.

No change deletes a participation. A leave or a revoke ends it by setting `left_at` and `left_reason` (`left` or `removed`), and the row stays as the record that the user took part. A user is a member while their participation is live, or after it ended only because the party ended (`PartyParticipant::isMember()`); the member-scoped reads, `PartyMemberPortInterface::isMember()` and `WebSocketIdentityLookupInterface::partyIdForMember()`, apply the same rule.

Party events leave the handler after the transaction commits, except `PartyItemCompleted`, which the turn dispatches inside its transaction so that the outbox captures it with the item's end. `MemberLeft` is dispatched only when a leave or a revoke ended a member's participation, and before `PartySessionEnded` when a leave also ends the party. `LivePartyRoomListener` sends a removed member a `party.notice` and takes the member's sockets out of the party's room on `MemberLeft`; run inside the transaction, it would act before the participation's end is visible, and a socket joining meanwhile would stay in the room.

Two guarantees rest on this order. While the party has a host, the host is a member: concurrent leaves, a transfer and a revoke cannot leave the host role with a user who is no longer a member. Once a revoke has answered, the revoked user is no longer a member and has no socket in the party's room, even when a join ran beside it. The WebSocket controller completes the second: after a socket enters the room on `party.join`, it reads the membership again and takes the socket out when the user is no longer a member ([Rooms](../architecture/real-time-patterns.md#rooms)).

### Party History

Party playback reaches a member's history only through `PartyItemCompleted`. When `PartyTimeline` ends an item at its length, on a following member's report that its media ended, or at the end of a party without a host, it marks the item played and records the completion with the members following at that instant: live, neither stepped out nor away. An item that is skipped, or that the party ends before it ends, records nothing.

The outbox relay hands the event to `PartyHistoryListener` in Activity Infrastructure, one of the durable listeners of [Durable Event Replay](../development/cqrs-and-messaging.md#durable-event-replay). Its `RecordPartyHistoryHandler` skips each member whose `party.count_in_history` setting is off. For a video, it marks watched, at the item's end, the episodes or movie that the video plays in the member's own libraries, and clears their resume positions, as a mark set by hand does. For a song in one of the member's own libraries, it records a play. The history commits in the replay's transaction together with the event's receipt, so a completion the relay delivers again writes nothing twice.

Party tabs post no viewing progress and no plays. A report that arrives anyway, for the current item of a party its sender takes part in, is dropped: `RecordVideoProgressHandler` answers `recorded: false`, and `POST /api/activity/play` answers `204` without recording the song. A party therefore never records a resume position.

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `SyncedPartySessionRepositoryInterface` | Domain repository contract for `SyncedPartySession` persistence and queries | `SyncedPartySessionRepository` |
| `PartyParticipantRepositoryInterface` | Domain repository contract for `PartyParticipant` persistence and queries | `PartyParticipantRepository` |
| `PartyInvitationRepositoryInterface` | Domain repository contract for `PartyInvitation` persistence and queries | `PartyInvitationRepository` |
| `PartySessionPortInterface` | Session lifecycle operations (create, end, query) and the row lock that serializes membership changes and timeline turns (`lockByUuid`) | `PartySessionService` |
| `PartyMemberPortInterface` | Member operations (join, leave, role transfer) | `PartyMemberService` |
| `PartyInvitationPortInterface` | Invitation operations (invite, revoke, check, list by session) | `PartyInvitationService` |
| `PartyMediaPortInterface` | Resolves a video, episode, song or album to the media a member can see in their own libraries, and finds the episodes that follow an episode | `CatalogPartyMedia` |
| `PartyPublicIdentityPortInterface` | Resolves public and internal identifiers for party sessions, members, invitations and users, and builds the party's view, with its queue when the whole party is read, at the database instant it was read at | `PartyPublicIdentity` |
| `PartyClockPortInterface` | The database clock (`clock_timestamp()`) that every timeline instant is read from | `DatabasePartyClock` |
| `PartyCommandReceiptPortInterface` | The request IDs of accepted commands, each with the revision it produced | `PartyCommandReceipts` |
| `PartyMediaDurationPortInterface` | The catalogue length of an item's media, which ends the item on the timeline | `CatalogPartyMediaDurations` |
| `WatchMembershipPortInterface` | Whether a user takes live part in an active party whose current item is a given video or song; Activity and Session use it to drop the user's own reports about that item | `WatchMembershipLookup` |

## API Endpoints

REST endpoints use `/api/party/sessions`, apart from the clock sample `GET /api/party/time`. Every session route parameter is `{publicId}` (a 21-character `PublicId`), and `PartySessionResource` exposes `publicId` rather than internal UUIDs.

Parties are invite-only. The session list returns only the active parties the caller hosts or has joined. A user joins a party as an existing member or with an invitation from its host; the public ID alone admits no one. Every other route that names a session answers `404` unless the caller has a member row in it, which the host holds from creation; an unauthenticated request gets `401`. [Answers by Caller](#answers-by-caller) gives each route's answer.

### Party Sessions

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/sessions/` | `PartySessionController` | List the caller's active parties |
| POST | `/api/party/sessions/` | `PartySessionController` | Start a party from an item or from the caller's current playback, and answer with the whole party |
| GET | `/api/party/sessions/{publicId}` | `PartySessionController` | Get a party session, its timeline and its members, after applying what fell due on the timeline (host and members only) |
| DELETE | `/api/party/sessions/{publicId}` | `PartySessionController` | End a party session (host only) |

### Party Members

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| POST | `/api/party/sessions/{publicId}/join` | `PartySessionController` | Join a party (members and invited users only) |
| POST | `/api/party/sessions/{publicId}/leave` | `PartySessionController` | Leave a party |
| GET | `/api/party/sessions/{publicId}/members/` | `PartyMemberController` | List party members (host and members only) |
| PATCH | `/api/party/sessions/{publicId}/members/me` | `PartyMemberController` | Update the current member's playback preferences |
| POST | `/api/party/sessions/{publicId}/members/transfer-host` | `PartyMemberController` | Transfer the host role (host only) |

### Party Invitations

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/sessions/{publicId}/invitations/` | `PartyInvitationController` | List the party's invitations, oldest first (host only) |
| PUT | `/api/party/sessions/{publicId}/invitations/{userPublicId}` | `PartyInvitationController` | Invite a user (host only) |
| DELETE | `/api/party/sessions/{publicId}/invitations/{userPublicId}` | `PartyInvitationController` | Revoke a user's invitation and remove them from the party (host only) |

An invitation is the host's permission for one user, named by public ID, to join the party. `PartyInvitationResource` gives it as `userId`, the invited user's public ID, and `invitedAt`. Invite and revoke answer `204` and are idempotent: inviting an invited user keeps the first invitation and its time, and revoking a known user answers `204` whether or not an invitation existed.

Only the party's current host manages its invitations. They belong to the party, not to the host who issued them: after the host role moves, the new host manages every one, including the invitation of the party's creator. The invite and revoke handlers resolve `{userPublicId}` only after they know the caller is the host, so only the host can learn from these routes which users exist.

An invitation lasts until the host revokes it or until its party or its user is deleted, which removes the row by cascade. Joining and leaving do not consume it, so an invited user who leaves can join again. The creator holds an invitation from the party's creation and can likewise return after handing the host role to another member and leaving. Ending a party changes no membership and no invitation: its members still read and leave it, and its invitation routes keep working.

A revoke deletes the user's invitation and, when the user is a member, ends their participation with the reason `removed`. `RevokePartyInvitationHandler` then dispatches `MemberLeft`, on which the user's sockets leave the party's room and the remaining members receive a `party.member_event` leave.

The context leaves four things out:

- No route shows a user the invitations they hold, and an invited user cannot read a party before joining it. The host passes the party's public ID to the invited users outside Baander.
- A revoked socket gets no message of its own. It stops receiving the party's broadcasts, as the socket of a member who left over HTTP does.
- An invitation is not checked against library access, and neither is a join. Streams are authorized for each viewer by `AuthorizedPlayback` in the Transcode context, so an invitation gives no access to the party's video.
- Invitations per party are not capped. `maxMembers`, at most 50, bounds who is present.

### Starting a Party and its Queue

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| POST | `/api/party/sessions/{publicId}/queue` | `PartyQueueController` | Add a video, episode, song or album to the end of the queue |
| POST | `/api/party/sessions/{publicId}/queue/{itemId}/move` | `PartyQueueController` | Move a waiting item to `index` among the waiting items (host only) |
| POST | `/api/party/sessions/{publicId}/queue/{itemId}/remove` | `PartyQueueController` | Delete a waiting item from the queue (host only) |

A create names the party's `kind`, `watch_party` or `jam`, and either an `item` or the caller's current `playback`: the item it plays, the `position` in it and the `queue` after it. A watch party plays videos and episodes, a jam songs and albums; any other item answers `422`. An item names its `type` (`video`, `episode`, `song` or `album`) and its public `id`, and an episode can name the file to play as `videoId`. An album stands for its songs in disc and track order.

Every item passes the library check of the member who adds it, through `PartyMediaPortInterface`, which reads the catalogue under that member's library scope with Catalog's `PlayableMediaReadInterface`. An item the member cannot see answers `404`, as a missing one does. At creation, that member is the host: a first item they cannot see answers `404`, and what they cannot see of their current queue stays out of the party. A party started from an episode, without a queue of its own, also queues the series' following episodes once, at creation, including those the host has already watched: `CatalogPartyMedia` reads them in series order under the host's scope through Catalog's `MemberViewingReadInterface::followingEpisodes`, which leaves out an episode that the file before it already plays. A party started from the current playback plays its item at once from `position`, with no ready check. A party started from an item cues it and waits for a start.

A queue holds at most 500 items, counting those that played and were skipped. A create keeps the first 500, and an add past the limit answers `409` with `party_queue_full`. Each item keeps the title, the artist or series, an artwork reference and the adder's name from the moment it joined the queue, so the queue still shows an item whose media is gone.

Every member who takes part adds to the queue. Only the host moves and removes items, and only waiting items: the current item answers `409`, and so does one that played or was skipped. The host skips the current item with the `skip` playback command. A move keeps the places the waiting items hold between them and puts the item at `index`, or last for an index past the last. A removed item is deleted. The queue routes carry a `requestId`, and like the playback commands they answer with `requestId`, the `revision` the command produced and the `party`. The same request ID sent again changes nothing and answers with the same revision. `PartySessionResource` gives every item of the queue as `queue` when the whole party is read: from a create, a read, a command or a `party.state`, but not in the session list.

### Playback

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| POST | `/api/party/sessions/{publicId}/commands` | `PartyPlaybackController` | Steer the party timeline: play, pause, seek, skip, start, cancel the countdown or change a setting |
| POST | `/api/party/sessions/{publicId}/step-out` | `PartyPlaybackController` | Step the caller out of the party timeline |
| POST | `/api/party/sessions/{publicId}/return` | `PartyPlaybackController` | Return the caller to the party's live position |
| POST | `/api/party/sessions/{publicId}/reports` | `PartyPlaybackController` | Report how the caller's player follows the party |
| GET | `/api/party/time` | `PartyPlaybackController` | Sample the party clock |

These routes take the same commands as the socket's `party.command`, `party.step`, `party.return`, `party.report` and `party.time` ([Real-Time Patterns](../architecture/real-time-patterns.md#party-sync-protocol)). A command, a step out and a return carry a client-chosen `requestId` and answer with `requestId`, the `revision` the command produced and the `party`; the same request ID sent again changes nothing and answers with the same revision. A report answers with the party.

### Answers by Caller

The table gives the answer of each route that names a session, by caller. Paths are relative to `/api/party/sessions`, and a caller who is not signed in gets `401` from every route.

| Route | Signed-in non-member | Member, not host | Host |
|-------|----------------------|------------------|------|
| `GET /{publicId}`, `GET /{publicId}/members/`, `PATCH /{publicId}/members/me` | `404` | `200` | `200` |
| `POST /{publicId}/join` | Uninvited: `404`. Invited: `200`, or `409` when the party is ended or full | `200`, or `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/leave` | `404`, and no broadcast | `200` | `200` |
| `POST /{publicId}/commands` | `404` | `200`; without control, a play, pause or seek steps the caller out, and skip, start and cancel countdown answer `403`; a setting answers `403`; `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/step-out`, `POST /{publicId}/return`, `POST /{publicId}/reports` | `404` | `200`, or `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/queue` | `404` | `200`; `404` for media the caller cannot see; `422` for media of another kind; `409` when the party is ended, parties are switched off or the queue is full | As for a member |
| `POST /{publicId}/queue/{itemId}/move`, `POST /{publicId}/queue/{itemId}/remove` | `404` | `403` | `200`; `404` for an item the queue does not hold; `409` for an item that is not waiting or when the party is ended |
| `DELETE /{publicId}` | `404` | `403` | `200` |
| `POST /{publicId}/members/transfer-host` | `404` | `403` | `200`; `404` `User not found.` for an unknown user; `422` for a target who is not a member or is the host themself |
| `PUT`, `DELETE /{publicId}/invitations/{userPublicId}` | `404` | `403` | `204`; `404` `User not found.` for an unknown user; `422` when the host names themself |
| `GET /{publicId}/invitations/` | `404` | `403` | `200` |

A member who is not the host has control of playback while the host shares control. `GET /api/party/time` names no session and answers `200` to every signed-in user.

Every `404` in the non-member column is the response a missing party gets, with the body `{"error":{"message":"Resource not found.","code":404}}`, and the request changes and broadcasts nothing. Neither the status nor the body lets a non-member tell a party they are not invited to from one that does not exist, whether that party is active, ended or full. The host's `404` for an unknown user is a different answer: it carries `User not found.`, and only the host can reach it.

A non-member takes the missing-party path by construction. Every route except join resolves the party and requires the caller's member row first, through `PartyMembershipTrait::belongsTo` or, in `PATCH /{publicId}/members/me`, by reading that row, and answers a caller without one with `notFound()` before it dispatches a command. A member who has left is such a caller, so a second leave answers `404`. Join cannot decide in front of the dispatch, because its decision needs the row lock of [Membership Changes](#membership-changes). `JoinPartySessionHandler` decides under the lock and refuses a user who holds neither a member row nor an invitation with `PartyNotFoundException`. That exception's message, `Resource not found.`, is not translated, so `ExceptionSubscriber` renders the body `notFound()` returns in every language.

Refusals use the shared outcome exceptions: `NotFoundException` for `404`, `ConflictException` for `409`, `InvalidInputException` for `422`, and Symfony's `AccessDeniedException` for `403`. No party route answers a refusal with `500`. A member returning to a full party is let in; an invited user who is not yet a member gets `409` from it. `PartyTimelines` turns the timeline's own refusals into these: an ended party into `PartyRefusedException` with `party_ended`, a caller who no longer takes part into `PartyNotFoundException`, and a command that needs control or the host role into `AccessDeniedException`.

A refusal by a party rule is a `PartyRefusedException`, a `ConflictException` whose `details.reason` holds a stable code from the `PartyRefusal` enum: `party_ended`, `party_full`, `parties_switched_off`, `party_concurrent_limit`, `party_may_not_host` and `party_queue_full` today, while no handler refuses with `party_join_declined`, `party_removed_by_host`, `party_removed_by_administrator` or `party_no_stream_free` yet. A `party.*` WebSocket message that such a rule refuses is answered with an `error` message whose `reason` carries the same code.

### WebSocket

| Path | Controller | Purpose |
|------|------------|---------|
| `GET /api/ws` | `WebSocketController` (Shared) | The application WebSocket, which carries the `party.*` messages |

A member or invited user requests a single-use ticket from `POST /api/ws/tickets`, upgrades at `/api/ws`, then sends `party.join` with the session's public ID as `sessionId` to enter the party's room, and optionally a `deviceId` that becomes their following device. `party.join` applies the join rule of the HTTP route and answers with `party.joined`, then `party.state` with the party as the HTTP read returns it. Every other `party.*` message that names a party answers a user without a member row as it answers for a party that does not exist; [Rooms](../architecture/real-time-patterns.md#rooms) and the message table after it give the error texts. `party.command`, `party.step`, `party.return` and `party.report` run the commands of the playback routes and answer with `party.state`. The room receives `party.member_event` when a member joins with `party.join`, leaves or is revoked, and `party.state` with the party and its revision after each turn on the timeline that changes what members see or carries a command. Every socket of a user whose participation ended for a reason other than their own leave or a deleted account gets a `party.notice` naming the reason before the sockets leave the room. When the party ends, that is `party_ended`, sent to every member the end took out. `PartyRoomReconciler` sends what a console process changed and settles deadlines that fall due with no request. See [Real-Time Patterns](../architecture/real-time-patterns.md#party-sync-protocol) for the protocol.

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Shared | Uses `Uuid`, `PublicId`, `TransactionPortInterface`, and `LivePartyRoomsPortInterface`; `PartySocketMessages` implements Shared's `PartySocketInterface` |
| Depends on | Catalog | `CatalogPartyMedia` resolves what members queue through Catalog's `PlayableMediaReadInterface` and the following episodes through `MemberViewingReadInterface`; `PartyPublicIdentity` reads the public IDs of the queue's videos and songs from Catalog's `videos` and `songs` tables with SQL; `CatalogPartyMediaDurations` reads video and song lengths through Catalog's `VideoPortInterface` and `SongLookupInterface` |
| Depends on | Library | `CatalogPartyMedia` reads each member's library scope through `LibraryReadScopeProviderInterface` |
| Depends on | Auth | User identification and authentication |

## Infrastructure

### Doctrine Entities

| Entity | Purpose |
|--------|---------|
| `SyncedPartySessionEntity` | Party session persistence |
| `PartyParticipantEntity` | Party participant persistence (`party_participants`) |
| `PartyItemEntity` | Queue item persistence (`party_items`): one row per item, with a public ID, a reference to its video or its song, which is NULL once the media is deleted, and the title, subtitle, artwork reference and adder's name it showed when it was added |
| `PartyBarEntity` | Bar persistence (`party_bars`): at most one row per user and party |
| `PartyJoinRequestEntity` | Join request persistence (`party_join_requests`): at most one pending row per user and party |
| `PartyInvitationEntity` | Party invitation persistence (`party_invitations`): one row per invited user and session, inserted and deleted but never updated |
| `PartyEventEntity` | Audit log of party events |
| `PartyCommandReceiptEntity` | Command receipts (`party_command_receipts`): one row per accepted command and party, with the revision it produced |

### Services

| Service | Purpose |
|---------|---------|
| `PartySessionService` | Session lifecycle management |
| `PartyMemberService` | Member management |
| `PartyInvitationService` | Invitation management |
| `CatalogPartyMedia` | Resolves queued media under the adding member's library scope and reads the episodes that follow an episode; implements `PartyMediaPortInterface` |
| `PartyPublicIdentity` | Translates between internal `Uuid` values and 21-character `PublicId` values |
| `LivePartyRoomListener` | On `MemberLeft`, sends a removed member a `party.notice` and takes members who left or were revoked out of live WebSocket party rooms; on `PartySessionEnded`, sends `party_ended` to the members the end took out and closes the room; on `PartyTimelineChanged`, sends `party.state` to the room |
| `PartyRoomReconciler` | Runs once a second in HTTP worker 0: takes users who are no longer live members out of party rooms with the notice for their leave reason, settles parties whose `deadline_at` has passed, and sends `party.state` for each revision newer than the last it sent. See [Party Room Reconciler](../architecture/real-time-patterns.md#party-room-reconciler) |

### WebSocket

The shared `WebSocketController` dispatches the join and leave commands for `party.join` and `party.leave` and broadcasts member joins to the party's room. It hands `party.command`, `party.step`, `party.return` and `party.report` to `PartySocketMessages` in Party Interface, which runs them through the same commands as `PartyPlaybackController`, and answers `party.time` from the party clock. `SwooleLivePartyRooms`, called by `LivePartyRoomListener` and `PartyRoomReconciler`, broadcasts leaves and the party's `party.state`, and sends `party.notice` to a user's sockets.
