import { useEffect, useRef, type FormEvent } from 'react'
import { Search, X } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { textRole } from '@/shared/theme'
import { foundPagesText, MAX_QUERY_LENGTH } from '../../lib/search-text'
import { useIssueSearch } from '../../services/use-reader-queries'
import { ReadingFailure } from '../ReadingNotices'
import { ReadingMessage } from '../reading-page-styles'
import { Line } from '../search/line-style'
import { MatchLine } from '../search/MatchLine'
import { IconControl } from './IconControl'

/** Below this width of the window the panel covers the pages, as the style below says. */
const COVERS_PAGES = '(max-width: 767px)'

const Panel = styled.aside`
  display: flex;
  flex: none;
  flex-direction: column;
  width: 20rem;
  border-inline-start: 1px solid var(--color-border);
  outline: none;
  background-color: var(--color-card);
  color: var(--color-card-foreground);

  @media (max-width: 767px) {
    position: absolute;
    inset: 0;
    width: auto;
    border: 0;
  }
`

const Head = styled.div`
  display: flex;
  min-height: 3rem;
  align-items: center;
  justify-content: space-between;
  padding: var(--space-xs) var(--space-md);
  border-bottom: 1px solid var(--color-border);
`

const Title = styled.h2`
  ${textRole('body')}
  margin: 0;
  font-weight: 600;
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

const PageButton = styled(Button)`
  display: grid;
  width: 100%;
  height: auto;
  justify-content: stretch;
  gap: 0;
  padding: var(--space-sm);
  text-align: start;
  white-space: normal;

  &:hover { background-color: var(--color-hover); }
  &[aria-current] { background-color: var(--color-selected); }
  &:is(:hover, [aria-current]) ${Line} { color: var(--color-state-muted-foreground); }
`

const PageNumber = styled.span`
  ${textRole('mono-sm')}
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
  onChoose: (page: number) => void
}

function FoundPages({ issueId, query, shown, onChoose }: FoundPagesProps) {
  const { data, isPending, isLoadingError, refetch } = useIssueSearch(issueId, query)

  if (isPending) {
    return <div role="status" aria-label="Searching the pages"><LoadingPage /></div>
  }
  if (isLoadingError) return <ReadingFailure message="The pages could not be searched." retry={refetch} />
  if (data.pages.length === 0) return <ReadingMessage role="status">No page has these words.</ReadingMessage>

  return (
    <>
      <ReadingMessage role="status">{foundPagesText(data.total, data.pages.length)}</ReadingMessage>
      <Pages>
        {data.pages.map(({ page, line }) => (
          <li key={page}>
            <PageButton
              variant="ghost"
              aria-current={shown.includes(page) ? 'page' : undefined}
              onClick={() => onChoose(page)}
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

interface IssueSearchPanelProps extends Omit<FoundPagesProps, 'onChoose'> {
  hasText: boolean
  onSearch: (query: string) => void
  /** @param covered whether the panel hides the page that was chosen */
  onChoose: (page: number, covered: boolean) => void
  onClose: () => void
}

/** Finds words on the pages of the open issue. The keys of the reader rest while the focus is here. */
export function IssueSearchPanel({ hasText, onSearch, onChoose, onClose, ...found }: IssueSearchPanelProps) {
  const panel = useRef<HTMLElement>(null)
  useEffect(() => { (panel.current?.querySelector('input') ?? panel.current)?.focus() }, [])

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    onSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim())
  }

  return (
    <Panel
      ref={panel}
      tabIndex={-1}
      aria-label="Search this issue"
      onKeyDown={event => {
        if (event.key !== 'Escape') return
        event.stopPropagation()
        onClose()
      }}
    >
      <Head>
        <Title>Search this issue</Title>
        <IconControl label="Close the search" onClick={onClose}><X /></IconControl>
      </Head>
      {hasText && (
        <Form role="search" aria-label="Search this issue" onSubmit={submit}>
          <Input
            name="q"
            defaultValue={found.query}
            maxLength={MAX_QUERY_LENGTH}
            autoComplete="off"
            aria-label="Words on the pages"
            placeholder="Words on the pages"
          />
          <IconControl label="Search" type="submit"><Search /></IconControl>
        </Form>
      )}
      <Results>
        {!hasText && <ReadingMessage>This issue has no searchable text.</ReadingMessage>}
        {found.query !== '' && (
          <FoundPages {...found} onChoose={page => onChoose(page, window.matchMedia(COVERS_PAGES).matches)} />
        )}
      </Results>
    </Panel>
  )
}
