import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { GenresPage } from '../GenresPage'
import { HomePage } from '../HomePage'

/** Answers every read with an empty list, or fails it. */
const server = vi.hoisted(() => ({
  fails: true,
  read: async () => {
    if (server.fails) throw new Error('Network Error')
    return { data: [], meta: { total: 0, page: 1, limit: 100, totalPages: 0, nextCursor: null } }
  },
}))

vi.mock('@/shared/api-client/axios-instance', async (importOriginal) => ({
  ...await importOriginal<typeof import('@/shared/api-client/axios-instance')>(),
  customInstance: () => server.read(),
  AXIOS_INSTANCE: { get: async () => ({ data: await server.read() }) },
}))

describe.each([
  { page: 'Home', Page: HomePage, error: 'Failed to load your library', empty: 'Your library is empty' },
  { page: 'Genres', Page: GenresPage, error: 'Failed to load genres', empty: 'No genres found' },
])('$page', ({ Page, error, empty }) => {
  beforeEach(() => {
    server.fails = true
  })

  it('says that loading failed instead of calling the library empty, and loads again on request', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={client}><MemoryRouter><Page /></MemoryRouter></QueryClientProvider>)

    expect(await screen.findByRole('alert')).toHaveTextContent(error)
    expect(screen.queryByText(empty)).toBeNull()

    server.fails = false
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByText(empty)).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })
})
