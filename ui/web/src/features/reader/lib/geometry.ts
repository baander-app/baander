import { SIGN_INSET, SIGN_WIDTH } from './thresholds'

export interface Point {
  x: number
  y: number
}

export interface Size {
  width: number
  height: number
}

/** A part of the stage, the area that shows the pages. */
export interface Area extends Size {
  left: number
  top: number
}

/** Where the ribbon of a bookmark hangs on a page: in its upper outer corner. */
export function ribbonPlace({ left, top, width }: Area, isLeft: boolean): Point {
  return { x: isLeft ? left + SIGN_INSET : left + width - SIGN_INSET - SIGN_WIDTH, y: Math.max(0, top) }
}
