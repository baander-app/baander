import { screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import userEvent from '@testing-library/user-event'
import { render } from '../../../../../../tests/test-utils'
import type { JobDetail } from '../../../api/job-monitor-api'
import { JobDetailPanel } from '../JobDetailPanel'
import { jobTimeText } from '../job-time'
import { TimingChart } from '../TimingChart'

const { job } = vi.hoisted(() => ({
  job: {
    jobId: 'job-1',
    name: 'ScanLibraryCommand',
    queue: 'default',
    status: 'finished',
    progress: null,
    attempt: 1,
    retried: false,
    startedAt: '2026-12-27T12:00:00Z',
    finishedAt: '2026-12-27T12:00:06Z',
    createdAt: '2026-12-27T12:00:00Z',
    updatedAt: '2026-12-27T12:00:06Z',
    exceptionClass: null,
    duration: 6,
    cancellable: false,
  } satisfies JobDetail,
}))
vi.mock('../../../hooks/use-job-monitor', () => ({
  useJobDetail: () => ({ data: job, isPending: false, isError: false, isLoading: false }),
  useRetryJob: () => ({ mutate: vi.fn(), isPending: false }),
  useCancelJob: () => ({ mutate: vi.fn(), isPending: false }),
}))

describe('job times', () => {
  it.each([
    [0, '0ms'],
    [0.0004, '<1ms'],
    [0.25, '250ms'],
    [6, '6.0s'],
    [59.9, '59.9s'],
    [60, '1m 0s'],
    [125, '2m 5s'],
  ])('reads %s seconds as "%s"', (seconds, text) => {
    expect(jobTimeText(seconds)).toBe(text)
  })

  it('shows the seconds of the server as such in the chart', () => {
    render(<TimingChart executionTimes={[{ name: 'PrepareTimelinePreviewCommand', avg: 6, median: 0.5, p95: 125 }]} />)

    expect(screen.getByText('Average').parentElement).toHaveTextContent('6.0s')
    expect(screen.getByText('Median').parentElement).toHaveTextContent('500ms')
    expect(screen.getByText('P95').parentElement).toHaveTextContent('2m 5s')
  })

  it('shows them as such in the details of a job', () => {
    render(<JobDetailPanel jobId="job-1" onClose={vi.fn()} />)

    expect(screen.getByText('Duration').parentElement).toHaveTextContent('6.0s')
  })
})

describe('the details of a job', () => {
  it('stand at the right edge of the window, wherever the page is scrolled to', () => {
    render(<JobDetailPanel jobId="job-1" onClose={vi.fn()} />)

    const panel = screen.getByRole('dialog', { name: 'Scan library' })
    expect(panel).toHaveStyle({ position: 'fixed' })
    expect(panel).toHaveAttribute('data-side', 'right')
  })

  it('close with their own button', async () => {
    const onClose = vi.fn()
    render(<JobDetailPanel jobId="job-1" onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: 'Close' }))

    expect(onClose).toHaveBeenCalledOnce()
  })
})
