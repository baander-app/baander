import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { albumDuplicatesApi, type DuplicateGroup } from '../../api/album-duplicates-api'
import { AlbumDuplicatesPage } from '../AlbumDuplicatesPage'

vi.mock('../../api/album-duplicates-api', () => ({
  albumDuplicatesApi: { getDuplicates: vi.fn(), getAlbumDuplicates: vi.fn() },
}))
vi.mock('@/features/library/hooks/use-libraries', () => {
  const libraries = [{ publicId: 'jazz', name: 'Jazz' }, { publicId: 'rock', name: 'Rock' }]
  return { useLibraries: () => ({ data: libraries, isPending: false }) }
})
vi.mock('../../components/media/DuplicateGroupCard', () => ({
  DuplicateGroupCard: ({ group }: { group: DuplicateGroup }) => <article>{group.albums[0].title}</article>,
}))

function groupOf(title: string): DuplicateGroup {
  const album = { publicId: title, title, lockedFields: [], createdAt: '2026-10-01T00:00:00+00:00' }
  return { albumIds: [title], confidence: 1, albumCount: 2, albums: [album] }
}

function Address() {
  const { pathname, search } = useLocation()
  return <output>{pathname}{search}</output>
}

function renderAt(address: string) {
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={[address]}>
        <AlbumDuplicatesPage />
        <Address />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('AlbumDuplicatesPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(albumDuplicatesApi.getDuplicates).mockResolvedValue([groupOf('Kind of Blue')])
    vi.mocked(albumDuplicatesApi.getAlbumDuplicates).mockResolvedValue([groupOf('Blue Train')])
  })

  it('shows the groups of the first library', async () => {
    renderAt('/admin/library?tab=duplicates')

    expect(await screen.findByText('Kind of Blue')).toBeInTheDocument()
    expect(albumDuplicatesApi.getDuplicates).toHaveBeenCalledWith('jazz', expect.anything())
    expect(albumDuplicatesApi.getAlbumDuplicates).not.toHaveBeenCalled()
  })

  it('shows only the groups of the album in the address, until all are asked for', async () => {
    renderAt('/admin/library?tab=duplicates&album=blue-train')

    expect(await screen.findByText('Blue Train')).toBeInTheDocument()
    expect(albumDuplicatesApi.getAlbumDuplicates).toHaveBeenCalledWith('blue-train', expect.anything())
    expect(albumDuplicatesApi.getDuplicates).not.toHaveBeenCalled()
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Show all duplicates' }))

    expect(await screen.findByText('Kind of Blue')).toBeInTheDocument()
    expect(screen.queryByText('Blue Train')).not.toBeInTheDocument()
    await waitFor(() => expect(screen.getByText('/admin/library?tab=duplicates')).toBeInTheDocument())
  })
})
