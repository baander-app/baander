import type { SpokenItemResource, SpokenItemResourceFilesItem } from '@/shared/api-client/gen/endpoints'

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
