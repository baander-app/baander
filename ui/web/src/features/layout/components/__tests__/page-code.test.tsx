import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { createMemoryRouter, Link, RouterProvider } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import '@/shared/i18n'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { PageLoadError } from '../PageLoadError'
import { PageLoading } from '../PageLoading'
import { PageCodeError } from '../../page-code-error'

afterEach(cleanup)

/** A router with a page whose code arrives through `load`, set up as the app's admin area is. */
function openAt(url: string, load: () => Promise<{ Component: () => React.ReactNode }>) {
  const router = createMemoryRouter([{
    hydrateFallbackElement: <PageLoading />,
    children: [
      { path: '/', element: <Link to="/admin">Admin</Link> },
      { errorElement: <PageLoadError />, children: [{ path: '/admin', lazy: load }] },
    ],
  }], { initialEntries: [url] })
  render(
    <ThemeProvider theme={resolveTheme('dark', 'violet')}>
      <RouterProvider router={router} />
    </ThemeProvider>,
  )
  return router
}

describe('a page that loads its own code', () => {
  it('shows that it is loading when the app starts there, then the page', async () => {
    let arrive: (page: { Component: () => React.ReactNode }) => void = vi.fn()
    openAt('/admin', () => new Promise(resolve => { arrive = resolve }))

    expect(screen.getByRole('main', { name: 'Loading…' })).toHaveAttribute('aria-busy', 'true')

    arrive({ Component: () => <h1>Overview</h1> })

    expect(await screen.findByRole('heading', { name: 'Overview' })).toBeInTheDocument()
  })

  it('offers a reload at the address asked for when the code is gone', async () => {
    const reload = vi.fn()
    vi.stubGlobal('location', { ...window.location, reload })
    const router = openAt('/', () => Promise.reject(new PageCodeError(new TypeError('Failed to fetch dynamically imported module'))))

    await userEvent.click(screen.getByRole('link', { name: 'Admin' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This page did not load')
    expect(router.state.location.pathname).toBe('/admin')
    await userEvent.click(screen.getByRole('button', { name: 'Reload page' }))
    expect(reload).toHaveBeenCalledOnce()
    vi.unstubAllGlobals()
  })

  it('names the error when the page itself fails', async () => {
    const report = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    openAt('/admin', async () => ({
      Component: () => {
        throw new Error('No sidebar')
      },
    }))

    expect(await screen.findByRole('alert')).toHaveTextContent('No sidebar')
    expect(screen.queryByText('This page did not load')).not.toBeInTheDocument()
    report.mockRestore()
  })
})
