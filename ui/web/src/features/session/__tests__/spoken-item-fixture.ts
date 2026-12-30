import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'

/** A book with files of the given lengths in seconds, named part1, part2 and so on. */
export function spokenItem(lengths: number[], chapters: SpokenItemResource['chapters'] = []): SpokenItemResource {
  const files = lengths.map((duration, index) => ({
    publicId: `part${index + 1}`,
    start: lengths.slice(0, index).reduce((sum, length) => sum + length, 0),
    duration,
  }))

  return {
    publicId: 'spokenItem00000000001',
    title: 'The Lighthouse Keeper',
    byline: 'Ellen Winther',
    coverUrl: null,
    duration: lengths.reduce((sum, length) => sum + length, 0),
    files,
    chapters,
  }
}

/** One chapter for each file, as a book of one file per chapter has them. */
export function spokenItemWithChapters(lengths: number[]): SpokenItemResource {
  const item = spokenItem(lengths)

  return {
    ...item,
    chapters: item.files.map(({ start, duration }, index) => ({
      title: `Chapter ${index + 1}`,
      start,
      end: start + duration,
    })),
  }
}
