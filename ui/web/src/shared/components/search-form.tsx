import type { FormEvent } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { touchSize } from '@/shared/theme'

const Form = styled.form`
  display: flex;
  flex: 1;
  gap: var(--space-sm);
  min-width: min(100%, 16rem);
  max-width: 32rem;

  > :is(input, button) { ${touchSize} }
`

interface SearchFormProps {
  /** What the form searches. */
  label: string
  /** The name of the field, which also stands in it. */
  field: string
  query: string
  maxLength?: number
  onSearch: (query: string) => void
}

export function SearchForm({ label, field, query, maxLength, onSearch }: SearchFormProps) {
  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    onSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim())
  }

  return (
    <Form role="search" aria-label={label} onSubmit={submit}>
      <Input key={query} name="q" defaultValue={query} maxLength={maxLength} aria-label={field} placeholder={field} />
      <Button type="submit" variant="secondary">Search</Button>
    </Form>
  )
}
