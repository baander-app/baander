import type { ReactNode } from 'react'
import { VisuallyHidden } from 'radix-ui'
import { Routes } from 'react-router-dom'
import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'

/** Stands for the application around the reader: the main area, the global shortcuts and the player bar. */
export function Frame({ routes }: { routes: ReactNode }) {
  useKeyboardShortcuts()
  const playing = usePlayerStore(state => state.isPlaying)

  return (
    <div style={{ display: 'flex', height: '100vh', flexDirection: 'column' }}>
      <main style={{ flex: 1, minHeight: 0, overflowY: 'auto' }}>
        <Routes>{routes}</Routes>
      </main>
      <VisuallyHidden.Root>{playing ? 'Music plays' : 'Music is paused'}</VisuallyHidden.Root>
      <NowPlayingBar />
    </div>
  )
}
