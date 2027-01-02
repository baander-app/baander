import { MatchLine } from '@/features/reader/components/MatchLine'
import { FoundPlaces, LoadingPlace, PlaceButton } from '@/features/reader/components/place-entry'
import { SearchPanel } from '@/features/reader/components/SearchPanel'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import type { BookPlace } from '../../api/types'
import { placeOfFind } from '../../lib/book-finds'
import type { BookFinds } from '../../services/use-book-finds'
import { ChapterPlace } from '../ChapterPlace'

function foundText(total: number, shown: number): string {
  if (total > shown) return `The first ${shown} of ${total.toLocaleString()} finds. Add a word to find fewer.`

  return `${total} ${total === 1 ? 'find' : 'finds'}`
}

interface BookSearchProps {
  query: string
  found: BookFinds
  /** That of the book, for the titles of its chapters. */
  language: string | null
  isShown: (place: BookPlace) => boolean
  /** The index of the find that somebody has stepped to. */
  chosen: number | null
  onSearch: (words: string) => void
  /** @param index that of the find */
  onChoose: (index: number, byPointer: boolean) => void
  /** Leads to the next find, or null while there is none. */
  onNext: (() => void) | null
}

function Finds({ found, language, isShown, chosen, onChoose }: Omit<BookSearchProps, 'query' | 'onSearch' | 'onNext'>) {
  const { finds, total, isPending, isLoadingError, refetch } = found

  if (isPending) return <div role="status" aria-label="Searching the book"><LoadingPlace /></div>
  if (isLoadingError) return <RetryNotice message="The book could not be searched." retry={refetch} />
  if (finds.length === 0) return <PageMessage role="status">The book does not have these words.</PageMessage>

  return (
    <>
      <PageMessage role="status">{foundText(total, finds.length)}</PageMessage>
      <FoundPlaces>
        {finds.map((find, index) => {
          const place = placeOfFind(find)

          return (
            <li key={`${place.section}:${place.character}`} data-chosen={index === chosen || undefined}>
              <PlaceButton
                variant="ghost"
                aria-current={isShown(place) ? 'location' : undefined}
                onClick={({ detail }) => onChoose(index, detail > 0)}
              >
                <ChapterPlace at={find} language={language} />
                <MatchLine line={find.line} language={language} />
              </PlaceButton>
            </li>
          )
        })}
      </FoundPlaces>
    </>
  )
}

/** Finds words in the open book. */
export function BookSearch({ query, onSearch, onNext, ...finds }: BookSearchProps) {
  return (
    <SearchPanel
      label="Search this book"
      field="Words in the book"
      query={query}
      chosen={finds.chosen}
      onSearch={onSearch}
      onNext={onNext}
    >
      {query !== '' && <Finds {...finds} />}
    </SearchPanel>
  )
}
