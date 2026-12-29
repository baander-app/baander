import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

const titlesAndIssues = /^\/api\/reading\/(?:search|(?:publications|issues)(?:\/[^/]+(?:\/issues)?)?)$/

export const readingLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    // Titles and issues carry the member's positions and read marks. A change of the catalog, such
    // as an import or a correction, reaches this family too, because activity depends on catalog.
    family: 'activity',
    matches: key => firstKeyMatches(key, titlesAndIssues) || keyStartsWith(key, '/api/user/continue-reading'),
  },
  {
    family: 'catalog',
    matches: key => keyStartsWith(key, '/api/admin/reading/review'),
  },
]
