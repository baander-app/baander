---
title: Watch parties and jams - Plan
type: feat
date: 2026-12-12
topic: party-experience
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
deepened: 2026-12-12
---

# Watch parties and jams - Plan

## Goal Capsule

- **Objective.** Signed-in friends, each on their own device, watch a movie or a run of episodes or share a music jam in sync after opening one pasted link; the host steers the party, and super admins see every party and set its limits.
- **Means.** A rewritten Party context whose server-held timeline every client follows (KTD1, KTD2), a party playback grant checked at each stream seam (KTD5), and web party screens in the context panel beside a main-area watch-party stage (KTD9, KTD10). Standing rooms follow as the plan's last phase.
- **Product authority.** On 2026-12-12 the owner set the shape of this work in a brainstorm and confirmed its scoping summary the same day. The choices: conversation stays in Discord, a party is a jam or a watch party with a shared queue, guest accounts are created through a one-time setup link, a link admits invited people while others ask, the host steers and can share control, and each member decides whether party playback counts in their history. The owner also chose all four offered super-admin controls, the four optional extras, the context-panel layout, and one-off parties first with standing rooms as a later phase. At plan time the same day the owner chose one party per user, an invite search over all enabled accounts, own-library party history and an in-place API replacement, and confirmed the refinements now in R16, R18, R25, R27, R28 and R58–R66. The Product Contract governs behaviour; Key Technical Decisions govern mechanism within it.
- **Execution profile.** Deep. Four phases: party server (U1–U12), web (U13–U20), end-to-end verification and documentation (U21), standing rooms (U22–U23). Work lands on `master` in verified checkpoints and is pushed to `origin` and `baander-github`, per `AGENTS.md`; there is no pull-request split. `ce-simplify-code` runs at each phase boundary and `ce-code-review` before the feature is declared complete.
- **Stop conditions.** Stop and ask the owner before removing or narrowing a capability beyond what KTD1 covers, before removing the `party_events` table, and when measurement shows the sync bound in Success Criteria cannot be met for a delivery type. Stop when Deptrac forbids a cross-context port a KTD relies on and no allowed seam exists.
- **Who finishes.** `ce-work` executes the units; the lead integrates, runs the authoritative gates, commits, pushes `master` and records each checkpoint in `ROADMAP.md`.
- **Open blockers.** None.

---

## Product Contract

### Summary

A party is started from a movie, episode, album or song, or from what the user is already playing. It is a watch party for movies and episodes or a jam for songs, and everyone in it plays along on their own device in their usual player. The party itself lives in the app shell's context panel: who is there, an up-next queue that every member adds to and the host curates, join requests, and the host's controls. Super admins get an active-parties page, limits, a per-user hosting permission and guest accounts for friends without an account. Standing rooms give a regular group one permanent link.

The plan rewrites the Party context around one server-held timeline that every client follows, grants party members playback only for what the party plays, and builds the web screens on a party controller that runs beside the account's own playback session.

### Problem Frame

The server has synchronized watch-party playback, but the web app offers no way to use it. It has no party screen, and the operator guide says the party endpoints are "for clients that implement the party workflow" (`docs-book/part-1-operator-guide/media/watch-parties.md:3`). Friends who talk over Discord count down, press play together and then drift apart; when one of them pauses, everyone pauses and lines up again by hand.

Music has nothing to build on: a party holds one video, and the music queue lives in each browser (`ui/web/src/features/player/stores/player-queue-slice.ts`). Invitations travel by hand: the host passes the party's ID to each guest, and an invited user cannot see the party until they join. A friend without an account on the server cannot take part at all. Super admins cannot see or stop a party, because a party does not exist for anyone outside it, administrators included. Nothing limits how many transcode slots a party's members hold.

### Actors

- A1. Host: the member who steers the party, admits people and curates its queue.
- A2. Member: anyone in the party other than the host; the owner calls them guests.
- A3. Guest-account holder: a member whose limited account a super admin created for parties.
- A4. Requester: a signed-in user who opens the party link without an invitation.
- A5. Super admin: a user with `ROLE_SUPER_ADMIN`.
- A6. Bånder server: holds the party, its queue and its rules, and keeps members in sync.

### Key Decisions

- **One plan covers watch parties, jams, guest accounts, super-admin controls and standing rooms.** All of them share the roles, invitations and joining rules, and separate plans would each define that frame halfway.
- **Conversation stays outside Bånder.** Members are each on their own device and talk in Discord or a similar app, so Bånder adds no chat or voice.
- **Members add to the queue; the host curates it.** (session-settled: user-approved — chosen over host-approved suggestions, equal rights for all and a host-only queue: everyone contributes while the host keeps the flow) Governs R12–R14.
- **A party is a watch party or a jam, and every party has a queue.** (session-settled: user-approved — chosen over automatic next episodes without a queue and a host-picks-next screen: one queue rule covers a run of episodes, a double feature and a jam) Governs R11, R15–R17.
- **Guests are server accounts, and super admins can create limited guest accounts.** (session-settled: user-directed — chosen over server accounts only and over account-less guests: friends without an account get in, and no anonymous access is added) Governs R41–R45.
- **A guest account is set up through a one-time setup link.** (session-settled: user-approved — chosen over an admin-set password and over host-created party seats: no password travels through Discord) Governs R42, R43, R64.
- **A party grants playback of what it plays.** (session-settled: user-approved — chosen over requiring each member's own library access and over a per-party host switch: guest accounts work without library grants) Governs R27.
- **The link admits invited people, and others ask to join.** (session-settled: user-approved — chosen over invitations by name only and over a link that admits any account: a leaked link admits no one, and the host never has to look up names first) Governs R5–R9.
- **A non-member who opens the link learns only the host's name and the party kind.** That is enough to decide whether to ask, and it hides what is playing and who is there. Governs R7.
- **A host finds people to invite by display name among all enabled accounts.** (session-settled: user-approved — chosen over only people the host already knows and over link-only invitations: inviting by name needs a lookup, and the lookup shows names only) Governs R4, R58.
- **A user is in one party at a time, and the device that joined last plays it.** (session-settled: user-approved — chosen over every device of a member playing and over several parties at once: one following device per member keeps sync state and the set-aside unambiguous) Governs R59.
- **The host steers and can share control.** (session-settled: user-approved — chosen over letting anyone pause and over host-only steering at all times) Governs R19.
- **A member without control who pauses or seeks steps out.** Their own controls keep working, and they stop only their own playback. Governs R20, R21.
- **Each member decides whether party playback counts in their history.** (session-settled: user-directed — chosen over always counting and never counting) Governs R28.
- **Party history counts only items from the member's own libraries, for members following when the item ends.** (session-settled: user-approved — chosen over recording every party item and over the solo 90 % progress rule: the server cannot write marks past a member's library scope, and such marks would stay invisible) Governs R28.
- **Party playback never records a resume position.** A half-watched party movie must not overwrite where a member stopped on their own. Governs R29.
- **A jam's countdown between songs starts at 3 s.** (session-settled: user-approved — chosen over the 10 s watch-party countdown: a 10 s gap between every song breaks a jam) Governs R16.
- **The host role skips to the next member who may host.** (session-settled: user-approved — chosen over ending the party at once and over a hostless party with shared control) Governs R31.
- **Super admins get oversight, intervention, limits and a hosting permission.** (session-settled: user-directed — the owner chose all four offered controls over any narrower set) Governs R46–R50.
- **Super admins see parties without being seen, and ordinary administrators see none.** A super admin's action on a party is announced; looking at the party is not. Governs R46, R47, R49.
- **The ready check, stepping out, sync health with Wait for everyone, and the recap are in scope.** (session-settled: user-directed — chosen from optional extras that the core does not need) Governs R21, R24–R26, R34, R35.
- **The party lives in the app shell's context panel.** (session-settled: user-directed — chosen over a player overlay and over a party room page after a layout sketch: the library stays in view while members add songs) Governs R36–R38, R63.
- **One-off parties come first, and standing rooms are a later phase of this plan.** (session-settled: user-directed — chosen over deferring rooms to separate work and over rooms alone) Governs R51–R56.
- **An ended party's recap stays available to its members for 30 days, and a room keeps its recaps while it exists.** This sets the ended-party retention that `ROADMAP.md` lists as undefined. Governs R34, R55.
- **Only a room's owner starts parties in it.** Governs R52.

### Requirements

**Starting and inviting**

- R1. A user who may host (R50) can start a watch party from a movie's or episode's context menu, and a jam from a song's or album's context menu.
- R2. The player offers "Invite people", which turns the user's current playback into a new party of the matching kind and keeps the current item, position and queue.
- R3. A new party opens its panel (R36) with the party link ready to copy and the invite controls in view.
- R4. The host can invite signed-in users by name from the panel, and each invitee gets a Bånder notification with a Join action.
- R58. A host finds people to invite by display name among enabled accounts, guest accounts included; the search shows at most 10 names and never an email address.

**Joining from the link**

- R5. Every party has a link that opens the party in Bånder; a signed-out opener signs in first and then lands on the party.
- R6. Anyone holding an invitation joins straight from the link.
- R7. Any other signed-in user who opens the link sees the host's display name, the party kind and "Ask to join"; the link reveals nothing else and admits no one.
- R8. The host sees each join request live in the panel and admits or declines it; admitting invites the person, who joins at once.
- R9. A declined person is told so and cannot ask again in that party, unless the host later invites them by name (R65).
- R10. A joiner starts at the party's live position, playing if the party is playing.
- R59. A user is in at most one party: joining or starting another first offers to leave the current one. Within a party only the user's most recently joined device plays, and their other devices offer "Play here".
- R60. A member with no connection for 60 s shows as away and is not waited for. An away host's role passes as R31 describes, and a party with no connected member for 10 minutes ends with its recap.
- R65. Revoking an invitation of someone who has not joined only withdraws it. A host's invitation by name lifts a decline or removal that a host made, while a super admin's removal stays final, and leaving through expiry, disabling or account deletion never bars anyone.

```mermaid
flowchart TB
  L[Someone opens the party link] --> S{Signed in?}
  S -->|no| SI[Sign in, then return to the link] --> E
  S -->|yes| E{Party still running?}
  E -->|no| R[Ended: recap for people who were in it]
  E -->|yes| I{Holds an invitation?}
  I -->|yes| J[Joins at the live position]
  I -->|no| X{Declined or removed in this party?}
  X -->|yes| N[Told why; cannot ask again until a host invites them by name]
  X -->|no| A[Sees host name and party kind; Ask to join]
  A --> H{Host admits?}
  H -->|admit| J
  H -->|decline| N
```

**Party kinds and the queue**

- R11. A party is either a watch party, which plays movies and episodes, or a jam, which plays songs, fixed when the party starts.
- R12. Every party has an up-next queue that any member can add to, and each queued item shows who added it.
- R13. Members add items they can see in their own libraries through "Add to party" in an item's context menu, without leaving the page they are on.
- R14. The host reorders, removes and skips queued items.
- R15. A watch party started from an episode fills the queue with the series' following episodes, and the host can remove them.
- R16. When an item ends and another is queued, everyone sees a countdown, with starting values of 10 s in a watch party and 3 s in a jam, and the next item then starts for everyone; the host can cancel the countdown.
- R17. When the last queued item ends, the party stays open with an empty queue, ready for anyone to add the next item.
- R61. Each new item waits up to 10 s for every following member's player to load before it starts, and a move to a new item brings stepped-out members back to the party.

**Playback and sync**

- R18. Joining a party pauses the member's own playback on every device and sets their own queue and position aside; leaving the party restores them, paused.
- R19. Only the host plays, pauses, seeks and skips, until the host turns on "Everyone can control playback", which gives those controls to every member until the host turns it off.
- R20. A member without control who pauses, seeks or rewinds changes only their own playback, which steps them out of the party.
- R21. A stepped-out member's row says so, and "Back to the party" returns them to the live position.
- R22. Every member who has not stepped out follows the party's position automatically, within the bound in Success Criteria.
- R23. Each member keeps their own volume, equalizer, audio track and subtitle choice.
- R24. Before the first item starts, the panel shows a ready check of who has joined and who has finished loading; Start becomes available when everyone is ready, and the host can start anyway.
- R25. Each member's row shows whether they are in sync, catching up, buffering, stepped out, away or without a stream.
- R26. The host can turn on "Wait for everyone", which holds playback while a member who has not stepped out buffers, for up to 30 s as the starting value; after that, playback resumes and that member catches up.
- R62. Starting other playback during a party asks "Leave the party to play this?" and offers Add to party instead; closing the watch-party video steps the member out rather than leaving.

**Access and history**

- R27. While in a party, a member can play its current and queued items from the party and see their titles and artwork, even from libraries they cannot otherwise see. The access covers nothing else and ends when they leave or the party ends: at once for converted streams, and within 5 minutes for a direct-play link already in hand.
- R28. Each user has a setting, "Count party playback in my history", on by default. While it is on, a movie or episode that ends in the party while the member follows it is marked watched for them, and such a jam song enters their listening history, when the item is in one of their own libraries.
- R29. Party playback never records a resume position for a member; a watched mark under R28 clears that item's resume position, as watched marks do outside parties.

**Host role and ending**

- R30. The host can hand the host role to a member who may host.
- R31. When the host leaves, the role passes to the earliest-joined member who may host; if none remains, the party plays to the end of the current item and then ends.
- R32. The host can remove a member, and a removed member cannot rejoin or ask to join that party, unless the host later invites them by name (R65).
- R33. The host can end the party.
- R34. When a party ends, every member sees a recap of what played and who added each item, and a member who opens the ended party's link within 30 days sees the recap again.
- R35. A jam's recap offers "Save as playlist", which keeps the songs the saver can see on their own and lists the rest as unavailable.

**Party interface**

- R36. The party lives in the app shell's context panel beside the video or the library and holds the people, the queue, join requests and the host's controls; members never see host-only controls.
- R37. While the panel is closed, a party chip with the member count sits on the footer console during a jam and on the video controls during a watch party, and it reopens the panel.
- R38. At phone widths (767px and narrower) the panel opens as a sheet.
- R39. Every refusal to start, join or keep playing in a party says what happened and what to do next: the party has ended or is full, the person was declined or removed, parties are switched off or at their limit, no stream is free, or the user may not host.
- R40. The party screens follow `ui/DESIGN.md`; the party panel stays flat, and the well stays with the footer centerpiece.
- R63. During a watch party the video plays in the main area beside the panel; while the member browses the library, it continues as a small picture at the top of the panel.

