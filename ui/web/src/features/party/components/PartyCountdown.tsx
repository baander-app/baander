import { useState } from 'react'
import styled from 'styled-components'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useSecondsUntil } from '../hooks/use-seconds-until'
import { nextItem } from '../party-state'
import { steerParty } from '../services/party-actions'
import { ErrorText } from './party-styles'

const Notice = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

const Title = styled(ContentText)`
  flex: 1 1 100%;
  min-width: 0;
  overflow-wrap: anywhere;
`

const Remaining = styled.span`
  flex: 1;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface PartyCountdownProps {
  party: PartySessionResource
  /** Whether the viewer may cancel it: the host, or everyone while control is shared. */
  canControl: boolean
}

/** The countdown between items, shaped like the episode autoplay notice; nothing without one. */
export function PartyCountdown({ party, canControl }: PartyCountdownProps) {
  const { t } = useTranslation()
  const [failed, setFailed] = useState(false)
  const counting = party.stateDeadlineKind === 'countdown'
  const seconds = useSecondsUntil(counting ? party.stateDeadlineAt : null)
  const next = nextItem(party)
  if (!counting || seconds === null) {
    return null
  }

  const cancel = async () => {
    setFailed(false)
    try {
      await steerParty(party.publicId, 'cancel_countdown')
    } catch {
      setFailed(true)
    }
  }

  return (
    <Notice role="group" aria-label={t('party.countdown.label')}>
      {next !== null && <Title element="span" textRole="body" text={next.title} />}
      <Remaining>{t('party.countdown.startsIn', { count: seconds })}</Remaining>
      {canControl && (
        <Button size="sm" variant="outline" onClick={cancel}>
          {t('party.countdown.cancel')}
        </Button>
      )}
      {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
    </Notice>
  )
}
