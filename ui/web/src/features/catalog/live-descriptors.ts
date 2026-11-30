import {
  firstKeyMatches,
  keyStartsWith,
  type LiveQueryDescriptor
} from '@/shared/live/descriptor-types'

const peopleQueryPath = /^\/api\/(?:people(?:\/[^/]+(?:\/credits)?)?|(?:movies|artists)\/[^/]+\/(?:credits|person)|tv\/(?:series|episodes)(?:\/[^/]+(?:\/(?:credits|episodes))?)?)$/

const directorQueryPath = /^\/api\/movies\/directors(?:\/[^/]+(?:\/movies)?)?$/

export const catalogLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'catalog',
    matches: (key) =>
      !firstKeyMatches(key, directorQueryPath) && !keyStartsWith(key, '/api/movies/search') && (
        keyStartsWith(key, 'catalog', 'binary-image') ||
        keyStartsWith(key, 'album-duplicates') ||
        keyStartsWith(key, 'catalog', 'timeline') ||
        firstKeyMatches(
          key,
          /^\/api\/(albums|artists|songs|movies)\/(?:[^/]+)?$/
        ) ||
        keyStartsWith(key, '/api/genres/')
      )
  },
  {
    family: 'catalog',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 30000,
    matches: (key) => firstKeyMatches(key, directorQueryPath) || firstKeyMatches(key, peopleQueryPath)
  },
  {
    family: 'catalog',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 5000,
    matches: (key) => keyStartsWith(key, 'catalog', 'video-playback-information') ||
      keyStartsWith(key, 'catalog', 'video-intro-segments')
  },
  {
    family: 'catalog',
    matches: (key) => firstKeyMatches(
      key,
      /^\/api\/movies\/(?:collections|franchises)(?:\/[^/]+)?$/
    )
  },
  {
    family: 'catalog',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 30000,
    matches: (key) => keyStartsWith(key, '/api/movies/search')
      || keyStartsWith(key, '/api/movies/search/people')
  },
  {
    family: 'lyrics',
    matches: (key) => firstKeyMatches(key, /^\/api\/songs\/[^/]+\/lyrics$/)
  },
  {
    family: 'lyrics',
    refreshPolicy: 'demand',
    matches: (key) => keyStartsWith(key, '/api/lyrics/search')
  },
  {
    family: 'admin-metadata',
    refreshPolicy: 'demand',
    matches: (key) =>
      firstKeyMatches(
        key,
        /^\/api\/admin\/metadata\/match\/[^/]+\/[^/]+\/(?:candidates|comparison)$/
      )
  },
  {
    family: 'activity',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 5000,
    matches: (key) => keyStartsWith(key, 'catalog', 'episode-successor') ||
      keyStartsWith(key, '/api/user/continue-watching') ||
      keyStartsWith(key, '/api/user/up-next')
  },
  {
    family: 'activity',
    matches: (key) =>
      keyStartsWith(key, '/api/activity/history') ||
      keyStartsWith(key, '/api/user/recent') ||
      keyStartsWith(key, '/api/user/movies/recent') ||
      keyStartsWith(key, '/api/user/movies/loved') ||
      keyStartsWith(key, '/api/user/movies/loved/state') ||
      keyStartsWith(key, '/api/activity/loved')
  },
  {
    family: 'recommendations',
    matches: (key) =>
      keyStartsWith(key, '/api/recommendations/') ||
      keyStartsWith(key, '/api/recommendations/for-you')
  },
  {
    family: 'radio',
    matches: (key) => keyStartsWith(key, 'catalog', 'starred-stations')
  }
]
