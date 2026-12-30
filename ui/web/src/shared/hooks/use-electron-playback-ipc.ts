import { useEffect } from 'react'
import { shownPlayer } from '@/features/player/services/shown-player'

declare global {
  interface Window {
    electron?: {
      playback?: {
        onToggle: (callback: () => void) => () => void
        onNext: (callback: () => void) => () => void
        onPrevious: (callback: () => void) => () => void
        onSeekForward: (callback: () => void) => () => void
        onSeekBackward: (callback: () => void) => () => void
      }
    }
  }
}

/**
 * Listens for Electron playback IPC events and dispatches to the player that is shown.
 * Gracefully no-ops when not running in Electron (no `window.electron`).
 */
export function useElectronPlaybackIpc() {
  useEffect(() => {
    const electron = window.electron
    if (!electron?.playback) return

    const unsubToggle = electron.playback.onToggle(() => {
      shownPlayer.setPlaying(!shownPlayer.isPlaying())
    })

    const unsubNext = electron.playback.onNext(() => {
      shownPlayer.next()
    })

    const unsubPrevious = electron.playback.onPrevious(() => {
      shownPlayer.previous()
    })

    const unsubSeekFwd = electron.playback.onSeekForward(() => {
      shownPlayer.seekTo(shownPlayer.time() + 10)
    })

    const unsubSeekBack = electron.playback.onSeekBackward(() => {
      shownPlayer.seekTo(Math.max(0, shownPlayer.time() - 10))
    })

    return () => {
      unsubToggle()
      unsubNext()
      unsubPrevious()
      unsubSeekFwd()
      unsubSeekBack()
    }
  }, [])
}
