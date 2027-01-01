import { useRef, useState } from 'react'
import styled from 'styled-components'
import { useVirtualizer } from '@tanstack/react-virtual'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ContentText } from '@/shared/typography'
import type { IntroPlacement } from '../../api/intro-admin-api'
import { useIntroSeason } from '../../hooks/use-intro-admin'
import { IntroCorrectionDialog } from './IntroCorrectionDialog'
import { introStatus } from './intro-status'
import { IntroError, IntroHint, IntroRow, IntroStack, IntroText } from './intro-styles'

const Scroll = styled.div`
  max-height: 24rem;
  position: relative;
  overflow-y: auto;
`

const PlacementRow = styled(IntroRow)`
  height: 48px;
  flex-wrap: nowrap;
  justify-content: space-between;
  border-bottom: 1px solid var(--color-border);
`

const SummaryHeader = styled(IntroRow)`
  flex-wrap: nowrap;
  overflow: hidden;
  white-space: nowrap;
`

const Summary = styled.div`
  min-width: 0;
  overflow: hidden;
`

const FilePath = styled(IntroHint)`
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
`

type Props = {
  library: string
  season: string
  enabled: boolean
}

export function IntroSeasonPanel({ library, season, enabled }: Props) {
  const { placements, rerun } = useIntroSeason(library, season)
  const [selected, setSelected] = useState<IntroPlacement | null>(null)
  const scroll = useRef<HTMLDivElement>(null)
  const trigger = useRef<HTMLButtonElement | null>(null)
  const episodes = placements.data?.episodes ?? []
  const virtualizer = useVirtualizer({
    count: episodes.length,
    getScrollElement: () => scroll.current,
    estimateSize: () => 48,
    overscan: 5,
    enabled: episodes.length > 50,
  })
  const visible = episodes.length > 50
    ? virtualizer.getVirtualItems().map(item => ({ placement: episodes[item.index], offset: item.start }))
    : episodes.map(placement => ({ placement, offset: undefined }))

  return (
    <IntroStack>
      <IntroRow>
        <Button variant="outline" disabled={!enabled || rerun.isPending} onClick={() => rerun.mutate()}>
          {rerun.isPending ? 'Requesting analysis…' : 'Analyze this season again'}
        </Button>
        <Button variant="ghost" disabled={placements.isFetching} onClick={() => placements.refetch()}>Refresh results</Button>
      </IntroRow>
      {!enabled && <IntroHint>Enable analysis to run this season again. You can still edit saved intros.</IntroHint>}
      {rerun.isSuccess && <IntroText role="status">Season analysis queued.</IntroText>}
      {rerun.isError && <IntroError role="alert">{parseApiError(rerun.error, 'Could not queue season analysis. Try again.').message}</IntroError>}
      {placements.isPending && <Skeleton aria-label="Loading season intros" style={{ height: '6rem' }} />}
      {placements.isError && (
        <IntroError role="alert">{parseApiError(placements.error, 'Could not load season intros. Use Refresh results to try again.').message}</IntroError>
      )}
      {placements.data && episodes.length === 0 && <IntroHint>No episode files in this season.</IntroHint>}
      <Scroll ref={scroll}>
        <div style={episodes.length > 50 ? { height: virtualizer.getTotalSize(), position: 'relative' } : undefined}>
          {visible.map(({ placement, offset }) => (
            <PlacementRow key={`${placement.episodeId}:${placement.placementId}`} style={offset === undefined ? undefined : {
              position: 'absolute',
              width: '100%',
              top: 0,
              transform: `translateY(${offset}px)`,
            }}>
              <Summary>
                <SummaryHeader>
                  <ContentText textRole="body-sm" text={`Episode ${placement.episodeNumber ?? '?'}: ${placement.episodeTitle}`} />
                  <IntroText>{introStatus(placement)}</IntroText>
                </SummaryHeader>
                <FilePath title={placement.filePath}>{placement.filePath}</FilePath>
              </Summary>
              <Button
                variant="outline"
                size="sm"
                aria-label={`Edit intro for episode ${placement.episodeNumber ?? '?'}, ${placement.filePath}`}
                onClick={event => {
                  trigger.current = event.currentTarget
                  setSelected(placement)
                }}
              >
                Edit intro
              </Button>
            </PlacementRow>
          ))}
        </div>
      </Scroll>
      {selected && (
        <IntroCorrectionDialog
          library={library}
          season={season}
          placement={selected}
          onClose={() => {
            setSelected(null)
            requestAnimationFrame(() => trigger.current?.focus())
          }}
        />
      )}
    </IntroStack>
  )
}
