import styled from 'styled-components'
import { Skeleton } from '@/shared/components/ui/skeleton'

const Rows = styled.div`
  display: grid;
  gap: var(--space-sm);
`

const Row = styled(Skeleton)`
  height: 3rem;
`

/** The place of a list of episodes. */
export function LoadingEpisodes({ label }: { label: string }) {
  return (
    <Rows role="status" aria-label={label}>
      {[0, 1, 2, 3, 4, 5].map(index => <Row key={index} />)}
    </Rows>
  )
}
