# Playlist

The Playlist context manages user-created playlists: ordered song collections whose songs can be added, removed and reordered. A playlist created with `isSmart` also stores its `smartRules`, but no code evaluates the rules or fills a playlist from them.

## Domain Models

| Model | Type | Purpose |
|-------|------|---------|
| `Playlist` | Aggregate Root | A playlist with name, description, visibility, collaborator IDs, and song list |
| `SmartPlaylist` | Domain helper | Static validation of smart playlist rules (`field`, `operator`, and a `value` for every operator except `is_empty` and `is_not_empty`) and the list of valid operators; nothing calls it |
| `PlaylistSong` | Model | A song within a playlist with an ordered position |
| `PlaylistPersistenceSnapshot` | Value Object | Captures persistence version, song positions, and collaborator IDs for compare-and-swap writes and revision hashing |
| `PlaylistReadView` | Read Model | Viewer-scoped projection with owner and collaborator public IDs, visible song count and the covers of the first albums |

## Domain Events

| Event | Purpose |
|-------|---------|
| `PlaylistCreated` | Emitted when a new playlist is created |
| `SmartPlaylistSynced` | Emitted when a smart playlist refreshes its contents |

`CreatePlaylistHandler` raises `PlaylistCreated`. No code raises `SmartPlaylistSynced`, because nothing refreshes a smart playlist.

## Commands and Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `CreatePlaylistCommand` | `CreatePlaylistHandler` | Create a new playlist; with songs and a read scope, it starts with the songs the scope shows, each once, in the given order |
| `UpdatePlaylistCommand` | `UpdatePlaylistHandler` | Update playlist metadata |
| `ChangePlaylistCommand` | `ChangePlaylistHandler` | Change a playlist's name, description, visibility and songs in one save, for another context's clients |
| `DeletePlaylistCommand` | `DeletePlaylistHandler` | Delete a playlist of the actor's |
| `AddSongCommand` | `AddSongHandler` | Add a song to a playlist |
| `RemoveSongCommand` | `RemoveSongHandler` | Remove a song from a playlist |
| `ReorderSongsCommand` | `ReorderSongsHandler` | Reorder songs against the displayed playlist revision |
| `AddCollaboratorCommand` | `AddCollaboratorHandler` | Name a collaborator on a playlist |
| `RemoveCollaboratorCommand` | `RemoveCollaboratorHandler` | Remove a collaborator, or let one leave |

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `PlaylistRepositoryInterface` | Domain repository contract for `Playlist` persistence, compare-and-swap writes, and read projections | `PlaylistRepository` |
| `PlaylistPortInterface` | Playlist CRUD operations | `PlaylistService` |
| `PlaylistDeletionPreviewPortInterface` | Lists distinct playlists containing given song IDs for catalog deletion previews | `PlaylistService` |
| `AlbumPlaylistMergePortInterface` | Published contract for Catalog's album merge (the `Playlist Album Merge Contract` Deptrac layer): inside the merge's transaction, locks in ID order the playlists that hold a duplicate song and raises their `persistence_version`, then makes each entry of a duplicate an entry of the kept song with the entry's ID, position and creation time; a playlist that holds both keeps the kept song's entry | `AlbumPlaylistMerge` |
| `PlaylistAudienceReader` | Resolves readable playlist IDs for a principal during live-update audience routing | `DoctrinePlaylistAudienceReader` |
| `PlaylistCollaboratorResolverInterface` | Turns a user's public id into the user id, through the Auth user-identifier contract's public-id lookup only | `PlaylistCollaboratorResolver` |
| `PlaylistSongVisibilityInterface` | Answers whether a song is visible under a read scope, and which of a list of songs are, through the Catalog song-lookup contract | `PlaylistSongVisibility` |
| `PlaylistCreationPortInterface` | Published contract for creating a playlist from another context (the `Playlist Creation Contract` Deptrac layer, with `CreatedPlaylist`): a private playlist of the owner's, holding the given songs the owner sees in their own libraries, under the playlist API's limits | `PlaylistCreation` |
| `MemberPlaylistsInterface` | Published contract for a member's playlists in another context's API (the `Playlist Member Contract` Deptrac layer, with `MemberPlaylist` and `PlaylistChange`): lists and finds the playlists the member owns or collaborates on, with the counts and songs a read scope shows, and changes and deletes them with the rights of the playlist API, except that an administrator reads no foreign playlist and nobody changes the songs of a smart playlist | `MemberPlaylists` |

## API Endpoints

