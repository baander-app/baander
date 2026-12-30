import { Repeat, Repeat1, Shuffle } from 'lucide-react'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useTranslation } from '@/shared/i18n'
import { PlayerBarButton } from './PlayerBarButton'

export function ShuffleButton() {
  const { t } = useTranslation()
  const shuffle = usePlayerStore(state => state.shuffle)
  const toggleShuffle = usePlayerStore(state => state.toggleShuffle)

  return (
    <PlayerBarButton
      on={shuffle}
      hint={t(shuffle ? 'player.shuffleOn' : 'player.shuffleOff')}
      label={t('player.shuffle')}
      aria-pressed={shuffle}
      onClick={toggleShuffle}
    >
      <Shuffle size={16} />
    </PlayerBarButton>
  )
}

const REPEAT_LABELS = {
  off: 'player.repeatOff',
  all: 'player.repeatAll',
  one: 'player.repeatOne',
} as const

/** Steps from off to the whole queue to this song, so its label names the state. */
export function RepeatButton() {
  const { t } = useTranslation()
  const repeat = usePlayerStore(state => state.repeat)
  const toggleRepeat = usePlayerStore(state => state.toggleRepeat)
  const Icon = repeat === 'one' ? Repeat1 : Repeat

  return (
    <PlayerBarButton on={repeat !== 'off'} label={t(REPEAT_LABELS[repeat])} onClick={toggleRepeat}>
      <Icon size={16} />
    </PlayerBarButton>
  )
}
