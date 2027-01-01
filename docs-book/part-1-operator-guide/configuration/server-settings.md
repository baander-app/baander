# Server and User Settings

Server and user settings are stored in the database, so administrators and users
can change runtime behavior without restarting the server. They cover audio
transcoding, automatic metadata and lyrics enrichment, scheduled recommendations
and email language, among other things.

## Server Settings

A server setting is a named value in the `system_settings` table that an administrator can change while Bånder runs. The part of Bånder that uses a setting also defines it: its key, its value type, the values it allows and its default. A setting nobody has changed has no row and takes its default. Most settings are read each time Bånder acts on them, so a change applies to the next request, message or scheduled run without a restart, including in workers that are already running. HTTP span capture uses a five-second cache in each web worker; its refresh behavior is described below.

### Changing a setting

The admin panel, the CLI and the API change settings through the same validation:

- **Admin panel.** **Admin → Settings** (`/admin/settings`) lists every server setting by group, with a switch, select or number input and a **Reset** button for each. A setting the server does not act on yet carries a **Not yet enforced** badge. Super administrators can change settings; other administrators see the page read-only, and the admin sidebar links to it only for super administrators.
- **CLI.** [`app:settings:list`, `get`, `set` and `reset`](../commands/app-settings.md).
- **API.** The endpoints below.

| Method | Path | Role | Purpose |
|--------|------|------|---------|
| `GET` | `/api/admin/settings` | `ROLE_ADMIN` | Every server setting with its current value, its stored value and whether the stored value is still allowed |
| `GET` | `/api/admin/settings/definitions` | `ROLE_ADMIN` | Generic server and per-user definitions with type, allowed values and labels, default, group, and enforcement status |
| `PATCH` | `/api/admin/settings` | `ROLE_SUPER_ADMIN` | Change settings; the body is `{"settings": {"<key>": <value>, …}}` |
| `DELETE` | `/api/admin/settings/{key}` | `ROLE_SUPER_ADMIN` | Reset a setting to its default |

`PATCH` checks every key before it writes any. An unknown key or a value its setting does not allow rejects the whole request with `422` and a message for each failing key, and nothing is saved. A malformed body gets `400`. `DELETE` on an unknown key gets `404`.

A stored value can stop being allowed, for example when a setting's allowed values change in a new release. Bånder then uses the default; the API reports the stored value with `storedValueValid: false`, and the CLI marks it `(invalid)`. Setting or resetting the setting replaces it.

### Settings reference

