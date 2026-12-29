import type { FormEvent } from 'react'
import { Search } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { MAX_QUERY_LENGTH } from '../../lib/search-text'

const Form = styled.form`
  display: flex;
  flex: 1;
  gap: var(--space-sm);
  min-width: min(100%, 16rem);
  max-width: 32rem;
`

interface PageSearchFormProps {
  query: string
  onSearch: (query: string) => void
}

export function PageSearchForm({ query, onSearch }: PageSearchFormProps) {
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    onSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim())
  }

  return (
    <Form role="search" aria-label="Search the pages of all issues" onSubmit={submit}>
      <Input
        key={query}
        name="q"
        defaultValue={query}
        maxLength={MAX_QUERY_LENGTH}
        aria-label="Words on the pages"
        placeholder="Words on the pages"
      />
      <Button type="submit" variant="secondary"><Search size={16} aria-hidden="true" /> Search</Button>
    </Form>
  )
}
