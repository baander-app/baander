import type { Chapter, ListeningState } from '../types'

export const MINUTE = 60_000
export const HOUR = 60 * MINUTE

export const NOT_BEGUN: ListeningState = { position: null, finishedAt: null, speed: null, updatedAt: null }
export const FINISHED: ListeningState = {
  position: null,
  finishedAt: '2026-12-20T10:00:00Z',
  speed: null,
  updatedAt: '2026-12-20T10:00:00Z',
}

export function stoppedAt(timeMs: number): ListeningState {
  return { ...NOT_BEGUN, position: { file: 'part-1', offsetMs: timeMs, timeMs }, updatedAt: '2026-12-20T10:00:00Z' }
}

/** Chapters that follow each other, each as long as the others. */
export function chaptersOf(count: number, lengthMs = 10 * MINUTE): Chapter[] {
  return Array.from({ length: count }, (_, index) => ({
    title: `Part ${index + 1}`,
    startMs: index * lengthMs,
    endMs: (index + 1) * lengthMs,
  }))
}
