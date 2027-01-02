import { use } from 'react'
import { MatchLine } from '@/features/reader/components/MatchLine'
import { FoundPlaces, LoadingPlace, PlaceButton, PlaceName } from '@/features/reader/components/place-entry'
import { SearchPanel } from '@/features/reader/components/SearchPanel'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import { foundPagesText } from '../../lib/search-text'
import { useFreshSearch, useIssueSearch } from '../../services/use-reader-queries'
import { PageLanguage } from './page-language'

interface FoundPagesProps {
  issueId: string
  query: string
  /** The pages that the reader shows. */
  shown: readonly number[]
  /** The page whose finds somebody has stepped to. */
  chosen: number | null
  onChoose: (page: number, byPointer: boolean) => void
}

function FoundPages({ issueId, query, shown, chosen, onChoose }: FoundPagesProps) {
  const { data, isPending, isLoadingError, refetch } = useIssueSearch(issueId, query)
  const language = use(PageLanguage)

  if (isPending) {
    return <div role="status" aria-label="Searching the pages"><LoadingPlace /></div>
  }
  if (isLoadingError) return <RetryNotice message="The pages could not be searched." retry={refetch} />
  if (data.pages.length === 0) return <PageMessage role="status">No page has these words so far.</PageMessage>

  return (
    <>
      <PageMessage role="status">{foundPagesText(data.total, data.pages.length)}</PageMessage>
      <FoundPlaces>
        {data.pages.map(({ page, line }) => (
          <li key={page} data-chosen={page === chosen || undefined}>
            <PlaceButton
              variant="ghost"
              aria-current={shown.includes(page) ? 'page' : undefined}
              onClick={({ detail }) => onChoose(page, detail > 0)}
            >
              <PlaceName>Page {page}</PlaceName>
              <MatchLine line={line} language={language} />
            </PlaceButton>
          </li>
        ))}
      </FoundPlaces>
    </>
  )
}

interface IssueSearchProps extends FoundPagesProps {
  hasText: boolean
  onSearch: (query: string) => void
  /** Leads to the next page with a find, or null while there is none. */
  onNext: (() => void) | null
}

/** Finds words on the pages of the open issue. */
export function IssueSearch({ hasText, onSearch, onNext, ...found }: IssueSearchProps) {
  const askAfresh = useFreshSearch(found.issueId)
  const search = (words: string) => {
    if (words !== '') askAfresh(words)
    onSearch(words)
  }

  return (
    <SearchPanel
      label="Search this issue"
      field="Words on the pages"
      query={found.query}
      isOffered={hasText}
      chosen={found.chosen}
      onSearch={search}
      onNext={onNext}
    >
      {!hasText && <PageMessage>No words of this issue can be searched so far.</PageMessage>}
      {hasText && found.query !== '' && <FoundPages {...found} />}
    </SearchPanel>
  )
}
