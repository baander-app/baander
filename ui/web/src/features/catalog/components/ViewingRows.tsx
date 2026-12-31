import { useContext, useEffect, useState, type ReactElement } from 'react'
import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query'
import styled from 'styled-components'
import { MovieActionContext } from '@/features/movies/movie-action-context'
import { useMovieItemActions } from '@/features/movies/hooks/use-movie-item-actions'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { PLAYBACK_SESSION_KEY } from '@/features/session/services/playback-session-coordinator'
import { getContinueWatching, getUpNext, type PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { DashboardSection } from '@/shared/components/dashboard-section'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import { textRole } from '@/shared/theme'
import { formatDuration } from '@/shared/utils/format-duration'
import { requestVideoPlayback } from '../services/video-playback'
import { usePlayAbandonment, type PendingPlay } from '../hooks/use-play-abandonment'
import { VideoArtwork } from './VideoArtwork'
import { VideoContextActions, VideoMoreActions } from './VideoActionMenu'
import { MoviePlayerOverlay } from './MoviePlayerOverlay'

type ViewingItem = Awaited<ReturnType<typeof getContinueWatching>>['data']['items'][number]
type ViewingKind = 'movie' | 'episode'

interface ActiveViewing {
  item: ViewingItem
  generation: string | null
}

const Rows = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-lg);
  margin-bottom: var(--space-lg);
`

const Card = styled(Button)`
  width: 9rem;
  height: auto;
  min-width: 0;
  padding: var(--space-sm);
  flex-direction: column;
  align-items: stretch;
  justify-content: flex-start;
  gap: var(--space-sm);
  white-space: normal;
  text-align: left;
`

const Label = styled(ContentText)`
  overflow-wrap: anywhere;
`

const Detail = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Message = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const LoadingCard = styled(Skeleton)`
  width: 9rem;
  aspect-ratio: 2 / 3;
  flex-shrink: 0;
