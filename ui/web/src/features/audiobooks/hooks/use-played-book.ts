import { useSyncExternalStore } from 'react'
import { spokenControls } from '@/features/player/services/spoken-controls'
import { spokenTime } from '@/features/player/stores/player-time-tracker'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import type { Audiobook, AudiobookDetail } from '../api/types'
import { chapterAtTime, chapterOfPosition, isStarted } from '../lib/listening'
import { playAudiobook } from '../services/play-audiobook'

interface PlayAction {
  label: 'Play' | 'Continue' | 'Pause'
  run: () => void
}

/** What the play button of a book does: it stops the book while the player plays it. */
export function usePlayAction({ publicId, listening }: Pick<Audiobook, 'publicId' | 'listening'>): PlayAction {
  const isPlaying = useSpokenStore(({ item, isPlaying: plays }) => plays && item?.publicId === publicId)
  if (isPlaying) return { label: 'Pause', run: () => spokenControls.setPlaying(false) }

  return {
    label: isStarted(listening) ? 'Continue' : 'Play',
    run: () => playAudiobook(publicId),
  }
}

/** The chapter that the player is in while it has the book open, otherwise the one where the member stopped. */
export function useCurrentChapter({ publicId, chapters, listening }: AudiobookDetail): number | null {
  const isOpen = useSpokenStore(({ item }) => item?.publicId === publicId)

  return useSyncExternalStore(spokenTime.subscribe, () => (
    isOpen ? chapterAtTime(chapters, spokenTime.current() * 1000) : chapterOfPosition(chapters, listening)
  ))
}
