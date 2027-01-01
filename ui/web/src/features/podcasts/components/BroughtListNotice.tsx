import { VisuallyHidden } from 'radix-ui'
import { useState, type ReactNode } from 'react'
import styled from 'styled-components'
import { PageMessage } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { pageHeading } from '@/shared/hooks/use-corrections'
import { useEndList, useSubscriptions } from '../api/hooks'
import type { RefusedPodcast } from '../api/types'
import { handFocusOn } from '../lib/hand-focus-on'
import { refusedText, waitingText } from '../lib/podcast-text'
import { RefusedPodcastsDialog } from './RefusedPodcastsDialog'

const Line = styled(PageMessage)<{ $isShown: boolean }>`
  margin-top: ${({ $isShown }) => $isShown ? 'var(--space-sm)' : 0};
`

/** Goes on in the line of the sentence, and stands at the edge where it begins a line of its own. */
const TextButton = styled(Button)`
  padding-inline: 0;
`

interface NoticeLineProps {
  count: number
  /** The sentence on the page. */
  text: string
  /** What a screen reader says once the line has gone. */
  goneText?: string
  /** What the member can do about it. */
  children: ReactNode
}

/**
 * A line that stands on the page while `count` is above zero. A screen reader says the number as the line appears and
 * not each one that follows: the live region holds the sentence only as long as it has the number that the line came
 * with. The region is there before the line, because one that arrives with its words is not read out everywhere.
 */
function NoticeLine({ count, text, goneText, children }: NoticeLineProps) {
  const [said, setSaid] = useState<number | null>(null)
  const isShown = count > 0
  const wasShown = said !== null && said > 0
  if (isShown !== wasShown) setSaid(count)

  return (
    <Line $isShown={isShown}>
      <span aria-live="polite">
        {isShown && said === count && text}
        {said === 0 && goneText && <VisuallyHidden.Root>{goneText}</VisuallyHidden.Root>}
      </span>
      {isShown && (
        <>
          {said !== count && text}
          {' '}
          {children}
        </>
      )}
    </Line>
  )
}

function StopList() {
  const stop = useEndList('waiting')

  return <TextButton ref={handFocusOn} type="button" variant="link" size="sm" onClick={stop}>Stop</TextButton>
}

function ShowRefused({ podcasts }: { podcasts: RefusedPodcast[] }) {
  const [opener, setOpener] = useState<HTMLButtonElement | null>(null)

  return (
    <>
      <TextButton
        ref={handFocusOn}
        type="button"
        variant="link"
        size="sm"
        onClick={event => setOpener(event.currentTarget)}
      >
        {podcasts.length === 1 ? 'Show it' : 'Show them'}
      </TextButton>
      {opener && (
        <RefusedPodcastsDialog
          podcasts={podcasts}
          onClose={() => setOpener(null)}
          // The line and its button are gone once the note is removed.
          restoreFocus={() => (opener.isConnected ? opener : pageHeading())?.focus()}
        />
      )}
    </>
  )
}

/** How far the server is with the member's lists from other apps, below the heading of a page. */
export function BroughtListNotice() {
  const { waiting = 0, refused = [] } = useSubscriptions().data?.data.list ?? {}

  return (
    <div>
      <NoticeLine count={waiting} text={waitingText(waiting)} goneText={waitingText(0)}>
        <StopList />
      </NoticeLine>
      <NoticeLine count={refused.length} text={refusedText(refused.length)}>
        <ShowRefused podcasts={refused} />
      </NoticeLine>
    </div>
  )
}
