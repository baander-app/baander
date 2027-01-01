import type { ReactNode } from 'react'
import styled from 'styled-components'
import { focusVisibleRing, textRole } from '@/shared/theme'

const List = styled.fieldset`
  display: grid;
  grid-auto-rows: max-content;
  gap: 2px;
  min-width: 0;
  max-height: min(40vh, 20rem);
  margin: 0;
  position: relative;
  overflow-y: auto;
  border: 0;
  padding: 2px;
`

const Legend = styled.legend`
  ${textRole('body-sm')}
  padding: 0;
  font-weight: 500;
`

const Option = styled.label`
  ${textRole('body-sm')}
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-height: 2rem;
  border-radius: var(--radius-md);
  padding: 0 var(--space-sm);
  cursor: pointer;

  &:hover {
    background-color: var(--color-muted);
  }

  input {
    flex-shrink: 0;
    margin: 0;
    accent-color: var(--color-primary);
    ${focusVisibleRing}
  }
`

const Detail = styled.span`
  ${textRole('caption')}
  margin-inline-start: auto;
  flex-shrink: 0;
  color: var(--color-muted-foreground);
`

export function Choices({ legend, children }: { legend: string; children: ReactNode }) {
  return (
    <List>
      <Legend>{legend}</Legend>
      {children}
    </List>
  )
}

interface ChoiceProps {
  name: string
  chosen: boolean
  detail?: string | null
  onChoose: () => void
  children: ReactNode
}

export function Choice({ name, chosen, detail, onChoose, children }: ChoiceProps) {
  return (
    <Option>
      <input type="radio" name={name} checked={chosen} onChange={onChoose} />
      <span>{children}</span>
      {detail && <Detail>{detail}</Detail>}
    </Option>
  )
}
