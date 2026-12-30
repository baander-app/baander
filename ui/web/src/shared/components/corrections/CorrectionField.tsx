import { useId } from 'react'
import styled from 'styled-components'
import { Input } from '@/shared/components/ui/input'
import type { Textarea } from '@/shared/components/ui/textarea'
import { Field, Hint, Problem } from './correction-styles'

const Cell = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

interface CorrectionFieldProps {
  label: string
  value: string
  problem?: string
  hint?: string | null
  /** Several lines instead of one. */
  control?: typeof Textarea
  type?: 'text' | 'date'
  inputMode?: 'numeric' | 'decimal'
  onChange: (value: string) => void
}

/** A field of a correction, and below it what is wrong with it or what helps to fill it in. */
export function CorrectionField({ label, value, problem, hint, control: Lines, type, inputMode, onChange }: CorrectionFieldProps) {
  const noteId = useId()
  const attributes = {
    value,
    'aria-invalid': problem !== undefined,
    'aria-describedby': problem ?? hint ? noteId : undefined,
    onChange: (event: { target: { value: string } }) => onChange(event.target.value),
  }

  return (
    <Cell>
      <Field>
        {label}
        {Lines ? <Lines {...attributes} /> : <Input {...attributes} type={type} autoComplete="off" inputMode={inputMode} />}
      </Field>
      {problem ? <Problem id={noteId}>{problem}</Problem> : hint && <Hint id={noteId}>{hint}</Hint>}
    </Cell>
  )
}
