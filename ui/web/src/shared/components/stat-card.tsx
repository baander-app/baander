import styled, { css } from 'styled-components'
import { Link } from 'react-router-dom'
import { textRole } from '@/shared/theme'

interface StatCardProps {
  label: string
  value: React.ReactNode
  sub?: string
  to?: string
  ok?: boolean
}

const Card = styled.div<{ $interactive: boolean }>`
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  border-radius: var(--radius-lg);
  border: 1px solid var(--color-border);
  background-color: var(--color-card);
  padding: 1rem;

  ${props => props.$interactive && css`
    transition: background-color 0.15s ease;
    &:hover { background-color: color-mix(in srgb, var(--color-highlight) 30%, transparent); }
  `}
`

const Label = styled.span`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const ValueGroup = styled.div`
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
`

const Value = styled.span`
  ${textRole('title')}
  font-variant-numeric: tabular-nums;
`

const dotColors = css<{ $ok: boolean }>`
  background-color: ${props => props.$ok ? 'var(--color-success)' : 'var(--color-destructive)'};
`

const StatusDot = styled.span<{ $ok: boolean }>`
  display: inline-block;
  height: 0.375rem;
  width: 0.375rem;
  border-radius: 9999px;
  ${dotColors}
`

const Sub = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const StyledLink = styled(Link)`
  text-decoration: none;
  color: inherit;
`

export function StatCard({ label, value, sub, to, ok }: StatCardProps) {
  const content = (
    <Card $interactive={!!to}>
      <Label>{label}</Label>
      <ValueGroup>
        <Value>{value}</Value>
        {ok !== undefined && <StatusDot $ok={ok} role="img" aria-label={ok ? "Healthy" : "Unhealthy"} />}
      </ValueGroup>
      {sub && <Sub>{sub}</Sub>}
    </Card>
  )

  if (to) {
    return <StyledLink to={to}>{content}</StyledLink>
  }

  return content
}
