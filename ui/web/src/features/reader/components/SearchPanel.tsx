import { useEffect, useEffectEvent, useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Search } from 'lucide-react'
import styled from 'styled-components'
import { PageMessage } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { touchSize } from '@/shared/theme'
import { MAX_QUERY_LENGTH } from '../lib/search-words'
import { useLastSearches } from '../stores/last-searches-store'
import { IconControl } from './IconControl'
import { PanelHeading } from './panel-heading'
import { FoundPlaces, PlaceButton } from './place-entry'

const Panel = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const Form = styled.form`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  padding: var(--space-md) var(--space-md) 0;

  > input { ${touchSize} }
`

const Results = styled.div`
  display: grid;
  flex: 1;
  align-content: start;
  gap: var(--space-sm);
  min-height: 0;
  padding: var(--space-md);
  position: relative;
  overflow-y: auto;
`

const Words = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

/** Its word stands at the edge of the list, and its button reaches past that. */
const Forget = styled(Button)`
  justify-self: start;
  margin-inline-start: calc(-0.625rem - 1px);
  ${touchSize}
`

interface LastSearchesProps {
  onSearch: (words: string) => void
  /** The list goes with the press, and the focus has to be elsewhere by then. */
  onLeave: () => void
}

function LastSearches({ onSearch, onLeave }: LastSearchesProps) {
  const { searches, forget } = useLastSearches()

  if (searches.length === 0) return <PageMessage>Words in quotation marks are found only next to each other.</PageMessage>
  const leave = (run: () => void) => () => {
    onLeave()
    run()
  }

  return (
    <>
      <PanelHeading>Last searches</PanelHeading>
      <FoundPlaces aria-label="Last searches">
        {searches.map(words => (
          <li key={words}>
            <PlaceButton variant="ghost" onClick={leave(() => onSearch(words))}><Words>{words}</Words></PlaceButton>
          </li>
        ))}
      </FoundPlaces>
      <Forget variant="ghost" size="sm" onClick={leave(forget)}>Forget these searches</Forget>
    </>
  )
}

interface SearchPanelProps {
  /** What the form searches. */
  label: string
  /** The name of the field, which also stands in it. */
  field: string
  query: string
  /** Whether there are words to search. */
  isOffered?: boolean
  /** What somebody has stepped to, whose entry has the attribute `data-chosen`. */
  chosen: number | null
  /** Without words the marks of the finds go from the pages. */
  onSearch: (words: string) => void
  /** Leads on to the next find when the same words are sent again. Null while there is none to lead to. */
  onNext: (() => void) | null
  children: ReactNode
}

/** Finds words in what is open. */
export function SearchPanel({
  label,
  field,
  query,
  isOffered = true,
  chosen,
  onSearch,
  onNext,
  children,
}: SearchPanelProps) {
  const input = useRef<HTMLInputElement>(null)
  const results = useRef<HTMLDivElement>(null)
  // Another default would change the field behind the back of React, which then misses that somebody empties it.
  const [wordsAtFirst] = useState(query)
  const { remember } = useLastSearches()
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const words = String(new FormData(event.currentTarget).get('q') ?? '').trim()
    if (words !== '' && words === query && onNext) onNext()
    else onSearch(words)
  }
  useEffect(() => {
    const entry = chosen === null ? null : results.current?.querySelector('[data-chosen]')
    if (!results.current || !entry) return
    const [list, { top, bottom, height }] = [results.current.getBoundingClientRect(), entry.getBoundingClientRect()]
    if (top < list.top || bottom > list.bottom) results.current.scrollTop += top - list.top - (list.height - height) / 2
  }, [chosen])
  const keep = useEffectEvent(remember)
  // A search can begin and end elsewhere, too.
  useEffect(() => {
    if (input.current && input.current.value.trim() !== query) input.current.value = query
    if (query !== '') keep(query)
  }, [query])

  return (
    <Panel>
      {isOffered && (
        <Form role="search" aria-label={label} onSubmit={submit}>
          <Input
            ref={input}
            name="q"
            defaultValue={wordsAtFirst}
            maxLength={MAX_QUERY_LENGTH}
            autoComplete="off"
            aria-label={field}
            placeholder={field}
            data-opens-here
            onChange={event => { if (event.currentTarget.value === '' && query !== '') onSearch('') }}
          />
          <IconControl label="Search" type="submit"><Search /></IconControl>
        </Form>
      )}
      <Results ref={results}>
        {isOffered && query === '' && <LastSearches onSearch={onSearch} onLeave={() => input.current?.focus()} />}
        {children}
      </Results>
    </Panel>
  )
}
