import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Link, Route, Routes } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { IssueReaderPage } from '@/features/reading/pages/IssueReaderPage'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { Button } from '@/shared/components/ui/button'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { setDpopKeyPair } from '@/shared/crypto/dpop-store'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { ThemeProvider } from '@/shared/theme'

/** Stands for the application around the reader: the main area, the global shortcuts and a player bar. */
export function Frame() {
  useKeyboardShortcuts()
  const playing = usePlayerStore(state => state.isPlaying)
  const setPlaying = usePlayerStore(state => state.setIsPlaying)

  return (
    <div style={{ display: 'flex', height: '100vh', flexDirection: 'column' }}>
      <main style={{ flex: 1, minHeight: 0, overflowY: 'auto' }}>
        <Routes>
          <Route path="/" element={<Link to="/reading/issues/sampleIssue0000000001">Open the issue</Link>} />
          <Route path="/reading" element={<ReadingHomePage />} />
          <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
        </Routes>
      </main>
      <footer aria-label="Player" style={{ display: 'flex', alignItems: 'center', padding: 16, gap: 16 }}>
        <Button variant="secondary" onClick={() => setPlaying(!playing)}>{playing ? 'Pause' : 'Play'}</Button>
        <output>{playing ? 'Music plays' : 'Music is paused'}</output>
      </footer>
    </div>
  )
}

setDpopKeyPair(await generateDpopKeyPair())
useAuthStore.setState({ accessToken: 'fixture-access-token' })
// The player asks a playback session, which this page has not, so it answers the request itself.
usePlayerStore.setState({
  isPlaying: true,
  setIsPlaying: isPlaying => usePlayerStore.setState({ isPlaying }),
})
createRoot(document.getElementById('root')!).render(
  <ThemeProvider>
    <QueryClientProvider client={new OwnedQueryClient()}>
      <BrowserRouter>
        <Frame />
      </BrowserRouter>
    </QueryClientProvider>
  </ThemeProvider>,
)
