import { TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePlaybackSession } from '../hooks/use-playback-session'
import { canOverrideHold, hasUnconfirmedPlayback } from '../services/playback-status'

const Notice = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-xs) var(--space-md);
  padding: var(--space-xs) var(--space-lg);
  border-top: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-foreground);
  ${textRole('body-sm')}
`

const Words = styled.span`
  display: inline-flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;

  svg {
    flex-shrink: 0;
  }
`

/**
 * Says at the controls that the device which has playback gives no sign of life, and lets the listener
 * end its hold there. While a control waits for an answer, that is about three seconds.
 */
export function UnansweredDevice() {
  const { snapshot, endpoint, connected, localRecovery, override } = usePlaybackSession()
  const [isBusy, setIsBusy] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)
  const runner = snapshot?.activeIncarnationId ?? null
  const isLost = connected && localRecovery?.status !== 'recovering' && !snapshot?.transfer
    && hasUnconfirmedPlayback(snapshot) && runner !== endpoint?.incarnationId
  if (!isLost) return null
  const name = snapshot?.destinations.find(({ incarnationId }) => incarnationId === runner)?.name ?? 'The other device'

  async function playHereAnyway() {
    setIsBusy(true)
    setFailure(null)
    try {
      await override()
    } catch (reason) {
      setFailure(reason instanceof Error ? reason.message : 'Playback could not be taken over.')
    } finally {
      setIsBusy(false)
    }
  }

  return (
    <Notice role="status" aria-label="Playback on another device">
      <Words>
        <TriangleAlert size={14} aria-hidden="true" />
        <span><ContentText text={name} textRole="body-sm" /> does not answer. It may still be playing.</span>
      </Words>
      {canOverrideHold(snapshot) && (
        <Button variant="outline" size="xs" disabled={isBusy} onClick={playHereAnyway}>Play here anyway</Button>
      )}
      {failure && <span role="alert">{failure}</span>}
    </Notice>
  )
}
