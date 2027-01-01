/** A tap this near to the left or right edge turns: a share of the width that one page has, and the least in CSS pixels. */
const SHARE = 0.125
const LEAST = 48

/** How wide the edges of some pages side by side are. Further in, a tap belongs to the words and the controls. */
export function edgeWidth(width: number, pagesSideBySide: number): number {
  return Math.max(LEAST, width / pagesSideBySide * SHARE)
}
