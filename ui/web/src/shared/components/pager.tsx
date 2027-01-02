import styled from 'styled-components'
import type { PageResponse } from '@/shared/api-client/answers'
import { Button } from '@/shared/components/ui/button'
import { textRole, touchSize } from '@/shared/theme'

const Pages = styled.nav`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);

  > button { ${touchSize} }
`

const Position = styled.span`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
  font-variant-numeric: tabular-nums;
`

interface PagerProps {
  label: string
  meta: PageResponse<unknown>['meta']
  onPage: (page: number) => void
}

export function Pager({ label, meta, onPage }: PagerProps) {
  if (meta.last_page <= 1) return null

  return (
    <Pages aria-label={label}>
      <Button type="button" variant="ghost" disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>
        Previous
      </Button>
      <Position>{meta.current_page} / {meta.last_page}</Position>
      <Button
        type="button"
        variant="ghost"
        disabled={meta.current_page >= meta.last_page}
        onClick={() => onPage(meta.current_page + 1)}
      >
        Next
      </Button>
    </Pages>
  )
}
