import { useState, type KeyboardEvent } from 'react'
import styled from 'styled-components'
import { Slider } from '@/shared/components/ui/slider'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { placeName, type NamedPlace } from '../../lib/book-marks'
import { minutesText } from '../../lib/book-order'
import { percent } from '../../lib/book-state'
import type { Sight } from '../../lib/reading-state'

const STEPS = 1000
/** What a key moves the slider by, as shares of the book. It passes the pages in sight in any case. */
const KEY_STEPS: Partial<Record<string, number>> = {
  ArrowLeft: -0.01,
  ArrowDown: -0.01,
  PageDown: -0.1,
  ArrowRight: 0.01,
  ArrowUp: 0.01,
  PageUp: 0.1,
}

/** One row, and in narrow pages the slider above the words. The words keep their room, so that the slider keeps its length. */
const Row = styled.div`
  display: grid;
  width: 100%;
  min-width: 0;
  grid-template-columns: minmax(0, 14rem) minmax(6rem, 1fr) 2.75rem 13.5rem;
  align-items: center;
  gap: var(--space-md);

  [data-narrow] & {
    grid-template-columns: minmax(0, 1fr) auto auto;
    gap: 0 var(--space-sm);
  }
`

const Chapter = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Track = styled.div`
  position: relative;
  display: flex;
  min-width: 0;
  min-height: 2rem;
  align-items: center;

  @media (pointer: coarse) { min-height: 2.75rem; }

  /* A press anywhere above or below the line counts. */
  > [data-slot='slider'] { align-self: stretch; }

  /* Fingers can take the slider on the words below it as well, which have no press of their own. */
  [data-narrow] & {
    grid-column: 1 / -1;
    grid-row: 1;
    min-height: 1.75rem;

    @media (pointer: coarse) {
      z-index: 1;
      min-height: 2.75rem;
      margin-bottom: -1rem;
    }
  }
`

const Share = styled.span`
  ${textRole('body-sm')}
  font-variant-numeric: tabular-nums;
  text-align: end;
`

const Minutes = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  text-align: end;
  white-space: nowrap;
`

/** Stands above the thumb, and inside of the track at its ends. */
const ThumbLabel = styled.span`
  ${textRole('body-sm')}
  position: absolute;
  bottom: calc(100% + var(--space-sm));
  max-width: min(20rem, 100%);
  padding: var(--space-xs) var(--space-sm);
  overflow: hidden;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background-color: var(--color-popover);
  color: var(--color-popover-foreground);
  pointer-events: none;
  text-overflow: ellipsis;
  white-space: nowrap;
`

interface BookPlaceBarProps {
  sight: Sight
  /** The place in sight. */
  shown: NamedPlace
  language: string | null
  /** How long the rest of the chapter takes, or null where that says nothing. */
  minutes: number | null
  rightToLeft: boolean
  /** The place that a share of the book lies at. */
  placeAt: (share: number) => NamedPlace
  onGo: (share: number) => void
}

/** Where the member is, and the slider over the whole book. The pages follow it when it is let go. */
export function BookPlaceBar({ sight: { share }, shown, language, minutes, rightToLeft, placeAt, onGo }: BookPlaceBarProps) {
  const [dragged, setDragged] = useState<number | null>(null)
  const value = dragged ?? share.end
  const label = dragged === null ? null : placeName({ ...placeAt(dragged), progress: dragged })

  const press = (event: KeyboardEvent) => {
    const along = KEY_STEPS[event.key]
    if (along === undefined) return
    event.preventDefault()
    const pointsSideways = event.key === 'ArrowLeft' || event.key === 'ArrowRight'
    const step = pointsSideways && rightToLeft ? -along : along
    onGo(step > 0 ? Math.min(1, Math.max(share.end, share.start + step)) : Math.max(0, share.start + step))
  }

  return (
    <Row>
      {shown.chapter === null
        ? <span />
        : <Chapter text={shown.chapter} language={language} textRole="body-sm" />}
      <Track onKeyDownCapture={press}>
        {label && (
          <ThumbLabel
            aria-hidden="true"
            style={{
              [rightToLeft ? 'right' : 'left']: `${value * 100}%`,
              transform: `translateX(${(rightToLeft ? 1 : -1) * value * 100}%)`,
            }}
          >
            {label}
          </ThumbLabel>
        )}
        <Slider
          aria-label="Place in the book"
          dir={rightToLeft ? 'rtl' : 'ltr'}
          aria-valuetext={label ?? placeName({ ...shown, progress: share.end })}
          min={0}
          max={STEPS}
          value={[Math.round(value * STEPS)]}
          onValueChange={([chosen]) => setDragged(chosen / STEPS)}
          onValueCommit={([chosen]) => {
            setDragged(null)
            onGo(chosen / STEPS)
          }}
          // A drag that ends where it began commits nothing.
          onPointerUp={() => setDragged(null)}
          onPointerCancel={() => setDragged(null)}
        />
      </Track>
      <Share>{percent(share.end)}</Share>
      <Minutes>{minutes !== null && minutesText(minutes)}</Minutes>
    </Row>
  )
}
