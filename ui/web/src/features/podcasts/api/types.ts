import type {
  AdministeredPodcastEpisodeResource,
  AdministeredPodcastShowResource,
  ContinuedPodcastEpisodeResource,
  CorrectPodcastEpisodeRequest,
  CorrectPodcastShowRequest,
  PodcastEpisodeDetailResource,
  PodcastEpisodeResource,
  PodcastEpisodeReviewResource,
  PodcastEpisodeReviewResourceReason,
  PodcastEpisodeSummaryResource,
  PodcastShowChoiceResource,
  PodcastShowDetailResource,
  PodcastShowIndexSort,
  PodcastShowResource,
} from '@/shared/api-client/gen/endpoints'

export type Show = PodcastShowResource
/** A show with its description and with the order and the speed that the member chose for it. */
export type ShowDetail = PodcastShowDetailResource
export type ShowChoice = PodcastShowChoiceResource
export type ShowOrder = PodcastShowIndexSort
export type AdministeredShow = AdministeredPodcastShowResource
export type EpisodeSummary = PodcastEpisodeSummaryResource
/** An episode with the member's place in it. */
export type Episode = PodcastEpisodeResource
export type EpisodeDetail = PodcastEpisodeDetailResource
/** A started episode, or the one that follows the last finished one of a show with the oldest first. */
export type ContinuedEpisode = ContinuedPodcastEpisodeResource
export type AdministeredEpisode = AdministeredPodcastEpisodeResource
export type EpisodeReview = PodcastEpisodeReviewResource
export type EpisodeReviewReason = PodcastEpisodeReviewResourceReason
/** What a correction changes: a field that is null is emptied, and one that is left out stays. */
export type ShowCorrection = CorrectPodcastShowRequest
export type EpisodeCorrection = CorrectPodcastEpisodeRequest
