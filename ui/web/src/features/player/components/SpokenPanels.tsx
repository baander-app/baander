import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { spokenControls } from '../services/spoken-controls'
import { useSpokenTime } from '../stores/player-time-tracker'
import { shownRate, SLEEP_MINUTES, useSpokenStore, type SleepChoice } from '../stores/spoken-store'
import { ChapterList } from './ChapterList'
import { SpeedControl } from './SpeedControl'

export type SpokenPanelName = 'speed' | 'chapters' | 'sleep'

const Choices = styled.div`
  display: flex;
  flex-direction: column;
  gap: 2px;
`

const Choice = styled(Button)`
  justify-content: flex-start;
  height: 2.75rem;
  font-weight: 400;

  &[aria-pressed='true'],
  &[aria-pressed='true']:hover {
    background-color: var(--color-selected);
    font-weight: 500;
  }
`

function SpeedPanel() {
  const { t } = useTranslation()
  const rate = useSpokenStore(shownRate)

  return <SpeedControl aria-label={t('player.spoken.speed.title')} value={rate} onChange={spokenControls.setRate} />
}

function ChaptersPanel({ onDone }: { onDone: () => void }) {
  const item = useSpokenStore(state => state.item)
  const time = useSpokenTime()
  if (item === null) return null

  return (
    <ChapterList
      item={item}
      time={time}
      onChoose={(index) => {
        spokenControls.playChapter(index)
        onDone()
      }}
    />
  )
}

function SleepPanel({ onDone }: { onDone: () => void }) {
  const { t } = useTranslation()
  const chosen = useSpokenStore(state => state.sleep?.choice ?? null)
  const hasChapters = useSpokenStore(state => (state.item?.chapters.length ?? 0) > 0)
  const choices: { choice: SleepChoice | null; label: string }[] = [
    { choice: null, label: t('player.spoken.sleep.off') },
    ...SLEEP_MINUTES.map(minutes => ({ choice: minutes, label: t('player.spoken.sleep.minutes', { minutes }) })),
    ...(hasChapters ? [{ choice: 'chapter' as const, label: t('player.spoken.sleep.chapter') }] : []),
  ]

  return (
    <Choices role="group" aria-label={t('player.spoken.sleep.title')}>
      {choices.map(({ choice, label }) => (
        <Choice
          key={label}
          variant="ghost"
          aria-pressed={choice === chosen}
          onClick={() => {
            spokenControls.setSleep(choice)
            onDone()
          }}
        >
          {label}
        </Choice>
      ))}
    </Choices>
  )
}

export function SpokenPanel({ name, onDone }: { name: SpokenPanelName; onDone: () => void }) {
  if (name === 'speed') return <SpeedPanel />
  if (name === 'chapters') return <ChaptersPanel onDone={onDone} />
  return <SleepPanel onDone={onDone} />
}
