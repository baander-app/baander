import type { Area, Point, Size } from '../lib/geometry'
import { SIGHT_EDGE } from '../lib/thresholds'

/** The distance to the words. */
const BESIDE = 12
/** The same below them, which leaves room for the handles. */
const BELOW = 2 * BESIDE
const EDGE = 8

/** The bar stands above the words, below them where there is no room, and over them where neither has any. */
export function placeBar(around: Area, bar: Size, stage: Size, distanceBelow = BELOW): Point {
  const above = around.top - BESIDE - bar.height
  const below = around.top + around.height + distanceBelow
  const lowest = stage.height - SIGHT_EDGE - bar.height
  const middle = around.left + around.width / 2 - bar.width / 2

  return {
    x: Math.max(EDGE, Math.min(middle, stage.width - bar.width - EDGE)),
    y: above >= SIGHT_EDGE ? Math.min(above, lowest) : below <= lowest ? Math.max(SIGHT_EDGE, below) : SIGHT_EDGE,
  }
}
