# Migrating to Bånder

You can move a music and movie collection to Bånder without re-encoding or renaming the files. Bånder plays from a copy of them in a Docker volume of its own. Your current server keeps its files and keeps running, so you can compare both before switching; the copy takes the size of the collection once more in [disk space](storage-and-data.md#the-media-volume-holds-a-copy). Account records, play history, favorites and playlists have no automatic importer and are recreated in Bånder.

## Guides

- [From Plex](migrating-from-plex.md)
- [From Jellyfin](migrating-from-jellyfin.md)
- [From Navidrome](migrating-from-navidrome.md)

## Order of work

1. **Keep the originals.** Back up your current server's database and configuration, and leave the media directories unchanged. Bånder only deletes or rewrites files through explicit operator commands; scanning reads them.
2. **Install Bånder alongside it.** Use a separate port and `BAANDER_NAME` with the [turnkey installation](installation.md#turnkey-docker-compose), or build from source. Keep the old server answering while you set up the new one.
3. **Copy the media.** Bånder reads its files from the `baander-media` volume, and an installation accepts no directory of the host in its place. The installer's `--media` option copies one directory and creates its library; [Installation](installation.md#6-add-media-and-scan-a-library) has the command for the others. The [library guide](../media/library-management.md) describes supported files and scanning.
4. **Create local accounts.** Bånder has its own accounts and library grants. Create the first administrator with `app:user:create` and grant libraries to each member as described in [Installation](installation.md#4-create-the-first-account-and-add-media) and [User Management](../administration/user-management.md).
5. **Scan and check.** Wait for the catalog and cover jobs to finish, then play a known audio file and a movie, including one served by transcoding if the deployment encodes. Provider credentials, library scans and metadata matching are configured separately in Bånder.
6. **Connect clients.** The browser app and the [Subsonic-compatible API](../media/subsonic-api.md) reach Bånder directly. Your old server's apps and remote-control links do not point at Bånder.
7. **Retire the old server.** Once Bånder serves your collection and accounts, archive the old database and stop the old service. Back up Bånder before making further changes.

Playlists can be recreated in Bånder; smart-playlist rules are stored but not yet evaluated. Watch history, resume points and favorites are not imported. The guides below name the source-specific differences.
