---
title: Watch parties and jams - Plan
type: feat
date: 2026-12-12
topic: party-experience
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Watch parties and jams - Plan

## Goal Capsule

- **Objective.** Signed-in friends, each on their own device, watch a movie or a run of episodes or share a music jam in sync after opening one pasted link; the host steers the party, and super admins see every party and set its limits.
- **Means.** Party screens in the web app's context panel, on server-held party rules that extend the video-only Party context to jams, a shared queue, ask-to-join links, guest accounts and super-admin controls. Standing rooms with permanent links follow as a later phase of this plan.
- **Product authority.** On 2026-12-12 the owner set the shape of this work in a brainstorm and confirmed its scoping summary the same day. The choices: conversation stays in Discord, a party is a jam or a watch party with a shared queue, guest accounts are created through a one-time setup link, a link admits invited people while others ask, the host steers and can share control, and each member decides whether party playback counts in their history. The owner also chose all four offered super-admin controls, the four optional extras, the context-panel layout, and one-off parties first with standing rooms as a later phase. The Product Contract governs behaviour.
- **Open blockers.** None.

---

## Product Contract

### Summary

A party is started from a movie, episode, album or song, or from what the user is already playing. It is a watch party for movies and episodes or a jam for songs, and everyone in it plays along on their own device in their usual player. The party itself lives in the app shell's context panel: who is there, an up-next queue that every member adds to and the host curates, join requests, and the host's controls. Super admins get an active-parties page, limits, a per-user hosting permission and guest accounts for friends without an account. Standing rooms give a regular group one permanent link.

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
- **A guest account is set up through a one-time setup link.** (session-settled: user-approved — chosen over an admin-set password and over host-created party seats: no password travels through Discord) Governs R42, R43.
- **A party grants playback of what it plays.** (session-settled: user-approved — chosen over requiring each member's own library access and over a per-party host switch: guest accounts work without library grants) Governs R27.
- **The link admits invited people, and others ask to join.** (session-settled: user-approved — chosen over invitations by name only and over a link that admits any account: a leaked link admits no one, and the host never has to look up names first) Governs R5–R9.
- **A non-member who opens the link learns only the host's name and the party kind.** That is enough to decide whether to ask, and it hides what is playing and who is there. Governs R7.
- **The host steers and can share control.** (session-settled: user-approved — chosen over letting anyone pause and over host-only steering at all times) Governs R19.
- **A member without control who pauses or seeks steps out.** Their own controls keep working, and they stop only their own playback. Governs R20, R21.
- **Each member decides whether party playback counts in their history.** (session-settled: user-directed — chosen over always counting and never counting) Governs R28.
- **Party playback never records a resume position.** A half-watched party movie must not overwrite where a member stopped on their own. Governs R29.
- **The host role skips to the next member who may host.** (session-settled: user-approved — chosen over ending the party at once and over a hostless party with shared control) Governs R31.
- **Super admins get oversight, intervention, limits and a hosting permission.** (session-settled: user-directed — the owner chose all four offered controls over any narrower set) Governs R46–R50.
- **Super admins see parties without being seen, and ordinary administrators see none.** A super admin's action on a party is announced; looking at the party is not. Governs R46, R47, R49.
- **The ready check, stepping out, sync health with Wait for everyone, and the recap are in scope.** (session-settled: user-directed — chosen from optional extras that the core does not need) Governs R21, R24–R26, R34, R35.
- **The party lives in the app shell's context panel.** (session-settled: user-directed — chosen over a player overlay and over a party room page after a layout sketch: the library stays in view while members add songs) Governs R36–R38.
- **One-off parties come first, and standing rooms are a later phase of this plan.** (session-settled: user-directed — chosen over deferring rooms to separate work and over rooms alone) Governs R51–R56.
- **An ended party's recap stays available to its members for 30 days, and a room keeps its recaps while it exists.** This sets the ended-party retention that `ROADMAP.md` lists as undefined. Governs R34, R55.
- **Only a room's owner starts parties in it.** Governs R52.

### Requirements

**Starting and inviting**

- R1. A user who may host (R50) can start a watch party from a movie's or episode's context menu, and a jam from a song's or album's context menu.
- R2. The player offers "Invite people", which turns the user's current playback into a new party of the matching kind and keeps the current item, position and queue.
- R3. A new party opens its panel (R36) with the party link ready to copy and the invite controls in view.
- R4. The host can invite signed-in users by name from the panel, and each invitee gets a Bånder notification with a Join action.

**Joining from the link**

- R5. Every party has a link that opens the party in Bånder; a signed-out opener signs in first and then lands on the party.
- R6. Anyone holding an invitation joins straight from the link.
- R7. Any other signed-in user who opens the link sees the host's display name, the party kind and "Ask to join"; the link reveals nothing else and admits no one.
- R8. The host sees each join request live in the panel and admits or declines it; admitting invites the person, who joins at once.
- R9. A declined person is told so and cannot ask again in that party.
- R10. A joiner starts at the party's live position, playing if the party is playing.

```mermaid
flowchart TB
  L[Someone opens the party link] --> S{Signed in?}
  S -->|no| SI[Sign in, then return to the link] --> E
  S -->|yes| E{Party still running?}
  E -->|no| R[Ended: recap for people who were in it]
  E -->|yes| I{Holds an invitation?}
  I -->|yes| J[Joins at the live position]
  I -->|no| X{Declined or removed in this party?}
  X -->|yes| N[Told why; cannot ask again]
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
- R16. When an item ends and another is queued, everyone sees a countdown, with 10 s as the starting value, and the next item then starts for everyone; the host can cancel the countdown.
- R17. When the last queued item ends, the party stays open with an empty queue, ready for anyone to add the next item.

**Playback and sync**

- R18. Joining a party sets the member's own queue and position aside, and leaving the party restores them.
- R19. Only the host plays, pauses, seeks and skips, until the host turns on "Everyone can control playback", which gives those controls to every member until the host turns it off.
- R20. A member without control who pauses, seeks or rewinds changes only their own playback, which steps them out of the party.
- R21. A stepped-out member's row says so, and "Back to the party" returns them to the live position.
- R22. Every member who has not stepped out follows the party's position automatically, within the bound in Success Criteria.
- R23. Each member keeps their own volume, equalizer, audio track and subtitle choice.
- R24. Before the first item starts, the panel shows a ready check of who has joined and who has finished loading; Start becomes available when everyone is ready, and the host can start anyway.
- R25. Each member's row shows whether they are in sync, catching up, buffering or stepped out.
- R26. The host can turn on "Wait for everyone", which holds playback while a member who has not stepped out buffers, for up to 30 s as the starting value; after that, playback resumes and that member catches up.

**Access and history**

- R27. While in a party, a member can play its current and queued items and see their titles and artwork, even from libraries they cannot otherwise see; the access covers nothing else and ends when they leave or the party ends.
- R28. Each user has a setting, "Count party playback in my history", on by default; while it is on, finishing a movie or episode in a party marks it watched for them, and jam songs enter their listening history.
- R29. Party playback never records a resume position for a member; a watched mark under R28 clears that item's resume position, as watched marks do outside parties.

**Host role and ending**

- R30. The host can hand the host role to a member who may host.
- R31. When the host leaves, the role passes to the earliest-joined member who may host; if none remains, the party plays to the end of the current item and then ends.
- R32. The host can remove a member, and a removed member cannot rejoin or ask to join that party.
- R33. The host can end the party.
- R34. When a party ends, every member sees a recap of what played and who added each item, and a member who opens the ended party's link within 30 days sees the recap again.
- R35. A jam's recap offers "Save as playlist", which keeps the songs the saver can see on their own and lists the rest as unavailable.

**Party interface**

- R36. The party lives in the app shell's context panel beside the video or the library and holds the people, the queue, join requests and the host's controls; members never see host-only controls.
- R37. While the panel is closed, a party chip with the member count sits on the footer console during a jam and on the video controls during a watch party, and it reopens the panel.
- R38. At phone widths (767px and narrower) the panel opens as a sheet.
- R39. Every refusal to start, join or keep playing in a party says what happened and what to do next: the party has ended or is full, the person was declined or removed, parties are switched off or at their limit, no stream is free, or the user may not host.
- R40. The party screens follow `ui/DESIGN.md`; the party panel stays flat, and the well stays with the footer centerpiece.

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

**Super-admin controls**

- R46. Super admins have an active-parties page listing each party's host, kind, current item, members, running time and transcode slots in use, which they see without joining or appearing in the party.
- R47. A super admin can end any party or remove any member, and the party sees a notice that an administrator did it.
- R48. Super admins set whether parties are on, the largest party size, how many parties may run at once, and how many transcode slots one party may use.
- R49. Ordinary administrators get no party controls and see no parties.
- R50. Each user has a "May host parties" permission, on by default for ordinary accounts and always off for guest accounts, which a super admin can change per user.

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
  - **Covered by:** R1–R5, R11, R12, R36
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

### Dependencies / Assumptions

- The work builds on the Party context (`src/Party`). Today a party is created from one `videoId`; only the host plays, pauses or seeks, through messages on the application WebSocket; invitations name users by public ID; and a party answers 404 to everyone outside it. Jams, the queue, ask-to-join, the playback grant, the super-admin view, guest accounts, the hosting permission and the history setting are new server behaviour.
- In-app notifications are stored and read over HTTP, not pushed, and only domain events mapped to a category produce one (`src/Notification/README.md:15-20`). Party invitations (R4) need such a mapping; join requests (R8) reach the host live through the party's WebSocket room.
- A confirmed disc backup's titles are bound to catalog videos, so a party plays a disc title as a video; authored disc menus are not shared in a party.
- The guest setup link (R42) can build on the one-time token mechanisms that password reset and email verification already use; no account-invitation mechanism exists.
- Capacity is bounded by transcode slots (`AGENTS.md`). Each member on an encode counts against their own session share (`transcode.sessions_per_user`, default 6), and R48 adds a limit per party.
- The app shell already has a right-hand context panel, 360px wide, with queue, lyrics, details and info tabs (`ui/web/src/features/layout/components/ContextPanel.tsx`).

### Outstanding Questions

**Resolve Before Planning**

- None.

**Deferred to Planning**

- Whether watch-party members at the same item and quality can share one transcode, and how that counts against the limit in R48.
- How the playback grant in R27 reaches stream signing and signed delivery URLs.
- How sync is measured for the Success Criteria bound, and whether the existing jitter compensation reaches it for audio.
- The open items under `ROADMAP.md` "Party invitations" sit in code this plan changes, so they go into its units: End reads its host unlocked, host-user deletion cascades without an end event, deleting an invitee mid-insert answers a foreign-key 500, and ended-party retention, which R34 and R55 now define.
- `ui/DESIGN.md:395` cites `docs/brainstorms/2026-05-14-catalog-redesign-requirements.md` for context-menu structure, and that file does not exist. The units that add the party menu entries (R1, R13) should point it at the menus' real source.
- The countdown (R16) and the "Wait for everyone" hold (R26) are starting values to calibrate.
- `CONCEPTS.md` "Resume position" says watch-party playback leaves personal progress unchanged. R28 and R29 change that for watched marks and listening history, so the entry changes with the implementation.

### Sources / Research

- `src/Party/README.md`: host-only steering, invite-only visibility and the WebSocket protocol.
- `docs-book/part-1-operator-guide/media/watch-parties.md`: the party workflow, size limits and per-viewer stream authorization.
- `CONCEPTS.md`: the "Watch parties" section, "Resume position" (watch-party playback leaves personal progress unchanged), "Watched state" and "Transcode session share".
- `ROADMAP.md`: the "Party invitations" section and the follow-up notes on transcode steering.
- `ui/DESIGN.md`: layout, the well, type roles, writing and motion rules.
- `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx:190-195`: episode autoplay is suppressed while the video is in an active party.
- `ui/web/src/features/player/stores/player-queue-slice.ts`: the browser-held music queue.
- `ui/web/src/features/admin/components/layout/AdminSidebar.tsx:140`: super-admin-only admin navigation.
- `src/Notification/README.md`: in-app notifications are stored, read over HTTP and produced only by mapped events.
- `src/Transcode/Application/Settings/TranscodeSettingDefinitions.php:17,65`: the per-user session share.
- `docs/plans/2026-11-01-1840-feat-playback-destinations-and-notifications-plan.md` and `docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md`: adjacent playback work.
- Layout sketch, machine-local and kept only while the temporary directory exists: `/tmp/compound-engineering-1000/ce-brainstorm-visual/party-ui-20261212/screens/001-party-layout.html`. The owner chose option A, the context panel. A missing sketch is not a blocker, and these requirements govern any disagreement with it.
