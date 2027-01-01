# Notification

The Notification context delivers notifications in the app, by Web Push (VAPID), by email, and to webhooks of external services (Discord, Slack). Each user enables or disables a channel per notification category, and every webhook delivery is signed with HMAC.

## Domain Models

| Model | Type | Purpose |
|-------|------|---------|
| `Notification` | Aggregate Root | In-app notification with read/unread state |
| `NotificationPreference` | Model | Whether a user receives one category on one channel |
| `NotificationCategory` | Value Object (enum) | Category of a notification event |
| `NotificationChannel` | Value Object (enum) | Delivery channel (InApp, Email, Push, Webhook) |

## Domain Events

| Event | Purpose |
|-------|---------|
| `NotificationEvent` | Base event for all notification types |

## Domain Services

| Service | Purpose |
|---------|---------|
| `EventCategoryResolver` | Maps domain events to notification categories |

## Application Services

Services in `src/Notification/Application/Service/`:

| Service | Purpose |
|---------|---------|
| `NotificationContentResolver` | Builds notification translation keys and parameters from domain events |
| `NotificationCategoryFilter` | Validates a webhook category filter (`null` or a list of supported `NotificationCategory` values) |
| `WebhookInput` | Validates webhook public IDs, destination URLs, and category filters |
| `OfferedChoices` | Says which choices of channel and category do something for a user |
| `PushPayload` | Writes the JSON of a push message, cut to what every push service takes |

