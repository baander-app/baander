import type {
  AdministeredAudiobookResource,
  AudiobookChapterResource,
  AudiobookDetailResource,
  AudiobookFileResource,
  AudiobookGroupResource,
  AudiobookIndexSort,
  AudiobookResource,
  AudiobookReviewResource,
  AudiobookReviewResourceReason,
  AudiobookSummaryResource,
  CorrectAudiobookRequest,
  ListeningStateResource,
} from '@/shared/api-client/gen/endpoints'

export type BookSummary = AudiobookSummaryResource
/** A book with the member's place in it. */
export type Audiobook = AudiobookResource
export type AudiobookDetail = AudiobookDetailResource
/** A book with its files and what was corrected, for administrators. */
export type AdministeredAudiobook = AdministeredAudiobookResource
export type BookChapter = AudiobookChapterResource
export type BookFile = AudiobookFileResource
/** An author or a series, which its name alone identifies. */
export type BookGroup = AudiobookGroupResource
export type BookOrder = AudiobookIndexSort
export type ListeningState = ListeningStateResource
export type BookReview = AudiobookReviewResource
export type BookReviewReason = AudiobookReviewResourceReason
/** What a correction changes: a field that is null or empty is emptied, and one that is left out stays. */
export type BookCorrection = CorrectAudiobookRequest
