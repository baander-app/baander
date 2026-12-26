import { cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { getServerStats, type ServerStats, type WorkerSnapshot } from '../../api/server-stats-api'
import {
  clearSpans,
  getCoroutineStats,
  getSpans,
  getWorkerStats,
  type CoroutineStats,
  type WorkerCoroutines,
  type WorkerStats,
} from '../../api/debug-api'
import { formatDateTime } from '../../components/users/format-date-time'
import { ServerDiagnosticsPage } from '../ServerDiagnosticsPage'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import { adminLiveDescriptors } from '@/features/admin/live-descriptors'
import type { LiveSnapshot } from '@/shared/live/recovery'

vi.mock('../../api/server-stats-api', () => ({ getServerStats: vi.fn() }))
vi.mock('../../api/debug-api', () => ({
  getCoroutineStats: vi.fn(),
  getWorkerStats: vi.fn(),
  getSpans: vi.fn(),
  clearSpans: vi.fn(),
}))

const mockServerStats = vi.mocked(getServerStats)
const mockCoroutineStats = vi.mocked(getCoroutineStats)
const mockWorkerStats = vi.mocked(getWorkerStats)
const mockSpans = vi.mocked(getSpans)
const mockClearSpans = vi.mocked(clearSpans)

function worker(workerId: number, pid: number): WorkerSnapshot {
  return {
    worker_id: workerId,
    memory: { usage: 40 + workerId, peak: 60 + workerId, real: 44 + workerId, real_peak: 64 + workerId },
    process: { pid, uid: 1000, gid: 1000, user: 'baander', uptime: 3_600 },
    swoole: { object_num: 12, resource_num: 3 },
    coroutines: { coroutine_num: 5 + workerId, coroutine_peak_num: 20 + workerId },
    pools: [{ id: 1, active: 1, free: 3, limit: 4 }],
  }
}

function workerCoroutines(workerId: number, activeCids: number[], channelCount: number): WorkerCoroutines {
  return {
    worker_id: workerId,
    coroutines: {
      event_num: 1,
      signal_listener_num: 0,
      aio_task_num: 0,
      aio_worker_num: 0,
      aio_queue_size: 0,
      c_stack_size: 2_097_152,
      coroutine_num: 70 + workerId,
      coroutine_peak_num: 90 + workerId,
      coroutine_last_cid: 1_000 + workerId,
    },
    active_cids: activeCids,
    channels: Array.from({ length: channelCount }, (_, index) => ({
      name: `channel-${index}`,
      consumer_num: 0,
      producer_num: 0,
      queue_num: 0,
      capacity: 1,
      closed: false,
    })),
  }
}

const SERVER_STATS: ServerStats = {
  workers: [worker(0, 4101), worker(1, 4102)],
  missing_workers: [],
  worker_errors: [],
  redis: {
    connected: true,
    ping: true,
    db_size: 4_242,
    connected_clients: 17,
    used_memory: 12.5,
    maxmemory: 256,
  },
  database: {
    connected: true,
    deadlocks: 0,
    transactions: 10_500_000,
    stats_reset: '2026-12-20T14:03:00+00:00',
  },
}

const COROUTINE_STATS: CoroutineStats = {
  workers: [
    workerCoroutines(0, [1, 2, 3], 2),
    workerCoroutines(1, [4], 0),
  ],
  missing_workers: [],
  worker_errors: [],
}

const WORKER_STATS: WorkerStats = {
  http_workers: {
    total: 2,
    idle: 1,
    active: 1,
    request_count: 500,
    dispatch_count: 500,
    concurrency: 3,
    connection_num: 4,
    max_connection: 1_024,
    coroutine_num: 8,
    coroutine_peak: 30,
    start_time: 1_790_000_000,
    total_recv_bytes: 1_000,
    total_send_bytes: 2_000,
  },
  user_workers: { total: 1 },
}

let queryClient: QueryClient

function mount() {
  queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter><ServerDiagnosticsPage /></MemoryRouter>
    </QueryClientProvider>,
  )
}

function bodyRows(table: HTMLElement) {
  return within(table).getAllByRole('row').slice(1)
}

function cellTexts(row: HTMLElement) {
  return within(row).getAllByRole('cell').map((cell) => cell.textContent)
}

function region(name: string) {
  return screen.getByRole('region', { name })
}

function rowValue(card: HTMLElement, label: string) {
  return within(card).getByText(label).nextElementSibling?.textContent
}

