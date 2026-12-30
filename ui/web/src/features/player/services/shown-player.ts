import { usePartyPlaybackStore } from '@/features/party/stores/party-playback-store'
import { usePlayerStore } from '../stores/player-store'
import { getCurrentTime } from '../stores/player-time-tracker'
import { isToPlay, useSpokenStore } from '../stores/spoken-store'
import { shownTime, spokenControls } from './spoken-controls'

/** A party has the player bar while the account takes part in one. */
const showsBook = () => useSpokenStore.getState().item !== null && usePartyPlaybackStore.getState().mode === 'idle'

/** What the keyboard and the desktop app control: the book that the player bar shows, or else the songs. */
export const shownPlayer = {
  isPlaying: () => showsBook() ? isToPlay(useSpokenStore.getState()) : usePlayerStore.getState().isPlaying,
  setPlaying: (playing: boolean) => {
    if (showsBook()) spokenControls.setPlaying(playing)
    else usePlayerStore.getState().setIsPlaying(playing)
  },
  next: () => {
    if (showsBook()) spokenControls.nextChapter()
    else usePlayerStore.getState().playNext()
  },
  previous: () => {
    if (showsBook()) spokenControls.previousChapter()
    else usePlayerStore.getState().playPrevious()
  },
  time: () => showsBook() ? shownTime() : getCurrentTime(),
  seekTo: (time: number) => {
    if (showsBook()) spokenControls.seek(time)
    else usePlayerStore.getState().seekTo(time)
  },
}
