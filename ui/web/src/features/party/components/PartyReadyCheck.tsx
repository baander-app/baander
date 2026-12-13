import { useState } from 'react'
import { Button } from '@/shared/components/ui/button'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { readiness } from '../party-state'
import { steerParty } from '../services/party-actions'
import { Actions, ErrorText, Muted, PanelSection, SectionLabel } from './party-styles'

interface PartyReadyCheckProps {
  party: PartySessionResource
  /** Whether the viewer may start: the host, or everyone while control is shared. */
  canControl: boolean
}

/**
 * Who has loaded the item the party waits to start, and Start. Start waits until every following
 * member is ready; Start anyway starts without them. Once started, the party waits a few seconds
 * for the players to load, and Start now cuts that short.
 */
export function PartyReadyCheck({ party, canControl }: PartyReadyCheckProps) {
  const { t } = useTranslation()
  const [pending, setPending] = useState(false)
  const [failed, setFailed] = useState(false)
  const { ready, total } = readiness(party)
  const everyoneReady = ready === total
  const starting = party.stateDeadlineKind === 'item_start'

  const start = async () => {
    setPending(true)
    setFailed(false)
    try {
      await steerParty(party.publicId, 'start')
    } catch {
      setFailed(true)
    } finally {
      setPending(false)
    }
  }

  return (
    <PanelSection aria-label={t('party.ready.title')}>
      <SectionLabel>{t('party.ready.title')}</SectionLabel>
      <Muted>{starting ? t('party.ready.starting') : t('party.ready.count', { ready, total })}</Muted>
      {canControl && (
        <Actions>
          {starting ? (
            <Button size="sm" disabled={pending} onClick={start}>{t('party.ready.startNow')}</Button>
          ) : (
            <>
              <Button size="sm" disabled={pending || !everyoneReady} onClick={start}>{t('party.ready.start')}</Button>
              {!everyoneReady && (
                <Button size="sm" variant="outline" disabled={pending} onClick={start}>{t('party.ready.startAnyway')}</Button>
              )}
            </>
          )}
        </Actions>
      )}
      {!canControl && <Muted>{t('party.ready.waiting')}</Muted>}
      {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
    </PanelSection>
  )
}
