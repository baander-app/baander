# Subsonic-compatible API

Bånder serves a Subsonic-compatible REST API under `/rest/` for independent music clients, including living-room clients that can cast to AirPlay, Chromecast and DLNA receivers. The adapter reads the same catalog and library permissions as the Bånder web player and streams through the same audio delivery paths. It does not replace Bånder's own player, destination controls or account login.

## Sign a client in with an app key

Each member makes an app key for each of their music apps, without an operator:

1. Open **Settings**, **Music apps** in the web app or the desktop client, and choose **Make a key**.
2. Name the app or device, and confirm with the current password, plus a two-factor code when that is on. In the web app a passkey confirms it too. An account without a password makes its keys in the web app.
3. Enter the server address, the user name and the key in the music app. The address is the Bånder origin, `http://localhost:8080` for the default installation, and the user name is the account's email address. The key goes where the app asks for the password.

Bånder shows the key once. The list then shows the name of each key, the day it was made and when an app last used it, to the hour. **Revoke** ends one key and leaves the member's other apps signed in. A member can have 20 keys.

Every key of an account ends when the member changes their password, two-factor sign-in, a passkey or their email address, when an operator resets the password or the two-factor sign-in, and when the account is disabled. The member then makes new keys. A key opens only this API: it signs nobody in to Bånder's own apps.

A key works in every way a Subsonic client can sign in:

| Mode | Parameters | Use |
|------|------------|-----|
| Salt and token | `u`, `s`, `t` | The default of most clients. `s` is a random salt and `t` the MD5 of the key followed by the salt, so the key itself is not sent. |
| Password | `u`, `p` | Clients without the token mode; plain or `enc:` hex-encoded |
| API key | `apiKey` | Clients with the OpenSubsonic extension `apiKeyAuthentication`. They send no user name and can ask for it with `tokenInfo`. |

Clients send this sign-in with every request, usually in the address. Bånder removes it from its own logs. The shipped nginx configurations log addresses without their parameters and keep no error log for `/rest/`, because nginx writes the whole address of a failed request there. The access log still shows such a request with its status. If you run another proxy in front, keep the query string out of both of its logs.

### A Subsonic password set by an operator

An operator can give an account one Subsonic password instead, which all of its clients share:

```bash
docker compose -p baander exec -T web php bin/console app:subsonic:password alice@baander.app --password < /secure/baander-subsonic-password
```

It works in the token and the password mode, together with the account's email address, and a credential change leaves it in place. The password mode also accepts the account's login password, unless that password looks like an app key: five groups of letters and digits. See [app:subsonic:password](../commands/app-subsonic-password.md).

### Refused sign-ins

| Error | Meaning |
|-------|---------|
| 10 | The request names no user, or carries no password, token or key. |
| 40 | The user name does not go with the password, token or key, the key was revoked, or the account is disabled. After too many failures the server also answers 40 for a correct password, but not for a valid app key. |
| 43 | The request carries `apiKey` together with `u`, `p`, `t` or `s`. |
| 44 | The `apiKey` is not valid, or was revoked. |

A valid app key is never refused for earlier failures. A revoked or mistyped key does not count against the account's own sign-in either, so an app that goes on with it does not lock the member out of Bånder. An app that goes on with a wrong account password does.

