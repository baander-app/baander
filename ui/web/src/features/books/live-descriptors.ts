import { firstKeyMatches, keyStartsWith, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

const authorsAndSeries = /^\/api\/books\/(?:authors|series)$/
const booksAndMarks = /^\/api\/books(?:\/(?!(?:authors|series)$)[^/]+(?:\/marks)?)?$/

export const bookLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    // Books and passages carry the member's place, read mark and favorites, and marks are the member's own. A
    // change of the catalog, such as an import or a correction, reaches this family too, because activity
    // depends on catalog.
    family: 'activity',
    matches: key => firstKeyMatches(key, booksAndMarks)
      || keyStartsWith(key, '/api/user/continue-reading/books')
      || keyStartsWith(key, '/api/user/book-marks'),
  },
  {
    // A place changes neither, so reading does not read them again.
    family: 'catalog',
    matches: key => firstKeyMatches(key, authorsAndSeries) || firstKeyMatches(key, /^\/api\/admin\/books\//),
  },
]
