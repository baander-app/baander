import type { Point, SheetPlace, Size } from './page-geometry'
import { SIGHT_EDGE } from './reader-thresholds'

/** The distance to the words, which leaves room for the handles below them. */
const BESIDE = 12
const EDGE = 8

/** The bar stands above the words, below them where there is no room, and over them where neither has any. */
export function placeBar(around: SheetPlace, bar: Size, stage: Size): Point {
  const above = around.top - BESIDE - bar.height
  const below = around.top + around.height + 2 * BESIDE
  const lowest = stage.height - SIGHT_EDGE - bar.height
  const middle = around.left + around.width / 2 - bar.width / 2

  return {
    x: Math.max(EDGE, Math.min(middle, stage.width - bar.width - EDGE)),
    y: above >= SIGHT_EDGE ? Math.min(above, lowest) : below <= lowest ? Math.max(SIGHT_EDGE, below) : SIGHT_EDGE,
  }
}
