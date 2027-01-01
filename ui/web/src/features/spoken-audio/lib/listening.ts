import type { Chapter, ListenedItem, ListeningState } from '../types'

const MINUTE_MS = 60_000

export function isFinished({ finishedAt }: Pick<ListeningState, 'finishedAt'>): boolean {
  return finishedAt !== null
}

export function isStarted(listening: ListeningState): listening is ListeningState & { position: NonNullable<ListeningState['position']> } {
  return listening.position !== null
}

/** A length in hours and minutes, such as "9 h 42 min", or null for one that nobody knows. */
export function lengthText(milliseconds: number): string
export function lengthText(milliseconds: number | null): string | null
export function lengthText(milliseconds: number | null): string | null {
  if (milliseconds === null) return null
  const minutes = Math.max(1, Math.round(milliseconds / MINUTE_MS))
  const hours = Math.floor(minutes / 60)
  const rest = minutes % 60

  if (hours === 0) return `${rest} min`
  return rest === 0 ? `${hours} h` : `${hours} h ${rest} min`
}

/** How much of a started item is left, or null for one that is not begun, is finished or has no known length. */
export function leftText({ listening, durationMs }: Pick<ListenedItem, 'listening' | 'durationMs'>): string | null {
  if (!isStarted(listening) || durationMs === null) return null

  return `${lengthText(durationMs - listening.position.timeMs)} left`
}

/** The chapter that a member stopped in, or null for an item that is not started. */
export function chapterOfPosition(chapters: readonly Chapter[], listening: ListeningState): number | null {
  return isStarted(listening) ? chapterAtTime(chapters, listening.position.timeMs) : null
}

export function chapterAtTime(chapters: readonly Chapter[], timeMs: number): number | null {
  if (chapters.length === 0) return null

  return Math.max(0, chapters.findLastIndex(({ startMs }) => startMs <= timeMs))
}

export function chapterName({ title }: Pick<Chapter, 'title'>, index: number): string {
  return title ?? `Chapter ${index + 1}`
}
