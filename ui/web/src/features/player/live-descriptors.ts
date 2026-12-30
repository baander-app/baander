import { firstKeyMatches, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

export const playerLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'catalog',
    refreshPolicy: 'demand',
    matches: key => firstKeyMatches(key, /^\/api\/spoken-items\//),
  },
]
