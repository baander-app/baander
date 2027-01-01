---
title: Podcast Lists - Plan
type: feat
date: 2027-01-01
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Podcast Lists - Plan

## Goal Capsule

- **Objective:** Somebody who follows podcasts in another app brings all of them to Bånder with one file, and takes the subscriptions out of Bånder the same way.
- **Means:** The server reads the list (OPML), keeps its addresses and subscribes to them one after the other in a worker (KTD1, KTD2).
- **Authority:** `AGENTS.md`, then this plan's requirements, then its technical decisions.
- **Execution profile:** One branch, landed on `master` in verified checkpoints, no pull request. U1 to U3 are the server and come first. U4 to U6 are the clients and build on the contract of U3. U4 and U5 can run side by side; U6 follows the core part of U5.
- **Stop conditions:** A request to an address that the guarded client would refuse, a subscription that gets around the rights or limits of R6, or a change to an existing answer that an installed client would not understand.
- **Who finishes:** The session that executes the plan lands it, brings baander.test and the installed desktop app to the new revision, and removes the plan with its last unit. The website is deployed only when the owner says so.

---

## Product Contract

### Summary

Podcast apps export their subscriptions as an OPML file. A member chooses that file in the dialog for subscribing. Bånder answers at once with how many podcasts it found, subscribes to them in the background and shows how far it is. The ones it could not add stay listed with the reason until the member removes the note. The same kind of file comes back out for the member's own subscriptions.

### Problem Frame

Subscribing takes one address at a time and waits for the feed, which takes up to 15 seconds, and a member may try ten addresses a minute. Somebody with 40 podcasts would copy 40 addresses out of an app that often does not show them.

### Key Decisions

- **Bånder works through the list by itself.** The member can close the page, the app or the phone. Governs R2, R3.
- **Each podcast of the list is subscribed to as if its address had been entered.** Rights, limits, refusals and the rule that a library has a podcast once are the same. Governs R4, R6.
- **The file holds the member's own subscriptions and no others.** An address can hold the key of the one who subscribed, and nobody else gets to see it. Governs R7.

### Requirements

**Bringing a list**

- R1. In the web app, the desktop app and the Android app on phones and tablets, the dialog for subscribing offers to take a list from another app. The member chooses the file, and the library where there are several.
- R2. Bånder answers at once how many podcasts the list has and how many of them the library has already. The others follow in the background, also when the member leaves.
- R3. While it works, the pages of podcasts say how many are still to come. Each show appears as soon as it is there.
- R4. A podcast that could not be added is listed with its name and the reason, in the words that the dialog has for one address. The member removes that note, or brings the same list again, which adds only what is missing. A list takes about six seconds per podcast, because the limit of ten attempts a minute holds for it too.
- R5. A file that is no such list, has no address in it or has more than 1,000 entries is refused with a sentence that says so, and nothing of it is kept. Addresses that Bånder cannot use count as podcasts that could not be added.
- R6. Who may not subscribe may not bring a list either. The number of subscriptions per account holds: what goes beyond it is listed as not added. The member can stop what is still to come.

**Taking a list along**

- R7. A member saves their own subscriptions as a file that other podcast apps read, with name and address, in all three apps.

### Scope Boundaries

