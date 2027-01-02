import { isAxiosError, isCancel } from 'axios'
import {
  useDeletePlaylistRemoveCollaborator,
  useDeletePlaylistRemoveSong,
  usePostPlaylistReorder,
} from '@/features/playlist/hooks/use-playlist-mutations'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useParams, Link, useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { useGetPlaylistShow, type GetPlaylistShow200DataSongsItem } from '@/shared/api-client/gen/endpoints'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import { SortableContainer, SortableItem } from '@/shared/components/ui/dnd-sortable'
import { Badge } from '@/shared/components/ui/badge'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { ChevronLeft, X } from 'lucide-react'
import { useMemo, useRef, useState } from 'react'
import { toast } from 'sonner'
import { formatDuration } from '@/shared/utils/format-duration'
import { SharePlaylistDialog } from '../components/SharePlaylistDialog'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const PageContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const LoadingContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const NotFoundMessage = styled.div`
  padding: 1.5rem;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const HeaderRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.75rem;
`

const BackLink = styled(Link)`
  color: var(--color-muted-foreground);

  &:hover {
    color: var(--color-foreground);
  }
`

const HeaderInfo = styled.div`
  min-width: 0;
  flex: 1;
`

const PlaylistDescription = styled(ContentText)`
  color: var(--color-muted-foreground);
`

const MetaRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.25rem;
`

const MetaText = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const TotalDuration = styled.span`
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const SmartBadge = styled(Badge)`
  ${textRole('caption', { dense: true })}
`

const ActionRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
`

const SongList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const SortableSongs = styled(SortableContainer)`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const EmptyText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const SongItem = styled.div`
  display: flex;
  align-items: center;
  gap: 0.75rem;
  border-radius: var(--radius-md);
  padding: 0.5rem 0.75rem;
  cursor: pointer;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

const SongPosition = styled.span`
  width: 1.5rem;
  ${textRole('body-sm')}
  text-align: right;
  color: var(--color-muted-foreground);
`

const SongInfo = styled.div`
  min-width: 0;
  flex: 1;
`

const SongTitleLine = styled.p`
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('body-sm')}
  font-weight: 500;
`

const SongTitle = styled(ContentText)`
  font-weight: 500;
`

const SongArtist = styled(ContentText)`
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const UnknownArtist = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const SongDuration = styled.span`
  ${textRole('timecode')}
  color: var(--color-muted-foreground);
`

const EMPTY_SONGS: GetPlaylistShow200DataSongsItem[] = []

/** The order the viewer's moves left, shown until the playlist is read with a change of someone else's. */
interface MovedOrder {
  /** The revision the first move was made from and those the server gave for each stored move. */
  revisions: string[]
  songIds: string[]
}

export function PlaylistDetailPage() {
  const { publicId } = useParams<{ publicId: string }>()

  return <PlaylistDetail key={publicId} publicId={publicId} />
}

