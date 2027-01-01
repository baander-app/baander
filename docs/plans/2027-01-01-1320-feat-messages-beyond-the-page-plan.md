---
title: Messages Beyond the Open Page - Plan
type: feat
date: 2027-01-01
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Messages Beyond the Open Page - Plan

## Goal Capsule

- **Objective:** Somebody who waits for an episode or an invitation learns of it without a page of Bånder open, and decides which messages come and how.
- **Means:** The web app subscribes to the push messages that the server can already send, the server makes its own keys, and each app gets a page for the kinds of messages (KTD1 to KTD8).
- **Authority:** `AGENTS.md`, then this plan's requirements, then its technical decisions.
- **Execution profile:** One branch, landed on `master` in verified checkpoints, no pull request. U1 and U2 are the server and come first. U3, U4 and U5 are the web app, the client core with the desktop app, and the Android app. U3 and U4 run side by side; U5 takes the names that U4 settles first.
- **Stop conditions:** The text of a message shown in a browser after its sign-in has ended, but for what R3 names, or a press on a message that stops what is playing.
- **Who finishes:** The session that executes the plan lands it, brings baander.test and the installed desktop app to the new revision, and removes the plan with its last unit.

---

## Product Contract

### Summary

The settings of the web app get the section "Messages". Its first switch brings push messages to this browser. Below it, each kind of message has switches for "In the app", "Push" and "Email". The desktop app and the Android app have the same switches for the kinds, and the Android app gets the list of messages that it lacks.

### Problem Frame

The server sends push messages to every subscribed browser, and no app of Bånder subscribes. Messages about new episodes and invitations therefore reach only who has Bånder open. An operator would also have to make a key pair by hand and add it to the configuration first, which no installer does. A member cannot choose kinds of messages anywhere, and the stored choice "in the app" changes nothing. The Android app shows no messages at all.

### Requirements

- R1. In the web app, a member turns push messages on and off for the browser in use. Bånder asks the browser for the permission only after that press. The page says what is wrong when the browser cannot do it, has blocked it, or the server has push turned off.
- R2. A push message shows the title and the text that the list of messages shows. A press brings an open window of Bånder to the front and goes to what the message is about, without a reload and without stopping what plays; with no window open it opens one.
- R3. A browser gets push messages while the sign-in lives in which the member turned them on, and no longer: not after signing out, also without a connection; not after a sign-out from another device, a change of password, or the end of the sign-in by age; and not for another account in the same browser. Who signs in again with the same account in that browser gets them again without another press. A message that the push service took before the sign-in was ended elsewhere can still appear on a browser that was offline, for at most 24 hours.
- R4. In the settings of the web app, the desktop app and the Android app on phones and tablets, a member chooses for each kind of message whether it comes in the app, as push and by email. A change shows on the member's other devices. Only choices that do something are shown.
- R5. "In the app" off means that messages of this kind no longer appear in the list, in the number beside the bell and as a system message of the desktop app; push and email stay as chosen. Messages about the security of the account always appear in the list.
- R6. Push works on an installation without any setup. Keys that an operator has set stay in use.
- R7. The Android app on phones and tablets lists the messages, opens the show or the episode that one is about, marks one or all as read, and deletes one. The entry to the list says how many are unread.
- R8. On an iPhone or iPad, Bånder can be added to the Home Screen as an app, which Apple requires for push, and the settings say so where that step is missing.

### Scope Boundaries

