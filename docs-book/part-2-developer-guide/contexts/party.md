# Party

The Party context implements synchronized party playback: a watch party plays videos, and a jam plays songs. A user creates a party session and becomes its host, the host invites the users who may join, and the members watch media together on a timeline the server holds, with WebSocket-based real-time state broadcasting. Only its members see a party. Any other signed-in user with the party's link reads its preview, which names the host and the party's kind, joins with an invitation and may otherwise ask to join; every other route and WebSocket message that names the party answers them as it answers for a party that does not exist. After a party ends, everyone who took part and was not removed reads its [recap](#recap-and-retention) for 30 days, and a daily purge then deletes the party.

## Domain Models

| Model | Type | Purpose |
|-------|------|---------|
| `SyncedPartySession` | Aggregate Root | Party session with its kind, host, settings and timeline: current item, play state, anchor, deadlines and revision; once it ends, the instant of its first end and whether an administrator ended it |
| `PartyParticipant` | Model | A user's participation in a party session, kept after it ends; holds the member's state, following device, presence lease and latest sync report |
| `PartyItem` | Model | A video or song in a party's queue, with the member who added it; queued until the timeline plays or skips it, and unavailable once its media is deleted |
| `PartyInvitation` | Model | The host's standing permission for one user to join one party session, `open` or `declined` by that user (`InvitationStanding`) |
| `PartyBar` | Model | Keeps one user from joining or asking to join one party after the host declined their request or removed them, or an administrator removed them. The host's invitation lifts a host's bar; an administrator's bar stays |
| `PartyJoinRequest` | Model | A request to join from a user without an invitation, pending for 15 minutes or until the party ends |
| `PartyRoom` | Aggregate Root | A standing room that its owner names and starts parties in, one at a time, under a permanent public ID; not the live WebSocket room of a party |
| `PartyKind` | Value Object (enum) | What a party plays, fixed when it starts (`WatchParty`, `Jam`) |
| `PartyItemSnapshot` | Value Object | The title, artist or series, artwork reference and adder's name an item showed when it was added |
| `ItemState` | Value Object (enum) | Where a queued item stands (`Queued`, `Played`, `Skipped`); an item whose media is gone is unavailable in any of them |
| `MediaKind` | Value Object (enum) | What an item refers to (`Video`, `Song`), known after the media is deleted |
| `LeaveReason` | Value Object (enum) | Why a participation ended (`Left`, `Removed`, `RemovedByAdministrator`, `AccessEnded`, `AccountDeleted`, `PartyEnded`); only a removal comes with a bar |
| `BarSource` | Value Object (enum) | Who barred a user (`DeclinedByHost`, `RemovedByHost`, `RemovedByAdministrator`) |
| `JoinRequestOutcome` | Value Object (enum) | How a pending request was settled (`Admitted`, `Declined`, `Cancelled`) |
| `MemberRole` | Value Object (enum) | Role within a party (`Host`, `Member`) |
| `MemberState` | Value Object (enum) | How a live participant relates to the timeline (`Following`, `SteppedOut`, `Away`) |
| `DeadlineKind` | Value Object (enum) | What the pending state deadline ends (`ItemStart`, `Countdown`, `Hold`, `TailEnd`) |
| `PartyAction` | Value Object (enum) | Timeline command (`Play`, `Pause`, `Seek`, `Skip`, `Start`, `CancelCountdown`, `SetSharedControl`, `SetWaitForEveryone`, `StepOut`, `Return`) |
| `PlaybackState` | Value Object (enum) | Current playback state (`Stopped`, `Playing`, `Paused`) |
| `SyncHealth` | Value Object (enum) | What a member's following device last reported (`InSync`, `CatchingUp`, `Buffering`, `NoStream`) |
| `PartyNotice` | Value Object (enum) | What a `party.notice` tells a user: why their participation ended (`Left`, `Removed`, `RemovedByAdministrator`, `AccessEnded`, `PartyEnded`, `PartyEndedByAdministrator`), by the participation's leave reason and, for the party's end, by whether the party records an administrator's end; that they joined or started a party (`Joined`), on their sockets outside its room; the host that a request to join came or was withdrawn (`JoinRequest`, `JoinRequestCancelled`); the asker that the host admitted or declined it (`Admitted`, `Declined`) |
| `PartyTimeline` | Domain Service | The rules that move a party's timeline during one turn: what falls due, commands, reports, joins, leaves and the end |

`SyncedPartySession` and `PartyParticipant` keep their fields in the state objects `SyncedPartySessionState` and `PartyParticipantState`, which each model's private constructor, factory (`create()` or `join()`) and `reconstitute()` share, as the project's aggregate root convention requires. `PartyItem`, `PartyInvitation`, `PartyBar` and `PartyJoinRequest` follow the same convention with their own state objects; their factories are `queue()`, `issue()`, `impose()` and `ask()`. The only change to an issued invitation is its user's answer: `decline()` and `reopen()`. Each of the six models has its own repository, and the other five refer to the party.

## Domain Events

| Event | Purpose |
|-------|---------|
| `PartySessionCreated` | Emitted when a new party is created |
| `MemberJoined` | Emitted when a user who was not a member joins a party, and when a user starts one |
| `MemberLeft` | Emitted when a member's participation ends: the member left, or the host or an administrator removed them |
| `PartySessionEnded` | Emitted when a party is closed |
| `PartyTimelineChanged` | Emitted after a turn on an active party that changed what members see or carried a command; carries the new revision, the play state, the position at the turn's instant, the anchor position and that instant |
| `PartyItemCompleted` | Emitted when a turn plays the current item to its end while at least one member follows it; carries the item's video or song, the users following it then and the instant it ended. Activity writes [party history](#party-history) from it |
| `PartyInvitationIssued` | Emitted when the host invites a user to a running party who held no invitation or had declined it, also by admitting their request; carries the party's public ID and kind and the host's name. The Notification context turns it into a Party notification |
| `PartyJoinRequested` | Emitted when a user without an invitation asks to join |
| `PartyJoinRequestSettled` | Emitted when a pending request is withdrawn, admitted or declined |

`PartyInvitationIssued` leaves inside the invitation's transaction, so the outbox writes it with the invitation and the notification is not lost when the request ends after the commit. The two request events leave after the commit and reach only the live sockets.

## Timeline and Turns

`PartyTimeline` holds the rules that move one party's timeline, and `PartyTimelines` runs them in turns: a turn locks the party's row, reads the database clock, settles what fell due, applies its change, settles again, stores the next `deadline_at` and advances the revision when members see a change or the turn carried a command. `PartyTimelines::observe()` serves the two link previews without a turn. It reads the members, the queue and then the party as committed, without the row lock, and settles them in memory at the database clock's now. Each read is its own statement, so a turn can commit between two of them. The party is read last: an end that commits after the members were read then shows as stored, with whether an administrator ended it. Read first, the party would still be running beside members the end had taken out, and settling it in memory would end it again as a party nobody is left in. It saves nothing, keeps the revision and dispatches no event, so a preview never waits for a turn and the next turn stores what fell due. [Real-Time Patterns](../architecture/real-time-patterns.md#party-sync-protocol) gives the timeline's stored state, the steps of a turn, the commands and the reconciler. The timing values are constants:

| Constant | Value | Rule |
|----------|-------|------|
| `PartyTimeline::ITEM_START_WAIT_SECONDS` | 10 | How long a cued item waits for the players of following members to report it loaded before it plays |
| `PartyTimeline::countdownSeconds()` | 10 in a watch party, 3 in a jam | The countdown from an item's end to the next queued item |
| `PartyTimeline::HOLD_SECONDS` | 30 | The longest a buffering member holds the party while `wait_for_everyone` is on; a member spends their hold once per item |
| `PartyParticipant::LEASE_SECONDS` | 60 | How long a join, a following device or a report from it keeps a member present; after that the member is away |
| `PartyTimeline::ABANDON_AFTER_SECONDS` | 600 | How long a party lasts after the latest lease of its live members ran out |
| `PartyTimeline::QUEUE_LIMIT` | 500 | The most items a queue holds, played and skipped ones included |
| `PartyJoinRequest::LAPSE_SECONDS` | 900 | How long a request to join stays pending |
| `PartyRecaps::DAYS` | 30 | How long an ended party outside a party room keeps its recap before the purge deletes it |

A party is in its ready check while it is stopped on a queued current item with no state deadline, idle while stopped on a finished one, and holding while paused under a `hold` deadline. After every change the turn applies the standing rules in `PartyTimeline::settle()`: a party without live members ends; the host role passes from a host who left, or who is away while a present member may host, to the earliest-joined present member who may host (`PartyParticipant::canHostAt()` and `HostingEligibility`); an item starts once every following member has loaded it; a hold ends once no following member with an unspent hold still buffers, or once waiting is off; and a party without a host plays out a playing or holding item under a `tail_end` deadline and then ends, while any other party without a host ends at once.

## Commands and Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `CreatePartySessionCommand` | `CreatePartySessionHandler` | Create a watch party or a jam whose queue starts with an item, or with the creator's current playback; its creator becomes the host, with a participation and an invitation. Refused with `parties_switched_off`, `party_may_not_host`, `party_in_another_party` and, past `party.max_concurrent` running parties, `party_concurrent_limit`. With `roomId`, the party starts in the creator's [party room](#party-rooms), refused with `party_room_busy` while another party runs there |
| `AddPartyItemCommand` | `AddPartyItemHandler` | Add a video, episode, song or album that the member can see to the end of the queue; refused with `parties_switched_off` while parties are off. A request ID makes it idempotent: a request ID the party accepted before answers with its revision before the media and the setting are checked |
| `MovePartyItemCommand` | `MovePartyItemHandler` | Move a waiting item to another place among the waiting items (host only). A request ID makes it idempotent |
| `RemovePartyItemCommand` | `RemovePartyItemHandler` | Delete a waiting item from the queue (host only). A request ID makes it idempotent |
| `InvitePartyMemberCommand` | `InvitePartyMemberHandler` | Invite a user to a party (host only); inviting an invited user changes nothing, and one who declined gets a new invitation. The invitation lifts a bar the host set, admits a pending request, and is refused for a user an administrator removed, and with `party_invitations_full` for another user once the party holds 200 (`PartyGuestList::MAX_INVITATIONS`) |
| `RevokePartyInvitationCommand` | `RevokePartyInvitationHandler` | Delete a user's invitation and, when they are a member, end their participation as a removal and bar them (host only). With `unlessJoined`, refused for a member with `party_invitee_joined` |
| `DeclinePartyInvitationCommand` | `DeclinePartyInvitationHandler` | Record that an invited user declined their invitation to a running party; changes nothing for a live member and for a user without an invitation |
| `RemovePartyMemberCommand` | `RemovePartyMemberHandler` | The same removal as a revoke, by the host or, with `byAdministrator`, by an administrator, whose bar no host can lift; the console's removal names no actor user. Naming a user who is not a member withdraws their invitation and bars nobody |
| `JoinPartySessionCommand` | `JoinPartySessionHandler` | Add an invited user, or a user the party's room remembers, to an existing party as a member, or reconnect a returning member, which a full party still admits; an optional device ID becomes the member's following device. A new member counts against the smaller of the party's `maxMembers` and `party.max_members`. A user who takes live part in another party leaves it first |
| `AskToJoinPartyCommand` | `AskToJoinPartyHandler` | Record a request to join from a user without an invitation; asking again while the request is pending changes nothing. Refused for an ended party, a bar and switched-off parties |
| `CancelJoinRequestCommand` | `CancelJoinRequestHandler` | Withdraw the caller's pending request |
| `AnswerJoinRequestCommand` | `AnswerJoinRequestHandler` | Admit a pending request, which invites the asker and is refused with `party_full` while the party is full, or decline it, which bars them (host only) |
| `LeavePartySessionCommand` | `LeavePartySessionHandler` | Take a member out of a party; the timeline's rules then pass the host role on or end the party |
| `SteerPartyCommand` | `SteerPartyHandler` | Apply a member's command to the party timeline: play, pause, seek, skip, start, cancel the countdown, change a setting, step out or return. A request ID makes it idempotent |
| `ReportPartyPlaybackCommand` | `ReportPartyPlaybackHandler` | Apply a sync report from a member's player |
| `SettlePartyCommand` | `SettlePartyHandler` | Apply everything due on the timeline and answer the party as it then stands; the party read, the `party.state` sent after a join and the party room reconciler use it |
| `TransferHostCommand` | `TransferHostHandler` | Transfer the host role to another live member who is present and may host; an away member is refused, because the turn's settle would pass the role straight on |
| `EndPartySessionCommand` | `EndPartySessionHandler` | Close and end a party session, by its host or, with `byAdministrator`, by an administrator who need not take part; the console's end names no user. Ending an ended party changes nothing |
| `SavePartyRecapAsPlaylistCommand` | `SavePartyRecapAsPlaylistHandler` | Save a jam's recap as a private playlist of the caller's, through Playlist's `PlaylistCreationPortInterface`, and answer which recap items it took and which are unavailable |
| `CreatePartyRoomCommand` | `CreatePartyRoomHandler` | Open a party room for a user who may host, under a name of 1 to 100 characters; anyone else is refused with `party_may_not_host` |
| `RenamePartyRoomCommand` | `RenamePartyRoomHandler` | Rename a room (owner only) |
| `DeletePartyRoomCommand` | `DeletePartyRoomHandler` | Delete a room with its remembered invitees and its ended parties, by its owner or, with `byAdministrator`, by an administrator; a party running in it loses its room and plays on |
| `ForgetPartyRoomMemberCommand` | `ForgetPartyRoomMemberHandler` | Take a person off the room's remembered invitees (owner only); forgetting a person it does not remember changes nothing |
| `PurgeEndedPartiesCommand` | `PurgeEndedPartiesHandler` | Delete the parties outside party rooms that ended 30 or more days ago, 100 per statement, with the cancellation checkpoint before each batch. Scheduled daily, and run by `app:party:purge` |

Every handler above except the creation, the room handlers, the recap save and the purge takes one turn on the party timeline through `PartyTimelines`, as [Real-Time Patterns](../architecture/real-time-patterns.md#turns) describes.

### Membership Changes

Changes to a party's members, invitations, bars, requests and host are turns on the party, serialized on its row. Each turn runs in `TransactionPortInterface::run` and begins with `PartySessionPortInterface::lockByUuid`, which locks the `party_sessions` row with `FOR UPDATE` and returns the session as it is stored then, overwriting a copy the unit of work loaded before the lock. Two changes to one party therefore take turns, and the second decides on the host, the participations, the invitations, the bars and the requests that the first committed. A transfer, a revoke and a removal advance the revision, so the room receives the new host and member list. `CreatePartySessionHandler` writes the session, its items, the host's participation and the host's invitation in one transaction without the party lock: no other change can reach a party that is not committed yet. In that transaction, after the creator's user row and, for a start in a room, the room's row, it takes the transaction-scoped advisory lock `party_creations` (`PartySessionPortInterface::lockCreations`, `pg_advisory_xact_lock`) and only then counts the running parties against `party.max_concurrent`, so two creations for the last free place take turns and the second is refused with `party_concurrent_limit`. The lock is advisory rather than a lock on `party_sessions`, because turns on running parties write those rows and must not queue behind a creation.

User rows are locked before the party's row. A join and a creation lock the joining user's row `FOR SHARE` (`PartyUserLockPortInterface::holdForJoin`) before the party, through the `first` step of `PartyTimelines::take`; Auth's account departure holds the same row `FOR NO KEY UPDATE`, which conflicts with `FOR SHARE`, so a disable or delete either waits for the join and then ends the new participation, or commits first and the join is refused because the account is disabled or gone. The same lock refuses a guest at or past its expiry before the expired-guest sweep disables it, with the answer a disabled account gets: it compares `guest_expires_at` with `clock_timestamp()`, and a guest whose expiry is "never" stores NULL and passes. A socket opened before a guest's expiry therefore cannot join a party after it. After the party's row, a turn may lock another user's row `FOR KEY SHARE` (`holdForReference`): the invitee of an invite or admission, the target of a revoke or removal, and the asker of a request. A deletion that commits first answers `404` `User not found.` instead of a foreign key violation.

A creation in a [party room](#party-rooms) locks the room's `party_rooms` row `FOR NO KEY UPDATE` (`PartyRoomRepositoryInterface::lock`) after the creator's user row, and refuses the start with `party_room_busy` while another party of the room has not ended, so two starts in one room take turns. The lock mode lets a turn on one of the room's parties insert a `party_room_members` row, whose foreign key takes `FOR KEY SHARE` on the room, while a start waits. A room's deletion locks the room, then its parties `FOR UPDATE` in ID order, deletes the ended ones and the room; the `ON DELETE SET NULL` of `party_sessions.room_id` detaches the running party, which plays on. An account deletion deletes its user's rooms that way, once it holds them and the user's parties ([Account Departure](#account-departure)), before it takes the user out of their live party.

A user takes live part in one party at most. A join or a creation by a user who takes live part in another party is refused with `party_in_another_party`, and the partial unique index `uniq_party_participants_live` turns a concurrent second join into the same refusal (`PartyMemberService::join`).

No membership change deletes a participation; only the [purge](#recap-and-retention) deletes it, with its party. A leave, a revoke or a removal ends it by setting `left_at` and `left_reason` (`left`, `removed` or `removed_by_administrator`), and the row stays as the record that the user took part. A user is a member while their participation is live, or after it ended only because the party ended (`PartyParticipant::isMember()`); the member-scoped reads, `PartyMemberPortInterface::isMember()` and `WebSocketIdentityLookupInterface::partyIdForMember()`, apply the same rule.

Party events leave the handler after the transaction commits, except `PartyItemCompleted`, which the turn dispatches inside its transaction so that the outbox captures it with the item's end. `MemberLeft` is dispatched only when a leave, a revoke or a removal ended a member's participation, and before `PartySessionEnded` when a leave also ends the party. `LivePartyRoomListener` sends the member the `party.notice` for the leave reason and takes the member's sockets out of the party's room on `MemberLeft`; run inside the transaction, it would act before the participation's end is visible, and a socket joining meanwhile would stay in the room.

Two guarantees rest on this order. While the party has a host, the host is a member: concurrent leaves, a transfer, a revoke and a removal cannot leave the host role with a user who is no longer a member. Once a revoke has answered, the revoked user is no longer a member and has no socket in the party's room, even when a join ran beside it. The WebSocket controller completes the second: after a socket enters the room on `party.join`, it reads the membership again and takes the socket out when the user is no longer a member ([Rooms](../architecture/real-time-patterns.md#rooms)).

### Limits and the Hosting Permission

`PartySettingDefinitions` defines the party settings, in the settings group `Parties`:

| Key | Scope | Default | Read by |
|-----|-------|---------|---------|
| `party.enabled` | System | `true` | `PartyLimits::requirePartiesOn()`: while it is off, the creation, the join of a user who is not a member, the ask and the queue add refuse with `parties_switched_off` |
| `party.max_members` | System | `50`, from 2 to 50 | `PartyLimits::memberLimit()`: the join and the admission count live participations against the smaller of this and the party's `maxMembers` (`party_full`) |
| `party.max_concurrent` | System | `10`, at least 1 | `PartyLimits::concurrentLimit()`: the creation counts running parties under the `party_creations` lock (`party_concurrent_limit`) |
| `party.max_transcode_slots` | System | `4`, at least 1 | `PartyPlaybackGrantLookup::assertSlotFree()`, which Transcode's `PartyTranscodeSlots` calls (`party_no_stream_free`) |
| `party.count_in_history` | User; the user changes it | `true` | Activity's `RecordPartyHistoryHandler` ([Party History](#party-history)) |
| `party.may_host` | User; only a super admin changes it | `true` | `HostingEligibility::mayHost()` |

Each read reaches the settings store, so a change applies from the next command that reads it, and a lowered limit ends and removes nothing. `HostingEligibility` answers false for a guest account, through Auth's `GuestAccountsInterface`, whatever `party.may_host` says. The creation, `CreatePartyRoomHandler`, `PartyPeopleSearch` and `TransferHostHandler` refuse a user it rejects with `party_may_not_host`, and `PartyTimeline` passes the host role only to a user it accepts. A host who loses the permission keeps the role in the party they host.

### Account Departure

`PartyAccountDeparture` implements Shared's `AccountDepartureParticipantInterface`. When Auth deletes or disables a user, including the guest expiry sweep's disable, it takes the user out of their live party inside Auth's transaction, after Auth locked the user's row `FOR NO KEY UPDATE`, with the leave reason `account_deleted` or `access_ended`. A deletion does that in its [first transaction](auth-account-security.md#deletion-of-an-account), and the rest of this section in its last. The leave is a turn through `PartyTimelines::takeWithinTransaction()`, so the host role passes and the tail rule applies as after any leave, and no bar follows. That turn dispatches none of a turn's after-commit events, because Auth's transaction can still roll back: the [party room reconciler](../architecture/real-time-patterns.md#party-room-reconciler) delivers the leave once it commits. After a disable commits, and before it closes the user's sockets, Auth calls every implementation of Shared's `AccountDepartureFollowUpInterface`; Party's `PartyDepartureFollowUp` ends the member's party transcode playbacks ([Playback Grant and Transcode Slots](#playback-grant-and-transcode-slots)). A deletion first locks the user's party rooms in ID order, then, in one statement and in ID order, every party with a row that refers to the user (`SyncedPartySessionRepositoryInterface::lockPartiesOf`): the parties the user hosts, took part in, is invited to, barred from or asked to join, the parties holding an item the user added or an event about them, and the rooms' parties. Next it locks the rows of other contexts that the user row's `DELETE` cascades to, through every implementation of Shared's `AccountDeletionCascadeLockInterface`. Activity's `ActivityAccountDeletionLock` locks the user's plays, loves and ratings ([account security](auth-account-security.md)). Transcode's `TranscodeAccountDeletionLock` locks the runtime rows and the disc menu sessions one at a time in session ID order, a runtime row at the ID of its session, then the sessions and the jobs in ID order. The cascade alone would deadlock with two writers. A media worker locks a runtime row `FOR UPDATE` and then updates its job or session, while the cascade deletes the job and the session first and then waits for their runtime row. The user's own disc menu open locks the menu it replaces and the sessions that give way, in session ID order, and then inserts the new menu, whose foreign key takes `FOR KEY SHARE` on the user's row, which the `DELETE` holds while its cascade waits for the replaced menu. With these rows locked first, the deletion waits for either writer while it holds no row the writer needs. Auth's verification and reset token rows need no such lock: every writer of those rows locks the user's row first, so it waits for the deletion without holding any of them. These locks follow the party locks, because a transcode start locks its party first, and precede every write, because deleting the rooms' ended parties sets the party columns of transcode sessions and jobs to null. It deletes the rooms, each as its owner's deletion of it, takes the user out of their live party, and then clears `party_items.added_by` (`PartyItemRepositoryInterface::clearAdder`; the item keeps `added_by_name`) and the `host_user_id` of the parties the user still hosts (`clearHost`). The user row's `DELETE` then removes the participations, invitations, bars, requests and places on room lists by cascade, and its `ON DELETE SET NULL` actions find no party row to update. A turn on one of the locked parties waits for the deletion at the party's row, and the purge passes them over, so neither holds a row the cascades reach while it waits on the deletion. A disabled user's participation stays, ended with `access_ended`.

### Party History

Party playback reaches a member's history only through `PartyItemCompleted`. When `PartyTimeline` ends an item at its length, on a following member's report that its media ended, or at the end of a party without a host, it marks the item played and records the completion with the members following at that instant: live, neither stepped out nor away. An item that is skipped, or that the party ends before it ends, records nothing.

The outbox relay hands the event to `PartyHistoryListener` in Activity Infrastructure, one of the durable listeners of [Durable Event Replay](../development/cqrs-and-messaging.md#durable-event-replay). Its `RecordPartyHistoryHandler` skips each member whose `party.count_in_history` setting is off. For a video, it marks watched, at the item's end, the episodes or movie that the video plays in the member's own libraries, and clears their resume positions, as a mark set by hand does. For a song in one of the member's own libraries, it records a play. The history commits in the replay's transaction together with the event's receipt, so a completion the relay delivers again writes nothing twice.

Party tabs post no viewing progress and no plays. A report that arrives anyway, for the current item of a party its sender takes part in, is dropped: `RecordVideoProgressHandler` answers `recorded: false`, and `POST /api/activity/play` answers `204` without recording the song. A party therefore never records a resume position.

### Items as Members See Them

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/sessions/{publicId}/items/{itemPublicId}` | `PartyItemController` | Get an item as `PartyItemResource`: its kind, state, whether it is current, and the title, artist or series and artwork it recorded when it was added (members only) |
| GET | `/api/party/sessions/{publicId}/items/{itemPublicId}/artwork` | `PartyItemController` | Serve the item's album cover or imported video artwork (members only) |

Both routes take the member check of every member-scoped route (`PartyMembershipTrait::belongsTo`), so they serve the current item, the waiting ones and the recap after the party ends, and answer anyone else with `404`. `PartyItemDisplayLookup` reads the item's snapshot and reads no member's libraries. A song's artwork is its album's cover, found through Catalog's `PlayableMediaReadInterface::albumCoverImageId`; a video's imported artwork is an image named by an `/api/images/{publicId}/file` URL. The party serves both itself with `Cache-Control: private, no-store`, because the image routes show an image only to readers of its library; a provider's poster or still stays a URL in `artworkUrl`.

### Playback Grant and Transcode Slots

A member plays the party's current item and its waiting items from libraries they cannot see. `PartyPlaybackGrantPortInterface::grant` admits a user, a party named by public ID and a video or song when the user's participation is live, no `party_bars` row bars them, the party has not ended, and the media is the party's current item or a queued one. `PartyPlaybackGrantLookup` answers it with one SQL read. Reads and fetches consult the grant only after the caller's own library scope refuses the media, and only for a request that names a party, so a request without one costs nothing more. The grant then opens the libraries that hold the media (`videoScope`) for the reads that playback makes: source metadata, track lists, subtitles and the original file.

The Media and Transcode contexts carry the party on every request and URL that plays the item: the `party` field of the sign, session create and delivery bodies, a `party` query parameter on the track, original-file, playback-information, timeline-preview and subtitle routes, and the same parameter inside every signed URL these return. `HmacStreamAuthAdapter` signs every query parameter except `sig` and `exp`, so a client cannot add or change the party of a signed URL. A live transcode carries its party on its rows instead: a start that names a party records `party_id` and `party_item_id` on the session and the job, and `LiveDeliveryAccessAdapter` re-reads the grant from the job (`regrant`) on every segment and playlist fetch once the owner's libraries refuse the video. The completed-video and original-file routes check the grant on each request as well.

A start that names a party needs the grant whatever the caller's own access, and takes one of the party's transcode slots. `PartyTranscodeSlots` in Transcode Application counts a slot per member playback, a user and request ID, among the party's live sessions whose member and item the grant still covers (`coverage`), so the quality tiers of one automatic start share a slot and a playback of an item the party left frees its slot at once. A stream copy takes a slot as an encode does; music and direct play take none. A start past `party.max_transcode_slots` is refused with `PartyRefusedException` and `party_no_stream_free`; the member's player then reports the sync health `no_stream`, which every member reads in the party's state and which, unlike `buffering`, never holds the party. The count and the record run in the start's transaction under this lock order: the user's advisory lock, the party's advisory lock and `FOR KEY SHARE` on its `party_sessions` row, the video row, then the session, execution and job rows. The key share takes the party row before any transcode row, so a start waits behind a party turn's `FOR UPDATE` while it holds nothing that turn's item deletion clears.

`PartyPlaybackEndListener` ends the playbacks the grant no longer covers on `MemberLeft`, `PartySessionEnded` and `PartyTimelineChanged`, after their commit, through the cancel a player sends (`PartyPlaybackEndPortInterface::endUngranted`). An account departure dispatches none of these events, and its member's sessions stop counting toward the party's slots as soon as the departure commits. After a disable commits, including the guest expiry's, or the first transaction of a deletion, `PartyDepartureFollowUp` calls `PartyPlaybackEndPortInterface::endUngrantedOf`, which runs `endUngranted` separately for each party the user has a live transcode session of, so a party whose coverage or sessions cannot be read is logged and the playbacks in the user's other parties still end. Disabling a disabled account runs it again, which is how an operator retries it. It logs a failure and the disable stands; the grant check of the next fetch still refuses the playback, and idle-session expiry ends it. At the end of a deletion, the `ON DELETE CASCADE` of `transcode_sessions.user_id` and `transcode_jobs.owner_user_id` removes what is left of the member's sessions, jobs and their runtime state with the account. A worker encoding for one of those jobs finds its runtime row gone at its next poll, within about a tenth of a second of the deletion's commit, and stops its FFmpeg process.

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `SyncedPartySessionRepositoryInterface` | Domain repository contract for `SyncedPartySession` persistence and queries, an account deletion's party locks and host clearing (`lockPartiesOf`, `clearHost`), and the batch delete of ended parties (`purgeEnded`) | `SyncedPartySessionRepository` |
| `PartyParticipantRepositoryInterface` | Domain repository contract for `PartyParticipant` persistence and queries | `PartyParticipantRepository` |
| `PartyInvitationRepositoryInterface` | Domain repository contract for `PartyInvitation` persistence and queries | `PartyInvitationRepository` |
| `PartyItemRepositoryInterface` | Domain repository contract for `PartyItem` persistence, a party's queue in queue order, and clearing a deleted adder (`clearAdder`) | `PartyItemRepository` |
| `PartyBarRepositoryInterface` | Domain repository contract for `PartyBar` persistence, at most one bar per user and party | `PartyBarRepository` |
| `PartyJoinRequestRepositoryInterface` | Domain repository contract for `PartyJoinRequest` persistence, at most one request per user and party | `PartyJoinRequestRepository` |
| `PartySessionPortInterface` | Session lifecycle operations (create, end, query) and the row lock that serializes membership changes and timeline turns (`lockByUuid`) | `PartySessionService` |
| `PartyMemberPortInterface` | Member operations (join, leave, role transfer); a join that would make a second live participation is refused with `party_in_another_party` | `PartyMemberService` |
| `PartyInvitationPortInterface` | Invitation operations (invite, which answers whether the invitation is new, revoke, decline, reopen, the user's standing, count by session) | `PartyInvitationService` |
| `PartyUserLockPortInterface` | The user row locks a turn takes: `FOR SHARE` on an enabled joiner, `FOR KEY SHARE` on a user a turn refers to | `PartyUserLocks` |
| `PartyMembershipReadPortInterface` | The party's invitations with their users' names, answers and presence, its pending requests, the caller's pending invitations to live parties, and the people the caller took part in parties with, most recent first | `PartyMembershipReads` |
| `PartyMediaPortInterface` | Resolves a video, episode, song or album to the media a member can see in their own libraries, and finds the episodes that follow an episode | `CatalogPartyMedia` |
| `PartyPublicIdentityPortInterface` | Resolves public and internal identifiers for party sessions, members and users, and builds the party's view, with its queue when the whole party is read, at the database instant it was read at, and the recap's played and skipped items | `PartyPublicIdentity` |
| `PartyClockPortInterface` | The database clock (`clock_timestamp()`) that every timeline instant is read from | `DatabasePartyClock` |
| `PartyCommandReceiptPortInterface` | The request IDs of accepted commands, each with the revision it produced | `PartyCommandReceipts` |
| `PartyMediaDurationPortInterface` | The catalogue length of an item's media, which ends the item on the timeline | `CatalogPartyMediaDurations` |
| `WatchMembershipPortInterface` | Whether a user takes live part in an active party whose current item is a given video or song; Activity uses it to drop the user's own progress reports and plays of that item, and Session to refuse automatic episode advance for it | `WatchMembershipLookup` |
| `PartyPlaybackGrantPortInterface` | The playback grant of a live member for the party's current and queued items, the libraries it opens, the members and items it covers, and the slot limit check; Media, Transcode and Catalog read it | `PartyPlaybackGrantLookup` |
| `PartyItemDisplayPortInterface` | An item's recorded title, artist or series and artwork, and the artwork file the party serves | `PartyItemDisplayLookup` |
| `PartyOverviewPortInterface` | The running parties, or one party running or ended, as a super admin oversees them: host, party room, kind, current item, members, running time and the transcode slots in use, read without a lock | `PartyOverviewReads` |
| `PartyRoomRepositoryInterface` | Domain repository contract for `PartyRoom` persistence, the room's row lock (`lock`) and the room's deletion with its ended parties (`delete`) | `PartyRoomRepository` |
| `PartyRoomMemberRepositoryInterface` | The people a room remembers: remember a person, never the owner, forget one, and check one | `PartyRoomMemberRepository` |
| `PartyRoomReadPortInterface` | Rooms as their owners and super admins list them, with the owner's name and the running party, the remembered invitees, and the ended parties of a room whose recap a viewer reads | `PartyRoomReads` |

## API Endpoints

Session endpoints use `/api/party/sessions`. Party rooms use `/api/party/rooms`, the people search `/api/party/people` and the clock sample `GET /api/party/time`; the super-admin routes are under `/api/admin/parties` and `/api/admin/party-rooms`. Every session route parameter is `{publicId}` (a 21-character `PublicId`), and `PartySessionResource` exposes `publicId` rather than internal UUIDs.

Parties are invite-only. The session list returns only the active parties the caller hosts or has joined. A user joins a party as an existing member or with an invitation from its host; the public ID alone admits no one. Any signed-in user reads a party's preview and asks to join; a join that is refused answers `409` with the reason. Every other route that names a session answers `404` unless the caller has a member row in it, which the host holds from creation; an unauthenticated request gets `401`. [Answers by Caller](#answers-by-caller) gives each route's answer.

### Party Sessions

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/sessions/` | `PartySessionController` | List the caller's active parties |
| POST | `/api/party/sessions/` | `PartySessionController` | Start a party from an item or from the caller's current playback, and answer with the whole party |
| GET | `/api/party/sessions/invitations` | `PartySessionController` | List the caller's pending invitations: live parties whose invitation they have neither joined nor declined, newest first, each with its public ID, kind, host's name and invitation time |
| DELETE | `/api/party/sessions/invitations/{publicId}` | `PartySessionController` | Decline the caller's own invitation to the party (any signed-in user) |
| GET | `/api/party/sessions/{publicId}/preview` | `PartySessionController` | Read the party's link preview (any signed-in user) |
| GET | `/api/party/sessions/{publicId}` | `PartySessionController` | Get a party session, its timeline and its members, after applying what fell due on the timeline (host and members only) |
| DELETE | `/api/party/sessions/{publicId}` | `PartySessionController` | End a party session (host only) |
| GET | `/api/party/sessions/{publicId}/recap` | `PartyRecapController` | Read an ended party's recap (those who took part and were not removed, for 30 days after the end) |
| POST | `/api/party/sessions/{publicId}/recap/playlist` | `PartyRecapController` | Save a jam's recap as a playlist of the caller's |

### Party Members

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| POST | `/api/party/sessions/{publicId}/join` | `PartySessionController` | Join a party (members, invited users and the people the party's room remembers), with an optional `deviceId` |
| POST | `/api/party/sessions/{publicId}/leave` | `PartySessionController` | Leave a party |
| GET | `/api/party/sessions/{publicId}/members/` | `PartyMemberController` | List party members (host and members only) |
| PATCH | `/api/party/sessions/{publicId}/members/me` | `PartyMemberController` | Update the current member's playback preferences |
| POST | `/api/party/sessions/{publicId}/members/transfer-host` | `PartyMemberController` | Transfer the host role (host only) |
| DELETE | `/api/party/sessions/{publicId}/members/{userPublicId}` | `PartyMemberController` | Remove a member and bar them (host only) |

A member in the party read, in its `party.state` and in the member list is a `PartyMemberResource`. It carries the member's `displayName`, which `PartyPublicIdentity` reads together with the members' public IDs in one statement for the whole list, and `followDevice`, the `deviceId` of the device that plays the party for them: the one a join named, or the first to report while none followed. Only the member reads their own `followDevice`; every other member's entry has null there, so the party's `party.state` reaches each socket in the room as that socket's user reads it. Another device of the member compares the value with its own ID to tell whether it plays the party.

The preview, `PartyLinkPreviewResource`, gives the party's `publicId`, its `kind`, the host's display name as `hostDisplayName`, and the caller's `status`: the first that holds of `ended`, `member` (live), `barred`, `invited`, `requested` and `can_ask`. A person the party's room remembers is `invited`. A barred caller also gets the bar's source as `barSource` (`declined_by_host`, `removed_by_host` or `removed_by_administrator`), a caller who asked gets `requestExpiresAt`, and `recap` is true for an ended party when the caller took part, was not removed by the host or an administrator, and the party ended less than 30 days ago or belongs to a party room. `endedByAdministrator` is true for a party an administrator ended and false otherwise; it never says which administrator. The preview observes the party settled at the database clock's now, without its row lock, so a party whose end fell due shows as ended before a turn stores the end. It carries nothing else of the party: no members, no media and no IDs but the party's own.

### Requests to Join

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| POST | `/api/party/sessions/{publicId}/requests/` | `PartyJoinRequestController` | Ask to join, and answer with the caller's preview (any signed-in user) |
| DELETE | `/api/party/sessions/{publicId}/requests/me` | `PartyJoinRequestController` | Withdraw the caller's pending request |
| GET | `/api/party/sessions/{publicId}/requests/` | `PartyJoinRequestController` | List the pending requests, oldest first, each with the asker's public ID and display name, when they asked and when the request lapses (host only) |
| POST | `/api/party/sessions/{publicId}/requests/{userPublicId}/admit` | `PartyJoinRequestController` | Admit a pending request (host only) |
| POST | `/api/party/sessions/{publicId}/requests/{userPublicId}/decline` | `PartyJoinRequestController` | Decline a pending request (host only) |

A user holds at most one request per party. It lapses 15 minutes after it was made or when the party ends, and a lapsed request is deleted when a turn next reads it; the user may then ask again. Asking while a request is pending, as a member or as an invited user changes nothing. A bar refuses the ask with the bar's code, an ended party with `party_ended`, and switched-off parties with `parties_switched_off`. The host's sockets get the notice `join_request` when a user asks and `join_request_cancelled` when they withdraw; the asker's sockets get `admitted` or `declined`.

Admitting is an invitation: it is refused with `party_full` while the party is full, and the asker gets a Party notification and joins from the link. Declining deletes the request and bars the asker with `declined_by_host`. The host's invitation of an asker admits the request the same way.

### Party Rooms

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/rooms` | `PartyRoomController` | List the caller's rooms, the oldest first, as `PartyRoomResource` |
| POST | `/api/party/rooms` | `PartyRoomController` | Open a room with a `name`; `201` |
| PATCH | `/api/party/rooms/{publicId}` | `PartyRoomController` | Rename the room (owner only) |
| DELETE | `/api/party/rooms/{publicId}` | `PartyRoomController` | Delete the room (owner only); `204` |
| GET | `/api/party/rooms/{publicId}/preview` | `PartyRoomController` | Read the room's link preview (any signed-in user) |
| GET | `/api/party/rooms/{publicId}/members` | `PartyRoomController` | List the room's remembered invitees, the first remembered first (owner only) |
| DELETE | `/api/party/rooms/{publicId}/members/{userPublicId}` | `PartyRoomController` | Forget a remembered invitee (owner only); `204`, also for a person the room does not remember |
| GET | `/api/party/rooms/{publicId}/recaps` | `PartyRoomController` | List the room's ended parties whose recap the caller reads, the latest end first |

A party room is the `PartyRoom` aggregate in `party_rooms`: a name of 1 to 100 characters, an owner and a public ID that its link carries. It is not the live WebSocket room that the rest of this page calls a party's room. Only a user who may host opens a room, and a start in a room needs that permission too, so a user who lost it keeps their rooms and gets `party_may_not_host`. A start names the room as `roomId` in `POST /api/party/sessions/`; a room of another user answers `403`, an unknown one `404`, and a room with a party that has not ended `409` with `party_room_busy`, whoever hosts that party now. The party records its room in `party_sessions.room_id` for good; a room's deletion sets it to NULL. `PartySessionResource` names the room as `roomId` and `roomName`, which `PartyPublicIdentity` reads from `party_rooms` whenever it shows the party, so the party read, the session list and every `party.state` carry the room's current name; both are null for a party without a room and once the room is deleted.

`PartyGuestList` keeps the room's list in `party_room_members`. An invitation to one of the room's parties, also by admitting a request, remembers the invitee unless they own the room; a removal by the host or an administrator, and a revoke, forget them. A declined request keeps them on the list, and so does a bar: the bar still refuses them in that party, but not in the room's later ones. The join, the ask and the preview treat a remembered person as invited (`PartyGuestList::isExpected`), after the bars and before the invitation check.

The room's preview, `PartyRoomPreviewResource`, gives the room's `publicId` and `name`, the owner's display name as `ownerName`, and `status` `running` with the running party's preview as `party`, or `waiting` with null. It observes the running party the same way, so a party whose end fell due leaves the room `waiting`. Waiting offers nothing to ask to join; the caller asks a running party through its own routes.

A room's parties keep their recaps while the room exists: the recap rule drops the 30-day limit for a party with a room, and the purge leaves those parties. `GET /{publicId}/recaps` lists each as `PartyRoomPastPartyResource` with its `publicId`, `kind`, `startedAt`, `endedAt` and `endedByAdministrator`, which tells the recap whether a super admin ended the party; the party's own recap route reads its items. Deleting the room deletes its ended parties with their recaps. Deleting the owner's account deletes their rooms first, in the lock order of [Membership Changes](#membership-changes), and their running party plays on under the host succession without a room.

### People Search

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/people?q=` | `PartyPeopleController` | Find people to invite by part of their display name |

The search finds at most 10 enabled accounts that have not expired, guests included, whose display name contains the query, ignoring case. People the caller took part in parties with come first, the most recent first, then the rest by name. Each comes with their public ID as `userId` and `displayName`; the search never matches or answers email addresses and never finds the caller. A query shorter than 2 characters finds nobody. A caller who may not host gets `409` with `party_may_not_host`. Party reads the accounts through Auth's `PeopleDirectoryInterface`.

### Party Invitations

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/party/sessions/{publicId}/invitations/` | `PartyInvitationController` | List the party's invitations, oldest first (host only) |
| PUT | `/api/party/sessions/{publicId}/invitations/{userPublicId}` | `PartyInvitationController` | Invite a user (host only) |
| DELETE | `/api/party/sessions/{publicId}/invitations/{userPublicId}` | `PartyInvitationController` | Revoke a user's invitation, and remove a member from the party unless `?unlessJoined=true` spares them (host only) |

An invitation is the host's permission for one user, named by public ID, to join the party. `PartyInvitationResource` gives it as `userId`, the invited user's public ID, `displayName`, `invitedAt`, `declinedAt` and `inParty`. Invite and revoke answer `204` and are idempotent: inviting a user whose invitation is open keeps it and its time, and revoking a known user answers `204` whether or not an invitation existed.

Only the party's current host manages its invitations. They belong to the party, not to the host who issued them: after the host role moves, the new host manages every one, including the invitation of the party's creator. The invite and revoke handlers resolve `{userPublicId}` only after they know the caller is the host, so only the host can learn from these routes which users exist.

An invitation lasts until the host revokes it or removes the user, or until its party or its user is deleted, which removes the row by cascade. Joining and leaving do not consume it, so an invited user who leaves can join again. The creator holds an invitation from the party's creation and can likewise return after handing the host role to another member and leaving. Ending a party changes no membership and no invitation: its members still read and leave it, and its invitation routes keep working.

An invited user declines through `DELETE /api/party/sessions/invitations/{publicId}`, which names the party and answers `204`, or `404` for a party that does not exist. It answers `204` too when nothing changes, so the answer tells a user without an invitation nothing. A decline sets `declined_at` and leaves the invitation, so `PartyGuestList::isExpected()` still lets the user in. The user's pending list leaves the party out, and the preview's `invitation` says `declined`. `JoinPartySessionHandler` reopens the invitation. An invite after a decline renews it: the row is replaced, and `PartyInvitationIssued` tells the user as for a new one. No event and no notice tells the host of a decline; the clients sample the host's list every five seconds.

A revoke deletes the user's invitation and, when the user is a member, ends their participation with the reason `removed` and bars them with `removed_by_host`; `DELETE /{publicId}/members/{userPublicId}` does the same. A user who had not joined, or had left, keeps no bar and may ask to join. A client that offers to withdraw an invitation from a list sends `unlessJoined=true`: the list may be older than the user's join, and the revoke then answers `409` with `party_invitee_joined` instead of removing them. The removal dispatches `MemberLeft`, on which the user's sockets get the notice `removed` and leave the party's room, and the remaining members receive a `party.member_event` leave whose `reason` is `removed`, then the party's next `party.state`. An administrator's removal (`RemovePartyMemberCommand` with `byAdministrator`, dispatched by the [administration routes](#administration) and `app:party:member:remove`) ends a member's participation with `removed_by_administrator` and bars the user with that source, and, like the host's, bars nobody who is not a member; the user's notice and the remaining members' leave event carry `removed_by_administrator`, and inviting the user is then refused with `party_invitee_removed_by_administrator`.

A new invitation to a running party dispatches `PartyInvitationIssued`, which gives the invited user a Party notification. Unless the user chooses otherwise, the Party category arrives in the app and by push and not by email, and the notification stores the party's public ID in `reference_data.party_id`. The notification list returns it as `party`, so the notification's Join opens the party's link. An invited user reads their pending invitations from `GET /api/party/sessions/invitations` and the party's preview, but not the party itself before joining it.

An invitation is not checked against library access, and neither is a join. The join gives the member the party's [playback grant](#playback-grant-and-transcode-slots), so a member plays the party's items from libraries they cannot see.

A party holds at most 200 invitations. `PartyGuestList::invite()` counts them under the party's row lock and refuses another user with `party_invitations_full`. Admitting a request and renewing a declined invitation pass, so a full list never keeps out somebody who asked. The limit bounds the rows of a party, not its notifications: a host who withdraws and invites the same user again sends one each time. `maxMembers`, at most 50, and `party.max_members` bound who is present.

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

### Recap and Retention

`PartyRecaps` holds the recap rule: a user reads an ended party's recap when they hold a participation in it, whether it is live, ended with the party or ended by their own leave, that was not ended by a removal (`removed` or `removed_by_administrator`), and the party belongs to a [party room](#party-rooms) or ended less than 30 days ago on the database clock. The preview's `recap` field applies the same rule. Both recap routes settle the party first in a turn and answer anyone the rule refuses with the missing-party `404`.

`PartyRecapResource` gives the party's `publicId`, `kind` and `endedAt`, and its `items`: those the party played or skipped, in queue order, in the shape of the party's `queue`. The item the party stood on when it ended stays `queued` and is left out, as are the items still waiting. An item's `addedBy` is null once its adder's account is deleted, and `addedByName` keeps the name the item recorded.

Saving a recap answers `201` with `PartyRecapPlaylistResource`: the new playlist's `playlistId`, and the recap items' public IDs as `saved` and `unavailable`. `PlaylistCreationPortInterface::createWithSongs` dispatches Playlist's `CreatePlaylistCommand` with the songs and the saver's own library scope, so the playlist takes the songs the saver sees, each once, in recap order, under the playlist API's limits. A song that appears twice in the recap is saved once, and both of its items count as saved. A watch party's recap answers `422`, and a saver at the playlist limit gets Playlist's `409` with the reason `playlist_limit`.

`PurgeEndedPartiesCommand` is a schedulable command, seeded as the daily job **Purge ended parties** at 04:45 UTC. Its handler deletes the ended parties past the 30 days that have no room in statements of up to 100, oldest end first. Each statement selects its batch `FOR UPDATE SKIP LOCKED`, so a party a transaction holds, such as one an account deletion locked, goes on a later run. The foreign keys of `party_items`, `party_participants`, `party_invitations`, `party_bars`, `party_join_requests`, `party_events` and `party_command_receipts` cascade. It returns the line the scheduler records as the job's result and `app:party:purge` prints. A party in a party room stays until the room is deleted.

### Answers by Caller

The table gives the answer of each route that names a session, by caller. Paths are relative to `/api/party/sessions`, and a caller who is not signed in gets `401` from every route.

| Route | Signed-in non-member | Member, not host | Host |
|-------|----------------------|------------------|------|
| `GET /{publicId}`, `GET /{publicId}/members/`, `PATCH /{publicId}/members/me` | `404` | `200` | `200` |
| `GET /{publicId}/preview` | `200` | `200` | `200` |
| `GET /{publicId}/recap`, `POST /{publicId}/recap/playlist` | `404`; a user who took part and left before the end, and was not removed, gets the member's answer | `200` and `201` for an ended party within 30 days of its end, or in a party room; `404` while it runs or after the 30 days; `422` for saving a watch party's recap | As for a member |
| `POST /{publicId}/join` | Invited, or remembered by the party's room: `200`. Otherwise `409` with the first reason that holds: `party_ended`, a bar's code, `party_not_invited`, `parties_switched_off`, `party_full`, `party_in_another_party` | `200`, or `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/requests/`, `DELETE /{publicId}/requests/me` | `200` and `204`; the ask answers `409` for a bar, an ended party or switched-off parties | As for a non-member; a member's ask records nothing | As for a member |
| `GET /{publicId}/requests/` | `404` | `403` | `200`; an ended party lists none |
| `POST /{publicId}/requests/{userPublicId}/admit`, `/decline` | `404` | `403` | `204`; `404` for an unknown user or a request that is not pending; `409` when the party is ended, or for an admission while it is full |
| `DELETE /{publicId}/members/{userPublicId}` | `404` | `403` | `204`; `404` `User not found.` for an unknown user; `422` when the host names themself |
| `POST /{publicId}/leave` | `404`, and no broadcast | `200` | `200` |
| `POST /{publicId}/commands` | `404` | `200`; without control, a play, pause or seek steps the caller out, and skip, start and cancel countdown answer `403`; a setting answers `403`; `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/step-out`, `POST /{publicId}/return`, `POST /{publicId}/reports` | `404` | `200`, or `409` when the party is ended | `200`, or `409` when the party is ended |
| `POST /{publicId}/queue` | `404` | `200`; `404` for media the caller cannot see; `422` for media of another kind; `409` when the party is ended, parties are switched off or the queue is full | As for a member |
| `POST /{publicId}/queue/{itemId}/move`, `POST /{publicId}/queue/{itemId}/remove` | `404` | `403` | `200`; `404` for an item the queue does not hold; `409` for an item that is not waiting or when the party is ended |
| `DELETE /{publicId}` | `404` | `403` | `200` |
| `POST /{publicId}/members/transfer-host` | `404` | `403` | `200`; `404` `User not found.` for an unknown user; `409` when the party is ended, or with `party_may_not_host` for a target who may not host; `422` for a target who is the host themself, is not a live member or is away |
| `PUT`, `DELETE /{publicId}/invitations/{userPublicId}` | `404` | `403` | `204`; `404` `User not found.` for an unknown user; `409` `party_invitee_removed_by_administrator` or `party_invitations_full` for an invite, and `party_invitee_joined` for a revoke with `unlessJoined=true`; `422` when the host names themself |
| `GET /{publicId}/invitations/` | `404` | `403` | `200` |
| `DELETE /invitations/{publicId}` | `204`, which declines an open invitation to a running party | `204`; nothing changes | As for a member |

A member who is not the host has control of playback while the host shares control. `GET /api/party/time` names no session and answers `200` to every signed-in user.

Every `404` in the non-member column is the response a missing party gets, with the body `{"error":{"message":"Resource not found.","code":404}}`, and the request changes and broadcasts nothing. The recap routes answer a user who took part in the party by the [recap rule](#recap-and-retention) instead. The preview, the join and the request routes are the exceptions: they answer a party that exists to any signed-in user, because the link is how a user comes to a party. They show only the host's name and the party's kind, and a join refused for a user without an invitation says why. The host's `404` for an unknown user is a different answer: it carries `User not found.`, and only the host can reach it.

A non-member takes the missing-party path by construction. Every route but the preview, the join, the ask, the withdrawal and the recap routes resolves the party and requires the caller's member row first, through `PartyMembershipTrait::belongsTo` or, in `PATCH /{publicId}/members/me`, by reading that row, and answers a caller without one with `notFound()` before it dispatches a command. A member who has left is such a caller, so a second leave answers `404`. Join cannot decide in front of the dispatch, because its decision needs the row locks of [Membership Changes](#membership-changes): `JoinPartySessionHandler` decides under them. A join to a party that does not exist answers `PartyNotFoundException`, whose message, `Resource not found.`, is not translated, so `ExceptionSubscriber` renders the body `notFound()` returns in every language.

Refusals use the shared outcome exceptions: `NotFoundException` for `404`, `ConflictException` for `409`, `InvalidInputException` for `422`, and Symfony's `AccessDeniedException` for `403`. No party route answers a refusal with `500`. A member returning to a full party is let in; an invited user who is not yet a member gets `409` from it. A joiner whose account was disabled or deleted while the join waited gets `403`. `PartyTimelines` turns the timeline's own refusals into these: an ended party into `PartyRefusedException` with `party_ended`, a caller who no longer takes part into `PartyNotFoundException`, and a command that needs control or the host role into `AccessDeniedException`.

A refusal by a party rule is a `PartyRefusedException`, a `ConflictException` whose `details.reason` holds a stable code from the `PartyRefusal` enum: `party_ended`, `party_full`, `party_join_declined`, `party_removed_by_host`, `party_removed_by_administrator`, `parties_switched_off`, `party_concurrent_limit`, `party_may_not_host`, `party_queue_full`, `party_in_another_party`, `party_not_invited`, `party_invitee_removed_by_administrator`, `party_invitations_full`, `party_invitee_joined`, `party_room_busy`, and `party_no_stream_free` for a transcode start past the party's slots. A `party.*` WebSocket message that such a rule refuses is answered with an `error` message whose `reason` carries the same code.

### Administration

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/admin/parties` | `AdminPartyController` | List the running parties, the oldest first, as `PartyOverviewResource` |
| GET | `/api/admin/parties/{publicId}` | `AdminPartyController` | Get a party, running or ended, as `PartyOverviewResource` |
| DELETE | `/api/admin/parties/{publicId}` | `AdminPartyController` | End the party as an administrator; `204`, also for a party that has ended |
| DELETE | `/api/admin/parties/{publicId}/members/{userPublicId}` | `AdminPartyController` | Remove the user as an administrator; `204`, and `404` `User not found.` for an unknown user |
| GET | `/api/admin/party-rooms` | `AdminPartyRoomController` | List every party room, the oldest first, as `PartyRoomResource` |
| DELETE | `/api/admin/party-rooms/{publicId}` | `AdminPartyRoomController` | Delete the room as an administrator, as its owner's deletion does; `204`, and `404` for an unknown room |

Both controllers require `ROLE_SUPER_ADMIN`, so an ordinary administrator gets `403`; an unknown party answers `404` to a super admin. `app:party:list`, `app:party:show`, `app:party:end`, `app:party:member:remove`, `app:party:room:list` and `app:party:room:delete` are their console counterparts. `PartyOverviewResource` names each party's room as `roomId` and `roomName`, null for a party without one. The reads go through `PartyOversight` to `PartyOverviewPortInterface`: three plain selects for any number of parties, and Transcode's slot count for each, which take no lock, settle nothing and leave the party's revision as it was, so the reader neither appears in the party nor waits for its turn. A running party lists its live members; an ended one lists those the end took out. `runningSeconds` runs from `created_at` to `ended_at`, or to the database instant of the read. `endedByAdministrator` is the session's `ended_by_administrator`, and `app:party:show` prints it after the end time. `transcodeSlotsInUse` comes from Transcode's `PartyTranscodeSlotUsagePortInterface`, which `PartyTranscodeSlots` implements with the count a start past `party.max_transcode_slots` is refused by.

The end and the removal dispatch `EndPartySessionCommand` and `RemovePartyMemberCommand` with `byAdministrator`, whatever the host, and the super admin as the actor; the console sends no user. `PartyTimeline::endByAdministrator()` ends the session with `ended_by_administrator` set, which a check constraint allows only on an ended session; a later end of the ended session changes neither the instant nor that column. The members the end took out get `party_ended_by_administrator`, from the request that ended the party or from the reconciler after a console end. A removed member gets `removed_by_administrator`, and the room's `party.member_event` leave carries the same reason. No notice, leave event or preview names the administrator. The handlers record the action through Shared's `AdministratorActionsInterface` inside the turn, with the party's public ID and the host or the removed user, and log it at `notice` level after the commit. An administrator's room deletion dispatches `DeletePartyRoomCommand` with `byAdministrator` and records the room's public ID and its owner; the owner is not told. That transaction locks the administrator's and the owner's rows before the room, because an account deletion locks the account first and then waits for the rows that remember it as a member. A change made at the console reaches the members' sockets through the [party room reconciler](../architecture/real-time-patterns.md#party-room-reconciler).

### WebSocket

| Path | Controller | Purpose |
|------|------------|---------|
| `GET /api/ws` | `WebSocketController` (Shared) | The application WebSocket, which carries the `party.*` messages |

A member or invited user requests a single-use ticket from `POST /api/ws/tickets`, upgrades at `/api/ws`, then sends `party.join` with the session's public ID as `sessionId` to enter the party's room, and optionally a `deviceId` that becomes their following device. `party.join` applies the join rule of the HTTP route and answers with `party.joined`, then `party.state` with the party as the HTTP read returns it; a refused join gets an `error` whose `reason` carries the refusal's code, and a party that does not exist the error `Invalid public identity` with the `reason` `party_not_found`. Every other `party.*` message that names a party answers a user without a member row as it answers for a party that does not exist; [Rooms](../architecture/real-time-patterns.md#rooms) and the message table after it give the error texts, and [Error frames](../architecture/real-time-patterns.md#error-frames) gives every `reason`. `party.command`, `party.step`, `party.return` and `party.report` run the commands of the playback routes and answer with `party.state`. The room receives `party.member_event` when a member joins with `party.join`, leaves or is removed; a leave carries the participation's leave reason as `reason`. The room also receives `party.state` with the party and its revision after each turn on the timeline that changes what members see or carries a command. Before the sockets of a user whose participation ended leave the room, each gets a `party.notice` naming the reason, `left` after the user's own leave; a deleted account's sockets get none. When the party ends, that is `party_ended`, or `party_ended_by_administrator` when an administrator ended it, sent to every member the end took out. A user who joins or starts a party gets `joined` on each of their sockets outside its room, so another open tab can follow the party. `PartyRoomReconciler` sends what a console process changed and settles deadlines that fall due with no request. See [Real-Time Patterns](../architecture/real-time-patterns.md#party-sync-protocol) for the protocol.

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Shared | Uses `Uuid`, `PublicId`, `TransactionPortInterface`, `LivePartyRoomsPortInterface`, and `SystemSettingsPortInterface` for the server's party settings; `PartySocketMessages` implements Shared's `PartySocketInterface` |
| Depends on | Catalog | `CatalogPartyMedia` resolves what members queue through Catalog's `PlayableMediaReadInterface` and the following episodes through `MemberViewingReadInterface`; `PartyPublicIdentity` reads the public IDs of the queue's videos and songs from Catalog's `videos` and `songs` tables with SQL; `CatalogPartyMediaDurations` reads video and song lengths through Catalog's `VideoPortInterface` and `SongLookupInterface` |
| Depends on | Library | `CatalogPartyMedia` reads each member's library scope through `LibraryReadScopeProviderInterface` |
| Depends on | Auth | User identification and authentication; `PeopleDirectoryInterface` finds people to invite by display name, and `GuestAccountsInterface` tells `HostingEligibility` that a guest account never hosts. `PartyAccountDeparture` takes part in Auth's deletes and disables through Shared's `AccountDepartureParticipantInterface`, and `PartyDepartureFollowUp` follows up a committed disable through Shared's `AccountDepartureFollowUpInterface` |
| Depends on | UserPreference | `HostingEligibility` reads each user's `party.may_host` through `UserSettingsContractInterface` |
| Depends on | Media | `PartyItemDisplayLookup` reads artwork images through `ImagePortInterface` and resolves their files through `StoragePortInterface` |
| Depends on | Transcode | `PartyPlaybackEndListener` and `PartyDepartureFollowUp` end ungranted playbacks through `PartyPlaybackEndPortInterface`; `PartyOverviewReads` counts the transcode slots in use through `PartyTranscodeSlotUsagePortInterface` |
| Depends on | Playlist | `SavePartyRecapAsPlaylistHandler` creates the saved playlist through `PlaylistCreationPortInterface` |
| Depends on | Scheduler | `PurgeEndedPartiesCommand` implements `SchedulableCommandInterface` |
| Used by | Notification | Maps `PartyInvitationIssued` to the Party notification category |
| Used by | Media, Transcode, Catalog | Read `PartyPlaybackGrantPortInterface` once a caller's own libraries refuse media that a request plays through a party |
| Used by | Activity | `PartyHistoryListener` writes party history from `PartyItemCompleted`; `RecordVideoProgressHandler` and the play route read `WatchMembershipPortInterface` |
| Used by | Session | `EpisodeAdvance` reads `WatchMembershipPortInterface` to refuse automatic episode advance for a video the user watches in a party |

## Infrastructure

### Doctrine Entities

| Entity | Purpose |
|--------|---------|
| `SyncedPartySessionEntity` | Party session persistence |
| `PartyParticipantEntity` | Party participant persistence (`party_participants`) |
| `PartyItemEntity` | Queue item persistence (`party_items`): one row per item, with a public ID, a reference to its video or its song, which is NULL once the media is deleted, and the title, subtitle, artwork reference and adder's name it showed when it was added |
| `PartyBarEntity` | Bar persistence (`party_bars`): at most one row per user and party |
| `PartyJoinRequestEntity` | Join request persistence (`party_join_requests`): at most one pending row per user and party |
| `PartyInvitationEntity` | Party invitation persistence (`party_invitations`): one row per invited user and session. The entity is read-only for the unit of work; `PartyInvitationRepository::save()` writes `declined_at`, the one column that changes, with a statement of its own |
| `PartyEventEntity` | Party event rows (`party_events`), deleted with their party or user by cascade; no party code path writes them |
| `PartyCommandReceiptEntity` | Command receipts (`party_command_receipts`): one row per accepted command and party, with the revision it produced |
| `PartyRoomEntity` | Party room persistence (`party_rooms`), deleted with its owner's account by cascade |
| `PartyRoomMemberEntity` | Remembered invitees (`party_room_members`): one row per room and user, inserted and deleted but never updated |

### Services

| Service | Purpose |
|---------|---------|
| `PartySessionService` | Session lifecycle management |
| `PartyMemberService` | Member management |
| `PartyInvitationService` | Invitation management |
| `CatalogPartyMedia` | Resolves queued media under the adding member's library scope and reads the episodes that follow an episode; implements `PartyMediaPortInterface` |
| `PartyPublicIdentity` | Translates between internal `Uuid` values and 21-character `PublicId` values |
| `LivePartyRoomListener` | On `MemberLeft`, sends the member the `party.notice` for the leave reason, takes members who left or were removed out of live WebSocket party rooms, and sends the room a leave with that reason; on `MemberJoined`, sends the user's sockets outside the party's room `joined`; on `PartyJoinRequested` and `PartyJoinRequestSettled`, sends the host or the asker the request's notice; on `PartySessionEnded`, sends `party_ended`, or `party_ended_by_administrator` after an administrator's end, to the members the end took out and then closes the room; on `PartyTimelineChanged`, sends `party.state` to the room. It logs a failure instead of failing the request whose change committed, and the reconciler repairs the room at its next tick |
| `PartyOverviewReads` | Reads parties for super-admin oversight with plain selects; implements `PartyOverviewPortInterface` |
| `PartyRoomReads` | Reads party rooms, their remembered invitees and their past parties with plain selects; implements `PartyRoomReadPortInterface` |
| `PartyRoomReconciler` | Runs once a second in HTTP worker 0: takes users who are no longer live members out of party rooms, telling each user and the room their leave reason, settles parties whose `deadline_at` has passed, and sends `party.state` for each revision newer than the last it sent. See [Party Room Reconciler](../architecture/real-time-patterns.md#party-room-reconciler) |

### WebSocket

The shared `WebSocketController` dispatches the join and leave commands for `party.join` and `party.leave` and broadcasts member joins to the party's room. It hands `party.command`, `party.step`, `party.return` and `party.report` to `PartySocketMessages` in Party Interface, which runs them through the same commands as `PartyPlaybackController`, and answers `party.time` from the party clock. `SwooleLivePartyRooms`, called by `LivePartyRoomListener` and `PartyRoomReconciler`, broadcasts leaves, sends each socket in the room the party's `party.state` as the socket's user reads it, and sends `party.notice` to a user's sockets, or to those outside the party's room.
