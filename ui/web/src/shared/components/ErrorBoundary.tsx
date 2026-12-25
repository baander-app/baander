import { Component, type ReactNode, type ErrorInfo } from 'react'
import styled from 'styled-components'
import { useTranslation } from 'react-i18next'
import { AlertTriangle } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'

interface ErrorBoundaryState {
  hasError: boolean
  error: Error | null
}

const ErrorContainer = styled.div`
  display: flex;
  min-height: 16rem;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
  padding: 2rem;
  text-align: center;
`

const IconCircle = styled.div`
  display: flex;
  height: 2.5rem;
  width: 2.5rem;
  align-items: center;
  justify-content: center;
  border-radius: 9999px;
  background-color: color-mix(in srgb, var(--color-destructive) 10%, transparent);
  color: var(--color-destructive);
`

const ErrorTitle = styled.p`
  ${textRole('subtitle')}
  color: var(--color-foreground);
`

const ErrorMessage = styled.p`
  margin-top: 0.25rem;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

/** What stands in for content that could not be shown, with the way out of it. */
export function ErrorNotice({ title, message }: { title: string; message: string }) {
  const { t } = useTranslation()

  return (
    <ErrorContainer role="alert">
      <IconCircle>
        <AlertTriangle size={20} />
      </IconCircle>
      <div>
        <ErrorTitle>{title}</ErrorTitle>
        <ErrorMessage>{message}</ErrorMessage>
      </div>
      <Button size="sm" onClick={() => window.location.reload()}>
        {t('common.reloadPage')}
      </Button>
    </ErrorContainer>
  )
}

/** The notice for an error that a component threw while it rendered. */
export function CrashNotice({ error }: { error: unknown }) {
  const message = error instanceof Error ? error.message : ''

  return <ErrorNotice title="Something went wrong" message={message || 'An unexpected error occurred.'} />
}

export class ErrorBoundary extends Component<{ children: ReactNode }, ErrorBoundaryState> {
  constructor(props: { children: ReactNode }) {
    super(props)
    this.state = { hasError: false, error: null }
  }

  static getDerivedStateFromError(error: Error): ErrorBoundaryState {
    return { hasError: true, error }
  }

  componentDidCatch(error: Error, errorInfo: ErrorInfo) {
    console.error('[ErrorBoundary] Uncaught error:', error, errorInfo)
  }

  render() {
    if (this.state.hasError) {
      return <CrashNotice error={this.state.error} />
    }

    return this.props.children
  }
}