## Commands and Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `CreateNotificationCommand` | `CreateNotificationHandler` | Create an in-app notification |
| `SeedDefaultPreferencesCommand` | `SeedDefaultPreferencesHandler` | Initialize default preferences for a user |
| `SendEmailCommand` | `SendEmailHandler` | Deliver an email notification in the recipient's email language |
| `SendPushCommand` | `SendPushHandler` | Queue one `SendPushToSubscriptionCommand` per subscription of the user, the newest 20, while `notifications.push_enabled` is on. Of the Party category, which one user raises for another, at most ten in ten minutes; it lists the others instead |
| `SendPushToSubscriptionCommand` | `SendPushToSubscriptionHandler` | Deliver a Web Push notification to one subscription; see [Push delivery](#push-delivery) |
| `SendWebhookCommand` | `SendWebhookHandler` | Deliver a notification to an external webhook |
| `ListWebhooksQuery` | `ListWebhooksHandler` | List the configured webhooks, oldest first, without secrets (`GET /api/webhooks` and `app:webhook:list`) |
| `CreateWebhookCommand` | `CreateWebhookHandler` | Add a webhook and issue its signing secret (`POST /api/webhooks` and `app:webhook:create`) |
| `UpdateWebhookCommand` | `UpdateWebhookHandler` | Change a webhook's URL, its category filter, or both (`PUT /api/webhooks/{id}` and `app:webhook:update`) |
| `RotateWebhookSecretCommand` | `RotateWebhookSecretHandler` | Replace a webhook's signing secret; the webhook keeps its signing version (`POST /api/webhooks/{id}/rotate-secret` and `app:webhook:rotate-secret`) |
| `DeleteWebhookCommand` | `DeleteWebhookHandler` | Delete a webhook (`DELETE /api/webhooks/{id}` and `app:webhook:delete`) |

## Webhook Administration

`WebhookController` and the `app:webhook:*` commands dispatch the same commands and query, so the API and the shell share one use case for each action. The commands carry the input as the client sent it; the handlers validate it with `WebhookInput`. An ID that is not a public ID, a missing URL, a destination that `WebhookDestinationPortInterface` does not resolve to an allowed address, or a category filter that is neither null nor a list of supported categories raises `InvalidInputException` (HTTP 422, console exit `INVALID`). An unknown webhook raises `NotFoundException` (HTTP 404). `UpdateWebhookCommand` changes a field only when its `changes*` flag is set. A null category filter with the flag set clears the filter; without the flag, the filter stays as it is.

Create and rotate each generate a secret of 64 hex characters from `random_bytes(32)`, store it encrypted through `WebhookSecretPortInterface`, and return the plain secret once in an `IssuedWebhookSecret`. `WebhookRepositoryInterface` takes the encrypted secret and returns `WebhookView`, which never carries it, so list and update cannot return a secret.

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `NotificationRepositoryInterface` | Domain repository contract for `Notification` persistence and queries | `NotificationRepository` |
| `NotificationPreferenceRepositoryInterface` | Domain repository contract for per-user `NotificationPreference` persistence and queries | `NotificationPreferenceRepository` |
| `WebhookRepositoryInterface` | Store webhook configuration; takes the encrypted secret and returns `WebhookView` without it | `WebhookRepository` |
| `WebhookSecretPortInterface` | Encrypt and decrypt webhook signing secrets | `WebhookSecretCodec` |
| `WebhookDestinationPortInterface` | Resolve a webhook URL to its host and allowed IP addresses, or null | `WebhookDestinationPolicy` |
| `PushSubscriptionRegistrationPortInterface` | Register a push endpoint for a user or rotate its owner's credentials | `PushSubscriptionRepository` |
| `PushSubscriptionRemovalPortInterface` | Remove one or all of a user's push subscriptions | `PushSubscriptionRepository` |
| `PushServerKeysInterface` | The VAPID pair in use: the operator's, otherwise the server's own | `StoredPushServerKeys` |
| `PushPaceInterface` | Count a user's push messages about parties | `RateLimiterPushPace` |

The context reads the recipient's email language through UserPreference's `UserSettingsContractInterface`.

## Email Language

`SendEmailCommand` carries translation keys, not text: the title and body keys and their parameters. A parameter is a scalar or a `TranslatableParameter`, so a fallback value such as an unknown user name is translated too and no English fragment lands in a Danish or Thai email. `SendEmailHandler` asks `UserSettingsContractInterface::resolveLanguage()` for the recipient's language when the worker sends the email, then translates the subject, header, title, body and template text in that locale, passing it explicitly; it never changes the shared translator's locale. A language changed after the notification was queued, such as a new server default, therefore applies to the email, and the email can still be written when the user has deleted the notification in the meantime. If the lookup or the send fails, the handler logs the failure and rethrows, so Messenger retries the message.

`NotificationMessagePayloadCodec` writes this shape and rejects messages queued in the earlier shape, which carried English text.

In-app notifications, push and webhook text stay in English. An event can have several texts, such as an invitation to a party and an admission after a request, so a notification keeps the keys of its texts beside their parameters, and the list translates those for whoever reads it. `CreateNotificationHandler` translates them with `SupportedLanguages::FALLBACK` explicitly rather than in whatever locale the shared translator has.

## Server Settings

`NotificationSettingDefinitions` contributes `notifications.push_enabled` (default `true`). While it is off, `SendPushHandler` skips the push and logs the skip; the notification itself is still created and the other channels are unaffected.

`notifications.admin_alerts` (default `true`) is defined in Shared's `SharedSettingDefinitions`, because the health monitor that reads it lives in Shared. While it is off, `HealthAlertService` logs a health degradation without alerting administrators. Other admin alerts, such as new user registrations, are always sent.

The web server runs the health monitor. `HealthMonitorSubscriber` starts a Swoole timer in HTTP worker 0 that calls `HealthAlertService::checkAndAlert()` every `HEALTH_MONITOR_INTERVAL_SECONDS` (default 60). Each component's alert state (healthy, pending or acknowledged, with the outage window) lives in `HealthAlertTable`, a `Swoole\Table` created before the server forks its workers, so worker reloads keep it; `HealthAlertTransition` holds the rules as pure functions. A component that reads unhealthy owes one alert until it is delivered, also after the component recovers. Delivery reads the setting and saves the notifications through `AdminAlertPortInterface` inside one error boundary per component: a failure is logged, and the next tick retries. No delivery is tried while PostgreSQL reads unhealthy. The initial migration seeds no health-check schedule. See [Health alerts](../../part-1-operator-guide/administration/notifications.md#health-alerts) for what operators see.

`SendPushHandler` and `SendPushToSubscriptionHandler` read their setting for every message, and `HealthAlertService` reads its setting for every alert it delivers, so a change applies without a restart. See [Settings](shared.md#settings) for the mechanism.

## API Endpoints

All endpoints are prefixed with `/api`.

### Notifications

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/notifications` | `NotificationController` | List user's notifications (paginated) |
| GET | `/api/notifications/unread-count` | `NotificationController` | Get unread notification count |
| PATCH | `/api/notifications/{publicId}/read` | `NotificationController` | Mark notification as read |
| PATCH | `/api/notifications/read-all` | `NotificationController` | Mark all notifications as read |
| DELETE | `/api/notifications/{publicId}` | `NotificationController` | Delete a notification |

`markRead` and `delete` load the notification by `publicId` and refuse it unless it belongs to the signed-in user.

A listed notification carries `party`, the public ID of the party a Party notification invites to, read from its stored reference data; it is null for every other notification. `podcast` names the show that a Podcasts notification is about, and its episode when there is one alone. The rest of the reference data can hold internal IDs and is not returned.

### Preferences

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/notifications/preferences` | `PreferenceController` | List notification preferences |
| PUT | `/api/notifications/preferences` | `PreferenceController` | Update notification preferences |

`NotificationCategory::enabledByDefault()` decides a channel for a user with no stored preference: every category in the app, Security also by email, and Party and Podcasts also by push. New accounts are seeded with it, the preference list shows it, and every channel but webhooks applies it. `CreateNotificationHandler` stores a notification whose category is off in the app with `listed = false`: the list and the unread count leave it out, and `PATCH …/read` still answers it, because a push message or an email leads to it. Each entry of the preference list has `isOffered`, false where a choice changes nothing: webhooks, administration and new albums, security in the app, email for an account without a confirmed address, and push while the server has it off. Email is not offered either while `MAILER_DSN` names the null mailer. Webhooks ask the preference for Podcasts alone; for every other category the filter of the webhook decides. An account that is gone by the time of the replay gets no notification.

### Push Subscriptions

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/push/key` | `PushSubscriptionController` | The public VAPID key, or null while push is off |
| POST | `/api/push/subscribe` | `PushSubscriptionController` | Subscribe to Web Push |
| DELETE | `/api/push/subscribe` | `PushSubscriptionController` | Unsubscribe from Web Push |
| DELETE | `/api/push/subscriptions` | `PushSubscriptionController` | Remove all push subscriptions |

A user keeps at most 20 subscriptions. A registration that creates the 21st deletes the user's longest-registered subscription in the same transaction; registering an endpoint the user already holds rotates its keys and keeps its age. `PushSubscriptionRepository` takes a transaction-scoped advisory lock on the user first, so concurrent registrations count in turn. The endpoint is at most 2,048 characters, `keys.p256dh` 128 and `keys.auth` 64; a longer value answers `422`. The stored User-Agent label is cut to 255 characters. Database checks hold the same lengths (`chk_push_subscriptions_*`).

A subscription belongs to a sign-in. Each registration stores the refresh-token chain of its access token, from `SignInSessionsInterface`, and the public key of the server. Right before it sends, `WebPushDelivery` removes a subscription whose chain is no longer live, or that was made with another key than the present one. It deletes the row only while chain and key are those it has read, so that a registration made in between stays. A subscription without a chain, which only a client without a refresh token can have, is served until it is removed.

`StoredPushServerKeys` takes the pair from `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY` when both are set. Otherwise the first call inserts a pair into `push_server_keys`, which holds one row, with the private key sealed by `WebhookSecretPortInterface`. A private key that no longer opens is replaced on the condition of its public key, so of several processes one wins. A pair made within the last hour is not replaced, so that a process that still has an earlier `APP_SECRET` does not undo the replacement; its push fails and is retried. A client can name the key it subscribed with as `applicationServerKey`, and gets `409` when it is not the present one.

#### Push delivery

The outbox keeps one push delivery per notification. `SendPushHandler` turns it into one `SendPushToSubscriptionCommand` per subscription on the `async` transport, and Messenger retries each of those on its own:

| Push service answer | Outcome |
|---------------------|---------|
| `2xx` | Delivered |
| `404`, `410` | The subscription is removed; no retry |
| `408`, `429`, `5xx`, no answer | Retried for that subscription alone |
| Any other `4xx` | `UnrecoverableMessageHandlingException`: no retry, the message goes to the failure transport |

The push service keeps a message for a browser that is off for one day (`TTL`). The payload has the fields `title`, `body`, `icon` and `url`. It leaves out the declarative form of the Push API (`web_push`), because a browser may show that without the service worker of the web app, as Firefox 162 does. The worker checks that the account is still signed in, and brings an open window to the front instead of loading a page.

A failing endpoint therefore never makes the user's other devices receive the notification again. When dispatching the batch itself fails, Messenger retries the whole batch and may queue a subscription twice, so delivery is at least once.

### Webhooks

The whole controller is gated with `#[IsGranted('ROLE_ADMIN')]`, so only admins manage webhooks.

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/webhooks` | `WebhookController` | List all webhooks (admin) |
| POST | `/api/webhooks` | `WebhookController` | Create a webhook (admin, returns one-time secret) |
| PUT | `/api/webhooks/{id}` | `WebhookController` | Update a webhook (admin) |
| POST | `/api/webhooks/{id}/rotate-secret` | `WebhookController` | Rotate a webhook's secret (admin, returns one-time secret) |
| DELETE | `/api/webhooks/{id}` | `WebhookController` | Delete a webhook (admin) |

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Shared | Uses `Uuid`, `PublicId`, `CursorPaginatedResponse`, and `SystemSettingsPortInterface` for `notifications.push_enabled` |
| Depends on | Auth | User identification and authentication |
| Depends on | Library | `LibraryMembershipQueryPort` for scoping media-change notification recipients |
| Depends on | Auth | `WebPushDelivery` and `PushSubscriptionController` ask `SignInSessionsInterface` for the sign-in of a subscription (the `Auth SignIn Session Contract` layer), and `OfferedChoices` asks `EmailReachInterface` whether an email arrives (the `Auth Email Reach Contract` layer) |
| Depends on | UserPreference | `SendEmailHandler` resolves the email language through `UserSettingsContractInterface` (the `UserPreference Settings Contract` Deptrac layer) |
| Depends on | Auth, Library, Transcode, Catalog, Party, SpokenAudio | `EventCategoryResolver` names their event classes to map them to categories: Auth's security events to Security, `LibraryScanCompleted`, `TranscodeJobCompleted` and `TranscodeJobFailed` to BackgroundJobs, `AlbumCreated` to MediaChanges, `PartyInvitationIssued` to Party (the `Party Invitation Event Contract` Deptrac layer), and `NewEpisodesArrived` to Podcasts (the `SpokenAudio New Episodes Event Contract` layer) |
| Depended on by | All contexts | Any context that emits domain events can trigger notifications |

## Infrastructure

### Doctrine Entities

| Entity | Purpose |
|--------|---------|
| `NotificationEntity` | In-app notification persistence |
| `NotificationPreferenceEntity` | User notification preferences |
| `PushSubscriptionEntity` | Web Push subscription data |
| `PushServerKeysEntity` | The server's own VAPID pair |
| `WebhookEntity` | Webhook configuration |
| `WebhookDeliveryLogEntity` | Webhook delivery audit log |

`WebhookRepository` implements `WebhookRepositoryInterface` over `WebhookEntity`.

### Webhook Delivery

| Component | Purpose |
|-----------|---------|
| `DiscordWebhookAdapter` | Formats and delivers payloads to Discord |
| `SlackWebhookAdapter` | Formats and delivers payloads to Slack |
| `HmacSigner` | Signs webhook payloads with HMAC for verification |
| `WebhookDeliveryService` | Orchestrates webhook delivery and retry logic |

### Console Commands

| Command | Purpose |
|---------|---------|
| `app:webhook:list` (`WebhookListCommand`) | List the configured webhooks, without their secrets |
| `app:webhook:create` (`WebhookCreateCommand`) | Add a webhook and print its signing secret once |
| `app:webhook:update` (`WebhookUpdateCommand`) | Change a webhook's URL or categories; `--category` replaces the filter and `--all-categories` clears it |
| `app:webhook:rotate-secret` (`WebhookRotateSecretCommand`) | Replace a webhook's signing secret and print the new one once |
| `app:webhook:delete` (`WebhookDeleteCommand`) | Delete a webhook |
| `app:generate-vapid-keys` (`GenerateVapidKeysCommand`) | Generate VAPID keys for Web Push |

### Security

| Component | Purpose |
|-----------|---------|
| `NotificationVoter` | Authorization voter for notification ownership. No controller calls it; `markRead` and `delete` check ownership in `NotificationController`. |

### PublicId Type Gotcha

The `NotificationRepository.findByPublicId()` method must pass a `PublicId` value object to the custom `PublicIdType` Doctrine column, not a raw string. Passing a string causes the type converter to throw, resulting in a 500 error. Always wrap: `PublicId::fromString($id)`.
