import { useCallback, useState, type ReactNode } from 'react'
import { VisuallyHidden } from 'radix-ui'
import { Routes } from 'react-router-dom'
import { SkipNavigation } from '@/features/layout/components/SkipNavigation'
import { useFocusBehindReader } from '@/features/layout/hooks/use-focus-behind-reader'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useReaderHands } from '@/features/reader/stores/open-reader-store'
import { KeyboardShortcutsHelp } from '@/shared/components/keyboard-shortcuts-help'
import { MainArea } from '@/shared/components/page-layout'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'

declare global {
  interface Window { hasNavigation?: boolean }
}

/**
 * Stands for the application around the reader: the navigation with the link past it, where a spec asks for them, the
 * main area, the global shortcuts with their help, and the player bar.
 */
export function Frame({ routes }: { routes: ReactNode }) {
  const [helpOpen, setHelpOpen] = useState(false)
  const onToggleHelp = useCallback(() => setHelpOpen(open => !open), [])
  useKeyboardShortcuts({ onToggleHelp })
  useFocusBehindReader()
  const playing = usePlayerStore(state => state.isPlaying)
  const isCovered = useContextPanelStore(state => state.isCovered)

  return (
    <div style={{ display: 'flex', height: '100vh', flexDirection: 'column' }}>
      {window.hasNavigation && <SkipNavigation />}
      <div style={{ display: 'flex', flex: 1, minHeight: 0 }}>
        {window.hasNavigation && (
          <nav inert={isCovered} style={{ flex: 'none', width: 224 }}><button type="button">Home</button></nav>
        )}
        <MainArea>
          <Routes>{routes}</Routes>
        </MainArea>
      </div>
      <VisuallyHidden.Root>{playing ? 'Music plays' : 'Music is paused'}</VisuallyHidden.Root>
      <NowPlayingBar />
      <KeyboardShortcutsHelp open={helpOpen} onOpenChange={setHelpOpen} reader={useReaderHands()} />
    </div>
  )
}
