import { capturePrincipal, guardMutationCallbacks } from '@/shared/live/ownership'
import { useAddSongsToPlaylist } from '@/features/playlist/hooks/use-playlist-mutations'
import { useState } from 'react'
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
import { mediator } from '@/shared/lib/mediator/bus'
import { PLAYER_ACTIONS } from '@/features/player/player-actions'
import { useContextActions, type SongContextMenuData } from '../../hooks/use-context-actions'
import { usePlaylistIndex } from '@/features/playlist/hooks/use-playlist-index'
import { toast } from 'sonner'
import { LyricsDialog } from '../LyricsDialog'
import { ContentText } from '@/shared/typography'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useShortcutDisplay } from '@/shared/hooks/use-shortcut-display'
import { PartyMenuItems } from '@/features/party/components/PartyMenuItems'
import { FavoriteMenuItem } from './FavoriteMenuItem'

interface SongContextMenuProps {
  song: SongContextMenuData
  children: React.ReactNode
}

export function SongContextMenu({ song, children }: SongContextMenuProps) {
  const actions = useContextActions()
  const playPauseKeys = useShortcutDisplay('transport.play-pause')
  const lyricsKeys = useShortcutDisplay('panel.lyrics')
  const infoKeys = useShortcutDisplay('panel.info')
  const { data: playlistsData } = usePlaylistIndex()
  const { mutate: addSongsToPlaylist } = useAddSongsToPlaylist()
  // The songs of a smart playlist follow from its rules.
  const playlists = (playlistsData?.data ?? []).filter((playlist) => !playlist.isSmart)
  const insertAfterCurrent = usePlayerStore((s) => s.insertAfterCurrent)
  const addToQueue = usePlayerStore((s) => s.addToQueue)
  const [lyricsOpen, setLyricsOpen] = useState(false)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const setActiveTab = useContextPanelStore((s) => s.setActiveTab)

  const track: Track = {
    publicId: song.publicId,
    available: song.available,
    title: song.title,
    artistName: song.artistName,
    albumName: song.albumName,
    albumLanguage: song.albumLanguage,
    duration: song.duration,
  }

  const handlePlayNext = () => {
    insertAfterCurrent([track])
  }

  const handlePlayLast = () => {
    addToQueue(track)
  }

  return (
    <>
      <ContextMenu>
        <ContextMenuTrigger asChild>{children}</ContextMenuTrigger>
        <ContextMenuContent>
          <ContextMenuItem disabled={song.available !== true} onClick={() => actions.playSong(song)}>
            Play
            {playPauseKeys && (
              <ContextMenuShortcut>{playPauseKeys.join('')}</ContextMenuShortcut>
            )}
          </ContextMenuItem>
          <ContextMenuItem disabled={song.available !== true} onClick={handlePlayNext}>Play Next</ContextMenuItem>
          <ContextMenuItem disabled={song.available !== true} onClick={handlePlayLast}>Play Last</ContextMenuItem>

          <ContextMenuSeparator />

          {song.albumId && (
            <ContextMenuItem onClick={() => actions.goToAlbum(song.albumId!)}>
              Go to Album
            </ContextMenuItem>
          )}
          {song.artistId && (
            <ContextMenuItem onClick={() => actions.goToArtist(song.artistId!)}>
              Go to Artist
            </ContextMenuItem>
          )}

          <ContextMenuSeparator />

          <ContextMenuSub>
            <ContextMenuSubTrigger>Add to Playlist</ContextMenuSubTrigger>
            <ContextMenuSubContent>
              {playlists.map((playlist) => (
                <ContextMenuItem
                  key={playlist.publicId}
                  onClick={() => {
                    addSongsToPlaylist({
                      publicId: playlist.publicId,
                      songIds: [song.publicId],
                    }, guardMutationCallbacks({
                      onError: () => toast.error('Failed to add song to playlist'),
                    }, capturePrincipal()))
                  }}
                >
                  <ContentText textRole="body" text={playlist.name} />
                </ContextMenuItem>
              ))}
              {playlists.length > 0 && <ContextMenuSeparator />}
              <ContextMenuItem onClick={() => actions.addToPlaylist([song.publicId])}>
                Choose Playlist…
              </ContextMenuItem>
            </ContextMenuSubContent>
          </ContextMenuSub>

          <ContextMenuItem disabled={song.available !== true} onClick={() => {
            const track = {
              publicId: song.publicId,
              available: song.available,
              title: song.title,
              artistName: song.artistName,
              albumName: song.albumName,
              albumLanguage: song.albumLanguage,
              duration: song.duration,
            }
            mediator.dispatch(PLAYER_ACTIONS.QUEUE_ADD, { track }, 'catalog')
          }}>
            Add to Queue
          </ContextMenuItem>

          <PartyMenuItems item={{ type: 'song', id: song.publicId }} unavailable={song.available !== true} />

          <ContextMenuSeparator />

          <FavoriteMenuItem kind="song" publicId={song.publicId} />

          <ContextMenuItem onClick={() => setLyricsOpen(true)}>
            Lyrics
            {lyricsKeys && (
              <ContextMenuShortcut>{lyricsKeys.join('')}</ContextMenuShortcut>
            )}
          </ContextMenuItem>

          <ContextMenuSeparator />

          <ContextMenuItem onClick={() => {
            setSelectedItem({ type: 'song', publicId: song.publicId })
            setActiveTab('info')
          }}>
            Get Info
            {infoKeys && (
              <ContextMenuShortcut>{infoKeys.join('')}</ContextMenuShortcut>
            )}
          </ContextMenuItem>
        </ContextMenuContent>
      </ContextMenu>
      {actions.playlistDialog}
      <LyricsDialog
        open={lyricsOpen}
        onOpenChange={setLyricsOpen}
        songPublicId={song.publicId}
        songTitle={song.title}
        language={song.albumLanguage}
        artistName={song.artistName}
      />
    </>
  )
}
