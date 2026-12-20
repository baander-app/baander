# Migrating from Plex

Bånder can serve the music and movie files from a Plex library directly. Plex keeps its own database and metadata catalog; Bånder scans the files and builds its catalog from tags, filenames and optional NFO sidecars. Both servers can read the same directories during a trial, so keep Plex running until the Bånder catalog is verified.

## What carries over

- Music and movie files, their folder layout, embedded music tags and folder artwork.
- Movie names and organization that [Video Matching](../media/video-matching.md) recognizes, including NFO sidecar metadata where present.
- Subtitle sidecar files that Bånder supports for movie playback.

## What does not carry over

- Plex accounts, library sharing, managed users and restrictions. Create Bånder accounts and grant libraries through [User Management](../administration/user-management.md).
- Watch history, resume positions, ratings, playlists, collections and Plex's metadata edits. Recreate playlists in Bånder; smart-playlist rules are stored but not evaluated yet.
- Plex apps and Plex-specific remote access. Use the Bånder web app or a [Subsonic-compatible client](../media/subsonic-api.md), which can connect many music apps and living-room clients.
- Plex server settings, plug-ins or provider credentials. Bånder configures metadata providers separately.

## Steps

1. Back up the Plex database and note the media paths Plex reads.
2. Install Bånder on another port, as described in [Migrating to Bånder](migrating-to-baander.md). Set a distinct `BAANDER_ORIGIN`; do not reuse Plex's origin.
3. Copy the media into the Bånder `baander-media` volume or mount the same directories read-only into the Bånder library. Add one Bånder library per media root and scan it.
4. Create the administrator and member accounts, then grant each member the libraries they should see.
5. Open a known song and a movie, check artwork and metadata, and play both. Configure `transcode.enabled` before testing converted audio.
6. Recreate playlists and favorites you want to keep. Connect music clients with the [Subsonic-compatible API](../media/subsonic-api.md) if needed.
7. Keep Plex stopped or archived after verification; deleting its database does not affect the shared media files.
