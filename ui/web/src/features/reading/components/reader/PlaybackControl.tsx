import { Pause, Play, Square } from 'lucide-react'
import { usePlayingItem } from '@/features/player/hooks/use-playing-item'
import { IconControl } from './IconControl'

const ACTIONS = {
  play: { word: 'Play', Icon: Play },
  pause: { word: 'Pause', Icon: Pause },
  stop: { word: 'Stop', Icon: Square },
}

/** The reader takes the room of the player bar, so what plays beside the reading is paused here. */
export function PlaybackControl() {
  const item = usePlayingItem()
  if (!item) return null
  const { word, Icon } = ACTIONS[item.action]

  return (
    <IconControl label={`${word} ${item.title}`} onClick={item.press}>
      <Icon fill="currentColor" />
    </IconControl>
  )
}
