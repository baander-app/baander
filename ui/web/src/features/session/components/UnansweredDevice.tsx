import { TriangleAlert, X } from 'lucide-react'
import { useRef, useState, type RefObject } from 'react'
import { toast } from 'sonner'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePlaybackSession } from '../hooks/use-playback-session'
import { canOverrideHold, isAnotherDeviceLost } from '../services/playback-status'

const Notice = styled.div<{ $isShown: boolean; $canClose: boolean }>`
  ${({ $isShown, $canClose }) => $isShown && css`
    display: flex;
    flex-wrap: ${$canClose ? 'nowrap' : 'wrap'};
    align-items: center;
    justify-content: center;
    gap: var(--space-xs) var(--space-md);
    padding: var(--space-xs) var(--space-lg);
    border-top: 1px solid var(--color-border);
    background-color: var(--color-card);
    color: var(--color-foreground);
    ${textRole('body-sm')}
  `}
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
 * end its hold there. While a control waits for an answer, that is about three seconds. The live region
 * stands empty until then, because one that arrives with its words is not read out everywhere.
 */
export function UnansweredDevice({ playButton }: {
  /** Has the focus next, once this notice and its button have gone. */
  playButton: RefObject<HTMLButtonElement | null>
}) {
  const { snapshot, endpoint, connected, localRecovery, override } = usePlaybackSession()
  const [isBusy, setIsBusy] = useState(false)
  const [closedFor, setClosedFor] = useState<string | null>(null)
  const notice = useRef<HTMLDivElement>(null)
  const runner = snapshot?.activeIncarnationId ?? null
  const isLost = connected && localRecovery?.status !== 'recovering' && !snapshot?.transfer
    && isAnotherDeviceLost(snapshot, endpoint?.incarnationId)
  // A device that answered and goes again is news.
  if (!isLost && closedFor !== null) setClosedFor(null)
  const isShown = isLost && closedFor !== runner
  const isOverridable = canOverrideHold(snapshot)
  const name = snapshot?.destinations.find(({ incarnationId }) => incarnationId === runner)?.name ?? 'The other device'

  function moveFocus() {
    const focused = document.activeElement
    // A button that is disabled or removed leaves the focus to the page, or to the dialog around it.
    if (!focused || focused.contains(notice.current) || notice.current?.contains(focused)) playButton.current?.focus()
  }

  async function playHereAnyway() {
    setIsBusy(true)
    try {
      await override()
      moveFocus()
    } catch (reason) {
      toast.error('Playback request failed', { id: 'player-playback-request', description: reason instanceof Error ? reason.message : undefined })
    } finally {
      setIsBusy(false)
    }
  }

  function close() {
    setClosedFor(runner)
    moveFocus()
  }

  return (
    <Notice ref={notice} $isShown={isShown} $canClose={!isOverridable} {...(isShown && { role: 'group', 'aria-label': 'Playback on another device' })}>
      <span aria-live="polite" aria-atomic="true">
        {isShown && (
          <Words>
            <TriangleAlert size={14} aria-hidden="true" />
            <span><ContentText text={name} textRole="body-sm" /> does not answer. It may still be playing.</span>
          </Words>
        )}
      </span>
      {isShown && isOverridable && (
        <Button variant="outline" size="xs" disabled={isBusy} onClick={playHereAnyway}>Play here anyway</Button>
      )}
      {isShown && !isOverridable && (
        <Button variant="ghost" size="icon-xs" aria-label="Dismiss" onClick={close}><X size={14} strokeWidth={1.5} /></Button>
      )}
    </Notice>
  )
}
