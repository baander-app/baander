import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { cleanup, render, screen, fireEvent } from '@testing-library/react'
import { BrowserRouter } from 'react-router-dom'
import { QueryClientProvider } from '@tanstack/react-query'
import { OwnedQueryClient } from '@/shared/live/query-client'

const {
  mockSetIsPlaying,
  mockSeekTo,
  mockSetVolume,
  mockToggleMute,
  mockPlayNext,
  mockPlayPrevious,
  mockPlayTrack,
  mockRemoveFromQueue,
  mockClearQueue,
} = vi.hoisted(() => ({
  mockSetIsPlaying: vi.fn(),
  mockSeekTo: vi.fn(),
  mockSetVolume: vi.fn(),
  mockToggleMute: vi.fn(),
  mockPlayNext: vi.fn(),
  mockPlayPrevious: vi.fn(),
  mockPlayTrack: vi.fn(),
  mockRemoveFromQueue: vi.fn(),
  mockClearQueue: vi.fn(),
}))

const mockState = {
  currentTrack: null as { publicId: string; title: string; artistName?: string; albumName?: string; duration?: number; filePath?: string } | null,
  isPlaying: false,
  currentTime: 0,
  duration: 0,
  volume: 75,
  muted: false,
  queue: [] as unknown[],
  currentIndex: -1,
  shuffle: false,
  repeat: 'off' as const,
  setIsPlaying: mockSetIsPlaying,
  seekTo: mockSeekTo,
  setVolume: mockSetVolume,
  toggleMute: mockToggleMute,
  playNext: mockPlayNext,
  playPrevious: mockPlayPrevious,
  playTrack: mockPlayTrack,
  removeFromQueue: mockRemoveFromQueue,
  clearQueue: mockClearQueue,
}

vi.mock('@/features/player/stores/player-store', () => ({
  usePlayerStore: Object.assign(
    (selector: (s: unknown) => unknown) => selector(mockState),
    { getState: () => mockState },
  ),
}))

import { NowPlayingBar } from '@/features/player/components/NowPlayingBar'
import { QueueModal } from '@/features/player/components/QueueModal'

const clients: OwnedQueryClient[] = []
afterEach(() => {
  cleanup()
  clients.splice(0).forEach(client => client.dispose())
})

function renderWithRouter(ui: React.ReactElement) {
  const client = new OwnedQueryClient()
  clients.push(client)
  return render(<QueryClientProvider client={client}><BrowserRouter>{ui}</BrowserRouter></QueryClientProvider>)
}

describe('NowPlayingBar', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockState.currentTrack = null
    mockState.isPlaying = false
    mockState.queue = []
    mockState.currentIndex = -1
  })

  it('shows nothing when no current track, but keeps the place where a lost device is announced', () => {
    const { container } = renderWithRouter(<NowPlayingBar />)
    expect(container).toHaveTextContent('')
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
    expect(container.querySelector('[aria-live="polite"]')).toBeEmptyDOMElement()
  })

  it('renders track info and controls when track is playing', () => {
    mockState.currentTrack = {
      publicId: 'song_1',
      title: 'Test Song',
      artistName: 'Test Artist',
      albumName: 'Test Album',
      duration: 240,
    }
    mockState.isPlaying = true
    mockState.currentTime = 45
    mockState.duration = 240

    renderWithRouter(<NowPlayingBar />)

    expect(screen.getByText('Test Song')).toBeInTheDocument()
    expect(screen.getByText('Test Artist')).toBeInTheDocument()
    expect(screen.getByText('Test Album')).toBeInTheDocument()
    expect(screen.getByLabelText('Pause')).toBeInTheDocument()
    expect(screen.getByLabelText('Next')).toBeInTheDocument()
    expect(screen.getByLabelText('Previous')).toBeInTheDocument()
  })
})

describe('QueueModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockState.queue = []
    mockState.currentIndex = -1
    mockState.currentTrack = null
  })

  it('renders nothing when closed', () => {
    const { container } = renderWithRouter(<QueueModal open={false} onClose={vi.fn()} />)
    expect(container.firstChild).toBeNull()
  })

  it('shows queue items when open', () => {
    mockState.queue = [
      { publicId: 's1', title: 'Song 1', artistName: 'Artist 1' },
      { publicId: 's2', title: 'Song 2', artistName: 'Artist 2' },
    ]
    mockState.currentIndex = 0
    mockState.currentTrack = { publicId: 's1', title: 'Song 1', artistName: 'Artist 1' }

    renderWithRouter(<QueueModal open={true} onClose={vi.fn()} />)

    expect(screen.getByText('Queue')).toBeInTheDocument()
    expect(screen.getByText('Song 1')).toBeInTheDocument()
    expect(screen.getByText('Song 2')).toBeInTheDocument()
    expect(screen.getByText('2 tracks')).toBeInTheDocument()
  })

  it('shows empty state when queue is empty', () => {
    renderWithRouter(<QueueModal open={true} onClose={vi.fn()} />)
    expect(screen.getByText('Queue is empty')).toBeInTheDocument()
  })

  it('calls onClose when dismissed', () => {
    const onClose = vi.fn()
    renderWithRouter(<QueueModal open={true} onClose={onClose} />)
    // QueueModal now uses the shared shadcn Dialog, which Radix dismisses on
    // pointer-down-outside (overlay click) and Escape. Both route through
    // onOpenChange(false) -> onClose. Assert the dismiss path via Escape, which
    // is stable in jsdom (Radix's DismissableLayer handles it on the content).
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' })
    expect(onClose).toHaveBeenCalled()
  })
})
