import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import type { ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Route, Routes } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { BookDetailsPanel } from '@/features/audiobooks/components/BookDetailsPanel'
import { BookCorrectionProvider } from '@/features/audiobooks/components/corrections/BookCorrectionProvider'
import { AudiobooksHomePage } from '@/features/audiobooks/pages/AudiobooksHomePage'
import { BookPage } from '@/features/audiobooks/pages/BookPage'
import { BooksPage } from '@/features/audiobooks/pages/BooksPage'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { PodcastCorrectionProvider } from '@/features/podcasts/components/corrections/PodcastCorrectionProvider'
import { EpisodeDetailsPanel } from '@/features/podcasts/components/EpisodeDetailsPanel'
import { EpisodePage } from '@/features/podcasts/pages/EpisodePage'
import { ShowPage } from '@/features/podcasts/pages/ShowPage'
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

/** Stands for the application around the pages: the main area, and the details beside it. */
export function Frame() {
  const selected = useContextPanelStore(state => state.selectedItem)

  return (
    <Corrections>
      <div style={{ display: 'flex', height: '100vh' }}>
        <main style={{ flex: 1, minWidth: 0 }}>
          <Routes>
            <Route path="/audiobooks" element={<AudiobooksHomePage />} />
            <Route path="/audiobooks/books" element={<BooksPage />} />
            <Route path="/audiobooks/books/:bookId" element={<BookPage />} />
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
    </Corrections>
  )
}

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
useContextPanelStore.setState({ isOpen: new URLSearchParams(location.search).has('details') })
createRoot(document.getElementById('root')!).render(
  <ThemeProvider>
    <QueryClientProvider client={new OwnedQueryClient()}>
      <BrowserRouter>
        <Frame />
      </BrowserRouter>
    </QueryClientProvider>
  </ThemeProvider>,
)