- Listened episodes, places and settings of the other app: OPML has no form for them that the apps share.
- The groups of a list: Bånder has no folders for podcasts, so their podcasts are added and the groups left out.
- A directory search stays the owner's decision, because it tells another company what the household looks for.
- TV: it has no files to choose, and the pages of podcasts there have no dialog for subscribing.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The server reads the list.** One reader, already guarded against crafted XML, serves every client. `OpmlFile` uses `XMLReader` with `LIBXML_NONET`, ends at a `DOCTYPE`, and opens a file in the order of `FeedFile::open`: `toUtf8`, `cutCrafted`, read, and after a break `mend`, `cutCrafted` and read again, because programs write bare ampersands. OPML keeps its texts in attributes, and gPodder writes whole descriptions there, so `cutCrafted` ends a list at a tag with more than 100 attributes instead of one above 8 KiB. Limits: 1 MiB, 1,000 entries, a name cut at 300 characters. An entry is an `outline` at any depth with an `xmlUrl` (any case). Its name is its `title`, else its `text`, else the host: gPodder has the description in `text`. Alternative: each client reads the file; then the web app and the core each need a parser of untrusted XML, and the work ends with the client.
- KTD2. **A table of awaited subscriptions instead of one message per podcast.** `podcast_awaited_subscriptions` holds account (`user_id`), library, name, address, digest, state (`waiting`, `refused`), reason, tries and the time of the next try. Unique per account, library and digest. An account has at most 1,000 rows, waiting and refused together, counted under `holdSubscriptions` in the transaction that stores a list; a list that would pass this is refused with a sentence that says to wait or to remove the note. A row keeps its address only when `FeedAddress::fromText` accepts it: another one can hold a password, which Bånder promises not to keep, so it is stored as refused at once, with name, reason and digest and without an address. Where the name holds an address, the host takes its place.
- KTD10. **A list is a round of `WorkRounds`, named by the account**, as the fetching of episodes is one for the installation. The smallest deployments have a single consumer, so each message is one podcast, and whatever else waits comes in between. The message carries the account and the token of the round and queues the next one six seconds later, which keeps the limit of ten attempts a minute and with it what the threat model says of requests to foreign hosts. Bringing a list and the job that reads due feeds every 15 minutes start a round only when none runs for the account. Stopping is a `DELETE`, and the progress is a count.
- KTD3. **The worker goes through `SubscribeToPodcastCommand`.** It asks `LibraryReadScopeProviderInterface::forUser` for the scope at that moment, so a right taken away meanwhile counts. The command is dispatched outside any transaction, because it fetches the feed.
- KTD4. **Taking a row is a lease.** In a short transaction the worker locks the account (`FOR KEY SHARE`), takes the oldest due row with `FOR UPDATE SKIP LOCKED`, counts a try and moves its next one ten minutes ahead. After the command it deletes the row or records the refusal, in a second transaction with the same order. A worker that dies leaves a row that is due again in ten minutes; subscribing twice leads to the same show. A row whose three tries are used up without an outcome is refused as `no_answer`, whatever ended them, so that no address is fetched for ever.
- KTD5. **`no_answer` is tried three times, again at the next run of the 15-minute job after at least ten minutes; every other refusal is final.** A guest account, the setting that forbids subscribing and a full account refuse all waiting rows of the account at once, so nothing is fetched for them. A library that the member can no longer open (`PodcastNotFoundException`) refuses the waiting rows of that library alone, as `library_not_open`, which gets a sentence of its own in each language.
- KTD6. **Lock order:** account, library, then the rows of podcasts, as subscribing has it. `podcast_awaited_subscriptions` has foreign keys to `users` and `libraries`, both with `ON DELETE CASCADE`; every write locks the account's row first. A race test with an account deletion covers the lease and the bringing of a list.
- KTD7. **Contract.** `POST /api/podcasts/subscriptions/list?library=…` takes the file as the body of the request and answers `202` with `found`, `known` and `added`; `GET` on the same path answers the file. `GET /api/podcasts/subscriptions` gets the field `list` (`waiting`, `refused[]` with name, address or null, and reason text), which older clients ignore. `DELETE /api/podcasts/subscriptions/list` with `part=waiting` stops, with `part=refused` removes the note. Delegated tokens reach none of them, as is the rule for these routes. A list costs one of the ten attempts a minute.
- KTD8. **The clients learn of progress from the live families they follow already.** Only triggers announce changes. The migration puts `query_live_capture_users_statement` on `podcast_awaited_subscriptions` for insert, update and delete, with the columns `user_id`, `library_id`, `name`, `state` and `reason`, the family `catalog` and the audience `user`, as `Version20270101050000` does for marks. The columns of the lease are left out, so taking a row announces nothing. This covers a refusal, a stop and a removed note on another device too.
- KTD9. **The words for the progress and the refusals come from the server and the client core**, so that the desktop and the Android app say the same as the web app. The one upload of the core takes pictures only and sends a form, so `NamedRoutes` gets an operation that posts the bytes of a call as the raw body, with a size limit and sentences of its own. `podcasts.exportList` answers the text of the file, which each app writes to the place that was chosen.

### Sources

- `src/SpokenAudio/Infrastructure/Feed/FeedFile.php`, `FeedRepair.php`: reading untrusted XML without a tree.
- `src/SpokenAudio/Application/CommandHandler/SubscribeToPodcastHandler.php`: rights, limits and lock order of subscribing.
- `tests/Fixtures/Party/RacesAccountDeletion.php`, `tests/Fixtures/Shared/BlockedLockWait.php`: race tests.
- `src/SpokenAudio/Application/MessageHandler/FetchEpisodesHandler.php`: a round of work, one turn per message.
- OPML 2.0, section "Subscription lists": `type="rss"`, `text`, `xmlUrl`; `title` and `htmlUrl` are optional.

---

## Implementation Units

### U1. Reading and writing a list

- **Goal:** An OPML file becomes names and addresses, and subscriptions become a file.
- **Requirements:** R5, R7
- **Files:** `src/SpokenAudio/Infrastructure/Feed/OpmlFile.php`, `FeedRepair.php`, a port in `src/SpokenAudio/Application/Port/`, `tests/Unit/SpokenAudio/Infrastructure/Feed/OpmlFileTest.php`
- **Tests:** groups in groups; `XMLURL` and `xmlurl`; the same address twice; an entry without an address is left out and one with an address that is none is kept as unusable; names from `title`, else `text`, else the host; a description of 20 kB in an entry that has others behind it; a bare `&` in a name and in an address; UTF-16 and a leading byte order mark; a `DOCTYPE`; an HTML page; 1,001 entries; a file cut off in the middle gives what stands before; 70,000 attributes in one tag, in UTF-8 and UTF-16, end within a second of the processor; what is written is read again with the same names and addresses, `&`, quotes and emoji included.

