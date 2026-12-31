import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'

interface ErrorBannerProps {
  message?: string
  onRetry?: () => void
  className?: string
}

const Banner = styled.div`
  display: flex;
  align-items: center;
  gap: 0.75rem;
  border-radius: var(--radius-lg);
  background-color: color-mix(in srgb, var(--color-destructive) 10%, transparent);
  padding: 0.75rem 1rem;
  ${textRole('body')}
  color: var(--color-destructive);
`

const Message = styled.p`
  flex: 1;
`

export function ErrorBanner({ message = 'Something went wrong', onRetry, className }: ErrorBannerProps) {
  return (
    <Banner className={className} role="alert">
      <Message>{message}</Message>
      {onRetry && (
        <Button variant="ghost" size="xs" onClick={onRetry}>
          Retry
        </Button>
      )}
    </Banner>
  )
}