| Key | Default | What it controls |
|-----|---------|------------------|
| `activity.progress_clock_skew_seconds` | `0` | How many whole seconds a video progress report may lag behind the latest saved observation and still update the position. Zero requires a newer timestamp. Future reports use receipt time. See [Member progress](../media/video-matching.md#missing-files-and-member-state). |
| `admin.can_view_users` | `true` | Whether administrators who are not super administrators may list users. See [Who can manage users](../administration/user-management.md#who-can-manage-users). |
| `admin.can_create_users` | `false` | Whether those administrators may create users. They can create only users with the User role. |
| `auth.registration_open` | `false` | Whether anyone may create an account on the sign-up page; labelled **Self-registration** in the admin panel. A new account confirms its address through an emailed link, so open it only when the server sends email. See [Registration and address changes](account-security.md#registration-and-address-changes). |
| `diagnostics.spans_enabled` | `true` with `APP_ENV=dev`; otherwise `false` | Capture HTTP request spans for diagnostics and, when `OTEL_ENABLED=true`, export. See [HTTP request spans](#http-request-spans). |
| `download.grace_hours` | `24`; at least `1` | How many hours the server keeps its copy of an offline download after the device confirmed the file. See [Offline downloads](../media/offline-downloads.md#storage). |
| `download.slots` | `1`; at least `0` | How many offline downloads and size estimates may encode at the same time, on video slots live playback does not need. `0` offers only original files. See [Download slots and live playback](../media/offline-downloads.md#download-slots-and-live-playback). |
| `download.storage_limit_gb` | `100`; at least `1` | Gigabytes of 1024³ bytes that converted downloads and their reservations may take. New ones wait while it is full; lowering it removes no file. See [Offline downloads](../media/offline-downloads.md#storage). |
| `download.unfetched_days` | `30`; at least `1` | How many days the server keeps a prepared download that its device has not fetched. See [Offline downloads](../media/offline-downloads.md#storage). |
| `i18n.default_language` | `en` | The language of emails to users who have not chosen one: `en` (English), `da` (Dansk) or `th` (ไทย). See [Email language](#email-language). |
| `lyrics.auto_fetch` | `false` | Fetch lyrics from LRCLIB for each new track a scan adds that has no `.lrc` file beside it, and for each track without lyrics that a [rescan](../commands/app-library-scan.md#what-a-rescan-repairs) gives an artist credit or a new length. See [Library Management](../media/library-management.md#what-happens-to-new-music). |
| `metadata.auto_sync` | `false` | Match each album a scan adds or changes against MusicBrainz, apply confident matches and leave the rest for review; labelled **Automatic MusicBrainz matching** in the admin panel. See [Automatic matching](../media/musicbrainz-matching.md#automatic-matching) and [Library Management](../media/library-management.md#what-happens-to-new-music). |
| `notifications.admin_alerts` | `true` | Alert administrators when a component's health check reads unhealthy. The web server runs the checks every 60 seconds. See [Health alerts](../administration/notifications.md#health-alerts). |
| `notifications.push_enabled` | `true` | Deliver browser push notifications. See [Notifications](../administration/notifications.md#server-settings). |
| `party.enabled` | `true` | Let users start and join parties; labelled **Parties** in the admin panel. While it is off, new parties, joins of users who are not members yet, requests to join and queue additions are refused; parties already running continue until they end. See [Limits and the hosting permission](../media/watch-parties.md#limits-and-the-hosting-permission). |
| `party.max_members` | `50` | How many people one party admits, its host included, from `2` to `50`; labelled **Largest party**. A join counts against the smaller of this and the size the party was created with, so a lowered limit refuses the next join and removes nobody. |
| `party.max_concurrent` | `10` | How many parties may run at the same time, at least `1`; labelled **Parties at once**. A new party past it is refused until one ends. |
| `party.max_transcode_slots` | `4` | How many transcode slots the members of one party may hold at once, at least `1`; labelled **Transcode slots per party**. One member playback takes one slot however many quality tiers it encodes, and a start past the limit is refused. See [Playing through the party](../media/watch-parties.md#playing-through-the-party). |
| `podcast.ahead` | `3` | How many of the newest episodes of each podcast the server fetches before anybody plays them, from `0` to `50`; labelled **Episodes fetched ahead** in the admin panel. See [Podcasts](../media/podcasts.md#the-files-of-the-episodes). |
| `podcast.max_subscriptions` | `100` | How many podcasts one user may subscribe to, from `1` to `1000`; labelled **Podcasts per user**. A lowered number ends no subscription. |
| `podcast.storage_gib` | `50`; at least `1` | How many gibibytes the fetched episodes may take; labelled **Podcast storage**. Beyond it, the files that nobody has heard for the longest time are deleted, and their episodes stay in the lists. See [Podcasts](../media/podcasts.md#the-files-of-the-episodes). |
| `reading.book_cache_gib` | `5`; at least `1` | How many gibibytes the books that are prepared for reading may take; labelled **Prepared books** in the admin panel. Beyond it, the books unread for longest are deleted, and a book is prepared again when somebody opens it. See [`app:reading:page-cache`](../commands/app-reading-page-cache.md). |
| `reading.page_cache_gib` | `5`; at least `1` | How many gibibytes the pictures of magazine pages may take; labelled **Page pictures** in the admin panel. Beyond it, the pages unread for longest are deleted, and a page is drawn again when somebody opens it. See [`app:reading:page-cache`](../commands/app-reading-page-cache.md). |
| `reading.recognize_text` | `true` | Read the words of magazine pages that are only pictures, one page at a time in the background, so that they can be searched and highlighted; labelled **Recognize text on scanned pages** in the admin panel. Turning it off keeps the words that were recognized. See [Scanned pages](../media/reading.md#scanned-pages). |
| `recommendations.auto_generate` | `false` | Let the scheduled jobs **Measure how songs sound** and **Generate recommendations** work. See [Scheduled recommendations](#scheduled-recommendations). |
| `transcode.enabled` | `false` | Allow on-the-fly audio transcoding when the startup profile permits encoding. It cannot enable encoding in a `remux` deployment. See [Audio transcoding](../media/audio-transcoding.md#audio-transcoding). |
| `transcode.max_bitrate` | `320` | The highest bitrate of a transcoded audio stream, in kbps: `128`, `192`, `256` or `320`. It is also the bitrate used when a client asks for none. |
| `transcode.aac_implementation` | `bac` | The codec implementation FFmpeg uses for AAC encodes and for decoding AAC sources in them: `bac`, `fdk_aac` or `ffmpeg`. See [AAC implementation](../media/audio-transcoding.md#aac-implementation). |
| `transcode.sessions_per_user` | `6` | How many video sessions one account holds at once, admins included; at least `1`. An automatic start takes up to three, a stream copy one, an open disc menu one. See [Video sessions per user](../media/transcoding.md#video-sessions-per-user). |

Every setting in the table is enforced. Four features arrived with server settings and start switched off: audio transcoding, automatic MusicBrainz matching, automatic lyrics fetch, and scheduled recommendations. Turn on the ones you want.

### HTTP request spans

**Admin → Settings → Diagnostics → HTTP request spans** controls capture. It starts enabled only with `APP_ENV=dev`; staging, production and test environments start with it disabled. The setting can also be changed or reset through the [settings commands](../commands/app-settings.md).

Each web worker caches its decision for five seconds. The next request after that starts a lookup beside itself; until the lookup answers, requests follow the last decision. A failed lookup disables capture until a request retries after five seconds. Spans already started finish, and disabling capture keeps retained spans until they are cleared or overwritten. Export requires capture to be enabled as well as `OTEL_ENABLED=true`.

See [`app:server:spans`](../commands/app-server-spans.md#enabling-capture) for commands and buffer behavior. The defaults and refresh rules are defined in [`DiagnosticsSettingDefinitions`](../../../src/Shared/Application/Settings/DiagnosticsSettingDefinitions.php) and [`HttpSpanCapturePolicy`](../../../src/Shared/Infrastructure/OpenTelemetry/HttpSpanCapturePolicy.php).

### Scheduled recommendations

A fresh install has an active scheduled job, **Generate recommendations**, that runs every day at 04:00 UTC in incremental mode. It recomputes the recommendations of the songs that changed, were measured or were played since the last completed run, and of the songs related to them; when no run has completed yet, it takes every song. A second job, **Measure how songs sound**, starts at a quarter past every hour and listens to new and changed songs in the background, one at a time. When it measured any, it starts an incremental run. Each run of either job reads `recommendations.auto_generate` when it fires. While the setting is off, the run does nothing and records `skipped: recommendations.auto_generate is off` as the job's last result.

The setting governs only these two jobs. [`app:recommendation:generate`](../commands/app-recommendation-generate.md), the admin action and schedules an administrator creates for **Generate recommendations** always generate, and they start the measuring too. [Discover](../media/discover.md) shows where members see the result and what a run compares.

You can change the schedule of both jobs, pause them, or switch the generation to full mode in the scheduler admin. A full run compares every song with every other one: 10,000 songs take about a minute to compare by sound, 50,000 about 20 minutes, and storing the result takes longer. That is why the seeded job is incremental.

### Email language

Bånder writes emails in English, Danish or Thai. It picks the language of each email when it sends it:

1. the user's own choice, while Bånder still offers that language;
2. otherwise the server default, `i18n.default_language`, while Bånder still offers it;
3. otherwise English.

Users choose under **Language** in the Account section of **Settings**. The first option, for example **Server default (Dansk)**, names the current server default; choosing it removes the user's choice, so the user follows the default when an administrator changes it later. Administrators set a user's language in the admin user dialog, and operators with [`app:user:setting`](../commands/app-user-setting.md); see [User settings](../administration/user-management.md#user-settings).

At registration Bånder reads the browser's `Accept-Language` header and takes the supported language the browser ranks highest. It ignores `*` and entries with `q=0`, and maps a regional tag such as `da-DK` to `da`. It stores that language as the user's choice only when it differs from the server default: most browsers ask for English, and storing it would tie those users to English after an administrator changes the default. Accounts created by an operator or administrator store no language and follow the server default until one is set for them.

The same choice sets the language of the messages the API returns, such as errors. A signed-in user with a saved choice gets messages in that language. Without a choice, and for requests that are not signed in, the API follows the request's `Accept-Language` header, then falls back to English; the server default applies to emails only.

The language applies to these emails:

- **Password reset and email verification.** Bånder looks up the language when it sends the email: after the HTTP response, or at once when the email comes from a console command. If the lookup fails, the email goes out in English and the failure is logged without the address or the link.
- **Notification emails.** The worker looks up the language when it sends each email, so a change made after the notification was queued, such as a new server default, applies to it.

In-app notifications, push notifications and webhook payloads are always in English.

Each language must have a translation of every authentication and notification message before Bånder can offer it. The [Shared kernel guide](../../part-2-developer-guide/contexts/shared.md#adding-an-email-language) describes how a language is added.

### User settings

Bånder stores a choice when a user saves a setting. A generic setting without a saved choice uses its default. For example, the email setting `language` follows `i18n.default_language`. The generic settings tools also manage video playback choices such as autoplay and subtitle language, and `spoken_audio.speed_percent`, the speed of audiobooks and podcast shows that have none of their own: 50 to 300 in steps of 5, by default 100. Two party settings are user settings, both on by default: `party.count_in_history` (**Count party playback in history**), which users change under **Settings → Party**, and `party.may_host` (**May host parties**), which only a super administrator changes; a guest account never hosts, whatever it says. See [Watch history](../media/watch-parties.md#watch-history) and [Limits and the hosting permission](../media/watch-parties.md#limits-and-the-hosting-permission). Three download settings are user settings that only a super administrator changes: `download.allowed` (**May download**, on by default), `download.max_quality` (**Highest download resolution**, no limit by default) and `download.max_active` (**Downloads at once**, no limit by default); a guest account never downloads, whatever they say. `podcast.subscribe` (**May subscribe to podcasts**, on by default) is changed by a super administrator too; see [Podcasts](../media/podcasts.md#subscribe-to-a-podcast). **May download** also decides whether a member may save the file of a magazine issue; reading it needs no permission. See [Offline downloads](../media/offline-downloads.md#who-may-download). The appearance, audio, player, and layout controls manage their own preferences. [UserPreference settings](../../part-2-developer-guide/contexts/user-preference.md#user-settings).

Signed-in users read and change their own settings through these endpoints:

| Method | Path | Purpose |
|--------|------|---------|
| `GET` | `/api/user/settings` | Every generic user setting with the user's choice, the value Bånder uses, the value after a reset, and where the value comes from |
| `PUT` | `/api/user/settings/{key}` | Store a choice; the body is `{"value": <value>}` |
| `DELETE` | `/api/user/settings/{key}` | Remove the choice, so the setting follows its default |

An unknown key gets `404`, a setting the user may not change gets `403`, and an invalid value gets `422` and stores nothing. Users never read server settings directly; the value after a reset is how the **Language** control learns the current server default. A stored choice that is no longer allowed is presented to the user as no choice.

Administrators read and change a user's generic settings through the admin API and the CLI; see [User settings](../administration/user-management.md#user-settings).