### U2. Awaited subscriptions

- **Goal:** The server works through a list.
- **Requirements:** R2, R4, R6
- **Dependencies:** U1
- **Files:** a migration, `src/SpokenAudio/Infrastructure/Doctrine/AwaitedSubscriptionStore.php` with its port, commands `BringPodcastListCommand` and `EndPodcastListCommand` with handlers, message `SubscribeFromListMessage` with handler, `SpokenAudioMessagePayloadCodec.php`, `config/packages/messenger.php`, `ReadDueFeedsCommand`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `tests/Integration/SpokenAudio/`
- **Tests:** a list of three adds two shows and lists the third with its reason; what the library has already is counted as known and not kept; a second list adds only what is missing and resets a refusal; the limit of subscriptions refuses the rest without fetching; the setting that forbids subscribing, set in between; a library that can no longer be opened, beside rows for another one; stopping between two podcasts; a worker that dies; an exception that comes every time leaves a refused row after three tries; `no_answer` three times; a second list and a run of the job during a round leave one message; the limit of 1,000 rows; a password in an address is in neither the table nor an answer; a library that goes; a refusal and a stop reach the account's live family and nobody else's, and taking a row reaches nobody; races with the deletion of the account for the lease, the outcome and the bringing, each shown to fail without its lock.

### U3. Contract

- **Goal:** The routes of KTD7.
- **Requirements:** R1, R2, R5, R6, R7
- **Dependencies:** U2
- **Files:** `PodcastSubscriptionController.php`, `PodcastSubscriptionsResource.php`, `openapi.json`, the generated client, the inventories of routes and refusal codes, `docs-book/part-2-developer-guide/`
- **Tests:** each answer and refusal; a body beyond 1 MiB; more than 1,000 entries; a delegated token; the file carries `Content-Disposition` and `no-store`; another member sees neither the list nor an address of it; no log line has an address.

### U4. Web

- **Goal:** R1 to R7 in the web app.
- **Dependencies:** U3
- **Files:** `ui/web/src/features/podcasts/`, its `live-coverage.ts` included
- **Approach:** In the dialog, "Bring a list from another app" opens the file chooser. The pages of podcasts get one line under their heading: "12 podcasts of your list are still to come" with "Stop", or "3 podcasts of your list could not be added" with "Show them", which opens a dialog with names, reasons and "Remove this note". "Save my subscriptions" stands in the menu of the page with all shows. Words instead of icons.
- **Tests:** unit tests of the dialog, the line in each state and the saving; keyboard and screen reader names.

### U5. Client core and desktop

- **Goal:** R1 to R7 in the desktop app.
- **Dependencies:** U3
- **Files:** `packages/baander-client-core/src/library/podcasts.cpp`, `named_routes.cpp`, `src/app/podcast_names.cpp` and their headers, `client_actions.h` and `.cpp` of the Qt app, `ui/qt/qml/desktop/screens/podcasts/`
- **Approach:** The core has `podcasts.bringList`, `podcasts.endList` and `podcasts.exportList`, and `podcasts.subscriptions` describes the line and the refusals as text. `ClientActions` gets an upload for a file that is no picture. The desktop app adds the file choosers that the covers and the equalizer's export use.
- **Tests:** core tests of the names and texts; QML tests of the dialog, the line, the list of refusals and saving.

### U6. Android

- **Goal:** R1 to R7 on phones and tablets.
- **Dependencies:** U5 (the names of the core)
- **Files:** `ui/android/app/src/main/kotlin/app/baander/listening/`, `core/ClientCore.kt`, whose `give` answers what the server says
- **Approach:** Android's own document chooser for opening and saving, which needs no permission. The line and the sheet as in U4.
- **Tests:** behaviour tests of both ways and the line, keyboard order, recorded pictures.

### U7. Documentation and landing

- **Goal:** The guides, the concept "Awaited subscription", `ROADMAP.md` and the website's sentence say what is there.
- **Dependencies:** U4 to U6
- **Files:** `docs-book/part-1-operator-guide/media/podcasts.md`, `docs-book/part-2-developer-guide/contexts/spoken-audio.md`, the threat model's row on podcast addresses, `CONCEPTS.md`, `ROADMAP.md`, `ui/site/features/libraries.php`

---

## Verification Contract

- Unit and integration tests of the units, PHPStan, the import check, architecture checks and the code style on changed PHP.
- One complete backend run on the final server state, with lock orders compared.
- The complete web suite, type check, lint, build and `verify-build.mjs`; the Qt client's tests; the core's two programs; the Android check with recorded pictures.
- A trial with a list of real podcasts on a trial server in the web app and the desktop app, and on the Android emulator: 20 podcasts, one address that does not exist, one that is no podcast.
- A code review of the server part (untrusted file, locks, rights) and one of the clients.

## Definition of Done

- R1 to R7 work in the three apps, shown in the trial.
- Every check of the verification contract passed on the landed revision, or is named as not run.
- `master` is on both remotes, baander.test runs it, the installed desktop app is built from it, and this plan is removed.
