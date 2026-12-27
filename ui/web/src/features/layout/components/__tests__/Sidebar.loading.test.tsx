import { act, cleanup, render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { ALL_SCHEMAS } from '../../schemas'
import { useSidebarStore } from '../../stores/sidebar-store'
import { Sidebar } from '../Sidebar'

vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get: vi.fn() } }))
vi.mock('../../hooks/use-recent-items', () => ({ useRecentItems: () => ({ items: [], isLoading: false }) }))
vi.mock('@/features/notification/components/NotificationPopout', () => ({ NotificationPopout: () => null }))

/** Renders the sidebar while the read of the member's sections is under way, and settles that read on demand. */
function renderSidebar() {
  let answer!: (schema: unknown) => void
  let fail!: (reason: Error) => void
  vi.mocked(AXIOS_INSTANCE.get).mockReturnValue(new Promise((resolve, reject) => {
    answer = (schema) => resolve({ data: { data: schema } })
    fail = reject
  }))
  render(
    <QueryClientProvider client={new QueryClient()}>
      <ThemeProvider theme={resolveTheme('dark', 'violet')}>
        <MemoryRouter><Sidebar /></MemoryRouter>
      </ThemeProvider>
    </QueryClientProvider>,
  )
  return { answer, fail }
}

beforeEach(() => useSidebarStore.getState().resetForPrincipal())
afterEach(cleanup)

describe('a sidebar that is being read', () => {
  it('never shows an entry that the member took away', async () => {
    const { answer } = renderSidebar()
    expect(screen.getByRole('status', { name: 'Loading the sidebar' })).toBeInTheDocument()
    expect(screen.queryByText('Party rooms')).toBeNull()
    expect(screen.getByRole('link', { name: 'Settings' })).toBeInTheDocument()

    const { sections } = ALL_SCHEMAS.music
    await act(async () => answer({
      mediaType: 'music',
      sections: [...sections.slice(0, -1), { ...sections[sections.length - 1], items: [] }],
    }))

    expect(screen.getByText('Quick Jump')).toBeInTheDocument()
    expect(screen.queryByText('Party rooms')).toBeNull()
    expect(screen.queryByRole('status', { name: 'Loading the sidebar' })).toBeNull()
  })

  it('falls back to the default entries when the read fails', async () => {
    const { fail } = renderSidebar()

    await act(async () => fail(new Error('Offline')))

    expect(screen.getByRole('link', { name: 'Party rooms' })).toBeInTheDocument()
  })
})
