import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ChevronDown } from 'lucide-react'
import styled from 'styled-components'
import { useGetMovieShow, type MovieResource } from '@/shared/api-client/gen/endpoints'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { ProgressBar } from '@/shared/components/progress-bar'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { asMovieFromData } from '../utils/api-adapters'
import { MovieHeader } from '../components/MovieHeader'
import { MovieMetadata } from '../components/MovieMetadata'
import { ActiveVideoOverlay } from '../components/ActiveVideoOverlay'
import { WorkPeople } from '../components/WorkPeople'
import { ExtrasRow } from '../components/ExtrasRow'
import { MetadataAttribution } from '../components/MetadataAttribution'
import { VideoActionMenu } from '../components/VideoActionMenu'
import { DiscMenuOverlay } from '../components/DiscMenuOverlay'
import type { DiscMenuTitle } from '../api/disc-menu-api'
import { useVideoDetailPlayback } from '../components/use-video-detail-playback'
import { useMovieItemActions } from '@/features/movies/hooks/use-movie-item-actions'

const CenterMessage = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-xl) 0;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
`

const LoadingContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-lg);
  padding: var(--space-lg);
`

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
  overflow-y: auto;
`

const HeaderActions = styled(VideoActionMenu)`
  align-items: flex-end;
  padding-inline-end: var(--space-lg);

  > :first-child {
    flex: 1;
    min-width: 0;
  }
`

const DetailSection = styled.div`
  display: grid;
  gap: var(--space-lg);
  padding: 0 var(--space-lg) var(--space-lg);
`

const DiscoveryLinks = styled.nav`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
  ${textRole('body-sm')}

  a {
    color: var(--color-foreground);
  }
`

const Watched = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

function MovieDetail({ data, publicId }: { data: MovieResource; publicId: string }) {
  const [selectedVersionId, setSelectedVersionId] = useState<string>()
  const [discMenuOpen, setDiscMenuOpen] = useState(false)
  const playback = useVideoDetailPlayback()
  const poster = useImageBlob(data.posterUrl?.startsWith('/api/') ? data.posterUrl : null)
  const backdrop = useImageBlob(data.backdropUrl?.startsWith('/api/') ? data.backdropUrl : null)
  const movie = asMovieFromData({ data })

  const versions = data.videos.map((version, index) => {
    const name = `Version ${index + 1}`
    const { width, height, source } = version
    const disc = source.kind === 'disc' ? (source.format === 'bluray' ? 'Blu-ray' : 'DVD') : null

    return {
      ...version,
      label: disc ? `${name} · ${disc}` : width && height ? `${name} · ${width} × ${height}` : name,
    }
  })
  const video = versions.find(item => item.publicId === selectedVersionId)
    ?? versions.find(item => item.publicId === data.defaultVideoPublicId)

  function play() {
    if (!video) return
    playback.play({
      titleKind: 'movie',
      titleId: publicId,
      videoId: video.publicId,
      startSeconds: video.positionSeconds ?? 0,
      title: data.title,
      duration: video.duration,
    })
  }

  function playDiscTitle(title: DiscMenuTitle) {
    playback.play({
      titleKind: 'movie',
      titleId: publicId,
      videoId: title.videoPublicId,
      startSeconds: title.startSeconds,
      title: data.title,
      duration: data.videos.find(item => item.publicId === title.videoPublicId)?.duration ?? null,
    })
  }

  const menu = useMovieItemActions({ movie: data, inDetail: true, onPlay: play })
  const isWatched = menu.watched.pending?.data.watched ?? data.watched

  if (!movie) return null

  return (
    <>
      <PageContainer>
        <HeaderActions label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen}>
          <MovieHeader
            movie={{
              ...movie,
              posterUrl: data.posterUrl?.startsWith('/api/') ? poster.src : movie.posterUrl,
              backdropUrl: data.backdropUrl?.startsWith('/api/') ? backdrop.src : movie.backdropUrl,
            }}
            onPlay={play}
            versionControl={<>{versions.length > 1 ? (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button
                    variant="outline"
                    size="lg"
                    aria-label="Movie version"
                    aria-description={video?.label}
                  >
                    {video?.label ?? 'Choose version'}
                    <ChevronDown size={16} aria-hidden />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                  <DropdownMenuRadioGroup value={video?.publicId ?? ''} onValueChange={setSelectedVersionId}>
                    {versions.map(version => (
                      <DropdownMenuRadioItem key={version.publicId} value={version.publicId}>
                        {version.label}
                      </DropdownMenuRadioItem>
                    ))}
                  </DropdownMenuRadioGroup>
                </DropdownMenuContent>
              </DropdownMenu>
            ) : null}
            {video?.source.menu ? (
              <Button variant="outline" size="lg" onClick={() => setDiscMenuOpen(true)}>
                Disc menu
              </Button>
            ) : null}
            </>}
          />
        </HeaderActions>
        <DetailSection>
          {playback.error ? <ErrorText role="alert">{playback.error}</ErrorText> : null}
          {isWatched ? <Watched>Watched</Watched> : data.progress ? <ProgressBar value={data.progress * 100} label="Progress" /> : null}
          <MetadataAttribution provider={data.metadataSource} />
          {(data.tmdbCollectionId != null || data.genres?.some(genre => genre.slug)) && (
            <DiscoveryLinks aria-label="Explore this movie">
              {data.tmdbCollectionId != null && (
                <Link to={`/movies/franchises/${data.tmdbCollectionId}`}>{data.collectionName || 'View franchise'}</Link>
              )}
              {data.genres?.map(genre => (
                typeof genre.slug === 'string' && typeof genre.name === 'string' ? (
                  <Link key={genre.slug} to={`/movies/browse?genre=${encodeURIComponent(genre.slug)}`}>
                    {genre.name}
                  </Link>
                ) : null
              ))}
            </DiscoveryLinks>
          )}
          <ExtrasRow extras={data.extras ?? []} onPlay={playback.play} />
        </DetailSection>
        <MovieMetadata movie={movie} />
        <WorkPeople kind="movie" publicId={publicId} />
      </PageContainer>
      <ActiveVideoOverlay active={playback.active} onClose={playback.close} />
      {video?.source.menu ? (
        <DiscMenuOverlay
          open={discMenuOpen}
          videoPublicId={video.publicId}
          title={data.title}
          onClose={() => setDiscMenuOpen(false)}
          onTitle={playDiscTitle}
          onPlayFeature={play}
        />
      ) : null}
    </>
  )
}

export function MovieDetailPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  const { data, isLoading, isError, refetch } = useGetMovieShow(publicId)

  if (isError) {
    return (
      <CenterMessage>
        <ErrorText role="alert">Failed to load movie</ErrorText>
        <Button variant="ghost" size="sm" onClick={() => refetch()}>
          Retry
        </Button>
      </CenterMessage>
    )
  }

  if (isLoading || !data?.data) {
    return (
      <LoadingContainer role="status" aria-label="Loading movie">
        <Skeleton style={{ height: '16rem', width: '100%' }} />
        <Skeleton style={{ height: '2rem', width: 'min(100%, 16rem)' }} />
        <Skeleton style={{ height: '1rem', width: 'min(100%, 12rem)' }} />
      </LoadingContainer>
    )
  }

  return <MovieDetail key={publicId} data={data.data} publicId={publicId} />
}
