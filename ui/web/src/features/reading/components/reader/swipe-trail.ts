import type { Point } from '@/features/reader/lib/geometry'
import { FLICK_WINDOW_MS } from './reader-thresholds'

/** Where a finger was, and when, in px and ms. */
export interface Moment {
  at: Point
  time: number
}

/** The last moments of a swipe, which tell how quick it ends. */
export function withMoment(trail: readonly Moment[], moment: Moment): Moment[] {
  return [...trail.filter(({ time }) => moment.time - time < FLICK_WINDOW_MS), moment]
}

/** How quick the finger went sideways as it let go, in px per ms. */
export function speedAtEnd([first]: readonly Moment[], { at, time }: Moment): number {
  const passed = first ? time - first.time : 0

  return passed > 0 ? (at.x - first.at.x) / passed : 0
}
