# Try it beside your server

You can move a music and movie collection to Bånder without re-encoding, renaming or copying the files. Bånder reads the folders where they are and cannot write into them, so your current server keeps running on the same files while you compare the two. Account records, play history, favorites and playlists have no automatic importer and are recreated in Bånder.

## Guides

- [From Plex](migrating-from-plex.md)
- [From Jellyfin](migrating-from-jellyfin.md)
- [From Navidrome](migrating-from-navidrome.md)

## Order of work

1. **Back up the old server.** Save its database and configuration, and leave the media folders as they are.
2. **Install Bånder alongside it.** Give the installer a port of its own and your folders. Name each folder as the computer sees it, not by its path inside a container of the old server. The installer creates a library for each one and scans it:

   ```bash
   curl -fsSL https://baander.app/install.sh | bash -s -- --port 8090 \
       --media /path/to/music \
       --media /path/to/movies --media-type movie
   ```

   [Install](installation.md#one-command-install) describes the other options and the installation from source.
3. **Check the folders.** If Bånder cannot read a folder, the installer changes nothing and prints what to do; [Media folders](storage-and-data.md#media-folders) says which folders it takes. If your collection is on another computer or a network storage device, mount the share on Bånder's computer first. Shares over SMB and NFS have not been tried yet. The [library guide](../media/library-management.md) describes supported files and scanning.
4. **Create local accounts.** Bånder has its own accounts and library grants. Create the first administrator with `app:user:create` and grant libraries to each member as described in [Install](installation.md#4-create-the-first-account-and-add-media) and [User Management](../administration/user-management.md).
5. **Scan and check.** Wait for the catalog and cover jobs to finish, then play a known audio file and a movie, including one served by transcoding if the deployment encodes. Provider credentials, library scans and metadata matching are configured separately in Bånder.
6. **Connect clients.** The browser app and the [Subsonic-compatible API](../media/subsonic-api.md) reach Bånder directly. Your old server's apps and remote-control links do not point at Bånder.
7. **Retire the old server.** Once Bånder serves your collection and accounts, archive the old database and stop the old service. Keep the media folders, because Bånder plays from them. Back up Bånder before making further changes.

Playlists can be recreated in Bånder; smart-playlist rules are stored but not yet evaluated. Watch history, resume points and favorites are not imported. The guides below name the source-specific differences.
