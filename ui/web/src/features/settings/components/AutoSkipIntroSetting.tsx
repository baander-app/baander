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
import { AUTO_SKIP_INTRO_KEY } from '../auto-skip-intro'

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

export function AutoSkipIntroSetting() {
  const labelId = useId()
  const descriptionId = useId()
  const setting = useUserSetting(AUTO_SKIP_INTRO_KEY)
  const save = useSetUserSetting()
  const reset = useResetUserSetting()
  const unavailable = setting.isError || (!setting.isPending && !setting.data)
  const busy = setting.isPending || save.isPending || reset.isPending
  const failure = save.error ?? reset.error

  return (
    <Card size="sm">
      <Content aria-busy={busy}>
        <div>
          <Label id={labelId}>Automatically skip intros</Label>
          <Description id={descriptionId}>
            Skip verified episode intros during playback. Off by default.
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
            save.mutate({ key: AUTO_SKIP_INTRO_KEY, data: { value } })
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
              reset.mutate({ key: AUTO_SKIP_INTRO_KEY })
            }}
          >
            Reset to default
          </Button>
        ) : null}
        {unavailable ? (
          <div>
            <Description role="alert">Unable to load your intro preference.</Description>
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
          <Description role="alert">Unable to save your intro preference. Try again.</Description>
        ) : null}
      </Content>
    </Card>
  )
}
