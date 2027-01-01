import type { ReactNode } from 'react'
import { VisuallyHidden } from 'radix-ui'
import { Routes } from 'react-router-dom'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'

declare global {
  interface Window { hasNavigation?: boolean }
}

/**
 * Stands for the application around the reader: the navigation, where a spec asks for it, the main area, the
 * global shortcuts and the player bar.
 */
export function Frame({ routes }: { routes: ReactNode }) {
  useKeyboardShortcuts()
  const playing = usePlayerStore(state => state.isPlaying)
  const isCovered = useContextPanelStore(state => state.isCovered)

  return (
    <div style={{ display: 'flex', height: '100vh', flexDirection: 'column' }}>
      <div style={{ display: 'flex', flex: 1, minHeight: 0 }}>
        {window.hasNavigation && (
          <nav inert={isCovered} style={{ flex: 'none', width: 224 }}><button type="button">Home</button></nav>
        )}
        <main style={{ flex: 1, minWidth: 0, overflowY: 'auto' }}>
          <Routes>{routes}</Routes>
        </main>
      </div>
      <VisuallyHidden.Root>{playing ? 'Music plays' : 'Music is paused'}</VisuallyHidden.Root>
      <NowPlayingBar />
    </div>
  )
}
