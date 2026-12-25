import { Button } from '@/shared/components/ui/button'
import { useMemo } from 'react'
import styled from 'styled-components'
import { useGetAlbumIndex, useGetActivityHistory } from '@/shared/api-client/gen/endpoints'
import { usePlaylistIndex } from '@/features/playlist/hooks/use-playlist-index'
import { useForYouViewModel } from '@/features/catalog/hooks/use-for-you-view-model'
import { useStarredStations } from '@/features/catalog/hooks/use-starred-stations'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { usePlayAlbum } from '../hooks/use-play-album'
import { ForYouCard } from '../components/ForYouCard'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { DashboardSection } from '@/shared/components/dashboard-section'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { asAlbumsFromItems, asRecentItems, type RecentItem } from '@/features/catalog/utils/api-adapters'
import type { AlbumSummary } from '@/features/catalog/types'
import type { RadioStation } from '@/features/radio/api/radio-api'
import { useRadioPlayback } from '@/features/radio/hooks/use-radio-playback'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { Radio } from 'lucide-react'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

// ── Shared card styles ──────────────────────────────────

const CoverCard = styled(Button).attrs({ variant: 'ghost' })`
  height: auto;
  display: block;
  &:hover, &:active { background-color: var(--color-card); transform: none; }
  width: 9rem;
  flex-shrink: 0;
  overflow: hidden;
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  text-align: left;
  transition: opacity 60ms ease-out, transform 60ms ease-out;
  border: none;
  cursor: pointer;
  padding: 0;

`

const CoverImageArea = styled.div`
  aspect-ratio: 1;
  background-color: var(--color-secondary);

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
`

const PlaceholderIcon = styled.div`
  display: flex;
  width: 100%;
  height: 100%;
  align-items: center;
  justify-content: center;
  color: color-mix(in srgb, var(--color-muted-foreground) 20%, transparent);
`

const CardInfo = styled.div`
  padding: 0.375rem;
`

const CardTitle = styled(ContentText)`
  display: block;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
  color: var(--color-foreground);
`

const CardTitleRow = styled.span`
  display: flex;
  min-width: 0;
`

const UnavailableNote = styled.span`
  flex-shrink: 0;
  white-space: pre;
  ${textRole('body-sm')}
  font-weight: 500;
  color: var(--color-foreground);
`

const CardSubtitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const CardSubtitleLine = styled.span`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const CoverCardWithRing = styled(CoverCard)<{ $active: boolean }>`
  ${({ $active }) =>
    $active &&
    `
    outline: 1px solid var(--color-ring);
  `}
`

// ── Playlist card styles ────────────────────────────────

const PlaylistCardButton = styled(Button).attrs({ variant: 'ghost' })`
  height: auto;
  &:hover, &:active { background-color: var(--color-card); transform: none; }
  display: flex;
  width: 10rem;
  flex-shrink: 0;
  align-items: center;
  gap: 0.75rem;
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 0.75rem;
  text-align: left;
  transition: opacity 60ms ease-out, transform 60ms ease-out;
  border: none;
  cursor: pointer;

`

const PlaylistIconBox = styled.div`
  display: flex;
  height: 2.5rem;
  width: 2.5rem;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  color: color-mix(in srgb, var(--color-muted-foreground) 40%, transparent);
`

const PlaylistInfo = styled.div`
  min-width: 0;
`

const PlaylistTitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
  color: var(--color-foreground);
`

const PlaylistSub = styled.span`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

// ── Page layout ─────────────────────────────────────────

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const PageHeader = styled.div`
  padding: 1rem 1.5rem;
`

const PageTitle = styled.h1`
  ${textRole('title-lg')}
`

const ContentArea = styled.div`
  flex: 1;
  overflow-y: auto;
  padding: 0 1.5rem 1.5rem;
`

const SectionsContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 2rem;
`

// ── Skeleton ────────────────────────────────────────────

const SkeletonRow = styled.div`
  display: flex;
  gap: 0.75rem;
`

const SkeletonCard = styled.div`
  width: 9rem;
  flex-shrink: 0;
`

// ── Empty state ─────────────────────────────────────────

const EmptyContainer = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
  padding: 5rem 0;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
`

const EmptyText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const EmptySubText = styled.p`
  ${textRole('caption')}
  color: color-mix(in srgb, var(--color-muted-foreground) 70%, transparent);
