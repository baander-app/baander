import { Navigate } from 'react-router-dom'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import {
  Found,
  FoundCover,
  FoundItem,
  FoundItems,
  FoundLink,
  FoundList,
  FoundNames,
  LoadingFound,
} from '@/features/reader/components/found-styles'
import { MatchLine } from '@/features/reader/components/MatchLine'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardLine, CardLink } from '@/shared/components/media-cards'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { ContentText, ContentTextList } from '@/shared/typography'
import { usePassageSearch } from '../../api/hooks'
import type { BookFind, MatchingBook } from '../../api/types'
import { placeOfFind, soughtParts } from '../../lib/book-finds'
import { bookPlaceRoute, bookRoute } from '../../lib/book-routes'
import { bookCountText, bookFullName } from '../../lib/book-text'
import { areWordsTooCommon } from '../../lib/refusals'
import { ChapterPlace } from '../ChapterPlace'

const BOOKS_PER_PAGE = 20

function FoundBook({ book, passageCount, finds, query }: MatchingBook & { query: string }) {
  const { publicId, title, language, authors } = book
  const placeOf = (find: BookFind) => placeOfFind({ ...find, words: soughtParts(find.words, query) })

  return (
    <FoundItem aria-label={bookFullName(book)}>
      <FoundCover source={book.coverUrl} />
      <Found>
        <FoundNames>
          <CardLink to={bookRoute(publicId)}>
            <ContentText text={title} language={language} textRole="body" />
          </CardLink>
          {authors.length > 0 && <CardLine><ContentTextList names={authors} textRole="caption" /></CardLine>}
        </FoundNames>
        <FoundList>
          {finds.map(find => {
            const place = placeOf(find)

            return (
              <li key={`${place.section}:${place.character}`}>
                <FoundLink to={bookPlaceRoute(publicId, { place, words: query })}>
                  <ChapterPlace at={find} language={language} />
                  <MatchLine line={find.line} language={language} />
                </FoundLink>
              </li>
            )
          })}
        </FoundList>
        {finds.length > 0 && passageCount > finds.length && (
          <TextLink to={bookPlaceRoute(publicId, { place: placeOf(finds[0]), words: query, listsFinds: true })}>
            All finds in this book
          </TextLink>
        )}
      </Found>
    </FoundItem>
  )
}

/** The books that hold the words, each with its best passages. A passage opens in the reader. */
export function PassageSearchResults({ query }: { query: string }) {
  const { page, changePage, beyond } = usePageParam()
  const { data, error, isPending, isLoadingError, refetch } = usePassageSearch({ q: query, page, limit: BOOKS_PER_PAGE })
  const outside = beyond(data?.meta)

  if (outside) return <Navigate to={outside} replace />
  if (isPending) {
    return (
      <FoundItems role="status" aria-label="Searching the books">
        {[0, 1, 2].map(index => <LoadingFound key={index} />)}
      </FoundItems>
    )
  }
  if (areWordsTooCommon(error)) {
    return (
      <PageMessage role="status">
        {parseApiError(error, 'These words stand in too many places. Add a rarer one.').message}
      </PageMessage>
    )
  }
  if (isLoadingError) return <RetryNotice message="The books could not be searched." retry={refetch} />
  if (data.data.length === 0) return <PageMessage role="status">No book has these words.</PageMessage>

  return (
    <FoundItems>
      <PageMessage role="status">{bookCountText(data.meta.total)}</PageMessage>
      {data.data.map(found => <FoundBook key={found.book.publicId} query={query} {...found} />)}
      <Pager label="Pages of found books" meta={data.meta} onPage={changePage} />
    </FoundItems>
  )
}
