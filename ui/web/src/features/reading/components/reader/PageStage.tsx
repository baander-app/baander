import { useLayoutEffect, useRef, type ComponentProps, type CSSProperties } from 'react'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import type { Point } from '@/features/reader/lib/geometry'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { PagePictures } from '../../services/page-pictures'
import { pageShares } from './page-spreads'
import { PageFailures } from './PageFailure'
import { PagePicture } from './PagePicture'
import {
  canMove,
  placeSign,
  placeSpread,
  resizeStage,
  sideOfNext,
  spreadsAround,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { SHEET_GAP } from './reader-thresholds'
import { usePageGestures } from './use-page-gestures'
import type { WordHands } from './use-word-selection'
import { WordMarks } from './WordMarks'

const Stage = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;

  -webkit-touch-callout: none;

  &[data-movable] { cursor: grab; }
  &[data-movable]:active { cursor: grabbing; }
  &[data-under='word'], &[data-under='word']:active { cursor: text; }
  &[data-under='highlight'] { cursor: pointer; }
`

const Slot = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  [data-settles] > & { transition: transform 120ms ease-out; }
`

/** From right to left the first page stands at the right, and stays the first one for screen readers. */
const Sheet = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  display: flex;
  &[data-right-to-left] { flex-direction: row-reverse; }
  outline: 1px solid var(--color-border);
  [data-settles] > * > & { transition: transform 120ms ease-out, width 120ms ease-out, height 120ms ease-out; }
`

/** Stays below the upper bar while that is shown. */
const Sign = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  pointer-events: none;
  transform: translate(var(--sign-x), max(var(--sign-y), var(--upper-bar)));
  [data-rested] & { transform: translate(var(--sign-x), var(--sign-y)); }
  [data-settles] > * > & { transition: transform 120ms ease-out; }
`

interface PageStageProps {
  issueId: string
  coverUrl: string | null
  state: ReaderState
  change: (change: ReaderChange) => void
  pictures: PagePictures
  hasText: boolean
  isBookmarked: (page: number) => boolean
  hands: WordHands
  /** What lies on the words of a page. Only a shown one has finds and a selection. */
  marksOn: (page: number) => ComponentProps<typeof WordMarks>
  onTap: () => void
}

function signPlace({ x, y }: Point) {
  return { '--sign-x': `${x}px`, '--sign-y': `${y}px` } as CSSProperties
}

/** The shown pages and their neighbors, which stand ready on both sides for a finger to pull in. */
export function PageStage({
  issueId,
  coverUrl,
  state,
  change,
  pictures,
  hasText,
  isBookmarked,
  hands,
  marksOn,
  onTap,
}: PageStageProps) {
  const stage = useRef<HTMLDivElement>(null)
  const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
  const gestures = usePageGestures({ stage, state, change, words: hands, onTap })

  useLayoutEffect(() => {
    const element = stage.current
    if (!element) return
    const measure = () => change(resizeStage({ width: element.clientWidth, height: element.clientHeight }))
    const observer = new ResizeObserver(measure)
    measure()
    observer.observe(element)

    return () => observer.disconnect()
  }, [change])

  const { before, shown, after } = spreadsAround(state)
  const slots = ([[before, -1], [shown, 0], [after, 1]] as const).filter(([spread]) => spread !== undefined)
  const swipe = reducedMotion ? 0 : state.swipe

  return (
    <Stage
      ref={stage}
      data-movable={canMove(state) || undefined}
      data-settles={(state.settles && !reducedMotion) || undefined}
      {...gestures}
    >
      {state.stage.width > 0 && slots.map(([spread = [], step]) => {
        const place = placeSpread(state, spread, step)
        const shares = pageShares(state.pageSizes, spread)

        return (
          <Slot
            key={spread.join('-')}
            inert={step !== 0}
            style={{ transform: `translateX(${step * sideOfNext(state) * (state.stage.width + SHEET_GAP) + swipe}px)` }}
          >
            <Sheet
              data-right-to-left={state.rightToLeft || undefined}
              style={{
                width: place.width,
                height: place.height,
                transform: `translate(${place.left}px, ${place.top}px)`,
              }}
            >
              {spread.map((page, index) => (
                <PagePicture
                  key={page}
                  issueId={issueId}
                  coverUrl={page === 1 ? coverUrl : null}
                  page={page}
                  width={`${100 * shares[index]}%`}
                  pictures={pictures}
                  readsText={hasText && step === 0}
                  isShown={step === 0}
                >
                  <WordMarks {...marksOn(page)} />
                </PagePicture>
              ))}
              <PageFailures
                pictures={pictures}
                pages={spread}
                isShown={step === 0}
                shares={shares}
                rightToLeft={state.rightToLeft}
              />
            </Sheet>
            {spread.filter(isBookmarked).map(page => {
              const sign = placeSign(state, spread, step, page)

              return sign && (
                <Sign key={page} data-sign={page} style={signPlace(sign)}>
                  <BookmarkSign />
                </Sign>
              )
            })}
          </Slot>
        )
      })}
    </Stage>
  )
}
