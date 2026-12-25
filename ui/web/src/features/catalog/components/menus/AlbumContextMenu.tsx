import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import {
  ContextMenu,
  ContextMenuTrigger,
  ContextMenuContent,
  ContextMenuItem,
  ContextMenuSeparator,
  ContextMenuSub,
  ContextMenuSubTrigger,
  ContextMenuSubContent,
  ContextMenuShortcut,
} from '@/shared/components/ui/context-menu'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { useContextActions, type AlbumContextMenuData } from '../../hooks/use-context-actions'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'
import { useShortcutDisplay } from '@/shared/hooks/use-shortcut-display'
import { getAlbumShow } from '@/shared/api-client/gen/endpoints'
import { songResourcesToTracks } from '../../hooks/use-play-album'
import { PartyMenuItems } from '@/features/party/components/PartyMenuItems'
import { FavoriteMenuItem } from './FavoriteMenuItem'
import { shuffled } from '@/shared/utils/shuffled'

interface AlbumContextMenuProps {
  album: AlbumContextMenuData
  /** Optional album tracks for queue operations. If not provided, Play All/Shuffle only set the single album entry. */
  tracks?: Track[]
  children: React.ReactNode
}

export function AlbumContextMenu({ album, tracks, children }: AlbumContextMenuProps) {
  const actions = useContextActions()
  const infoKeys = useShortcutDisplay('panel.info')
  const playTrack = usePlayerStore((s) => s.playTrack)
  const insertAfterCurrent = usePlayerStore((s) => s.insertAfterCurrent)
  const addToQueue = usePlayerStore((s) => s.addToQueue)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const setActiveTab = useContextPanelStore((s) => s.setActiveTab)

  const { isAdmin } = useAdminCheck()

  const handleFetchTracks = async (): Promise<Track[]> => {
    if (tracks && tracks.length > 0) return tracks
    try {
      const response = await getAlbumShow(album.publicId)
      const songs = response.data?.songs
      if (!songs || songs.length === 0) return []
      return songResourcesToTracks(songs, album.title, album.publicId, response.data?.language ?? undefined)
    } catch {
      return []
    }
  }

  const handlePlayAll = async () => {
    const owner = captureOwnership()
    const fetched = (await handleFetchTracks()).filter((track) => track.available === true)
    if (!isCurrentOwnership(owner)) return
    if (fetched.length > 0) playTrack(fetched[0], fetched)
  }

  const handleShuffleAll = async () => {
    const owner = captureOwnership()
    const fetched = (await handleFetchTracks()).filter((track) => track.available === true)
    if (!isCurrentOwnership(owner)) return
    if (fetched.length > 0) {
      const queue = shuffled(fetched)
      playTrack(queue[0], queue)
    }
  }

  const handlePlayNext = async () => {
    const owner = captureOwnership()
    const fetched = await handleFetchTracks()
    if (!isCurrentOwnership(owner)) return
    if (fetched.length > 0) insertAfterCurrent(fetched)
  }

  const handlePlayLast = async () => {
    const owner = captureOwnership()
    const fetched = await handleFetchTracks()
    if (!isCurrentOwnership(owner)) return
    if (fetched.length > 0) {
      for (const t of fetched) addToQueue(t)
    }
  }

  const handleAddToPlaylist = async () => {
    const owner = captureOwnership()
    const fetched = await handleFetchTracks()
    if (!isCurrentOwnership(owner)) return
    if (fetched.length > 0) actions.addToPlaylist(fetched.map((t) => t.publicId))
  }

  return (
    <>
      <ContextMenu>
        <ContextMenuTrigger asChild>{children}</ContextMenuTrigger>
        <ContextMenuContent>
          <ContextMenuItem onClick={handlePlayAll}>Play All</ContextMenuItem>
          <ContextMenuItem onClick={handleShuffleAll}>Shuffle All</ContextMenuItem>
          <ContextMenuItem onClick={handlePlayNext}>Play Next</ContextMenuItem>
          <ContextMenuItem onClick={handlePlayLast}>Play Last</ContextMenuItem>

          <PartyMenuItems item={{ type: 'album', id: album.publicId }} />

          {album.artistPublicId && (
            <>
              <ContextMenuSeparator />
              <ContextMenuItem onClick={() => actions.goToArtist(album.artistPublicId!)}>
                Go to Artist
              </ContextMenuItem>
            </>
          )}

          <ContextMenuSeparator />

          <ContextMenuSub>
            <ContextMenuSubTrigger>Add to Playlist</ContextMenuSubTrigger>
            <ContextMenuSubContent>
              <ContextMenuItem onClick={handleAddToPlaylist}>
                Choose Playlist…
              </ContextMenuItem>
            </ContextMenuSubContent>
          </ContextMenuSub>

          <FavoriteMenuItem kind="album" publicId={album.publicId} />

          <ContextMenuSeparator />

          <ContextMenuItem onClick={() => {
            setSelectedItem({ type: 'album', publicId: album.publicId })
            setActiveTab('info')
          }}>
            Get Info
            {infoKeys && (
              <ContextMenuShortcut>{infoKeys.join('')}</ContextMenuShortcut>
            )}
          </ContextMenuItem>

          {isAdmin && (
            <>
              <ContextMenuSeparator />

              <ContextMenuItem onClick={() => actions.goToDuplicates?.(album.publicId)}>
                Find Duplicates…
              </ContextMenuItem>
            </>
          )}
        </ContextMenuContent>
      </ContextMenu>
      {actions.playlistDialog}
    </>
  )
}
