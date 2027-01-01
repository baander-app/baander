import { useId } from 'react'
import styled from 'styled-components'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Switch } from '@/shared/components/ui/switch'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { useBrowserPush } from '../hooks/use-browser-push'

const Content = styled(CardContent)`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm) var(--space-md);
`

const Words = styled.div`
  flex: 1;
  min-width: 0;
`

const Label = styled.p`
  ${textRole('body')}
  margin: 0;
  font-weight: 500;
`

const Description = styled.p`
  ${textRole('caption')}
  margin: 0;
  color: var(--color-muted-foreground);
`

const Failure = styled.p`
  ${textRole('caption')}
  flex-basis: 100%;
  margin: 0;
  color: var(--color-destructive);
`

/** Whether push messages come to the browser in use. */
export function BrowserPushSetting() {
  const { t } = useTranslation()
  const labelId = useId()
  const descriptionId = useId()
  const { isOn, isChanging, obstacle, failure, turn } = useBrowserPush()

  return (
    <Card size="sm">
      <Content aria-busy={isChanging}>
        <Words>
          <Label id={labelId}>{t('settings.notifications.push.label')}</Label>
          <Description id={descriptionId} role={obstacle ? 'status' : undefined}>
            {t(obstacle ? `settings.notifications.push.obstacle.${obstacle}` : 'settings.notifications.push.description')}
          </Description>
        </Words>
        <Switch
          aria-labelledby={labelId}
          aria-describedby={descriptionId}
          checked={isOn}
          disabled={obstacle !== null}
          onCheckedChange={turn}
        />
        {failure && <Failure role="alert">{t(`settings.notifications.push.failure.${failure}`)}</Failure>}
      </Content>
    </Card>
  )
}
