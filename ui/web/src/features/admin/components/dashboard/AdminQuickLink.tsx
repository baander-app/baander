import styled from 'styled-components'
import { Link } from 'react-router-dom'
import { interactiveTransition, textRole } from '@/shared/theme'

const Card = styled(Link)`
  display: block;
  border-radius: var(--radius-lg, 0.5rem);
  border: 1px solid var(--color-border);
  background-color: var(--color-card);
  padding: 1rem;
  ${interactiveTransition(['border-color', 'background-color'])}

  &:hover {
    border-color: color-mix(in srgb, var(--color-border) 80%, transparent);
    background-color: color-mix(in srgb, var(--color-highlight) 20%, transparent);
  }
`

const LabelText = styled.div`
  ${textRole('body')}
  font-weight: 500;
`

const Description = styled.p`
  margin-top: 0.25rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

export function AdminQuickLink({
  to,
  label,
  description,
}: {
  to: string
  label: string
  description: string
}) {
  return (
    <Card to={to}>
      <LabelText>{label}</LabelText>
      <Description>{description}</Description>
    </Card>
  )
}
