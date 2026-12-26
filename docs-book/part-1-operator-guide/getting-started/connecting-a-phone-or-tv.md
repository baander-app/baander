# Connecting a Phone or TV

A new installation answers at `http://localhost:8080`, and only on its own host. On a
phone, a tablet or a TV, `localhost` means that device itself, so none of them reaches
the server until it has an address they can use. This page helps you choose that
address, set it and protect the connection.

The device then opens the address in its browser, or takes it as the server address of
a music app that speaks the [Subsonic-compatible API](../media/subsonic-api.md). For a
PC connected to a TV, follow [TV Box](../tv-box/README.md).

## Which address to use

| Used | Address | What it needs |
|------|---------|---------------|
| At home only | `http://192.168.1.20:8080`: the server's address in the local network and the gateway's port | The [two settings](#the-two-settings) below. The connection is [not encrypted](#plain-http-is-not-encrypted), and the web app cannot sign anyone in there. |
| At home and away | `https://media.baander.app`: a host name you own | A [reverse proxy](#https-through-a-reverse-proxy) with a certificate, and a way to reach it from the internet |

Both addresses are examples; put your own in their place.

If people use Bånder in both places, use the HTTPS address in both. The device then
keeps one address when it leaves the house. At home the name must lead to the proxy too.
A router that does not pass a request for its own public address back into the network
breaks this; let your local DNS server answer the name with the proxy's local address
instead.

If you choose the local address, reserve it for the server in your router. A device that
saved the address does not find the server after it has moved to another one.

## The two settings

| Setting | Default | Meaning |
|---------|---------|---------|
| `BAANDER_ORIGIN` | `http://localhost:8080` | The address people open: scheme, host name or IP address, and the port when it is not the scheme's own. Bånder puts it into the links it sends and accepts sign-ins made to it. |
| `BAANDER_LISTEN_ADDRESS` | `127.0.0.1` | The address of the host on which the gateway accepts connections. `127.0.0.1` admits only programs on the host, such as a reverse proxy. `0.0.0.0` admits other devices on every IPv4 address of the host. |

For the local address, set both in the `.env` file beside the Compose file, which the
one-command installer puts in `~/baander`:

```bash
BAANDER_ORIGIN=http://192.168.1.20:8080
BAANDER_LISTEN_ADDRESS=0.0.0.0
```

Apply them from the same directory. The deployment restarts and keeps its data:

```bash
docker compose up -d --wait
```

The installer's `--origin` and `--listen-address` options set the same two values. Every
run of the installer writes `.env` anew from its options, so repeat them when you run it
again. An installation from a source checkout has the two values as `origin` and
`listen.address` in its [private configuration](installation.md#3-write-the-private-configuration).

Then open the address in the device's browser. If the sign-in page does not appear,
check that the device is in the same network and that the host's firewall admits the
port.

Choose the host name before people add passkeys. A passkey works only for the name it
was made under, so after a change nobody can sign in with the old ones.

## HTTPS through a reverse proxy

The gateway speaks plain HTTP and holds no certificate. For HTTPS, run a reverse proxy
in front of it. On the same host, the gateway can stay closed to every other device:

```bash
BAANDER_ORIGIN=https://media.baander.app
BAANDER_LISTEN_ADDRESS=127.0.0.1
```

The proxy sends requests to `http://127.0.0.1:8080` and has to:

- pass the `Host` header on unchanged, port included,
- append the client's address to `X-Forwarded-For` and set `X-Forwarded-Proto`,
- pass WebSocket upgrades on, which live updates and remote control use.

A proxy on another machine needs a gateway that listens beyond `127.0.0.1` and lists the
proxy in `listen.frontProxies`. `.env` has no setting for that list, so use a
[configuration file of your own](#with-the-installer). The
[preset README](../../../deploy/preset/README.md#gateway-and-client-addresses) describes
the headers and the list, and
[TLS at the reverse proxy](../maintenance/security.md#tls-at-the-reverse-proxy) says what
the proxy's encryption should offer.

To reach the server away from home, let your router forward port 443 to the proxy. Do
not forward the gateway's own port.

### A private certificate authority

The certificate can come from an authority of your own. The proxy presents it, and
Bånder needs no setting for it. The certificate must name the host that people open; for
an address such as `https://192.168.1.20` it must name that IP address.

Each device has to trust the authority, so install its root certificate on every phone,
tablet and TV, and keep the authority's private key off them. Try this on one device
first. Android keeps certificates that you add apart from its own, and an app accepts
them only when its maker allows it. A TV may offer no way to add one. For such devices,
use a certificate from a public authority.

## A second address

Some homes need two addresses for one server, such as `https://media.baander.app` and
`https://home.baander.app`. An app that signs in the way the web app does proves which
address it sent its request to, and Bånder refuses an address it does not know. List
every address besides `origin` in `AUTH_EXTRA_ORIGINS`. A device that connects at a
listed address also gets its cover, music, film and subtitle links at that address. A
Subsonic-compatible app needs no entry.

The value is a comma-separated list. Write each address as the device uses it, with
scheme, host and port. The web server does not start when an entry is not an `http` or
`https` address.

Links in emails, the page that approves a TV's sign-in, and passkeys stay with `origin`.
Passkeys also work at a listed address whose host is a subdomain of `origin`'s host.

### With a source checkout

Add the variable to `environment` in your private configuration, then run `start` again
as in [step 4](installation.md#4-render-and-start-the-deployment) of the installation:

```json
"environment": {
    "AUTH_EXTRA_ORIGINS": "https://home.baander.app"
}
```

Keep the entries that are already there.

### With the installer

Neither the installer nor `.env` has an option for a second address. The controller can
read a configuration file of your own instead of the one it generates:

1. In the directory of the Compose file, copy the generated configuration out:

   ```bash
   docker compose cp controller:/state/preset.json own-preset.json
   ```

2. Add `AUTH_EXTRA_ORIGINS` to `environment` in `own-preset.json`, as shown above.
3. Copy the file back under its new name:

   ```bash
   docker compose cp own-preset.json controller:/state/own-preset.json
   ```

4. Add `BAANDER_CONFIG_FILE=/state/own-preset.json` to `.env` and run
   `docker compose up -d --wait`.

From then on the controller uses that file as it is. `BAANDER_ORIGIN`,
`BAANDER_LISTEN_ADDRESS`, `BAANDER_SIZE` and the other values that the file holds have no
effect in `.env` any more; change them in the file and copy it back. The file also names
the images, so when you change `BAANDER_VERSION`, change their tags too.

### A proxy and direct connections side by side

A second address that leads to the gateway directly, such as
`http://192.168.1.20:8080`, needs `0.0.0.0` as `listen.address`. The gateway then no
longer believes the headers of a proxy on the same host unless you declare it. Such a
proxy reaches the gateway from the host's addresses in the edge network. With the
default `network`, those are:

```json
"listen": {
    "address": "0.0.0.0",
    "port": 8080,
    "frontProxies": ["10.231.0.1", "fd00:baa:231::1"]
}
```

Every program on the host can then report a client address of its choice. A second name
at the reverse proxy avoids all of this.

## Plain http is not encrypted

Over `http`, everyone who can read the traffic of the network can read what the device
sends and receives, passwords and two-factor codes included. Use it only in a home
network you trust, and never forward the gateway's port from the router to the internet.

Browsers add a limit of their own. To sign in, the web app makes a key with functions
that a browser offers only over HTTPS or at `localhost`. At `http://192.168.1.20:8080`
the web app therefore cannot sign anyone in, whichever settings you choose. Passkeys have
the same limit. A Subsonic-compatible app can work over `http`; it sends its sign-in
with every request, so give it an
[app key](../media/subsonic-api.md#sign-a-client-in-with-an-app-key) instead of the
account's password.
