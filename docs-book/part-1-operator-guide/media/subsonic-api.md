# Subsonic-compatible API

Bånder serves a Subsonic-compatible REST API under `/rest/` for independent music clients, including living-room clients that can cast to AirPlay, Chromecast and DLNA receivers. The adapter reads the same catalog and library permissions as the Bånder web player and streams through the same audio delivery paths. It does not replace Bånder's own player, destination controls or account login.

## Set an API password and sign a client in

The API accepts the account's email address as its username. Create a separate Subsonic password for the account so clients can use Subsonic's salt-and-token authentication:

```bash
docker compose -p baander exec -T web php bin/console app:subsonic:password alice@baander.app --password < /secure/baander-subsonic-password
```

Use the email address and that password in the client, with the server URL set to the Bånder origin. For example, `http://localhost:8080` for the default installation. The token mode sends `s` (a random salt) and `t` (the MD5 of the password followed by the salt); the client computes both and never sends the password itself. Legacy `p` requests can use either the Subsonic password or the account's login password, plain or `enc:` hex-encoded, so clients that do not offer token authentication can still connect.

Only the owner of the account can read or change its media through this API. Library grants apply exactly as they do in the web app: a member without a grant sees no libraries and receives error 70 for their media; an administrator sees every library. Clearing the password with `app:subsonic:password <user> --clear` stops token and Subsonic-password requests at once. See [app:subsonic:password](../commands/app-subsonic-password.md).

## What clients can do

The adapter implements the read and playback endpoints that music clients commonly call:

| Area | Endpoints |
|------|-----------|
| Server and account | `ping`, `getLicense`, `getOpenSubsonicExtensions`, `getUser`, `getScanStatus`, `getMusicFolders` |
| Browse | `getArtists`, `getIndexes`, `getArtist`, `getAlbum`, `getSong`, `getAlbumList`, `getAlbumList2`, `getGenres`, `getMusicDirectory` |
| Search and discovery | `search2`, `search3`, `getRandomSongs`, `getStarred`, `getStarred2` |
| Favorites and plays | `star`, `unstar`, `scrobble` |
| Media | `stream`, `download`, `getCoverArt` |
| Lyrics | `getLyrics` |
| Playlists | `getPlaylists` (empty list) and `getPlaylist` (error 70) |

Catalog IDs are Bånder's public IDs; `getMusicFolders` presents one `Music` folder containing every library the account can read. Album lists support `alphabeticalByName`, `alphabeticalByArtist`, `newest`, `recent`, `byYear`, `byGenre`, `random` and `starred`; `frequent` returns an empty list. Genre entries report zero counts because the adapter does not aggregate them. `getMusicDirectory` lists an album's songs. `scrobble` records a play when `submission` is true and does nothing for a now-playing report. `getCoverArt` serves the cover the catalog holds for an album or artist; it does not fetch external art.

`stream` sends the original file unless the client asks for `format=mp3`, `opus` or `aac`, or asks for `maxBitRate` without `format` (then `mp3` is used). Transcoding follows the server's `transcode.enabled` setting and bitrate cap; when it is off, a transcoded request returns a Subsonic error. A completed rendition and the original file both support byte ranges. Clients that can play FLAC, MP3 or AAC directly can use `format=raw` or omit the format and bitrate parameters.

## Limits

- Playlist creation and editing, play queue save/restore, internet radio, podcasts, video and API-key authentication are not implemented.
- The adapter exposes one music folder and flat album directories rather than the original library directory tree.
- Cover art is limited to images stored in the Bånder catalog.
- Whether a third-party client casts to a particular AirPlay, Chromecast or DLNA receiver depends on that client, the receiver and the network between them; Bånder's media must be reachable from the client (or through the client's own proxy). The built-in browser destination controls remain the supported path between Bånder clients.
- The adapter has been exercised over HTTP against a disposable installation; individual client applications and physical receivers have not been qualified.
