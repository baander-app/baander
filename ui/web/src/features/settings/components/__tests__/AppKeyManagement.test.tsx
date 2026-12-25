import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import userEvent from '@testing-library/user-event'
import { AxiosError, type InternalAxiosRequestConfig } from 'axios'
import MockAdapter from 'axios-mock-adapter'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { AppKeyResource } from '@/shared/api-client/gen/endpoints'
import { advanceAuthorization, synchronizeOwnership } from '@/shared/live/ownership'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { render } from '../../../../../tests/test-utils'
import { AppKeyManagement } from '../AppKeyManagement'

vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))

const KEYS = '/api/user/app-keys'
const SECRET = 'x7k2m-9qwer-4tyh8-z3cvb-n5p6d'
const PHONE: AppKeyResource = { publicId: 'key-phone', name: 'Phone', createdAt: '2026-12-01T09:00:00Z', lastUsedAt: new Date().toISOString() }
const CAR: AppKeyResource = { publicId: 'key-car', name: 'ゆうきの車', createdAt: '2026-12-02T09:00:00Z', lastUsedAt: null }

describe('AppKeyManagement', () => {
  let mock: MockAdapter
  let client: QueryClient
  let keys: AppKeyResource[]

  beforeEach(() => {
    keys = [CAR, PHONE]
    mock = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
    mock.onGet(KEYS).reply(() => [200, { data: keys }])
    mock.onGet('/api/auth/passkey').reply(200, { data: [] })
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    synchronizeOwnership('usr_member')
    useAuthStore.setState({
      isAuthenticated: true,
      user: { publicId: 'usr_member', name: 'Member', email: 'member@baander.app', roles: ['ROLE_USER'], hasPassword: true },
    })
  })

  afterEach(() => {
    cleanup()
    client.clear()
    mock.restore()
    useAuthStore.setState({ user: null, isAuthenticated: false })
  })

  function show(queries = client) {
    render(<QueryClientProvider client={queries}><AppKeyManagement /></QueryClientProvider>)

    return userEvent.setup()
  }

  /** Answers a request for a key as the server does, which then also lists it. */
  function makesKeys(after: Promise<void> = Promise.resolve()) {
    mock.onPost(KEYS).reply(async (request) => {
      await after
      const { name } = JSON.parse(request.data as string) as { name: string }
      const made = { publicId: 'key-new', name, createdAt: '2026-12-25T09:00:00Z' }
      keys = [{ ...made, lastUsedAt: null }, ...keys]

      return [201, { data: { ...made, key: SECRET } }]
    })
  }

  /** Refuses a request for a key. The adapter's own errors are of another copy of the AxiosError class. */
  function refusesKeys(status: number, message: string, details: Record<string, unknown>) {
    mock.onPost(KEYS).reply(config => Promise.reject(new AxiosError(message, 'ERR_BAD_REQUEST', undefined, undefined, {
      data: { error: { code: status, message, details } },
      status,
      statusText: '',
      headers: {},
      config: config as InternalAxiosRequestConfig,
    })))
  }

  async function makeKey(user: ReturnType<typeof userEvent.setup>, name = 'Tablet') {
    await user.click(screen.getByRole('button', { name: 'Make a key' }))
    const dialog = screen.getByRole('dialog', { name: 'Make a key for a music app' })
    await user.type(within(dialog).getByLabelText('App or device'), name)
    await user.type(within(dialog).getByLabelText('Current password'), 'current-password')
    await user.click(within(dialog).getByRole('button', { name: 'Make a key' }))
  }

  it('lists each key with its day and its last use', async () => {
    show()

    expect(await screen.findByText('Phone')).toHaveAttribute('lang', 'en')
    expect(screen.getByText('ゆうきの車')).toHaveAttribute('lang', 'ja')
    expect(screen.getByText(/· Last used today$/)).toBeInTheDocument()
    expect(screen.getByText(/· Not used yet$/)).toBeInTheDocument()
  })

  it('says when there are no keys and when the list could not be read', async () => {
    keys = []
    show()
    expect(await screen.findByText('No app keys yet')).toBeInTheDocument()

    cleanup()
    client.clear()
    mock.onGet(KEYS).reply(500)
    const user = show()
    expect(await screen.findByRole('alert')).toHaveTextContent('Your app keys could not be loaded.')
    expect(screen.queryByText('No app keys yet')).not.toBeInTheDocument()

    keys = [PHONE]
    mock.onGet(KEYS).reply(() => [200, { data: keys }])
    await user.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByText('Phone')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('shows a new key once, with what else the app asks for', async () => {
    makesKeys()
    const user = show()
    await makeKey(user, ' Tablet ')

    const dialog = await screen.findByRole('dialog', { name: 'Key for Tablet' })
    expect(dialog).toHaveFocus()
    expect(JSON.parse(mock.history.post[0].data as string)).toEqual({ name: 'Tablet', currentPassword: 'current-password' })
    expect(within(dialog).getByText(window.location.origin)).toBeInTheDocument()
    expect(within(dialog).getByText('member@baander.app')).toBeInTheDocument()
    expect(within(dialog).getByText(SECRET)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Copy: Key, as the password' }))
    expect(await navigator.clipboard.readText()).toBe(SECRET)
    expect(within(dialog).getByText('Copied')).toBeInTheDocument()

    await user.click(within(dialog).getByRole('button', { name: 'Done' }))
    expect(screen.queryByText(SECRET)).not.toBeInTheDocument()
    expect(await screen.findByText('Tablet')).toBeInTheDocument()
    const cached = [...client.getQueryCache().getAll().map(query => query.state), ...client.getMutationCache().getAll().map(mutation => mutation.state)]
    expect(JSON.stringify(cached)).not.toContain(SECRET)
  })

  it('keeps the new key up when the access of the member changes, and drops it when another account signs in', async () => {
    makesKeys()
    const user = show()
    await makeKey(user)
    await screen.findByText(SECRET)

    act(() => { advanceAuthorization() })
    expect(screen.getByText(SECRET)).toBeInTheDocument()
    act(() => synchronizeOwnership('usr_other'))
    await waitFor(() => expect(screen.queryByText(SECRET)).not.toBeInTheDocument())
  })

  it('shows the key when the access of the member changes while it is made', async () => {
    let answer = () => {}
    makesKeys(new Promise(resolve => { answer = resolve }))
    const owned = new OwnedQueryClient()
    const detach = owned.attach()
    const user = show(owned)
    await makeKey(user)
    await waitFor(() => expect(mock.history.post).toHaveLength(1))

    act(() => { advanceAuthorization() })
    answer()
    expect(await screen.findByText(SECRET)).toBeInTheDocument()
    detach()
    owned.dispose()
  })

  it('keeps the new key up after a click outside its window', async () => {
    makesKeys()
    const user = show()
    await makeKey(user)
    await screen.findByText(SECRET)

    const backdrop = document.querySelector('[data-slot="dialog-overlay"]')
    if (backdrop === null) throw new Error('The dialog has no backdrop.')
    await user.click(backdrop)
    expect(screen.getByText(SECRET)).toBeInTheDocument()
    await user.keyboard('{Escape}')
    await waitFor(() => expect(screen.queryByText(SECRET)).not.toBeInTheDocument())
  })

  it('keeps the dialog and the name after a wrong password', async () => {
    refusesKeys(422, 'The password or code is incorrect.', { reason: 'step_up_failed' })
    const user = show()
    await makeKey(user)

    expect(await screen.findByRole('alert')).toHaveTextContent('The password or code was not accepted.')
    expect(screen.getByLabelText('App or device')).toHaveValue('Tablet')
    expect(screen.getByLabelText('Current password')).toHaveValue('')
  })

  it('says why the server makes no further key', async () => {
    refusesKeys(409, 'You can have at most 20 app keys. Revoke one before you make another.', { reason: 'app_key_limit', limit: 20 })
    const user = show()
    await makeKey(user)

    expect(await screen.findByRole('alert')).toHaveTextContent('You can have at most 20 app keys. Revoke one before you make another.')
  })

  it('asks before it revokes a key', async () => {
    mock.onDelete(`${KEYS}/key-phone`).reply(() => {
      keys = [CAR]

      return [204]
    })
    const user = show()
    await user.click(await screen.findByRole('button', { name: 'Revoke the key for Phone' }))
    expect(mock.history.delete).toHaveLength(0)

    const dialog = screen.getByRole('dialog', { name: 'Revoke the key for Phone?' })
    await user.click(within(dialog).getByRole('button', { name: 'Revoke' }))
    await waitFor(() => expect(screen.queryByText('Phone')).not.toBeInTheDocument())
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.getByText('ゆうきの車')).toBeInTheDocument()
  })

  it('keeps the question open when the key was not revoked', async () => {
    mock.onDelete(`${KEYS}/key-phone`).reply(500)
    const user = show()
    await user.click(await screen.findByRole('button', { name: 'Revoke the key for Phone' }))
    await user.click(screen.getByRole('button', { name: 'Revoke' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The key was not revoked. Try again.')
  })
})
