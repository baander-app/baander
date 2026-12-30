import styled from 'styled-components'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ItemHeader } from './page-styles'

const LoadingRow = styled(Skeleton)`
  height: 2.5rem;
  margin: 0 var(--space-md) var(--space-sm);
`

/** The place of a header with the rows below it. */
export function LoadingItem({ label }: { label: string }) {
  return (
    <div role="status" aria-label={label}>
      <ItemHeader as="div">
        <Skeleton style={{ width: '20rem', height: '2.5rem' }} />
      </ItemHeader>
      {[0, 1, 2, 3, 4, 5, 6, 7].map(index => <LoadingRow key={index} />)}
    </div>
  )
}
