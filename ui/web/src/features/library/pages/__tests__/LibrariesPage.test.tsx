import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { toast } from 'sonner'
import { expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import type { Library } from '../../api/library-api'
import { LibrariesPage } from '../LibrariesPage'

const library: Library = {
  publicId: 'films',
  name: 'Danske film',
  slug: 'danske-film',
  path: '/media/film',
  type: 'movie',
  kept: false,
  sortOrder: 0,
  lastScan: null,
  scanStatus: null,
  createdAt: '2026-12-30T08:00:00Z',
  updatedAt: '2026-12-30T08:00:00Z',
}

const remove = vi.hoisted(() => vi.fn())

vi.mock('sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('react-router-dom', () => ({ useNavigate: () => vi.fn() }))
vi.mock('../../hooks/use-libraries', () => ({ useLibraries: () => ({ data: [library], isPending: false, error: null, refetch: vi.fn() }) }))
vi.mock('../../hooks/use-library', () => ({ useLibrary: () => ({ data: undefined, error: null }) }))
vi.mock('../../hooks/use-scan-polling', () => {
  const polling = { scanningIds: new Set<string>(), startPolling: vi.fn(), stopPolling: vi.fn() }

  return { useScanPolling: () => polling }
})
vi.mock('../../hooks/use-library-mutations', () => {
  const idle = () => ({ mutate: vi.fn(), isPending: false })

  return {
    useCreateLibrary: idle,
    useUpdateLibrary: idle,
    useScanLibrary: idle,
    useScanAllLibraries: idle,
    useDeleteLibrary: () => ({ mutate: remove, isPending: false }),
  }
})
vi.mock('../../components/LibraryCard', () => ({
  LibraryCard: (card: { library: Library; onDelete: (library: Library) => void }) => (
    <button onClick={() => card.onDelete(card.library)}>Delete the library</button>
  ),
}))

it('says what the server says about a library that is not deleted yet', async () => {
  const message = '"Danske film" is not deleted yet, because it was in use all the time. Some of its titles may be gone already. Delete it again to go on.'
  const config = { headers: new AxiosHeaders() }
  const refusal = new AxiosError('409', undefined, config, undefined, {
    status: 409, statusText: 'Conflict', headers: {}, config, data: { error: { message, code: 409, details: { reason: 'deletion_interrupted' } } },
  })
  remove.mockImplementation((_id: string, { onError }: { onError: (error: unknown) => void }) => onError(refusal))
  const user = userEvent.setup()
  render(<LibrariesPage />)

  await user.click(screen.getByRole('button', { name: 'Delete the library' }))
  await user.click(screen.getByRole('button', { name: 'Delete' }))

  expect(toast.error).toHaveBeenCalledWith('Failed to delete library', { description: message })
})
