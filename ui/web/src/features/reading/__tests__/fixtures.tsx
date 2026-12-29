import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render } from '@testing-library/react'
import { AxiosError, AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import type { ReactNode } from 'react'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import type { IssueDetail, IssueSummary, Publication, ReadingState } from '../api/types'

export const NOT_BEGUN: ReadingState = { page: null, readAt: null, updatedAt: null }
export const READ: ReadingState = { page: null, readAt: '2026-12-20T10:00:00Z', updatedAt: '2026-12-20T10:00:00Z' }

export function begun(page: number): ReadingState {
  return { page, readAt: null, updatedAt: '2026-12-20T10:00:00Z' }
}

export function anIssue(publicId: string, changes: Partial<IssueSummary> = {}): IssueSummary {
  return {
    publicId,
    publication: { publicId: 'harbour', title: 'Harbour Weekly' },
    designation: { date: null, week: null, number: null, year: null },
    pageCount: 64,
    coverUrl: null,
    state: 'readable',
    reading: NOT_BEGUN,
    libraryPublicId: 'newsstand',
    ...changes,
  }
}

export function anIssueOf(date: string, changes: Partial<IssueSummary> = {}): IssueSummary {
  return anIssue(date, {
    designation: { date, week: null, number: null, year: Number(date.slice(0, 4)) },
    ...changes,
  })
}

export function details(issue: IssueSummary, changes: Partial<IssueDetail> = {}): IssueDetail {
  return { ...issue, pageSizes: [], hasText: false, canDownload: false, ...changes }
}

export function aPublication(changes: Partial<Publication> = {}): Publication {
  return {
    publicId: 'harbour',
    title: 'Harbour Weekly',
    libraryPublicId: 'newsstand',
    issueCount: 2,
    unreadCount: 2,
    latestIssue: anIssueOf('2026-12-17'),
    ...changes,
  }
}

export function pageOf<T>(data: T[], meta: { current_page?: number; last_page?: number } = {}) {
  return { data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length, ...meta } }
}

/** The name an issue of `date` has in the locale of the test run. */
export function dayName(date: string): string {
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(date))
}

export function refusedWith(status: number, message: string): AxiosError {
  const config: InternalAxiosRequestConfig = { headers: new AxiosHeaders() }
  return new AxiosError(message, AxiosError.ERR_BAD_REQUEST, config, null, {
    status,
    statusText: '',
    headers: {},
    config,
    data: { error: { code: status, message } },
  })
}

interface PageUnderTest {
  path: string
  element: ReactNode
}

export function renderAt(address: string, pages: PageUnderTest[]) {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  const router = createMemoryRouter(pages, { initialEntries: [address] })
  render(
    <QueryClientProvider client={client}>
      <ThemeProvider theme={resolveTheme('dark', 'violet')}>
        <RouterProvider router={router} />
      </ThemeProvider>
    </QueryClientProvider>,
  )

  return { client, router }
}
