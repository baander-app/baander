import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { Copy } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { useClipboardCopy } from '@/shared/hooks/use-clipboard-copy'

const Stack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const Warning = styled.p`
  border-radius: var(--radius-md);
  background-color: var(--color-muted);
  padding: 0.75rem;
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const SecretRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const Secret = styled.code`
  flex: 1;
  overflow-x: auto;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.5rem 0.75rem;
  ${textRole('mono-sm')}
  white-space: nowrap;
  user-select: all;
`

const CopyStatus = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface ClientSecretRevealProps {
  clientName: string
  secret: string
}

/** Shows a client secret the server returns once, with a copy button and a warning. */
export function ClientSecretReveal({ clientName, secret }: ClientSecretRevealProps) {
  const { state: copyState, copy: copyText } = useClipboardCopy()
  const copy = () => copyText(secret)

  return (
    <Stack>
      <Warning role="alert">
        Copy the secret for <ContentText textRole="body-sm" text={clientName} /> now. It will not be shown again; if you lose it, rotate the secret.
      </Warning>
      <SecretRow>
        <Secret aria-label="Client secret">{secret}</Secret>
        <Button size="sm" variant="outline" onClick={copy}>
          <Copy size={14} /> Copy
        </Button>
      </SecretRow>
      <CopyStatus aria-live="polite">
        {copyState === 'copied' && 'Copied to the clipboard.'}
        {copyState === 'failed' && 'Could not copy. Select the secret and copy it manually.'}
      </CopyStatus>
    </Stack>
  )
}