```mermaid
flowchart TB
  subgraph Shell[App shell during a party]
    SB[Sidebar]
    MAIN[Main area: the video, or the library while a member browses to add items]
    CP[Context panel: people and sync state, up-next queue, join requests, host controls]
  end
  FOOT[Footer console: jam playback with the party chip]
  MAIN --- CP
  Shell --- FOOT
```

**Guest accounts**

- R41. A super admin can create a guest account with a display name, an expiry of a day, a week, a month or never, and optional library access.
- R42. Creating a guest account gives the super admin a one-time setup link that stops working once used or after 24 hours, and the super admin can issue a new one.
- R43. Opening the setup link lets the friend set a passkey or a password and lands them on their party invitations.
- R44. A guest account can join parties and use the libraries it was granted, never hosts, and loses access at its expiry, which removes it from any party it is in.
- R45. User management marks guest accounts as guests with their expiry, and a super admin can extend, disable or delete them.
- R64. A guest who chooses a password also enters an email address to sign in with. A new setup link for a guest who has already set one up replaces their sign-in and signs them out everywhere else.

**Super-admin controls**

- R46. Super admins have an active-parties page listing each party's host, kind, current item, members, running time and transcode slots in use, which they see without joining or appearing in the party.
- R47. A super admin can end any party or remove any member, and the party sees a notice that an administrator did it.
- R48. Super admins set whether parties are on, the largest party size, how many parties may run at once, and how many transcode slots one party may use.
- R49. Ordinary administrators get no party controls and see no parties.
- R50. Each user has a "May host parties" permission, on by default for ordinary accounts and always off for guest accounts, which a super admin can change per user.
- R66. Switching parties off refuses new parties, joins, join requests and queue additions while running parties continue until they end; a lowered size or slot limit applies from the next join or encode.

**Standing rooms (later phase)**

- R51. A user who may host can create a named room with a permanent link.
- R52. The room's owner starts parties in it, and the room link opens the room's current party or shows that the room is waiting.
- R53. Anyone who held an invitation to an earlier party in the room joins later parties straight from the room link; everyone else asks to join under R7–R9.
- R54. The owner can rename the room, remove people from its remembered list and delete it.
- R55. A room keeps the recaps of its parties while it exists.
- R56. The super-admin controls cover rooms: the active-parties page names each party's room, a super admin can delete any room, and a user who loses the hosting permission can no longer start parties in their rooms.

**Clients**

- R57. The server holds every party rule in this contract, so the web app, the desktop app and the planned native apps behave alike.

### Key Flows

- F1. Starting a jam and sharing it
  - **Trigger:** Anna chooses "Start a jam" on an album, or "Invite people" while listening.
  - **Actors:** A1, A6
  - **Steps:** The jam starts with the album queued at her current position. The panel opens with the link ready, Anna pastes it into Discord and invites two users by name.
  - **Covered by:** R1–R5, R11, R12, R36, R58
- F2. A Discord friend joins on a fresh guest account
  - **Trigger:** A super admin creates a guest account for Cleo and pastes the setup link into Discord.
  - **Actors:** A5, A3, A1, A6
  - **Steps:** Cleo opens the setup link and sets a passkey. She lands on her invitations, because Anna invited her by name, and chooses Join. Her playback starts at the live position and stays in sync.
  - **Covered by:** R4–R6, R10, R22, R41–R44
- F3. Asking to join
  - **Trigger:** Ben, who has an account but no invitation, opens the link from Discord.
  - **Actors:** A4, A1
  - **Steps:** Ben sees Anna's name, the party kind and "Ask to join". Anna sees the request in her panel. If she admits him, he joins at the live position. If she declines, he is told so and cannot ask again.
  - **Covered by:** R7–R10
- F4. A TV night through several episodes
  - **Trigger:** Anna starts a watch party from season 2, episode 3.
  - **Actors:** A1, A2
  - **Steps:** The queue fills with episodes 4 onward, and the ready check shows who has loaded. Anna starts. When episode 3 ends, a countdown starts episode 4 for everyone. Before episode 6, Anna cancels the countdown and ends the party, and everyone sees the recap.
  - **Covered by:** R15, R16, R24, R28, R34
- F5. Stepping out and back
  - **Trigger:** Ben, without control, rewinds to catch a missed line.
  - **Actors:** A2
  - **Steps:** Only Ben's playback rewinds, and his row shows that he has stepped out. With "Wait for everyone" on, the party does not wait for him. He chooses "Back to the party" and returns to the live position.
  - **Covered by:** R20, R21, R25, R26
- F6. A super admin steps in
  - **Trigger:** A party holds more transcode slots than the server can spare.
  - **Actors:** A5
  - **Steps:** The super admin finds the party on the active-parties page and removes a member or ends the party. The party sees an administrator's notice, and the super admin lowers the per-party slot limit.
  - **Covered by:** R46–R48

### Acceptance Examples

- AE1. **Covers R6, R7, R9.** **Given** Anna posts her party link in Discord, **when** an invited user opens it, they join; **when** a user without an invitation opens it, they see Anna's name, "watch party" and "Ask to join", and nothing about the movie or the members; **when** Anna declines that user, they are told so and "Ask to join" is gone for that party.
- AE2. **Covers R13, R27, R35.** **Given** Cleo holds a guest account with no library and is in Ben's jam, **when** Ben adds a song from a library Cleo cannot see, Cleo hears it and sees its title and artwork, and she has no songs of her own to add. **When** the jam ends and Anna saves the recap as a playlist, and two of its songs came from a library Anna cannot see, the playlist holds the other songs and the recap marks those two unavailable.
- AE3. **Covers R19, R20, R21.** **Given** the host has not shared control, **when** Ben presses pause, only his playback pauses, his row shows that he has stepped out, and the party plays on. **When** the host turns on "Everyone can control playback" and Ben presses pause, playback pauses for everyone.
- AE4. **Covers R21, R26.** **Given** "Wait for everyone" is on, **when** Ben's player buffers, playback holds for everyone; if Ben is still buffering after 30 s, playback resumes and Ben catches up. **When** Cleo has stepped out and her player buffers, nobody waits.
- AE5. **Covers R31, R44, R50.** **Given** host Anna, then Cleo on a guest account, then Ben who may host, joined in that order, **when** Anna leaves, Ben becomes the host. **Given** only Cleo and a user whose hosting permission was removed remain, **when** the host leaves, the current item plays to its end and the party ends with the recap.
- AE6. **Covers R28, R29.** **Given** Anna stopped episode 3 at 20:00 on her own and has "Count party playback in my history" on, while Ben has it off, **when** the party plays episode 3 to its end, episode 3 is marked watched for Anna and her 20:00 position is cleared, and Ben's episode 3 is unchanged. **When** a party stops a movie at 50 minutes, no member's resume position for that movie changes.
- AE7. **Covers R18.** **Given** Ben is playing his own queue at track 4, 1:12, **when** he joins a jam, his player follows the jam; **when** he leaves the jam, his own queue returns at track 4, 1:12, paused.
- AE8. **Covers R32, R39, R47.** **Given** a super admin removes Ben from a party, Ben sees that an administrator removed him and the others see the same notice; **when** Ben opens the party link again, he is told he was removed and has no way to ask to join.
- AE9. **Covers R44.** **Given** Cleo's guest account expires during a party, **when** the expiry passes, Cleo leaves the party with a notice that her access has ended, and the others see her leave.
- AE10. **Covers R16.** **Given** a countdown to the next queued item is running, **when** the host cancels it, the party stays on the finished item, and the next item waits until someone with control starts it.
- AE11. **Covers R39, R48.** **Given** a party is at its transcode-slot limit, **when** another member joins and needs an encode, they are told that no stream is free and what to do next, and the members already playing are unaffected.
- AE12. **Covers R59.** **Given** Ben follows Anna's jam on his laptop, **when** he opens the party on his phone and joins, the phone plays and the laptop shows "Playing on another device" with "Play here"; **when** he then opens Dana's party link and joins, he is asked to leave Anna's jam first.
- AE13. **Covers R31, R60.** **Given** host Anna's laptop goes to sleep during a watch party, **when** 60 s pass without her connection, her row shows away and the earliest-joined member who may host becomes host; **when** every member's connection is gone for 10 minutes, the party ends and its recap is kept.
- AE14. **Covers R42, R43, R64.** **Given** a super admin pastes Cleo's setup link into Discord and Discord's preview fetches it, **when** Cleo opens the link an hour later, it still works; **when** she sets a passkey, she is signed in and lands on her party invitations, and the same link then shows that it has been used.

### Success Criteria

- Everyone stays in sync: during steady playback every member who has not stepped out stays within 0.5 s of the party's position, and returns within that bound no later than 5 s after joining, a seek or the end of a buffering stall. Both numbers are starting values that planning makes measurable, for members on the server's network and on a remote connection.
- Joining from the link just works: a browser test takes a new guest account from its setup link through passkey setup to in-sync playback, with no step outside Bånder except opening the links. Each refusal in R39 is shown by a test.

### Scope Boundaries

**Deferred for later**

- Reactions, and any other expression inside the party.
- Casting a party to Chromecast, AirPlay or DLNA receivers.
- A sofa-and-TV layout for 10-foot screens.
- Radio, podcasts and concerts in parties.
- Parties that mix video and music.
- Account-less guests.
- Parties that span several Bånder servers.
- Party screens in the native apps; R57 keeps the rules on the server for them.

**Outside this product's identity**

- Chat and voice inside Bånder: members already talk in Discord or a similar app.

**Deferred to Follow-Up Work**

- Sharing one transcode between members who play the same item at the same quality. Each member streams on their own in this plan (KTD6), because members keep their own audio track and subtitle choice (R23) and transcode sessions belong to one user.

**Considered and not built**

- A rate limit on the invite search (R58): it returns names only, to signed-in users who may host. Evidence of scraping would change this.
- A live-updates family for party rooms (KTD11): the room socket carries party state, and party tables stay excluded from live-update capture. A second surface that needs invalidation would change this.
- User-agent detection of link-preview bots on the guest setup page: a GET of the page spends nothing (KTD15).
- Sync state per device: one device per member follows the party (R59).
- Markers that a renamed account cannot copy beside names in join requests and the invite search: a requester is already an account on this server, the host can decline, and removal ends the grant at the next fetch (KTD5). Evidence of impersonation through renamed accounts would change this.
- A manual per-device audio latency offset for jams: the sync engine uses the browser's reported output latency (KTD7). Reports of Bluetooth lag in jams would change this.

### Dependencies / Assumptions

- The work builds on the Party context (`src/Party`). Today a party is created from one `videoId`; only the host plays, pauses or seeks, through messages on the application WebSocket; invitations name users by public ID; and a party answers 404 to everyone outside it. Jams, the queue, ask-to-join, the playback grant, the super-admin view, guest accounts, the hosting permission and the history setting are new server behaviour.
- In-app notifications are stored and read over HTTP and refreshed through the `notifications` live family, not pushed as party messages, and only domain events mapped to a category produce one (`src/Notification/README.md:15-20`). Party invitations (R4) need such a mapping; join requests (R8) reach the host live through the party's WebSocket room.
- A confirmed disc backup's titles are bound to catalog videos, so a party plays a disc title as a video; authored disc menus are not shared in a party.
- No account-invitation mechanism exists; the guest setup link (R42) follows the one-time token pattern of password reset (hash only, one outstanding per user, single use) in a table of its own.
- Capacity is bounded by transcode slots (`AGENTS.md`). Each member on an encode counts against their own session share (`transcode.sessions_per_user`, default 6), and R48 adds a limit per party.
- The app shell already has a right-hand context panel, 360px wide, with queue, lyrics, details and info tabs (`ui/web/src/features/layout/components/ContextPanel.tsx`).
- Media fetches never involve the account's personal playback session: delivery, signing, transcode sessions and track streams key on the signed-in user and a client-chosen request ID (behaviour trace of `DeliveryController`, `StreamSigningController`, `StreamController`).

### Outstanding Questions

**Deferred to implementation**

- The timing values are starting points to calibrate from measurement and record in `ROADMAP.md`: the drift tiers and report interval (KTD7), the countdowns (R16), the 30 s hold (R26), the 60 s away and 10-minute abandon times (R60), and the 10 s item-start wait (R61).
- How precisely a seek outside the buffer lands on transcoded HLS delivery is measured in U14 and recorded; KTD7 says what follows if it is coarser than the seek boundary.
- Whether iOS Safari keeps a jam's audio and socket alive in the background is checked by hand on a phone; the result, or that it was not run, goes into the U21 checkpoint.

### Sources / Research

- `src/Party/README.md`: host-only steering, invite-only visibility and the WebSocket protocol.
- `docs-book/part-1-operator-guide/media/watch-parties.md`: the party workflow, size limits and per-viewer stream authorization.
- `CONCEPTS.md`: the "Watch parties" section, "Resume position", "Watched state" and "Transcode session share".
- `ROADMAP.md`: the "Party invitations" section and the follow-up notes on transcode steering.
- `ui/DESIGN.md`: layout, the well, type roles, writing and motion rules.
- `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx:174-203`: episode autoplay is suppressed while the video is in an active party; `canControlPresentation` (`:74-83`) gates presentation actions on the personal session.
- `ui/web/src/features/player/hooks/use-audio-playback.ts:37-51,513-515`: the personal snapshot mirror and the effect that pauses an owned audio element; a party controller must make them stand down (KTD8).
- `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:44-50`: the cinema overlay is a modal full-screen dialog that covers the context panel (KTD9).
- `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php`, `src/Transcode/Infrastructure/Transcode/LiveDeliveryAccessAdapter.php`, `src/Media/Application/Service/PlaybackMediaAccess.php`, `src/Media/Interface/Controller/StreamController.php:143-176`: the four independent playback access checks (KTD5).
- `src/Auth/Infrastructure/Swoole/RevokedSocketReconciler.php`: the worker-0 reconciler shape (KTD3).
- `src/Auth/Application/Command/OAuth/PurgeExpiredOAuthCodesCommand.php`, `migrations/Version20261202160000.php`: a schedulable command, its migration seed and its console counterpart (KTD16).
- `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md`: guest setup, reissue and expiry go through the credential-epoch fence (KTD15).
- `docs/solutions/architecture-patterns/state-set-when-work-is-queued-on-swoole-task-must-expire.md` and `docs/solutions/runtime-errors/swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md`: deadlines on the database clock, no master timers (KTD2, KTD3).
- `docs/solutions/runtime-errors/doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md`: child mappings for cascaded party rows (KTD13).
- `docs/solutions/runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md`: late-join and resync seeks go through the player's tail-landing path (KTD7).
- `docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md` and `docs/solutions/best-practices/a-browser-check-closed-without-leaving-its-page-stays-the-playback-runner.md`: transitions in the causing request, and multi-user browser checks that leave through `about:blank` (KTD2, U21).
- Jellyfin SyncPlay reference, <https://openwatchparty.com/technical/jellyfin-syncplay-reference> (third-party description, not checked against Jellyfin's source): lowest-delay clock sample of the last 8, rate nudging for small drift and seeking for large drift (KTD7).
- MDN `HTMLMediaElement.preservesPitch` and web.dev "Audio output latency": pitch-preserving rate nudges and the output-latency estimate (KTD7).
- OWASP Forgot Password Cheat Sheet, <https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html>, and Discord's link-preview documentation: random single-use tokens with expiry, and a preview bot that fetches posted links without running scripts (KTD15).
- Layout sketch, machine-local and kept only while the temporary directory exists: `/tmp/compound-engineering-1000/ce-brainstorm-visual/party-ui-20261212/screens/001-party-layout.html`. The owner chose option A, which shows the watch-party video in the main area beside the panel. A missing sketch is not a blocker, and these requirements govern any disagreement with it.

