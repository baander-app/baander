# Migrating from Navidrome

Navidrome stores a music library and serves it through a Subsonic-compatible API. Bånder can scan the same music files and now serves its own [Subsonic-compatible API](../media/subsonic-api.md), so many Subsonic clients can be moved across after their account and server URL are configured. Navidrome's database and account data are not imported.

## What carries over

- Music files, folder layout and embedded tags.
- Cover artwork extracted from the files by the scan.
- Subsonic client applications that accept an arbitrary server URL and the supported endpoints described in the [Subsonic API guide](../media/subsonic-api.md).

## What does not carry over

- Navidrome users, favorites, play counts, playlists, shared links and transcoding settings. Bånder creates local accounts and grants libraries through [User Management](../administration/user-management.md).
- Navidrome's playlist listing: Bånder's `getPlaylists` currently returns an empty list and playlist management is not exposed through the Subsonic API.
- Unsupported Subsonic methods listed in the [API limits](../media/subsonic-api.md#limits), including API-key authentication, queue save/restore, internet radio and podcasts.
- Navidrome server configuration, backups or database; Bånder keeps its own PostgreSQL database and volumes.

## Steps

1. Back up Navidrome's data directory and leave the music directory in place.
2. Install Bånder on a separate port with the [installation guide](installation.md#turnkey-docker-compose), using a different `BAANDER_ORIGIN`.
3. Copy the music into the `baander-media` volume or mount the same music directory read-only, create a music library and scan it.
4. Create the administrator and member accounts. Grant each member the music library they need.
5. Give each Subsonic client the Bånder origin and the account email address, and create a [Subsonic password](../commands/app-subsonic-password.md) for token authentication. Clients that previously used Navidrome's username may need the account email instead.
6. Check browse, search, cover art and music playback in each client. Recreate favorites with `star` or the Bånder web app, and recreate playlists in Bånder.
7. Keep Navidrome available until the clients and library work as expected, then stop it and keep its backup.
