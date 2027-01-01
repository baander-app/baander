---
title: New Episode Messages - Plan
type: feat
date: 2027-01-01
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# New Episode Messages - Plan

## Goal Capsule

- **Objective:** Somebody who waits for the next episode of a show learns of it in the messages of the web app and the desktop app.
- **Means:** A choice for each show and member, an event in the transaction that files the episodes, and the message path that Bånder has for invitations (KTD1 to KTD3).
- **Authority:** `AGENTS.md`, then this plan's requirements, then its technical decisions.
- **Execution profile:** One branch, landed on `master` in verified checkpoints, no pull request. U1 and U2 are the server and come first. U3 to U5 are the clients; U3 and U4 can run side by side, U5 follows the core part of U4.
- **Stop conditions:** A message to somebody who cannot open the library, or one that holds the address of a feed.
- **Who finishes:** The session that executes the plan lands it, brings baander.test and the installed desktop app to the new revision, and removes the plan with its last unit.

---

## Product Contract

### Summary

The page of a show has the switch "Tell me about new episodes". It is off at first. When Bånder finds newer episodes of the show, the member gets one message with the name of the show and the title of the episode. A press on it opens the episode.

### Problem Frame

Bånder looks for new episodes every hour, and nobody hears of them. A member has to open Podcasts and compare. The web app and the desktop app have a list of messages, which knows security, background jobs, new albums and invitations. The server can send push messages and email too, but no app of Bånder subscribes to push.

### Requirements

- R1. On the page of a show, in the web app, the desktop app and the Android app on phones and tablets, a member turns messages about its new episodes on and off. It is off at first, belongs to the member alone, and holds for shows from a feed and from a folder.
- R2. When Bånder files episodes that came out after the newest one it knew, each member who turned it on gets one message for the show, whatever the number of episodes: its title is that of the show, and its text the title of the episode, or "3 new episodes, the newest: …".
- R3. Older episodes that come in later, the first filing of a show, a corrected episode, and one whose file arrives bring no message.
- R4. Only who can open the library at that moment gets a message.
- R5. A press on the message opens the episode, or the show when there are several. When it is gone by then, the app says so as it does for any page that is gone. The system message of the desktop app opens the list of messages, as for every other kind, and the entry there opens the episode.
- R6. "Podcasts" is a kind of message of its own on the server. Push is on at first, for when an app subscribes to it; email and webhooks are off until the member turns them on.

### Scope Boundaries

- No message with the first subscription, and no automatic turning on: a list of 40 podcasts would otherwise fill the bell each day.
- No quiet hours and no daily summary. Bånder has neither for other messages.
- TV: its pages of podcasts do not have the switch. Android TV leaves podcasts out.
- Push messages. No app subscribes to them, and a press on one would lead nowhere. That is an item of its own in `ROADMAP.md`.
- A page for the kinds of messages. No app has one, and the choice "in the app" is stored and not applied. `ROADMAP.md` names it; the switch of a show turns its messages off.
- A list of messages in the Android app. Its switch says where the messages appear.
- A folder whose first scan files it in several parts: who turns the switch on meanwhile can read of its later parts as new.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The choice is a column of `podcast_show_choices`** (`notify`, false at first), beside the order and the speed of the show. `PUT /api/podcasts/shows/{publicId}/messages` with `{"notify": true}` follows `/order`, and the detail of a show answers `notify`. The migration adds the column to the live triggers of the table, so that other devices of the member see the switch move.
- KTD2. **The event is written by whoever files the episodes, in the same transaction.** The newest date of the show is read before the filing: in `FeedReading` for a feed, and for a folder in `EpisodeFiling::import()` behind `showFor()`, which alone knows a show whose folder was renamed. `EpisodeNews` gets that date and the episodes that were added, takes those that are newer and have the condition `readable` or `awaited`, as the lists of members do, and writes one `NewEpisodesArrived` for each member with the choice into the outbox. A rolled back filing tells nobody, and a filing that is delivered twice adds nothing. The first filing of a show has no newest date and ends there; a feed whose `readAt` is null is still in its first filing.
- KTD3. **The message path stays as it is, but for webhooks.** `EventCategoryResolver` maps the event to the new category `podcasts`. A webhook without a filter gets every message of every member, and no handler asks the member's preference for that channel. A title from a library that others cannot open must not leave the server that way, so `SendWebhookHandler` asks the preference for this category. The other categories stay as they are, because asking for them would silence webhooks that operators use. The event holds the member's ID, the public IDs and titles of show and episode, and the count. Titles are those that `FeedFiling` has cleaned of the feed's address.
- KTD4. **Access is asked when the event is written**, with `LibraryReadScopeProviderInterface::forUser`, which the context may use. Members with the choice are few, and the choice stays when the access goes, as the order of a show does.
- KTD5. **The filing locks nothing more.** It reads the choices without a lock and inserts into the outbox, which has no foreign key to the account. A message for an account that was deleted in between must not stop the relay: the handler leaves out a recipient that no longer exists, which a test shows.
- KTD6. **Contract for the clients:** a notification answers `podcast: {show, episode}` with public IDs, `episode` null for several, and `podcast: null` for every other kind, as `party` does for invitations. Older clients ignore the field and show the message without a way on.
- KTD7. **Words.** The switch reads "Tell me about new episodes" in all apps. In the Android app a second line says "The messages appear in the web app and the desktop app." The entry of the web app's list shows the text of a message below its title, as the desktop app does; without it, a member would read the name of the show alone.