- Push to Android phones. It needs Google's Firebase in every installation or a service such as UnifiedPush; that choice is the owner's. `ROADMAP.md` keeps it.
- Android TV and the TV mode of the desktop app: no list of messages and no switches.
- Push text stays English, as the operator guide says, and there are no quiet hours and no daily summary.
- Parties in the Android app, which has no page for them. A message about an invitation says there that parties open in the web app and the desktop app.
- The kinds "New albums", which nothing raises yet, and "Administration", which always appears in the app, get no switches. Neither does the webhook choice, which stays with the API: webhooks are the administrator's.
- The desktop app shows system messages while it runs, as today. It does not subscribe to push.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The service worker that Bånder has also receives push messages**, because a scope has one worker. A new entry file `service-worker.ts` imports `auth-stream-worker.ts`, which stays without imports of its own, and the push part, and the build bundles the entry into `public/auth-stream-worker.js`. The worker shows a message for every push, also while Bånder is open: Safari withdraws the permission from a site that receives a push and shows nothing. Before it shows a text, it reads the sign-in that the page keeps in IndexedDB. When that is missing, cleared, or another account's than the one that subscribed, or when the payload cannot be read, it shows "New message in Bånder" alone; in the first three cases it also removes the subscription.
- KTD2. **A press sends the address to an open window instead of loading it.** The worker takes a visible window of the same origin first, then any other, and posts the path; the app goes there with its router and confirms. Only then does the worker bring that window to the front. Without a window, or without a confirmation within 700 ms, as from a page that is older than the worker, it opens one. The order matters: Chromium allows one of the two for a press, and Firefox both for a second. It takes only an address of its own origin below `/notifications/`, which the payload names today. The page `/notifications/{publicId}` marks the message as read with the request that exists, which answers the message, and goes on to its subject with `replace`. A message whose subject has no page, or only one in the administration that this member cannot open, stays there with its title, text and time. One that is gone, or that belongs to another account, says so. The list behind the bell uses the same rule for where a message leads; today it sends members to pages of the administration.
- KTD3. **The payload keeps its fields and adds the declarative form** (`web_push: 8030`, `mutable: true`, and `notification` with `title`, `body`, `navigate` and `lang`), which Safari since 18.4 and Firefox since 162 show even when the worker fails. `mutable` lets the worker handle it first, so that a press does not reload the page. Title and body are cut so that the payload stays below 3,993 bytes, the limit of the encryption. The icon that the payload names does not exist yet and is added as a PNG. The push service may hold a message for 24 hours, not for the four weeks that the library asks for.
- KTD4. **A subscription belongs to a sign-in.** `push_subscriptions` gets `chain_id` from `SignInSessionsInterface::currentChain()`, and each registration writes it again. Right before sending, the server asks `isLive()`, and a subscription whose sign-in has ended is removed instead of served, by its ID and that chain together, so that a registration made in between stays. The server learns of a sign-out without a connection only when the browser delivers it later; until then KTD1 and the removal in KTD5 guard. A sign-in lives 90 days at most, and 30 days without opening Bånder. A subscription without a chain, which only a client other than Bånder's apps can have, is served as before.
- KTD5. **The browser keeps its wish per account** in its local storage. When the app starts signed in, right after each sign-in or change of account, and when its page becomes visible again after an hour or more, it compares wish, permission, subscription and public key, subscribes again when one of them has changed, and registers the subscription in any case, because only that writes the new sign-in. Signing out clears the sign-in that the worker reads, waits for a bounded time for the browser to drop the subscription, and then drops the credentials; neither needs a connection. An endpoint that the server holds for another account answers 409 as today; the browser then drops it and takes a new one. `pushsubscriptionchange` alone is not reliable enough in the browsers.
- KTD6. **The server makes its own key pair when the operator has set none**: one row in `push_server_keys`, written once with `ON CONFLICT DO NOTHING` and read again, its private key sealed by the cipher that webhook secrets use. Keys in the environment win. A private key that no longer opens, because `APP_SECRET` changed, is replaced by an `UPDATE` on the condition of the public key that was read, followed by a new read, so that one pair wins. `GET /api/push/key` answers the public key after the private one has opened, or null while `notifications.push_enabled` is off. Each subscription keeps the public key that was in use at its registration, and one with another key than the present one is removed instead of served, because its push service would refuse it. The client for sending is built from these keys at the first sending of a process and again when they change.
- KTD7. **"In the app" off stores the message with `listed = false`**, and the list and the number leave it out. A push message and an email still have a message to lead to. The choice counts at the time of the message: turning it on again does not bring old ones back. Messages to administrators are stored as today.
- KTD8. **The server says which choices do something**: each entry of `GET /api/notifications/preferences/` also answers `isOffered`. It is false for the webhook channel, for "Administration" and "New albums", for security in the app, for email when the account has no verified address, and for push while `notifications.push_enabled` is off. `PUT` accepts what it accepted.
- KTD9. **More push services are allowed**: `push.apple.com` with its subdomains, `notify.windows.com` for Edge, and `jmt17.google.com` for Chrome's test channels. A browser with another service gets the sentence "Bånder does not know the push service of this browser."
- KTD10. **Names in the client core:** `notifications.kinds` answers one row for each kind with its offered channels, and `notifications.setKind` changes one. Title, explanation and order of the kinds come from the core, so that the desktop app and the Android app say the same. The list, its marks and its deletion exist.
- KTD11. **Places and words.** Web and desktop: a section "Messages" in the settings, and the word "Choose messages" in the head of the list behind the bell. Android: "Messages" as the first entry of "Account and settings", with the number of unread ones in words below it, and no new entry in the navigation, which is the owner's to decide; the list has "Choose messages". The kinds are "New episodes", "Invitations", "Library scans" and "Security". No new icons. The switch of a podcast show on Android then says "The messages appear in Bånder's list of messages."
- KTD12. **No member can make another's phone ring without end.** Inviting and taking back in a loop raises a message each time. `SendPushHandler` sends a member at most 10 push messages about parties in 10 minutes, the only kind that another member raises, and lists the others, also where "in the app" is off.

