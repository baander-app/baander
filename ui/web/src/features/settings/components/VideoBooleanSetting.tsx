import { useId } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Switch } from '@/shared/components/ui/switch'
import { textRole } from '@/shared/theme'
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

interface VideoBooleanSettingProps {
  settingKey: string
  label: string
  description: string
  failureLabel: string
}

export function VideoBooleanSetting({ settingKey, label, description, failureLabel }: VideoBooleanSettingProps) {
  const labelId = useId()
  const descriptionId = useId()
  const setting = useUserSetting(settingKey)
  const save = useSetUserSetting()
  const reset = useResetUserSetting()
  const unavailable = setting.isError || (!setting.isPending && !setting.data)
  const busy = setting.isPending || save.isPending || reset.isPending
  const failure = save.error ?? reset.error

  return (
    <Card size="sm">
      <Content aria-busy={busy}>
        <div>
          <Label id={labelId}>{label}</Label>
          <Description id={descriptionId}>
            {description}
          </Description>
        </div>
        <Switch
          aria-labelledby={labelId}
          aria-describedby={descriptionId}
          checked={setting.data?.value === true}
          disabled={busy || unavailable}
          onCheckedChange={value => {
            save.reset()
            reset.reset()
            save.mutate({ key: settingKey, data: { value } })
          }}
        />
        {setting.data?.choice !== null && setting.data ? (
          <Button
            variant="ghost"
            size="sm"
            disabled={busy}
            onClick={() => {
              save.reset()
              reset.reset()
              reset.mutate({ key: settingKey })
            }}
          >
            Reset to default
          </Button>
        ) : null}
        {unavailable ? (
          <div>
            <Description role="alert">Unable to load your {failureLabel} preference.</Description>
            <Button
              variant="ghost"
              size="sm"
              onClick={async () => { await setting.refetch() }}
            >
              Retry
            </Button>
          </div>
        ) : null}
        {failure ? (
          <Description role="alert">Unable to save your {failureLabel} preference. Try again.</Description>
        ) : null}
      </Content>
    </Card>
  )
}
