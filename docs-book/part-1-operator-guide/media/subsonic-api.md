# Subsonic-compatible API

Bånder serves a Subsonic-compatible REST API under `/rest/` for independent music clients, including living-room clients that can cast to AirPlay, Chromecast and DLNA receivers. The adapter reads the same catalog and library permissions as the Bånder web player and streams through the same audio delivery paths. It does not replace Bånder's own player, destination controls or account login.

## Set an API password and sign a client in

The API accepts the account's email address as its username. Create a separate Subsonic password for the account so clients can use Subsonic's salt-and-token authentication:

```bash
docker compose -p baander exec -T web php bin/console app:subsonic:password alice@baander.app --password < /secure/baander-subsonic-password
```

Use the email address and that password in the client, with the server URL set to the Bånder origin. For example, `http://localhost:8080` for the default installation. The token mode sends `s` (a random salt) and `t` (the MD5 of the password followed by the salt); the client computes both and never sends the password itself. Legacy `p` requests can use either the Subsonic password or the account's login password, plain or `enc:` hex-encoded, so clients that do not offer token authentication can still connect.

Clients send this sign-in with every request, usually in the address. Bånder removes it from its own logs, and the shipped nginx configuration logs addresses without their parameters. If you run another proxy in front, keep the query string out of its access log.

Only the owner of the account can read or change its media through this API. Library grants apply exactly as they do in the web app: a member without a grant sees no libraries and receives error 70 for their media; an administrator sees every library. Clearing the password with `app:subsonic:password <user> --clear` stops token and Subsonic-password requests at once. See [app:subsonic:password](../commands/app-subsonic-password.md).

## What clients can do

The adapter implements the read and playback endpoints that music clients commonly call:

| Area | Endpoints |
|------|-----------|
| Server and account | `ping`, `getLicense`, `getOpenSubsonicExtensions`, `getUser`, `getScanStatus`, `getMusicFolders` |
| Browse | `getArtists`, `getIndexes`, `getArtist`, `getAlbum`, `getSong`, `getAlbumList`, `getAlbumList2`, `getGenres`, `getSongsByGenre`, `getMusicDirectory` |
| Search and discovery | `search2`, `search3`, `getRandomSongs`, `getStarred`, `getStarred2`, `getTopSongs`, `getSimilarSongs`, `getSimilarSongs2` |
| Notes and biographies | `getAlbumInfo`, `getAlbumInfo2`, `getArtistInfo`, `getArtistInfo2` |
| Favorites and plays | `star`, `unstar`, `scrobble` |
| Media | `stream`, `download`, `getCoverArt` |
| Lyrics | `getLyrics`, `getLyricsBySongId` |
| Playlists | `getPlaylists` (empty list) and `getPlaylist` (error 70) |

Answers are XML, or JSON with `f=json`. A request may be a `GET` or a `POST` with form fields, and a repeated parameter keeps every value, so one `star` or `scrobble` can name several songs. The server reports the OpenSubsonic extensions `formPost`, `songLyrics` and `topSongsByArtistId`; a client can read that list before it signs in.

Catalog IDs are Bånder's public IDs; `getMusicFolders` presents one `Music` folder containing every library the account can read. `getMusicDirectory` lists an artist's albums and an album's songs. An empty search, which some clients use to copy the whole catalog, returns everything the account can read page by page in a stable order. Artists are listed under the first letter after a leading article (The, El, La, Los, Las, Le, Les).

Album lists support every type the protocol names. `frequent` and `recent` follow the member's own plays, and `highest` is empty because Bånder has no ratings. `getTopSongs` returns the songs of an artist that the member has played, the most played first. Similar songs and artists come from the server's [recommendations](../commands/app-recommendation-generate.md); while a song has too few, others by the same artist and of the same genre fill the list. Notes, biographies and MusicBrainz IDs are the ones in the Bånder catalog. None of these calls contacts Last.fm.

`scrobble` records a play when `submission` is true and does nothing for a now-playing report. A play reported with a `time` keeps that time, so a client that was offline can report its plays later. If one of several reported songs no longer exists, the others still count.

`getLyricsBySongId` returns a song's lyrics line by line, with times when the lyrics have them. Both lyrics calls use the song's own lyrics first and then the ones stored from LRCLIB; see [Lyrics files](library-management.md#lyrics-files). `getCoverArt` serves the cover the catalog holds for an album or artist; it does not fetch external art.

`stream` sends the original file when it already is what the client asked for: in the requested `format` and within the requested `maxBitRate`. Otherwise it encodes to `mp3`, `opus` or `aac`, and to `mp3` when only a bitrate is given. A format that Bånder does not encode to, such as `flac`, counts as no format. Transcoding follows the server's `transcode.enabled` setting and bitrate cap; when it is off, a request that needs an encode returns a Subsonic error. A completed rendition and the original file both support byte ranges. `format=raw` always sends the original.

## Clients that run in a browser

Web clients on another address can use the API: `/rest/` accepts requests from every origin. This exposes nothing by itself, because the API reads no Bånder cookie and every request carries its own credentials. If the client is served over HTTPS, the Bånder server must be on HTTPS too, or the browser blocks the requests. JSONP (`f=jsonp`) is not supported and returns plain JSON, since a script answer would run with the rights of Bånder's own web app.

## Limits

- Playlists, saving and restoring a play queue, ratings, now-playing lists, bookmarks, shares, internet radio, podcasts, jukebox control, video, starting a scan and API-key authentication are not implemented. A client that asks for one of these receives an error; Airsonic (refix), for example, shows one at start because it asks for the saved play queue.
- The adapter exposes one music folder and flat album directories rather than the original library directory tree.
- Cover art is limited to images stored in the Bånder catalog.
- Whether a third-party client casts to a particular AirPlay, Chromecast or DLNA receiver depends on that client, the receiver and the network between them; Bånder's media must be reachable from the client (or through the client's own proxy). The built-in browser destination controls remain the supported path between Bånder clients.
- The web clients Airsonic (refix), Aonsoku and Feishin have been used against a Bånder server in Chromium: sign-in, albums, artists and playback in all three, and synchronized lyrics in Aonsoku. Mobile and desktop applications and physical receivers have not been qualified.
