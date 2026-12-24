import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { useAuthStore, type User } from '@/features/auth/stores/auth-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { TwoFactorSetting } from '../TwoFactorSetting'

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))
vi.mock('../../hooks/use-passkey-list', () => ({
  usePasskeyList: () => ({ isPending: false, data: [] }),
  useInvalidatePasskeys: () => vi.fn(),
}))

const ALICE: User = {
  publicId: 'usr_alice',
  name: 'Alice',
  email: 'alice@baander.app',
  roles: ['ROLE_USER'],
  totpEnabled: false,
}

const SETUP = {
  secret: 'JBSWY3DPEHPK3PXP',
  provisioningUri: 'otpauth://totp/B%C3%A5nder:alice%40baander.app?secret=JBSWY3DPEHPK3PXP&issuer=B%C3%A5nder',
}

type Answers = Record<string, () => unknown>

/** Answers each address once per call; an address without an answer fails the request. */
function answer(answers: Answers) {
  vi.mocked(customInstance).mockImplementation(async (url: string) => {
    const reply = answers[url]
    if (!reply) throw new Error(`No answer for ${url}`)

    return { data: reply() }
  })
}

function refusal(status: number, message: string, reason?: string) {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: status, message, details: reason ? { reason } : {} } },
    status,
    statusText: '',
    headers: {},
    config,
  })
}

function sentTo(url: string): unknown[] {
  return vi.mocked(customInstance).mock.calls
    .filter(([sent]) => sent === url)
    .map(([, options]) => JSON.parse(String(options?.body)))
}

async function reachTheCode(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: 'Set up' }))
  await user.type(screen.getByLabelText('Current password'), 'correct horse')
  await user.click(screen.getByRole('button', { name: 'Continue' }))
  await screen.findByRole('dialog', { name: 'Add Bånder to your authenticator app' })
}

beforeEach(() => {
  useAuthStore.setState({ user: ALICE })
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
  useAuthStore.setState({ user: null })
})

describe('TwoFactorSetting', () => {
  it('turns two-factor sign-in on once the app gives its first code', async () => {
    const user = userEvent.setup()
    answer({
      '/api/auth/totp/setup': () => SETUP,
      '/api/auth/totp/enable': () => ({ message: 'On.' }),
      '/api/auth/me': () => ({ ...ALICE, totpEnabled: true }),
    })
    render(<TwoFactorSetting />)

    await reachTheCode(user)
    expect(screen.getByRole('img', { name: 'QR code for your authenticator app' })).toBeInTheDocument()
    expect(screen.getByText('JBSW Y3DP EHPK 3PXP')).toBeInTheDocument()
    expect(useAuthStore.getState().user?.totpEnabled).toBe(false)

    await user.type(screen.getByLabelText('Authentication code'), '123 456')
    await user.click(screen.getByRole('button', { name: 'Turn on' }))

    expect(await screen.findByRole('button', { name: 'Turn off' })).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(sentTo('/api/auth/totp/setup')).toEqual([{ currentPassword: 'correct horse' }])
    expect(sentTo('/api/auth/totp/enable')).toEqual([{ code: '123456' }])
  })

  it('keeps the secret on screen for another code when the first is refused', async () => {
    const user = userEvent.setup()
    answer({
      '/api/auth/totp/setup': () => SETUP,
      '/api/auth/totp/enable': () => {
        throw refusal(400, 'That code was not accepted. Wait for the next code and try again.')
      },
    })
    render(<TwoFactorSetting />)

    await reachTheCode(user)
    await user.type(screen.getByLabelText('Authentication code'), '000000')
    await user.click(screen.getByRole('button', { name: 'Turn on' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('That code was not accepted.')
    expect(screen.getByLabelText('Authentication code')).toHaveValue('')
    expect(screen.getByLabelText('Authentication code')).toHaveFocus()
    expect(screen.getByText('JBSW Y3DP EHPK 3PXP')).toBeInTheDocument()
    expect(useAuthStore.getState().user?.totpEnabled).toBe(false)
  })

  it('shows no secret when the password is wrong', async () => {
    const user = userEvent.setup()
    answer({
      '/api/auth/totp/setup': () => {
        throw refusal(422, 'Refused.', 'step_up_failed')
      },
    })
    render(<TwoFactorSetting />)

    await user.click(screen.getByRole('button', { name: 'Set up' }))
    await user.type(screen.getByLabelText('Current password'), 'wrong')
    await user.click(screen.getByRole('button', { name: 'Continue' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The password or code was not accepted.')
    expect(screen.queryByRole('img')).not.toBeInTheDocument()
  })

  it('leaves the account as it was when the setup is cancelled', async () => {
    const user = userEvent.setup()
    answer({ '/api/auth/totp/setup': () => SETUP })
    render(<TwoFactorSetting />)

    await reachTheCode(user)
    await user.click(screen.getByRole('button', { name: 'Cancel' }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(screen.getByRole('button', { name: 'Set up' })).toBeInTheDocument()
    expect(sentTo('/api/auth/totp/enable')).toEqual([])
  })

  it('turns two-factor sign-in off with the password and a code', async () => {
    const user = userEvent.setup()
    useAuthStore.setState({ user: { ...ALICE, totpEnabled: true } })
    answer({
      '/api/auth/totp/disable': () => ({ message: 'Off.' }),
      '/api/auth/me': () => {
        throw new Error('The profile did not answer')
      },
    })
    render(<TwoFactorSetting />)

    await user.click(screen.getByRole('button', { name: 'Turn off' }))
    await user.type(screen.getByLabelText('Current password'), 'correct horse')
    await user.type(screen.getByLabelText('Authentication code'), '654321')
    await user.click(screen.getByRole('button', { name: 'Turn off' }))

    expect(await screen.findByRole('button', { name: 'Set up' })).toBeInTheDocument()
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(sentTo('/api/auth/totp/disable')).toEqual([{ currentPassword: 'correct horse', totpCode: '654321' }])
  })
})
