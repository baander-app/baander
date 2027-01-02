import { useEffect, useEffectEvent, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ChevronDown } from 'lucide-react'
import styled from 'styled-components'
import {
  useGetMovieShow,
  type MovieResource,
  type VideoVersionResource,
  type VideoVersionResourceSource,
} from '@/shared/api-client/gen/endpoints'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { ProgressBar } from '@/shared/components/progress-bar'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole } from '@/shared/theme'
import { asMovieFromData } from '../utils/api-adapters'
import { MovieHeader } from '../components/MovieHeader'
import { MovieMetadata } from '../components/MovieMetadata'
import { ActiveVideoOverlay } from '../components/ActiveVideoOverlay'
import { WorkPeople } from '../components/WorkPeople'
import { ExtrasRow } from '../components/ExtrasRow'
import { MetadataAttribution } from '../components/MetadataAttribution'
import { VideoContextActions, VideoMoreActions } from '../components/VideoActionMenu'
import { DiscMenuOverlay } from '../components/DiscMenuOverlay'
import type { DiscMenuTitle } from '../api/disc-menu-api'
import { useDiscMenuSession } from '../hooks/use-disc-menu-session'
import { useDiscTitlePlayback } from '../hooks/use-disc-title-playback'
import { DISC_MENU_PARKED_MS } from '../services/disc-menu-session'
import { useVideoDetailPlayback, type DetailPlaybackOptions } from '../components/use-video-detail-playback'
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
  position: relative;
  overflow-y: auto;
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

/** Disc names are file names, often long and without spaces. */
const DiscMenuList = styled(DropdownMenuContent)`
  width: max-content;
  max-width: min(24rem, calc(100vw - 1rem));
  overflow-wrap: anywhere;
`

const Watched = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

/**
 * An open disc menu session of this page and what it shows: its menu, a title it started in the
 * player, or nothing while it is parked after the viewer closed that title's player.
 */
interface DiscMenuSessionState extends DiscMenuChoice {
  /** Counts this page's opens of a disc menu, so opening the same disc again starts a new session. */
  opening: number
  stage: 'menu' | 'title' | 'parked'
}

interface DiscMenuChoice {
  /** A video of the disc, which names the disc to the server. */
  videoPublicId: string
  name: string | null
  format: VideoVersionResourceSource['format']
}

/**
 * The discs whose menus a version offers: its own, then those of the movie's discs that add only
 * extras. A disc of another version is that version's to offer.
 */
