import type { AudiobookChapterResource, ListeningStateResource } from '@/shared/api-client/gen/endpoints'

/** A chapter of a book or an episode, with times from its beginning. */
export type Chapter = AudiobookChapterResource
/** Where a member is in a book or an episode. */
export type ListeningState = ListeningStateResource

export interface ListenedItem {
  publicId: string
  durationMs: number
  listening: ListeningState
}
