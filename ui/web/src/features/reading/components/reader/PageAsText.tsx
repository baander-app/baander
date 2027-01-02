import { useEffect, useEffectEvent, useLayoutEffect, useRef, type MouseEvent, type RefObject } from 'react'
import styled from 'styled-components'
import { textSizeInPx, useBookLook } from '@/features/books/stores/book-look-store'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { PageWords } from '../../services/use-reader-queries'
import { passageText, type PageText } from './word-selection'

/** Over the pages and below the bars, on the paper that the reader says in `data-paper`. */
const Sheet = styled.div`
  position: absolute;
  inset: 0;
  padding: calc(var(--upper-bar) + var(--space-lg)) var(--space-lg) calc(var(--lower-bar) + var(--space-xl));
  overflow-y: auto;
  overscroll-behavior: contain;
  outline: none;
  background-color: #fff;
  color: #000;

  [data-paper='warm'] & { background-color: var(--reader-paper-warm); }
  [data-paper='dimmed'] & { background-color: var(--reader-paper-dimmed); }

  [data-paper='inverted'] & {
    background-color: #000;
    color: #fff;
  }
`

/** A line has as many letters as in a book. */
const Text = styled.article`
  max-width: 38em;
  margin: 0 auto;
  font-family: var(--font-ui);
  line-height: 1.6;
  overflow-wrap: break-word;

  > p { margin: 0 0 1em; }
`

const PageName = styled.h2`
  ${textRole('body-sm')}
  margin: 0 0 var(--space-md);
  opacity: 0.7;

  p + & { margin-top: var(--space-xl); }
`

const Turns = styled.div`
  display: flex;
  max-width: 38rem;
  justify-content: space-between;
  gap: var(--space-sm);
  margin: var(--space-xl) auto 0;
`

const paragraphsOf = (text: PageText) => text.words.length === 0
  ? []
  : passageText(text, { first: 0, last: text.words.length - 1 }).split('\n')

interface PageAsTextProps {
  ref: RefObject<HTMLDivElement | null>
  pages: readonly number[]
  words: ReadonlyMap<number, PageWords>
  /** The direction of the last turn. */
  forward: boolean
  /** Whether a turn led to the pages, and no jump. */
  byTurn: boolean
  hasPrevious: boolean
  hasNext: boolean
  onTurn: (step: 1 | -1) => void
  onTap: () => void
}

/** The words of the shown pages as paragraphs that flow into the window, for small print on a small screen. */
export function PageAsText({ ref, pages, words, forward, byTurn, hasPrevious, hasNext, onTurn, onTap }: PageAsTextProps) {
  const { look: { size } } = useBookLook()
  const [first] = pages
  const openedAt = useRef<number | null>(first)
  const shown = pages.map(page => ({ page, known: words.get(page) }))
  const isEmpty = shown.every(({ known }) => known?.text?.words.length === 0)

  useLayoutEffect(() => { if (ref.current) ref.current.scrollTop = 0 }, [ref, first])
  // Pages without words, such as advertisements, are passed over at a turn. The one that was opened stays.
  const passOver = useEffectEvent(() => {
    if (first === openedAt.current || !byTurn) return
    openedAt.current = null
    if (forward ? hasNext : hasPrevious) onTurn(forward ? 1 : -1)
  })
  useEffect(() => { if (isEmpty) passOver() }, [isEmpty, first])

  const tap = ({ target }: MouseEvent) => {
    const isPressed = target instanceof Element && target.closest('button')
    if (!isPressed && document.getSelection()?.isCollapsed !== false) onTap()
  }

  return (
    <Sheet ref={ref} data-page-text="" onClick={tap}>
      <Text style={{ fontSize: textSizeInPx(size) }}>
        {shown.flatMap(({ page, known }) => [
          <PageName key={page}>Page {page}</PageName>,
          ...known?.text
            ? paragraphsOf(known.text).map((paragraph, index) => <p key={`${page}-${index}`}>{paragraph}</p>)
            : [<p key={`${page}-none`} role="status">{known?.failed ? 'The words of this page could not be read.' : 'Loading the words…'}</p>],
        ])}
        {isEmpty && <p>{pages.length > 1 ? 'These pages have no words.' : 'This page has no words.'}</p>}
      </Text>
      <Turns>
        <Button variant="secondary" disabled={!hasPrevious} onClick={() => onTurn(-1)}>Previous page</Button>
        <Button variant="secondary" disabled={!hasNext} onClick={() => onTurn(1)}>Next page</Button>
      </Turns>
    </Sheet>
  )
}
