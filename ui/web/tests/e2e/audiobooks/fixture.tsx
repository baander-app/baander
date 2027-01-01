import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import { useRef, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Route, Routes } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { BookDetailsPanel } from '@/features/audiobooks/components/BookDetailsPanel'
import { BookCorrectionProvider } from '@/features/audiobooks/components/corrections/BookCorrectionProvider'
import { AudiobooksHomePage } from '@/features/audiobooks/pages/AudiobooksHomePage'
import { BookPage } from '@/features/audiobooks/pages/BookPage'
import { BooksPage } from '@/features/audiobooks/pages/BooksPage'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { SidebarPinnedFooter } from '@/features/layout/components/SidebarPinnedFooter'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { NotificationReader } from '@/features/notification/components/NotificationReader'
import { EpisodeWait } from '@/features/player/components/EpisodeWait'
import { PodcastCorrectionProvider } from '@/features/podcasts/components/corrections/PodcastCorrectionProvider'
import { EpisodeDetailsPanel } from '@/features/podcasts/components/EpisodeDetailsPanel'
import { EpisodePage } from '@/features/podcasts/pages/EpisodePage'
import { PodcastsHomePage } from '@/features/podcasts/pages/PodcastsHomePage'
import { ShowPage } from '@/features/podcasts/pages/ShowPage'
import { ShowsPage } from '@/features/podcasts/pages/ShowsPage'
import { registerPlaybackIntentHandler } from '@/features/session/services/playback-execution'
import { Toaster } from '@/shared/components/ui/sonner'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { setDpopKeyPair } from '@/shared/crypto/dpop-store'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { ThemeProvider } from '@/shared/theme'

function Corrections({ children }: { children: ReactNode }) {
  return (
    <BookCorrectionProvider>
      <PodcastCorrectionProvider>{children}</PodcastCorrectionProvider>
    </BookCorrectionProvider>
  )
}

/** The sidebar with its bell, closed as on a phone. */
function Sidebar() {
  return (
    <NotificationReader>
      <aside aria-label="Sidebar" style={{ display: 'flex', flexDirection: 'column' }}>
        <SidebarPinnedFooter collapsed />
      </aside>
    </NotificationReader>
  )
}

/** Stands for the application around the pages: the main area, the details beside it, and the line above the player bar. */
export function Frame({ hasSidebar }: { hasSidebar: boolean }) {
  const selected = useContextPanelStore(state => state.selectedItem)
  const playButton = useRef<HTMLButtonElement>(null)

  return (
    <Corrections>
      <div style={{ display: 'flex', flexDirection: 'column', height: '100vh' }}>
        <div style={{ display: 'flex', flex: 1, minHeight: 0 }}>
          {hasSidebar && <Sidebar />}
          <main style={{ flex: 1, minWidth: 0 }}>
            <Routes>
              <Route path="/audiobooks" element={<AudiobooksHomePage />} />
              <Route path="/audiobooks/books" element={<BooksPage />} />
              <Route path="/audiobooks/books/:bookId" element={<BookPage />} />
              <Route path="/podcasts" element={<PodcastsHomePage />} />
              <Route path="/podcasts/shows" element={<ShowsPage />} />
              <Route path="/podcasts/shows/:showId" element={<ShowPage />} />
              <Route path="/podcasts/episodes/:episodeId" element={<EpisodePage />} />
            </Routes>
          </main>
          {selected?.type === 'audiobook' && (
            <aside aria-label="Details" style={{ width: 336, overflowY: 'auto' }}>
              <BookDetailsPanel bookId={selected.publicId} />
            </aside>
          )}
          {selected?.type === 'podcast-episode' && (
            <aside aria-label="Details" style={{ width: 336, overflowY: 'auto' }}>
              <EpisodeDetailsPanel episodeId={selected.publicId} />
            </aside>
          )}
        </div>
        <EpisodeWait playButton={playButton} />
      </div>
    </Corrections>
  )
}

/** What the playback session would be asked for stands on the document for the test to read. */
registerPlaybackIntentHandler(async (intent) => {
  if (intent.action === 'load') document.documentElement.dataset.sent = `${intent.media.publicId} from ${intent.position}`
})
setDpopKeyPair(await generateDpopKeyPair())
useAuthStore.setState({
  accessToken: 'fixture-access-token',
  user: {
    publicId: 'reader',
    email: 'reader@baander.app',
    name: 'Reader',
    roles: ['ROLE_USER', 'ROLE_ADMIN'],
    emailVerified: true,
    guest: false,
  },
} as never)
const asked = new URLSearchParams(location.search)
const hasSidebar = asked.has('sidebar')
useContextPanelStore.setState({ isOpen: asked.has('details') })
createRoot(document.getElementById('root')!).render(
  <ThemeProvider>
    <QueryClientProvider client={new OwnedQueryClient()}>
      <BrowserRouter>
        <Frame hasSidebar={hasSidebar} />
        <Toaster />
      </BrowserRouter>
    </QueryClientProvider>
  </ThemeProvider>,
)
