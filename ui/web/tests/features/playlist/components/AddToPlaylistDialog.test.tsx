import type { ReactElement } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'

const testTheme = resolveTheme('dark', 'violet')

const mockUsePlaylistIndex = vi.fn()
const mockPostPlaylistAddSong = vi.fn()
const mockUsePostPlaylistStore = vi.fn()

vi.mock('@/features/playlist/hooks/use-playlist-index', () => ({
  usePlaylistIndex: (...args: unknown[]) => mockUsePlaylistIndex(...args),
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  postPlaylistAddSong: (...args: unknown[]) => mockPostPlaylistAddSong(...args),
  usePostPlaylistStore: (...args: unknown[]) => mockUsePostPlaylistStore(...args),
}))

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
  },
}))

import { toast } from 'sonner'
import { AddToPlaylistDialog } from '@/features/playlist/components/AddToPlaylistDialog'

function mockMutation(overrides = {}) {
  return {
    mutateAsync: vi.fn().mockResolvedValue({ publicId: 'pl_new', userId: 'user-uuid', name: 'New Mix', isPublic: false, isCollaborative: false, isSmart: false, songCount: 0, createdAt: '2026-10-04T12:00:00Z' }),
    isPending: false,
    ...overrides,
  }
}

function renderDialog(ui: ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>)
}

