import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { textRole } from '@/shared/theme'
import { CardGrid } from './media-cards'

const Failure = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
  ${textRole('body')}
  color: var(--color-destructive);
`

const LoadingCard = styled(Skeleton)<{ $ratio: string }>`
  width: 100%;
  aspect-ratio: ${({ $ratio }) => $ratio};
  border-radius: var(--radius-lg);
`

/** A read that failed, in one line with the way to repeat it. */
export function RetryNotice({ message, retry }: { message: string; retry: () => unknown }) {
  return (
    <Failure role="alert">
      {message}
      <Button type="button" variant="ghost" onClick={() => retry()}>Retry</Button>
    </Failure>
  )
}

interface LoadingCardsProps {
  label: string
  /** The width of a card to its height, with the text below the cover. */
  ratio?: string
}

export function LoadingCards({ label, ratio = '1 / 2' }: LoadingCardsProps) {
  return (
    <CardGrid role="status" aria-label={label}>
      {[0, 1, 2, 3, 4, 5].map(index => <LoadingCard key={index} $ratio={ratio} />)}
    </CardGrid>
  )
}
