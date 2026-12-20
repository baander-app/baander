import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import MockAdapter from 'axios-mock-adapter'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { CompanionPairing } from '../CompanionPairing'

describe('CompanionPairing', () => {
  let mock: MockAdapter

  beforeEach(() => {
    mock = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
  })

  afterEach(() => {
    cleanup()
    mock.restore()
  })

  it('creates a one-use pairing code, lists companions and unpairs one', async () => {
    const user = userEvent.setup()
    mock.onGet('/api/companions').replyOnce(200, {
      data: [{ id: '0198d4d2-7600-7000-8000-000000000001', name: 'Living room', device_id: '0198d4d2-7600-7000-8000-000000000002', created_at: '2026-12-20T12:00:00+00:00', last_seen_at: null }],
    })
    mock.onPost('/api/companions/pairing-codes').reply(200, { data: { code: 'A1B2-C3D4', expiresAt: '2026-12-20T12:10:00+00:00' } })
    mock.onDelete('/api/companions/0198d4d2-7600-7000-8000-000000000001').reply(204)

    render(<CompanionPairing />)
    expect(await screen.findByText('Living room')).toBeInTheDocument()
    expect(screen.getByText('Not connected yet')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Create pairing code' }))
    expect(await screen.findByText('A1B2-C3D4')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Unpair Living room' }))
    await waitFor(() => expect(screen.queryByText('Living room')).not.toBeInTheDocument())
    expect(await screen.findByText('No companion is paired.')).toBeInTheDocument()
  })
})
