import styled from 'styled-components'
import { textRole } from '@/shared/theme'

interface EmptyStateProps {
  message: string
}

const Container = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 3rem 0;
  text-align: center;
`

const Message = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

export function EmptyState({ message }: EmptyStateProps) {
  return (
    <Container>
      <Message>{message}</Message>
    </Container>
  )
}
