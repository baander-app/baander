import { useEffect, useState } from 'react'
import { useInfiniteQuery } from '@tanstack/react-query'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { getContinueWatching, getUpNext } from '@/shared/api-client/gen/endpoints'
import { DashboardSection } from '@/shared/components/dashboard-section'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import { textRole } from '@/shared/theme'
import { formatDuration } from '@/shared/utils/format-duration'
import { requestVideoPlayback } from '../services/video-playback'
import { VideoArtwork } from './VideoArtwork'

type ViewingItem = Awaited<ReturnType<typeof getContinueWatching>>['data']['items'][number]
type ViewingKind = 'movie' | 'episode'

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

function ViewingCard({ item, resume }: { item: ViewingItem; resume: boolean }) {
  const [opening, setOpening] = useState(false)
  const [failed, setFailed] = useState(false)
  const episode = item.seasonNumber !== null && item.episodeNumber !== null
    ? `S${String(item.seasonNumber).padStart(2, '0')} E${String(item.episodeNumber).padStart(2, '0')}`
    : null
  const open = async () => {
    setOpening(true)
    setFailed(false)
    try {
      await requestVideoPlayback({
        titleKind: item.titleKind,
        titleId: item.titleId,
        videoId: item.videoId,
        startSeconds: item.positionSeconds,
      })
    } catch {
      setFailed(true)
    } finally {
      setOpening(false)
    }
  }

  return (
    <div>
      <Card
        variant="ghost"
        aria-label={`${resume ? 'Resume' : 'Play'} ${item.seriesTitle ? `${item.seriesTitle}: ` : ''}${item.title}`}
        aria-busy={opening}
        disabled={opening}
        onClick={open}
      >
        <VideoArtwork source={item.posterUrl} />
        {item.seriesTitle && <Label text={item.seriesTitle} textRole="body-sm" />}
        <Label text={item.title} textRole="body-sm" />
        {episode && <Detail>{episode}</Detail>}
        {resume && <Detail>Resume at {formatDuration(item.positionSeconds)}</Detail>}
      </Card>
      {failed && <Message role="alert">Unable to start playback. Try again.</Message>}
    </div>
  )
}

function ViewingRow({ kind, upNext = false }: { kind: ViewingKind; upNext?: boolean }) {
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
            {items.map(item => <ViewingCard key={item.titleId} item={item} resume={!upNext} />)}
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
  return (
    <Rows>
      <ViewingRow kind={kind} />
      {kind === 'episode' && <ViewingRow kind={kind} upNext />}
    </Rows>
  )
}
