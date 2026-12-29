# Security Guide

Choose the operation by what was exposed. Disabling one account, revoking OAuth
grants, replacing signing keys and ending signed media URLs affect different
state. Clearing Redis does not revoke the OAuth grants stored in PostgreSQL.

Run commands on the installation host, from its checkout, with the
[`dc` function](../getting-started/installation.md#command-context). Before planned downtime, follow
[Background work](../workers/background-work.md) to stop or drain separately managed workers.
Keep matching data and secrets together as described in
[Backup and recovery](backup-and-recovery.md).

The [application threat model](../../part-2-developer-guide/architecture/application-threat-model.md)
records trust boundaries, regression evidence and unresolved findings.

## Choose a security task

- [Rotate credentials](credential-rotation.md): APP_SECRET, OAuth signing keys, Redis, VAPID and database credentials. Each procedure states what must stop and what recovery requires.
- [Respond to an exposure](incident-response.md): identify affected state, contain access and verify the installation before reopening traffic.
- [Check sessions and access](../administration/sessions-and-access.md): account disable, logout, signed media and Redis-outage behavior.
- [Check outbound provider security](outbound-provider-security.md): approved destinations, redirects and request budgets.

## Securing the Installation

### Hardening checklist

- [ ] **Private secrets** — set `APP_SECRET`, `STREAM_URL_HMAC_SECRET` and `AUTH_TOTP_ENCRYPTION_KEY` to private random values. With `APP_ENV=prod`, every web, worker and console process refuses to boot while one of them is unset, still the value committed in `.env`, a `replace-with-` placeholder or below [the floor](#secret-and-password-floor): 256 bits for `APP_SECRET` and `STREAM_URL_HMAC_SECRET`, and exactly 32 bytes after base64 decoding for `AUTH_TOTP_ENCRYPTION_KEY`. The error names the variable.
- [ ] **Strong Redis password** — at least 32 characters and not the default `baander`. With `APP_ENV=prod`, every process refuses to boot while `REDIS_PASSWORD` is unset, `baander` or shorter than 32 characters, or while the password in `REDIS_URL` is missing, `baander` or shorter than 32 characters.
- [ ] **Strong database password** — at least 32 characters and not the default `baander`. With `APP_ENV=prod`, every process refuses to boot while the password in `DATABASE_URL`, or in `DATABASE_CONTROL_URL` when it is set, is empty, `baander` or shorter than 32 characters.
- [ ] **Own Web Push keys** — generate the VAPID pair with `app:generate-vapid-keys`. With `APP_ENV=prod`, every process refuses to boot with a `VAPID_PRIVATE_KEY` the repository has ever committed, because anyone can read those keys from its history.
- [ ] **`APP_ENV=prod`** in production — disables debug mode, verbose errors, and the profiler. Bånder refuses to boot under any environment name other than `dev`, `test` and `prod`.
- [ ] **HTTPS in production** — set `DEFAULT_URI` and `APP_URL` to `https://`
- [ ] **Reverse proxy configured** — set `TRUSTED_PROXIES` to the actual trusted proxy addresses or CIDRs. Both HTTP layers default to no trust. Proxies must replace incoming `X-Forwarded-*` headers; direct access leaves the list empty. The [deployment preset](../../../deploy/preset/README.md) derives `TRUSTED_PROXIES` to its own gateway and refuses a configured value; list a proxy in front of the gateway under `listen.frontProxies` instead.
- [ ] **Hybrid key exchange at the proxy** — the TLS reverse proxy offers TLS 1.3 with the `X25519MLKEM768` group. [TLS at the reverse proxy](#tls-at-the-reverse-proxy) gives the command that checks it.
- [ ] **Rate limiting active** — relies on Redis; verify Redis is reachable
- [ ] **External API keys secured** — store in the private configuration's `environment` object, never in source code or config committed to git
- [ ] **OAuth keys not in version control** — `config/secrets/oauth/` should be in `.gitignore`
- [ ] **Database not exposed** — PostgreSQL should only be accessible from the internal Docker network, not from the host

### Production configuration

The [deployment preset](../../../deploy/preset/README.md) runs web and the worker
pair with `APP_ENV=prod` and `APP_DEBUG=0`. Put the installation's own values in the
`environment` object of its private configuration, kept readable only by the
operator:

```json
"origin": "https://baander.app",
"environment": {
    "DB_USERNAME": "baander",
    "DB_DATABASE": "baander",
    "MAILER_DSN": "smtp://user:pass@smtp.baander.app:587?require_tls=true",
    "VAPID_PUBLIC_KEY": "replace-with-the-public-key-from-app:generate-vapid-keys",
    "VAPID_PRIVATE_KEY": "replace-with-the-private-key-from-app:generate-vapid-keys"
}
```

The example leaves out `APP_SECRET`, `STREAM_URL_HMAC_SECRET`,
`AUTH_TOTP_ENCRYPTION_KEY`, `DB_PASSWORD` and `REDIS_PASSWORD`. The preset generates
each one a configuration leaves out and keeps it in its state directory, as the preset
README's [Secrets](../../../deploy/preset/README.md#secrets) section describes. A value
you supply instead must meet [the floor](#secret-and-password-floor), whose table
gives a command that generates each one. The preset refuses the example as written
until both VAPID keys are replaced.

The preset refuses the settings it controls in `environment`: `APP_ENV` and
`APP_DEBUG`; `APP_URL`, `DEFAULT_URI` and `APP_DOMAIN`, derived from `origin`;
`DATABASE_URL` and `DATABASE_CONTROL_URL` from the three `DB_*` values; `REDIS_URL`
and `MESSENGER_TRANSPORT_DSN` from `REDIS_PASSWORD`; the storage paths, `APP_HOME`,
the OAuth key paths and `BAANDER_DEPLOYMENT_PROFILE`; and `TRUSTED_PROXIES`, which
it sets to its gateway. Rendering and starting refuse any value that still begins
with `replace-with-`, and they apply [the floor](#secret-and-password-floor) before
any container starts. They also refuse every secret and password the repository
commits, the values in `.env.test` included. The containers themselves still accept
the `.env.test` values, because the test suites boot production kernels on them. They
refuse the test secrets the repository committed before the floor rose. The
preset initializes PostgreSQL. On every `start` it gives the database roles and the
connection pooler's auth file their verifiers and builds both database URLs, all from
the one `DB_PASSWORD`.

### Secret and password floor

The boot check and the preset apply one rule, kept in
`packages/baander-core/src/Secrets.php`. It measures the text of a value, so it cannot
tell a random value from a guessable one of the same shape. Generate every value at
random.

| Value | Floor | Generate with |
|---|---|---|
| `APP_SECRET`, `STREAM_URL_HMAC_SECRET` | 256 bits: 64 hexadecimal characters, or base64 or base64url text of 32 bytes or more | `openssl rand -hex 32` |
| `AUTH_TOTP_ENCRYPTION_KEY` | Base64 of exactly 32 bytes, the key length its cipher takes | `openssl rand -base64 32` |
| `DB_PASSWORD`, `REDIS_PASSWORD`, and the passwords in `DATABASE_URL`, `DATABASE_CONTROL_URL` and `REDIS_URL` | 32 characters | `openssl rand -hex 32` |

A secret made only of hexadecimal digits is measured as hexadecimal. A string of 44
hexadecimal characters holds 176 bits, although the same string decodes as base64 to
33 bytes, so it is refused. Base64 and base64url are accepted with or without `=`
padding, and a value that mixes the two alphabets is refused. The value is measured as
written: a space or line break around it is refused, not removed.

A password may hold any character, and each one counts. A password in a connection
URL is measured after percent-decoding.

Each refusal names the variable and the reason, never the value:

```text
APP_SECRET holds less than 256 bits: a hexadecimal value needs 64 characters.
STREAM_URL_HMAC_SECRET is neither hexadecimal nor base64 or base64url.
DATABASE_URL's password is shorter than 32 characters.
```

The refusal itself changes nothing in PostgreSQL, Redis or the volumes, so an
installation whose values were accepted before the floor rose loses no data to it.
The installation starts again once each named value is replaced.
[Replace a value below the floor](credential-rotation.md#replace-a-value-below-the-floor)
gives the order of the replacements and what each one invalidates.

### Secrets in the repository's history

The repository committed some development secrets and later deleted them. Git
history keeps them, so anyone with a clone can read them. Treat each as burned and
never copy one into an installation:

- `docker/dev/juul.localdomain.key`, the private key of a development TLS
  certificate, tracked from the first commit until 2026-11-22 with its certificate
  `docker/dev/juul.localdomain.crt`, `docker/dev/cert.ini` and the CA certificate
  `docker/dev/ca.crt`. The development image installed both certificates as trusted
  roots. Remove them from any trust store that still holds them.
- `.env`, tracked until 2026-11-21. Its values for `APP_SECRET`,
  `STREAM_URL_HMAC_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY`, the Web Push key pair
  (`VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY`), and the Redis and database password
  are public.

`.env.dev` and `.env.example` still commit development and example values for some
of these secrets, and `.env.test` and `compose.test.yaml` commit the test values. None
is a production credential.

With `APP_ENV=prod`, every process refuses to boot with any of these application
secrets or passwords, and with the committed Web Push private key, which it
recognizes by its SHA-256 digest; the error names the variable, never the value.
`packages/baander-core/src/Secrets.php` lists the committed values, and
`ProductionSecrets` applies them at boot. The test values are the exception at boot,
because the test suites boot production kernels on them; the preset refuses them, and
every other committed value, when it renders and when it starts. No check looks for
the TLS key, because no installation loads it: the preset's gateway does not
terminate TLS.

### Network security

The deployment preset places its gateway, an nginx container, in front of the web
server and publishes no other port. Inspect the actual published ports before
exposing the installation:

- **`listen.port` on `listen.address`** — the gateway proxies plain HTTP to the Swoole server; the example configurations listen on `127.0.0.1:8080`. The gateway does not terminate TLS: for an HTTPS origin, run a TLS reverse proxy in front of it and declare that proxy in `listen.frontProxies`, as [Gateway and client addresses](../../../deploy/preset/README.md#gateway-and-client-addresses) describes
- **Port 9200** — Swoole management API. It has no authentication and can report status, reload workers and shut the server down, so it listens only on `127.0.0.1` inside the web container and no compose file publishes it. `swoole:server:status` and `swoole:server:reload` reach it from inside the container. Keep `swoole.http_server.api.host` on loopback; the bundle also defaults to `127.0.0.1` when no host is configured.
- **Ports 5432, 6432 and 6379** — the preset publishes none of PostgreSQL, the
  connection pooler and Redis on the host. They share the deployment's private
  network with web and the worker pair; reach them with `dc exec`. Keep them
  inaccessible to untrusted clients.
- **UDP port 41234** — open only with `listen.announceAs`, which is unset by default. A
  service on the host's network then tells any private, link-local or loopback IPv4
  sender the server's name, origin and versions. [Local network
  search](../../../deploy/preset/README.md#local-network-search) describes its limits;
  do not admit the port from the internet

The preset does not publish web's port 9501 either, where the web server answers
`/metrics` and the health probes without authentication. The gateway answers
`/metrics` with `404`. Review every publication and host firewall rule for your
deployment; [Install](../getting-started/installation.md) describes the
installation's topology.

### TLS at the reverse proxy

Bånder terminates no TLS in production. The gateway and the web server speak plain
HTTP, and the reverse proxy in front of the gateway holds the certificate, so the
proxy's handshake decides how long a recording of the traffic stays private. A session
carries passwords, one-time codes and refresh tokens. Someone who records a handshake
that used a classical key-exchange group, such as `X25519`, can decrypt the session
once a quantum computer exists. The hybrid group `X25519MLKEM768` closes that exposure;
the [cryptographic inventory](../../part-2-developer-guide/architecture/cryptographic-inventory.md#browser-to-bånder)
records the reasoning.

The requirement is the same for every proxy product: offer TLS 1.3 with the
`X25519MLKEM768` key-exchange group. The proxy keeps everything else it accepts, so a
client without the group still connects with a classical one.

Check the proxy from a machine outside it, with your own host name in place of
`baander.app`:

```bash
openssl s_client -connect baander.app:443 </dev/null 2>/dev/null \
  | grep -E 'Negotiated TLS1.3 group|Peer Temp Key'
```

A proxy that offers the group answers with this line:

```text
Negotiated TLS1.3 group: X25519MLKEM768
```

A proxy limited to classical groups answered `Peer Temp Key: X25519, 253 bits` instead.
Any answer other than the expected line means the handshake did not use the hybrid
group: the proxy lacks it, did not choose it, or negotiated TLS 1.2. The check is only
as good as the OpenSSL that runs it: one that does not offer the hybrid group reports a
classical group whatever the proxy supports. OpenSSL 3.5.9 offers it by default, and
`openssl list -tls1_3 -tls-groups` names `X25519MLKEM768` on a build that knows the
group. These outputs were observed on 2026-12-02 with OpenSSL 3.5.9 against nginx
1.30.8.

A device between the browser and the proxy can break the hybrid handshake. The hybrid
key share makes the client's first handshake message larger: OpenSSL 3.5.9 sent 1533
bytes with its default offer and 299 bytes with `X25519` alone. According to
[tldr.fail](https://tldr.fail/), whose table of known incompatibilities was last updated
on 2025-04-04, a server or middlebox that reads this message with a single read fails once
the message no longer fits in one packet, and the browser reports a reset connection,
`ERR_CONNECTION_RESET` in Chrome. No such device was tested for this guide. To tell
this failure from a fault in the proxy, repeat the check without the hybrid group:

```bash
openssl s_client -connect baander.app:443 -groups X25519 </dev/null 2>/dev/null \
  | grep -E 'Negotiated TLS1.3 group|Peer Temp Key'
```

A connection that is reset during the handshake makes the first command print
`Negotiated TLS1.3 group: <NULL>`. If this second command then prints
`Peer Temp Key: X25519, 253 bits`, the path fails only on the larger message: a device
in between, or the proxy itself, mishandles it and needs its vendor's fix. Removing the
group from the proxy would bring back the classical exposure.

### Browser protections

Every response carries `X-Content-Type-Options: nosniff` and `X-Frame-Options: DENY`, static files included. The static file server does not serve a `.php` file or a path with a segment that starts with a dot, except `.well-known`; such a request goes to the application instead. The web app's HTML page also carries a Content-Security-Policy. Scripts run only from the installation's own origin or with a nonce issued for that page view. Other sites cannot frame the page (`frame-ancestors 'none'`), plugins and `<base>` elements are blocked, and forms post only to the installation's own origin (`form-action 'self'`). Images and media may come from any HTTPS host, because radio streams and station logos live on the stations' own servers. The policy admits plain-HTTP stations only when the page itself is served over HTTP, because on a page served over HTTPS they would be mixed content.

The policy's `connect-src` allows a WebSocket only to the public origin the page names as its API URL: the request's origin when it is `APP_URL`'s or listed in `AUTH_EXTRA_ORIGINS`, otherwise `APP_URL`'s. Signed media URLs point to that same origin. The directive also allows `APP_URL`'s origin. The WebSocket handshake accepts the same origins and refuses every other one. A `Host` header, forged by the client or forwarded by a trusted proxy, never chooses an origin the server renders. Bånder sets no `trusted_hosts` list, because internal callers reach the web server under Hosts such as `gateway`, `web:9501` and `127.0.0.1:9501`, which such a list would answer with `400`.

Stored image files (`/api/images/{id}/file`) are served with the media type Bånder recorded for them when it is JPEG, PNG, WebP or GIF, and converted derivatives as WebP. Any other recorded type is served as an `application/octet-stream` download. Each image file response also carries `Content-Security-Policy: default-src 'none'; sandbox`, so an uploaded file cannot run script at the installation's origin.

Library media is protected the same way. An original video or track (`/api/stream/video`, `/api/stream/original/track`, `/api/stream/original/spoken` and `/api/stream/track`) is served with the media type of its probed container and file extension, never a type read from the file's bytes; a format that Bånder does not list as a media container goes out as `application/octet-stream`. These responses also carry `Content-Disposition: attachment` and `Content-Security-Policy: default-src 'none'; sandbox`, so a signed media link opened in a browser tab downloads the file instead of playing it there. Playback inside Bånder is unchanged. Any other response that is not the web app's HTML page carries `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox`, unless its route sets its own policy.

A request that reaches Bånder as HTTPS, directly or through a proxy listed in `TRUSTED_PROXIES` that sets `X-Forwarded-Proto: https`, also gets `Strict-Transport-Security: max-age=31536000`. With an untrusted proxy, Bånder sees plain HTTP and sends no HSTS.

### File permissions

- OAuth keys (`config/secrets/oauth/`) should be readable only by the app process
- `.env` files should not be world-readable
- Web and the workers mount [media folders](../getting-started/storage-and-data.md#media-folders) and the media volume read-only. A folder needs to be readable by the user with the number 1000 and never writable. Name folders that hold only media, because the containers can read everything in them that this user may read. Other people and programs may write into a folder, for example over a share. Bånder opens a file once and checks what it opened, so a file swapped for a link to a place outside the library is refused

### Password security

Passwords are hashed with Argon2id (memory cost: 65536, time cost: 4). Increase these values only if you have specific compliance requirements and sufficient server memory.

If an attacker obtains the database, they cannot reverse hashed passwords — but they can attempt to crack weak ones. Encourage users to use strong passwords (the minimum is 8 characters, enforced by the create-user command).
