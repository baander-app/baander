import type {
  AdministeredPodcastEpisodeResource,
  AdministeredPodcastShowResource,
  BroughtPodcastListResource,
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
  PodcastSubscriptionResource,
  PodcastSubscriptionsResource,
  PodcastSubscriptionsResourceList,
  PodcastSubscriptionsResourceListRefusedItem,
  SubscribeToPodcastRequest,
} from '@/shared/api-client/gen/endpoints'

export type Show = PodcastShowResource
/** A show with its description and with what the member chose for it: the order, the speed and the messages. */
export type ShowDetail = PodcastShowDetailResource
export type ShowChoice = PodcastShowChoiceResource
export type ShowOrder = PodcastShowIndexSort
/** The feed of a show with its address, which only administrators and the member who subscribed get. */
export type Feed = PodcastSubscriptionResource
/** What the member subscribed to, and the libraries that take another podcast. */
export type Subscriptions = PodcastSubscriptionsResource
export type NewSubscription = SubscribeToPodcastRequest
/** What the server makes of a list of podcasts from another app. */
export type BroughtList = BroughtPodcastListResource
/** Either half of what is left of such lists: what is still to come, and what could not be added. */
export type ListPart = keyof PodcastSubscriptionsResourceList
export type RefusedPodcast = PodcastSubscriptionsResourceListRefusedItem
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
