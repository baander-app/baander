import { registerPlaybackIntentHandler } from '@/features/session/services/playback-execution'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { toast } from 'sonner'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { GetPlaylistShow200Data } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { PlaylistDetailPage } from '../PlaylistDetailPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  customInstance: vi.fn(),
}))

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))

const mockRequest = vi.mocked(customInstance)
const initialAuthState = useAuthStore.getState()

const OWNER = 'ownerPublicId00000001'
const COLLABORATOR = 'collabPublicId0000001'
const STRANGER = 'viewerPublicId0000001'
const PLAYLIST = 'playlistPublicId00001'
const PLAYLIST_URL = `/api/playlists/${PLAYLIST}`

let served: GetPlaylistShow200Data

function playlist(overrides: Partial<GetPlaylistShow200Data> = {}): GetPlaylistShow200Data {
  return {
    publicId: PLAYLIST,
    ownerPublicId: OWNER,
    collaboratorPublicIds: [COLLABORATOR],
    name: 'Road trip',
    description: 'Songs for the drive',
    isPublic: false,
    isCollaborative: true,
    isSmart: false,
    songCount: 0,
    createdAt: '2026-10-14T10:00:00+00:00',
    songs: [],
    ...overrides,
  }
}

function serve() {
  mockRequest.mockImplementation(async (url: string, options: RequestInit) => {
    if (url === PLAYLIST_URL && options.method === 'GET') return { data: served }
    if (url === `${PLAYLIST_URL}/collaborators/${COLLABORATOR}` && options.method === 'DELETE') {
      served = { ...served, collaboratorPublicIds: [] }

      return undefined
    }

    throw new Error(`Unexpected request ${options.method} ${url}`)
  })
}

function signInAs(publicId: string) {
  useAuthStore.setState({
    user: { publicId, email: 'member@baander.app', name: 'Member', roles: ['ROLE_USER'] },
    isAuthenticated: true,
  })
}

function renderPage() {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[`/music/playlists/${PLAYLIST}`]}>
        <Routes>
          <Route path="/music/playlists" element={<h1>All playlists</h1>} />
          <Route path="/music/playlists/:publicId" element={<PlaylistDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )

  return client
}

