import { screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../../tests/test-utils'
import type { JobListItem } from '../../../api/job-monitor-api'
import { jobNameText } from '../job-name'
import { JobTableRow } from '../JobTableRow'

const job: JobListItem = {
  jobId: '0a1b2c3d-0000-7000-8000-000000000000', name: 'ScanLibraryCommand', queue: 'default', status: 'finished',
  progress: null, attempt: 1, retried: false, startedAt: '2026-12-27T12:00:00Z', finishedAt: '2026-12-27T12:00:05Z',
  createdAt: '2026-12-27T12:00:00Z', updatedAt: '2026-12-27T12:00:05Z', exceptionClass: null,
}

describe('job names', () => {
  it.each([
    ['ScanLibraryCommand', 'Scan library'],
    ['ExecuteScheduledOccurrenceCommand', 'Execute scheduled occurrence'],
    ['PurgeExpiredOAuthCodesCommand', 'Purge expired OAuth codes'],
    ['ReadDVDMenuMessage', 'Read DVD menu'],
    ['ScanTVShows', 'Scan TV shows'],
    ['Scan', 'Scan'],
    ['Command', 'Command'],
    ['(unknown)', '(unknown)'],
    ['', ''],
  ])('reads %s as "%s"', (className, text) => {
    expect(jobNameText(className)).toBe(text)
  })

  it('shows the words in the list and keeps the class name in the title', () => {
    render(<JobTableRow job={job} onClick={vi.fn()} />)
    expect(screen.getByText('Scan library')).toHaveAttribute('title', 'ScanLibraryCommand')
  })

  it('shows the start of the id for a job without a name', () => {
    render(<JobTableRow job={{ ...job, name: null }} onClick={vi.fn()} />)
    expect(screen.getByText('0a1b2c3d')).toBeInTheDocument()
  })
})
