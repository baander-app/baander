import styled from 'styled-components'
import { useCallback } from 'react'
import { useNavigate } from 'react-router-dom'
import { Play, Shuffle, ExternalLink } from 'lucide-react'
import { useGetAlbumShow, type GetAlbumShow200Data, type SongResource } from '@/shared/api-client/gen/endpoints'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { formatDuration } from '@/shared/utils/format-duration'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { AlbumContextMenu } from '@/features/catalog/components/menus/AlbumContextMenu'
import { textRole } from '@/shared/theme'
import { shuffled } from '@/shared/utils/shuffled'
import { ContentText } from '@/shared/typography'

/** Album song as returned by GET /api/albums/{id}. Extends the generated SongResource
 *  with an optional `duration` alias some payloads use alongside the canonical `length`. */
type AlbumSong = SongResource & { duration?: number | null }
const EMPTY_SONGS: AlbumSong[] = []

const CoverSkeleton = styled(Skeleton)`
  margin-inline: auto;
  height: 10rem;
  width: 10rem;
  border-radius: var(--radius-lg);
`

const TitleSkeleton = styled(Skeleton)`
  height: 1.25rem;
  width: 8rem;
`

const SubtitleSkeleton = styled(Skeleton)`
  height: 1rem;
  width: 6rem;
`

const ActionSkeleton = styled(Skeleton)`
  height: 2rem;
  flex: 1;
`

const TrackSkeleton = styled(Skeleton)`
  height: 2rem;
  width: 100%;
`

const FullWidthButton = styled(Button)`
  width: 100%;
  gap: 0.375rem;
`

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const Header = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  text-align: center;
`

const CoverContainer = styled.div`
  display: flex;
  height: 10rem;
  width: 10rem;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: var(--radius-lg);
  background-color: var(--color-secondary);
`

const CoverImg = styled.img`
  height: 100%;
  width: 100%;
  object-fit: cover;
`

const AlbumTitle = styled(ContentText)`
  color: var(--color-foreground);
  margin: 0;
`

const AlbumArtist = styled(ContentText)`
  color: var(--color-muted-foreground);
  margin: 0;
`

const AlbumMeta = styled.p`
  ${textRole('caption')}
  color: color-mix(in srgb, var(--color-muted-foreground) 70%, transparent);
  margin: 0;
`

const ActionRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const SummarySection = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  ${textRole('body-sm')}
`

const SummaryRow = styled.div`
  display: flex;
  justify-content: space-between;
`

const SummaryLabel = styled.span`
  color: var(--color-muted-foreground);
`

const SummaryValue = styled.span`
  ${textRole('mono-sm')}
  color: var(--color-foreground);
`

const TrackList = styled.ul`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  list-style: none;
  margin: 0;
  padding: 0;
`

const TrackItem = styled.li`
  display: flex;
  cursor: pointer;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.5rem;
  ${textRole('body-sm')}
  transition: background-color 60ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

const TrackIndex = styled.span`
  width: 1.25rem;
  flex-shrink: 0;
  text-align: right;
  ${textRole('caption')}
  font-variant-numeric: tabular-nums;
  color: var(--color-muted-foreground);
`

const TrackName = styled.div`
  min-width: 0;
  flex: 1;
`

const TrackNameText = styled.p`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: color-mix(in srgb, var(--color-foreground) 90%, transparent);
  margin: 0;
`

const TrackDuration = styled.span`
  ${textRole('timecode')}
  color: var(--color-muted-foreground);
`

const ErrorState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 2rem 0;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const LoadingContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const LoadingHeader = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.25rem;
`

const LoadingActions = styled.div`
  display: flex;
  gap: 0.5rem;
  padding: 0 0.5rem;
`

