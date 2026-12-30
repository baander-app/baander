import '@fontsource-variable/geist'
import '@fontsource-variable/geist-mono'
import '@fontsource-variable/noto-sans'
import '@/index.css'
import '@/shared/i18n'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Route, Routes } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { BookDetailsPanel } from '@/features/audiobooks/components/BookDetailsPanel'
import { BookCorrectionProvider } from '@/features/audiobooks/components/corrections/BookCorrectionProvider'
import { AudiobooksHomePage } from '@/features/audiobooks/pages/AudiobooksHomePage'
import { BookPage } from '@/features/audiobooks/pages/BookPage'
import { BooksPage } from '@/features/audiobooks/pages/BooksPage'
import { provideAudiobookPlayer } from '@/features/audiobooks/services/play-audiobook'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { setDpopKeyPair } from '@/shared/crypto/dpop-store'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { ThemeProvider } from '@/shared/theme'

/** Stands for the application around the pages: the main area, and the details beside it. */
export function Frame() {
  const selected = useContextPanelStore(state => state.selectedItem)

  return (
    <BookCorrectionProvider>
      <div style={{ display: 'flex', height: '100vh' }}>
        <main style={{ flex: 1, minWidth: 0 }}>
          <Routes>
            <Route path="/audiobooks" element={<AudiobooksHomePage />} />
            <Route path="/audiobooks/books" element={<BooksPage />} />
            <Route path="/audiobooks/books/:bookId" element={<BookPage />} />
          </Routes>
        </main>
        {selected?.type === 'audiobook' && (
          <aside aria-label="Details" style={{ width: 336, overflowY: 'auto' }}>
            <BookDetailsPanel bookId={selected.publicId} />
          </aside>
        )}
      </div>
    </BookCorrectionProvider>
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
// No player is on this page; what it would be told stands on the document for the test to read.
provideAudiobookPlayer(async (bookId, time) => {
  document.documentElement.dataset.played = `${bookId} from ${time ?? 'where it stopped'}`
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
