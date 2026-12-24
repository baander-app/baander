import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { AdminDownloadResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { AdminDownloadsPage } from '../AdminDownloadsPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))

const request = vi.mocked(customInstance)

const QUEUED: AdminDownloadResource = {
  id: 'DownloadPublicId00001',
  userId: 'AlicePublicIdentity01',
  userName: 'Alice',
  video: 'VideoPublicIdentity01',
  title: 'The Long Night',
  device: 'DevicePublicIdentity1',
  state: 'queued',
  reason: 'slot',
  sizeBytes: 1_650_000_001,
  ageSeconds: 3660,
  createdAt: '2026-12-22T08:00:00+00:00',
}

const READY: AdminDownloadResource = {
  ...QUEUED,
  id: 'DownloadPublicId00002',
  title: 'A Ready Film',
  state: 'ready',
  reason: null,
  sizeBytes: 2 * 1024 ** 3,
}

const CANCELLED: AdminDownloadResource = {
  ...QUEUED,
  id: 'DownloadPublicId00003',
  title: 'A Cancelled Film',
  state: 'cancelled',
  reason: 'member',
  sizeBytes: 0,
}

let rows: AdminDownloadResource[]
let discardFailure: AxiosError | null
let pageSize: number
let pageFailure: AxiosError | null

function failure(message: string) {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 409', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 409, message } },
    status: 409,
    statusText: 'Conflict',
    headers: {},
    config,
  })
}

function serve() {
  request.mockImplementation(async (address: string, options: { method?: string }) => {
    const [url, query] = address.split('?')
    const method = options.method ?? 'GET'
    if (method === 'GET' && url === '/api/admin/downloads') {
      const cursor = new URLSearchParams(query).get('cursor')
      if (cursor && pageFailure) throw pageFailure
      const from = cursor ? rows.findIndex((row) => row.id === cursor) + 1 : 0
      const page = rows.slice(from, from + pageSize)

      return {
        data: page,
        meta: {
          nextCursor: from + pageSize < rows.length ? page.at(-1)?.id ?? null : null,
          storageInUseBytes: 2 * 1024 ** 3,
          storageLimitBytes: 10 * 1024 ** 3,
        },
      }
    }
    const discard = /^\/api\/admin\/downloads\/([^/]+)$/.exec(url)
    if (method === 'DELETE' && discard) {
      if (discardFailure) throw discardFailure
      const found = rows.find((row) => row.id === discard[1])
      if (!found) throw new Error('No such download')
      const updated = ['queued', 'preparing', 'paused'].includes(found.state)
        ? { ...found, state: 'cancelled' as const, reason: 'admin' as const }
        : { ...found, state: 'released' as const, reason: null }
      rows = rows.map((row) => (row.id === updated.id ? updated : row))

      return { data: updated }
    }

    throw new Error(`Unexpected ${method} ${url}`)
  })
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })

  return render(
    <QueryClientProvider client={client}>
      <AdminDownloadsPage />
    </QueryClientProvider>,
  )
}

describe('AdminDownloadsPage', () => {
  beforeEach(() => {
    rows = [QUEUED, READY, CANCELLED]
    discardFailure = null
    pageSize = 50
    pageFailure = null
    request.mockReset()
    serve()
  })

  afterEach(() => {
    cleanup()
  })

  it('lists every download with holder, title, device, state, reason, size and age, and the storage use', async () => {
    renderPage()

    expect((await screen.findAllByText('2.0 GB')).length).toBeGreaterThan(0)
    expect(screen.getAllByText('Download storage').length).toBeGreaterThan(0)
    expect(screen.getByText(/files already on devices stay there/i)).toBeInTheDocument()
    expect(screen.getByText('of 10.0 GB limit')).toBeInTheDocument()
    const table = screen.getByRole('table', { name: 'Member downloads' })
    const body = within(table).getAllByRole('row').slice(1)
    expect(body).toHaveLength(3)
    expect(body[0]).toHaveTextContent('Alice')
    expect(body[0]).toHaveTextContent('The Long Night')
    expect(body[0]).toHaveTextContent('DevicePublicIdentity1')
    expect(body[0]).toHaveTextContent('Queued')
    expect(body[0]).toHaveTextContent('Waiting for a slot')
    expect(body[0]).toHaveTextContent('1.5 GB')
    expect(body[0]).toHaveTextContent('1h 1m')
    expect(within(body[0]).getByRole('button', { name: 'Discard the download of The Long Night' })).toBeInTheDocument()
    expect(body[1]).toHaveTextContent('Ready')
    expect(body[1]).toHaveTextContent('2.0 GB')
    expect(within(body[1]).getByRole('button', { name: 'Discard the download of A Ready Film' })).toBeInTheDocument()
    expect(body[2]).toHaveTextContent('Cancelled')
    expect(body[2]).toHaveTextContent('Cancelled by member')
    expect(within(body[2]).queryByRole('button')).not.toBeInTheDocument()
  })

  it('adds the next page on request, and keeps the rows it has when that page fails', async () => {
    const user = userEvent.setup()
    const listed = () => within(screen.getByRole('table', { name: 'Member downloads' })).getAllByRole('row').slice(1)
    pageSize = 2
    pageFailure = failure('Busy')
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'Load more' }))
    expect(await screen.findByText('More downloads could not be loaded.')).toBeInTheDocument()
    expect(listed()).toHaveLength(2)

    pageFailure = null
    await user.click(screen.getByRole('button', { name: /retry|try again/i }))
    await waitFor(() => expect(listed()).toHaveLength(3))
    expect(listed()[2]).toHaveTextContent('A Cancelled Film')
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument()
    expect(screen.queryByText('More downloads could not be loaded.')).not.toBeInTheDocument()
  })

  it('discards a ready download after confirmation and refreshes the list and storage', async () => {
    const user = userEvent.setup()
    renderPage()

    const button = await screen.findByRole('button', { name: 'Discard the download of A Ready Film' })
    await user.click(button)
    let dialog = await screen.findByRole('dialog', { name: 'Discard this download?' })
    expect(within(dialog).getByText(/Files already on devices stay there/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(request.mock.calls.filter(([, options]) => options?.method === 'DELETE')).toHaveLength(0)

    await user.click(button)
    dialog = await screen.findByRole('dialog', { name: 'Discard this download?' })
    await user.click(within(dialog).getByRole('button', { name: 'Discard' }))

    await waitFor(() => expect(request.mock.calls.filter(([, options]) => options?.method === 'DELETE'))
      .toEqual([[expect.stringMatching(/\/api\/admin\/downloads\/DownloadPublicId00002$/), expect.objectContaining({ method: 'DELETE' })]]))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Discard the download of A Ready Film' }))
      .not.toBeInTheDocument())
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('keeps the discard dialog open with the server reason when the discard fails', async () => {
    const user = userEvent.setup()
    discardFailure = failure('The download is still in use.')
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'Discard the download of The Long Night' }))
    const dialog = await screen.findByRole('dialog', { name: 'Discard this download?' })
    await user.click(within(dialog).getByRole('button', { name: 'Discard' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The download is still in use.')
    expect(screen.getByRole('dialog', { name: 'Discard this download?' })).toBeInTheDocument()
  })
})
