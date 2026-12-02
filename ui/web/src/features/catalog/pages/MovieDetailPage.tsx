import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ChevronDown } from 'lucide-react'
import styled from 'styled-components'
import {
  useGetMovieShow,
  type MovieResource,
  type VideoVersionResourceSource,
} from '@/shared/api-client/gen/endpoints'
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
import { useDiscMenuSession } from '../hooks/use-disc-menu-session'
import { useDiscTitlePlayback } from '../hooks/use-disc-title-playback'
import { useVideoDetailPlayback } from '../components/use-video-detail-playback'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { requestPlayback } from '@/features/session/services/playback-execution'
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

/** An open disc menu session of this page and whether its menu is on screen; it stays open while a title it started plays. */
interface DiscMenuSessionState {
  videoPublicId: string
  visible: boolean
}

/** Shown in the player of a disc title whose menu session failed, in place of its disc controls. */
const DISC_MENU_GONE = 'The disc menu stopped working. Close the player, then open the disc menu again.'

/** Why this server cannot play a version, shown in place of its Play button. */
function unplayableReason(source: VideoVersionResourceSource): string | undefined {
  if (source.playable) return undefined

  return source.unavailableReason === 'disc_title_requires_encoding'
    ? 'This disc needs a server that encodes video.'
    : 'This version cannot play on this server.'
}

function MovieDetail({ data, publicId }: { data: MovieResource; publicId: string }) {
  const [selectedVersionId, setSelectedVersionId] = useState<string>()
  const [discMenu, setDiscMenu] = useState<DiscMenuSessionState | null>(null)
  const [discTitle, setDiscTitle] = useState<DiscMenuTitle | null>(null)
  /** Where the viewer last left the disc's title for its menu. */
  const [discTitleSeconds, setDiscTitleSeconds] = useState<number | null>(null)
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
  const unplayable = video ? unplayableReason(video.source) : undefined

  function play() {
    if (!video || unplayable) return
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

  const disc = useDiscMenuSession(discMenu?.videoPublicId ?? null, {
    onTitle: title => {
      const playing = discMenu !== null && !discMenu.visible && playback.active?.videoId === title.videoPublicId
      setDiscMenu(current => current && { ...current, visible: false })
      setDiscTitle(title)
      setDiscTitleSeconds(null)
      // A jump within the playing title, such as from a pop-up menu, moves the player there.
      if (playing) {
        requestPlayback({ action: 'seek', position: title.startSeconds }).catch(useVideoPresentation.getState().reportError)
      } else {
        playDiscTitle(title)
      }
    },
    onMenu: () => {
      setDiscMenu(current => current && { ...current, visible: true })
      playback.close()
    },
  })
  const discTitleShown = discMenu !== null && !discMenu.visible
  const playingDiscTitle = discTitleShown && !disc.view.failure && disc.view.session?.status === 'content'
    ? discTitle
    : null
  const discSource = data.videos.find(item => item.publicId === discMenu?.videoPublicId)?.source
  const popup = disc.view.session?.overlay?.popup === true
    && disc.view.highlight?.overlay.revision === disc.view.session.overlay.revision
    ? disc.view.highlight
    : null

  useDiscTitlePlayback(playingDiscTitle, disc.controls.titleEnded)

  function endDiscMenu() {
    setDiscMenu(null)
    setDiscTitle(null)
    setDiscTitleSeconds(null)
  }

  /** Takes the viewer from the playing disc title back to the disc's menu at the current position. */
  function returnToDiscMenu(position: number): boolean {
    if (!disc.controls.returnToMenu(position)) return false
    setDiscTitleSeconds(position)
    setDiscMenu(current => current && { ...current, visible: true })
    return true
  }

  function closePlayer() {
    playback.close()
    // Leaving a disc title's playback other than for its menu ends the disc session.
    setDiscMenu(current => (current?.visible ? current : null))
  }

  const menu = useMovieItemActions({ movie: data, inDetail: true, onPlay: unplayable ? undefined : play })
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
            unplayable={unplayable}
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
              <Button
                variant="outline"
                size="lg"
                onClick={() => setDiscMenu({ videoPublicId: video.publicId, visible: true })}
              >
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
      <ActiveVideoOverlay
        active={playback.active}
        onClose={closePlayer}
        onDiscMenu={playingDiscTitle ? returnToDiscMenu : undefined}
        discNotice={discTitleShown && disc.view.failure ? DISC_MENU_GONE : undefined}
        discPopup={playingDiscTitle && discSource?.format === 'bluray' ? {
          image: popup?.blob ?? null,
          toggle: disc.controls.togglePopup,
          key: disc.controls.key,
        } : undefined}
      />
      <DiscMenuOverlay
        open={discMenu?.visible ?? false}
        title={data.title}
        view={disc.view}
        controls={disc.controls}
        onClose={endDiscMenu}
        onPlayFeature={play}
        titleSeconds={discTitleSeconds ?? undefined}
      />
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
