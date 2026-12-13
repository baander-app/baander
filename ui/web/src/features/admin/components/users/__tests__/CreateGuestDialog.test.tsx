import { useState } from 'react'
import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE, customInstance } from '@/shared/api-client/axios-instance'
import type { AdminCreateGuestRequest, GuestSetupLinkResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { render } from '../../../../../../tests/test-utils'
import { CreateGuestDialog } from '../CreateGuestDialog'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn() },
  customInstance: vi.fn(),
}))

const mockGet = vi.mocked(AXIOS_INSTANCE.get)
const mockRequest = vi.mocked(customInstance)

const SETUP_URL = 'https://music.baander.app/setup/OneTimeSetupToken01'

const CREATED: GuestSetupLinkResource = {
  user: {
    publicId: 'CleoPublicIdentity001',
    name: 'Cleo',
    email: null,
    roles: ['ROLE_USER'],
    disabled: false,
    guest: true,
    guestExpiresAt: '2026-12-20T18:00:00+00:00',
    createdAt: '2026-12-13T18:00:00+00:00',
    updatedAt: '2026-12-13T18:00:00+00:00',
  },
  setupUrl: SETUP_URL,
  setupLinkExpiresAt: '2026-12-14T18:00:00+00:00',
}

const LIBRARIES = [
  { publicId: 'MusicLibraryPublicId1', name: 'Music', slug: 'music', type: 'music', sortOrder: 0 },
  { publicId: 'FilmsLibraryPublicId1', name: 'Films', slug: 'films', type: 'movie', sortOrder: 1 },
]

let createFailure: AxiosError | null

function validationError(message: string) {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 422, message } },
    status: 422,
    statusText: 'Unprocessable Content',
    headers: {},
    config,
  })
}

function createRequests(): AdminCreateGuestRequest[] {
  return mockRequest.mock.calls
    .filter(([url, options]) => url === '/api/admin/users/guests' && (options as { method?: string }).method === 'POST')
    .map(([, options]) => JSON.parse(String((options as { body?: string }).body)))
}

/** The users page's own wiring: a button opens the dialog and its close hides it. */
function Harness() {
  const [open, setOpen] = useState(false)

  return (
    <>
      <Button onClick={() => setOpen(true)}>Create guest</Button>
      <CreateGuestDialog open={open} onOpenChange={setOpen} />
    </>
  )
}

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <Harness />
    </QueryClientProvider>,
  )

  return client
}

async function openAndFill(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: 'Create guest' }))
  const dialog = await screen.findByRole('dialog', { name: 'Create guest account' })
  await user.type(within(dialog).getByRole('textbox', { name: 'Name' }), 'Cleo')

  return dialog
}

describe('CreateGuestDialog', () => {
  beforeAll(() => {
    Element.prototype.hasPointerCapture = () => false
    Element.prototype.setPointerCapture = () => {}
    Element.prototype.releasePointerCapture = () => {}
    Element.prototype.scrollIntoView = () => {}
  })

  beforeEach(() => {
    createFailure = null
    mockGet.mockReset()
    mockGet.mockImplementation(async (url: string) => {
      if (url === '/api/libraries') return { data: { data: LIBRARIES } }
      throw new Error(`Unexpected GET ${url}`)
    })
    mockRequest.mockReset()
    mockRequest.mockImplementation(async (url: string, options: { method?: string }) => {
      if (url === '/api/admin/users/guests' && options.method === 'POST') {
        if (createFailure) throw createFailure

        return { data: CREATED }
      }
      throw new Error(`Unexpected ${options.method} ${url}`)
    })
  })

  afterEach(() => {
    cleanup()
  })

  it('creates a guest with the chosen expiry and libraries, and shows the setup link once with its one-time note', async () => {
    const user = userEvent.setup()
    mount()
    const dialog = await openAndFill(user)

    await user.click(within(dialog).getByRole('combobox', { name: 'Expires after' }))
    await user.click(await screen.findByRole('option', { name: 'A week' }))
    await user.click(await within(dialog).findByRole('checkbox', { name: 'Films' }))
    await user.click(within(dialog).getByRole('button', { name: 'Create guest' }))

    const created = await screen.findByRole('dialog', { name: 'Guest account created' })
    expect(createRequests()).toEqual([{ name: 'Cleo', expiry: 'week', libraries: ['FilmsLibraryPublicId1'] }])
    expect(within(created).getByRole('textbox', { name: 'Setup link' })).toHaveValue(SETUP_URL)
    expect(within(created).getByText(/^The link works once and for 24 hours, until /)).toBeInTheDocument()
    expect(within(created).getByText('Cleo')).toBeInTheDocument()
  })

  it('offers a day, a week, a month or never, and creates a guest without libraries', async () => {
    const user = userEvent.setup()
    mount()
    const dialog = await openAndFill(user)

    await user.click(within(dialog).getByRole('combobox', { name: 'Expires after' }))
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
      'A day', 'A week', 'A month', 'Never',
    ])
    await user.click(screen.getByRole('option', { name: 'Never' }))
    await within(dialog).findByRole('checkbox', { name: 'Music' })
    await user.click(within(dialog).getByRole('button', { name: 'Create guest' }))

    await screen.findByRole('dialog', { name: 'Guest account created' })
    expect(createRequests()).toEqual([{ name: 'Cleo', expiry: 'never', libraries: [] }])
  })

  it('hides the setup link for good once the dialog closes', async () => {
    const user = userEvent.setup()
    const client = mount()
    await openAndFill(user)
    await user.click(screen.getByRole('button', { name: 'Create guest' }))
    const created = await screen.findByRole('dialog', { name: 'Guest account created' })

    await user.click(within(created).getByRole('button', { name: 'Done' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    await user.click(screen.getByRole('button', { name: 'Create guest' }))

    const reopened = await screen.findByRole('dialog', { name: 'Create guest account' })
    expect(within(reopened).getByRole('textbox', { name: 'Name' })).toHaveValue('')
    expect(screen.queryByDisplayValue(SETUP_URL)).not.toBeInTheDocument()
    await waitFor(() => expect(JSON.stringify(client.getMutationCache().getAll().map((mutation) => mutation.state.data)))
      .not.toContain(SETUP_URL))
  })

  it('keeps the form with the reason when the server refuses the guest', async () => {
    const user = userEvent.setup()
    createFailure = validationError('Name is required.')
    mount()
    const dialog = await openAndFill(user)

    await user.click(within(dialog).getByRole('button', { name: 'Create guest' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The guest account was not created: Name is required.')
    expect(within(dialog).getByRole('textbox', { name: 'Name' })).toHaveValue('Cleo')
  })
})
