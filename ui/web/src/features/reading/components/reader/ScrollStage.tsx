import { useEffect, useLayoutEffect, useRef } from 'react'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import { SIGN_INSET } from '@/features/reader/lib/thresholds'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { PageFailures } from './PageFailure'
import { PagePicture } from './PagePicture'
import type { PageStageProps } from './PageStage'
import { placePage, scrollStage, spreadsAround, stripHeight } from './reader-state'
import { usePageGestures } from './use-page-gestures'
import { useStageSize } from './use-stage-size'
import { WordMarks } from './WordMarks'

/** Scrolling tells the reader where it is this often, in ms. The browser moves the pages by itself meanwhile. */
const TELL_EVERY_MS = 100

/** So many pages on each side of those in sight are drawn. Their pictures come by the rules of the pictures. */
const PAGES_BESIDE = 4

const Stage = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  -webkit-user-select: none;
  user-select: none;

  -webkit-touch-callout: none;

  &[data-under='word'], &[data-under='word']:active { cursor: text; }
  &[data-under='highlight'] { cursor: pointer; }
`

const Scroller = styled.div`
  position: absolute;
  inset: 0;
  overflow: auto;
  overflow-anchor: none;
  overscroll-behavior: contain;
  outline: none;
  scrollbar-width: none;
  /* Two fingers enlarge the pages, which the reader does itself. */
  touch-action: pan-x pan-y;
`

const Strip = styled.div`
  position: relative;
`

const Page = styled.div`
  position: absolute;
  display: flex;
`

/** Over the whole page, so that the ribbon stays in sight as long as the page does. */
const Hanging = styled.div`
  position: absolute;
  inset: 0;
  display: flex;
  align-items: flex-start;
  justify-content: flex-end;
  padding-right: ${SIGN_INSET}px;
  pointer-events: none;
`

/** Stays below the upper bar while that is shown. */
const Sign = styled.div`
  position: sticky;
  top: var(--upper-bar);
  right: ${SIGN_INSET}px;
  [data-rested] & { top: 0; }
`

/** All pages one below the other. The browser scrolls them, and the reader follows it. */
export function ScrollStage({
  issueId,
  coverUrl,
  state,
  change,
  pictures,
  hasText,
  isBookmarked,
  hasNote,
  hands,
  marksOn,
  onTap,
}: PageStageProps) {
  const stage = useRef<HTMLDivElement>(null)
  const scroller = useRef<HTMLDivElement>(null)
  /** Where the reader has sent the stage, until it is there or a hand takes it elsewhere. */
  const goal = useRef<{ top: number; left: number } | null>(null)
  const telling = useRef<ReturnType<typeof setTimeout>>(undefined)
  const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
  const gestures = usePageGestures({ stage, state, change, words: hands, onTap })
  useStageSize(stage, change)

  const { scroll, settles } = state
  const height = stripHeight(state)
  const lastHeight = useRef(height)
  useLayoutEffect(() => {
    // Pages that have grown or shrunk stand elsewhere at once, and a movement would lead past other pages.
    const isSameSize = lastHeight.current === height
    lastHeight.current = height
    const element = scroller.current
    if (!element || !scroll.isOrdered) return
    clearTimeout(telling.current)
    telling.current = undefined
    const { top, left } = scroll
    if (Math.abs(element.scrollTop - top) < 1 && Math.abs(element.scrollLeft - left) < 1) return
    goal.current = { top, left }
    element.scrollTo({ top, left, behavior: settles && isSameSize && !reducedMotion ? 'smooth' : 'instant' })
  }, [scroll, settles, height, reducedMotion])
  useEffect(() => () => clearTimeout(telling.current), [])

  const tell = () => {
    telling.current = undefined
    const element = scroller.current
    if (element) change(scrollStage({ top: element.scrollTop, left: element.scrollLeft }))
  }
  const onScroll = () => {
    const element = scroller.current
    if (!element) return
    if (goal.current) {
      // Fractions of a pixel are lost on the way.
      const isThere = Math.abs(element.scrollTop - goal.current.top) < 2 && Math.abs(element.scrollLeft - goal.current.left) < 2
      if (isThere) goal.current = null
      return
    }
    telling.current ??= setTimeout(tell, TELL_EVERY_MS)
  }
  const letGo = () => { goal.current = null }

  const { shown } = spreadsAround(state)
  const first = Math.max(1, shown[0] - PAGES_BESIDE)
  const last = Math.min(state.pageCount, shown[shown.length - 1] + PAGES_BESIDE)
  const pages = Array.from({ length: last - first + 1 }, (_, index) => first + index)
  const { width } = placePage(state, shown, 0, shown[0])

  return (
    <Stage ref={stage} {...gestures}>
      <Scroller ref={scroller} tabIndex={-1} data-page-strip="" onScroll={onScroll} onWheel={letGo} onTouchStart={letGo}>
        {state.stage.width > 0 && (
          <Strip style={{ width: Math.max(width, state.stage.width), height }}>
            {pages.map(page => {
              const { left, top, height: pageHeight } = placePage(state, shown, 0, page)

              return (
                <Page
                  key={page}
                  inert={!shown.includes(page)}
                  style={{ left: Math.max(0, left + scroll.left), top: top + scroll.top, width, height: pageHeight }}
                >
                  <PagePicture
                    issueId={issueId}
                    coverUrl={page === 1 ? coverUrl : null}
                    page={page}
                    width="100%"
                    pictures={pictures}
                    readsText={hasText && shown.includes(page)}
                    isShown={shown.includes(page)}
                  >
                    <WordMarks {...marksOn(page)} />
                  </PagePicture>
                  <PageFailures pictures={pictures} pages={[page]} isShown={shown.includes(page)} shares={[1]} rightToLeft={false} />
                  {isBookmarked(page) && <Hanging><Sign data-sign={page}><BookmarkSign hasNote={hasNote(page)} /></Sign></Hanging>}
                </Page>
              )
            })}
          </Strip>
        )}
      </Scroller>
    </Stage>
  )
}
