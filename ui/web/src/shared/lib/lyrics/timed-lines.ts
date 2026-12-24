import type { Lrc, Lyric } from './lrc'

/** How much earlier than its time a line is shown when the file has no offset, in seconds. */
const DEFAULT_LEAD = 0.15

/** The lines in the order in which they are sung. A positive offset in the file shows them sooner. */
export function timedLines(lrc: Lrc): Lyric[] {
  const offset = Number.parseInt(lrc.info.offset ?? '', 10)
  const lead = Number.isNaN(offset) ? DEFAULT_LEAD : offset / 1000

  return lrc.lyrics
    .map(({ timestamp, content }) => ({ timestamp: Math.max(0, timestamp - lead), content }))
    .sort((a, b) => a.timestamp - b.timestamp)
}

/** The line that is sung at this position, or -1 before the first one. */
export function lineAt(lines: readonly Lyric[], seconds: number): number {
  return lines.findLastIndex(({ timestamp }) => timestamp <= seconds)
}
