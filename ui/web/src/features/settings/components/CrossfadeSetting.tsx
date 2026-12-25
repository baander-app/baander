import { useId, useState } from 'react'
import styled from 'styled-components'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Slider } from '@/shared/components/ui/slider'
import { Switch } from '@/shared/components/ui/switch'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'

const SHORTEST_SECONDS = 1
const LONGEST_SECONDS = 12

const Content = styled(CardContent)`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const Row = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;

  & > div {
    min-width: 0;
  }
`

const Heading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Description = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const LengthRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.75rem;
`

const LengthLabel = styled.span`
  ${textRole('label')}
  flex-shrink: 0;
  color: var(--color-muted-foreground);
`

const LengthValue = styled.span`
  ${textRole('mono-sm')}
  width: 3rem;
  flex-shrink: 0;
  text-align: right;
`

/** Whether the music player fades from one song into the next, and over how many seconds. */
export function CrossfadeSetting() {
  const { t } = useTranslation()
  const headingId = useId()
  const descriptionId = useId()
  const lengthId = useId()
  const enabled = usePlayerStore(state => state.crossfadeEnabled)
  const length = usePlayerStore(state => state.crossfadeDuration)
  const setEnabled = usePlayerStore(state => state.setCrossfadeEnabled)
  const setLength = usePlayerStore(state => state.setCrossfadeDuration)
  // Each change of the stored length drops the preloaded next song, so a drag stores only its end.
  const [dragged, setDragged] = useState<number | null>(null)
  const seconds = dragged ?? length

  return (
    <Card size="sm">
      <Content>
        <Row>
          <div>
            <Heading id={headingId}>{t('settings.crossfade.label')}</Heading>
            <Description id={descriptionId}>{t('settings.crossfade.description')}</Description>
          </div>
          <Switch
            aria-labelledby={headingId}
            aria-describedby={descriptionId}
            checked={enabled}
            onCheckedChange={setEnabled}
          />
        </Row>
        <LengthRow>
          <LengthLabel id={lengthId}>{t('settings.crossfade.length')}</LengthLabel>
          <Slider
            aria-labelledby={lengthId}
            aria-valuetext={t('settings.crossfade.seconds', { count: seconds })}
            min={SHORTEST_SECONDS}
            max={LONGEST_SECONDS}
            step={1}
            value={[seconds]}
            disabled={!enabled}
            onValueChange={([value]) => setDragged(value)}
            onValueCommit={([value]) => {
              setDragged(null)
              setLength(value)
            }}
          />
          <LengthValue aria-hidden="true">{t('settings.crossfade.shortSeconds', { seconds })}</LengthValue>
        </LengthRow>
      </Content>
    </Card>
  )
}
