import { useState, type KeyboardEvent, type ReactNode } from 'react'
import styled from 'styled-components'
import { BackOffer } from '@/features/reader/components/BackOffer'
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

/**
 * One row, and in narrow pages the slider above the words. The names take their room first, and the slider has what is
 * left. Both follow from the width of the bar alone, so that no name moves the slider.
 */
const Row = styled.div`
  display: grid;
  width: 100%;
  min-width: 0;
  grid-template-columns: minmax(0, 28rem) minmax(10rem, 1fr) 2.75rem 14.5rem;
  align-items: center;
  gap: var(--space-md);

  [data-narrow] & {
    height: 100%;
    grid-template-columns: minmax(0, 1fr) auto auto;
    grid-template-rows: 1.75rem 2.25rem;
    gap: 0 var(--space-sm);

    @media (pointer: coarse) { grid-template-rows: 2.75rem 2.75rem; }
  }
`

const Words = styled.div`
  display: flex;
  min-width: 0;
  align-items: center;
  gap: var(--space-md);

  > button:not(:only-child) { max-width: 60%; }

  [data-narrow] & {
    grid-row: 2;
    grid-column: 1;
  }
`

const Chapter = styled(ContentText)`
  flex: 1;
  min-width: 0;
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

  [data-narrow] & {
    height: 100%;
    min-height: 0;
    grid-column: 1 / -1;
    grid-row: 1;
  }
`

const Share = styled.span`
  ${textRole('body-sm')}
  font-variant-numeric: tabular-nums;
  text-align: end;

  [data-narrow] & {
    grid-row: 2;
    grid-column: 3;
  }
`

const Minutes = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  text-align: end;
  white-space: nowrap;

  [data-narrow] & {
    grid-column: 2;
    grid-row: 2;
  }
`

const StripPlace = styled.div`
  display: flex;
  min-width: 0;
  justify-content: flex-end;

  [data-narrow] & {
    grid-row: 2;
    grid-column: 1 / 3;
    justify-content: flex-start;
  }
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
  /** Where the last jump began, or null where nothing leads back. */
  back: NamedPlace & { isBeginning: boolean } | null
  /** What leads through the finds of a search. It takes the place of the minutes, and in narrow pages that of all words. */
  strip: ReactNode
  /** What the end of the book leads to. It has the place of the strip where no search has finds. */
  wayOn: ReactNode
  isNarrow: boolean
  language: string | null
  /** How long the rest of the chapter takes, or null where that says nothing. */
  minutes: number | null
  rightToLeft: boolean
  /** The place that a share of the book lies at. */
  placeAt: (share: number) => NamedPlace
  onGo: (share: number) => void
  onGoBack: () => void
}

/** Where the member is, and the slider over the whole book. The pages follow it when it is let go. */
export function BookPlaceBar({
  sight: { share },
  shown,
  back,
  strip,
  wayOn,
  isNarrow,
  language,
  minutes,
  rightToLeft,
  placeAt,
  onGo,
  onGoBack,
}: BookPlaceBarProps) {
  const [dragged, setDragged] = useState<number | null>(null)
  const value = dragged ?? share.end
  const label = dragged === null ? null : placeName({ ...placeAt(dragged), progress: dragged })

  /** The lower row of narrow pages has room for one thing beside the share. */
  const isCrowded = isNarrow && (back !== null || Boolean(strip) || Boolean(wayOn))
  const atEnd = strip || (isNarrow && back !== null ? null : wayOn)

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
      <Words>
        {back && !(isNarrow && strip) && (
          <BackOffer
            to={back.chapter ?? (back.isBeginning ? 'the beginning' : percent(back.progress))}
            share={back.chapter === null ? undefined : percent(back.progress)}
            onGoBack={onGoBack}
          />
        )}
        {shown.chapter !== null && !isCrowded && <Chapter text={shown.chapter} language={language} textRole="body-sm" />}
      </Words>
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
      {atEnd ? <StripPlace>{atEnd}</StripPlace> : <Minutes>{minutes !== null && !isCrowded && minutesText(minutes)}</Minutes>}
    </Row>
  )
}