`

function useViewingQuery(kind: ViewingKind, upNext: boolean) {
  const member = useAuthStore(state => state.user?.publicId)
  const path = upNext ? '/api/user/up-next' : '/api/user/continue-watching'
  const query = useInfiniteQuery({
    queryKey: [path, { kind: upNext ? undefined : kind, limit: 20 }, member],
    initialPageParam: 0,
    queryFn: ({ pageParam, signal }) => upNext
      ? getUpNext({ offset: pageParam, limit: 20 }, { signal })
      : getContinueWatching({ kind, offset: pageParam, limit: 20 }, { signal }),
    getNextPageParam: page => page.data.nextOffset ?? undefined,
    enabled: Boolean(member),
    refetchOnMount: 'always',
    refetchOnWindowFocus: 'always',
  })
  const expiry = query.data?.pages.reduce<number | undefined>((earliest, page) => {
    if (!page.data.expiresAt) return earliest
    const instant = Date.parse(page.data.expiresAt)
    if (!Number.isFinite(instant)) return earliest
    return earliest === undefined ? instant : Math.min(earliest, instant)
  }, undefined)
  const { refetch } = query

  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | undefined
    const refresh = () => {
      if (document.visibilityState === 'visible') refetch().catch(() => undefined)
    }
    const schedule = () => {
      clearTimeout(timer)
      if (expiry === undefined || document.visibilityState !== 'visible') return
      timer = setTimeout(() => {
        if (Date.now() < expiry) schedule()
        else refresh()
      }, Math.min(Math.max(expiry - Date.now(), 1), 2_147_483_647))
    }
    const visibilityChanged = () => {
      if (document.visibilityState === 'visible') refresh()
      schedule()
    }
    schedule()
    document.addEventListener('visibilitychange', visibilityChanged)
    return () => {
      clearTimeout(timer)
      document.removeEventListener('visibilitychange', visibilityChanged)
    }
  }, [expiry, refetch])

  return query
}

interface ViewingCardProps {
  item: ViewingItem
  resume: boolean
  onOpened: (item: ViewingItem) => void
  beginPlay: () => PendingPlay
}

function MovieViewingActions({ item, children, play }: { item: ViewingItem; children: ReactElement; play: () => void }) {
  const menu = useMovieItemActions({
    movie: { publicId: item.titleId, title: item.title, defaultVideoPublicId: item.videoId },
    onPlay: play,
    playLabel: 'Resume',
  })

  return (
    <>
      <VideoContextActions actions={menu.actions} onOpenChange={menu.setMenuOpen}>
        <div>
          {children}
          <VideoMoreActions label={`Options for ${item.title}`} actions={menu.actions} onOpenChange={menu.setMenuOpen} />
        </div>
      </VideoContextActions>
      {menu.downloadDialog}
    </>
  )
}

function ViewingCard({ item, resume, onOpened, beginPlay }: ViewingCardProps) {
  const movieActions = useContext(MovieActionContext)
  const [opening, setOpening] = useState(false)
  const [failed, setFailed] = useState(false)
  const episode = item.seasonNumber !== null && item.episodeNumber !== null
    ? `S${String(item.seasonNumber).padStart(2, '0')} E${String(item.episodeNumber).padStart(2, '0')}`
    : null
  const open = async () => {
    setOpening(true)
    setFailed(false)
    const pending = beginPlay()
    try {
      await requestVideoPlayback({
        titleKind: item.titleKind,
        titleId: item.titleId,
        videoId: item.videoId,
        startSeconds: item.positionSeconds,
      }, { preferLocalWhenStopped: true, abandon: pending.signal })
      onOpened(item)
    } catch {
      setFailed(true)
    } finally {
      pending.settle()
      setOpening(false)
    }
  }

  const card = (
    <div>
      <Card
        variant="ghost"
        aria-label={`${resume ? 'Resume' : 'Play'} ${item.seriesTitle ? `${item.seriesTitle}: ` : ''}${item.title}`}
        aria-busy={opening}
        disabled={opening}
        onClick={open}
      >
        <VideoArtwork source={item.posterUrl} kind={item.titleKind === 'movie' ? 'movie' : 'tv'} />
        {item.seriesTitle && <Label text={item.seriesTitle} textRole="body-sm" />}
        <Label text={item.title} textRole="body-sm" />
        {episode && <Detail>{episode}</Detail>}
        {resume && <Detail>Resume at {formatDuration(item.positionSeconds)}</Detail>}
      </Card>
      {failed && <Message role="alert">Unable to start playback. Try again.</Message>}
    </div>
  )

  return item.titleKind === 'movie' && movieActions
    ? <MovieViewingActions item={item} play={open}>{card}</MovieViewingActions>
    : card
}

interface ViewingRowProps {
  kind: ViewingKind
  upNext?: boolean
  onOpened: (item: ViewingItem) => void
  beginPlay: () => PendingPlay
}

function ViewingRow({ kind, upNext = false, onOpened, beginPlay }: ViewingRowProps) {
  const query = useViewingQuery(kind, upNext)
  const title = upNext ? 'Up Next' : 'Continue Watching'
  const items = query.data?.pages.flatMap(page => page.data.items) ?? []

  return (
    <DashboardSection title={title}>
      {query.isPending ? (
        <HorizontalScrollRow>
          <div role="status" aria-label={`Loading ${title}`}>
            <LoadingCard />
          </div>
        </HorizontalScrollRow>
      ) : query.isError && items.length === 0 ? (
        <div role="alert">
          <Message>Unable to load {title}.</Message>
          <Button variant="secondary" onClick={() => query.refetch()}>Retry {title}</Button>
        </div>
      ) : items.length === 0 ? (
        <Message>{upNext ? 'No episodes up next.' : 'Nothing to continue yet.'}</Message>
      ) : (
        <>
          <HorizontalScrollRow>
            {items.map(item => (
              <ViewingCard key={item.titleId} item={item} resume={!upNext} onOpened={onOpened} beginPlay={beginPlay} />
            ))}
          </HorizontalScrollRow>
          {query.isError && <Message role="alert">Unable to refresh {title}. Try again.</Message>}
          {query.hasNextPage && (
            <Button
              variant="ghost"
              disabled={query.isFetchingNextPage}
              onClick={() => query.fetchNextPage()}
            >
              {query.isFetchingNextPage ? 'Loading…' : `Show more ${title}`}
            </Button>
          )}
        </>
      )}
    </DashboardSection>
  )
}

export function ViewingRows({ kind }: { kind: ViewingKind }) {
  const [active, setActive] = useState<ActiveViewing | null>(null)
  // A card can leave its row while its Play prepares; leaving the page gives the Play up.
  const beginPlay = usePlayAbandonment()
  const queryClient = useQueryClient()
  const { snapshot, endpoint, connected } = usePlaybackSession()
  const ownsPresentation = Boolean(connected && endpoint && !snapshot?.transfer
    && snapshot?.activeIncarnationId === endpoint.incarnationId && snapshot.media?.kind === 'video')
  const media = snapshot?.media
  const generation = snapshot?.viewing?.generation ?? null
  const changedViewing = active && generation !== active.generation
  const follows = active?.generation && snapshot?.viewing?.previousGeneration === active.generation
  const replaced = active && media && !snapshot?.viewing?.previousGeneration && (
    media.kind !== 'video' || media.publicId !== active.item.videoId
    || media.viewing?.titleKind !== active.item.titleKind || media.viewing.titleId !== active.item.titleId
  )
  if (active && (!ownsPresentation || replaced || (changedViewing && !follows))) {
    setActive(null)
  } else if (active && changedViewing && follows) {
    setActive({ ...active, generation })
  }
  const opened = (item: ViewingItem) => {
    const acknowledged = queryClient.getQueryData<PlaybackSnapshotResource>(PLAYBACK_SESSION_KEY) ?? snapshot
    setActive({ item, generation: acknowledged?.viewing?.generation ?? null })
  }

  return (
    <>
      <Rows>
        <ViewingRow kind={kind} onOpened={opened} beginPlay={beginPlay} />
        {kind === 'episode' && <ViewingRow kind={kind} upNext onOpened={opened} beginPlay={beginPlay} />}
      </Rows>
      {active && ownsPresentation && (
        <MoviePlayerOverlay
          key={`${active.item.titleKind}:${active.item.titleId}:${active.item.videoId}`}
          title={active.item.title}
          videoId={active.item.videoId}
          startSeconds={active.item.positionSeconds}
          onClose={() => setActive(null)}
        />
      )}
    </>
  )
}
