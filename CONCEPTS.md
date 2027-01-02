# Concepts

> Shared domain vocabulary for this project — entities, named processes, and status concepts with project-specific meaning. Seeded with core domain vocabulary, then accretes as ce-compound and ce-compound-refresh process learnings; direct edits are fine. Glossary only, not a spec or catch-all.

## Identity

### Internal UUID

The persisted identity used inside the application for primary keys, foreign keys and domain events. Public transport contracts do not expose or require it to identify an entity.

### Public ID

An entity's independent public identity, used by public routes, relationships, cursors and realtime messages instead of its internal UUID.

A contextual name for an entity still carries its public ID. Resolving it does not grant access to the entity.

### Browser device token

The client-generated identity of a browser installation within an account, used during device registration and session claims.

It is distinct from the device resource's public ID, which addresses device management and identifies a listening session's active device.

### EQ audio-output token

An optional client-defined identity for the audio output associated with an equalizer profile.

It does not refer to the persisted browser device resource. The profile itself has a public ID.

### EQ profile

A named set of audio processing settings that belongs to a listener's account. The same profile can supply the settings for headphones or speakers on several playback devices.

### Output assignment

The association between one audio output on one playback device and the listener's chosen EQ profile. Two playback devices can give their outputs the same name and assign different profiles to them.

### OAuth client identifier

The registered OAuth client's public ID, used in authorization requests, administration and access-token claims.

It is separate from a token identifier or secret.

### Pushed authorization request

An authorization-code request that a client sends to the authorization server over the back channel, authenticated and with a DPoP proof, before it sends the user's browser to the consent page. The client gets back a short-lived `request_uri`. The browser carries only that `request_uri` and the client identifier, and the user's approve or deny decision uses the `request_uri` up.

Every authorization-code request is a pushed request. The authorization code it produces works only with the DPoP key that pushed it.

## Installations

### Installation

