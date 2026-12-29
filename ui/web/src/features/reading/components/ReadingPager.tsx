import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { PageResponse } from '../api/reading-cache'

const Pages = styled.nav`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
`

const Position = styled.span`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
  font-variant-numeric: tabular-nums;
`

interface ReadingPagerProps {
  label: string
  meta: PageResponse<unknown>['meta']
  onPage: (page: number) => void
}

export function ReadingPager({ label, meta, onPage }: ReadingPagerProps) {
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
