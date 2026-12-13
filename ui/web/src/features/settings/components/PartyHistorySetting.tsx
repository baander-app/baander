import { useId } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Switch } from '@/shared/components/ui/switch'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { PARTY_HISTORY_KEY } from '../party-history'
import {
  useResetUserSetting,
  useSetUserSetting,
  useUserSetting
} from '../hooks/use-user-settings'

const Content = styled(CardContent)`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

const Label = styled.p`
  ${textRole('body')}
`

const Description = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('caption')}
  color: var(--color-destructive);
`

/** Whether party playback counts in the signed-in user's own history. */
export function PartyHistorySetting() {
  const { t } = useTranslation()
  const labelId = useId()
  const descriptionId = useId()
  const setting = useUserSetting(PARTY_HISTORY_KEY)
  const save = useSetUserSetting()
  const reset = useResetUserSetting()
  const unavailable = setting.isError || (!setting.isPending && !setting.data)
  const busy = setting.isPending || save.isPending || reset.isPending
  const failure = save.error ?? reset.error

  const clearFailures = () => {
    save.reset()
    reset.reset()
  }

  return (
    <Card size="sm">
      <Content aria-busy={busy}>
        <div>
          <Label id={labelId}>{t('settings.party.historyLabel')}</Label>
          <Description id={descriptionId}>
            {t('settings.party.historyDescription')}
          </Description>
        </div>
        <Switch
          aria-labelledby={labelId}
          aria-describedby={descriptionId}
          checked={setting.data?.value === true}
          disabled={busy || unavailable}
          onCheckedChange={value => {
            clearFailures()
            save.mutate({
              key: PARTY_HISTORY_KEY,
              data: { value }
            })
          }}
        />
        {setting.data && setting.data.choice !== null ? (
          <Button
            variant="ghost"
            size="sm"
            disabled={busy}
            onClick={() => {
              clearFailures()
              reset.mutate({ key: PARTY_HISTORY_KEY })
            }}
          >
            {t('settings.party.resetToDefault')}
          </Button>
        ) : null}
        {unavailable ? (
          <div>
            <ErrorText role="alert">{t('settings.party.loadFailed')}</ErrorText>
            <Button
              variant="ghost"
              size="sm"
              onClick={async () => {
                await setting.refetch()
              }}
            >
              {t('common.retry')}
            </Button>
          </div>
        ) : null}
        {failure ? (
          <ErrorText role="alert">{t('settings.party.saveFailed')}</ErrorText>
        ) : null}
      </Content>
    </Card>
  )
}
