import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import { VisuallyHidden } from 'radix-ui'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Link, Route, Routes } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { IssueReaderPage } from '@/features/reading/pages/IssueReaderPage'
import { PublicationPage } from '@/features/reading/pages/PublicationPage'
import { PublicationsPage } from '@/features/reading/pages/PublicationsPage'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'
import { ReadingMarksPage } from '@/features/reading/pages/ReadingMarksPage'
import { Toaster } from '@/shared/components/ui/sonner'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { setDpopKeyPair } from '@/shared/crypto/dpop-store'
import { useKeyboardShortcuts } from '@/shared/hooks/use-keyboard-shortcuts'
import { LIVE_QUERY_DESCRIPTORS } from '@/shared/live/descriptors'
import type { LiveFamily } from '@/shared/live/protocol'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import { ThemeProvider } from '@/shared/theme'

/** Stands for the application around the reader: the main area, the global shortcuts and the player bar. */
export function Frame() {
  useKeyboardShortcuts()
  const playing = usePlayerStore(state => state.isPlaying)

  return (
    <div style={{ display: 'flex', height: '100vh', flexDirection: 'column' }}>
      <main style={{ flex: 1, minHeight: 0, overflowY: 'auto' }}>
        <Routes>
          <Route path="/" element={<Link to="/reading/issues/sampleIssue0000000001">Open the issue</Link>} />
          <Route path="/reading" element={<ReadingHomePage />} />
          <Route path="/reading/bookmarks" element={<ReadingMarksPage />} />
          <Route path="/reading/publications" element={<PublicationsPage />} />
          <Route path="/reading/publications/:publicationId" element={<PublicationPage />} />
          <Route path="/reading/issues/:issueId" element={<IssueReaderPage />} />
        </Routes>
      </main>
      <VisuallyHidden.Root>{playing ? 'Music plays' : 'Music is paused'}</VisuallyHidden.Root>
      <NowPlayingBar />
    </div>
  )
}

const LIVE_FAMILIES: LiveFamily[] = ['catalog', 'activity']

/** Refreshes as the live updates do. The spec calls `announceChange` in the place of the server's message. */
function startLiveUpdates(): OwnedQueryClient {
  const client = new OwnedQueryClient()
  const coordinator = new LiveQueryCoordinator(client, {
    getSnapshot: () => ({
      status: 'current',
      authorityReady: true,
      families: LIVE_FAMILIES,
      authorizationFingerprint: 'a'.repeat(16),
      health: { state: 'current', oldestPendingAgeMs: null },
    }),
    subscribe: () => () => undefined,
    subscribeEvents: () => () => undefined,
    completeRecovery: () => undefined,
    resourceReadFailed: () => undefined,
  }, LIVE_QUERY_DESCRIPTORS)
  client.setCoordinator(coordinator)
  coordinator.start()
  Object.assign(window, { announceChange: () => coordinator.hint(['activity']) })

  return client
}

setDpopKeyPair(await generateDpopKeyPair())
useAuthStore.setState({ accessToken: 'fixture-access-token' })
// The player asks a playback session, which this page has not, so it answers the request itself.
usePlayerStore.setState({
  currentTrack: { publicId: 'song', title: 'Low Tide', available: true },
  isPlaying: true,
  setIsPlaying: isPlaying => usePlayerStore.setState({ isPlaying }),
})
createRoot(document.getElementById('root')!).render(
  <ThemeProvider>
    <QueryClientProvider client={startLiveUpdates()}>
      <BrowserRouter>
        <Frame />
      </BrowserRouter>
      <Toaster />
    </QueryClientProvider>
  </ThemeProvider>,
)
