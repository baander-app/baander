import { useSyncExternalStore } from 'react'
import { spokenControls } from '@/features/player/services/spoken-controls'
import { spokenTime } from '@/features/player/stores/player-time-tracker'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { chapterAtTime, chapterOfPosition, isStarted } from '../lib/listening'
import type { Chapter, ListenedItem } from '../types'

export interface PlayAction {
  label: 'Play' | 'Continue' | 'Pause'
  /** Whether the item is on its way to be played. The button then ends that. */
  isStarting: boolean
  run: () => void
}

/** What the play button of an item does: it stops the item while the player plays or starts it, and calls `play` otherwise. */
export function useItemPlayAction({ publicId, listening }: Pick<ListenedItem, 'publicId' | 'listening'>, play: () => void): PlayAction {
  const isPlaying = useSpokenStore(({ item, isPlaying: plays }) => plays && item?.publicId === publicId)
  const isStarting = useSpokenStore(({ startingId }) => startingId === publicId) && !isPlaying
  if (isPlaying) return { label: 'Pause', isStarting, run: () => spokenControls.setPlaying(false) }
  if (isStarting) return { label: 'Pause', isStarting, run: spokenControls.endStart }

  return { label: isStarted(listening) ? 'Continue' : 'Play', isStarting, run: play }
}

interface ItemWithChapters extends Pick<ListenedItem, 'publicId' | 'listening'> {
  chapters: readonly Chapter[]
}

/** The chapter that the player is in while it has the item open, otherwise the one where the member stopped. */
export function useCurrentChapter({ publicId, chapters, listening }: ItemWithChapters): number | null {
  const isOpen = useSpokenStore(({ item }) => item?.publicId === publicId)

  return useSyncExternalStore(spokenTime.subscribe, () => (
    isOpen ? chapterAtTime(chapters, spokenTime.current() * 1000) : chapterOfPosition(chapters, listening)
  ))
}