In the token mode the server cannot tell a revoked key from a wrong Subsonic password. In an account that has both, an app with a revoked key can therefore keep the apps that use the Subsonic password waiting, until the member removes the key from that app. Give each app a key of its own to avoid this. See [Rate limits](../configuration/rate-limits.md#login-attempts-and-account-failures).

### What an account can reach

Only the owner of the account can read or change its media through this API. Library grants apply exactly as they do in the web app: a member without a grant sees no libraries and receives error 70 for their media; an administrator sees every library. Revoking a key, or clearing the Subsonic password with `app:subsonic:password <user> --clear`, stops requests that use it at once.

## What clients can do

The adapter implements the endpoints that music clients commonly call:

| Area | Endpoints |
|------|-----------|
| Server and account | `ping`, `getLicense`, `getOpenSubsonicExtensions`, `tokenInfo`, `getUser`, `getScanStatus`, `getMusicFolders` |
| Browse | `getArtists`, `getIndexes`, `getArtist`, `getAlbum`, `getSong`, `getAlbumList`, `getAlbumList2`, `getGenres`, `getSongsByGenre`, `getMusicDirectory` |
| Search and discovery | `search2`, `search3`, `getRandomSongs`, `getStarred`, `getStarred2`, `getTopSongs`, `getSimilarSongs`, `getSimilarSongs2` |
| Notes and biographies | `getAlbumInfo`, `getAlbumInfo2`, `getArtistInfo`, `getArtistInfo2` |
| Favorites, ratings and plays | `star`, `unstar`, `setRating`, `scrobble` |
| Media | `stream`, `download`, `getCoverArt` |
| Lyrics | `getLyrics`, `getLyricsBySongId` |
| Playlists | `getPlaylists`, `getPlaylist`, `createPlaylist`, `updatePlaylist`, `deletePlaylist` |
| Play queue | `getPlayQueue`, `savePlayQueue`, `getPlayQueueByIndex`, `savePlayQueueByIndex` |

Answers are XML, or JSON with `f=json`. A request may be a `GET` or a `POST` with form fields, and a repeated parameter keeps every value, so one `star` or `scrobble` can name several songs. The server reports the OpenSubsonic extensions `apiKeyAuthentication`, `formPost`, `songLyrics`, `topSongsByArtistId` and `indexBasedQueue`; a client can read that list before it signs in.

Catalog IDs are Bånder's public IDs; `getMusicFolders` presents one `Music` folder containing every library the account can read. `getMusicDirectory` lists an artist's albums and an album's songs. An empty search, which some clients use to copy the whole catalog, returns everything the account can read page by page in a stable order. Artists are listed under the first letter after a leading article (The, El, La, Los, Las, Le, Les).

Album lists support every type the protocol names. `frequent` and `recent` follow the member's own plays, and `highest` the member's own ratings, the latest first among equals. `getTopSongs` returns the songs of an artist that the member has played, the most played first. Similar songs and artists come from the server's [recommendations](../commands/app-recommendation-generate.md); while a song has too few, others by the same artist and of the same genre fill the list. Notes, biographies and MusicBrainz IDs are the ones in the Bånder catalog. None of these calls contacts Last.fm.

`setRating` gives a song, an album or an artist 1 to 5 stars, and 0 takes them away. Each entry carries the member's own rating as `userRating`. The API sends no `averageRating`: on a server with two members it would tell each what the other rated. Ratings show only in Subsonic clients; the Bånder apps mark items with the heart, which is the protocol's star.

`scrobble` records a play when `submission` is true and does nothing for a now-playing report. A play reported with a `time` keeps that time, so a client that was offline can report its plays later. Plays that an app reports at the same time all count. If one of several reported songs no longer exists, the others still count.

`getLyricsBySongId` returns a song's lyrics line by line, with times when the lyrics have them. Both lyrics calls use the song's own lyrics first and then the ones stored from LRCLIB; see [Lyrics files](library-management.md#lyrics-files). `getCoverArt` serves the cover the catalog holds for an album or artist; it does not fetch external art.

### Playlists

`getPlaylists` lists the playlists that the member owns or collaborates on, the same ones as in the web app, and a change made in either place shows in the other. The member's rights are the same too: the owner may change everything, and a collaborator may change the songs while the owner allows it. An administrator sees no other member's playlists here. A playlist whose songs the member may not change is marked `readonly`; that includes every smart playlist. The `owner` of a playlist is the member's own sign-in address, or the display name of the member who shared it.

Song counts, lengths and the places of songs cover only the songs that the member can see. `createPlaylist` with a `playlistId` replaces those songs and leaves the hidden ones in the playlist. A Bånder playlist holds each song once, so a repeated song keeps its first place. Songs that no longer exist, or that the member cannot see, are left out; the request fails with error 70 only when none of its songs can be used. A playlist has at most 10,000 songs.

`updatePlaylist` removes songs by their place, counted from zero before the request adds any. An empty `comment` clears the description.

### Play queue

A client can save its play queue, with the current song and the position in it, and another client can load it and go on from there. Each member has one saved queue of at most 10,000 songs, which the next save replaces; saving without songs clears it. A queue may hold the same song several times. A song that is deleted, or that the member can no longer see, disappears from the loaded queue; if it was the current song, the queue goes on from the start of the next one, or of the last one when no other follows.

This queue belongs to the Subsonic-compatible API alone. Bånder's own players do not read or write it; they hand playback over through [playback destinations](playback-destinations.md).

### Streams

`stream` sends the original file when it already is what the client asked for: in the requested `format` and within the requested `maxBitRate`. Otherwise it encodes to `mp3`, `opus` or `aac`, and to `mp3` when only a bitrate is given. A format that Bånder does not encode to, such as `flac`, counts as no format. Transcoding follows the server's `transcode.enabled` setting and bitrate cap; when it is off, a request that needs an encode returns a Subsonic error. A completed rendition and the original file both support byte ranges. `format=raw` always sends the original.

## Clients that run in a browser

Web clients on another address can use the API: `/rest/` accepts requests from every origin. This exposes nothing by itself, because the API reads no Bånder cookie and every request carries its own credentials. If the client is served over HTTPS, the Bånder server must be on HTTPS too, or the browser blocks the requests. JSONP (`f=jsonp`) is not supported and returns plain JSON, since a script answer would run with the rights of Bånder's own web app.

## Limits

- Now-playing lists, bookmarks, shares, internet radio, podcasts, jukebox control, video and starting a scan are not implemented. A client that asks for one of these receives an error.
- A client that sends a long playlist or queue in the address, rather than as a form, can exceed the longest request line that a proxy accepts. nginx accepts 8 KB by default (`large_client_header_buffers`), which is about 280 songs, and answers `414` beyond that. Clients that use the `formPost` extension are not affected.
- One request stars, unstars or scrobbles at most 3,000 items, and a longer list fails with error 10.
- The adapter exposes one music folder and flat album directories rather than the original library directory tree.
- Cover art is limited to images stored in the Bånder catalog.
- Whether a third-party client casts to a particular AirPlay, Chromecast or DLNA receiver depends on that client, the receiver and the network between them; Bånder's media must be reachable from the client (or through the client's own proxy). The built-in browser destination controls remain the supported path between Bånder clients.
- The web clients Airsonic (refix), Aonsoku and Feishin have been used against a Bånder server in Chromium: sign-in, albums, artists, playback and changing playlists in all three, synchronized lyrics in Aonsoku, ratings in Feishin, and a queue saved in one browser and loaded in another in Airsonic (refix). Mobile and desktop applications and physical receivers have not been qualified.
