import type { FormEvent } from 'react'
import { Search } from 'lucide-react'
import styled from 'styled-components'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { foundPagesText, MAX_QUERY_LENGTH } from '../../lib/search-text'
import { useFreshSearch, useIssueSearch } from '../../services/use-reader-queries'
import { MatchLine } from '../search/MatchLine'
import { IconControl } from './IconControl'
import { PageButton, PageNumber } from './page-entry'

const Panel = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const Form = styled.form`
  display: flex;
  gap: var(--space-sm);
  padding: var(--space-md) var(--space-md) 0;
`

const Results = styled.div`
  display: grid;
  flex: 1;
  align-content: start;
  gap: var(--space-sm);
  min-height: 0;
  padding: var(--space-md);
  overflow-y: auto;
`

const Pages = styled.ol`
  display: grid;
  gap: 2px;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;
`

const LoadingPage = styled(Skeleton)`
  width: 100%;
  height: 4rem;
`

interface FoundPagesProps {
  issueId: string
  query: string
  /** The pages that the reader shows. */
  shown: readonly number[]
  onChoose: (page: number, byPointer: boolean) => void
}

function FoundPages({ issueId, query, shown, onChoose }: FoundPagesProps) {
  const { data, isPending, isLoadingError, refetch } = useIssueSearch(issueId, query)

  if (isPending) {
    return <div role="status" aria-label="Searching the pages"><LoadingPage /></div>
  }
  if (isLoadingError) return <RetryNotice message="The pages could not be searched." retry={refetch} />
  if (data.pages.length === 0) return <PageMessage role="status">No page has these words so far.</PageMessage>

  return (
    <>
      <PageMessage role="status">{foundPagesText(data.total, data.pages.length)}</PageMessage>
      <Pages>
        {data.pages.map(({ page, line }) => (
          <li key={page}>
            <PageButton
              variant="ghost"
              aria-current={shown.includes(page) ? 'page' : undefined}
              onClick={({ detail }) => onChoose(page, detail > 0)}
            >
              <PageNumber>Page {page}</PageNumber>
              <MatchLine line={line} />
            </PageButton>
          </li>
        ))}
      </Pages>
    </>
  )
}

interface IssueSearchProps extends FoundPagesProps {
  hasText: boolean
  onSearch: (query: string) => void
}

/** Finds words on the pages of the open issue. */
export function IssueSearch({ hasText, onSearch, ...found }: IssueSearchProps) {
  const askAfresh = useFreshSearch(found.issueId)
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const words = String(new FormData(event.currentTarget).get('q') ?? '').trim()
    if (words !== '') askAfresh(words)
    onSearch(words)
  }

  return (
    <Panel>
      {hasText && (
        <Form role="search" aria-label="Search this issue" onSubmit={submit}>
          <Input
            name="q"
            defaultValue={found.query}
            maxLength={MAX_QUERY_LENGTH}
            autoComplete="off"
            aria-label="Words on the pages"
            placeholder="Words on the pages"
            data-opens-here
            // The finds go from the pages with the words.
            onChange={event => { if (event.currentTarget.value === '' && found.query !== '') onSearch('') }}
          />
          <IconControl label="Search" type="submit"><Search /></IconControl>
        </Form>
      )}
      <Results>
        {!hasText && <PageMessage>No words of this issue can be searched so far.</PageMessage>}
        {hasText && found.query !== '' && <FoundPages {...found} />}
      </Results>
    </Panel>
  )
}