function discMenuChoices(movie: MovieResource, video: VideoVersionResource | undefined): DiscMenuChoice[] {
  const choices: DiscMenuChoice[] = []
  if (video?.source.menu && video.source.playable) {
    choices.push({ videoPublicId: video.publicId, name: video.source.name, format: video.source.format })
  }
  const listed = new Set(movie.videos.map(version => version.source.name))
  for (const { disc, videoPublicId } of movie.extras ?? []) {
    if (!disc || listed.has(disc.name)) continue
    listed.add(disc.name)
    choices.push({ videoPublicId, name: disc.name, format: disc.format })
  }

  return choices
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
  /** Where this tab's player last showed the disc's title; it outlives the player's stop. */
  const titlePosition = useRef<number | null>(null)
  const playback = useVideoDetailPlayback()
  const poster = useImageBlob(data.posterUrl?.startsWith('/api/') ? data.posterUrl : null)
  const backdrop = useImageBlob(data.backdropUrl?.startsWith('/api/') ? data.backdropUrl : null)
  const movie = asMovieFromData({ data })
  useDocumentTitle(data.title)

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
  const discMenus = discMenuChoices(data, video)

  function play() {
    if (!video || unplayable) return
    leaveDisc()
    playback.play({
      titleKind: 'movie',
      titleId: publicId,
      videoId: video.publicId,
      startSeconds: video.positionSeconds ?? 0,
      title: data.title,
      duration: video.duration,
      artwork: data.backdropUrl,
    })
  }

  function playExtra(options: DetailPlaybackOptions) {
    leaveDisc()
    playback.play({ ...options, artwork: data.backdropUrl })
  }

  function playDiscTitle(title: DiscMenuTitle) {
    // A title the movie lists as an extra records its progress on that extra.
    const extra = data.extras?.find(item => item.videoPublicId === title.videoPublicId)
    playback.play({
      titleKind: extra ? 'extra' : 'movie',
      titleId: extra?.placementPublicId ?? publicId,
      videoId: title.videoPublicId,
      startSeconds: title.startSeconds,
      exactStart: true,
      title: data.title,
      duration: extra?.duration
        ?? data.videos.find(item => item.publicId === title.videoPublicId)?.duration
        ?? null,
      artwork: data.backdropUrl,
    })
  }

  const disc = useDiscMenuSession(discMenu?.videoPublicId ?? null, {
    onTitle: title => {
      setDiscTitle(title)
      setDiscTitleSeconds(null)
      titlePosition.current = null
      // A parked session follows the disc out of sight; Disc menu shows where it went.
      if (discMenu?.stage === 'parked') return
      const playing = discMenu?.stage === 'title' && playback.active?.videoId === title.videoPublicId
      setDiscMenu(current => current && { ...current, stage: 'title' })
      // A jump within the playing title, such as from a pop-up menu, moves the player there.
      if (playing) {
        requestPlayback({ action: 'seek', position: title.startSeconds }).catch(useVideoPresentation.getState().reportError)
      } else {
        playDiscTitle(title)
      }
    },
    onMenu: () => {
      // A menu holds a video slot, which a parked session out of sight should not.
      if (discMenu?.stage === 'parked') {
        endDiscMenu()
        return
      }

      setDiscMenu(current => current && { ...current, stage: 'menu' })
      playback.close()
    },
  }, discMenu?.opening)
  const discTitleShown = discMenu?.stage === 'title'
  const playingDiscTitle = discTitleShown && !disc.view.failure && disc.view.session?.status === 'content'
    ? discTitle
    : null
  const followedVideo = playingDiscTitle?.videoPublicId ?? null
  const parkedOpening = discMenu?.stage === 'parked' ? discMenu.opening : null
  const popup = disc.view.session?.overlay?.popup === true
    && disc.view.highlight?.overlay.revision === disc.view.session.overlay.revision
    ? disc.view.highlight
    : null

  useDiscTitlePlayback(playingDiscTitle, disc.controls.titleEnded)

  useEffect(() => {
    if (followedVideo === null) return
    // The runtime clears the presented video when a stop settles, before the closed player reaches
    // this page, so the position is kept from the title's own states as they arrive.
    return useVideoPresentation.subscribe(({ videoId, currentTime, pendingSeekPosition }) => {
      if (videoId === followedVideo) titlePosition.current = pendingSeekPosition ?? currentTime
    })
  }, [followedVideo])

  /** Ends the disc menu session of this page and forgets its title. */
  function endDiscMenu() {
    setDiscMenu(null)
    setDiscTitle(null)
    setDiscTitleSeconds(null)
    titlePosition.current = null
  }

  const expireParkedDiscMenu = useEffectEvent(endDiscMenu)

  useEffect(() => {
    if (parkedOpening === null) return
    const timer = setTimeout(expireParkedDiscMenu, DISC_MENU_PARKED_MS)
    return () => clearTimeout(timer)
  }, [parkedOpening])

  /**
   * Ends the disc menu session for other playback from this page, releasing it before that
   * playback is requested.
   */
  function leaveDisc() {
    disc.controls.close()
    endDiscMenu()
  }

  /** Takes the viewer from the disc's title back to the disc's menu at the given position. */
  function returnToDiscMenu(position: number): boolean {
    if (!disc.controls.returnToMenu(position)) return false
    setDiscTitleSeconds(position)
    setDiscMenu(current => current && { ...current, stage: 'menu' })
    return true
  }

  /**
   * Shows the menu of a disc. A session parked on that disc returns to its menu from
   * where the viewer left the title; one that cannot, or a session on another disc, gives way to
   * a new session.
   */
  function openDiscMenu(choice: DiscMenuChoice) {
    const current = discMenu?.videoPublicId === choice.videoPublicId ? discMenu : null

    if (current?.stage === 'parked') {
      if (returnToDiscMenu(titlePosition.current ?? discTitle?.startSeconds ?? 0)) return
    } else if (current) {
      // A title the disc started that no player shows, such as after its load failed; the
      // overlay offers the way back to the menu.
      setDiscMenu({ ...current, stage: 'menu' })
      return
    }

    setDiscTitle(null)
    setDiscTitleSeconds(null)
    titlePosition.current = null
    setDiscMenu(current => ({ ...choice, opening: (current?.opening ?? 0) + 1, stage: 'menu' }))
  }

  function closePlayer() {
    playback.close()
    // A disc title's session stays parked for Disc menu; a menu the player handed over stays open.
    setDiscMenu(current => (current?.stage === 'title' ? { ...current, stage: 'parked' } : current))
  }

  const menu = useMovieItemActions({
    movie: data,
    inDetail: true,
    onPlay: unplayable ? undefined : play,
    downloadVideoPublicId: video?.publicId ?? null,
  })
  const isWatched = menu.watched.pending?.data.watched ?? data.watched

  if (!movie) return null

  return (
    <>
      <PageContainer>
        <VideoContextActions actions={menu.actions} onOpenChange={menu.setMenuOpen}>
          <div>
            <MovieHeader
              movie={{
                ...movie,
                posterUrl: data.posterUrl?.startsWith('/api/') ? poster.src : movie.posterUrl,
                backdropUrl: data.backdropUrl?.startsWith('/api/') ? backdrop.src : movie.backdropUrl,
              }}
              onPlay={play}
              unplayable={unplayable}
              moreActions={(
                <VideoMoreActions label={`Options for ${movie.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen} />
              )}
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
              {discMenus.length === 1 ? (
                <Button variant="outline" size="lg" onClick={() => openDiscMenu(discMenus[0])}>
                  Disc menu
                </Button>
              ) : null}
              {discMenus.length > 1 ? (
                <DropdownMenu>
                  <DropdownMenuTrigger asChild>
                    <Button variant="outline" size="lg">
                      Disc menu
                      <ChevronDown size={16} aria-hidden />
                    </Button>
                  </DropdownMenuTrigger>
                  <DiscMenuList align="start">
                    {discMenus.map(choice => (
                      <DropdownMenuItem key={choice.videoPublicId} onSelect={() => openDiscMenu(choice)}>
                        {choice.name}
                      </DropdownMenuItem>
                    ))}
                  </DiscMenuList>
                </DropdownMenu>
              ) : null}
              </>}
            />
          </div>
        </VideoContextActions>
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
          <ExtrasRow extras={data.extras ?? []} onPlay={playExtra} />
        </DetailSection>
        <MovieMetadata movie={movie} />
        <WorkPeople kind="movie" publicId={publicId} />
      </PageContainer>
      <ActiveVideoOverlay
        active={playback.active}
        onClose={closePlayer}
        onLeave={playback.leave}
        onDiscMenu={playingDiscTitle ? returnToDiscMenu : undefined}
        discNotice={discTitleShown && disc.view.failure ? DISC_MENU_GONE : undefined}
        discPopup={playingDiscTitle && discMenu?.format === 'bluray' ? {
          image: popup?.blob ?? null,
          toggle: disc.controls.togglePopup,
          key: disc.controls.key,
        } : undefined}
      />
      <DiscMenuOverlay
        open={discMenu?.stage === 'menu'}
        title={data.title}
        view={disc.view}
        controls={disc.controls}
        onClose={endDiscMenu}
        onPlayFeature={play}
        titleSeconds={discTitleSeconds ?? undefined}
      />
      {menu.downloadDialog}
    </>
  )
}

export function MovieDetailPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  const { data, isLoading, isLoadingError, refetch } = useGetMovieShow(publicId)

  if (isLoadingError) {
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
