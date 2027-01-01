import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import type { Library } from '../../api/library-api'
import { CreateLibraryDialog, DeleteLibraryDialog, ScanLibraryDialog } from '../LibraryDialogs'

vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { post: vi.fn() } }))

const FROM_FOLDER = 'From a folder on the server'
const FROM_FEEDS = 'Bånder gets them from their feeds'

const kept: Library = {
  publicId: 'shelf',
  name: 'Family podcasts',
  slug: 'family-podcasts',
  path: '/app/storage/podcasts/shelf',
  type: 'podcast',
  kept: true,
  sortOrder: 0,
  lastScan: null,
  scanStatus: null,
  createdAt: '2026-12-30T08:00:00Z',
  updatedAt: '2026-12-30T08:00:00Z',
}

beforeAll(() => {
  // Radix selects use pointer capture and scrolling, which jsdom lacks.
  Element.prototype.hasPointerCapture = () => false
  Element.prototype.releasePointerCapture = () => undefined
  Element.prototype.scrollIntoView = () => undefined
})

beforeEach(() => {
  vi.mocked(AXIOS_INSTANCE.post).mockResolvedValue({
    data: { data: { valid: true, error: null, resolvedPath: '/mnt/media/podcasts', exists: true, readable: true } },
  })
})

afterEach(cleanup)

describe('creating a library', () => {
  function open() {
    const onSubmit = vi.fn()
    render(<CreateLibraryDialog open onClose={vi.fn()} onSubmit={onSubmit} isPending={false} />)

    return { user: userEvent.setup(), onSubmit }
  }

  async function choose(user: ReturnType<typeof userEvent.setup>, type: string) {
    await user.click(screen.getByRole('combobox', { name: 'Type' }))
    await user.click(await screen.findByRole('option', { name: type }))
  }

  const create = () => screen.getByRole('button', { name: 'Create' })

  it('needs no folder for podcasts that the server gets from their feeds', async () => {
    const { user, onSubmit } = open()
    await user.type(screen.getByRole('textbox', { name: 'Name' }), 'Family podcasts')
    await choose(user, 'Podcast')
    expect(screen.getByRole('radio', { name: FROM_FOLDER })).toBeChecked()
    expect(create()).toBeDisabled()

    await user.click(screen.getByRole('radio', { name: FROM_FEEDS }))
    expect(screen.queryByRole('textbox', { name: 'Path' })).toBeNull()
    await user.click(create())
    expect(onSubmit).toHaveBeenCalledExactlyOnceWith({ name: 'Family podcasts', type: 'podcast', kept: true, slug: undefined })
  })

  it('still needs one for podcasts from a folder and for every other type', async () => {
    const { user, onSubmit } = open()
    expect(screen.queryByRole('radio')).toBeNull()
    await user.type(screen.getByRole('textbox', { name: 'Name' }), 'Library')
    await choose(user, 'Podcast')
    await user.click(screen.getByRole('radio', { name: FROM_FEEDS }))
    await choose(user, 'Audiobook')
    expect(screen.queryByRole('radio')).toBeNull()
    expect(create()).toBeDisabled()

    await user.type(screen.getByRole('textbox', { name: 'Path' }), '/mnt/media')
    await waitFor(() => expect(create()).toBeEnabled())
    await user.click(create())
    expect(onSubmit).toHaveBeenCalledExactlyOnceWith({ name: 'Library', type: 'audiobook', path: '/mnt/media', slug: undefined })
  })
})

describe('a library that the server keeps', () => {
  it('is scanned for new episodes, without a choice to read all files again', async () => {
    const onConfirm = vi.fn()
    render(<ScanLibraryDialog library={kept} onClose={vi.fn()} onConfirm={onConfirm} isPending={false} />)
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/Bånder looks for new episodes of all its podcasts\.$/)
    expect(screen.queryByRole('checkbox')).toBeNull()

    await userEvent.setup().click(screen.getByRole('button', { name: 'Start Scan' }))
    expect(onConfirm).toHaveBeenCalledExactlyOnceWith(false)
  })

  it('says before it is deleted that its files and places go too', () => {
    render(<DeleteLibraryDialog library={kept} onClose={vi.fn()} onConfirm={vi.fn()} isPending={false} />)

    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(
      "Are you sure you want to delete Family podcasts? Its podcasts go with their episodes, their files and everybody's places in them. This action cannot be undone.",
    )
  })
})
