import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

const titlesAndIssues = /^\/api\/reading\/(?:search|(?:publications|issues)(?:\/[^/]+(?:\/issues)?)?)$/
const marks = /^\/api\/reading\/issues\/[^/]+\/marks$/

export const readingLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    // Titles and issues carry the member's positions and read marks. A change of the catalog, such as an
    // import or a correction, reaches this family too, because activity depends on catalog.
    family: 'activity',
    matches: key => firstKeyMatches(key, titlesAndIssues) || keyStartsWith(key, '/api/user/continue-reading'),
  },
  {
    // Apart from the positions, which change with every turn of a page.
    family: 'marks',
    matches: key => firstKeyMatches(key, marks) || keyStartsWith(key, '/api/user/reading-marks'),
  },
  {
    family: 'catalog',
    matches: key => keyStartsWith(key, '/api/admin/reading/review'),
  },
]
