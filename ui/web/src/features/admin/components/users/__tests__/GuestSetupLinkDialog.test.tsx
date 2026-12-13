import { useState } from 'react'
import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { GuestSetupLinkResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import type { AdminUser } from '../../../api/user-admin-api'
import { render } from '../../../../../../tests/test-utils'
import { GuestSetupLinkDialog } from '../GuestSetupLinkDialog'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))

const mockRequest = vi.mocked(customInstance)

const CLEO: AdminUser = {
  publicId: 'CleoPublicIdentity001',
  email: null,
  name: 'Cleo',
  roles: ['ROLE_USER'],
  disabled: false,
  guest: true,
  guestExpiresAt: '2026-12-20T18:00:00+00:00',
  createdAt: '2026-12-13T18:00:00+00:00',
}

const NEW_URL = 'https://music.baander.app/setup/SecondSetupToken0001'

const ISSUED: GuestSetupLinkResource = {
  user: { ...CLEO, updatedAt: '2026-12-14T09:00:00+00:00' },
  setupUrl: NEW_URL,
  setupLinkExpiresAt: '2026-12-15T09:00:00+00:00',
}

function issueRequests() {
  return mockRequest.mock.calls.filter(([url, options]) =>
    url === `/api/admin/users/${CLEO.publicId}/setup-link` && (options as { method?: string }).method === 'POST')
}

function Harness() {
  const [open, setOpen] = useState(false)

  return (
    <>
      <Button onClick={() => setOpen(true)}>New setup link</Button>
      <GuestSetupLinkDialog user={CLEO} open={open} onOpenChange={setOpen} />
    </>
  )
}

function mount() {
  const client = new QueryClient({ defaultOptions: { mutations: { retry: false } } })
  render(
    <QueryClientProvider client={client}>
      <Harness />
    </QueryClientProvider>,
  )
}

describe('GuestSetupLinkDialog', () => {
  beforeEach(() => {
    mockRequest.mockReset()
    mockRequest.mockResolvedValue({ data: ISSUED })
  })

  afterEach(() => {
    cleanup()
  })

  it('issues a new link only after confirmation and shows it once', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(screen.getByRole('button', { name: 'New setup link' }))
    const dialog = await screen.findByRole('dialog', { name: 'New setup link' })
    expect(within(dialog).getByText(/The current link stops working/)).toBeInTheDocument()
    expect(issueRequests()).toHaveLength(0)

    await user.click(within(dialog).getByRole('button', { name: 'Issue new link' }))

    expect(await within(dialog).findByRole('textbox', { name: 'Setup link' })).toHaveValue(NEW_URL)
    expect(issueRequests()).toHaveLength(1)
    expect(within(dialog).getByText(/^The link works once and for 24 hours, until /)).toBeInTheDocument()
  })

  it('sends nothing when cancelled, and asks again after a link was shown and closed', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(screen.getByRole('button', { name: 'New setup link' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(issueRequests()).toHaveLength(0)

    await user.click(screen.getByRole('button', { name: 'New setup link' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Issue new link' }))
    await user.click(await screen.findByRole('button', { name: 'Done' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    await user.click(screen.getByRole('button', { name: 'New setup link' }))

    const reopened = await screen.findByRole('dialog', { name: 'New setup link' })
    expect(within(reopened).getByRole('button', { name: 'Issue new link' })).toBeInTheDocument()
    expect(screen.queryByDisplayValue(NEW_URL)).not.toBeInTheDocument()
  })
})
