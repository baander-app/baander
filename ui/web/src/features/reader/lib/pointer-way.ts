import type { Point } from './geometry'

/** How far a pointer has to go within `WAY_COUNTS_MS` to ask for the controls, in px. A hand that rests on the mouse stays below. */
const WAKING_WAY = 40
const WAY_COUNTS_MS = 1000

/** This near the upper or the lower edge a pointer is on its way to a bar, in px. */
const BAR_ROOM = 96

/** The share of the width at each side where a pointer finds the button that turns the page. */
const TURN_ROOM = 1 / 8

export type Side = 'left' | 'right'

/** The side whose turn button a pointer is near, or null in the middle. */
export function sideNear({ x }: Point, width: number): Side | null {
  if (x < width * TURN_ROOM) return 'left'

  return x > width * (1 - TURN_ROOM) ? 'right' : null
}

/** Tells a pointer that wants the controls from a hand that rests. */
export class PointerWay {
  private last: Point | null = null
  private steps: { at: number; length: number }[] = []

  /**
   * @param point within the area of the pages
   * @param height of that area
   * @param at the time of the movement, in ms
   * @returns whether the movement asks for the controls
   */
  move(point: Point, height: number, at: number): boolean {
    const { last } = this
    this.last = point
    // A browser also tells of a pointer that stands still while the page changes below it.
    const length = last ? Math.hypot(point.x - last.x, point.y - last.y) : 0
    if (length === 0) return false
    this.steps = [...this.steps.filter(step => at - step.at < WAY_COUNTS_MS), { at, length }]
    const isNearBar = point.y < BAR_ROOM || point.y > height - BAR_ROOM
    if (!isNearBar && this.steps.reduce((way, step) => way + step.length, 0) < WAKING_WAY) return false
    this.steps = []

    return true
  }

  /** The pointer has left the pages. */
  leave(): void {
    this.last = null
    this.steps = []
  }
}
