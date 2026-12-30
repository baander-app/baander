import { useId } from 'react'
import styled from 'styled-components'
import { SpeedControl } from '@/features/player/components/SpeedControl'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent } from '@/shared/components/ui/card'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import {
  useResetUserSetting,
  useSetUserSetting,
  useUserSetting
} from '../hooks/use-user-settings'
import { LISTENING_SPEED_KEY } from '../listening-speed'

const Content = styled(CardContent)`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const Heading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Description = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Actions = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
`

/** How fast books and episodes play that have no speed of their own. */
export function ListeningSpeedSetting() {
  const { t } = useTranslation()
  const headingId = useId()
  const setting = useUserSetting(LISTENING_SPEED_KEY)
  const save = useSetUserSetting()
  const reset = useResetUserSetting()
  const unavailable = setting.isError || (!setting.isPending && !setting.data)
  const busy = setting.isPending || save.isPending || reset.isPending
  const percent = setting.data?.value

  return (
    <Card size="sm">
      <Content aria-busy={busy}>
        <div>
          <Heading id={headingId}>{t('settings.listeningSpeed.label')}</Heading>
          <Description>{t('settings.listeningSpeed.description')}</Description>
        </div>
        <SpeedControl
          aria-labelledby={headingId}
          value={typeof percent === 'number' ? percent / 100 : 1}
          disabled={busy || unavailable}
          onChange={(rate) => {
            reset.reset()
            save.mutate({ key: LISTENING_SPEED_KEY, data: { value: Math.round(rate * 100) } })
          }}
        />
        {setting.data?.choice != null && (
          <Actions>
            <Button
              variant="ghost"
              size="sm"
              disabled={busy}
              onClick={() => {
                save.reset()
                reset.mutate({ key: LISTENING_SPEED_KEY })
              }}
            >
              {t('settings.listeningSpeed.reset')}
            </Button>
          </Actions>
        )}
        {unavailable && (
          <Actions>
            <Description role="alert">{t('settings.listeningSpeed.loadFailed')}</Description>
            <Button variant="ghost" size="sm" onClick={() => { setting.refetch() }}>
              {t('settings.listeningSpeed.retry')}
            </Button>
          </Actions>
        )}
        {(save.isError || reset.isError) && (
          <Description role="alert">{t('settings.listeningSpeed.saveFailed')}</Description>
        )}
      </Content>
    </Card>
  )
}
