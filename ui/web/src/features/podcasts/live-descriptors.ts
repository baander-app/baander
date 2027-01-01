import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

export const podcastLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    // Episodes carry the member's place and finished mark, and a show the member's choices for it. A change
    // of the catalog, such as an import or a correction, reaches this family too, because activity
    // depends on catalog.
    family: 'activity',
    matches: key => firstKeyMatches(key, /^\/api\/podcasts\/(?:shows\/[^/]+(?:\/episodes)?|episodes(?:\/[^/]+)?)$/)
      || keyStartsWith(key, '/api/user/continue-listening/episodes'),
  },
  {
    // The list of shows and the subscriptions hold nothing of what the member hears, so listening does not read them again.
    family: 'catalog',
    matches: key => keyStartsWith(key, '/api/podcasts/shows')
      || keyStartsWith(key, '/api/podcasts/subscriptions')
      || firstKeyMatches(key, /^\/api\/admin\/podcasts\//),
  },
]