An instance started through the deployment preset from production images built from or published for one source revision. It is the only installation the operator manual documents; worktree previews, the persistent development instance and the [development Compose stack](#development-compose-stack) are not installations.

The source installation builds its images on the host with `deploy/preset/deploy.sh`, which runs the build and deployment tools in the operator image; the [turnkey Compose installation](#turnkey-compose-installation) pulls published images.

### Turnkey Compose installation

An installation started by `deploy/compose/docker-compose.yml`: its `controller` service from the operator image runs the deployment preset against the host Docker daemon, pulls the published application, worker, gateway and database images, and starts the deployment under its own project. The launcher project is named `<deployment name>-install`, separate from the deployment project, and provides `docker compose -p <deployment name> exec` access to the deployment's services.

### Command context

How an operator reaches an installation's services: the `dc` shell function, `docker compose --project-name <deployment name>`, used for `exec`, `logs` and `ps`. A turnkey installation runs the same commands against its deployment project, while `docker compose up -d --wait` and `docker compose down` manage its launcher and controller. The preset's start and stop actions own the services' lifecycle, so `dc up`, `dc run` and `dc down` are not part of it.

### Docker proxy

The preset's allow-listing nginx service between the log agent and the Docker socket. It passes `GET` on the five read routes the agent needs and answers `403` to everything else; the agent mounts only the proxy's socket.

### Secret floor

The least a production secret must hold: 256 bits, written as 64 or more hexadecimal digits or as base64 or base64url of 32 or more bytes; a service password needs 32 characters. `Baander\Core\Secrets` holds the rule, and the boot check, the web server's start check of the [access token secret](#access-token-signing-mode), the preset and its secret generator all apply it. It bounds a value's alphabet and length, not its randomness.

## Local development

### Persistent development instance

The configured local Bånder instance that automatically follows the main development branch and retains its libraries, accounts and settings through ordinary updates.

It runs independently of source edits and branch switches in development worktrees.

### Worktree preview

A local Bånder instance for one development worktree, with its own hostname and
application state. It supports feature verification without changing the persistent
development instance or another worktree's preview.

### Development instance marker

The environment variable `BAANDER_DEVELOPMENT_INSTANCE=1`, which the development lifecycle sets in the application environment of the persistent development instance and of worktree previews. Development-only commands, such as `app:dev:setup` and `app:dev:create-users`, run only under the `dev` kernel or with the marker, so the persistent instance can run them under its `prod` kernel. Production images never carry it.

### Preview worker snapshot

The immutable worker build captured from a worktree when its preview is refreshed.
Live web edits can be newer than this build; preview status identifies the active
worker snapshot so integrated verification can account for that difference.

### Development Compose stack

The repository's `docker-compose.yml`, which runs the development image with the checkout mounted. It is a developer tool, not an [installation](#installation).

### Image role

A named slot in the development tooling's image configuration, such as the gateway, the development Redis or the browser, that says which image the tooling pulls or builds wherever that role runs.

Each role has a default reference, pinned by digest for most images pulled from a registry, and most roles have an environment setting that replaces the whole reference for one command, so a different registry serving the same digest runs the same image.

## Web server lifecycle

### Drain

The web server's single way of stopping: whatever asked it to stop, it stops taking new connections, lets the work it already has finish within a bounded time, tells clients to come back, and exits on its own.

A drain has a deadline, which an operator configures, and a shorter drain window inside it. During the window, client connections are still open: requests in progress and file downloads finish, real-time connections are closed with a code that tells clients to reconnect, the readiness probe reports not ready, and the liveness probe still answers but says the server is draining. Streams still running when the window closes are cut so that the client sees an error rather than a normal end, which lets a player resume instead of skipping to the next track. A drain runs once however many stop requests arrive. Anything that has not stopped by the deadline is killed, and the server then exits with a failure status.
*Avoid: graceful shutdown (for this process specifically), stop.*

### Worker reload

Replacing the web server's worker processes while the server itself keeps running and keeps its client connections. A reload never starts a drain, and a reload requested during a drain is ignored.

### HTTP span capture

The runtime decision to record HTTP request spans for diagnostics, controlled by `diagnostics.spans_enabled`. Each web worker shares a five-second decision cache among its request coroutines. Capture defaults to on only in `APP_ENV=dev`; disabling it leaves existing spans to finish and retained spans available. Export additionally requires `OTEL_ENABLED=true`. See [span capture](docs-book/part-1-operator-guide/commands/app-server-spans.md#enabling-capture).

### Idle service-pool reclamation

The periodic release of free service instances that have outlived their idle interval, retaining warm capacity in each web worker's pool. Instances borrowed by requests or streams remain assigned, and the pool can grow back to its configured concurrency. See [worker memory maintenance](docs-book/part-2-developer-guide/getting-started/development-environment.md#http-spans-and-worker-memory).

## Authentication

### Passkey user handle

The user's public ID encoded for passkey registration, authentication and account signals.

It identifies the account independently of the authenticator's credential ID.

### First-party client

The OAuth client registered with type `first_party` for Bånder's own web, desktop and mobile apps, named by `AUTH_SPA_CLIENT_ID`. Password and passkey login issue tokens only to it, and only its tokens refresh at `/api/auth/refresh`. It is never an OAuth client: the pushed authorization, consent, token and device endpoints refuse it. Its tokens act with the user's full authority only when their [sign-in grant](#sign-in-grant) is a password or passkey sign-in.

A personal access client is not first-party: its tokens are delegated, and its requests go through the consent screen like any other client's.

### Delegated token

An access token without first-party authority: one issued to a third-party app, a device or a personal access client. Its user counts as a plain user, without any administrator role, and it reaches only public routes, the revocation endpoint, which revokes only tokens its user holds, and the routes its granted scopes cover; every other route answers `insufficient_scope`. On the live WebSocket it sends only the message types its scopes cover and never a party message, and its live subscription carries no administration family.

### Step-up re-authentication

Proof that a signed-in user gives before a sensitive change to their own account (their email address or password, setting up or turning off TOTP, and adding or removing a passkey): the current password, plus a current TOTP code when TOTP is enabled, or instead an assertion from one of their passkeys whose authenticator verified the user. Each proof confirms one change. Every mismatch gets one answer and counts against a per-account attempt limit.

### Sign-in grant

The grant that started a refresh token chain: a password sign-in, a passkey sign-in, an authorization code or a device code. Each access token records it, and rotation keeps it. A token acts with first-party authority only when it belongs to the first-party client and its sign-in grant is a password or passkey sign-in.

### Self-registration

Creating an account through the public registration endpoint rather than through an operator's console command or admin action. It is closed unless an operator opens it with the `auth.registration_open` server setting. While it is open, a registration answers the same way, and no sooner than a fixed time after the password hash, whether or not the address already has an account. A self-registered account starts as an [unverified account](#unverified-account).

### Unverified account

An account whose current email address has not yet been confirmed through its verification link, which confirms it only when opened in a signed-in session of that account. Until then, the account reaches only public routes, its own profile, its verification link, resending that link, changing its own address, refreshing its session and signing out, and the web app shows it a verification screen in place of the app.

### Pending email change

A new address a user asked for in a self-service email change that is not yet confirmed. The account keeps its current address, and that address's verification, until the user opens the link sent to the new address in a signed-in session of the account; then the new address replaces it, verified, and every other session of the account ends. Asking for the current address, an operator's email change and a password reset drop it.

### Access token signing mode

How the web server signs and verifies access tokens, set by `OAUTH_ACCESS_TOKEN_SIGNING`: `hmac`, the default, tags them with HMAC-SHA-256 under the access token secret, a file that meets the [secret floor](#secret-floor); `rsa` signs them with the RSA key pair, whose public key `/.well-known/jwks.json` publishes. The mode comes from configuration and never from the token. Only the web process holds the key. Changing the mode or its key ends the access tokens in use and nothing else: clients refresh, and sessions continue.

### Refresh token chain

The sequence of refresh tokens one sign-in produces through rotation. Each rotation consumes the presented token and issues a replacement that links back to it; every token in the chain is bound to the same DPoP key. Revoking the chain ends that sign-in everywhere it was in use and closes the WebSocket connections it opened; it is what logout and reuse detection do.
*Avoid: token family (the vendor term).*

### Credential epoch

A per-user counter that every change to the user's credentials advances, and that each sign-in, authorization code, device approval and refresh token chain records from the moment its credential was verified. The changes are a password change or reset, turning TOTP on or off, an operator's TOTP reset, adding or removing a passkey, and confirming a [pending email change](#pending-email-change). Disabling the account advances it too, so nothing verified before the disable issues tokens after the account is enabled again.

Tokens are issued only while the recorded epoch matches the user's current one, so nothing verified before a credential change can produce a session after it. A change that keeps the requesting session moves that session's chain to the new epoch and revokes every other session of the user. A change requested from a session another change already ended is refused with `credentials_changed`.

### Password hash upgrade

A successful password login can replace an obsolete hash with one made using the current password hashing settings. The user keeps the same password, credential epoch, sessions, and reset links.

### Consumed refresh token

A refresh token that a rotation has already used. It stays stored, marked with the instant it was consumed, so a later presentation can be judged: a lost-response grace or a reuse.

### Lost-response grace

The bounded opportunity to recover a lost token-rotation response by presenting the consumed refresh token again with the same DPoP key while its replacement remains unused.

Recovery issues a fresh pair and revokes the unused replacement. Any other presentation of a consumed token is a reuse, which revokes the chain. The operator can disable the grace; its window is measured on the database clock.

### DPoP store outage

The state in which the shared store behind DPoP nonce and replay checks cannot answer.

The checks stay fail-closed: no proof is accepted, but the server reports temporary unavailability with a retry delay rather than a nonce challenge or a denial, so clients keep their session and retry. Logout and revocation are the exception: they accept a proof whose replay check could not run once every other check passed, log one warning, and revoke the chain.

### Pending logout

A logout the browser has recorded but the server has not yet confirmed. The tab ends its session locally at once; the record keeps the DPoP key pair and the tokens of the ended session so the logout can be signed and sent again on the next start or when the browser is back online, until the server answers that the chain is revoked or gone.

### WebSocket handshake ticket

A single-use credential obtained through an authenticated, DPoP-protected API request that authorizes one WebSocket upgrade bound to the requesting user, access token and browser Origin.

Its short lifetime cannot outlast the access token. Redemption consumes it atomically and checks current token and user state. A ticket is a bearer capability during that window; it does not sign later WebSocket messages.

### Socket reconciliation

The periodic check that closes WebSocket connections whose refresh token chain has no live access token or no longer exists.

The chain is the unit because rotation revokes the token a socket was opened with while the sign-in continues; rotation alone never closes a socket. Logout, revocation and reuse verdicts close sockets immediately; reconciliation provides a bounded backstop for changes made elsewhere and for expiry without refresh.

### Signed delivery URL

A video manifest or segment URL that carries an HMAC signature and an expiry instead of requiring a token. It is a bearer capability: whoever holds a valid one is served, with or without a session, until it expires or the signature fails; the signing endpoint issues one only to a signed-in member of the video's library. A token presented with it must still be valid, and the DPoP proof is not read on delivery routes.

Every child playlist, initialization file, media fragment and subtitle URL inherits the manifest's absolute expiry. Reading a playlist cannot extend it; an authenticated signing refresh can issue a new top-level URL. Expiry refuses new delivery requests after the deadline without revoking bytes already admitted or buffered by the player.

### Book cookie

The cookie `baander_book`, which lets a browser fetch the [prepared files](#prepared-book) of one book. Its value is an expiry and an HMAC signature of the address of these files. The server sets it, for the path of that address alone, when it answers a member with the address, because a frame or a web view sends no token and signs no address inside a book. It is a bearer capability as a [signed delivery URL](#signed-delivery-url) is, lasts between 12 and 24 hours, and never stands in an address or a log.

### Public origins

The origins a deployment answers on: the origin of `APP_URL` and each origin listed in `AUTH_EXTRA_ORIGINS`, such as a LAN address, normalized to `scheme://host[:port]`. The scheme and `Host` a request arrived with never add to them. A DPoP proof may name any of them, passkey ceremonies accept those on the host of `APP_URL` or a subdomain of it, and a response renders the request's origin into its URLs and policies only when the list holds it, otherwise the origin of `APP_URL`. A signed media address carries the origin of the request it answers under the same rule. The WebSocket handshake accepts every origin in the list, unless the operator configured a list of its own for it.

### Super admin continuity

The rule that an install keeps an enabled super admin. Deleting, disabling or demoting the only enabled super admin is refused, from the admin API and the console alike; such changes take turns under one lock, so two super admins who demote each other at once leave one of them a super admin. A disabled super admin does not count, and an install that has no enabled super admin refuses nothing.

### Administrator action

The record of what an administrator, or a console command, did to a party, a party room, a rate limiter, a user's setting or a person of the catalog: who, when, the user it affected and what changed. It is stored with the change itself, read by super admins only and deleted after a year. A deleted account leaves its records without a name.

### Login block

The record of a sign-in attempt that filled the sign-in form's honeypot field: the client address, email, honeypot value and User-Agent, each cut to 255 characters of valid UTF-8. Recording a block deletes the blocks recorded more than 30 days before it.

## Playlists

### Playlist collaborator

A user the playlist's owner has named on a playlist. While the playlist is collaborative, a collaborator may view it and add, remove and reorder its songs, adding only songs their own library membership lets them see; when the owner turns collaboration off, collaborators keep viewing and lose editing. The owner alone changes the playlist's metadata, deletes it and names collaborators; a collaborator may leave; an administrator who is not the owner may view it and nothing more.

### Playlist revision

An opaque marker of the complete playlist state returned with its displayed song order. A reorder must present that revision; if the playlist changed, the caller reloads it before choosing an order again. Hidden songs affect the revision without exposing their identifiers.

## Watch parties

### Watch party

A session in which signed-in users watch movies and episodes together, one after another from its **Party queue**. One member is the host, who steers playback, ends the party, hands the host role to another member, removes members and manages its invitations; a super admin can also end the party or remove a member. While the host has "Everyone controls playback" on, every member steers playback too. When the host leaves, or is **Away** while a present member holds the **Hosting permission**, the role passes to the earliest-joined present member who holds it. An away host keeps the role while no present member holds it. A party whose host left with no such member present plays out its current item if it is playing or holding it, and then ends. A signed-in user who is not a member and opens the party's link sees only the host's name and the party kind, and can send a **Join request**.

### Party invitation

The host's permission for one user, named by public ID, to join a party. A user joins only with an invitation, as an existing member, or as a **Remembered invitee** of the party's **Party room**; the party's public ID alone admits no one. An invitation lasts until the host revokes it, the user is removed from the party, or its party or its user is deleted; joining and leaving do not use it up. The invited user may decline it: the host sees that they did, their own list of invitations drops it, and they can still join, which takes the decline back. Revoking the invitation of a user who has not joined only withdraws it; revoking it for a member also removes them, as removing a member does. A removal bars the user from joining again. A new invitation from the host lifts a host's removal or a declined **Join request**, but a super admin's removal is final. Leaving bars no one, nor does a disabled, expired or deleted account. The party's creator holds one from the party's creation, and invitations follow the party's current host, not the host who issued them.

### Jam

A party in which members listen to songs together, each on their own device. It follows the rules of a **Watch party**, with a host and **Party invitations**, but plays songs from its **Party queue** instead of video. A party is a jam or a watch party from its start and never changes kind.

### Party queue

The up-next list of a **Watch party** or **Jam**. Any member adds items they can see in their own libraries, each item names who added it, and the host reorders and removes items. Skipping an item and cancelling the countdown belong to every member with control: the host, and every member while shared control is on. When an item ends, the next one starts for every member after a countdown, 10 seconds in a **Watch party** and 3 seconds in a **Jam**.

### Join request

A signed-in user's request to join a party whose link they opened without a **Party invitation**. The link shows them only the host's name and the party kind. The host admits or declines the request; admitting issues the invitation, and a declined user cannot ask again in that party.

### Party playback grant

The access a party gives its members to its current and queued items: they can play them from the party and see their titles and artwork even when the items sit in a library they cannot otherwise see. It covers nothing else in that library. It ends when the member leaves or the party ends. Every request for the media checks it again, so no later request succeeds; a response already streaming is not cut off.

### Party timeline

The playback state the server holds for a party: its current item, whether it plays, a position at a server instant, and any pending countdown, hold or item-start wait. The player of every member who has not stepped out follows it. It changes on commands from members with control, on its own deadlines, on reports from following members (an item loaded, buffering while the party waits for everyone, the end of an item whose length is unknown), and when the party ends or loses its last member who may host.

### Following device

The one device on which a party member plays the party: the device a join or "Play here" names, or, when none names one, the first device to report. The web app names the browser it joins from. The member's other devices show "Playing on another device" with "Play here"; choosing "Play here" on one of them makes it the following device. A user is in at most one party at a time.

### Stepped out

The state of a party member who paused, sought or rewound for themselves alone. Their playback no longer follows the party, the host's "Wait for everyone" does not hold playback for them, and returning to the party takes them to its live position.

### Away

The state of a party member whose **Following device** has not reported for 60 seconds; an open connection that sends no report does not keep a member present. The party does not wait for them, and an away host's role passes as it does when the host leaves. A party whose members are all away for 10 minutes ends with its **Party recap**. The next report from the following device makes the member follow the party again.

### Party stage

The main area, beside the party panel, in which a watch party's video plays. While the member browses the library, the video continues as a small picture at the top of the panel. Personal video playback keeps the full-screen cinema overlay.

### Hosting permission

A user's permission to start parties, shown as "May host parties". It is on by default for ordinary accounts and never on for a **Guest account**, and a super admin changes it per user. When the host leaves, the host role passes only to a member who holds it.

### Guest account

A limited account that a super admin creates for someone who joins parties, such as a member's friend. It has a display name and an expiry, sees only the libraries it was granted, and never holds the **Hosting permission**. Its holder sets it up through a one-time link that stops working once used or after 24 hours.

### Party recap

What a party played and who added each item. Every member sees it when the party ends, and it stays available for 30 days, or for as long as its **Party room** exists. A jam's recap can be saved as a playlist that holds the songs the saver can see on their own.

### Party room

A named room that a host owns, with a permanent link, in which parties take place one after another. Anyone who held an invitation to an earlier party in the room becomes a **Remembered invitee** and joins later ones straight from the link; anyone else sends a **Join request**. Deleting the room, or its owner's account, deletes its ended parties with their **Party recap**; a party running in it plays on without the room.

### Remembered invitee

A person a **Party room** lets into its later parties without a new invitation, because they held an invitation to one of its parties. The host's or an administrator's removal from one of the room's parties takes them off the room's list, and so does the room's owner; a declined **Join request** does not.

### Party notice

The message a party member's devices receive about their own place in a party. When the member is taken out, it names why: they left on their own (so their other devices stop following too), the host removed them, an administrator removed them, their access ended, the party ended, or an administrator ended it; it never says which administrator. A join or a new party tells the member's devices outside the party that they joined. A deleted account gets none.

### Party room reconciler

The once-a-second check, in one web server worker, that brings every party's live connections up to date with the parties as stored: it applies deadlines that fell due with no request, sends each new party state, and takes members who left out of the party with their **Party notice**. It delivers what a console command, a scheduled job or another account change did to a party. It works on a party's live connections, which the code calls the party's room, and never on a **Party room**.

### Account departure

What deleting or disabling an account, a **Guest account**'s expiry included, does in the other contexts before it commits. A party member leaves their party with the reason "account deleted" or "access ended", and a host's role passes on as when a host leaves. After a disable commits, the member's party encodes are cancelled; a deletion removes them with the account.

## Rate limiting

### Declared front proxy

A reverse proxy in front of the preset gateway that the operator lists, by IPv4 or IPv6 address or range, in the preset configuration's `listen.frontProxies`. The gateway reads the client address and protocol from a declared front proxy's forwarding headers; for any other peer it uses the connection's own address and protocol. A gateway that listens on a loopback address also declares the edge network's bridge addresses, the source of connections from the host. Web trusts only the gateway, so rate limits apply to each client's real address.

### Limiter subject

The key one limiter counts a request under: a user ID, a normalized email address, a token hash or a client address. A client address counts an IPv4 address on its own and an IPv6 address by its /64, since an IPv6 client can send from any address of its /64; an IPv4-mapped IPv6 address counts as its IPv4 address, and a zone suffix is dropped. A limiter that counts a client's network uses the /24 of an IPv4 address.

### Limiter generation

The shared identity of one named limiter's state, replaced when that limiter is cleared.

Replacement makes previously read state unwritable without scanning subjects. Consumers retry against the new generation; other named limiters retain their own state.

### Limiter revision tombstone

An empty subject state whose opaque revision outlives the snapshots that could otherwise mistake it for an earlier absence.

An absent read or per-subject reset retains this marker so a paused writer cannot restore stale state after expiry.

## Provider requests

### Public destination policy

The destination check shared by metadata, radio station catalog and push transports, admitting approved HTTPS hostnames on the standard secure port only when every resolved address is public.

It pins an approved address while preserving TLS hostname verification and has no LAN exception. Webhooks and operator-configured lyrics retain separate policies.

An IPv6 address that carries an IPv4 address, in mapped, translated, compatible, NAT64, 6to4 or Teredo form, counts as that IPv4 address; site-local and local-use NAT64 addresses are never public. The same address classifier judges webhook destinations, whose LAN allowlist applies to the carried IPv4 address.

### Bounded provider read

Reading a provider's answer only up to a byte limit, 16 MiB unless the adapter names another. A longer answer fails the request, and no more than the limit is held in memory.

## Media availability

### Library

A watched directory whose discovered media populates the catalog and whose membership determines a user's access to its media.

### Media folder

A folder of the host that an installation reads where it is. Web and the workers mount it
read-only at `/media/<name>`, together with every file system mounted inside it; the name
is also the slug of its library. A start leaves out a media folder that is missing, empty
or closed to the server and takes it back at a later start, while its library keeps its
titles. The media volume, at `/storage/media`, holds collections that were copied instead.

### Kept library

A [library](#library) of podcasts whose files Bånder gets and keeps itself. Its folder lies in the
server's own storage, is named by the library's public ID, and comes and goes with the library. A
scan asks for new episodes and never reads the folder.

### Media container table

The Shared kernel's list of the containers a library may hold, each with its file extensions, the FFmpeg demuxer that must recognize its content, and the media type of its original. Discovery, the import check, every FFmpeg and ffprobe input clause and an original's response type read it; a file whose probed format is not a container of its kind is not imported.

### Accepted directory

A discovered directory whose file-index updates and ingestion intent committed
together. The scan summary counts these directories as queued. Acceptance does
not mean the asynchronous transport has received the message or catalog ingestion
has finished; the outbox relay owns that handoff and its bounded retries.

### Available source

A library file whose latest successful discovery recorded it as present. A completed
scan or queued import that confirms the file is gone marks its retained index record
unavailable. A file whose folder is missing, empty or unreadable keeps its state, because
its drive may only be disconnected. A later scan restores availability and queues the returning file even
when its content is unchanged. This observation does not
guarantee that the file is still reachable at playback time. A catalog track
without an index observation is unavailable until a scan confirms its source.

### Library confinement

The rule that a media file is read only when its resolved path stays inside the library that owns it. Links that escape the library are skipped at scan time, and a playback, transcode or metadata read of an escaping path is refused rather than served; a refusal is distinct from a file that is simply missing.

## Member input

### Member-input bound

A size limit on a value a member writes, enforced both when the request is validated and by a database check on the stored row. The check measures the value as a write produces it, so a stored row that passes the bound also passes when it is rewritten.

## Catalog

### Person

The Catalog identity for an individual credited in movies, television or
music. A Person can have several verified provider identifiers and can link to
multiple individual Artist identities. A reader sees the Person and their
credits through works in libraries they can access.
[People and credits guide](docs-book/part-1-operator-guide/media/library-management.md#people-and-credits).

### Person credit

The link between a Person and a cataloged movie, TV series or episode.
It records a cast or crew role and can include a character, credited name and
billing order. The Person profile also shows song and album credits through
linked Artists. [Person credit input](src/Catalog/Application/Port/PersonCreditInput.php),
[People read repository](src/Catalog/Infrastructure/Doctrine/Repository/PeopleReadRepository.php).

### Director

A Person with a directing credit on a movie. Director browsing derives its
visibility and counts from the reader's accessible movies. The original
Director public IDs still identify those People.

### Movie director credit

A movie crew credit with the director role. A movie can credit several
directors, and a Person can hold other roles on the same movie. Normal movie
enrichment fills missing credits. Forced refresh replaces complete provider
sets, including successful empty results. Unavailable sets keep their stored
credits. [Library guide](docs-book/part-1-operator-guide/media/library-management.md#people-and-credits).

### Movie franchise

A group of movies identified by their provider's collection metadata. In
Bånder Web, a franchise shows the movies the member can access, in release
order. [Franchise query](src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php).

### Love

A member's mark on a song, album, artist, movie or magazine title they can see. A member has at
most one love per item, stored with the time it was set and apart from play
history: a member can love an item without playing it, and removing a love
leaves the play history intact. Bånder Web calls loves Favorites and lists them
newest first. A merge moves loves to the surviving item; deleting the item or
the account deletes them.
[Member love service](src/Catalog/Infrastructure/MemberLove.php),
[loves of titles](src/Reading/Application/CommandHandler/SetPublicationLoveHandler.php),
[love store](src/Activity/Infrastructure/Doctrine/LoveStore.php).

### Rating

A member's judgment of a song, album or artist they can see, from 1 to 5. A member has
at most one rating per item, and a new one replaces it. A rating stands apart from a
**love**: setting one leaves the other as it is. Only the clients of the
Subsonic-compatible API set and show ratings, and each shows a member no ratings but
their own. A merge moves ratings to the surviving item, where a member who rated both
keeps the survivor's; deleting the item or the account deletes them.
[Rating store](src/Activity/Infrastructure/Doctrine/RatingStore.php).

### Personal movie collection

A named, ordered group of movies that a member makes for themselves. A movie
can appear in several of the member's collections. The member's library access
governs which movies they can see in each collection.
The movies plan's requirements record the design (`git show 9b382b06b:docs/plans/2026-11-30-1729-feat-web-movies-experience-plan.md`).

### Artist credit

The link between a song or album and one artist, with a role such as primary. The
scan derives credits from file tags and resolves the artist by its MusicBrainz artist
ID when the file carries exactly one, otherwise by its exact name, preferring the
oldest artist without an ID when several share the name. Alias names that share an ID
therefore credit one artist. A credit keeps its credited name: the name the song was
tagged with, which the song shows and lyrics lookups send even when the artist's own
name differs. A tag with several separate artist values credits the first value's
artist under all values joined by "; ". A file that names its artists one by one with
one MusicBrainz artist ID each credits every named artist by its ID instead: the first
as primary under the joined values, the others as featured. Artist credits are not
lockable fields; a rescan of an unchanged file adds credits only to a song or album
that has none, and a retagged file replaces its song's credits. Credits a MusicBrainz
match set are the exception: a retag keeps them unless its tags credit the song's
artist by MusicBrainz ID. A credit an admin adds, changes or removes on such a song ends
the exception in the same transaction, so the next retag replaces the song's credits. A
hand change to credits follows the catalog lock order.

### MusicBrainz match

The link between a song, album or artist and its MusicBrainz entity: a recording, a
release (one edition of the album) or an artist. An admin chooses it from candidates
ranked by Bånder's own fit score, or automatic matching applies it: the release that an
album's files name in their tags when every song fits it, or else one album candidate
that clearly fits. An album's own title that finds no release and ends in a
comma-separated list in square brackets, such as its label, catalogue number and
country, is searched once more without the list; the stored title stays as it is, and the
catalogue number chooses between editions. A
match records MusicBrainz IDs and sets artist credits from MusicBrainz, so a tag such as
"Post Malone, Luke Combs" becomes a primary and a featured artist. An artist the new
credits leave without any credit merges into the artist that took over its primary
credits, or is removed when it had none, unless an admin applying the match keeps it; an
artist given an ID another artist holds merges into that artist. A match fills empty
fields; only an admin's ticks replace a value, and never a locked one. It never writes
the media file. An album or song match that creates an artist with a MusicBrainz ID, or
gives an artist its ID, queues that artist's artist sync once it commits.

A match outlives rescans and retags, except that tags crediting the artist by
MusicBrainz ID replace its credits and a value the new tags carry replaces that field's
matched value. An album that automatic matching cannot match with confidence needs
review by an admin.

### Album match queue

The albums waiting for automatic MusicBrainz matching, which are matched one after
another in the background. While automatic matching is on, an import or rescan adds each
album it touches that has no match yet or that holds songs no match has compared, and an
album merge adds its target, whose moved songs count as not compared; an admin's
metadata sync adds them whatever the setting says. An admin's album match that leaves the
album with a release adds it again, as an import would, when one of its songs is still
not compared. A confident match is applied. A matched album's new songs are paired with
its stored release; that match fills the album's empty fields and a missing cover but
never writes the album's own artist credits, and it writes nothing when another match
compared one of those songs, or one pairs differently, after the queue read the album. Any
other album leaves the queue needing review and stays on the review list until an admin
applies a match or starts a metadata sync, or until an import finds that its number of songs
changed or that files changed since name a release, and it is queued again. An outage
of MusicBrainz or the Cover Art Archive keeps the requests and pauses the whole queue; a
problem with one album only delays that album. A cover the Cover Art Archive refuses is
neither: the match is applied without the cover. A request made for an album while a run
is matching it waits beside that run's match claim and starts no second run; when the
run ends its claim, the album waits for a match again from that request's due time,
except after an outage, which keeps the earlier due time.

### Match claim

The hold one run of the album match queue has on the request it is matching, so that no
other run takes the same album: an ID the run chose and an expiry 15 minutes ahead,
stored beside the request, whose due time the claim never changes. A request made for
the album during the claim waits beside it. A run records its outcome only while its
claim holds. A claim whose run died lapses on its own, and the request is then matched
again.

### Account lock order

The order in which a writer of a user's account takes its locks inside one transaction:
the user's row (`FOR NO KEY UPDATE`, through `lockCredentialEpoch()` or `lockAndFind()`),
then that user's email verification and password reset token rows, then a deletion's
cascades. Each writer works on the user as read under the row lock, and token issuance
checks the credential epoch and whether the account's access has ended on that copy.
Two writers of one account therefore queue at the user's row instead of deadlocking on
a token row, and the later one sees what the earlier committed. Mail goes out after the
commit. A deletion ends the account in a first transaction and marks it, then deletes what only
the member sees in parts, and the account with the rest last; only that last transaction reaches the
cascades. See [account security](docs-book/part-2-developer-guide/contexts/auth-account-security.md).

### Catalog lock order

The order in which a catalog writer takes its locks inside one transaction: the rows of
the albums it writes, then the import identity keys of every artist and genre it names
(an artist's name, its MusicBrainz ID and a genre's slug), then the rows of the artists
it may credit, merge or remove, then the rows of the songs it writes. Rows of one kind
are locked in ID order and the identity keys in one sorted pass. A writer takes only the
kinds it needs and never goes back to an earlier one, so two writers that follow the
order do not each wait for a lock the other holds. A match apply to an album takes all
four kinds; a retag takes the identity keys and the rows of the retagged songs. A hand
change to an artist's credits takes the album's row for an album credit, the keys of the
artist's name and ID, the artist's row, and the song's row for a song credit. An album
merge takes both album rows, the source's for deletion, then the rows of every song of
both albums, then the plays, loves and ratings it changes, and last the rows of the playlists that
hold a duplicate song. A match apply ends with its merges and removals. Until then a member can
play and love every artist whose row it holds. Before the first merge it locks the artists that go
against that too, and then their plays, loves and ratings, in the order an account deletion locks a
member's. An artist sync takes only the artist's row. After its locks a writer reads the catalog again and
acts on what it finds, because another writer may have committed while it waited.

### Artist sync

The fill of an artist's empty fields from MusicBrainz, looked up by the MusicBrainz ID
the artist already holds: sort name, type, country, disambiguation and the two ends of
its life span. It leaves the artist's name and ID, every field that holds a value and
every locked field as they are, and it leaves an artist without an ID alone: nothing
fills an artist from a search by its name. An album or song match queues it once it
commits, for each artist it created with an ID or gave one. An import does the same after
each batch while automatic matching is on, except for an album artist that only the
import's album credit creates. An administrator's metadata sync queues it for every
artist with a stored ID and one of those fields empty. An artist whose sync is queued is
not queued again, and the syncs of every producer fall due two seconds apart. Once
MusicBrainz has returned the artist for an ID, reported the ID unknown, or answered with
the artist it merged the ID into, Bånder does not ask it about that ID again for 30
days; a merged ID is logged and left for an admin to re-identify.

### Duplicate song

In an album merge, a song of the source album whose file hash a song of the target
album holds. The target's song is kept, the oldest when several hold the hash, and the
duplicate is folded into it, inside the merge's transaction: its playlist entries, plays,
loves and ratings move to the kept song, and its lyrics do when the kept song has none. The
duplicate's own row is deleted with its credits and genres, and its file stays on disk.
A song without a file hash is never a duplicate.

## Video library

A TV library groups files by series and episode. A movie library groups a feature,
its versions and its extras by folder. Members see titles with available files in
a library they can access. When a drive goes offline, its titles retain their
matches, file assignments and member state. They return when the files are
available again. See the [operator manual on video matching](docs-book/part-1-operator-guide/media/video-matching.md).

### Disc backup

A stored DVD-Video or Blu-ray disc represented as an ISO image or a directory with
its authored structure intact. That structure describes title playback order,
tracks and chapters, and supplies the disc's authored menus when present.
See the [DVD-Video format notes](https://ffmpeg.org/ffmpeg-formats.html#dvdvideo)
and [VideoLAN's Blu-ray navigation description](https://images.videolan.org/developers/libbluray.html).
A folder backup with more than 100,000 files and directories, its Blu-ray
`CERTIFICATE` folder included, is refused at scan and at play.

### Disc title binding

The link between one title of a [disc backup](#disc-backup), identified by the
backup and its title key such as `dvd:title:1`, and the Catalog Video that plays
it. Every title of a confirmed backup is bound. The longest linear title is the
backup's feature and becomes a version of the movie, unless the backup is a
[bonus disc](#bonus-disc). Each other linear title with a video stream that lasts
30 seconds or more, rounded to whole seconds, becomes an [extra](#extra) of the
same movie. A title that stops qualifying, or leaves the disc's title table, loses
its placement but keeps its binding. A title whose stream probe fails cannot play;
scans probe it again a day after the failure, or as soon as the disc's
[source revision](#disc-source-revision) changes. A backup that disappears and
returns keeps its Video IDs, so resume positions survive. Members who can read the
library can play any bound title, including one only an authored menu reaches.

### Bonus disc

A [disc backup](#disc-backup) whose feature runs under half the length of the
longest version or disc feature that another source gives its movie. It adds only
extras, its feature among them. Every disc on a movie is judged against the same
longest length, so the order of scanning does not matter. Two scans that judge
discs of one movie at the same time take turns, also when the discs lie in
different folders, so neither uses a length the other is still changing. A version
that a file adds takes effect at the disc's next scan. The movie's page offers its
menu beside that of the version's own disc.

### Disc source revision

A fingerprint of a disc backup's confirmed title and chapter tables. A changed
revision refreshes the title's stream probe and presentation identity while the
[disc title binding](#disc-title-binding) keeps its Video ID.

### Disc menu session

One player's live run of a DVD or Blu-ray menu, keyed by the member and the
player's playback client; opening one closes that player's other open session.
A media worker child runs the confined menu runtime for the session's whole
life and encodes the menu's moving pictures on a video slot. Only the owning
player reads or feeds it, and state changes reach that player over the
WebSocket. The statuses are `preparing` (queued for a worker), `menu` (the menu
shows and takes input; a DVD's quizzes and galleries play here too), `content`
(the player plays a title the menu started), `failed` and `closed`. In `content` the runtime stays alive but gives its video
slot back; it asks for a slot again through the same admission when the viewer
returns to the menu, the title ends or a Blu-ray pop-up menu opens. A pop-up is
`content` with an overlay flagged `popup`. A `menu` or `content` session whose
worker stops renewing its lease fails, with the same message, when its player next
reads it or the daily cache sweep finds it, whichever comes first, and the client
opens a new one. A session also fails once its
runtime passes a bound: more private data memory, threads, written-file bytes,
scratch bytes, session-directory bytes or presentations in one navigation than a
menu may use, each with its own
member-facing message and the session's directories gone with it. It also fails at
its next lease renewal once its owner can no longer read the disc's library or the
account is disabled. An open session counts toward the
member's `transcode.sessions_per_user` share like a transcode session, with
the member's last input or its first menu as its sign of life; a menu, or an
open pop-up menu, left without input for ten minutes fails with a message to open
it again, and a title left without input for six hours fails the same way; when a
session fails while its title plays, the title plays on without its menu return.
Each media worker keeps at most four sessions in `content` without a video slot.
When a fifth parks, a parked session waiting to show its menu takes a free slot;
if none is waiting, the longest-parked one fails with its own message. The movie
page keeps a `content` session, still read, for five minutes after the viewer
closes the title's player, so Disc menu returns to the menu from there. A title started from the player's
open menu starts fewer automatic quality tiers so the menu fits beside it.
The daily cache sweep fails each `menu` or `content` session whose worker's lease
lapsed, then deletes a failed or closed session more than a day after it ended.

### Disc entry point

A place in a disc title where playback can start exactly, with the presentation
time at which the keyframe read there plays. In a DVD title it is each cell start
and roughly every 30 seconds inside a cell, a VOBU whose first block the metadata
reader can address, and it records the time to pass to FFmpeg's DVD seek, chosen
so the seek lands on that VOBU. In a Blu-ray playlist it is a keyframe about every
5 seconds, and it records the byte offset into the playlist's stream at which the
keyframe starts; FFmpeg reads from there with one byte seek instead of its slow
time search. A Blu-ray playlist with entry points also states its keyframe gap,
the longest stretch between keyframes in its EP map, from which a stream copy
takes its HLS target duration without reading the playlist. A DVD seek enters at the latest entry point before the target and
trims the remainder; a DVD title without entry points enters at its chapter start.
A Blu-ray encode or copy enters at the latest entry point at least a second before
the target; a Blu-ray title without entry points seeks by time. A title scanned
before the reader listed entry points has none until the next scan.

### Provider order

The order in which a library tries its metadata providers. A new TV library tries
TheTVDB, TMDB and the [local provider](#local-provider). A new movie library tries
TMDB and the local provider. An admin can reorder all supported providers, including
those currently switched off or missing a key. The new order applies to unmatched
titles. Existing titles keep their match until an admin requests a re-match.

### Local provider

The provider that reads Kodi-style NFOs and artwork such as `poster.jpg` beside
the media. A title NFO
such as `tvshow.nfo` or `movie.nfo` can supply metadata or just an IMDb, TMDB or
TheTVDB ID. With the local provider enabled, these IDs can identify the title at
an online provider. Switching it off also turns off NFO identification. Folder
tags still work. The local provider reads files without modifying them and
requires no credentials. NFO cast members need a recognized provider ID to become
credits.

### Provider switch

A server-wide setting on each metadata provider. Switching a provider off stops
new calls to it and preserves what it supplied. Matching skips a disabled or
unconfigured provider. If a configured provider goes down, work that needs it
waits for its retry. Work for other available providers can continue.

### Video match

The link between a series or movie and one provider's entry for it. A folder tag
such as `{tvdb-121361}` or `{tmdb-603}` supplies an ID for direct lookup. Without
an ID, matching searches the library's usable providers in order. A searched
candidate needs a score of at least 90 and a lead of at least 10 points over any
runner-up to apply automatically. Unresolved titles appear on the admin review
list. Hand matches, ordering choices and file assignments survive rescans.

### Episode ordering

A provider's arrangement of a series into seasons and episodes. Aired, absolute
and DVD orders can place the same file on different episodes. A series stores
the exact ordering ID an admin selects from those the provider offers. Season 0
holds specials. A refresh that loses the selected ordering keeps the last known
placement and sends the change for review.

### Multi-episode file

One file that plays several episodes, for example `S01E01-E02`. Those episodes
share the file's [resume position](#resume-position). When playback passes 90%
of its runtime, each episode it plays in the opened library receives a watched
mark for that member.

### Intro segment

The interval from the start of an episode's title sequence to the point where
the episode resumes. Its
boundaries use the timeline of the file being played. A cold open can precede
the interval. Each intro in a [multi-episode file](#multi-episode-file) has its
own boundaries.

### Episode outro

The first end credits for an episode on the timeline of the file being played.
A mid-credits or post-credits scene can follow. The planned player countdown
starts at this boundary when it is known.
[Episodic viewing plan](docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md)

### Extra

A trailer, featurette or other companion video recognized by its folder or
filename suffix, or a qualifying title of a [disc backup](#disc-backup) other
than its version (see [disc title binding](#disc-title-binding)). Extras play
from the series or movie page. A disc title is named by its number and length,
and by its disc when the movie has extras from several discs. Each extra keeps
the member's resume position, also when the disc's menu starts it. Extras are
excluded from episode totals and do not set a watched mark.

### Resume position

The last playback position for one member and one video file. Each version has
its own position. Reopening a title uses the last played available version when
possible, and the player offers Start Over. Browser handoffs carry the opened
title together with the file. A re-match or reassignment keeps that file's
position. Playing past 90% clears it. By default, a report must be newer than the
saved observation. An operator can allow a report a few seconds behind to
update the position. The saved observation time stays at its latest value, and
a report from before a clear cannot restore the position. If a device reports
a time in the future, the server uses the time it received the report.

Party playback never records a resume position: the server drops a member's
progress report for the current item of a party they take part in. When a party
plays a movie or episode to its end, each member who was following it gets the
[watched mark](#watched-state) if their "Count party playback in history"
setting is on and the title is in one of their own libraries. That mark clears
the title's resume positions, as a mark set by hand does. A party that stops
before the end changes no member's position.

### Watched state

A member's mark on an episode or movie. Playback past 90% sets the mark, and a
partial rewatch keeps it. Members can mark or unmark a movie, an episode, a
season or a series by hand. Either action clears the affected resume positions.
Season and series actions cover episodes with available files at the time.

### Continue Watching

The planned member row for playable movies and episodes with a saved
[resume position](#resume-position), including partial rewatches.

### Up Next

The planned member row for the next playable unwatched episode of each
recently watched series. It follows the member forward in the selected
[episode ordering](#episode-ordering). A series with an episode in progress
appears in Continue Watching until the member finishes it.
[Episodic viewing plan](docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md)

A replacement file starts with its own position and keeps the title's mark.
Reassigning a file copies the marks from its old episodes to the episodes it
now plays. An old episode keeps its mark while it still has another file.

### Waiting screen

What the web video player shows from a skip, a start, a quality, audio or subtitle change, or a stall until the element presents a frame at the target, playing or paused. A placeholder shows at once, a spinner after 0.5 s, and after 3 s a line naming the **preparation stage**, or the cause while the server has reported none; after 30 s the line says the wait is taking longer than usual and offers nothing further. The placeholder is the timeline preview frame of the target for a skip or a start at a saved position, the title's artwork for a start from the beginning (a movie's backdrop for the movie and its extras, a series' backdrop for its extras, an episode's still, also for an episode the player advanced to; black without one), the frame captured before a change, and otherwise the dimmed live frame. The player's error replaces the screen and offers Retry, which starts the title again behind a start wait at the position the viewer last saw.

The screen covers the player on the tab that plays and takes no input, so the controls under it stay usable. One waiting value in the video presentation store holds it: the overlay's seek and the detail page's Play begin it at the input, and the player takes it over when the command reaches it. A burst of skips moves one wait and keeps its start time. The playback waiting feedback plan records the design (`git show 9b382b06b:docs/plans/2026-12-11-1940-feat-playback-waiting-feedback-plan.md`).

## Reading and spoken audio

### Publication

A titled magazine, newspaper, [comic](#comic) or other PDF in a library of the type
`publication`. It holds [issues](#issue); a file whose name says nothing about an issue is
a publication with one issue. A publication is read from left to right, or from right to
left once one of its comics says so or an administrator sets it.

### Issue

One number of a [publication](#publication), with what its files say of it: date, week,
number, month, year or the name of its story. Its kind, magazine or [comic](#comic), is that
of its first file and stays. Reading positions and read marks belong to the issue. Members
see it while at least one of its [copies](#issue-copy) is there.

### Comic

An [issue](#issue) whose file is an archive with a picture for each page: a `.cbz`, `.cbr`,
`.cb7` or `.cbt` file. It has no words, and its number within its year gives its place among
the issues. What the `ComicInfo.xml` in the archive says of the comic wins over the file name.

### Issue copy

One file of an [issue](#issue). Two files are copies of one issue when their
publication, their page count and the picture of their first page agree, and two comics
only when neither their numbers, nor their years, nor their stories say otherwise. A comic
and a PDF never are. An administrator can join and separate copies. The best copy, one that is there, can be read
and has a text layer, gives the issue its pages.

### Page picture

A page of an [issue](#issue) as a JPEG, drawn by the media worker when a reader first asks
for it. Pages are drawn eight at a time and kept until the folder passes its limit. What nobody waits for gives
way to what somebody does. Small pictures of the pages near the one that is read follow without being asked for.

### Recognized page

A page of an [issue copy](#issue-copy) that is only a picture in its file, and whose words
the server has read from that picture with Tesseract. It can be searched and marked like a
page with a text layer; some of its words are wrong or missing. A page with any words in
the file is never recognized.

### Reading position

The page a member last saw in an [issue](#issue), with the time of the report. Showing
the last page, or the member's own choice, sets the read mark, and the issue then opens at
its first page again.

### Page mark

What a member leaves on a page of an [issue](#issue), with a note if they wrote one: a
bookmark of the page, or a highlight, which marks a passage in one of four colors. It
belongs to the issue and the page number, not to a [copy](#issue-copy), and is only ever
shown to its member. An issue has at most one bookmark of a member on each page, and any
number of highlights. A mark in a [book](#book) is the same at a [place](#place-in-a-book).

### Book

An EPUB book in a library of the type `book`, with its title, authors, series and number. It
has one or more [files](#book-file). What its files state is completed by their names, and a
field that an administrator corrects stays. A book that is spoken is an
[audiobook](#audiobook), and the two do not know each other.

### Book file

One file of a [book](#book). Files with the same text are one book, whatever their names and
covers are; pictures and spaces do not count. An administrator can join and separate books,
and no import undoes that. Members read the file that has been there longest, because the
numbers of the [places](#place-in-a-book) count its text.

### Section

A document of a [book](#book) in its reading order, counted from 1. It is shown for itself,
and it has nothing to do with a chapter: a chapter is an entry of the table of contents,
which leads to a [place](#place-in-a-book) and can begin in the middle of a section.

### Place in a book

A [section](#section) and a character in it, counted from 0, by rules that the server and
all clients share. Beside the numbers the server keeps the words around a place and the share of
the book before it. When the text of the book changed, it finds the place by these words,
the nearest one to the old share, and where they are gone the numbers stay.

### Prepared book

The files of a [book](#book) that a client shows: sections, styles, pictures and fonts,
rebuilt from what is allowed. The server makes them when somebody first opens the book and
keeps them until the folder passes its limit. The client never opens the EPUB file.

### Back matter

What follows the text of a [book](#book), such as notes, an index or advertisements. A book
is read when the end of what is on the screen reaches it, or the end of the last section in
reading order when nothing says where it begins.

### Audiobook

One recording of a book, in one file or in many, played as one item with one length and
one list of chapters. The same title by another narrator is another audiobook. It is known by
its files, so it stays the same when these are renamed, moved or retagged.

### Audio digest

What identifies the audio of a file without its tags, pictures and chapters. An
[audiobook](#audiobook) recognizes its files by it after a program changed tags and names at
once.

### Placed file

A file whose [audiobook](#audiobook) an administrator decided by joining or splitting books. No
scan moves it to another book, and a new file beside it joins the same one.

### Podcast show

A folder of [podcast episodes](#podcast-episode) in a podcast library, with those in its season
folders, or the episodes of one [podcast feed](#podcast-feed). It is not a series, which holds videos. A member can turn its order around and give it a
speed.

### Podcast feed

The list of episodes that a publisher keeps at an address. A member subscribes to it, and Bånder
reads it again at regular times. One feed is one [podcast show](#podcast-show) of a
[kept library](#kept-library). Its address can hold the key of a subscriber.

### Awaited subscription

A podcast from a list that a member brought from another app, until Bånder has subscribed to it. One
that could not be added keeps its reason until the member removes the note. When it is added, it is a
[podcast feed](#podcast-feed) like any other.

### Awaited episode

A [podcast episode](#podcast-episode) from a [feed](#podcast-feed) whose file is not on the server:
nobody has asked for it yet, or it had to make room. It is in the lists with everybody's places and
marks, and Bånder gets its file when somebody plays it.

### Podcast episode

One audio file of a [podcast show](#podcast-show), known by its [audio digest](#audio-digest), or an
[awaited episode](#awaited-episode). It
has the date on which it came out, and what told that date. The date is uncertain when only the
time of the file tells it.

### Listening position

The file and offset at which a member stopped in an [audiobook](#audiobook) or a
[podcast episode](#podcast-episode), with the time in the whole item. The time serves only while the file does not
play. A [resume position](#resume-position) is the counterpart for videos.

### Finished mark

The time at which a member reached the last minute of an [audiobook](#audiobook) or a
[podcast episode](#podcast-episode), or marked it as finished. It takes the place of the
[listening position](#listening-position), so the item opens at its beginning, and playing it again
takes the mark away.

## Recommendations

### Recommendation origin

Who wrote a stored recommendation: the generator, or a member through the API. A member keeps at most 1,000 rows they wrote, and the generator is never capped. A member's listing shows their own rows and the global ones.

### Sound measure

Sixteen numbers that describe the timbre and rhythm of a song, read from up to two minutes of its file. The distance between two songs' numbers says how alike they sound. A measure has a version; a song measured with another version, or from a file that has changed, waits to be measured again.

### Measuring round

One pass through the songs that wait to be measured, in short turns that queue each other. One round runs at a time. A round that measured a song ends by starting an incremental generation run.

## Lyrics

### Bulk lyrics run tally

The counts one bulk lyrics run keeps of the songs without lyrics it walked: the songs
it skipped for a missing primary artist credit or a missing length, the fetches it
queued, and the outcome of each queued fetch (found, no match, rejected or
unavailable), counted once per song however often the fetch is delivered. A fetch
skipped because its run was cancelled, or whose song was deleted, counts toward no
outcome. `app:lyrics:status`, the admin sync-status route and the admin lyrics page
show the tally of the run whose walk finished last. It lives in Redis with the run's
other tracking and expires with it, a day after the run's last fetch was due, or a day
after it finished when it queued nothing.

### LRCLIB pace and pause

The two limits on requests to LRCLIB that all web and worker processes share. The pace
is one request every two seconds for all of them together: each request first takes a
turn under the `lrclib` rate limit and waits for it. The pause is what LRCLIB asks for
when it answers that requests come too fast: no process sends until it ends, after the
seconds the answer names, one hour at most, or after 5 and then 15 seconds when it names
none. A request that cannot be sent within its caller's wait, 10 seconds for a request
someone waits on and 30 for a queued fetch, is not sent and counts as LRCLIB being
unavailable.

## Playback destinations

### Playback destination

The Bånder client or external receiver selected to play a listener's media.
An external receiver may use AirPlay, Chromecast or DLNA; it is not necessarily a registered Bånder device.
A registered Bånder destination is a browser tab, of kind `browser`, a TV in the native client's 10-foot mode, of kind `tv`, or a phone or tablet, of kind `mobile`; the session treats the three kinds alike. A TV can refuse a send as declined at the TV (`declined_at_destination`) or as busy (`destination_busy`), with another send or because nobody can see it. A phone that shows no picture refuses films as busy and takes music. The sender is told which.

### Local casting companion

A Bånder component on the receiver's network that supplies discovery and control when the browser or remote server cannot provide them directly.
It connects the listener's home receivers to playback controlled through Bånder.

### Companion association

A paired local companion process bound to one listener account and one Bånder device identity through a revocable credential. An authenticated listener creates a one-use, short-lived pairing code; the companion redeems it once to receive its credential, which it stores locally and presents only to obtain short-lived channel tickets and receiver grants. The association is independent of a browser sign-in: browser logout does not revoke it, while unpairing, account disablement or credential revocation ends its channel authority and receiver grants. A companion connection uses a dedicated scope that can register only its own DLNA or Cast destinations and answer only their playback commands; it never holds a browser endpoint capability or general user authority.

### Receiver media grant

A revocable capability issued for one account, playback session, destination and current media item that lets an external receiver fetch only its own playback resources. The grant token is an opaque bearer value in receiver media URLs; the server stores only its hash. Delivery requires the session to remain active on that media, or an open transfer to start it at that destination, and renewal or revocation is an authenticated account operation that rechecks library access and never comes from a media URL. Grants never carry browser access or refresh tokens or DPoP keys.

### Playback endpoint

A live player instance that can execute and report playback for a destination, such as one browser tab, a companion process or a Cast receiver application.
Its incarnation identifies that instance's current connection lifetime, separately from the saved browser device token or destination identity. When the same browser page registers again, as after a replaced socket, its next incarnation succeeds the earlier one: it takes the earlier one's place as runner or transfer participant and its unanswered commands, and the session revision does not change.

### Playback client-session identity

The browser tab's identity for video admission, retained across reloads and reconnects when browser execution locks are available.
It separates mutable playback jobs for clients using the same account and video. Without those locks, the identity is private to the current page lifetime.
Admission and signing carry this identity as `requestId`; individual playback commands use separate request IDs for replay detection.

### Uncertain transfer

A playback handoff whose target may have started but has not confirmed its state.
The source retains its media and cursor while paused until reconciliation establishes whether it can resume without overlapping the target.

### Spoken item

A book or a podcast episode as a playback session holds it: one item with one length and one position, whatever number of files it has. The files have an order, and a time in the item lies in one of them. It stands beside the music queue, which keeps its place meanwhile.

### Playback rate

How fast a spoken item plays, from 0.5 to 3 times its own pace. It belongs to the playback session, so another device that shows the item moves the time at the same pace, and can change it. Songs and videos play at 1.

### Disclosed command

A playback command that was included in a snapshot built for the endpoint incarnation it addresses. That snapshot is the only way a command leaves the server, and the command records the first time it happened.
A command that expires undisclosed cannot have had an effect. On a browser runner whose last report was stopped or paused it settles as never effective, and the session keeps its confirmed state. A disclosed command able to start playback that goes unanswered leaves the session unknown. No timer ends that state: the runner's answer, a local recovery, a close report from its page, a registration of its tab from another page or a playback override does.

### Playback page identity

A random value a browser document creates once, keeps in memory and sends as `pageId` with every registration of its playback endpoint. It is never stored, so a reload, a duplicated tab and a restored session each get a new one, while a document restored from the back/forward cache keeps its own. The server keeps it with the incarnation and never returns it.
With the tab's identity it tells a new page from a live one. A registration from another page of the same tab proves the earlier page gone, and the session is released from that page's incarnation in the registration's own transaction. One from the same page is that page's own reconnect, and its new incarnation succeeds the earlier one. A registration without a page identity, or against an earlier incarnation that has none, proves nothing.

### Close report

A playback endpoint's own statement, made with its capability, that this incarnation has stopped. The web client sends it at `pagehide`, from a request prepared ahead, and after a disconnect that silenced its players, before it registers again. The server retires the incarnation, records it stopped at the reported cursor and releases the session from it in the same request; a report for an incarnation the session no longer names changes only that incarnation, and a repeated report changes nothing. While the session still stands at the revision the report describes, the report also speaks for the successor the same page has registered since.
A tab that is only hidden sends none. A crash, a killed browser or a dead network sends none either; the playback override is then the way back. A page whose socket closed before it went away, as a browser may close it once a navigation starts, keeps the report of the registration it lost until it registers again, and sends that report if it goes away first.

### Playback override

The listener's explicit decision, made in a registered browser tab, to end the hold of a browser destination that is no longer registered and has not confirmed that it is silent: the session's runner, or the target of an uncertain transfer. The clients offer it as "Play here anyway", at the controls and in the playback destination menu.
The server retires that destination's incarnation without recording it as stopped, and the session continues paused at its cursor, without a runner unless a registered source of the failed transfer keeps it. No timer performs an override, and the server refuses it while the destination is still registered. A destination that was asked something and is not heard from for three seconds is no longer registered. A destination that is still playing when it is overridden keeps playing until a snapshot reaches it or its socket closes.

### Browser execution lock

An exclusive Web Lock held while one browser tab owns eligible local playback execution. Its name includes the server, account and nonsecret tab identity. A free lock proves the old holder released it; media fencing is a separate recovery condition.
A page claims a tab identity only while it holds that tab's lock, and gives the lock up only by ending or by entering the back/forward cache after fencing its players, so two live pages do not share a tab identity; without Web Locks, every page load uses a new one. The playback page identity tells the server whether a registration of the tab comes from the page it already knows or from a later one.

### Local recovery credential

A persisted, stop-only credential for one account, browser tab and endpoint incarnation. With authenticated owner authority, it permits retiring that exact local incarnation after the browser establishes its local stop condition. It grants no execution, command-reading or media access authority.

### Recovery checkpoint

The last recorded source-time cursor retained for interrupted playback, bound to its media identity, queue position and session revision. It preserves a useful resumption point without applying one item's position to another or claiming the exact position at a crash.

## Native clients

### Client core

The library that holds the rules Bånder's native clients share: sessions and tokens, what is asked of the server and how its answers are read, the states of playback, queues, parties, downloads and household members, what a member may do, and the facts and sentences a screen shows. It contains no Qt and draws nothing. The Qt client calls its C++ classes; clients in other languages use its C interface.

A client reaches the network, its keys, its files and its player only through its own **platform services**, which the client core calls.

### Platform services

What a native client supplies to the **client core**: HTTP, WebSocket, DPoP keys, storage, clocks, the player and, where files last, a place for downloads. A client whose platform lacks a service or an ability of the player goes without the features that need it.

### Trial package

An installable package of the Qt client that a run of its workflow on `master`, or one started by hand, offers for seven days. It is unsigned, carries the number of the run and the commit in its version, and has started once on the machine that built it. It is no release: nothing on the website or in an installed client refers to it.

### Quality limit

The most that a phone or tablet streams while its connection is metered: 720 lines for films and episodes and 160 kbit/s for music until its owner changes that or turns it off. The app reports whether the connection is metered, and the **client core** picks what to request. The device keeps the limit, so it stays the same when another account signs in. Music above the limit that the server cannot convert plays as its original, and the app says so once; a film or episode that the server cannot make smaller waits for a yes. A quality chosen in the player replaces the limit for that title. A TV has no quality limit.

### Household

The people who share one device, such as a television. Each is a member who signs in with their own account; one of them at a time is the **active member**, whose libraries, history and settings the device shows. A member's sign-in, PIN and stored data on the device are kept apart from the others'.

### 10-foot mode

The TV mode of the native Linux client in the [10-foot mode plan](docs/plans/2026-12-17-1919-feat-qt-client-10-foot-mode-plan.md): full screen, driven by a TV remote, a media remote, a gamepad or a keyboard and mouse, with couch-first navigation of homes made of rows and A–Z library grids.

### Who's-listening picker

The 10-foot mode's list of the members signed in on that box. Choosing one makes that member active; choosing several starts **watching together**. A member may protect their entry on a box with a PIN.

### Watching together

Several members chosen on the **who's-listening picker** for a movie or series. Progress, watched marks and Up Next update for each of them, and the track choices of the member who started playback apply. Music is not shared this way.

The starter is the member whose send started the current item, or the member picked first when the remote starts it. The TV shows the starter's library and rows, and names any member who cannot see a title and so gets no credit for it.

### TV device client

The built-in OAuth device client a 10-foot box signs in through. Each member approves the box on a phone or the web app, and the box holds a **delegated token** for that member, limited to the profile, library, playlist, preferences and live-socket scopes. It never holds first-party authority; for an administrator it reads every library, and administers nothing.

## Notifications

### Push subscription

One browser endpoint a user registered for Web Push. It belongs to the sign-in in which the browser registered it last, and ends with that sign-in. A user keeps a fixed maximum number of them; registering another past that limit evicts the one registered longest ago, under a per-user lock. A notification reaches each subscription as its own Messenger message, so a failing endpoint retries alone, and an answer of `404` or `410` removes the subscription.

The server pushes to subscriptions only while push is turned on. Otherwise the notification is still created and its push is skipped without a retry; the step that fans a notification out to its subscriptions logs the skip. The server identifies itself to push services with a VAPID key pair, the operator's or one that it makes itself.

## Subsonic-compatible API

The HTTP interface under `/rest/` that lets independent music clients list the libraries the account can read, browse artists, albums and songs, search, star items, scrobble plays, use and change playlists, hand over a play queue, read lyrics and stream original or transcoded audio. A client signs in with an app key, with the one Subsonic password that an operator can give the account, or in legacy requests with the account login password. It shares the catalog, library grants and media delivery paths with the first-party API.

### App key

A random key that a member makes in their settings for one music app or device, and enters there as the password or API key. Bånder shows it once, lists when it was last used and lets the member revoke it alone. It works only for the Subsonic-compatible API, and ends when the member's password, two-factor sign-in, passkeys or email address change. It is not an access token of a personal access client, which Bånder's own API takes.

### Saved play queue

The one list of songs, with its current song and position, that a member's Subsonic clients save on the server so that another client can go on from there. Each save replaces it. It is not the queue of a Bånder player, which a transfer to another playback destination carries, nor the queue of a jam.

## Audio playback

### Sound chain

The steps that a native client applies to the decoded sound of a song, in the member's order: preamp, equalizer, compressor, stereo width, crossfeed, loudness contour, master gain, and the loudness normalisation with its limiter. The client core has the code, so each native client sounds the same. A change of a setting fades. A song that follows without a gap goes on with the chain of the one before it. Bit-perfect playback has no sound chain.

### Loudness target

The loudness, measured in LUFS, that playback normalization aims to reach.

A listener chooses a preset or a custom target. The target controls playback gain within the gain limits; it does not change the source recording or select a transcoding standard.

## Media execution

### Transcode session

A user's playback lifecycle for a video transcode job, carrying its preparation, playback controls, position and completion state.

### Transcode session share

The most transcode sessions one user holds at once: the `transcode.sessions_per_user` server setting, default 6, administrators included. A session counts from its start until it ends, a finished one too, and encode and copy starts count together. A start past the share ends that user's session whose [sign of life](#sign-of-life) is oldest once it is two minutes old, and otherwise answers `409` `transcode_session_limit`. A start that finds no free video slot may end another user's session only after 70 minutes without a sign of life. An automatic start asks for no more quality tiers than the share admits.

### Sign of life

The last playback report, control, stream signing or readiness change that touched a transcode session. A paused player renews it hourly, so its session keeps its slot.

### Stream release

A page's cancellation of the transcode sessions it plays, sent as it goes away so their video slots free at once. The web client signs it ahead, because a page that is unloading has no time to sign, and sends it at `pagehide` before the playback session's own handling of that event can stop the player. A release names one session, and the server applies it to every session of that session's presentation. It is separate from the [close report](#close-report), which retires the page's playback registration and frees no slot. A reload goes away too: the reloaded page resumes on a new transcode session. A page that sends no release leaves its sessions to become [stale](#stale-transcode-session).
A player stopped because its page lost the playback session leaves its stream running for the page to recover. It keeps its release, signed again as it ages, until the page goes away or a player of the page plays a stream.

### Input kind

What one FFmpeg or ffprobe input is: library audio, library video, a worker's own published presentation, or a generated source. The kind decides the format whitelist that may open the input, from the [media container table](#media-container-table), and nested demuxers inherit it.

### Stale transcode session

A transcode session whose client has left. Any session is stale once no playback
report and no stream signing has touched it for the longest lifetime of a signed
stream URL, 24 hours: no client can still be playing it. A session whose presentation
is not finished is also stale once the browser tab that requested it, the playback
destination its job's request identity names, has held no available registration for
a minute. A finished presentation holds no worker, so its session stays after its tab
leaves, until those 24 hours pass. Stale session expiry runs every minute and again at
the start of each hourly job cleanup. It cancels the execution its worker still holds,
ends the session and releases its job. An unfinished job becomes orphaned, and cleanup
removes it with its output; a completed job stays, and the transcode cache sweep
removes its output by age. A paused player renews its stream URL, and an open tab its registration,
so neither is stale. A web player also ends its own session as its page unloads.

### Transcode execution generation

The identity of one admitted media execution attempt inside a job-specific output
directory. A seek or restarted attempt advances the generation so stale output
cannot be delivered as current output. Different jobs have independent generations.
A worker's claim advances it too, without a new request; the job also keeps the
generation its latest request began, which decides whether a client's seek is outdated.
This identity is distinct from a worker deployment's boot generation.

### Transcode control revision

The monotonically increasing order of committed desired-state changes for a video
job. The worker applies the latest revision, preserving paused state across a seek
and treating cancellation as terminal.

A playback progress report that moves the desired position commits a new revision
without starting a new execution generation; a control that leaves the desired state
unchanged commits none. The worker's writes for the job are fenced on both the
generation and the revision, so a revision committed while a write is in flight
refuses that write. The worker then takes the latest revision and writes again. A
step with effects outside the job record, such as sealing a finished encode, records
that it ran so the retry does not repeat it.

### Owned video job

A transcode job belonging to one playback user, client session, video, selected presentation and quality tier.

Another client's job for the same source has independent controls, execution claims and output, including when both clients use the same account.

### Rendition set

The immutable set of owned video job public IDs and their individual execution
generations carried by a signed adaptive HLS or DASH manifest request. It fixes
which outputs the player may switch between; a changed set needs a new signature.

### Manual video quality

A viewer's explicit choice of the [source quality](#source-quality) or a canonical
resolution tier for the current movie.
A tier's frame stands upright for a source that shows taller than wide.
Delivery keeps a compatible source at that size, reuses an exact completed presentation,
or admits only the requested encoding tier. It does not substitute a lower tier.
Auto removes the explicit choice and restores ordinary delivery negotiation.
Source dimensions, destination limits and stable QoL qualification determine the
choices. Admission checks current capacity when the viewer requests the
presentation. The [playback controls guide](docs-book/part-2-developer-guide/development/video-playback-controls.md)
describes the API and runtime contract.

### Source quality

The manual video quality `source`, which delivers the source at its own frame size
by the first path the destination plays: the original file, then a copy, then an
encode at the source's coded size and sample aspect ratio. The encode takes its
bitrates from its reference tier, scaled by pixel count and multiplied by its
encoder's bitrate factor as every stream is: the smallest tier whose pixel
count, raised by the margin of the 4096x2304 common encoder frame over 4K, covers the
source's, or 12K for a larger source. That tier's qualification admits the encode
when the worker's encoder takes the source frame; the encode declares the HEVC level
of the smallest tier whose own frame holds the source's pixels and whose level admits
the source's width and height. A source that no tier holds declares the lowest level
from 7 up whose Main tier holds its picture, peak rate and buffer, or level 8.5 when
none does. The source quality never scales down to a smaller destination, and the quality menu offers
it only where the latest delivery decision found it playable.
*Avoid: original quality, which reads as the original file only.*

### Offline download

A movie, episode, extra or disc title that the server prepares as one plain media
file for a member's device to fetch and play without a connection. The member
chooses its resolution, video codec, tracks and one rate mode (quality level,
average bitrate or target file size), or the original file when the device plays
it. Its encode runs only on a [media job slot](#media-job-slot) that live playback
does not need, and pauses, giving the slot back, when a playback start needs the slot.
While a live start on another slot waits for its first picture, the download is held
instead: it keeps its slot, and its commands stop until the start is ready, for at most
10 s. Unlike a streaming presentation it is not a resolution tier: the same height can
carry any rate. The [operator manual](docs-book/part-1-operator-guide/media/offline-downloads.md)
describes it.
*Avoid: sync, which names the separate automatic keeping of next-up episodes on a device.*

### Undelivered download

An [offline download](#offline-download) that ended without a device having the file and
not because the member wanted it: it failed, someone else or a lost permission cancelled it,
or the server released it before a device fetched it. One that expired after its fetch, or
that the member cancelled or deleted, is not undelivered. The member's list shows the
undelivered ones apart from those the server still prepares or keeps a file for.

### Download manifest

The desktop client's record of a member's downloads on one server, kept apart by server
origin and user public ID. Each entry names the local folder and file, the transfer state,
received bytes, expected SHA-256 and ETag, the choice of quality with its score, and the
position where the person stopped watching. Changing the downloads folder does not move existing entries, and the offline
progress queue sits beside the manifest for replay through the account's API session.

### Download preset

A named set of [offline download](#offline-download) choices that a member
saves for one device, such as "1080p HEVC, high quality", and starts a download
from in one action. One preset per device can be its default.

### Download estimate

The size an [offline download](#offline-download) selection is expected to take, and
for a quality level its picture quality, known before the member starts the download.
For the original file, a bitrate or a target size, the size is computed at once. A
quality level is measured: the server encodes 32 to 48 short samples spread across the
title on a [media job slot](#media-job-slot) that live playback does not need, and
scores them with the VMAF model for the device's screen class. A result for the same
samples and model answers again for 30 days. A member measures one estimate at a time.
A download created without an estimate measures one in its sampling stage, and a
download reserves 2.2 times its estimate in storage.
*Avoid: preview, which names a playable sample of a video.*

### Download slot limit

How many [offline downloads](#offline-download) and [download estimates](#download-estimate)
may encode at once: the setting `download.slots`, capped at the deployment's video slots.
Each takes a [media job slot](#media-job-slot) that live playback does not need. At 0
only original files are offered.
*Avoid: download slot for a slot of its own; the slot is a media job slot.*

### Download storage limit

How much converted [offline downloads](#offline-download) may hold on the server: the
setting `download.storage_limit_gb`, in units of 1024³ bytes. The reservations of admitted
downloads and the bytes of prepared files count; an original file counts nothing. A
download that does not fit waits in queue order; one whose reservation alone exceeds the
limit fails. One the disk could not hold even without the other downloads waits too, but
holds none of them back.

### Download transfer token

The HMAC in a download's transfer URL that lets a device fetch the file without an access
token. It binds the download, its transfer generation and the refresh-token chain of the
session that read the download, so it has no expiry time and ends with that session or
with the file. Each request still checks the member's permission.
*Avoid: signed stream URL, which signs a path.*

### Published presentation

The closed video and audio fragments recorded by one generation's atomic native
manifest, with their actual clocks, durations and codec declarations. Delivery
uses this index to advertise available media. Public fragment indexes are
zero-based ordinals within each generation and track; native file sequence numbers
remain separate.

Whether it covers a playback cursor is decided in whole ticks of each track's clock, the
way a browser places a seek in whole microseconds: a cursor less than half a tick below a
fragment's end belongs to the next fragment. Fragment ends are exclusive, so a complete
presentation counts a cursor on its last fragment's end as covered by that fragment.

### Copy presentation

A media presentation produced by repackaging selected source streams without video re-encoding.
Its AAC audio is copied too. A Blu-ray title carries no AAC, so the copy of its video converts the audio to AAC.
Its identity includes the selected streams and output container, and its timing comes from the copied media rather than an encoder's fixed keyframe schedule.
It uses the same execution ownership and publication guarantees as other presentations.

A copy is bound by disk rather than an encoder, so its producer reads the source in one initial burst and then at a bounded multiple of real time; the burst is counted from the seek boundary, and the lead throttle governs it from there.

### Lead throttle

The bound the session subscriber keeps on how far a producer's published media runs ahead of the playhead: the producer's process is stopped once its lead reaches the pause mark and continued once the lead has shrunk to the resume mark. It applies to every producer, encode or copy, and a seek restarts the producer rather than repositioning it.

### Join lead

The lead a growing sibling rendition's published media must hold over the playback cursor before a signing adds it to the rendition set: three segments, capped by the remaining duration. A sibling the player has attached stays until its lead shrinks to one segment and is then withdrawn once, so a rendition encoding near real time does not leave and rejoin as the cursor moves.
The session's primary rendition is offered as soon as it is ready and alone decides readiness. The join lead is below the lead throttle's resume mark, so a throttled healthy encoder always qualifies; a sibling that encodes slower than playback does not join while the cursor advances.

### Ready runway

The media a running generation must publish after a cursor past zero before the worker first reports it ready: six seconds, or the rest of a source that ends sooner. It matches the buffer the player waits for before it plays a restored encoded cursor. hls.js reads a growing playlist again only a target duration after its first read, so a generation offered with the cursor's segment alone would keep the player waiting for that second read. A paused generation and a generation at zero are ready once the cursor's fragment is published.

### Preparation stage

What a **transcode session**'s media waits for until its primary rendition covers the playback position. The stream signing answer carries it as `preparationStage`, and so does the `playback` object of the session resource, which `app:transcode:session:show` prints; any client can show it. It is null once the session is ready and after its execution has ended.

- `awaiting_video_slot`: no media worker owns the execution, so it waits for a free video slot, a **media job slot** of the video kind. A start that finds every video slot occupied when its admission deadline passes names this stage in its 503 answer. The count includes the slots that media worker children hold, as each worker's **media slot holder** rows record them, and leaves out the start's own admissions that no worker accepted.
- `starting`: a worker owns the execution and has published no segment of the current generation yet. It may still be verifying a copy's source, probing the source or spawning the producer.
- `producing`: the current generation has published segments, but they do not cover the position yet. After a cursor past zero, the worker reports the generation ready only once its **ready runway** is published.
- `preparing_subtitles`: the start waits for a selected subtitle to be prepared. Only its 503 answer names this stage, beside the reason `subtitle_preparation_pending`.

The server derives the stage when it answers, from the runtime row and the job record that the worker writes under its ownership fence, and stores it nowhere. A stage therefore belongs to the generation the answer names, and a worker that dies leaves no stage behind: once its ownership lease expires, the execution reads as waiting for a slot. The slot wait names no other member, session or stream.

### Sparse source

A video source whose frame rate is below one frame per second, so each frame is held on screen for seconds.
*Avoid:* held-frame source

Encoding converts it to one generated frame per second so that segments close on regular boundaries. A seek into it starts at the key frame before the target and keeps one frame interval of audio before the start, because a held frame can begin after the audio that belongs to it. Pacing such a source by its packets still releases each hold's generated frames at once; only pacing the generated frames spreads them out.

### Completed video presentation

A verified, sealed video presentation that can be delivered independently of its producer's later playback controls.
An active signed delivery grant retains its files and job record through the grant's expiry. Reading its playlists does not extend that deadline.

### Canonical audio track

The primary playback job's audio track shared by the video representations in a
signed rendition set. Other quality tiers do not become separate audio choices.
A source without audio has no canonical audio track.

### Source audio selection

The source audio chosen for movie playback by its absolute source stream index. Without an explicit choice, encoding uses the first track marked default in discovery order, or the first audio track when none is marked.

No audio means no selection. Its position among audio streams is separate from its position among all source streams. The same choice supplies encoding attributes and manifest language without reordering discovered tracks. It is independent of the selected video's Source timestamp origin. The player exposes available tracks through the scoped playback-information resource.

### Audio timing correction

A viewer-selected offset in milliseconds between source audio and video. Positive
values play audio later; negative values play it earlier. The correction belongs
to the encoded presentation identity and uses Source position, so seeking does
not restart the delay. `PresentationSelection` records the correction and
`SegmentEncoder` applies it.

### Subtitle timing correction

A viewer-selected offset in milliseconds applied to the original subtitle cue
times. Positive values show subtitles later; negative values show them earlier.
The web player retains it across attachment changes for one movie and resets it
when another movie is selected. The `subtitle-offset` adapter applies each change
from the original cue times, without accumulating previous corrections.

### Selected video endpoint

The end of the selected non-attached movie video, expressed in Source position
coordinates. Qualified selected-stream timing excludes extension from audio,
subtitles, artwork and unselected video. The probed movie duration carries this
endpoint when it can be resolved; otherwise it retains a container-based estimate.
That estimate is not a verified selected video endpoint and does not establish
exact-end coverage.

Movie encoding pads audio with silence and cuts it at a resolved endpoint, so
both tracks finish together. With only the estimate, the encoder instead stops
the whole output when the video stream ends. That fallback does not guarantee
that audio reaches the exact video end, and it can publish the first segment
later.

### Source position

A playback position measured from the beginning of the source video. Subtracting
the execution generation's source start time gives its local media position. The
movie seek control spans the full source duration even while the published
presentation contains only part of the remaining media.

### Source timestamp origin

An explicit timestamp anchor established from the selected movie stream's first
verified presentation packet. Subtracting this anchor maps source timestamps to
Source position. It can differ from the container's reported start time and is
separate from a generation's requested source start position. An absent anchor
retains the existing input timestamp handling; it does not mean an inferred zero.

### Transcode control receipt

A durable record that one session has applied a request identity. It prevents the
same request from applying again after other controls have intervened. Controls
fan out transactionally to sibling renditions of the same playback owner, client session and video.

### Source subtitle track key

The stable identity of a source subtitle track derived from its position among all source streams, used across extraction, generation output and signed subtitle URLs.

Language, title and dispositions describe the track and do not identify it; two tracks may share a language.

### Series subtitle choice

In the [subtitle playback plan](docs/plans/2026-11-29-1136-feat-subtitle-playback-and-qualification-plan.md), a member’s saved choice for one series is Off or a track described by its language and characteristics, such as English SDH. Each episode resolves that choice against its own tracks. A temporary substitution leaves the saved choice intact.

### Series audio choice

In the [10-foot mode plan](docs/plans/2026-12-17-1919-feat-qt-client-10-foot-mode-plan.md), a member’s saved audio track choice for one series, described by language, channel count and commentary flag, is read at `/api/user/audio-track-preferences` and saved or reset at its `/series` sub-route. Each episode resolves the choice against its own tracks: the resolver picks the matching language and commentary setting with the most channels, never picking commentary unless the choice asks for it, and otherwise falls back to the source default while the saved choice stays intact.

## Asynchronous execution

### Asynchronous workload catalog

The inventory of admitted asynchronous workloads, their transports, resource classes and routing modes, checked against the application's configured message routing.

A default workload routes to its transport automatically; an explicit-only workload can run inline and enters its transport only through an explicit selection.

### Workload resource class

A workload classification that distinguishes input/output work, computation and coordination without reserving execution slots, CPU or memory.

### Consumer identity

The identity of one worker launch within a deployment and boot, scoped to its message stream and consumer group.

### Worker deployment pair

The fixed control and execution containers admitted together under one deployment
namespace and boot identity. Neither carries a CPU, memory or PID limit or a CPU
set; each starts at its own out-of-memory score in the kill order. Control owns
the lease and coordination; execution observes the lease and owns native
processes. A private IPC volume connects the pair.

Each unit publishes a heartbeat on that volume and admits work only while its
peer's heartbeat is current, ready and at the same lease epoch. A peer heartbeat
that is foreign, stale, draining or dated ahead of the reader's clock, or one
still missing or not ready after startup, is a peer failure: the unit drains, and its draining
heartbeat then drains the other unit.

The volume also carries each unit's readiness record: the supervisor's latest
observation of its own children and Redis, checked against its launch records. The
host's `readiness` action reads both records instead of starting a process in
either unit.

### Deployment capability

The media work a deployment may run, chosen before startup: `transcode` permits
server-side audio and video re-encoding in its video and audio slots, and `remux`
permits original-file playback, compatible completed artifacts and stream copy in
shared copy slots, but no re-encoding on any path. Capability is independent of
size, so any capability combines with any size within the bounds. Web and worker
processes carry the same capability in their startup profile; changing it requires
deployment replacement. Not to be confused with the FFmpeg capability gate.

### Deployment size

The bounded settings that fit a deployment to its host: web workers, database
connection slots per web worker, an ordinary consumer limit, media slots and
PostgreSQL memory. Values outside a bound are refused before anything starts. The
pooler pools and PostgreSQL's connection and maintenance settings are derived from
the size rather than set separately. Changing the size requires deployment
replacement.

### Size starting point

A documented deployment size for a 1, 2, 4, 8, 16, 32 or 64 GB host, shipped as
one example configuration per capability, from which an operator adjusts. None is
qualified yet. The 4 GB remux starting point is meant to carry a claim for one
stream alongside library maintenance; its scenarios passed once on 11 December
2026, and its qualification still needs three repetitions and the recovery,
replacement and insufficient-memory runs. The 1 GB remux starting point carries
no claim: the floor claim it was meant to carry, one original-file playback plus
one stream copy with swap off, was withdrawn on 11 December 2026, after it did not
finish starting in a 1,024 MiB x86 guest on images built from `3568ccd37`,
because the worker pair and the processes beside it did not fit in that memory
together. The 1 and 2 GB starting points stay as unqualified examples; the other
starting points are unqualified guidance.

### Worker layout

The process layout of the worker deployment pair, a startup-profile field the
managed preset derives from the size: `compact` at the 1 and 2 GB starting points,
whose PostgreSQL shared buffers stay at or below 64 MiB, and `split` above them
and for a profile without the field. In `split`, control runs the outbox relay,
the scheduler and the media coordinator as separate processes, and execution runs
a separate `scheduler` consumer beside the ordinary consumers. In `compact`,
control runs those three roles in one `control-loops` process, and execution's
`consumer-0` consumes both `scheduler` and `async`, so due scheduled work can wait
behind the message that consumer is handling. In either layout a fixed consumer
count, equal minimum and maximum concurrency, runs no autoscaler; every managed
preset runs one ordinary consumer. Changing the layout requires deployment
replacement.

### Control-loops process

The `compact` worker layout's control process, `control-loops`, which runs the
outbox relay, the scheduler and the media coordinator as cooperative loops in one
PHP process: it steps each loop when its pass comes due and sleeps until the
nearest due time. It owns the media job children, so it recycles only once they
are gone: at 75 % of the PHP heap it stops admitting media jobs, waits until every
child has exited, and exits 0; after 24 hours it keeps admitting and exits 0 at the
first point between passes where no child runs. The supervisor restarts it only
after finding no process it left behind in the unit's PID namespace.

### Kernel cache

The deployment volume holding the Symfony container that a managed preset's
`start` compiles once, before migrations, web and the worker pair run. Web, the
migration step and both worker units boot from it instead of compiling their own.
It records the application build it was compiled for, and a process from another
build refuses to boot from it.

### Media job slot

One unit of concurrent media work a deployment admits. A transcode deployment has
video and audio slots: a video slot runs one video conversion or stream copy, an
audio slot one audio rendition or stream copy, each kind has a default, and zero
disables a kind. A remux deployment has shared copy slots, each running one audio
or video stream copy. Original-file and completed-artifact playback use no slot.
The startup profile carries the slot counts. Bånder's native command, result and
client limits are derived from the slots, and the pooler's client limit bounds how
many video and audio slots a profile accepts. Slots are Bånder's only bound on
media work: containers carry no CPU or memory limits, and operators lower the
slots when their host cannot keep up. The media worker records the slots its
children hold as **media slot holders**.

### Media slot holder

The media worker's record of one child process and the slot it holds: a video, an
audio or a disc-menu holder, keyed by the worker's namespace, boot and launch
generation, in `media_slot_holders`. The worker replaces its launch's rows after a
step that launched, parked, granted or reaped a child, and removes earlier launches'
rows when it starts. The web server counts occupied slots from the rows whose launch
holds an active deployment lease, and falls back to the derived count only for work
that has no row.

### Configured hardware encoder

The accelerator and device a transcode deployment's startup profile names for video
encoding. Only the execution worker receives the device and its group. At worker
start media control qualifies the accelerator's HEVC encoder on the device, or its
H.264 encoder when the HEVC one fails: a test clip encoded the way a stream encode
runs must decode back to its source's frames. If no encoder qualifies, media control
fails instead of encoding in software. Unset video slots take the hardware default.

### Connection pooler

The transaction-mode PgBouncer between the application and PostgreSQL. Clients
hold a server connection only for the length of a transaction, so PostgreSQL's
backend count, and its memory, follow the pooler's server pools rather than the
number of web, worker and media clients. Each of its three aliases has a server pool
of its own: the application alias serves web, the worker alias the worker pair's
consumers, outbox relay and media jobs, and the control alias worker leases, media
authority checks and the scheduler. Work that needs session state
connects to PostgreSQL directly, and so do the preset's migrations, whose session
then ends with them.

### Kill order

The `oom_score_adj` ranking that decides which processes the kernel kills first
when host memory runs short, since no container has a memory limit. Web workers
rank highest, then media work (FFmpeg commands and PHP media children), then the
execution unit, Redis and the gateway; PostgreSQL, the pooler and the control
unit rank lowest. It needs a rootful Docker daemon, which can set the negative
scores.

### Ordinary admission target

The desired number of concurrent ordinary asynchronous receives and owned deliveries within a worker deployment pair's admitted resident-consumer maximum. Lowering the target leaves existing occupied permits held until their work completes.

The autoscaler sets the target where the consumer count can change. At a fixed count no autoscaler runs, and admission sets it from the execution unit's resource sample: 0 under severe memory or PID pressure, and the fixed count when a fresh sample shows neither. While the sample is stale or incomplete, the target is at most 1, and a target at 0 stays there.

### Occupied permit

A grant held by one ordinary consumer while it receives work and through any returned delivery's handler and transport completion. An uncertain receive or completion keeps the permit occupied until exact evidence resolves ownership; it does not authorize replacement work.

### Joint retirement barrier

The retained boot reservation that prevents replacement until both worker units
have confirmed containment or cancellation of an unclaimed creation intent.
Lease expiry and a direct-child exit do not satisfy this barrier.

### Native execution attempt

A bounded request owned by the execution daemon and identified by deployment,
boot, lease epoch, client generation and attempt identity. An uncertain reply does
not authorize another process or release its reserved slot. Standard output past
its bound fails only that attempt, and error output keeps a bounded tail.

### Signed envelope

A Messenger envelope that carries Symfony's HMAC under `APP_SECRET`. A worker drops
an envelope whose signature does not verify, so a writer to Redis cannot start a
handler. Rotating `APP_SECRET` invalidates the envelopes already queued.

## Backend verification

### Backend shard

A backend coordinator run that starts only the **test lanes** `BAANDER_TEST_LANES`
selects. All shards of one run use the same arguments, worker count, random seed and
run id (`BAANDER_TEST_RUN_ID`), so they discover the same files and write identical
lane manifests. A shard writes every lane's manifest, runs only its own lanes and
does not finalize. `scripts/merge-backend-shards.php` accepts the shards only when
each passed on one image, their discoveries and manifests match, and every lane ran
in exactly one of them. It then finalizes them as one run with one coverage report.

### Test lane

A disjoint set of selected test files that the backend coordinator runs in one
container with its own result artifacts. Ordinary tests share a ParaTest worker
pool; native tests run one fresh process per file without networking. Each
functional/integration lane owns a disposable Compose project with separate
PostgreSQL, Redis and application containers. Together, the lane manifests must
contain every discovered test file exactly once.

### Throwaway schema

A schema that a test creates on its lane's database, fills by replaying the
migrations or by copying tables from `public`, puts first on its search path and
drops at teardown. Dropping it does not remove the Groonga data of its PGroonga
indexes: that data stays until the next `VACUUM` or `ANALYZE` of any table with a
PGroonga index, or the next call to `pgroonga_vacuum()`.

## Continuous integration

### Forge

A host for the repository that runs its CI: the self-hosted Forgejo instance or
GitHub. Both forges run the same workflow files, and each supplies its own runner,
image registry, cache store and coverage-baseline store.

### Trusted run

A CI run that is not for a pull request, or one for a pull request whose head branch
lives in this repository. Only a trusted run logs in to a registry, saves caches and
coverage baselines, comments or publishes. On Forgejo, a pull request from a fork
runs no job at all, because the runner that serves the jobs holds the Docker socket.

### Suite catalog

The repository file that lists every test suite the test command can run, with its
purpose, host requirements, image roles, time budget, artifact location and CI job,
and the paths each CI check job claims. **Targeted runs** select jobs from its claims.
Hooks and child entry points that suites start are catalog entries too, reached by id
rather than by path.

### Targeted run

A CI run for a push or pull request that runs only the check jobs whose catalog claims
match a file changed since its **green base**, and skips the rest. It runs every check
when a shared input changed, when a changed file is claimed by no job, when no green
base is found, or when selection fails. Scheduled and manual runs are full runs.

### Green base

The newest successful CI run on `master` whose commit is an ancestor of the commit
under test. A **targeted run** diffs against its commit, so changes since then are
covered even when the runs between them were cancelled or failed.

### Capability gate

The build-time check that an FFmpeg binary has every accelerator, codec, filter,
container, input protocol and VMAF model the application can select, and that
every shared library it links resolves. It reads most of them from the binary's
own listings and proves by use what a listing cannot show, such as a model the
library holds, the bit depth an encoder writes, or a Vulkan device, whose loader
and driver the binary opens only at runtime. It runs where the binary is built
and again where the application image adopts it, so a component lost to a changed
build fails the image build instead of a transcode. It checks only the capabilities
listed for it, so new media features add their components to that list, and an
entry the pinned build lacks lands together with the pin of a build that has it.

## Dependency maintenance

### Dependency policy

The repository inventory that assigns ownership to Composer projects, runtime
declarations, patches and forks. It records reviewed upstream references and
justified exceptions; manifests, locks and build recipes still own version pins.

### Dependency finding

A reported difference or inconsistency supported by the requested evidence, such
as an available stable upgrade or a changed patch hash. A recorded reason for
retaining a dependency does not suppress the finding.

### Evidence gap

A requested dependency check that could not establish its result, for example
because a source was unavailable or returned an unsupported format. A gap prevents
a clean result and preserves findings already collected from other sources.
Checks deliberately excluded by local mode are stated exclusions, not gaps.

### Pinned build input

A build input fixed to its content: an image by digest, a download by a SHA-256
value written in the instruction that fetches it, a Git source by commit. The local
dependency check reports every input of the Dockerfiles and the image catalog that
is not pinned.

### Image digest drift

A digest pin whose tag names another digest in its registry today. The daily
dependency advisories run reports it; the pin keeps building the image it names
until someone moves it.

## Live updates

### Principal session

The browser's ownership lifetime for one login and account. It owns query caches
and observers and remains unchanged when access tokens rotate. Logging out or
switching accounts ends that ownership.

### Authorization generation

The browser's current access boundary within a principal session. Advancing it
fences requests and callbacks from former access and clears protected data while
preserving the mounted player.

### Query family

One category in the finite shared live-update protocol used to group related
queries and guarded readers for invalidation and sampling. Feature-owned
descriptors map query keys to these categories.

### Dirty generation

A browser-local freshness marker for a query or guarded reader. A successful read
acknowledges the generation captured when that read started; a hint received
later requires another read, even if the first read succeeds.

### Scope revision

The live-update design's durable freshness marker for a query topic and audience.
It advances when committed source changes are projected, and several changes may
share one advance. It identifies a need to refetch current data, not an entity
version, a business-operation count, or a position in replayable event history.

### Live-update outage

The period during which one browser tab's live updates are unavailable: delivery
is lost or not established within its deadline, recovery or a required resource
refresh fails, or the server reports degraded health. Connecting within the
deadline is not an outage. An outage ends only when that tab's live data is
current again; refresh activity in between does not end it. Each tab measures
its own outage; the server does not.

## Store debugging

### Recorder instance

One successfully created store admitted by the enabled store debugger. Its
recorder-local ID distinguishes it from stores with the same display name and is
not reused after retirement or a history clear. Explicit retirement stops recording
that instance.

### History baseline

The immutable diagnostic captures immediately before the store debugger's retained
event window. Eviction folds discarded events into this baseline; clearing starts a
new epoch from current recorded captures. Reconstruction applies retained events to
the baseline through the selected event.

### Isolated store verification

A comparison of one recorded synchronous store action with its registered pure transition, calculated from detached captured data.

It reports whether the results match or the comparison is unavailable and leaves live application state and recorder history unchanged.

## Audio codec

### Bånder Audio Core

The public name of Bånder's audio codec library, `bac` for short: its AAC encoder and decoder, which cover AAC-LC, HE-AAC v1 and v2, the low-delay profiles and xHE-AAC, and the FLAC encoder and decoder of its lossless mode.
*Avoid: bAAC, the library's name until 2026-11-12, which named its AAC codec only.*

### Lossless mode

The Bånder Audio Core mode that codes integer PCM as a FLAC stream and returns the identical samples on decode.
*Avoid: lossless AAC; the mode writes FLAC, which is not an AAC profile.*

Its streams keep a fixed block size inside FLAC's streamable subset, so that other FLAC decoders read them.

### AAC implementation setting

The system setting that selects which codec implementation FFmpeg uses for AAC encoding and decoding across the server's transcodes: Bånder Audio Core (`bac`) by default, Fraunhofer's fdk-aac, or FFmpeg's built-in codec.
*Avoid: kill switch, which names only the act of moving off Bånder Audio Core.*

A change applies to transcodes started afterwards; running sessions and cached renditions keep the implementation that produced them. A rendition that failed while encoding or decoding AAC through one implementation is encoded again on its next request once another implementation is selected.

### HE-AAC profile

The AAC profile that determines whether AAC-LC codes the whole spectrum, HE-AAC v1 adds Spectral band replication or HE-AAC v2 adds Parametric stereo as well.

An HE-AAC transport header can describe the AAC-LC core while the additional profile information is carried in the coded data.

### Spectral band replication

The HE-AAC tool that codes the lower spectrum with AAC-LC and reconstructs the upper spectrum from it using transmitted envelope, noise and inverse-filtering information.
*Avoid: SBR as a separate stream or codec.*

The reconstructed output has a higher sample rate than the coded core.

### Parametric stereo

The HE-AAC v2 tool that codes a stereo pair as one SBR channel plus per-band intensity differences and coherence; the decoder widens the mono core to two channels. A stream carrying it has one stream channel and two output channels.

### Codec delay

The number of input-rate samples before the first input sample appears in the decoded output of an encoded stream.

The encoder reports its delay and drains it on flush. A decoder's Peak limiter adds its own look-ahead, reported separately.

### AAC transport

The framing an AAC stream travels in: ADTS (self-synchronising headers per frame, implicit HE-AAC signalling), LOAS (self-synchronising AudioSyncStream carrying LATM), LATM (an AudioMuxElement with its StreamMuxConfig in band or out of band) or raw access units with an AudioSpecificConfig (the MP4 form). The decoder detects ADTS and LOAS from their sync words; the other forms are told to it.
*Avoid: container, which is the MP4 or Matroska file around the transport.*

### AudioSpecificConfig

The configuration record of ISO/IEC 14496-3 that names the object type, sample rate, channel layout and frame length of a stream and, with explicit signalling, its SBR and PS extension and output rate. Out-of-band in MP4 and LATM, in band in a StreamMuxConfig.

### Error concealment

What the decoder does with a frame it cannot parse, that fails its CRC or that never arrived: it continues the last good spectrum with a fade and then substitutes noise at its band energies, keeps the SBR envelope and PS parameters decaying, and crossfades into the next good frame. Concealed frames are counted; with concealment off the frame is an error.

### Channel mode

The spatial layout of an audio stream where its channel count alone does not determine speaker placement.

The decoder reports the layout so consumers can distinguish alternative surround arrangements.

### Peak limiter

A look-ahead gain stage on the decoder's output that keeps samples within full scale after a downmix or loud content, adding its attack window to playback delay.

### Low-delay profile

An AAC profile for conversation and live links that reduces delay through shorter frames and a filterbank designed for low overlap.

AAC-LD and AAC-ELD differ in their filterbanks and extension tools. Their transport must support these profiles; ADTS cannot carry them.

### LD-SBR

Spectral band replication for AAC-ELD, run through a low-delay filterbank and a frame grid of the short frame; its header travels in the AudioSpecificConfig rather than in the stream. With dual rate the core runs at half the input rate as in HE-AAC; without it the core and the SBR share one rate.
*Avoid: HE-AAC ELD, which no standard names.*

### Error resilience tools

The AAC syntax tools that limit damage from bit errors by bounding decoded values, allowing scalefactors to be read from either end and separating spectral codewords.

The AudioSpecificConfig declares which tools a stream uses; support for decoding a tool does not imply that the encoder writes it.

### Afterburner

A second quantisation pass that re-searches a frame's scalefactors and codebooks against its bit budget, trading encoder CPU for quality.

It can be switched during encoding for profiles that support it.

### Dynamic range control

The MPEG-4 AAC tool that carries compression gains and a program reference level as metadata for optional decoder processing.
*Avoid: MPEG-D DRC, the separate loudness and DRC standard of USAC streams.*

The listener controls the applied boost, cut and optional normalization; the DVB variant also carries a heavy compression gain.

### USAC

Unified Speech and Audio Coding as constrained by the xHE-AAC profile, whose core channels can switch between frequency-domain and linear-prediction coding and whose extensions provide Enhanced SBR, MPS 212 and MPEG-D DRC.
*Avoid: xHE-AAC as a separate codec; it is the profile of USAC the codec targets.*

Its configuration fixes the element list rather than repeating element identities in each frame. It travels in LOAS, LATM or raw access units; ADTS cannot carry it. Bånder Audio Core decodes both core forms and encodes the frequency-domain form through its xHE-AAC encoder.

### Enhanced SBR

Spectral band replication for USAC, with configuration-carried headers, additional core-to-output rate relationships and tools for harmonic transposition, envelope prediction and transient shaping.
*Avoid: eSBR, which names the same tool.*

### MPS 212

The MPEG Surround one-to-two tool of a USAC channel pair: one core channel plus per-band level, correlation and phase parameters, optionally a residual signal, from which the decoder widens the pair in the QMF domain. The order in which it runs against the SBR is named by the stereoConfigIndex.
*Avoid: MPEG Surround alone, which also names the 5.1 trees; the 2-1-2 tool is one OTT box.*

### stereoConfigIndex

The USAC channel-pair configuration that determines the order of MPS 212 and Spectral band replication and whether reconstruction includes a residual signal.

### MPEG-D DRC

The USAC loudness and dynamic range standard that describes loudness metadata, available gain sets and the process for selecting sets to match a listener's request.
*Avoid: dynamic range control alone, which is the MPEG-4 tool.*

Selection accounts for target loudness, requested effect and fallback order, album mode, boost and cut. Without a requested effect, the decoder applies DRC only to prevent clipping. MPEG-4 dynamic range control is a separate tool and is refused on a USAC stream.

### Pre-roll frame

The audio pre-roll carried at a USAC access point, containing the stream configuration and previous access units needed to warm decoder state.
*Avoid: keyframe, which belongs to video.*

A cold decoder decodes these units and drops their output; a warm one skips them. Seeking or changing configuration starts at such an access point.

### MPEG Surround

The AAC spatial coding tool that represents a multichannel programme as a mono or stereo downmix plus parameters from which a decoder rebuilds the surround channels.
*Avoid: MPS alone for surround trees; MPS 212 is the one-box tool of USAC and ELD v2.*

Its payload carries level, correlation and prediction information. A tree defines how OTT boxes and TTT boxes expand the downmix; its configuration can travel with the coded data or in the transport configuration.

### OTT box

A one-to-two box of an MPEG Surround tree: from one input channel, a per-band level difference and correlation, and a decorrelated copy of the input (or, in the residual bands, a coded residual signal) it produces two output channels. An LFE box carries the level difference alone. The 2-1-2 tool is a tree of one OTT box.

### TTT box

A two-to-three box in an MPEG Surround tree that rebuilds left, right and centre from a stereo downmix using prediction or energy parameters and any coded residual.

A dual-mode box uses different reconstruction modes below and above a band boundary.

### xHE-AAC encoder

The Bånder Audio Core encoder for the xHE-AAC profile of USAC, using a frequency-domain core with arithmetic coding, noise filling and independent access points with audio pre-roll.
*Avoid: USAC encoder alone, which also names the linear prediction core the codec does not write.*

It produces stream or packet transports suitable for playback and muxing, with optional Enhanced SBR, MPS 212 and loudness metadata. ADTS cannot carry its output.

### Loudness info set

The USAC configuration metadata describing a programme's peaks, integrated and anchor loudness, loudness range and short-term maxima for playback normalization.
*Avoid: loudness metadata alone, which also names the MPEG-4 program reference level.*

The xHE-AAC encoder can write measurements collected before encoding. Measurements collected during a single pass can serve a later encode or container metadata; the active stream's configuration cannot change after encoding begins.

### Immediate playout frame

An independent USAC access point that carries audio pre-roll and, in stream transports, the configuration needed for a decoder to start and a muxer to cut a segment.
*Avoid: keyframe, which belongs to video; independent frame alone, which also names the frames before it.*

The encoder places these access points under interval and segment-size constraints or on request and reports their positions to the muxer. The frames repeated in the pre-roll are independent too.

### DRC gain set

An MPEG-D DRC gain sequence and its effect description, from which a decoder selects processing that matches the listener's request.
*Avoid: DRC profile, which names the MPEG-4 DRC metadata's compression curves.*

The xHE-AAC encoder can supply general compression and night-listening processing. Gains carried by one access unit apply to the following frame.

### VBR mode

An AAC encoder quality setting that determines a variable bitrate target scaled by channel count and bounds frame allocation through the bit reservoir.
*Avoid: quality alone, which names the underlying quality setting.*

A peak bitrate can lower the selected mode to one that fits the cap.

### Peak bitrate

The per-frame cap of the AAC encoder's rate loop, limiting each frame's allocation and borrowing from the bit reservoir whenever its side information fits.

The cap covers the rate loop's accounted bits rather than the complete transported access point: additional transport framing and the pre-roll of an Immediate playout frame can exceed it. It bounds frame bursts; the segment byte ceiling bounds a segment instead.

### Decoder flush and seek reset

The distinct decoder operations for draining delayed output at the end of a stream and discarding history before playback resumes at a random access point.
*Avoid: reset alone, which also clears the configuration and the counters.*

Flush emits the retained samples and then resets playback state. Seek reset drops buffered input and audio history while retaining configuration, allowing the next random access frame to decode as in a fresh decoder.

### ELD v2

AAC-ELD with MPS 212, carrying a mono core and low-delay spatial parameters that reconstruct stereo through a low-delay filterbank and decorrelator.
*Avoid: ELD with LD-SBR, which is a different extension of the same core.*

## Typography

### Content language

The language catalog text renders in. It is the item's stored language when that value is a recognised language code, such as an album's release language (which its songs inherit) or a movie's original language; otherwise it is detected from the text's script.

It selects Han glyph forms and script spacing. It is separate from the interface locale, which governs interface text.

### Type role

One of the ten named text styles, from `text-hero` to `text-mono-sm`, that fixes size, weight, tracking and line-height for each platform. Every text element uses one role.

## Interface material

### Well

The recessed surface treatment of the web interface: a face shaded darker toward its upper edge, an inset upper edge and a faint lower lip. One surface holds it at a time.
*Avoid: recess or centerpiece for the treatment itself; the centerpiece is the footer's central display, which is one holder of the well.*

The music footer's central display holds the well by default. The sidebar notification pane takes it while open and the footer display goes flat; the two fade over the same duration (the well handoff).

## Interface color

### Mood

One of the four color sets of the interface: Dark, Warm, Cool and Balanced. A mood gives each semantic color role, such as primary text or a subtle surface, its value; the root element's `data-theme` attribute names the selected mood. Dark is the only mood with a dark background. The public website offers two moods, Dark and Balanced, behind its light and dark toggle.
*Avoid: theme for the mood alone; each generated theme combines one mood with one accent.*

### Accent

One of eight identity colors the user chooses from, violet by default; the root element's `data-accent` attribute names it. Each mood derives the filled-action color, accent text and focus ring from it, mixing the identity color toward white in the dark mood and toward black in the others until it reaches the design tokens' contrast target against each of the seven surfaces the generator checks: 4.7:1 for the fill, 4.5:1 for accent text and 3:1 for the ring. Status colors do not follow the accent.
*Avoid: dynamic accent, which a detail page derives from its cover art.*

## Public website

### Feature page

A page of the public website that presents one Bånder feature to listeners, operators or developers: an opening, pictures taken from the application or blocks shown as the manual renders them, a short guide and the feature's documented limits. Its content comes from one data file, and every claim on it cites maintained documentation.

### Sample library

The generated, fictional music collection that website pictures show: invented artists, albums and songs with generated covers, synthesized audio and lyric files. A worktree preview scans it like any other library. It never contains a real release.

### Reference page

A page of the public website that publishes a tracked repository document as it stands, such as the strategy, the concepts glossary, the third-party licensing notes or the deploy preset guide. Only its title, search description and a short opening under its heading are written for the website; an edit to the document changes the page on the next build.

### Design system page

A page of the public website's design system section under `/design-system/`: the overview, or one part of the design language such as color, type or the logo. It publishes sections of `ui/DESIGN.md` and `ui/ICON-GUIDE.md` as they stand and shows values read from the design tokens, the site's stylesheets and the cassette marks when the site builds. Only its title, search description and opening are written for the website. A missing source, a renamed borrowed heading or a contrast below its target fails the build.

### Capture record

The tracked entry for one website picture: the capture scene that took it, the application commit it shows, the date, and a checksum of its dark and light files. The site build refuses a feature page that shows a picture without a matching record, and the site's script tests refuse any picture file without one.

## Log investigation

### Log source

An admitted container stream, application file or archive member collected by a deployment's log agent. Its identity includes the origin and generation, so a replacement worker's records remain distinguishable from its predecessor's. See [log investigation](docs-book/part-1-operator-guide/operations/log-viewer.md).

### Log snapshot

The fixed source boundaries and filters used by a log query. Paging keeps those boundaries while live follow starts a new snapshot. A SQL result describes the snapshot it queried and whether the selected sources were complete.

### Collection gap

A known interval or source for which log collection cannot establish completeness, including unavailable hosts, expired history and ambiguous Docker replay. A gap remains visible alongside the records that are available; accepting a partial SQL result does not remove it.

## Shared configuration

### Configuration path

An immutable sequence of literal keys and nonnegative indexes used to read a configuration value. `Baander\Core\Configuration\ConfigPath` builds these paths and reads values or strict integers; the owning context defines setting names, validation and defaults. A missing key differs from a present `null`, dots inside keys are literal, and diagnostics omit values.

### Feature-managed user setting

A per-user choice described by a `SettingDefinition`. The owning feature's endpoints control who reads and writes it. Appearance settings save scalar values. Audio, layout, and player preferences each save a document with its own version history. [AccountPreferenceDefinitions](src/UserPreference/Application/Settings/AccountPreferenceDefinitions.php).

## API documentation

### Native OpenAPI export

The process that assembles `OpenApi\Spec` declarations with Symfony route
metadata and compiles an OpenAPI 3.0 document. The CLI and `/api/doc.json`
use the same exporter. The tracked `openapi.json` is an output used for web
client generation. See the [API reference](docs-book/part-2-developer-guide/development/api-reference.md).
