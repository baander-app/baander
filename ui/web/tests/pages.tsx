import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render } from '@testing-library/react'
import { AxiosError, AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import type { ReactNode } from 'react'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { TestThemeProvider } from './TestThemeProvider'

/** A page of a list, as the server answers it. */
export function pageOf<T>(data: T[], meta: { current_page?: number; last_page?: number } = {}) {
  return { data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length, ...meta } }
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

/** Renders the page at `address` with a router and a query client that asks once. */
export function renderAt(address: string, pages: PageUnderTest[]) {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  const router = createMemoryRouter(pages, { initialEntries: [address] })
  render(
    <QueryClientProvider client={client}>
      <TestThemeProvider>
        <RouterProvider router={router} />
      </TestThemeProvider>
    </QueryClientProvider>,
  )

  return { client, router }
}