---

## Planning Contract

Product Contract preservation: the owner confirmed on 2026-12-12 the changes to R9 and R32 (a host's invitation by name lifts the host's own bar, as R65 states), R16 (3 s jam countdown), R18 (pause on every device, restore paused), R25 (away and no-stream states), R27 (party-started playback only, 5-minute direct-play tail) and R28 (own libraries, following at the end). R58–R66 and AE12–AE14 were added for decisions confirmed at plan time. KTD1–KTD20 and the units resolve the planning questions the brainstorm deferred, and those questions have left the Outstanding Questions list.

### Key Technical Decisions

- KTD1. **Replace the Party contract in place.** (session-settled: user-approved — chosen over keeping the host's transcode-job steering and over keeping the old endpoints beside new ones: no client uses the party API yet) A party holds a kind and an item queue instead of one `videoId`. `transcodeJobId`, the host-job steering through `PlaybackPositionChanged` and `PartyMediaAccess::assertHostCanPlay` are removed, and their removal also retires the ROADMAP note about a failing steer blocking the broadcast. A new migration replaces the party tables under the pre-release policy. Revoking an invitation and removing a member become separate operations (R65). Governs R11, R12, R32, R65.
- KTD2. **One server-held timeline per party, settled against database-clock deadlines.** The party row holds the current item, the play state, an anchor position with its anchor instant (`clock_timestamp()`), a revision, the pending state deadline with its kind (item-start wait, countdown, hold or tail end), and `deadline_at`: the earliest instant at which anything about the party falls due. It is the earliest of the state deadline, the playing item's end, the earliest live lease expiry (KTD4) and the abandon instant, which is the latest lease expiry plus 10 minutes. Every command, report and read locks the party row as `lockByUuid` does today, applies everything due through one pure settle step, applies the command, and recomputes `deadline_at`. An accepted command advances the revision; commands carry a request ID and replay idempotently, and the last accepted command wins. A transition that has a causing request happens in that request; only deadlines wait for the reconciler (KTD3). Nothing runs on an in-memory timer.
- KTD3. **A worker-0 party reconciler converges sockets on database state.** It has the shape of `RevokedSocketReconciler`: worker 0 only, started on worker start, cleared on worker stop, skipped while draining and guarded against overlap. Every second it settles parties whose `deadline_at` has passed, pushes any party revision newer than the last one it pushed, and drops room sockets whose user is no longer a live member, sending the matching notice. Console commands from another container, scheduler jobs and deadlines reach members through the reconciler; requests inside a web worker still push at once. Clients reload party state over HTTP after every reconnect and never assume a frame arrived.
- KTD4. **Presence is a lease on the following device.** Each participant row records the following device (the tab's playback client ID) and a lease expiry on the database clock, renewed by that tab's sync reports. A join from another device takes over the follow role (R59). An expired lease makes the member away (R60): the settle step reads each participant's lease expiry, and the earliest live one feeds the party's `deadline_at` (KTD2). A lease is used instead of the socket's close because `WebSocketController::onClose` never reaches Party, and a sleeping laptop or a backgrounded phone may keep no socket and send no close at all.
- KTD5. **The party playback grant is a request context checked wherever playback reads library access.** Party-started playback names the party: the delivery and sign requests carry the party's public ID, and the track, original-file and completed-video URLs carry it as a signed parameter, with today's signature lifetimes. Party exposes `PartyPlaybackGrantPortInterface`, which answers whether a user is a live, unbarred member of that party and the media is its current or a queued item. The following reads consult it on every request, but only when the request names a party and the library check has failed:
  1. The access checks: `AuthorizedPlayback::assertAccess`, `LiveDeliveryAccessAdapter` on every HLS fetch (transcode sessions and jobs started for a party record the party and its item), `PlaybackMediaAccess` for delivery decisions, original files and completed-video routes, and `StreamController::track`.
  2. The library-scoped reads on the video path, which would otherwise hide the item from a member outside its library and cost that member their audio-track and subtitle choices (R23): source metadata and subtitle resolution in `DeliveryDecisionService::decideVideo` and `OriginalMediaController::video`, Catalog's playback information and timeline preview (`VideoPlaybackInformationController`), subtitle assets (`SubtitleAssetDelivery`), HLS subtitle groups (`TranscodeStreamingService`) and burn-in (`EncodePresentationAdapter`). When the grant passes, each uses a scope that admits only the granted item's library.

  Because every request re-checks the grant, leaving or removal stops the next fetch of any kind; R27's 5-minute direct-play bound covers a response already streaming. Short signatures are not used: the player renews a signature by reattaching its media (`useBaanderPlayer`), which would stall every member at each renewal. Leave, removal and party end cancel the affected members' party transcode sessions. Titles and artwork reach members through the party's own item resources and a party artwork route, not through a wider `LibraryReadScope`. Governs R23, R27.
- KTD6. **A party's transcode slots are its members' encoded playbacks of the current item.** A slot is one member playback: a user and request ID whose live transcode sessions carry the party and its current item; the automatic quality tiers of one playback (`AuthorizedPlayback::automaticTiers`) share its slot. A transcode start that names a party takes a party advisory lock after the per-user lock and refuses, with a typed error, a playback not yet counted while the party is at `party.max_transcode_slots`, so later tiers of an admitted playback always pass. When the timeline leaves an item, the cancel path that leave, removal and party end use (KTD5) also ends every member's party sessions for that item; without it, finished items would hold their slots until the 24 h idle expiry. Music and direct play hold no slot. Members do not share encodes in this plan (Scope Boundaries). Governs R48, AE11.
- KTD7. **The client follows the timeline in three drift tiers.** The client measures its clock offset with `party.time` pings, keeps the sample with the lowest round trip of the last 8, pings every second until it has 3 samples and every 30 s after that, and restarts sampling after a reconnect or a page resume. While playing, its target is the anchor position plus the server time elapsed since the anchor instant, minus the browser's reported audio output latency for music where the browser reports one. The tiers:
  1. Drift up to 0.1 s: no correction.
  2. Drift above 0.1 s and up to the seek boundary: a `playbackRate` nudge of at most ±5 % for video and ±3 % for music, with `preservesPitch` on.
  3. Drift beyond the seek boundary, and every join, seek or item start: one seek through the player's tail-aware restore path, followed by nudges.

  The seek boundary follows from the Success Criteria: it is the largest drift a nudge brings within 0.5 s in 5 s, which is 0.75 s for video and 0.65 s for music. On transcoded HLS a seek outside the buffered range restarts the encode, so U14 measures how precisely such a seek lands and records it; if the measured precision is coarser than the seek boundary, the Goal Capsule's stop condition applies.

  Members report position, drift and state every 2 s; the server keeps the latest report per member for R25 and for the Success Criteria measurement. The constants live in one module and are starting values (Outstanding Questions).
- KTD8. **The web party controller runs beside the personal playback session, never through it.** A `party` feature module drives the video execution and the music adapter directly instead of going through `requestPlayback`. While a tab follows a party, the personal snapshot mirror in `use-audio-playback.ts`, the session's local execution fence and the transport routes of `NowPlayingBar` and the video controls defer to the party controller. Joining pauses the account's personal session through `requestPlayback`; leaving lets the mirror show the personal session again, which still holds the set-aside queue and position (R18). The party queue lives in a store that is never persisted. Joining a jam takes a tap that resumes the `AudioContext`, because browsers refuse audio without a gesture.
- KTD9. **A watch party plays on a stage in the main area.** A second presenter of the off-DOM video host owned by `VideoPlaybackRuntime` renders the video in the main area beside the context panel. When the member navigates away, the same host renders as a small picture at the top of the party panel. Full screen uses the stage, where the chip opens the panel over the full-screen video. The cinema overlay stays for personal playback: it is a modal full-screen dialog (`MoviePlayerOverlay.tsx:44-50`) that would cover the party panel. Governs R36, R37, R63.
- KTD10. **The party panel is a context-panel tab that is never saved as a layout preference.** The `party` tab is excluded from the saved `activeTab` value, because a saved party tab would reopen empty after the party ends and the layout preference validator accepts only the four existing tabs (`use-layout-preferences.ts:22`). The context panel is force-closed below 1024px (`ContextPanel.tsx`, `max-width: 1023px`), so at every width below 1024px the party opens as a bottom sheet built on the shared `sheet.tsx` primitive, which covers R38's phone widths. Governs R36–R38.
- KTD11. **Live delivery uses the party room and a per-user push port.** `LivePartyRoomsPortInterface` gains a revisioned state broadcast and per-user notices (a join request to the host; admitted, declined or removed to the person) through `WebSocketPusher::push`. Outside the web server the port stays a no-op, and the reconciler (KTD3) converges the sockets. Invitations and admissions also create notifications in a new Party category, delivered in-app and by push by default (guests may have no email). The admin page and the invitations view use on-demand reads.
- KTD12. **Party settings and the hosting permission are setting definitions.** `src/Party/Application/Settings/PartySettingDefinitions.php` defines system settings `party.enabled`, `party.max_members`, `party.max_concurrent` and `party.max_transcode_slots`, and user settings `party.count_in_history` (users edit it, default on) and `party.may_host` (super admins edit it, default on). Party reads them through `SystemSettingsPortInterface` and `UserSettingsContractInterface`, and treats a guest as unable to host whatever the setting says. The existing admin user-settings route and `app:user:setting` give the permission its admin and console paths with no new endpoint. `party.max_concurrent` is checked at creation under a transaction advisory lock.
- KTD13. **Account departure runs Party's leave inside the departing account's transaction.** A Shared port, `AccountDepartureParticipantInterface`, is implemented by Party and called by `DeleteUserHandler` and `DisableUserHandler` under the user lock before commit; guest expiry reaches it through disable. Party's implementation takes the user out of every party they are in, with the matching reason, and runs succession. The participant only writes rows and pushes nothing: it runs inside Auth's transaction, so a push would reach members before Auth commits, or after it rolls back. The reconciler (KTD3) delivers the notices once the rows are committed. `party_sessions.host_user_id` stops cascading, and queue items reference their media with `ON DELETE SET NULL`, which marks them unavailable. Child entities that are only inserted or deleted are mapped read-only, per the Doctrine cascade learning. This closes the ROADMAP host-deletion item.
- KTD14. **History is written on the server from an item-end event.** When the timeline settles an item's end, Party records `PartyItemCompleted` through the outbox, with the members who are following. An Activity listener writes the watched mark or the listening entry for each member whose `party.count_in_history` is on and whose own library scope holds the item (R28). Party tabs never post viewing progress or plays. `WatchMembershipPortInterface::isWatching` is re-keyed to the party's current item and extended to songs, so a stray report cannot write a resume position (R29).
- KTD15. **Guest accounts are ordinary users with a guest marker, an expiry and an optional email.** `users.email` becomes nullable, with uniqueness over non-null values. A guest is created with the verified marker, as `User::createByOperator` creates operator-made accounts, because `UnverifiedAccountListener` answers 403 `email_unverified` on every party, delivery and socket-ticket route to an account without it. The guest flow:
  1. Setup tokens live in their own table: a hash only, one outstanding per user, a 24 h expiry, spent when a credential is set.
  2. The setup page carries the token in the URL fragment, so the server, its logs and `Referer` headers never see it, and a GET of the page spends nothing.
  3. Setup endpoints authorize a passkey ceremony or a password by token. One transaction locks the user, spends the token, writes the credential and issues the first session through `TokenPairIssuer`, as `ResetPasswordHandler` redeems a token and changes a password in one transaction, so a refused redemption leaves no credential behind.
  4. A password guest's email address is their sign-in name (R64). The address is held as pending and receives the existing verification link, as `ChangeOwnEmailHandler` holds a changed address. Setup answers the same whether or not the address is taken, and password sign-in with the address works once the link is used. On a server without mail, a super admin sets it with `app:user:change-email` and `app:user:mark-email-verified`.
  5. Issuing a new link to a guest who already has a credential removes their passkeys, password and TOTP and advances the credential epoch in the issuing transaction, which signs them out everywhere (R64).
  6. Expiry runs the existing disable use case (KTD16).

  Governs R41–R45, R64.
- KTD16. **Recurring party work runs on the Scheduler context.** `DisableExpiredGuestAccountsCommand` (every minute) and `PurgeEndedPartiesCommand` (daily; parties ended more than 30 days ago, room parties excluded) implement `SchedulableCommandInterface`, are seeded by a migration like `Version20261202160000`, and have the console counterparts `app:user:guest:expire` and `app:party:purge`, which dispatch the same command.
- KTD17. **Super-admin oversight is an admin API with console parity.** `/api/admin/parties` (`ROLE_SUPER_ADMIN`) lists and shows parties, ends a party and removes a member, with `#[CliCounterpart]` commands `app:party:list`, `app:party:show`, `app:party:end` and `app:party:member:remove`. Reads never join a party or appear in it. Actions record the administrator as the actor, and notices say "an administrator" without a name. Ordinary administrators get 403. Governs R46, R47, R49.
- KTD18. **The invite search runs through an Auth directory contract.** `GET /api/party/people?q=` answers callers who may host, through an Auth application contract that matches enabled, unexpired accounts by display name from the second character typed, at most 10, returning display name and public ID. The host's recent party members rank first. Governs R58.
- KTD19. **Standing rooms reuse the party rules.** Rooms add a room table, a remembered-invitee table and a nullable room ID on parties. Joining a room party checks the room's remembered list before the invitation check, and the super-admin page names the room. Governs R51–R56.
- KTD20. **Every refusal has one stable error code across HTTP and the socket.** Each R39 refusal is a typed Party exception with a code that the HTTP error body and the WebSocket `error` message both carry; the web app maps codes to messages, and each code has a test. This also replaces the WebSocket join's mapping of every `NotFoundException` to a hidden party (ROADMAP "Party invitations"). Governs R39.

### High-Level Technical Design

These sketches show the intended shape for review. They are directional, not a specification: an implementing unit may change names, columns and message fields as long as the Key Technical Decisions still hold.

**Components and boundaries.** Party owns the rules; other contexts reach it through ports and events, and the web party module talks to it over the party socket and HTTP.

```mermaid
flowchart TB
  subgraph Web[Web app]
    PM[party module: socket client, store, clock, controller]
    PP[party panel, chip, sheet, stage]
    PS[personal playback session]
  end
  subgraph Server[Web server]
    WS[WebSocketController party.* arms]
    REC[party reconciler, worker 0]
  end
  subgraph Party[Party context]
    TL[timeline and commands]
    MEM[membership, requests, bars]
    GR[PartyPlaybackGrantPort]
  end
  TR[Transcode: sign, sessions, HLS access]
  MD[Media: delivery, originals, track stream]
  AC[Activity: history listener]
  AU[Auth: delete, disable, guest setup]
  SC[Scheduler: guest expiry, purge]
  NT[Notification: Party category]
  PM --> WS --> TL
  PM -->|HTTP bootstrap and commands| TL
  PP --> PM
  PM -.->|pause on join| PS
  REC --> TL
  REC -->|push state and notices| PM
  TR --> GR
  MD --> GR
  TL -->|PartyItemCompleted| AC
  AU -->|AccountDepartureParticipant| MEM
  SC --> AU
  SC --> TL
  MEM -->|invited, admitted| NT
```

**Data model.** The participant row is both the live membership and the participation record that recaps check; leaving sets `left_at` instead of deleting it.

```mermaid
erDiagram
  users ||--o{ party_participants : "takes part"
  party_sessions ||--o{ party_participants : has
  party_sessions ||--o{ party_items : queues
  party_sessions ||--o{ party_invitations : has
  party_sessions ||--o{ party_bars : has
  party_sessions ||--o{ party_join_requests : has
  party_rooms ||--o{ party_sessions : hosts
  party_rooms ||--o{ party_room_members : remembers
  videos |o--o{ party_items : "video item, set null"
  songs |o--o{ party_items : "song item, set null"
  users |o--o{ party_sessions : "host, set null"
  users ||--o| guest_setup_tokens : "setup link"
  party_sessions {
    uuid id
    text kind
    uuid host_user_id
    bool control_shared
    bool wait_for_everyone
    uuid current_item_id
    text play_state
    numeric anchor_position
    timestamptz anchor_at
    bigint revision
    text deadline_kind
    timestamptz deadline_at
    timestamptz ended_at
    uuid room_id
  }
  party_items {
    uuid id
    int position
    text media_kind
    uuid video_id
    uuid song_id
    text state
    uuid added_by
    text snapshot_title
  }
  party_participants {
    uuid id
    uuid user_id
    timestamptz joined_at
    timestamptz left_at
    text left_reason
    text follow_device
    timestamptz lease_expires_at
    text member_state
    jsonb last_sync_report
  }
```

**Party states.** The KTD2 timeline moves through these states; each arrow is a command or a deadline.

```mermaid
stateDiagram-v2
  [*] --> Live
  state Live {
    [*] --> ReadyCheck: started from an item
    [*] --> Playing: started from current playback
    ReadyCheck --> ItemStart: host starts
    ItemStart --> Playing: all loaded or 10 s
    Playing --> Paused: pause
    Paused --> Playing: play
    Playing --> Holding: member buffers, wait on
    Holding --> Playing: member ready or 30 s
    Playing --> Countdown: item ends, queue not empty
    Countdown --> ItemStart: countdown ends
    Countdown --> Idle: host cancels
    Playing --> Idle: item ends, queue empty
    Idle --> ItemStart: someone with control starts
  }
  Live --> Tail: no member may host, while playing
  Live --> Ended: host or admin ends, nobody connected for 10 min, or no member may host while not playing
  Tail --> Ended: item ends, host or admin ends, or nobody connected for 10 min
  Ended --> [*]
```

**Member states.** These are the R25 row states; "following" covers in sync, catching up and buffering.

```mermaid
stateDiagram-v2
  [*] --> Following: join
  Following --> SteppedOut: own pause or seek without control
  SteppedOut --> Following: Back to the party, or item change
  Following --> Away: lease expired
  SteppedOut --> Away: lease expired
  Away --> Following: reconnects
  Following --> NoStream: encode refused
  NoStream --> Following: next item streams
  Following --> Left: leave, removal, departure
  SteppedOut --> Left: leave, removal, departure
  Away --> Left: leave, removal, departure
  Left --> [*]
```

**Joining and following.** One device joins and converges; KTD7 owns the correction rules.

```mermaid
sequenceDiagram
  participant C as Member tab
  participant H as HTTP API
  participant S as Party socket
  participant P as Party timeline
  C->>H: GET party link preview
  H->>P: viewer status (invited, can ask, barred, ended)
  C->>S: party.join (requestId, device)
  S->>P: lock, settle, join, take follow role
  P-->>S: party.state (revision, item, anchor)
  loop until 3 samples, then every 30 s
    C->>S: party.time
    S-->>C: server instant
  end
  C->>H: sign or deliver media naming the party
  C->>C: seek to target through restore path
  loop every 2 s
    C->>S: party.report (position, drift, state)
    S->>P: renew lease, store sync health
  end
```

**Grant check at a media seam.** Each seam runs the same decision (KTD5).

```mermaid
flowchart TB
  Q[Media request] --> L{Own library allows it?}
  L -->|yes| OK[Serve]
  L -->|no| N{Request names a party?}
  N -->|no| D[Refuse as today]
  N -->|yes| G{Live, unbarred member, and item current or queued?}
  G -->|no| D
  G -->|yes| T{Starts an encode?}
  T -->|no| OK
  T -->|yes| C{Party below its slot limit?}
  C -->|yes| OK2[Serve, tag the session with the party]
  C -->|no| R[Refuse: no stream is free]
```

**Guest setup.** The link spends nothing until a credential is set (KTD15).

```mermaid
sequenceDiagram
  participant B as Preview bot
  participant F as Friend's browser
  participant W as Web app
  participant A as Auth API
  B->>W: GET /guest-setup (fragment never sent)
  W-->>B: app shell, generic preview, no token
  F->>W: GET /guest-setup#token
  W->>A: POST inspect (token)
  A-->>W: valid, display name
  F->>A: passkey options or password (token)
  A->>A: lock user, set credential, fence epoch
  A->>A: issue session, spend token in persistWithTokens
  A-->>F: signed in, go to party invitations
```

**Party socket messages.** The existing `party.join`, `party.leave`, `party.playback` and `party.sync` arms are replaced by this set.

| Direction | Message | Purpose |
|---|---|---|
| client to server | `party.join`, `party.leave` | Join with a device ID; leave |
| client to server | `party.command` | Play, pause, seek, skip, start, cancel countdown, set shared control, set wait for everyone; carries `requestId` |
| client to server | `party.step`, `party.return` | Step out; back to the party |
| client to server | `party.report` | Position, drift, state, buffering, loaded; renews the lease |
| client to server | `party.time` | Clock sample |
| server to client | `party.state` | Revisioned timeline, members, queue and requests the viewer may see |
| server to client | `party.notice` | Join request, admitted, declined, removed, access ended, party ended |
| server to client | `party.time` | Server instant for a clock sample |
| server to client | `error` | KTD20 refusal code |

### Sequencing

The party server comes first (U1–U12). The schema and timeline come before membership, the grant and history, because every later unit reads them; guest accounts come last on the server because they reuse departure and scheduling. The web units follow once the OpenAPI contract exists (U13 regenerates the client). U21 proves the Success Criteria across browsers and updates the documentation. Standing rooms (U22–U23) build on the finished party rules.

### System-Wide Impact

- **Auth.** The `users` schema changes (nullable email, guest fields), and Auth gains setup-token storage, setup endpoints and a directory contract. Every reader of `User::getEmail()` must handle accounts without email; PHPStan finds them.
- **Transcode and Media.** Four access seams gain an optional party context, transcode sessions and jobs record a party, and a party advisory lock joins `AuthorizedPlayback::start`. Requests that name no party behave as today.
- **Activity.** A new listener writes party history; `isWatching` now covers songs and keys on the current item.
- **Notification.** A new Party category with translations in `translations/notification+intl-icu.{en,da,th}.yaml` and seeded preferences.
- **Scheduler.** Two new seeded jobs.
- **Shared WebSocket layer.** New `party.*` arms, a per-user push and a worker-0 reconciler in the web server.
- **Web player and session.** The music mirror, the local fence and the transport routes gain a party mode; personal playback must behave exactly as before when no party is followed.
- **Admin and operators.** A new admin page, four party settings in the settings panel, new console commands with docs pages.

### Risks and Mitigations

| Risk | Mitigation |
|---|---|
| Transcoded video cannot hold 0.5 s because seeks outside the buffer restart the encode | KTD7's derived seek boundary and rate nudges; U14 measures HLS seek precision early on a preview; a bound the delivery type cannot meet stops for the owner (Goal Capsule) |
| The per-fetch grant check slows HLS segment delivery | One indexed lookup keyed by party and user; measure segment latency in U7 against the unchanged path |
| Making `users.email` nullable breaks an untyped reader | PHPStan over `src/Auth` and every `getEmail()` caller in U12; a functional test for each email-driven flow with an email-less guest |
| Deptrac forbids Transcode or Media from reaching a Party port | Check `deptrac.yaml` in U7 before wiring; the port follows `WatchMembershipPortInterface`, which Activity and Session already consume; stop condition if no allowed seam exists |
| iOS Safari suspends a jam tab in the background | Reconnect and resync on `visibilitychange` and `pageshow` (KTD7); a manual phone check recorded as such in U21 |
| A reconciler bug pushes stale state | Pushes carry the revision; clients drop older revisions and reload over HTTP on reconnect |
| Two members' commands race under shared control | Serialized under the party row lock, and the last accepted command wins (KTD2); a concurrency test in U3 |

### Alternatives Considered

- A host-clock timeline, in which the host's player reports its position and the others follow it: rejected, because the party must keep its position while the host sleeps, goes away or hands over the role (R31, R60), and member reports, deadlines and admin actions need one authority that does not depend on a browser being open.
- Routing party playback through the personal playback session coordinator: rejected, because its incarnations and transfers would make the party the account's own session and let the member's other devices steer it.
- Widening `LibraryReadScope` with item grants: rejected, because every `findVisibleByPublicId` implementation would change; KTD5 checks the grant only where playback happens.
- Countdowns and holds as in-memory timers in a worker: rejected, because a restart drops them and Swoole shutdown cannot run client-facing work (KTD2, KTD3).
- A live-updates family for party state: rejected in favour of the party room, because a live-updates family only invalidates queries and party tables are excluded from capture (KTD11).

### Documentation Plan

U21 updates `docs-book/part-1-operator-guide/media/watch-parties.md`, `docs-book/part-1-operator-guide/configuration/server-settings.md`, `docs-book/part-2-developer-guide/contexts/party.md`, `src/Party/README.md` (its 404-for-non-members invariant changes), `CONCEPTS.md` ("Watch party" kinds and visibility, "Party invitation" revoke semantics and "Resume position"; the plan's new terms were added at plan time) and the `ROADMAP.md` "Party invitations" items. U22 updates the same operator and developer pages, `CONCEPTS.md` and `ROADMAP.md` for standing rooms, which ship after U21. Each console command gets its page under `docs-book/part-1-operator-guide/commands/` in the unit that adds it, with a row in that directory's README. U17 fixes the context-menu pointer in `ui/DESIGN.md`. Documentation prose passes `prose-fix`.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Party schema and aggregates | `migrations/`, `src/Party/Domain/Model/`, `src/Party/Infrastructure/Doctrine/` | — |
| U2 | Party settings, hosting eligibility and refusal codes | `src/Party/Application/Settings/PartySettingDefinitions.php`, `src/Party/Application/Exception/` | U1 |
| U3 | Timeline, steering and sync protocol | `src/Party/Domain/Model/`, `src/Party/Application/`, `src/Shared/Interface/Controller/WebSocketController.php` | U1, U2 |
| U4 | Live delivery and the party reconciler | `src/Shared/Infrastructure/Swoole/SwooleLivePartyRooms.php`, `src/Party/Infrastructure/Swoole/` | U3 |
| U5 | Queue and starting parties | `src/Party/Application/`, `src/Party/Interface/Controller/` | U3, U4 |
| U6 | Joining, invitations, requests and membership | `src/Party/Application/`, `src/Party/Interface/Controller/`, `src/Notification/` | U3, U4, U5 |
| U7 | Party playback grant and per-party slots | `src/Transcode/`, `src/Media/`, `src/Catalog/Interface/Controller/`, `src/Party/Application/Port/` | U5, U6 |
| U8 | Party history and resume rules | `src/Activity/`, `src/Party/Domain/Event/` | U3, U6 |
| U9 | Account departure | `src/Shared/Application/Port/`, `src/Auth/Application/CommandHandler/User/` | U6 |
| U10 | Recap, save as playlist and retention | `src/Party/Interface/Controller/`, `src/Party/Interface/Console/` | U6, U7 |
| U11 | Super-admin party API and console | `src/Party/Interface/Controller/AdminPartyController.php`, `src/Party/Interface/Console/` | U6, U7 |
| U12 | Guest accounts and setup links | `src/Auth/`, `migrations/` | U9 |
| U13 | Web party client core | `ui/web/src/features/party/`, `ui/web/src/shared/api-client/gen/` | U3–U7 |
| U14 | Party playback controller | `ui/web/src/features/party/services/`, `ui/web/src/features/player/`, `ui/web/src/features/catalog/` | U13 |
| U15 | Party panel, chip and phone sheet | `ui/web/src/features/party/components/`, `ui/web/src/features/layout/` | U13 |
| U16 | Watch-party stage | `ui/web/src/features/party/components/PartyStage.tsx`, `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx` | U14, U15 |
| U17 | Entry points and the party link | `ui/web/src/features/catalog/components/menus/`, `ui/web/src/features/party/pages/`, `ui/DESIGN.md` | U13, U15 |
| U18 | History setting and the old party suppression | `ui/web/src/features/settings/`, `ui/web/src/features/catalog/hooks/use-video-viewing-reporter.ts` | U8, U14 |
| U19 | Admin party, guest and hosting UI | `ui/web/src/features/admin/` | U11, U12, U13 |
| U20 | Guest setup page | `ui/web/src/features/auth/pages/GuestSetupPage.tsx` | U12, U17 |
| U21 | End-to-end gates and documentation | `ui/web/tests/e2e/party/`, `docs-book/` | U1–U20 |
| U22 | Standing rooms on the server | `src/Party/`, `migrations/` | U6, U10, U11 |
| U23 | Standing rooms in the web app | `ui/web/src/features/party/` | U22, U15, U17 |

**Phase A: party server (U1–U12)**

### U1. Party schema and aggregates

**Goal:** The party data model holds a kind, a queue, participation records, bars, join requests and the timeline, with deletion rules that never silently remove a party.

**Requirements:** R11, R12, R17, R32, R34, R59, R60, R65; KTD1, KTD2, KTD4, KTD13.

**Dependencies:** None.

**Files:**
- Create: `migrations/Version2026121…` (replaces the party tables; the implementer decides whether to fold it into the baseline under the pre-release policy)
- Modify: `src/Party/Domain/Model/SyncedPartySession.php`, `SyncedPartySessionState.php`, `src/Party/Infrastructure/Doctrine/PartyForeignKeys.php`, `src/Party/Infrastructure/Doctrine/Entity/`, `src/Party/Infrastructure/Doctrine/Repository/`, `src/Party/Domain/Repository/`
- Create: aggregates and state objects for party items, participants (replacing `PartyMember`), bars and join requests; value objects for party kind, item state, member state and leave reason
- Test: `tests/Unit/Party/Domain/`, `tests/Integration/PartyOwnershipPersistenceTest.php`, `tests/Unit/Party/Domain/Event/DomainEventRoundTripTest.php`

**Approach:**
1. Write the ERD's tables following the postgres-remediation skill and the database naming page: surrogate IDs on every child row, `timestamptz` instants, a `position` column for queue order (no jsonb order), a partial unique index on live participants per user (`user_id` where `left_at` is null), which enforces R59's one party per user, and a unique pending join request per party and user.
2. Declare foreign keys in `PartyForeignKeys`: participants, invitations, bars and requests cascade with their party and user; `host_user_id` and item `added_by` set null; item `video_id` and `song_id` set null with a check that a non-unavailable item has exactly one.
3. Rewrite `SyncedPartySession` state around KTD2's fields; remove `videoId`, `transcodeJobId` and the steering helpers (KTD1).
4. Map child entities that are only inserted or deleted as read-only, per the Doctrine cascade learning.
5. Keep `party_events` and its writer unless its consumers are gone; ask the owner before removing it (Goal Capsule).

**Patterns to follow:** `src/Catalog/Domain/Model/Album.php` (state-object aggregate), `PartyInvitationEntity` (read-only child mapping), `.agents/skills/postgres-remediation/SKILL.md`.

**Test scenarios:**
- A party's kind is fixed at creation; adding a song to a watch party is refused.
- Leaving sets `left_at` and a reason and keeps the row; joining again reactivates the same row.
- A second live participant row for the same user, in the same party or another, violates the unique index.
- Deleting a queued video sets the item's media reference to null and the party survives.
- Deleting the host's user row leaves the party with a null host (succession is U9's).
- Removing two parties that both have loaded participants, invitations and items in one process, then flushing again, succeeds.
- Domain events round-trip through `fromPayload`.

**Verification:** Fresh-install migration and the Party unit and integration suites pass; the schema matches the naming page.

### U2. Party settings, hosting eligibility and refusal codes

**Goal:** Parties can be switched off and limited, hosting follows the per-user permission, and every refusal carries a stable code.

**Requirements:** R39, R48, R49, R50, R66; KTD12, KTD20.

**Dependencies:** U1.

**Files:**
- Create: `src/Party/Application/Settings/PartySettingDefinitions.php`, `src/Party/Application/Service/HostingEligibility.php`, refusal exceptions under `src/Party/Application/Exception/`
- Modify: `config/services.yaml` (only if the provider tag needs it)
- Test: `tests/Unit/Party/Application/`, `tests/Functional/Controller/PartySessionCreationTest.php`

**Approach:**
1. Define the six settings with groups, bounds and value labels; the user settings follow `VideoSettingDefinitions`.
2. `HostingEligibility` answers false for guests and for `party.may_host` off.
3. Creation checks `party.enabled` and `party.max_concurrent` under a transaction advisory lock; each join checks `party.max_members` (R66).
4. Give each R39 refusal its own exception with a code, mapped once for HTTP and once for the socket (KTD20).

**Patterns to follow:** `src/Transcode/Application/Settings/TranscodeSettingDefinitions.php`, `src/UserPreference/Application/Settings/VideoSettingDefinitions.php`.

**Test scenarios:**
- Defaults: parties on, `party.may_host` on for a new ordinary user, `party.count_in_history` on.
- A user with `party.may_host` off is refused with the "may not host" code.
- A guest with `party.may_host` explicitly on is still refused.
- With parties off, create, join, ask and add are refused with the "switched off" code, and a running party's play command still works (R66).
- Two concurrent creates when one slot under `party.max_concurrent` remains: exactly one succeeds.
- Lowering `party.max_members` below a running party's size refuses the next join and removes nobody.

**Verification:** The settings render in the admin settings panel from their definitions; every refusal code has a passing test.

### U3. Timeline, steering and sync protocol

**Goal:** The server owns one party timeline that commands, deadlines and member reports move, and that every client can follow.

**Requirements:** R10, R16, R19–R22, R24–R26, R31 (tail), R60, R61; KTD2, KTD4, KTD7 (server side), KTD20; F4, F5; AE3, AE4, AE10.

**Dependencies:** U1, U2.

**Files:**
- Create: the timeline settle step and commands for play, pause, seek, skip, start, cancel countdown, shared control, wait for everyone, step out, return, report and clock sample under `src/Party/Application/`
- Create: `src/Party/Interface/Controller/PartyPlaybackController.php` (HTTP equivalents of the socket commands, for native apps)
- Modify: `src/Shared/Interface/Controller/WebSocketController.php` (replace the `party.*` arms with the table in High-Level Technical Design)
- Remove: `src/Party/Infrastructure/PlaybackSynchronizer.php` and the old Start, Pause, Seek and SyncPlayback handlers
- Test: `tests/Unit/Party/Domain/PartyTimelineTest.php`, `tests/Unit/Party/Application/CommandHandler/`, `tests/Functional/Party/PartyLiveRoomWiringTest.php`

**Approach:**
1. Implement settle as a pure function of state and the database instant, so a test can drive it with fixed instants.
2. Lock, settle, apply, advance the revision, recompute `deadline_at` (KTD2), and record the request ID with its resulting revision for idempotent replay.
3. A command from a member without control steps that member out (R20); with shared control it steers the party.
4. Item start: hold at 0 until every following member reports loaded or 10 s pass (R61); stepped-out members return on an item change.
5. Wait for everyone: a buffering report from a following member starts a hold of at most 30 s, at most one full hold per member per item.
6. Reports renew the lease (KTD4) and store sync health; settle marks members with expired leases away and applies the away-host and abandon rules (R60).
7. Item end comes from the item's catalogue duration. The duration columns are nullable, so an item without one ends when a following member reports that its media ended. A countdown uses the kind's starting value (R16).

**Execution note:** Implement the settle step test-first with fixed instants; every deadline kind gets a test before the handlers use it.

**Patterns to follow:** `JoinPartySessionHandler` (lock, then events after commit), `docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md` (transitions in the causing request).

**Test scenarios:**
- Covers AE3. A pause from a member without control steps that member out and leaves the party playing; with shared control on, the same pause pauses the party.
- Covers AE4. With wait for everyone on, a buffering report holds the party; at 30 s settle resumes it and the member shows catching up; a stepped-out member's buffering starts no hold.
- Covers AE10. Cancelling a countdown leaves the party idle on the finished item; a start by someone with control starts the next item.
- A replayed command with the same request ID returns the same revision and changes nothing.
- Two seeks under shared control in the same second: both serialize and the second wins.
- Item start proceeds when all following members report loaded, or after 10 s with one member still loading.
- A lease expiry 60 s after the last report marks the member away, and an away host's role passes to the earliest-joined eligible member.
- With no eligible member left while playing, the party enters the tail and ends at the item's end; while paused it ends at once.
- A party with no live lease for 10 minutes ends with its recap, with no request between the last report and the end.
- An item without a catalogue duration ends when a following member reports that its media ended, and the countdown starts.
- The jam countdown starts at 3 s and the watch-party countdown at 10 s.

**Verification:** The timeline unit suite and the live-room wiring test pass; the old host-only playback handlers and the synchronizer are gone.

### U4. Live delivery and the party reconciler

**Goal:** Every party change reaches the members' sockets, whichever process made it.

**Requirements:** R8, R9, R32, R47, R57, R60; KTD3, KTD11.

**Dependencies:** U3.

**Files:**
- Modify: `src/Shared/Application/Port/LivePartyRoomsPortInterface.php`, `src/Shared/Infrastructure/Swoole/SwooleLivePartyRooms.php`, `src/Party/Infrastructure/EventListener/LivePartyRoomListener.php`
- Create: `src/Party/Infrastructure/Swoole/PartyRoomReconciler.php`
- Test: `tests/Unit/Shared/Infrastructure/Swoole/SwooleLivePartyRoomsTest.php`, `tests/Unit/Party/Infrastructure/Swoole/PartyRoomReconcilerTest.php`, `tests/Functional/Party/PartyLiveRoomWiringTest.php`

**Approach:**
1. Add a revisioned state broadcast and per-user notices to the port, implemented with `WebSocketPusher::push` and kept a no-op outside an HTTP worker.
2. The reconciler keeps the last pushed revision per party in worker-0 memory; on start it pushes every live party once.
3. Room membership is compared with live participant rows; a socket whose user left gets the notice for the recorded reason and leaves the room.
4. "Party ended" goes out as a notice before the room closes, replacing today's silent `close()`.

**Patterns to follow:** `src/Auth/Infrastructure/Swoole/RevokedSocketReconciler.php`, the `liveSockets()` helper in `PartyLiveRoomWiringTest`.

**Test scenarios:**
- A command in a web worker pushes `party.state` to every room socket at once.
- A member removed by a console process receives the "removed by an administrator" notice and leaves the room within one reconciler tick.
- A deadline that falls due with no request is settled and pushed by the reconciler.
- A lone member's reports stop during playback; the member turns away when the lease expires and the party ends 10 minutes later, with no request in between.
- While the server drains, the reconciler skips its tick.
- An overlapping tick is skipped with a warning.
- A client that reconnects receives the current state over HTTP regardless of missed pushes.

**Verification:** The reconciler and wiring tests pass, and the reconciler is cleared on worker stop.

### U5. Queue and starting parties

**Goal:** Parties start from an item or from current playback, and members fill a queue that the host curates.

**Requirements:** R1, R2, R12–R17; KTD1, KTD20; F1, F4.

**Dependencies:** U3, U4.

**Files:**
- Modify: `src/Party/Application/Command/CreatePartySessionCommand.php` and its handler, `src/Party/Interface/Controller/PartySessionController.php`, `src/Party/Interface/Request/CreatePartySessionRequest.php`
- Create: add, reorder, remove and skip commands with handlers; `src/Party/Interface/Controller/PartyQueueController.php`; a Party port over Catalog visibility and episode successors
- Test: `tests/Functional/Controller/PartySessionCreationTest.php`, `tests/Functional/Controller/PartyQueueTest.php`

**Approach:**
1. Create takes a kind-matching item (video, episode, song or album) or the caller's current playback (item, position and queue). Create runs the same visibility check as an add on the starting item and on every imported item: an invisible starting item answers 404, and invisible imported items stay out of the queue. This replaces the host access check that KTD1 removes, because the grant (KTD5) serves whatever the queue holds. A party created from current playback starts with its item already playing, so R24's ready check, which precedes a first item's start, does not apply and members join at the live position (R10).
2. Adds check the adder's own visibility through Catalog ports and expand an album into its songs in order; the queue is capped at 500 items.
3. A party started from an episode queues the series' following episodes once, at creation, through `MemberViewingReadInterface::successor` with the host's scope, up to the queue cap (R15). The host removes those they do not want.
4. Each item stores the display snapshot the recap needs (title, artist or series, artwork reference, adder's name).
5. Follow-up found while integrating U5: `MemberViewingReadInterface::successor` is the member's "next unwatched" lookup, so a party started from an episode skips episodes the host has already watched. The following episodes are the series' next episodes in order within the host's scope, whatever the host has watched; give the queue a lookup that does not filter by watched state.

**Patterns to follow:** `src/Session/Application/Service/EpisodeAdvance.php` (successor lookup), the existing request DTOs with `#[MapRequestPayload]`.

**Test scenarios:**
- Starting from season 2 episode 3 queues episodes 4 onward, in order, and adds no more as they play.
- A create that names a video, or imports a current-playback song, that the creator cannot see does not queue it, and a sign request for that item that names the party is refused.
- Starting from current playback keeps the item, position and queue and enters playing without a ready check.
- A member adds a song they can see; the item records them as its adder.
- Adding an item the adder cannot see answers 404, and a song added to a watch party answers 422.
- A repeated add with the same request ID adds once.
- A member cannot reorder or remove; the host can reorder, remove and skip.
- An unavailable queued item is skipped when its turn comes and stays in the recap as unavailable.
- When the last item ends, the party stays open and idle.

**Verification:** Queue and creation functional tests pass; the OpenAPI document describes the new create and queue routes.

### U6. Joining, invitations, requests and membership

**Goal:** The link admits invited people, lets others ask, and keeps membership, bars, the one-party rule and host succession correct.

**Requirements:** R3–R10, R30–R33, R58, R59, R60, R65; KTD4, KTD11, KTD18, KTD20; F1, F3; AE1, AE5, AE8, AE12, AE13.

**Dependencies:** U3, U4, U5.

**Files:**
- Modify: `src/Party/Interface/Controller/PartySessionController.php` (link preview, join, leave, and the caller's pending invitations), `src/Party/Interface/Controller/PartyInvitationController.php` (revoke withdraws only), `src/Party/Interface/Controller/PartyMemberController.php` (remove, transfer)
- Create: `src/Party/Interface/Controller/PartyJoinRequestController.php`, `src/Party/Interface/Controller/PartyPeopleController.php`, the Auth directory contract and its implementation
- Modify: `src/Notification/Domain/ValueObject/NotificationCategory.php`, `src/Notification/Domain/Service/EventCategoryResolver.php`, `src/Notification/Application/Service/NotificationContentResolver.php`, `src/Notification/Application/Handler/SeedDefaultPreferencesHandler.php`, `translations/notification+intl-icu.{en,da,th}.yaml`
- Test: `tests/Functional/Controller/PartySessionAccessTest.php` (rewritten), `tests/Functional/Controller/PartyInvitationTest.php`, `tests/Functional/Controller/PartyJoinRequestTest.php`, `tests/Functional/Controller/PartyHostActionsTest.php`

**Approach:**
1. The link preview answers the viewer's status (member, invited, can ask, requested, barred with the bar's source, ended with or without a recap) with only the host's display name and kind for non-members (R7).
2. A join or create by a user who is live in another party is refused with a leave-first code (R59); the web app asks, leaves, then joins. The partial unique index from U1 turns a concurrent second join into the same refusal. A join to the party the user is already in moves the follow role to the joining device (KTD4).
3. Join requests: one pending per party and user; the requester can cancel; a request lapses after 15 minutes or at party end; admission is refused when the party is full; a host's invitation settles a pending request as admitted.
4. Bars follow R65; a host's invitation lifts a host's bar.
5. Succession on leave, removal or away picks the earliest-joined live member who may host (U2); with none, the timeline's tail rule applies (U3).
6. Invitation and admission create Party notifications; the category defaults to in-app and push.
7. Fix the invitee insert race by locking the invitee's user row `FOR KEY SHARE` before the insert, so a concurrent deletion answers 404.
8. A read of the caller's pending invitations on live parties (host name, kind, party public ID) feeds the invitations view that guest setup lands on (R43, U17).
9. Host transfer, removal and the revoke of a live member take a timeline turn, so the revision advances and the room receives the new host and member list. Found while integrating U4: `TransferHostHandler` and `RevokePartyInvitationHandler` bypass `PartyTimelines`, so neither the listener nor the reconciler pushes their change.
10. A join, and a create, locks the joining user's row `FOR SHARE` before it inserts the participation, so a concurrent disable or delete (which holds the user row `FOR NO KEY UPDATE` while account departure runs) either sees the new participation or waits for it. Found while integrating U9: `FOR KEY SHARE` from the foreign key does not conflict with `FOR NO KEY UPDATE`, so an in-flight join can stay live after the disable, or vanish in the delete's cascade without a turn.

**Patterns to follow:** `JoinPartySessionHandler`, `PartyFixtures` in `tests/Functional/Party/`.

**Test scenarios:**
- Covers AE1. An invited user joins from the link; an uninvited user's preview shows the host's name, "watch party" and Ask to join and nothing else; after a decline the preview shows declined and asking is refused.
- Covers AE5. With host Anna, guest Cleo, then Ben who may host, Anna's leave makes Ben host; with only Cleo and a user without the permission left, the party enters the tail.
- Covers AE8. A super admin's removal bars the member; the host's invitation of that user is refused; the user's preview says removed by an administrator.
- Covers AE12. A join from a second device moves the follow role; a join to a second party is refused with the leave-first code, and succeeds after the user leaves the first.
- Two concurrent joins by one user to two parties: one succeeds and the other gets the leave-first code.
- The pending-invitations read lists live parties that invited the caller and omits ended parties and withdrawn invitations.
- Covers AE13. An away host's role passes after 60 s; the party ends after 10 minutes with nobody connected.
- A request lapses after 15 minutes and can be made again.
- Admitting into a full party is refused with the "full" code.
- Revoking an unaccepted invitation withdraws it without a bar; the user can still ask.
- The people search answers at most 10 enabled, unexpired accounts by display name from two characters, never email, and refuses users who may not host.
- Deleting the invitee between lookup and insert answers 404, not 500.
- Ending the party while a join is in flight: the join either completes before the end or is refused as ended, and no live participant remains on an ended party.

**Verification:** The rewritten access tests and the new request tests pass; `src/Party/README.md` invariants are updated in U21.

### U7. Party playback grant and per-party slots

**Goal:** Members play what the party plays from libraries they cannot see, nothing else, and a party never holds more transcode slots than its limit.

**Requirements:** R27, R39, R44, R48; KTD5, KTD6, KTD20; AE2, AE11.

**Dependencies:** U5, U6.

**Files:**
- Create: `src/Party/Application/Port/PartyPlaybackGrantPortInterface.php` and its implementation; `src/Party/Interface/Controller/PartyItemController.php` (item display and artwork)
- Modify: `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php`, `src/Transcode/Interface/Controller/StreamSigningController.php`, `src/Transcode/Interface/Controller/TranscodeSessionController.php`, `src/Transcode/Infrastructure/Transcode/LiveDeliveryAccessAdapter.php`, `src/Transcode/Infrastructure/Transcode/CompletedVideoDeliveryAdapter.php`, `src/Transcode/Infrastructure/Subtitle/SubtitleAssetDelivery.php`, `src/Transcode/Infrastructure/Transcode/TranscodeStreamingService.php`, `src/Transcode/Infrastructure/Transcode/EncodePresentationAdapter.php`, the transcode session share service, `src/Media/Application/Service/PlaybackMediaAccess.php`, `src/Media/Application/Service/DeliveryDecisionService.php`, `src/Media/Interface/Controller/StreamController.php`, `src/Media/Interface/Controller/OriginalMediaController.php`, `src/Catalog/Interface/Controller/VideoPlaybackInformationController.php`
- Create: a migration adding the party and party item references to transcode sessions and jobs
- Modify: `deptrac.yaml` only if the layer rules need the port allowed for Transcode, Media or Catalog
- Test: `tests/Functional/Party/PartyPlaybackGrantTest.php`, `tests/Functional/Party/PartyTranscodeSlotTest.php`

**Approach:**
1. Add an optional party context to the delivery and sign request DTOs and to the track, original-file and completed-video URLs, signed with today's lifetimes; check the grant only after the library check fails, on every request (KTD5).
2. At each library-scoped read on the video path that KTD5 lists, use a scope that admits only the granted item's library when the grant passes.
3. Record the party and its item on sessions and jobs started under the grant; `LiveDeliveryAccessAdapter` re-checks the grant for the job owner on every fetch.
4. Count member playbacks of the current item and limit them under a party advisory lock taken after the per-user lock (KTD6).
5. A listener on leave, removal, party end and the timeline leaving an item cancels the affected party sessions through Transcode's existing cancel path.
6. The item route serves title, artist or series and artwork for current, queued and recap items to members only.

**Execution note:** Start with a failing functional test that a member without library access signs the current item through the party and is refused the same request without it.

**Patterns to follow:** `WatchMembershipPortInterface` (a Party port consumed by other contexts), `TranscodeSessionShare` (advisory-lock counting).

**Test scenarios:**
- Covers AE2. A guest with no library signs, streams and sees the artwork of a song another member added.
- The same sign request without the party is refused.
- A queued item can be signed; an item that is neither current nor queued is refused with the party named.
- After leaving, the next HLS segment fetch, completed-video fetch and original-file range request each fail.
- A removed member's track stream request with the party parameter fails.
- A member with no library access gets a delivery decision, the audio and subtitle track lists, and a selected subtitle for a party video.
- Covers AE11. With the slot limit at 2 and two members encoding, a third member's encode is refused with the "no stream is free" code, and the first two keep streaming.
- Two members starting encodes concurrently at one free slot: exactly one succeeds.
- One member's automatic start on a 1080p source admits all its quality tiers and holds one slot.
- A party at its slot limit moves to the next episode with every member encoding again; the finished episode's sessions end.
- A jam with five members uses no slots.
- Segment fetch latency with the grant check stays within the measured baseline of the unchanged path.

**Verification:** Grant and slot tests pass; requests that name no party behave as before (the existing Transcode and Media suites pass unchanged).

### U8. Party history and resume rules

**Goal:** Finished party items enter history for members who chose it, and no party playback writes a resume position.

**Requirements:** R28, R29; KTD14; AE6.

**Dependencies:** U3, U6.

**Files:**
- Create: `src/Party/Domain/Event/PartyItemCompleted.php`, an Activity listener that records party history
- Modify: `src/Party/Infrastructure/Doctrine/WatchMembershipLookup.php`, `src/Party/Application/Port/WatchMembershipPortInterface.php`, `src/Activity/Application/CommandHandler/RecordVideoProgressHandler.php`, `src/Activity/Interface/Controller/ActivityController.php` (song plays), `CONCEPTS.md` ("Resume position")
- Test: `tests/Functional/Party/PartyHistoryTest.php`, `tests/Unit/Activity/`

**Approach:**
1. The timeline's item-end settle records the event with the members following at that moment.
2. The listener reads `party.count_in_history` through `UserSettingsContractInterface` and the member's library scope, then writes through the existing watched-mark and play paths, so a watched mark clears the resume position as it does outside parties.
3. `isWatching` keys on the party's current item and covers songs.

**Patterns to follow:** `SetWatchedHandler` (marks, then clears positions), `NotificationBridgeSubscriber` (outbox-replayed events).

**Test scenarios:**
- Covers AE6. Anna (setting on) gets episode 3 marked watched and her 20:00 position cleared; Ben (setting off) is unchanged; a party stopped at 50 minutes changes no resume position.
- An item outside the member's own libraries writes nothing for that member.
- A member who stepped out or was away when the item ended gets nothing.
- A jam song that plays to its end enters the listening history of following members with the setting on.
- A stray video progress report from a member for the party's current item is dropped.
- A replayed event writes each mark once.

**Verification:** History tests pass; the CONCEPTS "Resume position" entry describes the new rule.

### U9. Account departure

**Goal:** Deleting or disabling an account, including guest expiry, takes that user out of their parties with succession and a notice, never by a silent cascade.

**Requirements:** R31, R44; KTD13; AE9.

**Dependencies:** U6.

**Files:**
- Create: `src/Shared/Application/Port/AccountDepartureParticipantInterface.php`, the Party implementation
- Modify: `src/Auth/Application/CommandHandler/User/DeleteUserHandler.php`, `src/Auth/Application/CommandHandler/User/DisableUserHandler.php`
- Test: `tests/Functional/Party/PartyAccountDepartureTest.php`

**Approach:**
1. Auth calls every tagged participant under the user lock before commit; Party takes the user out of each live party with reason "account deleted" or "access ended".
2. Succession and the tail rule run as for any leave. The participant writes rows only and pushes nothing; the reconciler (U4) delivers the notices after Auth commits (KTD13).

**Patterns to follow:** `LiveConnectionsPortInterface::closeForUser` (Auth calling a Shared port), `SuperAdminContinuity` (checks inside the delete transaction).

**Test scenarios:**
- Deleting the host's account passes the host role and pushes the departure; the party is not deleted.
- Disabling a member removes them with "access ended" and no bar; re-enabling lets them ask again.
- Covers AE9 (with U12). Guest expiry removes the guest with the access-ended notice.
- Deleting the last member's account ends the party and keeps its recap for the other former members.
- A failing participant rolls back the deletion.
- A disable whose revocation fails rolls back, and no member's socket is told the user left.

**Verification:** Departure tests pass; the ROADMAP host-deletion item is closed in U21.

### U10. Recap, save as playlist and retention

**Goal:** Members see what played, jams save as playlists, and ended parties disappear after 30 days.

**Requirements:** R34, R35; KTD16; AE2.

**Dependencies:** U6, U7.

**Files:**
- Create: the recap read on `PartySessionController` or a `PartyRecapController`; a save-as-playlist command through a Playlist application port; `src/Party/Application/Command/PurgeEndedPartiesCommand.php` with its handler; `src/Party/Interface/Console/PartyPurgeCommand.php`; a migration seeding the daily schedule; `docs-book/part-1-operator-guide/commands/app-party-purge.md`
- Test: `tests/Functional/Party/PartyRecapTest.php`, `tests/Integration/AdminCliParityTest.php` (command coverage)

**Approach:**
1. The recap is visible to anyone with a participant row, except removed members, for 30 days after the end; it lists played and skipped items with their snapshots and adders ("Former member" after deletion).
2. Saving keeps songs the saver can see and lists the rest as unavailable.
3. The purge deletes ended parties older than 30 days, never room parties, in bounded batches with the cancellation checkpoint.

**Patterns to follow:** `PurgeExpiredOAuthCodesCommand` and `app:oauth:purge-codes`.

**Test scenarios:**
- Covers AE2. Saving a recap with two songs the saver cannot see creates a playlist without them and marks them unavailable.
- A member who left before the end opens the link and sees the recap; a removed member and a never-member see "This party has ended".
- On day 31 the purge removes the party, and the link answers ended without a recap.
- A room party is never purged.
- `app:party:purge` and the scheduled job dispatch the same command.

**Verification:** Recap tests pass and the command has its docs page and parity coverage.

### U11. Super-admin party API and console

**Goal:** Super admins see every party and can end it or remove a member, from the API and the console alike.

**Requirements:** R46, R47, R49; KTD17; AE8, F6.

**Dependencies:** U6, U7.

**Files:**
- Create: `src/Party/Interface/Controller/AdminPartyController.php`, `src/Party/Interface/Console/PartyListCommand.php`, `PartyShowCommand.php`, `PartyEndCommand.php`, `PartyMemberRemoveCommand.php`, their pages under `docs-book/part-1-operator-guide/commands/`
- Modify: `docs-book/part-1-operator-guide/commands/README.md`, `tests/Integration/AdminCliParityTest.php`
- Test: `tests/Functional/Controller/AdminPartyTest.php`

**Approach:**
1. List and show return host, kind, current item, members, running time, slots in use (from U7's session tags) and, later, the room.
2. End and remove dispatch the same Application commands as the host's, with the administrator as actor and the "an administrator" notice.
3. Console commands use `AdminCommandSupport`, print the API `data` under `--json`, and confirm destructive actions; their notices reach members through the reconciler.

**Patterns to follow:** `src/Transcode/Interface/Console/TranscodeJobCleanupCommand.php`, `.agents/rules/admin-cli-parity.md`.

**Test scenarios:**
- A super admin lists a party without becoming a member; the members' state shows no new person.
- An ordinary administrator gets 403 on every route.
- Covers AE8. `app:party:member:remove` bars the member, and the notice names no administrator.
- Ending a party from the API pushes "party ended" and the recap becomes available.
- Slots in use match the party's live transcode sessions.

**Verification:** The parity test and command docs coverage pass.

### U12. Guest accounts and setup links

**Goal:** Super admins create guest accounts that friends set up from a one-time link, and that end at their expiry.

**Requirements:** R41–R45, R50, R64; KTD15, KTD16; F2; AE9, AE14.

**Dependencies:** U9.

**Files:**
- Modify: `src/Auth/Domain/Model/User.php`, `src/Auth/Domain/Model/UserState.php`, `src/Auth/Interface/Controller/AdminUserController.php`, `src/Auth/Interface/Controller/User/AuthController.php` (`/me` shows guest status and expiry), readers of `User::getEmail()`
- Create: a migration (nullable email, guest fields, `guest_setup_tokens`, the expiry schedule seed); create-guest, issue-link, extend and expire commands with handlers; `src/Auth/Interface/Controller/GuestSetupController.php`; console commands `app:user:guest:create`, `app:user:guest:link`, `app:user:guest:extend`, `app:user:guest:expire` with docs pages
- Test: `tests/Functional/Auth/GuestAccountTest.php`, `tests/Functional/Auth/GuestSetupLinkTest.php`, a credential race test modelled on `PasswordChangeSessionRevocationTest`

**Approach:**
1. A guest gets a display name, an expiry (day, week, month or never), optional libraries through `GrantLibraryAccessCommand`, no roles beyond `ROLE_USER`, no hosting (U2), and the verified marker that `User::createByOperator` sets (KTD15).
2. Tokens: 32 random bytes, stored as a SHA-256 hash, one outstanding per user, 24 h.
3. Setup endpoints: inspect, passkey options and registration authorized by the token, and password with an email address. Each runs one transaction that locks the user, spends the token, writes the credential and issues the first session through `TokenPairIssuer` (KTD15).
4. A password guest's email is held as pending and sent the verification link, as `ChangeOwnEmailHandler` does; the setup response is the same whether or not the address is taken.
5. Issuing a link to a guest who already has a credential removes their credentials and advances the epoch in the issuing transaction (R64).
6. The expiry command disables expired guests through `DisableUserHandler`, which reaches U9.

**Execution note:** Write the race test first: two concurrent redemptions of one token, and a redemption racing a reissue.

**Patterns to follow:** `PasswordResetTokenRepositoryInterface` and `ResetPasswordHandler` (token contract, redemption and change in one transaction), `ChangeOwnEmailHandler` (pending address), `User::createByOperator` (verified marker), `PasskeyLoginController` (session issuance after a passkey), `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md`.

**Test scenarios:**
- Covers AE14. Inspecting a token spends nothing; a passkey setup signs the friend in and spends it; a second use answers "used".
- A token older than 24 h answers "expired"; a new link invalidates the old one.
- Two concurrent redemptions of one token: one session, one refusal, and the losing redemption leaves no passkey or password on the account.
- Issuing a new link to a guest with a passkey removes the passkey and ends their sessions at once.
- Newly set-up passkey and password guests each reach a party route and the WebSocket ticket route without `email_unverified`.
- Password setup without an email address is refused. Setup with a taken address answers the same as with a free one; password sign-in with the address works only after its verification link is used.
- Covers AE9. The expiry command disables a guest whose expiry has passed and removes them from their party.
- Assigning an admin role to a guest is refused.
- An email-less guest gets in-app and push notifications and no email.
- An expired guest's sign-in gets the same answer as a disabled account.

**Verification:** Guest tests and the race test pass; PHPStan passes on `src/Auth`.

**Phase B: web (U13–U20)**

### U13. Web party client core

**Goal:** The web app speaks the party protocol, keeps party state in a store that is never persisted, and measures its clock offset.

**Requirements:** R57; KTD7 (clock), KTD11.

**Dependencies:** U3–U7.

**Files:**
- Modify: `ui/web/src/shared/api-client/gen/` (regenerated)
- Create: `ui/web/src/features/party/services/party-socket.ts`, `party-clock.ts`, `ui/web/src/features/party/stores/party-store.ts`, `ui/web/src/features/party/hooks/use-party.ts`, `ui/web/src/features/party/live-descriptors.ts`
- Modify: `ui/web/src/shared/live/descriptors.ts`, the live coverage registry
- Test: `ui/web/src/features/party/__tests__/`

**Approach:**
1. The socket client retains `authenticatedTransport` and subscribes like `playback-session-coordinator.ts`, reloads state over HTTP on every open, and drops states older than the stored revision.
2. Every new read hook gets a `demand` coverage entry in the same unit.

**Patterns to follow:** `ui/web/src/features/session/services/playback-session-coordinator.ts` (transport use), `ui/web/src/shared/live/ownership` guards.

**Test scenarios:**
- The clock keeps the lowest round-trip sample of the last 8 and resamples after a reconnect.
- A state with an older revision than the stored one is ignored.
- A reconnect reloads party state over HTTP.
- Signing out clears the party store.
- The live coverage census passes with the new hooks.

**Verification:** `generate:check`, typecheck, lint and the party unit tests pass.

### U14. Party playback controller

**Goal:** A member's player follows the party within the sync bound, steps out and back, and leaves their own playback untouched.

**Requirements:** R10, R18–R23, R59, R61, R62; KTD7, KTD8; F5; AE3, AE7, AE12.

**Dependencies:** U13.

**Files:**
- Create: `ui/web/src/features/party/services/party-playback-controller.ts`, `party-sync-engine.ts`
- Modify: `ui/web/src/features/player/hooks/use-audio-playback.ts`, `ui/web/src/features/player/stores/player-intent-actions.ts`, `ui/web/src/features/player/components/NowPlayingBar.tsx`, `ui/web/src/features/session/services/playback-session-coordinator.ts` (fence), `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx`, `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts`
- Test: `ui/web/src/features/party/__tests__/party-sync-engine.test.ts`, `ui/web/src/features/party/__tests__/party-playback-controller.test.ts`, `ui/web/src/features/player/hooks/__tests__/`

**Approach:**
1. Media for party items comes from delivery and signing with the party named (U7) and the tab's existing request ID.
2. The sync engine applies KTD7's tiers; seeks go through `useBaanderPlayer`'s restore path, never a bare `currentTime` write.
3. While following: the snapshot mirror, the local fence and the transport routes defer to the controller; personal playback is paused through `requestPlayback` on join; leaving releases them (KTD8).
4. A pause or seek without control, including one from the operating system, steps the member out; Back to the party re-seeks.
5. Play on other media prompts per R62; the join tap resumes the `AudioContext`.
6. On `visibilitychange` and `pageshow` the controller resyncs the clock and the position.
7. When `party.state` names another device as this member's following device, the controller stands down on this tab and shows "Playing on another device" with "Play here", which joins again from this tab (R59).
8. Measure how precisely a seek outside the buffer lands on transcoded HLS against a preview, and record it (KTD7).
9. Server, built ahead of this unit: each member in `party.state` and the member list carries their following device (`PartyMemberResource`), which step 7 reads; until then the web client cannot tell which device follows.
10. A member whose stream start the server refuses with `party_no_stream_free` reports the sync health `no_stream`, so every member's row shows them without a stream (R25). Server: `SyncHealth` gains `no_stream`, which never starts a buffering hold, and the participants' sync health constraint accepts it.

**Execution note:** Prove the stand-down first: a test that a personal snapshot change does not pause party audio.

**Test scenarios:**
- A personal snapshot change while following does not pause the party's audio.
- Drift of 0.3 s nudges the rate within the cap; drift of 2 s seeks once and then nudges.
- A 0.9 s video drift after a stall returns within 0.5 s in 5 s.
- Covers AE12. When another device takes the follow role, this tab stops playing and shows "Playing on another device"; Play here makes it the following device again.
- Joining within the last second of an item lands through the tail path without hanging.
- Covers AE3. A pause without control steps out locally and sends the step message.
- Covers AE7. Leaving a jam shows the personal queue at track 4, 1:12, paused.
- Starting an album during a jam asks before leaving and offers Add to party.
- Resuming a hidden tab resamples the clock and corrects the position.
- With no party followed, the existing player tests pass unchanged.

**Verification:** Unit tests pass; the HLS seek measurement is recorded in the checkpoint.

### U15. Party panel, chip and phone sheet

**Goal:** Members see who is there, the queue and its countdown, and the host sees requests and controls, in the context panel, a chip and a phone sheet.

**Requirements:** R3, R8, R12, R14, R16, R21, R24–R26, R30, R32–R40, R58, R60; KTD10; F1, F3, F5.

**Dependencies:** U13.

**Files:**
- Create: `ui/web/src/features/party/components/PartyPanel.tsx`, `PartyMemberRow.tsx`, `PartyQueue.tsx`, `PartyJoinRequests.tsx`, `PartyHostControls.tsx`, `PartyReadyCheck.tsx`, `PartyCountdown.tsx`, `PartyInvite.tsx`, `PartyRecap.tsx`, `PartyChip.tsx`, `PartySheet.tsx`
- Modify: `ui/web/src/features/layout/components/ContextPanel.tsx`, `ui/web/src/features/layout/stores/context-panel-store.ts`, `ui/web/src/features/settings/hooks/use-layout-preferences.ts`
- Test: `ui/web/src/features/party/components/__tests__/`

**Approach:**
1. Shared primitives and type roles only; names and titles through `ContentText` with `element`; the panel stays flat (R40).
2. The queue virtualizes past 50 items; the countdown reuses `EpisodeAutoplayNotice`'s shape.
3. Host controls render only for the host. The controls that the shared-control switch hands over render for everyone, with a note that while the switch is on, everyone's pause steers the party.
4. Host controls include handing over the host role, removing a member and ending the party, each behind a confirmation; every member has Leave; member rows show away (R60). The recap offers Save as playlist in a jam and marks unavailable songs (R35).
5. While the panel is closed, the host's chip shows the count of pending join requests, and a new request raises a toast whose action opens the panel or sheet, so a request never waits unseen (R8).
6. The queue reorders through the shared `dnd-sortable` component, whose keyboard sensor gives hosts a non-pointer path.
7. A polite live region announces join requests, joins, leaves, stepping out and the start of a countdown, but not every sync-state change.
8. While the socket reconnects, the panel keeps the last state with a "Reconnecting" note instead of going blank; an empty queue offers Add to party.
9. The `party` tab is excluded from the saved layout preference; below 1024px the party opens as a sheet on the shared `sheet.tsx` primitive (KTD10).
10. Server, built ahead of this unit: each member in `party.state` and the member list carries a display name, and the account's own other sockets hear a notice when it leaves a party voluntarily or joins one from another device, so an open tab neither shows a party it left nor misses one it joined.

**Patterns to follow:** `ContextPanel.tsx` tab pairs, `ui/DESIGN.md` loading, error and empty states.

**Test scenarios:**
- A member never sees admit, decline, reorder, remove, skip, shared-control or wait switches.
- Each of the six member states renders its label.
- A join request appears for the host and disappears after admit or decline.
- Saving the layout with the party tab open stores the previous tab.
- At 1023px the party opens as a sheet; at 1024px as the panel.
- A join request arriving with the panel closed raises the host's chip count and a toast.
- Hand over, remove and end ask for confirmation; Leave leaves; an away member's row says away.
- A keyboard-only host reorders and removes a queued item.
- A socket drop keeps the last party state visible with the reconnecting note.
- A long Thai party member name fits the row without clipping glyph ink.

**Verification:** Component tests and `test:typography` pass.

### U16. Watch-party stage

**Goal:** A watch party plays in the main area beside the panel, and keeps playing as a small picture while the member browses.

**Requirements:** R36, R37, R62, R63; KTD9.

**Dependencies:** U14, U15.

**Files:**
- Create: `ui/web/src/features/party/components/PartyStage.tsx`, `PartyPicture.tsx`
- Modify: `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx`, `ui/web/src/features/catalog/stores/video-presentation-store.ts`, `ui/web/src/features/layout/routes.tsx`
- Test: `ui/web/src/features/party/components/__tests__/PartyStage.test.tsx`

**Approach:**
1. The party route is the party link, `/party/{publicId}` (U17). For a member of a watch party it shows the stage in the main area; for a member of a jam it opens the party panel over the library home.
2. The stage and the picture are presenters of the one off-DOM video host, so moving between them never reloads the video.
3. Full screen targets the stage; the chip opens the panel over the full-screen video.
4. Below 1024px the sheet opens at a peek height that leaves the stage visible; the picture appears in the sheet only while the member browses away.
5. Closing the stage steps the member out (R62).

**Test scenarios:**
- Navigating to an album page moves the video into the panel picture without a reload.
- Returning to the party route moves it back to the stage.
- Closing the stage steps the member out and Back to the party restores the stage.
- Personal playback still opens the cinema overlay.
- At phone width the stage and the sheet show together, with the video visible above the sheet's peek.

**Verification:** Stage tests pass; personal video playback tests pass unchanged.

### U17. Entry points and the party link

**Goal:** Parties start from menus and the player, items join the queue from menus, and the party link handles every viewer status.

**Requirements:** R1–R10, R13, R39, R43, R59; KTD8, KTD20; F1, F3.

**Dependencies:** U13, U15.

**Files:**
- Modify: `ui/web/src/features/catalog/components/menus/SongContextMenu.tsx`, `AlbumContextMenu.tsx`, `ui/web/src/features/catalog/hooks/use-context-actions.tsx`, `ui/web/src/features/movies/hooks/use-movie-item-actions.ts`, `ui/web/src/features/tv/pages/TVDetailPage.tsx`, `ui/web/src/features/tv/components/SeasonTabs.tsx`, `ui/web/src/features/player/components/NowPlayingBar.tsx`, `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx`, `ui/web/src/features/layout/routes.tsx`, the notification item's actions, `ui/DESIGN.md` (context-menu pointer)
- Modify: `ui/web/src/features/notification/api/notification-api.ts`, `ui/web/src/features/notification/category-colors.ts`
- Create: `ui/web/src/features/party/pages/PartyLinkPage.tsx`, `PartyInvitationsPage.tsx`, `ui/web/src/features/party/refusal-messages.ts`
- Test: menu tests under `ui/web/src/features/catalog/components/menus/__tests__/`, `ui/web/src/features/party/pages/__tests__/`

**Approach:**
1. Start actions appear only for users who may host; Add to party appears only while following a party of the item's kind.
2. The link page renders the preview statuses from U6, with sign-in return-to through the existing `ProtectedRoute`. After Ask to join it shows a pending state ("Waiting for Anna") with Cancel request, updated live to admitted or declined. On admission it shows a join control, whose tap is the gesture that starts playback at the live position (KTD8).
3. A join while the user is in another party asks "Leave the party to join this one?" and, on confirmation, leaves and then joins (R59).
4. The invitations view lists the caller's pending invitations from U6's read, each with Join.
5. Every refusal code maps to one message saying what happened and what to do next.
6. Point `ui/DESIGN.md` at the menus' real source, the files above.
7. Add the server's `party` notification category to the web notification client and its colours, so party invitations and requests show in the notification list with Join.
8. A party notification carries the party's public ID, so its Join opens the party's link, where a stale invitation shows its refusal. Server: `NotificationResource` returns the party for a party notification and null otherwise.
9. A guest account never sees Start actions: the web reads `guest` from the current user's profile, because the hosting setting reads true for a guest whom the server still refuses.

**Test scenarios:**
- A user without the permission sees no Start actions.
- Add to party appears for a song during a jam and not during a watch party.
- The link page shows Join for an invitee, Ask to join for others, declined or removed for barred users, and the recap or "This party has ended" after the end.
- Every refusal code renders its message.
- After Ask to join the page shows the pending state; Cancel withdraws the request; an admission in a jam shows the join control, and tapping it starts audio at the live position.
- Joining a second party asks to leave the first and joins only after confirmation.
- The invitations view lists pending invitations and opens a party on Join.
- A notification's Join opens the party; a stale one shows the refusal.

**Verification:** Menu and page tests pass.

### U18. History setting and the old party suppression

**Goal:** Users control party history from settings, and the client code that hid any party playback from history is gone.

**Requirements:** R28, R29; KTD14.

**Dependencies:** U8, U14.

**Files:**
- Create: `ui/web/src/features/settings/components/PartyHistorySetting.tsx`, `ui/web/src/features/settings/party-history.ts`
- Modify: `ui/web/src/features/settings/pages/SettingsPage.tsx`, `ui/web/src/features/catalog/hooks/use-video-viewing-reporter.ts`, `ui/web/src/features/catalog/services/video-viewing-reporter.ts`, `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx` (autoplay check), `ui/web/src/features/session/live-coverage.ts`
- Test: `ui/web/src/features/catalog/hooks/__tests__/use-video-viewing-reporter.test.tsx`, `ui/web/src/features/catalog/components/__tests__/VideoPlaybackRuntime.test.tsx`

**Approach:**
1. The setting follows `EpisodeAutoplaySetting`, in a new Party section, with a description saying party items from other libraries are not recorded.
2. Remove the party preflight from the viewing reporter: party tabs never report (U14), and personal playback reports as usual.
3. Episode autoplay checks the party store instead of the party index read.

**Test scenarios:**
- Toggling the setting writes `party.count_in_history`.
- Personal playback of a video reports progress whether or not a party exists elsewhere.
- Episode autoplay is off while the tab follows a party and on otherwise.

**Verification:** Updated tests pass and the live coverage census passes.

### U19. Admin party, guest and hosting UI

**Goal:** Super admins oversee parties, create guest accounts with their setup links, and set the hosting permission.

**Requirements:** R41, R42, R45–R50; KTD12, KTD17; F2, F6.

**Dependencies:** U11, U12, U13.

**Files:**
- Create: `ui/web/src/features/admin/pages/AdminPartiesPage.tsx`, `ui/web/src/features/admin/components/parties/`, `ui/web/src/features/admin/components/users/CreateGuestDialog.tsx`, `GuestSetupLinkDialog.tsx`, a super-admin route guard
- Modify: `ui/web/src/features/admin/components/layout/AdminSidebar.tsx`, `ui/web/src/features/layout/routes.tsx`, `ui/web/src/features/admin/components/users/UserRowActions.tsx`, `RoleBadge.tsx`, the admin live descriptors
- Test: `ui/web/src/features/admin/**/__tests__/`

**Approach:**
1. The parties page is `superAdminOnly` in the sidebar and behind a route guard that redirects ordinary admins.
2. The guest dialog offers day, week, month or never and the library picker from `LibraryAccessDialog`; the link shows once, with a copy action and a note that it works once and for 24 hours.
3. User rows show a guest badge with expiry, extend, new link and the hosting toggle.

**Test scenarios:**
- An ordinary admin typing the parties URL is redirected and sees no sidebar entry.
- Creating a guest shows the setup link once; closing the dialog hides it for good.
- The hosting toggle writes `party.may_host` and is absent for guests.
- End and remove ask for confirmation and refresh the list.

**Verification:** Admin tests pass; the party settings render in `SystemSettingsPanel` without new UI.

### U20. Guest setup page

**Goal:** A friend sets up their guest account from the link and lands on their party invitations.

**Requirements:** R43, R64; KTD15; F2; AE14.

**Dependencies:** U12, U17.

**Files:**
- Create: `ui/web/src/features/auth/pages/GuestSetupPage.tsx`, `ui/web/src/features/auth/hooks/use-guest-setup.ts`
- Modify: `ui/web/src/features/layout/routes.tsx` (public route)
- Test: `ui/web/src/features/auth/pages/__tests__/GuestSetupPage.test.tsx`

**Approach:**
1. Read the token with `useFragmentToken`, which strips it from the address bar and history.
2. Inspect on load; offer passkey first and password with an email address second, reusing the WebAuthn helpers in `settings/utils/webauthn-utils`.
3. On success, navigate to the party invitations view.

**Patterns to follow:** `ui/web/src/features/auth/pages/ResetPasswordPage.tsx`.

**Test scenarios:**
- A valid token shows the display name and both setup choices.
- A used or expired token shows its message and a sign-in link.
- After passkey setup the page lands on party invitations.
- The token is gone from the URL after load.

**Verification:** Page tests pass.

**Phase C: end-to-end verification and documentation (U21)**

### U21. End-to-end gates and documentation

**Goal:** Browser checks prove the Success Criteria and the refusals, and the documentation describes the new party rules.

**Requirements:** Success Criteria, R39, R57; F2, F3, F5; AE1, AE3, AE4, AE7, AE11, AE13, AE14.

**Dependencies:** U1–U20.

**Files:**
- Create: `ui/web/tests/e2e/party/watch-party-sync.spec.ts`, `jam-three-members.spec.ts`, `guest-setup-to-sync.spec.ts`, `refusals.spec.ts`, `admin-intervention.spec.ts`, `late-join-tail.spec.ts`
- Modify: `ui/web/tests/e2e/live-updates/capacity-fixtures.ts` (several users, guests, libraries per user)
- Modify: `docs-book/part-1-operator-guide/media/watch-parties.md`, `docs-book/part-1-operator-guide/configuration/server-settings.md`, `docs-book/part-2-developer-guide/contexts/party.md`, `src/Party/README.md`, `CONCEPTS.md`, `ROADMAP.md`

**Approach:**
1. Multi-member checks follow `playback-destinations/browser-transfer.spec.ts`: one browser context per member, `expect.poll` on observed state, and pages left through `about:blank` before close.
2. Sync is measured from the members' reports stored on the server: steady drift over at least 60 s of playback, and the time back within bound after a join, a seek and a throttled stall.
3. The e2e config runs only `@firefox`-tagged tests in Firefox (`grep: /@firefox/`), so every party test except the passkey path carries `@firefox` in its title. The drift and reconvergence tests raise their timeout with `test.setTimeout`, as `playback-destinations/playback-timing.spec.ts` does, because the config's 45 s limit is shorter than the 60 s measurement.
4. No browser test completes a WebAuthn ceremony yet. The guest passkey path runs in Chromium on a virtual authenticator through the DevTools protocol; Firefox runs the guest password path.
5. Record the measured drift and reconvergence numbers, the calibrated constants and the manual iOS result (or that it was not run) in the checkpoint.

**Test scenarios:**
- Two members on a watch party stay within 0.5 s for 60 s and return within 5 s after a join, a seek and a stall.
- Three members in a jam stay within the bound.
- Covers AE14. A new guest goes from the setup link through passkey setup to in-sync playback (Chromium), and through password setup to in-sync playback (Firefox).
- Covers AE1, AE3, AE4, AE13 in browsers: asking and declining, stepping out, waiting, away host.
- Covers AE11. Each R39 refusal appears with its message.
- Covers AE7. Leaving a jam restores the personal queue paused.
- A member joining in the last second of an episode lands without hanging.

**Verification:** The party e2e suite passes against a fresh preview, with every `@firefox`-tagged test run in Firefox as well as Chromium; documentation passes `prose-fix`.

**Phase D: standing rooms (U22–U23)**

### U22. Standing rooms on the server

**Goal:** Regular groups get a permanent room link that opens the room's current party.

**Requirements:** R51–R56; KTD19.

**Dependencies:** U6, U10, U11.

**Files:**
- Create: a migration for `party_rooms` and `party_room_members`; room aggregates, commands and `src/Party/Interface/Controller/PartyRoomController.php`; console `app:party:room:list` and `app:party:room:delete` with docs pages
- Modify: join and preview handlers, `AdminPartyController.php`, the purge handler, `docs-book/part-1-operator-guide/media/watch-parties.md`, `docs-book/part-2-developer-guide/contexts/party.md`, `CONCEPTS.md` ("Party room" and the remembered invitee), `ROADMAP.md`
- Test: `tests/Functional/Party/PartyRoomTest.php`

**Approach:**
1. Only the owner starts a party in a room, one at a time, and only while they may host.
2. Room parties remember invitees; a host's or super admin's removal also drops the person from the remembered list, but a decline does not.
3. Deleting the owner's account deletes the room and its recaps; a running party in it continues under succession without a room.

**Test scenarios:**
- A remembered invitee joins a later party from the room link; others ask.
- The room link shows the owner, the room and "waiting" when no party runs, with no Ask to join.
- A second party in a running room is refused.
- A user who loses the hosting permission cannot start a party in their room.
- A super admin deletes any room; the page names each party's room.
- Room recaps survive the 30-day purge.

**Verification:** Room tests, parity test and docs coverage pass; the room documentation passes `prose-fix`.

### U23. Standing rooms in the web app

**Goal:** Owners create and manage rooms, and the room link works like a party link.

**Requirements:** R51–R55.

**Dependencies:** U22, U15, U17.

**Files:**
- Create: `ui/web/src/features/party/pages/PartyRoomPage.tsx`, room management components
- Modify: `ui/web/src/features/layout/routes.tsx`, `ui/web/src/features/party/components/PartyPanel.tsx`, the admin parties page
- Test: `ui/web/src/features/party/pages/__tests__/PartyRoomPage.test.tsx`

**Test scenarios:**
- The owner creates, renames and deletes a room, and removes a remembered person.
- The room link shows the waiting state, then the running party.
- Room recaps list the room's past parties.

**Verification:** Room page tests pass and the room e2e check added to the party suite passes in both browsers.

---

## Verification Contract

| Gate | Command | When |
|---|---|---|
| Focused backend tests | `bash scripts/test-functional-container.sh <test file>` | Each server unit |
| Unit and static-rule suites | `bash scripts/test-backend-container.sh --testsuite Unit,StaticAnalysisRules` | Each server unit |
| Full backend suites | `bash scripts/test-backend-container.sh` | Phase A boundary, after U22, and on the final result |
| PHPStan on changed PHP | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` | Before every commit with PHP changes |
| Import check | `composer check:imports` | Before every commit with PHP changes |
| Full static and backend gates, including Deptrac | `make ci` | Each phase boundary and the final result |
| API client freshness | `yarn --cwd ui/web generate:check` | After any OpenAPI change and before web commits |
| Web checks | `yarn --cwd ui/web typecheck`, `yarn --cwd ui/web lint`, `yarn --cwd ui/web test`, `yarn --cwd ui/web build` | Each web unit |
| Typography census | `yarn --cwd ui/web test:typography` | U15, U16, U19, U20 and the final result |
| Party browser checks | `make preview-up` in the background without a shell timeout, then `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless tests/e2e/party`; Firefox runs the `@firefox`-tagged tests | U21, U23 and the final result |
| Documentation | `prose-fix` audit on changed docs; `git diff --check` | U21 and every docs change |

Admin parity (`AdminCliParityTest`) and command docs coverage (`CommandDocsCoverageTest`) run inside the backend suites. Commit messages and `ROADMAP.md` entries state only checks the committer ran, attribute worker results, and name what was not run, per the verified-commit-claims skill.

---

## Definition of Done

- Every requirement R1–R66 and acceptance example AE1–AE14 is covered by a passing test named in a unit, or, for the iOS background behaviour, by a recorded manual check or an explicit "not run".
- The Success Criteria are measured in U21 in Chromium, and in Firefox for every `@firefox`-tagged check (all but the passkey path), and the measured drift, reconvergence times and calibrated constants are recorded in `ROADMAP.md`.
- `make ci`, the full backend suites, the web checks, the typography census and the party browser checks pass on the final result.
- The `ROADMAP.md` "Party invitations" open items are closed with their evidence: End under the party lock (KTD2, U6), host deletion (U9), the invitee insert race (U6), ended-party retention (U10), the join error mapping (KTD20) and the steer ordering (removed by KTD1).
- The documentation in the Documentation Plan is updated, and `CONCEPTS.md` matches the shipped behaviour.
- No abandoned-attempt code remains: the old synchronizer, host-only playback handlers, `transcodeJobId` steering and the client-side party suppression are removed, not left beside the new paths.
- `ce-simplify-code` ran at each phase boundary and `ce-code-review` ran on the feature, with its justified findings applied.
- Each unit is done when its test scenarios pass, its Verification line holds and the gates for its area pass.
