import { useId, useState } from 'react'
import styled from 'styled-components'
import type { PartySessionResource, SteerPartyRequestAction } from '@/shared/api-client/gen/endpoints'
import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import { Button } from '@/shared/components/ui/button'
import { Switch } from '@/shared/components/ui/switch'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { endParty, steerParty } from '../services/party-actions'
import { Actions, ErrorText, Muted, PanelSection, SectionLabel } from './party-styles'

const Setting = styled.div`
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-md);
`

const SettingText = styled.div`
  display: flex;
  flex-direction: column;
  min-width: 0;
`

const SettingLabel = styled.label`
  ${textRole('body-sm')}
  color: var(--color-foreground);
`

interface SettingSwitchProps {
  label: string
  hint: string
  checked: boolean
  disabled: boolean
  onChange: (checked: boolean) => void
}

function SettingSwitch({ label, hint, checked, disabled, onChange }: SettingSwitchProps) {
  const id = useId()
  const hintId = useId()
  return (
    <Setting>
      <SettingText>
        <SettingLabel htmlFor={id}>{label}</SettingLabel>
        <Muted id={hintId}>{hint}</Muted>
      </SettingText>
      <Switch id={id} aria-describedby={hintId} checked={checked} disabled={disabled} onCheckedChange={onChange} />
    </Setting>
  )
}

interface PartyHostControlsProps {
  party: PartySessionResource
  isHost: boolean
}

/**
 * The host's switches for shared control and Wait for everyone, and End party. While control is
 * shared, every member is told that their own pause, seek or skip steers the party.
 */
export function PartyHostControls({ party, isHost }: PartyHostControlsProps) {
  const { t } = useTranslation()
  const [pending, setPending] = useState(false)
  const [failed, setFailed] = useState(false)
  const [confirmingEnd, setConfirmingEnd] = useState(false)

  if (!isHost) {
    return party.controlShared ? <Muted>{t('party.controls.sharedNoteMember')}</Muted> : null
  }

  const run = async (action: () => Promise<void>) => {
    setPending(true)
    setFailed(false)
    try {
      await action()
    } catch {
      setFailed(true)
    } finally {
      setPending(false)
    }
  }

  const set = (action: SteerPartyRequestAction) => (enabled: boolean) => run(
    () => steerParty(party.publicId, action, enabled),
  )

  return (
    <PanelSection aria-label={t('party.controls.title')}>
      <SectionLabel>{t('party.controls.title')}</SectionLabel>
      <SettingSwitch
        label={t('party.controls.sharedControl')}
        hint={t('party.controls.sharedNoteHost')}
        checked={party.controlShared}
        disabled={pending}
        onChange={set('set_shared_control')}
      />
      <SettingSwitch
        label={t('party.controls.waitForEveryone')}
        hint={t('party.controls.waitHint')}
        checked={party.waitForEveryone}
        disabled={pending}
        onChange={set('set_wait_for_everyone')}
      />
      <Actions>
        <Button size="sm" variant="destructive" disabled={pending} onClick={() => setConfirmingEnd(true)}>
          {t('party.controls.end')}
        </Button>
      </Actions>
      {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
      <ConfirmDialog
        open={confirmingEnd}
        variant="destructive"
        title={t('party.confirm.endTitle')}
        description={t('party.confirm.endBody')}
        confirmLabel={t('party.confirm.endConfirm')}
        cancelLabel={t('party.confirm.cancel')}
        onConfirm={() => {
          setConfirmingEnd(false)
          return run(() => endParty(party.publicId))
        }}
        onCancel={() => setConfirmingEnd(false)}
      />
    </PanelSection>
  )
}
