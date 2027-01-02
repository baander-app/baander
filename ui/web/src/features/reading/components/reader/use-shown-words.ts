import type { IssueDetail } from '../../api/types'
import type { PagePictures } from '../../services/page-pictures'
import { usePagePicture } from '../../services/use-page-pictures'
import { usePageWords, type PageWords } from '../../services/use-reader-queries'
import { pageText } from './word-selection'

/** The words of a page in an issue that has none, of which the server knows beforehand. */
const NO_WORDS: PageWords = { text: pageText([]), failed: false, askAgain: () => undefined }

/** What is known of the pages of a comic, which are pictures and nothing else. */
const NO_PAGES: ReadonlyMap<number, PageWords> = new Map()

/**
 * The words of the shown pages, of which there are three at most. They are asked for once the picture of their page is there, or at once where
 * they are read in its place.
 * Those of a comic are missing: nothing can be selected there, and nothing is said about it.
 */
export function useShownWords(
  { publicId: issueId, kind }: Pick<IssueDetail, 'publicId' | 'kind'>,
  hasText: boolean,
  [first, second, third]: readonly number[],
  pictures: PagePictures,
  query: string,
  areReadAlone: boolean,
): ReadonlyMap<number, PageWords> {
  const isFirstDrawn = usePagePicture(pictures, first).src !== null || areReadAlone
  const isSecondDrawn = usePagePicture(pictures, second ?? 0).src !== null || areReadAlone
  const isThirdDrawn = usePagePicture(pictures, third ?? 0).src !== null || areReadAlone
  const ofFirst = usePageWords(issueId, hasText && isFirstDrawn ? first : null, query)
  const ofSecond = usePageWords(issueId, hasText && second && isSecondDrawn ? second : null, query)
  const ofThird = usePageWords(issueId, hasText && third && isThirdDrawn ? third : null, query)

  if (kind === 'comic') return NO_PAGES

  return new Map([
    [first, hasText ? ofFirst : NO_WORDS],
    ...(second ? [[second, hasText ? ofSecond : NO_WORDS] as const] : []),
    ...(third ? [[third, hasText ? ofThird : NO_WORDS] as const] : []),
  ])
}
