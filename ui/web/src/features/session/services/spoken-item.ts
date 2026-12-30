import type { SpokenItemResource, SpokenItemResourceFilesItem } from '@/shared/api-client/gen/endpoints'
import { RESTART_AFTER_SECONDS } from './playback-execution'

export type SpokenKind = 'book' | 'episode'

/** An episode is one file, which has the episode's ID; the files of a book have IDs of their own. */
export function kindOf({ publicId, files }: SpokenItemResource): SpokenKind {
  return files[0]?.publicId === publicId ? 'episode' : 'book'
}

export interface SpokenPlace {
  index: number
  file: SpokenItemResourceFilesItem
  /** Seconds from the beginning of the file. */
  offset: number
}

/**
 * Where a time in the whole book or episode lies. The end of a file is the beginning of the next
 * one, and a time past the end is the end of the last file.
 */
export function placeAt(item: SpokenItemResource, time: number): SpokenPlace {
  const index = Math.max(0, item.files.findLastIndex(file => file.start <= time))
  const file = item.files[index]
  return { index, file, offset: Math.min(Math.max(0, time - file.start), file.duration) }
}

/** The time in the whole item of a place in one of its files, or null for a file it does not have. */
export function timeAt(item: SpokenItemResource, fileId: string, offset: number): number | null {
  const file = item.files.find(({ publicId }) => publicId === fileId)
  return file ? file.start + offset : null
}

export interface ChapterSpan {
  index: number
  title: string | null
  start: number
  end: number
}

/**
 * The chapter that a time lies in, or the whole item when it has no chapters. A chapter lasts until
 * the next one begins, and the first one begins with the item, so that every time lies in one.
 */
export function chapterAt({ chapters, duration }: SpokenItemResource, time: number): ChapterSpan {
  const index = Math.max(0, chapters.findLastIndex(chapter => chapter.start <= time))

  return {
    index,
    title: chapters[index]?.title ?? null,
    start: index === 0 ? 0 : chapters[index].start,
    end: chapters[index + 1]?.start ?? duration,
  }
}

/** The beginning of the chapter, or of the one before while it has hardly begun. */
export function previousChapterStart(item: SpokenItemResource, time: number): number {
  const { index, start } = chapterAt(item, time)

  return time - start > RESTART_AFTER_SECONDS || index === 0 ? start : chapterAt(item, item.chapters[index - 1].start).start
}

/** Null in the last chapter. */
export function nextChapterStart(item: SpokenItemResource, time: number): number | null {
  return item.chapters[chapterAt(item, time).index + 1]?.start ?? null
}

/** How many seconds play goes back after a pause of at least so many milliseconds. */
const SECONDS_BACK = [
  { pausedMs: 24 * 3_600_000, seconds: 20 },
  { pausedMs: 3_600_000, seconds: 10 },
  { pausedMs: 60_000, seconds: 3 },
]

/** A place may be this far ahead of where play was expected without a move, in seconds. */
const DRIFT_SECONDS = 3

/** Whether somebody moved play, where it neither went on nor back a little after a pause. */
export function hasMoved(from: number, to: number, drift = 0): boolean {
  return to > from + drift || to < from - SECONDS_BACK[0].seconds
}

/** The same for what another device reports, whose clock and connection leave some seconds of doubt. */
export const hasMovedElsewhere = (from: number, to: number) => hasMoved(from, to, DRIFT_SECONDS)

/** Where play goes on after a pause. */
export function timeAfterPause(time: number, pausedMs: number): number {
  const back = SECONDS_BACK.find(step => pausedMs >= step.pausedMs)

  return Math.max(0, time - (back?.seconds ?? 0))
}
