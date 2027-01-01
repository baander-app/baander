import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import type { ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { Toaster } from '@/shared/components/ui/sonner'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { setDpopKeyPair } from '@/shared/crypto/dpop-store'
import { LIVE_QUERY_DESCRIPTORS } from '@/shared/live/descriptors'
import type { LiveFamily } from '@/shared/live/protocol'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import { ThemeProvider } from '@/shared/theme'
import { Frame } from './Frame'

const LIVE_FAMILIES: LiveFamily[] = ['catalog', 'activity', 'marks']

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
  Object.assign(window, { announceChange: () => coordinator.hint(['marks']) })

  return client
}

/** Starts the pages of a fixture, with a member who is signed in and a song that plays. */
export async function startApplication(routes: ReactNode): Promise<void> {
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
          <Frame routes={routes} />
        </BrowserRouter>
        <Toaster />
      </QueryClientProvider>
    </ThemeProvider>,
  )
}
