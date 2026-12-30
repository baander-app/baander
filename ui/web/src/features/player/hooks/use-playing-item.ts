import { usePartyPlaybackStore } from '@/features/party/stores/party-playback-store'
import { useRadioPlayback } from '@/features/radio/hooks/use-radio-playback'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { spokenControls } from '../services/spoken-controls'
import { usePlayerStore } from '../stores/player-store'
import { isToPlay, useSpokenStore } from '../stores/spoken-store'

export interface PlayingItem {
  title: string
  /** What a press does. A radio station has no pause: it stops, and is gone from the player. */
  action: 'play' | 'pause' | 'stop'
  press: () => void
}

/**
 * What the player bar shows on this device and what its main button does, for a page that takes the
 * bar's room. Null while there is nothing to play, and in a party, whose bar has more than one button.
 */
export function usePlayingItem(): PlayingItem | null {
  const isInParty = usePartyPlaybackStore((s) => s.mode !== 'idle')
  const station = useRadioStore((s) => s.activeStation)
  const { stop } = useRadioPlayback()
  const spokenTitle = useSpokenStore((s) => s.item?.title)
  const isSpokenToPlay = useSpokenStore(isToPlay)
  const songTitle = usePlayerStore((s) => s.currentTrack?.title)
  const isSongPlaying = usePlayerStore((s) => s.isPlaying)
  const setIsPlaying = usePlayerStore((s) => s.setIsPlaying)

  if (isInParty) return null
  if (station) return { title: station.name, action: 'stop', press: () => { stop().catch(() => undefined) } }
  if (spokenTitle !== undefined) {
    return {
      title: spokenTitle,
      action: isSpokenToPlay ? 'pause' : 'play',
      press: () => spokenControls.setPlaying(!isSpokenToPlay),
    }
  }
  if (songTitle === undefined) return null

  return {
    title: songTitle,
    action: isSongPlaying ? 'pause' : 'play',
    press: () => setIsPlaying(!isSongPlaying),
  }
}