### Sources

- `src/Party/Domain/Event/PartyInvitationIssued.php` and its tests: an event that becomes a message with a way on.
- `src/SpokenAudio/Application/CommandHandler/ShowChoiceChange.php`, `SetShowSpeedHandler.php`: changing a choice.
- `src/SpokenAudio/Application/Service/FeedReading.php`, `FeedFiling.php`, `PodcastIngest.php`, `EpisodeFiling.php`: where episodes are filed.
- `docs-book/part-2-developer-guide/contexts/notification.md`: what a new event and a new category have to enter.

---

## Implementation Units

### U1. The choice

- **Requirements:** R1
- **Files:** a migration, `PodcastShowChoiceEntity.php`, `ShowChoiceStore.php` with its port, `ShowChoice.php`, a command with handler, `PodcastController.php`, `PodcastShowDetailResource.php`, a request, `ScopeRouteMap.php`, `capture-sources.json`, `openapi.json`, the inventories of routes and migrations
- **Tests:** on and off; another member's choice stays; a show of a closed library is not found; order and speed stay when it changes, and the other way round; a change reaches the member's live family alone; the race with the deletion of the account is that of the other choices and runs for this one too.

### U2. The event and the message

- **Requirements:** R2 to R6
- **Dependencies:** U1
- **Files:** `src/SpokenAudio/Domain/Event/NewEpisodesArrived.php`, `src/SpokenAudio/Application/Service/EpisodeNews.php`, `FeedReading.php`, `EpisodeFiling.php`; in `src/Notification` the category, `EventCategoryResolver.php`, `NotificationContentResolver.php`, `CreateNotificationHandler.php` (what the message is about, and a recipient that is gone), `SendWebhookHandler.php`, `SeedDefaultPreferencesHandler.php`, `UpdatePreferenceRequest.php`, `NotificationPreferenceResource.php`, `NotificationResource.php`; the footer in `templates/email/notification/base.html.twig`, which lacks invitations too; translations of the message in every language; `deptrac.yaml` with a contract for the event; `openapi.json` and the generated client
- **Tests:** one episode; three at once; an older one; the first filing, also in two parts; a corrected one; an arrived file; a damaged file; a folder import, also of a renamed folder; two members, one without access; a member deleted before the relay runs; the preferences of a new and of an existing account; a webhook without a filter and one that names podcasts, with the preference on and off; the text in each language; no address of a feed in event, message or log; the payload's round trip.

### U3. Web

- **Requirements:** R1, R5
- **Dependencies:** U2
- **Files:** `ui/web/src/features/podcasts/`, `ui/web/src/features/notification/`
- **Tests:** the switch with keyboard and screen reader names; its state from another tab; a failure puts it back and says so; the way on from a message about one episode and about several; the text below the title.

### U4. Client core and desktop

- **Requirements:** R1, R5
- **Dependencies:** U2
- **Files:** `packages/baander-client-core/src/app/podcast_names.cpp`, `notification_names.cpp`, `ui/qt/qml/desktop/screens/podcasts/PodcastShowPage.qml`, `DesktopNotificationsPanel.qml`
- **Tests:** core tests of the names and of the way on; QML tests of the switch and of opening a message.

### U5. Android

- **Requirements:** R1
- **Dependencies:** U4 (the names of the core)
- **Files:** `ui/android/app/src/main/kotlin/app/baander/listening/`
- **Tests:** the switch, keyboard order, recorded pictures.

### U6. Documentation and landing

- **Dependencies:** U3 to U5
- **Files:** `docs-book/part-1-operator-guide/media/podcasts.md`, `administration/notifications.md`, `contexts/spoken-audio.md`, `contexts/notification.md`, `ui/DESIGN.md`, `ROADMAP.md`

---

## Verification Contract

- Unit, functional and race tests of the units, PHPStan, the import check, deptrac and the architecture checks.
- One complete backend run on the final server state, with lock orders compared.
- The complete web suite, type check, lint, build and `verify-build.mjs`, and the touched browser suites in Chromium, Firefox and WebKit; the Qt client's tests; the core's two programs; the Android check with recorded pictures.
- A trial on a trial server with a feed of its own that gets a new episode, in the web app and the desktop app: the message appears without a reload and opens the episode.

## Definition of Done

- R1 to R6 work, shown in the trial, and every check passed on the landed revision or is named as not run.
- `master` is on both remotes, baander.test runs it, the installed desktop app is built from it, and this plan is removed.
