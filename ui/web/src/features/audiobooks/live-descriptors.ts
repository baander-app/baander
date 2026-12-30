import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

const authorsAndSeries = /^\/api\/audiobooks\/(?:authors|series)$/
const books = /^\/api\/audiobooks(?:\/(?!(?:authors|series)$)[^/]+)?$/

export const audiobookLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    // Books carry the member's place and finished mark. A change of the catalog, such as an import
    // or a correction, reaches this family too, because activity depends on catalog.
    family: 'activity',
    matches: key => firstKeyMatches(key, books) || keyStartsWith(key, '/api/user/continue-listening'),
  },
  {
    // A position changes neither, so listening does not read them again.
    family: 'catalog',
    matches: key => firstKeyMatches(key, authorsAndSeries) || firstKeyMatches(key, /^\/api\/admin\/audiobooks\//),
  },
]
