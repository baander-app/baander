import {
  firstKeyMatches,
  keyStartsWith,
  type LiveQueryDescriptor,
} from '@/shared/live/descriptor-types'

const presetListPath = /^\/api\/devices\/[^/]+\/download-presets$/

export const downloadsLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'downloads',
    matches: key => keyStartsWith(key, '/api/downloads')
      || firstKeyMatches(key, /^\/api\/downloads\/[^/]+/),
  },
  {
    family: 'downloads',
    refreshPolicy: 'demand',
    matches: key => firstKeyMatches(key, presetListPath),
  },
]
