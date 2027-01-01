import { cleanup, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { LiveClientProvider, startLiveClient } from '../../../../../tests/live-updates/live-client'
import { refusedWith, renderAt } from '../../../../../tests/pages'
import { TestThemeProvider } from '../../../../../tests/TestThemeProvider'
import { MessageKinds } from '../MessageKinds'

const CATEGORIES = ['security', 'background_jobs', 'media_changes', 'admin_operations', 'party', 'podcasts']
const CHANNELS = ['in_app', 'email', 'push', 'webhook']

interface Choice {
  category: string
  channel: string
  enabled: boolean
}

/** What the server would offer a member with a confirmed address. */
function isOffered({ category, channel }: Omit<Choice, 'enabled'>): boolean {
  if (channel === 'webhook' || ['media_changes', 'admin_operations'].includes(category)) return false
  return category !== 'security' || channel !== 'in_app'
}

const server = vi.hoisted(() => ({
  choices: [] as Choice[],
  isOffered: (() => true) as (choice: Omit<Choice, 'enabled'>) => boolean,
  failure: null as Error | null,
  writes: [] as Choice[],
}))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(async (url: string, { method, body }: { method: string; body?: string }) => {
    expect(url).toBe('/api/notifications/preferences/')
    if (server.failure) throw server.failure
    if (method === 'GET') {
      return { data: server.choices.map(choice => ({ ...choice, updatedAt: null, isOffered: server.isOffered(choice) })) }
    }
    const { preferences: [written] } = JSON.parse(body!) as { preferences: [Choice] }
    server.writes.push(written)
    server.choices = server.choices.map(choice => (
      choice.category === written.category && choice.channel === written.channel ? { ...choice, ...written } : choice
    ))
    return { data: { updated: true } }
  }),
}))

beforeEach(() => {
  server.choices = CATEGORIES.flatMap(category => CHANNELS.map(channel => ({ category, channel, enabled: channel === 'in_app' })))
  server.isOffered = isOffered
  server.failure = null
  server.writes = []
})

afterEach(cleanup)

const show = () => renderAt('/', [{ path: '/', element: <MessageKinds /> }])
const names = (region: HTMLElement) => within(region).getAllByRole('switch').map(one => one.getAttribute('aria-labelledby')!
  .split(' ').map(id => document.getElementById(id)!.textContent).join(' '))

describe('the kinds of notifications', () => {
  it('have a switch for each offered channel, with the kind in its name', async () => {
    show()
    expect(screen.getByRole('status', { name: 'Loading the kinds of notifications…' })).toBeInTheDocument()
    const list = await screen.findByRole('list')

    expect(names(list)).toEqual([
      'New episodes In the app', 'New episodes Push', 'New episodes Email',
      'Invitations In the app', 'Invitations Push', 'Invitations Email',
      'Library scans In the app', 'Library scans Push', 'Library scans Email',
      'Security Push', 'Security Email',
    ])
    expect(screen.getByRole('switch', { name: 'New episodes In the app' })).toBeChecked()
    expect(screen.getByRole('switch', { name: 'New episodes Push' })).not.toBeChecked()
    expect(screen.getByRole('group', { name: 'Security' }))
      .toHaveAccessibleDescription('Changes to your password, passkeys and signed-in devices. They always appear in the app.')
  })

  it('leave out what the server does not offer, and a kind without any choice', async () => {
    server.isOffered = choice => isOffered(choice) && choice.channel === 'in_app'
    show()

    expect(names(await screen.findByRole('list'))).toEqual(['New episodes In the app', 'Invitations In the app', 'Library scans In the app'])
    expect(screen.queryByText('Security')).not.toBeInTheDocument()
  })

  it('change one choice alone, at once, and by keyboard', async () => {
    show()
    const email = await screen.findByRole('switch', { name: 'Invitations Email' })
    email.focus()
    await userEvent.keyboard(' ')

    expect(email).toBeChecked()
    await waitFor(() => expect(server.writes).toEqual([{ category: 'party', channel: 'email', enabled: true }]))
    await waitFor(() => expect(email).toBeChecked())
    expect(screen.getByRole('switch', { name: 'Invitations Push' })).not.toBeChecked()
  })

  it('keep the choice of two quick presses that came last', async () => {
    show()
    const push = await screen.findByRole('switch', { name: 'New episodes Push' })
    await userEvent.dblClick(push)

    await waitFor(() => expect(server.writes.map(({ enabled }) => enabled)).toEqual([true, false]))
    await waitFor(() => expect(push).not.toBeChecked())
  })

  it('go back and say it when the server refuses', async () => {
    show()
    const push = await screen.findByRole('switch', { name: 'Library scans Push' })
    server.failure = refusedWith(503, 'Not now')
    await userEvent.click(push)

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not change this choice. Try again.')
    expect(push).not.toBeChecked()

    server.failure = null
    await userEvent.click(push)
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
    expect(push).toBeChecked()
  })

  it('are read again when the settings open, with what the server offers by then', async () => {
    server.isOffered = choice => isOffered(choice) && choice.channel !== 'push'
    // With the live updates, which alone decide when a cached query is read again.
    const live = startLiveClient(['notifications'])
    const settings = (isOpen: boolean) => (
      <LiveClientProvider live={live}>
        <TestThemeProvider>{isOpen && <MessageKinds />}</TestThemeProvider>
      </LiveClientProvider>
    )
    const { rerender } = render(settings(true))
    await screen.findByRole('switch', { name: 'Security Email' })
    rerender(settings(false))
    server.isOffered = isOffered
    rerender(settings(true))

    expect(await screen.findByRole('switch', { name: 'Security Push' })).toBeInTheDocument()
    live.release()
  })

  it('can be read again after a failure', async () => {
    server.failure = refusedWith(503, 'Not now')
    show()
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load the kinds of notifications.')

    server.failure = null
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('switch', { name: 'Security Email' })).toBeInTheDocument()
  })

  it('follow a change from another tab', async () => {
    const live = startLiveClient(['notifications'])
    const { coordinator, release } = live
    render(<LiveClientProvider live={live}><TestThemeProvider><MessageKinds /></TestThemeProvider></LiveClientProvider>)
    const email = await screen.findByRole('switch', { name: 'New episodes Email' })
    // The own choices before it, a refused one among them, keep nothing from the live updates.
    await userEvent.click(screen.getByRole('switch', { name: 'Security Push' }))
    await waitFor(() => expect(server.writes).toHaveLength(1))
    server.failure = refusedWith(503, 'Not now')
    await userEvent.click(screen.getByRole('switch', { name: 'Security Email' }))
    await screen.findByRole('alert')
    server.failure = null
    expect(email).not.toBeChecked()

    server.choices = server.choices.map(choice => ({ ...choice, enabled: true }))
    coordinator.hint(['notifications'])
    await waitFor(() => expect(email).toBeChecked(), { timeout: 3_000 })
    release()
  })
})
