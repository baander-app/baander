import type { CSSProperties } from 'react'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import type { Point } from '@/features/reader/lib/geometry'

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
  /** Where they hang. */
  places: readonly Point[]
}

/** The ribbons of the bookmarks in sight, at the upper outer corners of their pages. */
export function BookRibbons({ places }: BookRibbonsProps) {
  return places.map(({ x, y }) => (
    <Sign key={x} data-sign="" style={{ '--sign-x': `${x}px`, '--sign-y': `${y}px` } as CSSProperties}>
      <BookmarkSign />
    </Sign>
  ))
}
