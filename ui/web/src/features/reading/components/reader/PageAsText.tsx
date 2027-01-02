import { useEffect, useEffectEvent, useLayoutEffect, useRef, type RefObject } from 'react'
import styled from 'styled-components'
import { textSizeInPx, useBookLook, type TextSize } from '@/features/books/stores/book-look-store'
import { Button } from '@/shared/components/ui/button'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { textRole, touchSize } from '@/shared/theme'
import type { PageWords } from '../../services/use-reader-queries'
import { paragraphsOf, type Paragraph } from './page-paragraphs'
import { pageAspect } from './page-spreads'
import { spreadsAround, turnPage, type ReaderChange, type ReaderState } from './reader-state'
import { useTextGestures } from './use-text-gestures'

/** Over the pages and below the bars, on the paper that the reader says in `data-paper`. */
const Sheet = styled.div`
  position: absolute;
  inset: 0;
  /* What stands above the lower bar would cover the end of the text. */
  padding: calc(var(--upper-bar) + var(--space-lg)) var(--space-lg) calc(var(--lower-bar) + var(--way-on, 0px) + var(--space-xl));
  overflow: hidden auto;
  overscroll-behavior: contain;
  outline: none;
  background-color: #fff;
  color: #000;
  /* The browser scrolls up and down, and a finger that goes sideways turns. */
  touch-action: pan-y;

  [data-paper='warm'] & { background-color: var(--reader-paper-warm); }
  [data-paper='dimmed'] & { background-color: var(--reader-paper-dimmed); }

  [data-paper='inverted'] & {
    background-color: #000;
    color: #fff;
  }
`

/** The width of a line by the size of its letters, as in a book. */
const LETTERS = 38

/** It follows a finger that may turn. */
const Text = styled.article`
  max-width: ${LETTERS}em;
  margin: 0 auto;
  font-family: var(--font-ui);
  line-height: 1.6;
  overflow-wrap: break-word;

  &[data-settles] { transition: transform 120ms ease-out; }

  > p { margin: 0 0 1em; }

  > h3 {
    margin: 1.2em 0 0.5em;
    font-weight: 600;
    line-height: 1.25;
  }
`

/** How much larger than the text a headline is. */
const HEADLINE = 1.3

const PageName = styled.h2`
  ${textRole('body-sm')}
  margin: 0 0 var(--space-md);
  opacity: 0.7;

  &:not(:first-child) { margin-top: var(--space-xl); }
`

/** The outline that a find has on a page, in the same colors. */
const Find = styled.mark`
  border-radius: 2px;
  outline: 2px solid var(--mark-find);
  outline-offset: 1px;
  background: none;
  color: inherit;
`

const Turns = styled.div`
  display: flex;
  justify-content: space-between;
  gap: var(--space-sm);
  margin: var(--space-xl) auto 0;

  > button { ${touchSize} }
`

function Words({ isHeadline, parts, size }: Paragraph & { size: TextSize }) {
  const words = parts.map(({ text, match }, index) => match === null ? text : <Find key={index}>{text}</Find>)

  return isHeadline ? <h3 style={{ fontSize: textSizeInPx(size) * HEADLINE }}>{words}</h3> : <p>{words}</p>
}

interface PageAsTextProps {
  ref: RefObject<HTMLDivElement | null>
  state: ReaderState
  change: (change: ReaderChange) => void
  words: ReadonlyMap<number, PageWords>
  /** The page whose finds somebody has stepped to. */
  chosenPage: number | null
  onTap: () => void
}

/** The words of the shown pages as paragraphs that flow into the window, for small print on a small screen. */
export function PageAsText({ ref, state, change, words, chosenPage, onTap }: PageAsTextProps) {
  const { look: { size } } = useBookLook()
  const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
  const gestures = useTextGestures({ state, change, onTap })
  const { before, shown: pages, after } = spreadsAround(state)
  const { forward } = state
  const [first] = pages
  const openedAt = useRef<number | null>(first)
  const shown = pages.map(page => {
    const { text = null, failed = false } = words.get(page) ?? {}

    return { page, failed, paragraphs: text && paragraphsOf(text, pageAspect(state.pageSizes, page)) }
  })
  const isEmpty = shown.every(({ paragraphs }) => paragraphs?.length === 0)

  useLayoutEffect(() => { if (ref.current) ref.current.scrollTop = 0 }, [ref, first])
  const hasChosenFind = chosenPage !== null
    && words.get(chosenPage)?.text?.words.some(({ match }) => match !== null) === true
  useLayoutEffect(() => {
    if (hasChosenFind) ref.current?.querySelector('mark')?.scrollIntoView({ block: 'center' })
  }, [ref, first, hasChosenFind])
  // Pages without words, such as advertisements, are passed over at a turn. The one that was opened stays.
  const passOver = useEffectEvent(() => {
    if (first === openedAt.current || state.turnsSinceJump === 0) return
    openedAt.current = null
    if (forward ? after : before) change(turnPage(forward ? 1 : -1))
  })
  useEffect(() => { if (isEmpty) passOver() }, [isEmpty, first])

  return (
    // The server does not tell the language of an issue, and the one of the application would be a wrong one.
    <Sheet ref={ref} data-page-text="" {...gestures}>
      {/* Another page is another text, which comes at once instead of from where the finger left the last one. */}
      <Text
        key={first}
        lang=""
        data-settles={(state.settles && !reducedMotion) || undefined}
        style={{
          fontSize: textSizeInPx(size),
          transform: state.swipe !== 0 && !reducedMotion ? `translateX(${state.swipe}px)` : undefined,
        }}
      >
        {shown.flatMap(({ page, failed, paragraphs }) => [
          <PageName key={page}>Page {page}</PageName>,
          ...paragraphs?.map((paragraph, index) => <Words key={`${page}-${index}`} size={size} {...paragraph} />)
            ?? [<p key={`${page}-none`} role="status">{failed ? 'The words of this page could not be read.' : 'Loading the words…'}</p>],
        ])}
        {isEmpty && <p>{pages.length > 1 ? 'These pages have no words.' : 'This page has no words.'}</p>}
      </Text>
      <Turns style={{ maxWidth: textSizeInPx(size) * LETTERS }}>
        <Button variant="secondary" disabled={!before} onClick={() => change(turnPage(-1))}>Previous page</Button>
        <Button variant="secondary" disabled={!after} onClick={() => change(turnPage(1))}>Next page</Button>
      </Turns>
    </Sheet>
  )
}
