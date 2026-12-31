import type { IssueDetail } from '../../api/types'
import type { PagePictures } from '../../services/page-pictures'
import { usePagePicture } from '../../services/use-page-pictures'
import { usePageWords, type PageWords } from '../../services/use-reader-queries'
import { pageText } from './word-selection'

/** The words of a file without a text layer, of which the server knows beforehand. */
const NO_WORDS: PageWords = { text: pageText([]), failed: false, retry: () => undefined }

/** The words of the shown pages, one or two. They are asked for once the picture of their page is there. */
export function useShownWords(
  { publicId, hasText }: IssueDetail,
  [first, second]: readonly number[],
  pictures: PagePictures,
  query: string,
): ReadonlyMap<number, PageWords> {
  const isFirstDrawn = usePagePicture(pictures, first).src !== null
  const isSecondDrawn = usePagePicture(pictures, second ?? 0).src !== null
  const ofFirst = usePageWords(publicId, hasText && isFirstDrawn ? first : null, query)
  const ofSecond = usePageWords(publicId, hasText && second && isSecondDrawn ? second : null, query)

  return new Map([
    [first, hasText ? ofFirst : NO_WORDS],
    ...(second ? [[second, hasText ? ofSecond : NO_WORDS] as const] : []),
  ])
}
