import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { textRole } from '@/shared/theme'
import { CardGrid } from './card-styles'

const Failure = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
  ${textRole('body')}
  color: var(--color-destructive);
`

const LoadingCard = styled(Skeleton)`
  width: 100%;
  aspect-ratio: 1 / 2;
  border-radius: var(--radius-lg);
`

export function ReadingFailure({ message, retry }: { message: string; retry: () => unknown }) {
  return (
    <Failure role="alert">
      {message}
      <Button type="button" variant="ghost" onClick={() => retry()}>Retry</Button>
    </Failure>
  )
}

export function LoadingCards({ label }: { label: string }) {
  return (
    <CardGrid role="status" aria-label={label}>
      {[0, 1, 2, 3, 4, 5].map(index => <LoadingCard key={index} />)}
    </CardGrid>
  )
}
