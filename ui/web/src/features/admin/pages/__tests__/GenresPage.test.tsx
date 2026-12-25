import { cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import type { Genre } from '../../api/genre-admin-api'
import { GenresPage } from '../GenresPage'

const { genres, remove } = vi.hoisted(() => ({ genres: { current: [] as unknown[] }, remove: vi.fn() }))
vi.mock('../../hooks/use-genre-admin', () => ({
  useGenres: () => ({ data: genres.current, isPending: false }),
  useCreateGenre: () => ({ mutate: vi.fn() }),
  useUpdateGenre: () => ({ mutate: vi.fn() }),
  useDeleteGenre: () => ({ mutate: remove }),
}))

const ROCK: Genre = { publicId: 'rock', name: 'Rock', slug: 'rock', parentId: null, mbid: null }
const SURF: Genre = { publicId: 'surf', name: 'Surf', slug: 'surf', parentId: 'rock', mbid: null }

describe('GenresPage tree', () => {
  beforeEach(() => {
    genres.current = [ROCK, SURF]
    remove.mockReset()
  })
  afterEach(cleanup)

  const openTree = async () => {
    render(<GenresPage />)
    await userEvent.click(screen.getByRole('button', { name: 'Tree' }))
  }

  it('folds the genres under a genre', async () => {
    await openTree()
    const fold = screen.getByRole('button', { name: 'Genres under Rock', expanded: true })
    expect(screen.getByText('Surf')).toBeInTheDocument()

    await userEvent.click(fold)

    expect(fold).toHaveAttribute('aria-expanded', 'false')
    expect(screen.queryByText('Surf')).toBeNull()
  })

  it('opens the editor on the genre whose Edit was pressed', async () => {
    await openTree()

    await userEvent.click(screen.getByRole('button', { name: 'Edit Surf' }))

    expect(within(screen.getByRole('dialog', { name: 'Edit Genre' })).getAllByRole('textbox')[0]).toHaveValue('Surf')
  })

  it('asks before it deletes a genre', async () => {
    await openTree()

    await userEvent.click(screen.getByRole('button', { name: 'Delete Rock' }))
    const question = screen.getByRole('dialog', { name: 'Delete Genre' })
    expect(question).toHaveTextContent('Delete Rock?')
    expect(remove).not.toHaveBeenCalled()

    await userEvent.click(within(question).getByRole('button', { name: 'Delete' }))
    expect(remove).toHaveBeenCalledExactlyOnceWith('rock', expect.any(Object))
  })
})