describe('AddToPlaylistDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockPostPlaylistAddSong.mockResolvedValue({})
    mockUsePostPlaylistStore.mockReturnValue(mockMutation())
  })

  it('renders dialog title and description when open', () => {
    mockUsePlaylistIndex.mockReturnValue({
      data: { data: [] },
      isPending: false,
    })

    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open={true} onOpenChange={vi.fn()} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )

    expect(screen.getByText('Add to Playlist')).toBeInTheDocument()
    expect(screen.getByText(/Choose an existing playlist/)).toBeInTheDocument()
  })

  it('shows playlists from API', () => {
    mockUsePlaylistIndex.mockReturnValue({
      data: {
        data: [
          { publicId: 'pl_1', name: 'My Playlist', isSmart: false },
          { publicId: 'pl_2', name: 'Favorites', isSmart: false },
          { publicId: 'pl_3', name: 'Auto Mix', isSmart: true },
        ],
      },
      isPending: false,
    })

    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open={true} onOpenChange={vi.fn()} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )

    expect(screen.getByText('My Playlist')).toBeInTheDocument()
    expect(screen.getByText('Favorites')).toBeInTheDocument()
    // Smart playlists should be excluded from the list
    expect(screen.queryByText('Auto Mix')).not.toBeInTheDocument()
  })

  it('shows loading skeleton while fetching playlists', () => {
    mockUsePlaylistIndex.mockReturnValue({
      data: undefined,
      isPending: true,
    })

    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open={true} onOpenChange={vi.fn()} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )

    // styled-components no longer uses .animate-pulse class; check for data-slot="skeleton"
    const skeletonElements = document.querySelectorAll('[data-slot="skeleton"]')
    expect(skeletonElements.length).toBeGreaterThan(0)
  })

  it('shows empty message when no regular playlists exist', () => {
    mockUsePlaylistIndex.mockReturnValue({
      data: { data: [{ publicId: 'pl_1', name: 'Smart Mix', isSmart: true }] },
      isPending: false,
    })

    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open={true} onOpenChange={vi.fn()} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )

    expect(screen.getByText(/No playlists yet/)).toBeInTheDocument()
  })

  it('shows create playlist form', () => {
    mockUsePlaylistIndex.mockReturnValue({
      data: { data: [] },
      isPending: false,
    })

    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open={true} onOpenChange={vi.fn()} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )

    expect(screen.getByPlaceholderText('New playlist name')).toBeInTheDocument()
    expect(screen.getByText('Create')).toBeInTheDocument()
  })

  it('says that the playlist exists when its songs could not be added, and offers no second one of that name', async () => {
    mockUsePlaylistIndex.mockReturnValue({ data: { data: [] }, isPending: false })
    mockUsePostPlaylistStore.mockReturnValue(mockMutation())
    mockPostPlaylistAddSong.mockRejectedValueOnce(new Error('refused'))
    const onOpenChange = vi.fn()
    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open onOpenChange={onOpenChange} songIds={['song_1', 'song_2']} />
      </SCTypedThemeProvider>,
    )
    fireEvent.change(screen.getByPlaceholderText('New playlist name'), { target: { value: 'New Mix' } })
    fireEvent.click(screen.getByRole('button', { name: 'Create' }))

    await waitFor(() => expect(toast.error).toHaveBeenCalledOnce())
    const { container } = renderDialog(
      <SCTypedThemeProvider theme={testTheme}>{vi.mocked(toast.error).mock.calls[0][0] as ReactElement}</SCTypedThemeProvider>,
    )
    expect(container).toHaveTextContent('Created "New Mix", but not every song was added. Choose it in the list to try again.')
    expect(screen.getByPlaceholderText('New playlist name')).toHaveValue('')
    expect(onOpenChange).not.toHaveBeenCalled()
  })

  it('adds the song to the created playlist using the plain resource response', async () => {
    mockUsePlaylistIndex.mockReturnValue({ data: { data: [] }, isPending: false })
    const create = mockMutation()
    const onOpenChange = vi.fn()
    mockUsePostPlaylistStore.mockReturnValue(create)
    renderDialog(
      <SCTypedThemeProvider theme={testTheme}>
        <AddToPlaylistDialog open onOpenChange={onOpenChange} songIds={['song_1']} />
      </SCTypedThemeProvider>,
    )
    fireEvent.change(screen.getByPlaceholderText('New playlist name'), { target: { value: '  New Mix  ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Create' }))
    await waitFor(() => expect(mockPostPlaylistAddSong).toHaveBeenCalledOnce())
    expect(mockPostPlaylistAddSong.mock.calls[0].slice(0, 2)).toEqual(['pl_new', { songId: 'song_1' }])
    expect(create.mutateAsync).toHaveBeenCalledWith({ data: {
      name: 'New Mix', isPublic: false, isCollaborative: false, isSmart: false, smartRules: [],
    } })
    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false))
  })

  describe('with several songs', () => {
    const songIds = ['song_1', 'song_2', 'song_3']
    const onOpenChange = vi.fn()

    beforeEach(() => {
      mockUsePlaylistIndex.mockReturnValue({
        data: { data: [{ publicId: 'pl_1', name: 'My Playlist', isSmart: false }] },
        isPending: false,
      })
      renderDialog(
        <SCTypedThemeProvider theme={testTheme}>
          <AddToPlaylistDialog open onOpenChange={onOpenChange} songIds={songIds} />
        </SCTypedThemeProvider>,
      )
    })

    it('adds them one after the other, in order, and shows how far it is', async () => {
      const answers: (() => void)[] = []
      mockPostPlaylistAddSong.mockImplementation(() => new Promise<void>((resolve) => answers.push(resolve)))
      expect(screen.getByText(/3 songs\. Choose an existing playlist/)).toBeInTheDocument()

      fireEvent.click(screen.getByText('My Playlist'))
      await waitFor(() => expect(answers).toHaveLength(1))
      expect(screen.getByRole('status')).toHaveTextContent('Adding songs: 0 of 3…')
      expect(screen.getByRole('button', { name: 'My Playlist' })).toBeDisabled()

      answers[0]()
      await waitFor(() => expect(answers).toHaveLength(2))
      expect(screen.getByRole('status')).toHaveTextContent('Adding songs: 1 of 3…')
      answers[1]()
      await waitFor(() => expect(answers).toHaveLength(3))
      answers[2]()

      await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false))
      expect(mockPostPlaylistAddSong.mock.calls.map((call) => call.slice(0, 2))).toEqual(songIds.map((songId) => ['pl_1', { songId }]))
      expect(toast.success).toHaveBeenCalledWith('3 songs added to playlist')
    })

    it('stops at the first song the server refuses and stays open', async () => {
      mockPostPlaylistAddSong.mockResolvedValueOnce({}).mockRejectedValueOnce(new Error('refused'))

      fireEvent.click(screen.getByText('My Playlist'))

      await waitFor(() => expect(toast.error).toHaveBeenCalled())
      expect(mockPostPlaylistAddSong).toHaveBeenCalledTimes(2)
      expect(onOpenChange).not.toHaveBeenCalled()
      expect(toast.success).not.toHaveBeenCalled()
    })
  })
})
