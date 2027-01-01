import type { FormEvent, ReactNode } from 'react'
import { Search } from 'lucide-react'
import styled from 'styled-components'
import { Input } from '@/shared/components/ui/input'
import { MAX_QUERY_LENGTH } from '../lib/search-words'
import { IconControl } from './IconControl'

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
  position: relative;
  overflow-y: auto;
`

interface SearchPanelProps {
  /** What the form searches. */
  label: string
  /** The name of the field, which also stands in it. */
  field: string
  query: string
  /** Whether there are words to search. */
  isOffered?: boolean
  /** Without words the marks of the finds go from the pages. */
  onSearch: (words: string) => void
  children: ReactNode
}

/** Finds words in what is open. */
export function SearchPanel({ label, field, query, isOffered = true, onSearch, children }: SearchPanelProps) {
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    onSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim())
  }

  return (
    <Panel>
      {isOffered && (
        <Form role="search" aria-label={label} onSubmit={submit}>
          <Input
            name="q"
            defaultValue={query}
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
      <Results>{children}</Results>
    </Panel>
  )
}
