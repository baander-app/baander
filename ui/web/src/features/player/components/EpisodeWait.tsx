import { X } from 'lucide-react'
import { VisuallyHidden } from 'radix-ui'
import type { RefObject } from 'react'
import styled, { css } from 'styled-components'
import { consoleLine } from '@/shared/components/console-line'
import { Button } from '@/shared/components/ui/button'
import { pageHeading } from '@/shared/hooks/use-corrections'
import { useTranslation } from '@/shared/i18n'
import { spokenControls } from '../services/spoken-controls'
import { useSpokenStore } from '../stores/spoken-store'

const Line = styled.div<{ $isShown: boolean }>`
  ${({ $isShown }) => $isShown && css`
    ${consoleLine}
    flex-wrap: wrap;
  `}
`

const Percent = styled.span`
  font-variant-numeric: tabular-nums;
`

/** What a screen reader says: the beginning of the wait and its end, and not each percent in between. */
function News() {
  const { t } = useTranslation()
  const wait = useSpokenStore(state => state.wait)

  return (
    <span aria-live="polite" aria-atomic="true">
      {wait?.state === 'getting' && t('player.spoken.file.getting')}
      {wait?.state === 'here' && (
        <>
          <span aria-hidden="true">{t('player.spoken.file.getting')}</span>
          <VisuallyHidden.Root>{t('player.spoken.file.here')}</VisuallyHidden.Root>
        </>
      )}
      {wait?.state === 'failed' && wait.message}
    </span>
  )
}

/** For a page that takes the room of the player bar: the news alone, without its line. */
export function EpisodeWaitAnnouncer() {
  return <VisuallyHidden.Root><News /></VisuallyHidden.Root>
}

/**
 * Says above the player bar how far the server is with the file of an episode that is to play, or
 * why it does not come. The live region stands empty until then, because one that arrives with its
 * words is not read out everywhere.
 */
export function EpisodeWait({ playButton }: {
  /** Has the focus next, once this line and its buttons have gone. */
  playButton: RefObject<HTMLButtonElement | null>
}) {
  const { t } = useTranslation()
  const wait = useSpokenStore(state => state.wait)
  const hasFailed = wait?.state === 'failed'

  function leave(action: () => unknown) {
    action()
    // The second press of a double one leaves the line as it is.
    if (useSpokenStore.getState().wait !== null) return
    const next = playButton.current ?? pageHeading()
    next?.focus({ preventScroll: true })
  }

  return (
    <Line $isShown={wait !== null} {...(wait && { role: 'group', 'aria-label': t('player.spoken.file.label') })}>
      <span>
        <News />
        {wait?.state === 'getting' && wait.percent !== null && <Percent>{` ${wait.percent}%`}</Percent>}
      </span>
      {/* One button for both, so that the focus stays on it when the other attempt begins or fails. */}
      {wait && (
        <Button
          variant="outline"
          size="xs"
          onClick={() => hasFailed ? spokenControls.tryAgain() : leave(spokenControls.endStart)}
        >
          {t(hasFailed ? 'player.spoken.file.tryAgain' : 'player.spoken.file.cancel')}
        </Button>
      )}
      {hasFailed && (
        <Button
          variant="ghost"
          size="icon-xs"
          aria-label={t('player.spoken.file.dismiss')}
          onClick={() => leave(spokenControls.closeFailure)}
        >
          <X size={14} strokeWidth={1.5} />
        </Button>
      )}
    </Line>
  )
}