describe('ServerDiagnosticsPage', () => {
  it('waits for initial diagnostic admission without showing a failed read', async () => {
    const client = new OwnedQueryClient()
    queryClient = client
    const snapshot: LiveSnapshot = {
      status: 'current', authorityReady: true, families: ['admin-runtime'],
      authorizationFingerprint: 'a'.repeat(16), health: { state: 'current', oldestPendingAgeMs: null },
    }
    const coordinator = new LiveQueryCoordinator(client, {
      getSnapshot: () => snapshot, subscribe: () => () => {}, subscribeEvents: () => () => {},
      completeRecovery: () => {}, resourceReadFailed: () => {},
    }, adminLiveDescriptors)
    client.setCoordinator(coordinator)
    const stop = coordinator.start()
    const release = coordinator.beginMutation(['admin-runtime'])
    render(<QueryClientProvider client={client}><MemoryRouter><ServerDiagnosticsPage /></MemoryRouter></QueryClientProvider>)
    try {
      expect(screen.queryByText('Failed to load server diagnostics.')).toBeNull()
      expect(mockServerStats).not.toHaveBeenCalled()
      release()
      await screen.findByRole('table', { name: 'HTTP workers' })
    } finally { release(); stop(); client.dispose() }
  })

  beforeEach(() => {
    mockServerStats.mockReset()
    mockCoroutineStats.mockReset()
    mockWorkerStats.mockReset()
    mockSpans.mockReset()
    mockClearSpans.mockReset()

    mockServerStats.mockResolvedValue(SERVER_STATS)
    mockCoroutineStats.mockResolvedValue(COROUTINE_STATS)
    mockWorkerStats.mockResolvedValue(WORKER_STATS)
    mockSpans.mockResolvedValue([])
    mockClearSpans.mockResolvedValue(undefined)
  })

  afterEach(() => {
    cleanup()
    queryClient?.clear()
  })

  it('shows one row per worker with its ID and PID, plus the shared Redis figures', async () => {
    mount()

    const workers = await screen.findByRole('table', { name: 'HTTP workers' })
    const rows = bodyRows(workers)
    expect(rows).toHaveLength(2)
    expect(cellTexts(rows[0])).toEqual(['0', '4101', '1h 0m', '40 / 60 MB', '44 / 64 MB', '5 / 20'])
    expect(cellTexts(rows[1])).toEqual(['1', '4102', '1h 0m', '41 / 61 MB', '45 / 65 MB', '6 / 21'])

    expect(within(region('Redis')).getByText('4242')).toBeInTheDocument()
    expect(within(region('Redis')).getByText('17')).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Server-sent events' })).not.toBeInTheDocument()
    expect(screen.queryByText(/did not answer/)).not.toBeInTheDocument()
  })

  it('shows zero deadlocks as zero, with the transactions and since when both count', async () => {
    mount()

    const database = await screen.findByRole('region', { name: 'Database' })
    expect(rowValue(database, 'Deadlocks')).toBe('0')
    expect(rowValue(database, 'Transactions')).toBe('10,500,000')
    expect(rowValue(database, 'Counting since')).toBe(formatDateTime('2026-12-20T14:03:00+00:00', 'en'))
  })

  it('says when the database has recorded no reset of its counters', async () => {
    mockServerStats.mockResolvedValue({
      ...SERVER_STATS,
      database: { connected: true, deadlocks: 2, transactions: 40, stats_reset: null },
    })

    mount()

    const database = await screen.findByRole('region', { name: 'Database' })
    expect(rowValue(database, 'Deadlocks')).toBe('2')
    expect(rowValue(database, 'Counting since')).toBe('No reset recorded')
  })

  it('shows the error of a database that does not answer beside the other figures', async () => {
    mockServerStats.mockResolvedValue({
      ...SERVER_STATS,
      database: { connected: false, error: 'connection refused' },
    })

    mount()

    const database = await screen.findByRole('region', { name: 'Database' })
    expect(rowValue(database, 'Status')).toBe('Disconnected')
    expect(rowValue(database, 'Error')).toBe('connection refused')
    expect(within(database).queryByText('Deadlocks')).not.toBeInTheDocument()
    expect(within(region('Redis')).getByText('4242')).toBeInTheDocument()
  })

  it('names each worker that did not answer and each worker error', async () => {
    mockServerStats.mockResolvedValue({
      ...SERVER_STATS,
      workers: [worker(0, 4101)],
      missing_workers: [2],
      worker_errors: [{ worker_id: 3, error: 'Channel closed' }],
    })

    mount()

    const notice = await screen.findByRole('region', { name: 'Worker statistics incomplete' })
    expect(within(notice).getByText('Worker 2 did not answer in time.')).toBeInTheDocument()
    expect(within(notice).getByText('Worker 3 failed: Channel closed')).toBeInTheDocument()
  })

  it('names a worker missing from the coroutine snapshot', async () => {
    mockCoroutineStats.mockResolvedValue({
      ...COROUTINE_STATS,
      missing_workers: [1],
    })

    mount()

    const notice = await screen.findByRole('region', { name: 'Coroutine statistics incomplete' })
    expect(within(notice).getByText('Worker 1 did not answer in time.')).toBeInTheDocument()
  })

  it('shows one coroutine row per worker', async () => {
    mount()

    const table = await screen.findByRole('table', { name: 'Coroutines per worker' })
    const rows = bodyRows(table)
    expect(rows).toHaveLength(2)
    expect(cellTexts(rows[0])).toEqual(['0', '70', '90', '3', '2'])
    expect(cellTexts(rows[1])).toEqual(['1', '71', '91', '1', '0'])
  })

  it('shows the server-wide worker pools', async () => {
    mount()

    const pools = await screen.findByRole('region', { name: 'Worker pools' })
    expect(await within(pools).findByText('HTTP total')).toBeInTheDocument()
    expect(within(pools).getByText('2')).toBeInTheDocument()
    expect(within(pools).queryByText('Task total')).not.toBeInTheDocument()
    expect(within(pools).queryByText('Transcode pool')).not.toBeInTheDocument()
  })

  it('links to the dedicated spans page without collecting spans', async () => {
    mount()

    const link = await screen.findByRole('link', { name: 'Open spans' })
    expect(link).toHaveAttribute('href', '/admin/spans')
    expect(screen.queryByRole('region', { name: 'Recent spans' })).not.toBeInTheDocument()
    expect(mockSpans).not.toHaveBeenCalled()
    expect(mockClearSpans).not.toHaveBeenCalled()
  })

  it('shows an error with a retry button when the server stats fail', async () => {
    mockServerStats.mockRejectedValueOnce(new Error('boom'))

    mount()

    expect(await screen.findByText('Failed to load server diagnostics.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('table', { name: 'HTTP workers' })).toBeInTheDocument()
  })
})
