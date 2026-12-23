import type { ReactNode } from 'react'
import { renderHook, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { expect, it, vi } from 'vitest'
import { getStatusOverview } from '../../api/job-monitor-api'
import { useDashboardSummary } from '../use-dashboard-summary'

vi.mock('../../api/job-monitor-api', () => ({ getStatusOverview: vi.fn() }))
vi.mock('../../api/server-stats-api', () => ({ getServerStats: vi.fn(() => Promise.resolve(null)) }))

it('counts the queued jobs as pending', async () => {
  vi.mocked(getStatusOverview).mockResolvedValue({
    counts: { queued: 3, running: 1, finished: 6 },
  } as unknown as Awaited<ReturnType<typeof getStatusOverview>>)
  const client = new QueryClient()
  const { result } = renderHook(() => useDashboardSummary(), {
    wrapper: ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
  })

  await waitFor(() => expect(result.current.summary.totalJobs).toBe(10))
  expect(result.current.summary.pendingJobs).toBe(3)
})