### Risks

- A real push service cannot be reached by the browsers of the test suite. The suites use a stand-in for the subscription and the browser's own debugging interface for the arrival. One delivery through a real service is part of the trial.
- iPhones and Safari cannot be tried here. What is written for them rests on Apple's and WebKit's documentation and is named as not tried.

### Sources

- Apple, "Sending web push notifications in web apps and browsers": home screen, hosts, limits, silent pushes. https://developer.apple.com/documentation/usernotifications/sending-web-push-notifications-in-web-apps-and-browsers
- WebKit, "Meet Declarative Web Push", and the W3C Push API for `mutable`. https://webkit.org/blog/16535/meet-declarative-web-push/, https://www.w3.org/TR/push-api/
- Mozilla, Firefox 162 release notes for the declarative form. https://developer.mozilla.org/en-US/docs/Mozilla/Firefox/Releases/162
- Chromium's list of push hosts. https://github.com/chromium/chromium/blob/main/components/push_messaging/push_messaging_constants.cc
- RFC 8291 for the size of the payload. https://datatracker.ietf.org/doc/html/rfc8291
- `src/Download/Application/Service/DownloadTransfer.php`: work that is bound to a sign-in.
- `docs/solutions/runtime-errors/eager-webpush-client-dead-letters-push-without-vapid-keys.md`: why the sending client is built late.

---

## Implementation Units

### U1. Server: keys, subscriptions, payload

- **Requirements:** R2, R3, R6
- **Note:** the new columns change no live trigger. `capture-sources.json` names them and the new table as left out, with the reason.
- **Files:** a migration (`push_server_keys`, `push_subscriptions.chain_id` and `server_key`, `notifications.listed`), `src/Notification/Application/Port/PushServerKeysInterface.php` with its store in `src/Notification/Infrastructure/Push/`, `WebPushDelivery.php`, `WebPushFactory.php`, `PushSubscriptionRepository.php`, `PushSubscriptionController.php` with the key route, `SendPushHandler.php`, `SendPushToSubscriptionHandler.php`, `config/services.yaml`, `deptrac.yaml` (Notification may use the sign-in contract), `ScopeRouteMap.php`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `tests/Integration/PushWithoutVapidKeysTest.php` (asserts today that there is no push without keys), `openapi.json`
- **Tests:** two processes make one pair; keys of the environment win; two processes replace one that does not open, and one pair wins; a subscription made with another key is removed; the key route with push off; registration with and without a chain; a second registration takes the new chain; a subscription whose sign-in was signed out, revoked elsewhere, ended by a password change or aged out is removed and nothing is sent, and a registration made in between stays; one without a chain is served; the eleventh push of a kind in ten minutes, and security beyond it; the time to live in the request; the payload of a long title stays in the limit and is valid JSON; each new host registers and sends, a look-alike does not; the race of a registration with the deletion of the account.

### U2. Server: the kinds

- **Requirements:** R4, R5
- **Dependencies:** U1 (the migration)
- **Files:** `CreateNotificationHandler.php`, `Notification.php`, `NotificationEntity.php`, `NotificationRepository.php`, `PreferenceController.php`, `NotificationPreferenceResource.php`, a rule `src/Notification/Domain/ValueObject/NotificationCategory.php::isOffered()`, which `PreferenceController` combines with the address of the account and the setting, `openapi.json` and the generated client
- **Tests:** "in the app" off for a kind: not in the list, not in the number, push and email still go out, and marking it as read by its ID answers it; security stays in the list whatever is stored; turned on again, old ones stay out; a member without stored choices; the offered choices, also for an account without a verified address and with push off.

