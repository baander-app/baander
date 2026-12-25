import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'

const Container = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
  padding: 3rem 1rem;
`

const Message = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
  text-align: center;
`

/** What a page or list shows in the place of its content when it could not be read. */
export function LoadFailure({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <Container role="alert">
      <Message>{message}</Message>
      <Button variant="ghost" size="sm" onClick={onRetry}>
        Retry
      </Button>
    </Container>
  )
}