All endpoints are prefixed with `/api`.

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/playlists` | `PlaylistController` | List the playlists the user owns or collaborates on |
| POST | `/api/playlists` | `PlaylistController` | Create a new playlist |
| GET | `/api/playlists/{publicId}` | `PlaylistController` | Get a single playlist with its songs |
| PATCH | `/api/playlists/{publicId}` | `PlaylistController` | Update playlist metadata |
| DELETE | `/api/playlists/{publicId}` | `PlaylistController` | Delete a playlist |
| POST | `/api/playlists/{publicId}/songs` | `PlaylistController` | Add a song to a playlist |
| DELETE | `/api/playlists/{publicId}/songs/{songId}` | `PlaylistController` | Remove a song from a playlist |
| POST | `/api/playlists/{publicId}/reorder` | `PlaylistController` | Reorder songs within a playlist |
| PUT | `/api/playlists/{publicId}/collaborators/{userPublicId}` | `PlaylistController` | Name a collaborator (owner only; idempotent) |
| DELETE | `/api/playlists/{publicId}/collaborators/{userPublicId}` | `PlaylistController` | Remove a collaborator (owner, repeat without effect), or leave (the collaborator's own id) |

## Collaborators and authorization

A playlist belongs to its owner and may be shared with named collaborators. The owner names and removes collaborators by the user's public id; a value that is not a public id answers `404` from the router before any lookup, an unknown user answers `404`, and the owner naming themself answers `422`. A collaborator may view the playlist and, while the owner keeps `isCollaborative` on, add, remove and reorder its songs; turning the flag off keeps the collaborator rows and ends their editing until it is turned on again. A collaborator may leave by deleting their own public id; a user who holds no collaborator row is refused as a leaver before the named user is looked up, so a second leave answers `403`. The owner alone updates metadata, deletes the playlist and manages collaborators; an administrator who is not the owner may view and nothing more; anyone else is refused.

`PlaylistVoter` decides every route on the aggregate with six attributes (`VIEW`, `EDIT_SONGS`, `EDIT`, `DELETE`, `MANAGE_COLLABORATORS`, `LEAVE`), and the controller refuses with one message per attribute, so a refusal names the rule that decided. A song is added only when the acting user can see it through their own library membership, judged by `PlaylistSongVisibilityInterface`; an unknown or invisible song answers `404`. Reordering places the listed songs first and keeps the entries it was not told about after them, so a client that sees only part of a playlist cannot delete the rest. Every song count a response carries is the viewer's visible count, and the list includes the playlists the actor collaborates on. Responses name the owner and the collaborators by public id; no user UUID leaves the API.

Every answer with a playlist names up to four `coverImages`: the covers of the first different albums among the songs
the viewer can see, in the order of the songs, each with `url` and `blurhash` as an album's `coverImage` has them. An
album without a cover is passed over. `PlaylistCoversReadQuery` reads them for all playlists of an answer at once. It
looks at the first 100 songs of each, and at the rest only for a playlist that has fewer than four covers there. An app
loads the images with the `library` scope; the playlists themselves need `playlist` only. A changed cover announces the
`playlists` family to the owner and the collaborators, as any change of a song in the playlist does.

Playlist detail responses include an opaque `revision` of 16 lowercase hexadecimal
characters. It describes the complete stored playlist snapshot used to assemble the
songs, including entries hidden from the viewer. List responses carry no revision.
The token changes after a persisted metadata, song or collaborator edit; song and
collaborator deletions cascaded from other contexts also invalidate it. Clients
must treat the token as opaque rather than deriving it from the visible songs.

Adding a song is an append operation. The handler refreshes the complete playlist,
including its parent metadata and collaborator identities, then checks the actor's
current editing authority and the song's visibility. A new membership receives one
greater than the largest stored position, or zero for an empty playlist. Hidden
songs count toward that ordering, and gaps left by catalog deletion do not cause
an append to reuse a surviving position. Existing positions are not renumbered.
The flat `201` response carries the public `songId` and the position from the
handler's returned membership. Adding a visible song already present succeeds
without a write and reports its existing position.

An addition committed before the handler's refreshed read is retained in the
append result. When another writer commits after that read, the repository's
compare-and-swap guard refuses the save, and the handler appends to the playlist as the
other writer left it (`OvertakenChange`), for at most five attempts in total. Only then
does it answer `409`. The removal of a song works the same way. A collaborator whose membership was removed or whose playlist had
collaboration disabled before the last of those reads is refused, including for a duplicate
add. A playlist deleted before the mutation read answers `404`.

Reorder requests require `expectedRevision` alongside `songIds`. A missing token or
one outside the 16-character lowercase hexadecimal format answers `422`. The
handler loads the playlist, rechecks the actor's current editing permission, then
compares the revision before applying the requested order. A successful response
returns the resulting `revision`. A stale revision or a conflicting save answers
`409` through the standard error envelope. Refresh the detail and let the user
reconcile the new order before submitting another request; do not replay the old
reorder automatically. The partial reorder and song visibility rules above still
apply.

Collaborator addition is idempotent. Naming an existing collaborator succeeds
without a write. If another writer wins while a new collaborator is being saved,
the handler reloads the playlist and checks ownership again, in the same number of
attempts. Exhaustion answers `409`; unrelated database failures are not retried as
conflicts. A change of the name, the description or the access is not repeated: its
request carries all of these fields and would undo what the other writer changed.

`ChangePlaylistCommand` carries no revision, because the Subsonic protocol it serves has
none. Its removals arrive as places among the songs the actor sees. The handler turns
them into song IDs before its first save, so that a retry after another writer's change
removes the same songs, and it makes at most five attempts. A replacement keeps the
entries the actor cannot see after the new songs. A smart playlist refuses song changes.

`tests/Integration/PlaylistMutationFirewallTest.php` proves this contract for owner, collaborator, collaborator with the flag off, unrelated member, administrator and anonymous on every mutation and both collaborator routes, through the production firewall.

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Shared | Uses `Uuid` and `PublicId` |
| Depends on | Auth | Uses `AuthenticatedUserIdentityInterface` and `UserIdentifierResolverInterface` |
| Depends on | Library | Uses `LibraryReadScopeProviderInterface` to scope visible songs and counts |
| Depends on | Catalog | References songs and checks visibility and availability (`SongPortInterface`, `SongLookupInterface`, `SongAvailabilityPortInterface`) |
| Depended on by | Catalog | `AlbumMergeService` folds a duplicate song's entries into the kept song through `AlbumPlaylistMergePortInterface`. A save that read a playlist before the merge raised its version answers its existing 409 |
| Depended on by | Catalog | The Subsonic-compatible API reads and changes a member's playlists through `MemberPlaylistsInterface` and creates them through `PlaylistCreationPortInterface` |
| Depended on by | Party | Saving a jam's recap creates the playlist through `PlaylistCreationPortInterface` |

## Infrastructure

### Doctrine Entities

| Entity | Purpose |
|--------|---------|
| `PlaylistEntity` | Playlist persistence |
| `PlaylistSongEntity` | Playlist song entries with position |
| `PlaylistCollaboratorEntity` | Collaborator access to shared playlists |
| `PlaylistStatisticEntity` | Playlist usage statistics |

Every save of an existing playlist uses compare-and-swap against its original
persistence version and complete song and collaborator membership. A stale writer
answers `409` instead of replacing the winning metadata or collections, and a
removed playlist cannot be recreated by a stale save. The repository also checks
membership removed by cascades and rolls back a conflicting write. A save that deadlocks
with a deletion of songs, or that adds a song deleted since the visibility check, is the
same conflict. Metadata-only read projections cannot be saved as complete aggregates.

A save writes the entries whose song or position differs from the snapshot, in one
`DELETE` and one upsert. Their live-update capture runs once per statement
([committed capture](../architecture/live-updates.md#committed-capture-and-projection)),
so moving thousands of entries names each affected member once.

When a save runs inside an enclosing transaction, the aggregate's updated snapshot
remains provisional until that transaction commits. After an outer rollback,
callers must discard the retained aggregate and reload it; rollback does not rewind
the in-memory object.

### Services

| Service | Purpose |
|---------|---------|
| `PlaylistRepository` | Doctrine implementation of `PlaylistRepositoryInterface` with compare-and-swap persistence |
| `PlaylistService` | Implements `PlaylistPortInterface` and `PlaylistDeletionPreviewPortInterface` |
| `AlbumPlaylistMerge` | Implements `AlbumPlaylistMergePortInterface` with statements on the caller's connection and transaction |
| `DoctrinePlaylistAudienceReader` | Implements `PlaylistAudienceReader` for live-update audience routing |
| `PlaylistCollaboratorResolver` | Adapter for the collaborator resolver port |
| `PlaylistSongVisibility` | Adapter for the song visibility port |
| `PlaylistCreation` | Implements `PlaylistCreationPortInterface`: dispatches `CreatePlaylistCommand` with the owner's scope from `LibraryReadScopeProviderInterface` |
| `MemberPlaylists` | Implements `MemberPlaylistsInterface`: reads through `MemberPlaylistsReadQuery` and dispatches `ChangePlaylistCommand` and `DeletePlaylistCommand` |
| `PlaylistVoter` | Authorization voter evaluating `VIEW`, `EDIT_SONGS`, `EDIT`, `DELETE`, `MANAGE_COLLABORATORS`, and `LEAVE` on `Playlist` aggregates |