describe('PlaylistDetailPage sharing controls', () => {
  const playback = vi.fn(async () => {})
  let unregister: () => void
  beforeEach(() => {
    playback.mockClear()
    unregister = registerPlaybackIntentHandler(playback)
    usePlayerStore.getState().runtimeActions.clearQueue()
    served = playlist()
    mockRequest.mockReset()
    serve()
  })

  afterEach(() => {
    unregister()
    cleanup()
    useAuthStore.setState(initialAuthState, true)
  })

  it('retains unavailable metadata and selects the correct available song after queue filtering', async () => {
    served = playlist({ songs: [
      { publicId: 'missing', title: 'Missing song', available: false },
      { publicId: 'present', title: 'Present song', available: true },
    ] })
    signInAs(STRANGER)
    renderPage()
    expect(await screen.findByText('· Unavailable')).toBeInTheDocument()
    fireEvent.click(screen.getByText('Missing song'))
    expect(usePlayerStore.getState().currentTrack).toBeNull()
    expect(useContextPanelStore.getState().selectedItem).toEqual({ type: 'song', publicId: 'missing' })
    fireEvent.click(screen.getByText('Present song'))
    expect(playback).toHaveBeenCalledExactlyOnceWith({ action: 'load', media: { kind: 'song', publicId: 'present' },
      queue: ['present'], currentTrackIndex: 0, position: 0, desiredState: 'playing' })
  })

  it('sets each song title in its album language and leaves the artist to its own', async () => {
    served = playlist({ songs: [
      { publicId: 'japanese', title: '直', artistName: '周杰倫', albumLanguage: 'jpn', available: true },
    ] })
    signInAs(STRANGER)
    renderPage()

    const title = await screen.findByText('直')
    const artist = screen.getByText('周杰倫')
    expect(title).toHaveAttribute('lang', 'ja')
    expect(artist).toHaveAttribute('lang', 'en')
    expect(title).not.toContainElement(artist)
  })

  it('offers the owner the share dialog and no leave action', async () => {
    signInAs(OWNER)
    renderPage()

    expect(await screen.findByRole('button', { name: 'Share' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Leave playlist' })).not.toBeInTheDocument()
  })

  it('lets a collaborator leave: their own row is deleted and the list page opens', async () => {
    signInAs(COLLABORATOR)
    const user = userEvent.setup()
    const client = renderPage()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const remove = vi.spyOn(client, 'removeQueries')

    await user.click(await screen.findByRole('button', { name: 'Leave playlist' }))

    expect(await screen.findByRole('heading', { name: 'All playlists' })).toBeInTheDocument()
    const deletes = mockRequest.mock.calls.filter(([, options]) => options.method === 'DELETE')
    expect(deletes).toHaveLength(1)
    expect(deletes[0][0]).toBe(`${PLAYLIST_URL}/collaborators/${COLLABORATOR}`)
    expect(invalidate).toHaveBeenCalledWith({ predicate: expect.any(Function) })
    expect(remove).toHaveBeenCalledWith({ queryKey: [PLAYLIST_URL] })
    expect(invalidate).not.toHaveBeenCalledWith({ queryKey: [PLAYLIST_URL] })
    expect(screen.queryByRole('button', { name: 'Share' })).not.toBeInTheDocument()
  })

  it('shows a collaborator no share dialog', async () => {
    signInAs(COLLABORATOR)
    renderPage()

    await screen.findByRole('button', { name: 'Leave playlist' })
    expect(screen.queryByRole('button', { name: 'Share' })).not.toBeInTheDocument()
  })

  it('shows an unrelated viewer neither control', async () => {
    signInAs(STRANGER)
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Road trip' })).toBeInTheDocument()
    await waitFor(() => expect(mockRequest).toHaveBeenCalled())
    expect(screen.queryByRole('button', { name: 'Share' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Leave playlist' })).not.toBeInTheDocument()
  })
})

describe('PlaylistDetailPage songs', () => {
  const ROW_PX = 48
  const REVISIONS = ['aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb', 'cccccccccccccccc']
  let revision: number
  /** While set, the page reads the playlist as it was before the last change. */
  let stale: GetPlaylistShow200Data | null

  function songs(...titles: string[]) {
    return titles.map((title, position) => ({
      publicId: title.toLowerCase(),
      title,
      position,
      available: true,
    }))
  }

  function change(next: GetPlaylistShow200Data['songs']) {
    revision++
    served = { ...served, songs: next, revision: REVISIONS[revision] }
  }

  function requests(method: string) {
    return mockRequest.mock.calls.filter(([, options]) => options.method === method)
  }

  beforeEach(() => {
    vi.mocked(toast.error).mockClear()
    revision = 0
    stale = null
    served = playlist({ songs: songs('One', 'Two', 'Three'), revision: REVISIONS[0] })
    mockRequest.mockReset()
    mockRequest.mockImplementation(async (url: string, options: RequestInit) => {
      if (url === PLAYLIST_URL && options.method === 'GET') return { data: stale ?? served }
      if (url === `${PLAYLIST_URL}/songs/two` && options.method === 'DELETE') {
        change(songs('One', 'Three'))

        return undefined
      }
      if (url === `${PLAYLIST_URL}/reorder` && options.method === 'POST') {
        const { expectedRevision, songIds } = JSON.parse(String(options.body))
        if (expectedRevision !== served.revision) {
          throw Object.assign(new Error('conflict'), { isAxiosError: true, response: { status: 409, data: {} } })
        }
        const byId = new Map((served.songs ?? []).map((song) => [song.publicId, song]))
        change(songIds.map((id: string, position: number) => ({ ...byId.get(id)!, position })))

        return { data: { revision: served.revision } }
      }

      throw new Error(`Unexpected request ${options.method} ${url}`)
    })
    // Gives each row a place in a column, so the keyboard sensor can find its neighbours.
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const container = this.parentElement
      const index = container?.parentElement?.getAttribute('role') === 'list'
        ? [...container.children].indexOf(this)
        : -1

      return index < 0
        ? new DOMRect(0, 0, 320, 600)
        : new DOMRect(0, index * ROW_PX, 320, ROW_PX)
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    cleanup()
    useAuthStore.setState(initialAuthState, true)
  })

  async function shown() {
    const list = await screen.findByRole('list', { name: 'Songs' })

    return within(list).getAllByRole('listitem').map((item) => item.textContent)
  }

  async function moveDown(title: string) {
    const handle = await screen.findByRole('button', { name: `Move ${title}` })
    const wait = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)))
    handle.focus()
    fireEvent.keyDown(handle, { key: ' ', code: 'Space' })
    await wait()
    fireEvent.keyDown(handle, { key: 'ArrowDown', code: 'ArrowDown' })
    await wait()
    fireEvent.keyDown(handle, { key: ' ', code: 'Space' })
  }

  it('numbers the songs from one', async () => {
    signInAs(STRANGER)
    renderPage()

    expect(await shown()).toEqual(['1OneUnknown artist', '2TwoUnknown artist', '3ThreeUnknown artist'])
  })

  it.each([
    ['the owner', OWNER, {}, true],
    ['a collaborator while collaboration is on', COLLABORATOR, {}, true],
    ['a collaborator while it is off', COLLABORATOR, { isCollaborative: false }, false],
    ['anyone else', STRANGER, {}, false],
    ['the owner of a smart playlist', OWNER, { isSmart: true }, false],
  ])('for %s, offers to change the songs only when the server allows it', async (_who, viewer, overrides, allowed) => {
    served = { ...served, ...overrides }
    signInAs(viewer)
    renderPage()

    await shown()
    expect(screen.queryAllByRole('button', { name: /^Remove / })).toHaveLength(allowed ? 3 : 0)
    expect(screen.queryAllByRole('button', { name: /^Move / })).toHaveLength(allowed ? 3 : 0)
  })

  it('removes a song without playing it', async () => {
    signInAs(OWNER)
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Remove Two' }))

    await waitFor(async () => expect(await shown()).toEqual(['1OneUnknown artist', '2ThreeUnknown artist']))
    expect(requests('DELETE').map(([url]) => url)).toEqual([`${PLAYLIST_URL}/songs/two`])
    expect(usePlayerStore.getState().currentTrack).toBeNull()
  })

  it('moves a song with the keyboard, and the next one before the playlist is read again', async () => {
    signInAs(OWNER)
    renderPage()
    await shown()
    stale = served

    await moveDown('One')
    await waitFor(() => expect(requests('POST')).toHaveLength(1))
    expect(await shown()).toEqual(['1TwoUnknown artist', '2OneUnknown artist', '3ThreeUnknown artist'])
    await waitFor(() => expect(screen.getByRole('button', { name: 'Remove One' })).toBeEnabled())

    await moveDown('One')
    await waitFor(() => expect(requests('POST')).toHaveLength(2))

    expect(requests('POST').map(([, options]) => JSON.parse(String(options.body)))).toEqual([
      { expectedRevision: REVISIONS[0], songIds: ['two', 'one', 'three'] },
      { expectedRevision: REVISIONS[1], songIds: ['two', 'three', 'one'] },
    ])
    expect(await shown()).toEqual(['1TwoUnknown artist', '2ThreeUnknown artist', '3OneUnknown artist'])
    expect(toast.error).not.toHaveBeenCalled()
  })

  it('stores a move made while the one before is being stored, without falling back to its order', async () => {
    signInAs(OWNER)
    renderPage()
    await shown()
    const serve = mockRequest.getMockImplementation()!
    const answers: (() => void)[] = []
    mockRequest.mockImplementation(async (url: string, options: RequestInit) => {
      if (options.method === 'POST') await new Promise<void>((resolve) => answers.push(resolve))

      return serve(url, options)
    })

    await moveDown('One')
    await waitFor(() => expect(answers).toHaveLength(1))
    await moveDown('One')
    const moved = ['1TwoUnknown artist', '2ThreeUnknown artist', '3OneUnknown artist']
    await waitFor(async () => expect(await shown()).toEqual(moved))
    expect(requests('POST')).toHaveLength(1)

    const reads = requests('GET').length
    answers[0]()
    await waitFor(() => expect(answers).toHaveLength(2))
    await waitFor(() => expect(requests('GET').length).toBeGreaterThan(reads))
    expect(served.songs?.map((song) => song.publicId)).toEqual(['two', 'one', 'three'])
    expect(await shown()).toEqual(moved)

    answers[1]()
    await waitFor(() => expect(served.songs?.map((song) => song.publicId)).toEqual(['two', 'three', 'one']))
    expect(await shown()).toEqual(moved)
    expect(toast.error).not.toHaveBeenCalled()
  })

  it('stores nothing when the song being dragged leaves the playlist', async () => {
    signInAs(OWNER)
    const client = renderPage()
    const handle = await screen.findByRole('button', { name: 'Move One' })
    const wait = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)))
    handle.focus()
    fireEvent.keyDown(handle, { key: ' ', code: 'Space' })
    await wait()
    fireEvent.keyDown(handle, { key: 'ArrowDown', code: 'ArrowDown' })
    await wait()
    served = { ...served, revision: 'r-other', songs: served.songs?.filter((song) => song.publicId !== 'one') }
    await act(() => client.invalidateQueries())
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Move One' })).not.toBeInTheDocument())
    fireEvent.keyDown(document, { key: ' ', code: 'Space' })
    await wait()

    expect(requests('POST')).toHaveLength(0)
    expect(await shown()).toHaveLength(2)
  })

  it('takes the server’s order back when the playlist changed meanwhile', async () => {
    signInAs(OWNER)
    renderPage()
    await shown()
    change(songs('Zero', 'One', 'Two', 'Three'))

    await moveDown('One')

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(
      'The playlist changed and was read again. Move the song once more.',
    ))
    await waitFor(async () => expect((await shown())[0]).toBe('1ZeroUnknown artist'))
  })

  it('says that a playlist has no songs', async () => {
    served = playlist({ songs: [] })
    signInAs(OWNER)
    renderPage()

    expect(await screen.findByText('This playlist has no songs yet.')).toBeInTheDocument()
  })
})