const LoadingTracks = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding-top: 0.5rem;
`

interface AlbumDetailsPanelProps {
  publicId: string
}

function buildTracks(songs: AlbumSong[], albumTitle: string, albumLanguage: string | undefined): Track[] {
  return songs.filter((s) => s.available === true).map((s) => ({
    publicId: String(s.publicId ?? ''),
    available: s.available === true,
    title: String(s.title ?? ''),
    artistName: s.artistName ? String(s.artistName) : undefined,
    albumName: albumTitle,
    albumLanguage,
    duration: typeof s.length === 'number' ? s.length : (typeof s.duration === 'number' ? s.duration : undefined),
  }))
}

export function AlbumDetailsPanel({ publicId }: AlbumDetailsPanelProps) {
  const navigate = useNavigate()
  const { data, isPending: isLoading, refetch } = useGetAlbumShow(publicId, {
    query: { enabled: !!publicId },
  })
  // GetAlbumShow200Data omits artistName (the OA schema is incomplete), but the runtime
  // payload includes it — extend the type so the panel can read it without `any`.
  const album = data?.data as (GetAlbumShow200Data & { artistName?: string }) | undefined
  const playTrack = usePlayerStore((s) => s.playTrack)

  const coverUrl = album?.coverImage?.url ?? null
  const { src: coverSrc } = useImageBlob(coverUrl)

  const songs: AlbumSong[] = (album?.songs as AlbumSong[] | undefined) ?? EMPTY_SONGS
  const totalDuration = songs.reduce(
    (acc: number, s) => acc + (typeof s.length === 'number' ? s.length : (typeof s.duration === 'number' ? s.duration : 0)),
    0,
  )

  const handlePlay = useCallback(() => {
    if (songs.length === 0) return
    const tracks = buildTracks(songs, album?.title ?? '', album?.language ?? undefined)
    if (tracks.length > 0) playTrack(tracks[0], tracks)
  }, [songs, album, playTrack])

  const handleShuffle = useCallback(() => {
    if (songs.length === 0) return
    const tracks = shuffled(buildTracks(songs, album?.title ?? '', album?.language ?? undefined))
    if (tracks.length > 0) playTrack(tracks[0], tracks)
  }, [songs, album, playTrack])

  const handlePlayTrack = useCallback(
    (song: AlbumSong) => {
      if (song.available !== true) return
      const tracks = buildTracks(songs, album?.title ?? '', album?.language ?? undefined)
      const track: Track = {
        publicId: String(song.publicId ?? ''),
        available: song.available,
        title: String(song.title ?? ''),
        artistName: song.artistName ? String(song.artistName) : undefined,
        albumName: album?.title,
        albumLanguage: album?.language ?? undefined,
        duration: typeof song.length === 'number' ? song.length : (typeof song.duration === 'number' ? song.duration : undefined),
      }
      playTrack(track, tracks)
    },
    [songs, album, playTrack],
  )

  const handleOpen = useCallback(() => {
    navigate(`/albums/${publicId}`)
  }, [publicId, navigate])

  if (isLoading) {
    return (
      <LoadingContainer>
        <CoverSkeleton />
        <LoadingHeader>
          <TitleSkeleton />
          <SubtitleSkeleton />
        </LoadingHeader>
        <LoadingActions>
          <ActionSkeleton />
          <ActionSkeleton />
        </LoadingActions>
        <LoadingTracks>
          {Array.from({ length: 6 }).map((_, i) => (
            <TrackSkeleton key={i} />
          ))}
        </LoadingTracks>
      </LoadingContainer>
    )
  }

  if (!album) {
    return (
      <ErrorState>
        <ErrorText>Failed to load album</ErrorText>
        <Button variant="ghost" size="sm" onClick={() => refetch()}>Retry</Button>
      </ErrorState>
    )
  }

  return (
    <AlbumContextMenu album={{ publicId, title: album?.title ?? '', artistName: album?.artistName }}>
      <Container>
      {/* Album header */}
      <Header>
        <CoverContainer>
          {coverSrc ? (
            <CoverImg src={coverSrc} alt={album.title} loading="lazy" />
          ) : (
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" style={{ color: 'color-mix(in srgb, var(--color-muted-foreground) 20%, transparent)' }}>
              <circle cx="12" cy="12" r="10" />
              <circle cx="12" cy="12" r="3" />
            </svg>
          )}
        </CoverContainer>
        <div>
          <AlbumTitle element="h3" textRole="subtitle" text={album.title ?? ''} language={album.language} />
          {album.artistName && <AlbumArtist element="p" textRole="body" text={album.artistName} />}
          {(album.year || album.label) && (
            <AlbumMeta>
              {album.year}
              {album.year && album.label ? ' · ' : null}
              {album.label && <ContentText textRole="caption" text={album.label} />}
            </AlbumMeta>
          )}
        </div>
        {songs.length > 0 && (
          <ActionRow>
            <Button size="sm" onClick={handlePlay} disabled={!songs.some((song) => song.available === true)}>
              <Play size={14} fill="currentColor" />
              Play
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={handleShuffle}
              disabled={!songs.some((song) => song.available === true)}
              aria-label="Shuffle"
            >
              <Shuffle size={14} />
            </Button>
          </ActionRow>
        )}
      </Header>

      {/* Summary metadata */}
      {songs.length > 0 && (
        <SummarySection>
          <SummaryRow>
            <SummaryLabel>Tracks</SummaryLabel>
            <SummaryValue>{songs.length}</SummaryValue>
          </SummaryRow>
          {totalDuration > 0 && (
            <SummaryRow>
              <SummaryLabel>Duration</SummaryLabel>
              <SummaryValue>{formatDuration(totalDuration)}</SummaryValue>
            </SummaryRow>
          )}
        </SummarySection>
      )}

      {/* Tracklist */}
      {songs.length > 0 && (
        <TrackList>
          {songs.map((song, index) => (
            <TrackItem
              key={song.publicId ?? index}
              onDoubleClick={() => handlePlayTrack(song)}
            >
              <TrackIndex>{index + 1}</TrackIndex>
              <TrackName>
                <TrackNameText>
                  {song.title
                    ? <ContentText textRole="body-sm" text={song.title} language={song.albumLanguage ?? album.language} />
                    : 'Unknown'}
                  {song.available === false && <span> · Unavailable</span>}
                </TrackNameText>
              </TrackName>
              <TrackDuration>
                {typeof (song.length ?? song.duration) === 'number' ? formatDuration((song.length ?? song.duration) as number) : '\u2014'}
              </TrackDuration>
            </TrackItem>
          ))}
        </TrackList>
      )}

      {/* Open button */}
      <FullWidthButton variant="outline" size="sm" onClick={handleOpen}>
        <ExternalLink size={12} />
        Open
      </FullWidthButton>
    </Container>
    </AlbumContextMenu>
  )
}