`

// ── Album Card ───────────────────────────────────────────

function AlbumCard({ album }: { album: AlbumSummary }) {
  const { src } = useImageBlob(album.coverImage?.url ?? null)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const artistName = album.artists.length > 0 ? album.artists[0].name : undefined

  return (
    <CoverCard
      type="button"
      onClick={() => setSelectedItem({ type: 'album', publicId: album.publicId })}
    >
      <CoverImageArea>
        {src ? (
          <img src={src} alt={album.title} loading="lazy" />
        ) : (
          <PlaceholderIcon>
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
              <circle cx="12" cy="12" r="10" />
              <circle cx="12" cy="12" r="3" />
            </svg>
          </PlaceholderIcon>
        )}
      </CoverImageArea>
      <CardInfo>
        <CardTitle textRole="body-sm" text={album.title} language={album.language} />
        {artistName && <CardSubtitle textRole="caption" text={artistName} />}
      </CardInfo>
    </CoverCard>
  )
}

// ── Recently Played Card ─────────────────────────────────

function RecentlyPlayedCard({ item }: { item: RecentItem }) {
  const { src } = useImageBlob(item.coverImage?.url ?? null)
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)
  const playTrack = usePlayerStore((s) => s.playTrack)
  const { playAlbum } = usePlayAlbum()

  const handleClick = () => {
    if (item.albumPublicId) {
      setSelectedItem({ type: 'album', publicId: item.albumPublicId })
    }
  }

  const handleDoubleClick = () => {
    if (item.songPublicId && item.songTitle) {
      playTrack({
        publicId: item.songPublicId,
        available: item.songAvailable,
        title: item.songTitle,
        artistName: item.artistName ?? undefined,
        albumPublicId: item.albumPublicId ?? undefined,
      })
    } else if (item.albumPublicId && item.albumTitle) {
      playAlbum(item.albumPublicId, item.albumTitle)
    }
  }

  return (
    <CoverCard type="button" onClick={handleClick} onDoubleClick={handleDoubleClick}>
      <CoverImageArea>
        {src ? (
          <img src={src} alt={item.albumTitle ?? ''} loading="lazy" />
        ) : (
          <PlaceholderIcon>
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
              <circle cx="12" cy="12" r="10" />
              <circle cx="12" cy="12" r="3" />
            </svg>
          </PlaceholderIcon>
        )}
      </CoverImageArea>
      <CardInfo>
        <CardTitleRow>
          <CardTitle textRole="body-sm" text={item.songTitle ?? 'Unknown'} />
          {item.songAvailable === false && <UnavailableNote> · Unavailable</UnavailableNote>}
        </CardTitleRow>
        {item.artistName && <CardSubtitle textRole="caption" text={item.artistName} />}
      </CardInfo>
    </CoverCard>
  )
}

// ── Playlist Card ────────────────────────────────────────

interface PlaylistItem {
  publicId: string
  name: string
  isSmart?: boolean
  songCount?: number
}

function PlaylistCard({ playlist }: { playlist: PlaylistItem }) {
  const setSelectedItem = useContextPanelStore((s) => s.setSelectedItem)

  return (
    <PlaylistCardButton
      type="button"
      onClick={() => setSelectedItem({ type: 'playlist', publicId: playlist.publicId })}
    >
      <PlaylistIconBox>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
          <path d="M9 18V5l12-2v13" />
          <circle cx="6" cy="18" r="3" />
          <circle cx="18" cy="16" r="3" />
        </svg>
      </PlaylistIconBox>
      <PlaylistInfo>
        <PlaylistTitle textRole="body-sm" text={playlist.name} />
        <PlaylistSub>
          {playlist.isSmart ? 'Smart' : `${playlist.songCount ?? 0} tracks`}
        </PlaylistSub>
      </PlaylistInfo>
    </PlaylistCardButton>
  )
}

// ── Radio Station Card ───────────────────────────────────

function RadioStationCard({ station }: { station: RadioStation }) {
  const { start } = useRadioPlayback()
  const activeStation = useRadioStore((s) => s.activeStation)
  const isPlaying = useRadioStore((s) => s.isPlaying)
  const isActive = activeStation?.publicId === station.publicId

  return (
    <CoverCardWithRing
      type="button"
      onClick={() => start(station)}
      $active={isActive && isPlaying}
    >
      <CoverImageArea>
        {station.logo ? (
          <img src={station.logo} alt="" loading="lazy" />
        ) : (
          <PlaceholderIcon>
            <Radio size="24" />
          </PlaceholderIcon>
        )}
      </CoverImageArea>
      <CardInfo>
        <CardTitle textRole="body-sm" text={station.name} />
        <CardSubtitleLine>
          {station.country}
          {station.genres.length > 0 && (
            <>
              <span>{' · '}</span>
              <ContentText textRole="caption" text={station.genres[0]} />
            </>
          )}
        </CardSubtitleLine>
      </CardInfo>
    </CoverCardWithRing>
  )
}

// ── Skeleton ─────────────────────────────────────────────

function SectionSkeleton() {
  return (
    <div>
      <Skeleton style={{ marginBottom: '0.75rem', height: '1rem', width: '8rem' }} />
      <SkeletonRow>
        {Array.from({ length: 8 }).map((_, i) => (
          <SkeletonCard key={i}>
            <Skeleton style={{ aspectRatio: '1', borderRadius: '0.5rem' }} />
            <Skeleton style={{ marginTop: '0.375rem', height: '0.75rem', width: '7rem' }} />
          </SkeletonCard>
        ))}
      </SkeletonRow>
    </div>
  )
}

// ── Home Page ────────────────────────────────────────────

function albumsOf(answer: unknown): AlbumSummary[] {
  const response = answer as Record<string, unknown> | undefined
  return asAlbumsFromItems(Array.isArray(response?.data) ? response.data : [])
}

export function HomePage() {
  const albumIndex = useGetAlbumIndex({ page: 1, limit: 16 })
  const addedIndex = useGetAlbumIndex({ page: 1, limit: 8, sort: 'added', order: 'desc' })
  const activity = useGetActivityHistory({ limit: 10 })
  const playlistIndex = usePlaylistIndex()
  const { data: albumData, isPending: albumsLoading } = albumIndex
  const { data: addedData, isPending: addedLoading } = addedIndex
  const { data: activityData, isPending: activityLoading } = activity
  const { data: playlistData, isPending: playlistsLoading } = playlistIndex
  const failed = [albumIndex, addedIndex, activity, playlistIndex].filter((query) => query.isLoadingError)

  const allAlbums = useMemo(() => albumsOf(albumData), [albumData])
  const recentlyAdded = useMemo(() => albumsOf(addedData), [addedData])

  const recentlyPlayed = useMemo(() => asRecentItems(activityData), [activityData])

  const playlists: PlaylistItem[] = playlistData?.data ?? []

  // Radio stations: starred stations via React Query
  const { data: radioStations = [], isPending: radioLoading } = useStarredStations()
  const { songs: forYouSongs, isLoading: forYouLoading } = useForYouViewModel(12)

  const isLoading = albumsLoading || addedLoading || activityLoading || playlistsLoading || radioLoading || forYouLoading
  const hasContent = recentlyAdded.length > 0 || recentlyPlayed.length > 0 || playlists.length > 0 || radioStations.length > 0 || forYouSongs.length > 0

  return (
    <PageContainer>
      <PageHeader>
        <PageTitle>Home</PageTitle>
      </PageHeader>

      <ContentArea>
        {isLoading ? (
          <SectionsContainer>
            <SectionSkeleton />
            <SectionSkeleton />
            <SectionSkeleton />
          </SectionsContainer>
        ) : !hasContent && failed.length > 0 ? (
          <EmptyContainer role="alert">
            <ErrorText>Failed to load your library</ErrorText>
            <Button variant="ghost" size="sm" onClick={() => failed.forEach((query) => query.refetch())}>
              Retry
            </Button>
          </EmptyContainer>
        ) : !hasContent ? (
          <EmptyHomeState />
        ) : (
          <SectionsContainer>
            {/* Radio Stations */}
            {radioStations.length > 0 && (
              <DashboardSection title="Radio Stations">
                <HorizontalScrollRow>
                  {radioStations.map((station) => (
                    <RadioStationCard key={station.publicId} station={station} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}

            {/* For You */}
            {forYouSongs.length > 0 && (
              <DashboardSection title="For You">
                <HorizontalScrollRow>
                  {forYouSongs.map((song) => (
                    <ForYouCard key={song.publicId} song={song} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}

            {/* Recently Played */}
            {recentlyPlayed.length > 0 && (
              <DashboardSection title="Recently Played">
                <HorizontalScrollRow>
                  {recentlyPlayed.map((item, i) => (
                    <RecentlyPlayedCard key={`recent-${item.albumPublicId ?? i}-${item.songPublicId ?? i}`} item={item} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}

            {/* Recently Added */}
            {recentlyAdded.length > 0 && (
              <DashboardSection title="Recently Added">
                <HorizontalScrollRow>
                  {recentlyAdded.map((album) => (
                    <AlbumCard key={album.publicId} album={album} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}

            {/* Playlists */}
            {playlists.length > 0 && (
              <DashboardSection title="Playlists">
                <HorizontalScrollRow>
                  {playlists.map((playlist) => (
                    <PlaylistCard key={playlist.publicId} playlist={playlist} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}

            {/* All Albums */}
            {allAlbums.length > 0 && (
              <DashboardSection title="Albums">
                <HorizontalScrollRow>
                  {allAlbums.map((album) => (
                    <AlbumCard key={album.publicId} album={album} />
                  ))}
                </HorizontalScrollRow>
              </DashboardSection>
            )}
          </SectionsContainer>
        )}
      </ContentArea>
    </PageContainer>
  )
}

function EmptyHomeState() {
  return (
    <EmptyContainer>
      <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" style={{ color: 'color-mix(in srgb, var(--color-muted-foreground) 30%, transparent)' }}>
        <path d="M3 9l9-7 9 7v11" />
        <path d="M9 21V9" />
        <circle cx="18" cy="6" r="3" />
        <circle cx="6" cy="18" r="3" />
        <circle cx="18" cy="18" r="3" />
      </svg>
      <EmptyText>Your library is empty</EmptyText>
      <EmptySubText>Add your music library to get started</EmptySubText>
    </EmptyContainer>
  )
}
