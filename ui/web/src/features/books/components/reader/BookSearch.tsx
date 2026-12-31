import { MatchLine } from '@/features/reader/components/MatchLine'
import { FoundPlaces, LoadingPlace, PlaceButton } from '@/features/reader/components/place-entry'
import { SearchPanel } from '@/features/reader/components/SearchPanel'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import type { BookFind, BookPlace } from '../../api/types'
import type { BookFinds } from '../../services/use-book-finds'
import { ChapterPlace } from '../ChapterPlace'

function foundText(total: number, shown: number): string {
  if (total > shown) return `The first ${shown} of ${total.toLocaleString()} finds. Add a word to find fewer.`

  return `${total} ${total === 1 ? 'find' : 'finds'}`
}

const placeOf = ({ section, words: [[character]] }: BookFind): BookPlace => ({ section, character })

interface BookSearchProps {
  query: string
  found: BookFinds
  /** That of the book, for the titles of its chapters. */
  language: string | null
  isShown: (place: BookPlace) => boolean
  onSearch: (words: string) => void
  onChoose: (place: BookPlace, byPointer: boolean) => void
}

function Finds({ found, language, isShown, onChoose }: Omit<BookSearchProps, 'query' | 'onSearch'>) {
  const { finds, total, isPending, isLoadingError, refetch } = found

  if (isPending) return <div role="status" aria-label="Searching the book"><LoadingPlace /></div>
  if (isLoadingError) return <RetryNotice message="The book could not be searched." retry={refetch} />
  if (finds.length === 0) return <PageMessage role="status">The book does not have these words.</PageMessage>

  return (
    <>
      <PageMessage role="status">{foundText(total, finds.length)}</PageMessage>
      <FoundPlaces>
        {finds.map(find => {
          const place = placeOf(find)

          return (
            <li key={`${place.section}:${place.character}`}>
              <PlaceButton
                variant="ghost"
                aria-current={isShown(place) ? 'location' : undefined}
                onClick={({ detail }) => onChoose(place, detail > 0)}
              >
                <ChapterPlace at={find} language={language} />
                <MatchLine line={find.line} />
              </PlaceButton>
            </li>
          )
        })}
      </FoundPlaces>
    </>
  )
}

/** Finds words in the open book. */
export function BookSearch({ query, onSearch, ...finds }: BookSearchProps) {
  return (
    <SearchPanel label="Search this book" field="Words in the book" query={query} onSearch={onSearch}>
      {query !== '' && <Finds {...finds} />}
    </SearchPanel>
  )
}
