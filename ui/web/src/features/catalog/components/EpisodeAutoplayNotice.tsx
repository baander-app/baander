import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { ContentText } from '@/shared/typography'
import type { VideoPresentation } from '../stores/video-presentation-store'

const NextEpisode = styled.div<{ $floating: boolean }>`
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-sm);
  ${({ $floating }) => $floating && `
    position: fixed;
    inset-inline-end: var(--space-md);
    inset-block-end: var(--space-md);
    z-index: 40;
    max-width: calc(100vw - 2 * var(--space-md));
    padding: var(--space-sm) var(--space-md);
    background: var(--color-card);
    color: var(--color-foreground);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
  `}
`

interface EpisodeAutoplayNoticeProps {
  countdown: NonNullable<VideoPresentation['episodeCountdown']>
  floating?: boolean
}

export function EpisodeAutoplayNotice({ countdown, floating = false }: EpisodeAutoplayNoticeProps) {
  return (
    <NextEpisode $floating={floating} role="group" aria-label="Next episode">
      <ContentText element="span" textRole="body" role="status" text={`Up next: ${countdown.title}`} />
      <ContentText element="span" textRole="caption" text={`Starts in ${countdown.seconds}s`} />
      <Button size="sm" variant="outline" onClick={countdown.cancel}>Cancel</Button>
    </NextEpisode>
  )
}
