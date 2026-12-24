import { useCallback, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { AddToPlaylistDialog } from '@/features/playlist/components/AddToPlaylistDialog'

export interface SongContextMenuData {
  publicId: string
  title: string
  available?: boolean
  artistName?: string
  albumName?: string
  albumLanguage?: string
  duration?: number
  albumId?: string
  artistId?: string
}

export interface AlbumContextMenuData {
  publicId: string
  title: string
  artistName?: string
  artistPublicId?: string
}

export interface ArtistContextMenuData {
  publicId: string
  name: string
}

export function useContextActions() {
  const playTrack = usePlayerStore((s) => s.playTrack)
  const insertAfterCurrent = usePlayerStore((s) => s.insertAfterCurrent)
  const addToQueue = usePlayerStore((s) => s.addToQueue)
  const navigate = useNavigate()

  const [playlistDialogOpen, setPlaylistDialogOpen] = useState(false)
  const [playlistSongIds, setPlaylistSongIds] = useState<string[]>([])

  const playSong = useCallback(
    (song: SongContextMenuData, queue?: Track[]) => {
      if (song.available !== true) return
      const track: Track = {
        publicId: song.publicId,
        available: song.available,
        title: song.title,
        artistName: song.artistName,
        albumName: song.albumName,
        albumLanguage: song.albumLanguage,
        albumPublicId: song.albumId,
        duration: song.duration,
      }
      playTrack(track, queue)
    },
    [playTrack],
  )

  const playNext = useCallback(
    (tracks: Track[]) => {
      insertAfterCurrent(tracks)
    },
    [insertAfterCurrent],
  )

  const playLast = useCallback(
    (track: Track) => {
      addToQueue(track)
    },
    [addToQueue],
  )

  const goToAlbum = useCallback(
    (albumId: string) => {
      navigate(`/albums/${albumId}`)
    },
    [navigate],
  )

  const goToArtist = useCallback(
    (artistId: string) => {
      navigate(`/artists/${artistId}`)
    },
    [navigate],
  )

  const addToPlaylist = useCallback(
    (songIds: string[]) => {
      if (songIds.length === 0) return
      setPlaylistSongIds(songIds)
      setPlaylistDialogOpen(true)
    },
    [],
  )

  const goToDuplicates = useCallback(
    (albumPublicId: string) => {
      navigate(`/admin/library?tab=duplicates&album=${albumPublicId}`)
    },
    [navigate],
  )

  const playlistDialog =
    playlistSongIds.length > 0 ? (
      <AddToPlaylistDialog
        open={playlistDialogOpen}
        onOpenChange={setPlaylistDialogOpen}
        songIds={playlistSongIds}
      />
    ) : null

  return {
    playSong,
    playNext,
    playLast,
    goToAlbum,
    goToArtist,
    addToPlaylist,
    goToDuplicates,
    playlistDialog,
  }
}
