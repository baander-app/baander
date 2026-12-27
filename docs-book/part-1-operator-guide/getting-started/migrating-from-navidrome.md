# Migrating from Navidrome

Navidrome stores a music library and serves it through a Subsonic-compatible API. Bånder plays the same music files from the same folder and serves its own [Subsonic-compatible API](../media/subsonic-api.md), so many Subsonic clients can be moved across after their account and server URL are configured. Navidrome's database and account data are not imported.

## What carries over

- Music files, folder layout and embedded tags.
- Cover artwork extracted from the files by the scan.
- Subsonic client applications that accept an arbitrary server URL and the supported endpoints described in the [Subsonic API guide](../media/subsonic-api.md).

## What does not carry over

- Navidrome users, favorites, play counts, playlists, shared links and transcoding settings. Bånder creates local accounts and grants libraries through [User Management](../administration/user-management.md).
- Unsupported Subsonic methods listed in the [API limits](../media/subsonic-api.md#limits), including shares, internet radio and podcasts.
- Navidrome server configuration, backups or database; Bånder keeps its own PostgreSQL database and volumes.

## Steps

1. Back up Navidrome's data directory and leave the music directory in place.
2. Install Bånder on a separate port with the [installation guide](installation.md#turnkey-docker-compose), using a different `BAANDER_ORIGIN`.
3. Give the installer the music folder with `--media`, as [Try it beside your server](migrating-to-baander.md#order-of-work) shows. It creates the library and scans it. Bånder reads the folder where it is and cannot write into it.
4. Create the administrator and member accounts. Grant each member the music library they need.
5. Have each member make an [app key](../media/subsonic-api.md#sign-a-client-in-with-an-app-key) for each Subsonic client, and enter the Bånder origin, the account email address and the key in it. Clients that previously used Navidrome's username may need the account email instead.
6. Check browse, search, cover art and music playback in each client. Recreate favorites with `star` or the Bånder web app, and recreate playlists in Bånder or in a Subsonic client.
7. Keep Navidrome available until the clients and library work as expected, then stop it and keep its backup. Keep the music folder too, because Bånder plays from it.