function PlaylistDetail({ publicId }: { publicId: string | undefined }) {
  const navigate = useNavigate()
  const { data, isPending, error } = useGetPlaylistShow(
    publicId!,
    { query: { enabled: !!publicId } }
  )
  const playTrack = usePlayerStore((s) => s.playTrack)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const viewerPublicId = useAuthStore((s) => s.user?.publicId)
  const leave = useDeletePlaylistRemoveCollaborator({
    mutation: {
      onSuccess: () => navigate('/music/playlists'),
      onError: (failure: unknown) => {
        toast.error(parseApiError(failure, 'You could not leave the playlist.').message)
      },
    },
  })

  const removeSong = useDeletePlaylistRemoveSong({
    mutation: {
      onError: (failure: unknown) => {
        toast.error(parseApiError(failure, 'The song could not be removed.').message)
      },
    },
  })
  const reorder = usePostPlaylistReorder()
  const [movedOrder, setMovedOrder] = useState<MovedOrder | null>(null)
  /** The order to store next, and whether a call is storing one. */
  const nextOrderRef = useRef<string[] | null>(null)
  const storingRef = useRef(false)

  const denied = isAxiosError(error) && [403, 404].includes(error.response?.status ?? 0)
  const playlist = denied ? undefined : data?.data
  useDocumentTitle(playlist?.name)
  const readSongs = playlist?.songs ?? EMPTY_SONGS
  const moved = movedOrder?.revisions.includes(playlist?.revision ?? '') ? movedOrder : null
  const songs = useMemo(() => {
    if (moved === null) return readSongs
    const byId = new Map(readSongs.map((song) => [song.publicId, song]))
    return moved.songIds.flatMap((id, position) => {
      const song = byId.get(id)
      return song ? [{ ...song, position }] : []
    })
  }, [moved, readSongs])

  const tracks: Track[] = useMemo(() =>
    songs
      .filter((s): s is GetPlaylistShow200DataSongsItem & { publicId: string } => !!s.publicId && s.available === true)
      .map((s) => ({
        publicId: s.publicId,
        available: s.available === true,
        title: s.title ?? 'Unknown',
        artistName: s.artistName ?? undefined,
        albumName: s.albumName ?? undefined,
        albumLanguage: s.albumLanguage ?? undefined,
        albumPublicId: s.albumId ?? undefined,
        duration: s.length ?? undefined,
      })),
    [songs]
  )

  if (isPending) {
    return (
      <LoadingContainer>
        <Skeleton style={{ height: '2rem', width: '12rem' }} />
        <Skeleton style={{ height: '1rem', width: '8rem' }} />
        <Skeleton style={{ height: '2.5rem', width: '6rem' }} />
      </LoadingContainer>
    )
  }

  if (!playlist || !publicId) {
    return <NotFoundMessage>Playlist not found</NotFoundMessage>
  }

  const totalDuration = songs.reduce((sum, s) => sum + (s.length ?? 0), 0)
  const isOwner = viewerPublicId !== undefined && playlist.ownerPublicId === viewerPublicId
  const isCollaborator = viewerPublicId !== undefined && (playlist.collaboratorPublicIds ?? []).includes(viewerPublicId)

  // The songs of a smart playlist follow from its rules.
  const canEditSongs = playlist.isSmart !== true && (isOwner || (isCollaborator && playlist.isCollaborative === true))
  const songIds = songs.flatMap((song) => song.publicId ?? [])

  const handleReorder = async (order: string[]) => {
    let revisions = moved?.revisions ?? (playlist.revision === undefined ? [] : [playlist.revision])
    if (revisions.length === 0 || removeSong.isPending) return
    setMovedOrder({ revisions, songIds: order })
    nextOrderRef.current = order
    // The running call stores this order after its own.
    if (storingRef.current) return
    storingRef.current = true
    try {
      while (nextOrderRef.current !== null) {
        const data = { expectedRevision: revisions[revisions.length - 1], songIds: nextOrderRef.current }
        nextOrderRef.current = null
        const saved = await reorder.mutateAsync({ publicId, data })
        revisions = [...revisions, saved.data?.revision ?? data.expectedRevision]
        setMovedOrder((current) => current && { ...current, revisions })
      }
    } catch (failure: unknown) {
      nextOrderRef.current = null
      setMovedOrder(null)
      if (isCancel(failure)) return
      toast.error(isAxiosError(failure) && failure.response?.status === 409
        ? 'The playlist changed and was read again. Move the song once more.'
        : parseApiError(failure, 'The songs could not be reordered.').message)
    } finally {
      storingRef.current = false
    }
  }

  const handlePlayAll = () => {
    if (tracks.length > 0) playTrack(tracks[0], tracks)
  }

  const handleLeave = () => {
    if (!viewerPublicId) return
    leave.mutate({ publicId, userPublicId: viewerPublicId })
  }

  const rows = songs.map((song, i) => {
    const title = song.title || song.publicId || ''
    const row = (
      <SongItem
        key={song.publicId}
        role="listitem"
        onClick={() => {
          if (song.publicId) setSelectedItem({ type: 'song', publicId: song.publicId })
          const selected = tracks.find((track) => track.publicId === song.publicId)
          if (selected) playTrack(selected, tracks)
        }}
      >
        <SongPosition>{(song.position ?? i) + 1}</SongPosition>
        <SongInfo>
          <SongTitleLine>
            <SongTitle textRole="body-sm" text={title} language={song.albumLanguage} />
            {song.available === false && <span> · Unavailable</span>}
          </SongTitleLine>
          {song.artistName
            ? <SongArtist textRole="caption" text={song.artistName} element="p" />
            : <UnknownArtist>Unknown artist</UnknownArtist>}
        </SongInfo>
        {song.length != null && (
          <SongDuration>
            {formatDuration(song.length)}
          </SongDuration>
        )}
        {canEditSongs && song.publicId && (
          <Button
            variant="ghost"
            size="icon-xs"
            aria-label={`Remove ${title}`}
            disabled={reorder.isPending || removeSong.isPending}
            onClick={(event) => {
              event.stopPropagation()
              removeSong.mutate({ publicId, songId: song.publicId! })
            }}
          >
            <X />
          </Button>
        )}
      </SongItem>
    )
    if (!canEditSongs || !song.publicId) return row
    return (
      <SortableItem key={song.publicId} id={song.publicId} showHandle handleLabel={`Move ${title}`} disabled={removeSong.isPending}>
        {row}
      </SortableItem>
    )
  })

  return (
    <PageContainer>
      <HeaderRow>
        <BackLink to="/music/playlists" aria-label="Back to playlists">
          <ChevronLeft size={20} />
        </BackLink>
        <HeaderInfo>
          <ContentText textRole="title" text={playlist.name ?? ''} element="h1" />
          {playlist.description && (
            <PlaylistDescription textRole="body" text={playlist.description} element="p" />
          )}
          <MetaRow>
            <MetaText>
              {songs.length} {songs.length === 1 ? 'song' : 'songs'}
              {totalDuration > 0 && ' · '}
              {totalDuration > 0 && <TotalDuration>{formatDuration(totalDuration)}</TotalDuration>}
            </MetaText>
            {playlist.isSmart && <SmartBadge variant="secondary">Smart</SmartBadge>}
          </MetaRow>
        </HeaderInfo>
      </HeaderRow>
      <ActionRow>
        {tracks.length > 0 && (
          <Button size="sm" onClick={handlePlayAll}>
            Play all
          </Button>
        )}
        {isOwner && <SharePlaylistDialog playlistPublicId={publicId} />}
        {isCollaborator && (
          <Button variant="outline" size="sm" onClick={handleLeave} disabled={leave.isPending}>
            Leave playlist
          </Button>
        )}
      </ActionRow>
      <SongList role="list" aria-label="Songs">
        {canEditSongs
          ? <SortableSongs items={songIds} onReorder={(order) => handleReorder(order.map(String))}>{rows}</SortableSongs>
          : rows}
      </SongList>
      {songs.length === 0 && (
        <EmptyText>
          {playlist.isSmart ? 'This smart playlist has no matching songs yet.' : 'This playlist has no songs yet.'}
        </EmptyText>
      )}
    </PageContainer>
  )
}
