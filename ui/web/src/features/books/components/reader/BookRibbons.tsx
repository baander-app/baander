import type { CSSProperties } from 'react'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import type { BookPage } from '../../lib/book-pages'

/** Stays below the upper bar while that is shown. */
const Sign = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  pointer-events: none;
  transform: translate(var(--sign-x), max(var(--sign-y), var(--upper-bar)));
  [data-rested] & { transform: translate(var(--sign-x), var(--sign-y)); }
`

interface BookRibbonsProps {
  pages: readonly BookPage[]
}

/** The ribbons of the bookmarks in sight, at the upper outer corners of their pages. */
export function BookRibbons({ pages }: BookRibbonsProps) {
  return pages.filter(({ bookmarks }) => bookmarks.length > 0).map(({ ribbonAt: { x, y }, annotated }) => (
    <Sign key={x} data-sign="" style={{ '--sign-x': `${x}px`, '--sign-y': `${y}px` } as CSSProperties}>
      <BookmarkSign hasNote={annotated !== undefined} />
    </Sign>
  ))
}
