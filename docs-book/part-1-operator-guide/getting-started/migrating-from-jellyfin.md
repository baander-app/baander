# Migrating from Jellyfin

Bånder plays the media files of a Jellyfin library as they are, from a copy in its own media volume. Jellyfin's database, virtual folders, plug-ins and user settings are not read by Bånder; it builds its own catalog from the files. Run Bånder beside Jellyfin on a different port while you compare the two.

## What carries over

- Music and movie files, their folder structure, embedded music tags, sidecar artwork and supported subtitle files.
- Movie and TV naming that [Video Matching](../media/video-matching.md) recognizes, including NFO sidecars.
- Remote users' access is recreated as local Bånder accounts; Jellyfin users and permission groups are not imported.

## What does not carry over

- Jellyfin users, API keys, library permissions, watch history, resume points, favorites and playlists.
- Jellyfin apps, plug-ins, live TV, hardware-transcode settings and Jellyfin-specific metadata edits. Bånder sets encoders and transcoding through its own deployment profile and server settings.
- Jellyfin's metadata providers and API keys; configure [External APIs](../media/external-apis.md) in Bånder separately.

## Steps

1. Back up Jellyfin's configuration and database, and confirm the media directories are unchanged.
2. Install Bånder on its own port with the [installation guide](installation.md#turnkey-docker-compose). Give it a different `BAANDER_ORIGIN` from Jellyfin.
3. Copy the media into the `baander-media` volume, as [Installation](installation.md#6-add-media-and-scan-a-library) shows. This takes the size of the collection once more. Create one library per media root and run `app:library:scan`.
4. Create the administrator and member accounts and grant libraries through [User Management](../administration/user-management.md).
5. Verify the catalog, artwork and a movie and song playback. If a movie uses a disc backup or NFO file, confirm it is listed as expected.
6. Recreate playlists and favorites. Music clients can connect through the [Subsonic-compatible API](../media/subsonic-api.md); Jellyfin apps cannot.
7. Archive Jellyfin once the Bånder installation serves your collection. Deleting Jellyfin does not delete the copy that Bånder plays.
