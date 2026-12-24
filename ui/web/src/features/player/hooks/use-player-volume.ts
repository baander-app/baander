import { useState } from 'react'
import { shownVolume } from '../stores/player-preferences-slice'
import { usePlayerStore } from '../stores/player-store'

/**
 * The volume control of a player surface. The slider follows the thumb while the listener moves it and
 * sends one request on release, because each request is a command that the playing device answers.
 */
export function usePlayerVolume() {
  const volume = usePlayerStore(shownVolume)
  const setVolume = usePlayerStore((s) => s.setVolume)
  const toggleMute = usePlayerStore((s) => s.toggleMute)
  const [dragged, setDragged] = useState<number | null>(null)

  return {
    volume: dragged ?? volume,
    silent: volume === 0,
    toggleMute,
    slider: {
      min: 0,
      max: 100,
      step: 1,
      value: [dragged ?? volume],
      onValueChange: ([value]: number[]) => setDragged(value),
      onValueCommit: ([value]: number[]) => {
        setDragged(null)
        setVolume(value)
      },
      onPointerCancel: () => setDragged(null),
    },
  }
}
