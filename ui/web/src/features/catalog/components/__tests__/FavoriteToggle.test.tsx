import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ContextMenu, ContextMenuContent, ContextMenuTrigger } from '@/shared/components/ui/context-menu'
import { FavoriteToggle } from '../FavoriteToggle'
import { FavoriteMenuItem } from '../menus/FavoriteMenuItem'

const love = vi.hoisted(() => ({ getAlbumLoveState: vi.fn(), setAlbumLove: vi.fn(), deleteAlbumLove: vi.fn() }))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  ...love,
}))
vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))

const ALBUM = 'albumLowTide000000001'

function renderToggle() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <FavoriteToggle kind="album" publicId={ALBUM} />
      <ContextMenu>
        <ContextMenuTrigger>Album card</ContextMenuTrigger>
        <ContextMenuContent>
          <FavoriteMenuItem kind="album" publicId={ALBUM} />
        </ContextMenuContent>
      </ContextMenu>
    </QueryClientProvider>,
  )
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>(settle => {
    resolve = settle
  })
  return { promise, resolve }
}

describe('FavoriteToggle', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads the state on render and stays disabled, without a pressed state, until it loads', async () => {
    const state = deferred<{ data: Record<string, boolean> }>()
    love.getAlbumLoveState.mockReturnValue(state.promise)
    renderToggle()

    const toggle = screen.getByRole('button', { name: 'Favorite' })
    expect(toggle).toBeDisabled()
    expect(toggle).not.toHaveAttribute('aria-pressed')
    expect(love.getAlbumLoveState).toHaveBeenCalledWith({ albumIds: ALBUM }, expect.anything())

    state.resolve({ data: { [ALBUM]: true } })

    await waitFor(() => expect(toggle).toHaveAttribute('aria-pressed', 'true'))
    expect(toggle).toBeEnabled()
  })

  it('removes the album from Favorites when pressed', async () => {
    love.getAlbumLoveState.mockResolvedValue({ data: { [ALBUM]: true } })
    love.deleteAlbumLove.mockImplementation(async () => {
      love.getAlbumLoveState.mockResolvedValue({ data: { [ALBUM]: false } })
    })
    const user = userEvent.setup()
    renderToggle()
    const toggle = screen.getByRole('button', { name: 'Favorite' })
    await waitFor(() => expect(toggle).toHaveAttribute('aria-pressed', 'true'))

    await user.click(toggle)

    expect(love.deleteAlbumLove).toHaveBeenCalledWith(ALBUM)
    await waitFor(() => expect(toggle).toHaveAttribute('aria-pressed', 'false'))
  })

  it('stays disabled when the state cannot be read', async () => {
    love.getAlbumLoveState.mockRejectedValue(new Error('Request failed with status code 500'))
    renderToggle()

    await waitFor(() => expect(love.getAlbumLoveState).toHaveBeenCalled())
    const toggle = screen.getByRole('button', { name: 'Favorite' })
    await waitFor(() => expect(toggle).toBeDisabled())
    expect(toggle).not.toHaveAttribute('aria-pressed')
  })

  it('follows a change made from the album menu', async () => {
    love.getAlbumLoveState.mockResolvedValue({ data: { [ALBUM]: false } })
    love.setAlbumLove.mockImplementation(async () => {
      love.getAlbumLoveState.mockResolvedValue({ data: { [ALBUM]: true } })
    })
    const user = userEvent.setup()
    renderToggle()
    const toggle = screen.getByRole('button', { name: 'Favorite' })
    await waitFor(() => expect(toggle).toHaveAttribute('aria-pressed', 'false'))

    await user.pointer({ keys: '[MouseRight]', target: screen.getByText('Album card') })
    await user.click(screen.getByRole('menuitem', { name: 'Add to Favorites' }))

    await waitFor(() => expect(toggle).toHaveAttribute('aria-pressed', 'true'))
    expect(love.setAlbumLove).toHaveBeenCalledWith(ALBUM)
  })
})
