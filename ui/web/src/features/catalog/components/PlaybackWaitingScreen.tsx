import { useCallback, useSyncExternalStore } from 'react'
import styled, { keyframes } from 'styled-components'
import { Spinner } from '@/shared/components/ui/spinner'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import type { PlaybackWaiting } from '../hooks/playback-waiting'
import {
  waitingLine,
  WAITING_LINE_DELAY_MS,
  WAITING_LONG_DELAY_MS,
  WAITING_SPINNER_DELAY_MS
} from './playback-waiting-text'
import { timelinePreviewCell, type TimelinePreview } from './timeline-preview-frame'

/** The elapsed times at which the screen changes: the spinner, the stage line, the long-wait line. */
const STEPS = [WAITING_SPINNER_DELAY_MS, WAITING_LINE_DELAY_MS, WAITING_LONG_DELAY_MS]

const appear = keyframes`
  from {
    opacity: 0;
  }
`

const Plane = styled.div<{ $covered: boolean }>`
  position: absolute;
  inset: 0;
  z-index: 1;
  display: grid;
  place-items: center;
  overflow: hidden;
  pointer-events: none;
  background: ${({ $covered }) => ($covered ? 'black' : 'transparent')};
  animation: ${appear} 120ms ease-out;
`

const Picture = styled.img`
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: contain;
  animation: ${appear} 120ms ease-out;
`

const PreviewFrame = styled.svg`
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  filter: blur(8px);
  animation: ${appear} 120ms ease-out;
`

const Scrim = styled.div`
  position: absolute;
  inset: 0;
  background: rgb(0 0 0 / 0.4);
`

const Progress = styled.div<{ $shown: boolean }>`
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-md);
  max-width: min(32rem, calc(100% - 2 * var(--space-lg)));
  padding: var(--space-lg);
  border-radius: var(--radius-lg);
  background: var(--color-card);
  color: var(--color-muted-foreground);
  --spinner-color: var(--color-foreground);
  ${textRole('body')}
  text-align: center;
  opacity: ${({ $shown }) => ($shown ? 1 : 0)};
  transition: opacity 120ms ease-out;
`

/** How many of the steps a wait that began at `startedAt` has reached. */
function reachedSteps(startedAt: number): number {
  const elapsed = performance.now() - startedAt

  return STEPS.filter(step => elapsed >= step).length
}

/**
 * The steps the wait has reached. Each threshold has its own timer, and a tab that becomes
 * visible again counts from the start time, so a throttled background tab shows the right step
 * at once instead of replaying the earlier ones.
 */
function useReachedSteps(startedAt: number): number {
  const subscribe = useCallback((notify: () => void) => {
    let timer: number | undefined
    const schedule = () => {
      window.clearTimeout(timer)
      const elapsed = performance.now() - startedAt
      const next = STEPS.find(step => step > elapsed)
      if (next === undefined) return
      timer = window.setTimeout(() => {
        notify()
        schedule()
      }, next - elapsed)
    }
    const visibilityChanged = () => {
      notify()
      schedule()
    }

    schedule()
    document.addEventListener('visibilitychange', visibilityChanged)

    return () => {
      window.clearTimeout(timer)
      document.removeEventListener('visibilitychange', visibilityChanged)
    }
  }, [startedAt])

  return useSyncExternalStore(subscribe, () => reachedSteps(startedAt))
}

type Placeholder =
  | { kind: 'preview'; time: number }
  | { kind: 'image'; source: string }
  | { kind: 'black' }
  | { kind: 'live' }

/**
 * The best picture each cause has. A skip and a start at a saved position show the preview frame
 * of their target; a start from the beginning shows the artwork; a quality or subtitle change shows
 * the frame captured before it; the rest dim the element's own frame. Sources only ever arrive, so
 * the picture changes at most once, from the artwork to a preview that loads during a start.
 */
function placeholder(waiting: PlaybackWaiting, artwork: string | null, preview: TimelinePreview | null): Placeholder {
  const { cause, target, picture } = waiting

  switch (cause) {
    case 'start':
      if (preview && target !== null && target > 0) return { kind: 'preview', time: target }
      return artwork ? { kind: 'image', source: artwork } : { kind: 'black' }
    case 'skip':
      return preview ? { kind: 'preview', time: target ?? 0 } : { kind: 'live' }
    case 'change':
      return picture ? { kind: 'image', source: picture } : { kind: 'live' }
    case 'stall':
      return { kind: 'live' }
  }
}

function TimelineFrame({ preview, time }: { preview: TimelinePreview; time: number }) {
  const { sprite, url } = preview
  const { column, row } = timelinePreviewCell(sprite, time)
  const rows = Math.ceil(sprite.count / sprite.columns)

  return (
    <PreviewFrame
      viewBox={`0 0 ${sprite.width} ${sprite.height}`}
      preserveAspectRatio="xMidYMid meet"
      aria-hidden="true"
    >
      <image
        href={url}
        x={-column * sprite.width}
        y={-row * sprite.height}
        width={sprite.columns * sprite.width}
        height={rows * sprite.height}
      />
    </PreviewFrame>
  )
}

interface PlaybackWaitingScreenProps {
  waiting: PlaybackWaiting
  /** The title's artwork for a start: a first-party `/api` image or a metadata URL. */
  artwork?: string | null
  /** The title's loaded timeline preview, or null while it has none. */
  preview: TimelinePreview | null
}

/**
 * The picture, spinner and stage line shown over the player while it waits for a frame at its
 * target. It takes no input, so the controls under it stay usable. Its status region is mounted
 * with the wait, so each new line is announced once.
 */
export function PlaybackWaitingScreen({ waiting, artwork = null, preview }: PlaybackWaitingScreenProps) {
  const { t } = useTranslation()
  const steps = useReachedSteps(waiting.startedAt)
  const starting = waiting.cause === 'start'
  const managedArtwork = artwork?.startsWith('/api/') ? artwork : null
  const loadedArtwork = useImageBlob(starting ? managedArtwork : null)
  const shownArtwork = managedArtwork ? loadedArtwork.src : artwork
  const picture = placeholder(waiting, shownArtwork, preview)
  // The line changes only at these thresholds, so the last one reached stands in for the elapsed time.
  const line = waitingLine(waiting, steps === 0 ? 0 : STEPS[steps - 1])

  return (
    <Plane $covered={starting}>
      {picture.kind === 'preview' && preview ? <TimelineFrame preview={preview} time={picture.time} /> : null}
      {picture.kind === 'image' ? <Picture key={picture.source} src={picture.source} alt="" /> : null}
      <Scrim />
      <Progress role="status" $shown={steps > 0}>
        {steps > 0 ? <Spinner size={32} /> : null}
        <span>{line ? t(line.key, { time: line.time }) : null}</span>
      </Progress>
    </Plane>
  )
}
