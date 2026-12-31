import type { CSSProperties } from 'react'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import type { Area } from '@/features/reader/lib/geometry'
import { SIGN_INSET, SIGN_WIDTH } from '@/features/reader/lib/thresholds'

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
  /** The pages in sight that a bookmark stands on, and whether each is the left one of two. */
  pages: readonly { box: Area; isLeft: boolean }[]
}

/** The ribbons of the bookmarks in sight, at the upper outer corners of their pages. */
export function BookRibbons({ pages }: BookRibbonsProps) {
  return pages.map(({ box, isLeft }) => {
    const x = isLeft ? box.left + SIGN_INSET : box.left + box.width - SIGN_INSET - SIGN_WIDTH

    return (
      <Sign
        key={`${box.left}`}
        data-sign=""
        style={{ '--sign-x': `${x}px`, '--sign-y': `${Math.max(0, box.top)}px` } as CSSProperties}
      >
        <BookmarkSign />
      </Sign>
    )
  })
}