### U3. Web

- **Requirements:** R1 to R5, R8
- **Dependencies:** U1, U2
- **Files:** `ui/web/src/features/notification/` (the push subscription, the page `/notifications/:notificationId`, the head of the list), `ui/web/src/features/settings/components/MessagesSection.tsx`, the worker's entry and its push part beside `ui/web/src/features/player/services/auth-stream-worker.ts`, `service-worker-bridge.ts`, `ui/web/tsconfig.worker.json`, `tsconfig.app.json`, `ui/web/src/features/auth/stores/auth-store.ts` (sign-out), `ui/web/src/features/layout/routes.tsx`, `ui/web/vite.config.ts` (the entry, and what the watcher follows), `ui/web/scripts/verify-build.mjs`; for the page that the server sends, `templates/spa.html.twig`, `public/manifest.webmanifest`, `public/icons/` with PNG files and `config/packages/swoole.yaml` (the type of the manifest)
- **Tests:** each state of the switch, by keyboard and by screen reader name; permission asked only by the press; refusal; a browser without push; push turned off on the server; a 409 and an unknown service; sign-out with and without a connection, with the removal working and failing; sign-in again in the same tab, with the same and with another account; a changed key; a start without a change; the worker: a message, a damaged one, one for a cleared sign-in and for another account; a press with a visible window, with one that does not confirm and with none; an address of another origin; the music goes on through a press; the page of a message that is gone, of one without a page, and of an administrator's page for a member; the served page links the manifest, and the server answers it as JSON; the kinds with a failure and a change from another tab; the worker's existing tests unchanged.
- **Execution note:** the arrival runs in Chromium through its debugging interface; the other browsers cover the page with a stand-in.

### U4. Client core and desktop

- **Requirements:** R4, R5
- **Dependencies:** U2
- **Files:** `packages/baander-client-core/src/app/notification_names.cpp`, a section `ui/qt/qml/desktop/screens/settings/SettingsMessagesSection.qml`, `SettingsPage.qml`, `DesktopNotificationsPanel.qml`
- **Tests:** core tests of the two names; QML tests of the section, of a failure and of the way from the list.

### U5. Android

- **Requirements:** R4, R5, R7
- **Dependencies:** U4 (the names)
- **Files:** `ui/android/app/src/main/kotlin/app/baander/messages/`, `settings/SettingsPages.kt`, `listening/PodcastPages.kt`, `App.kt`, `Shell.kt`, `Personal.kt`, the strings
- **Tests:** the list with its states, the way to a show and to an episode, a message without a page and one about an invitation, marking, deleting, the number in words, the kinds, keyboard order, recorded pictures on phone and tablet.

### U6. Documentation and landing

- **Dependencies:** U3 to U5
- **Files:** `docs-book/part-1-operator-guide/administration/notifications.md`, `configuration/environment-variables.md`, `maintenance/credential-rotation.md`, `maintenance/security.md`, `commands/app-generate-vapid-keys.md`, `media/podcasts.md`, `docs-book/part-2-developer-guide/contexts/notification.md`, `architecture/cryptographic-inventory.md`, `architecture/application-threat-model.md`, `CONCEPTS.md` (push subscription), `ui/DESIGN.md`, `ROADMAP.md`
- **Note:** The guide says that `notifications.push_enabled` alone turns push off now that missing keys do not, which services the server then contacts, that they learn the address of the subscription, the time and the size of a message but not its text, and that a locked screen can show the name of a show or of a host.

---

## Verification Contract

- Unit, functional and race tests of the units, PHPStan, the import check, deptrac and the architecture checks.
- One complete backend run on the final server state, with lock orders compared.
- The complete web suite, type check, lint, build and `verify-build.mjs`; the touched browser suites in Chromium, Firefox and WebKit, with those of playback through the service worker; the Qt client's tests; the core's two programs; the Android check with recorded pictures.
- A trial on a trial server without keys in its configuration: turn push on, get a message about a new episode with no window open and with music playing, sign out and get none.

## Definition of Done

- R1 to R8 work, shown in the trial or named as not tried, and every check passed on the landed revision or is named as not run.
- `master` is on both remotes, baander.test runs it, the installed desktop app is built from it, `ROADMAP.md` keeps only what is open, and this plan is removed.
