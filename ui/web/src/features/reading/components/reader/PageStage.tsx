import { useLayoutEffect, useRef } from 'react'
import styled from 'styled-components'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { PagePictures } from '../../services/page-pictures'
import { pageAspect } from './page-spreads'
import { PagePicture } from './PagePicture'
import {
  canMove,
  placeSpread,
  resizeStage,
  spreadsAround,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { SHEET_GAP } from './reader-thresholds'
import { usePageGestures } from './use-page-gestures'

const Stage = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;

  &[data-movable] { cursor: grab; }
  &[data-movable]:active { cursor: grabbing; }
`

const Slot = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  [data-settles] > & { transition: transform 120ms ease-out; }
`

const Sheet = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  display: flex;
  outline: 1px solid var(--color-border);
  [data-settles] > * > & { transition: transform 120ms ease-out, width 120ms ease-out, height 120ms ease-out; }
`

interface PageStageProps {
  issueId: string
  coverUrl: string | null
  state: ReaderState
  change: (change: ReaderChange) => void
  pictures: PagePictures
  hasText: boolean
  onTap: () => void
}

/** The shown pages and their neighbors, which stand ready on both sides for a finger to pull in. */
export function PageStage({ issueId, coverUrl, state, change, pictures, hasText, onTap }: PageStageProps) {
  const stage = useRef<HTMLDivElement>(null)
  const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
  const gestures = usePageGestures({ stage, state, change, onTap })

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
      {state.stage.width > 0 && slots.map(([spread = [], side]) => {
        const place = placeSpread(state, spread, side)
        const aspects = spread.map(page => pageAspect(state.pageSizes, page))
        const wholeAspect = aspects.reduce((sum, aspect) => sum + aspect, 0)

        return (
          <Slot
            key={spread.join('-')}
            inert={side !== 0}
            style={{ transform: `translateX(${side * (state.stage.width + SHEET_GAP) + swipe}px)` }}
          >
            <Sheet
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
                  width={`${100 * aspects[index] / wholeAspect}%`}
                  pictures={pictures}
                  readsText={hasText && side === 0}
                />
              ))}
            </Sheet>
          </Slot>
        )
      })}
    </Stage>
  )
}
