import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { useAuthStore, type User } from '@/features/auth/stores/auth-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { PasskeyManagement } from '../PasskeyManagement'
import type { StepUpCredentials } from '../StepUpDialog'

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))

type StepUp = StepUpCredentials

const register = vi.fn<(name: string, stepUp: StepUp) => Promise<boolean>>()
const deletePasskey = vi.fn<(deletion: { publicId: string, stepUp: StepUp }) => Promise<unknown>>()

vi.mock('../../hooks/use-passkey-registration', () => ({
  usePasskeyRegistration: () => ({ register, loading: false, success: false }),
}))

const YUBIKEY = { publicId: 'passkey-yubikey', name: 'YubiKey', createdAt: '2026-10-01T09:00:00Z', lastUsedAt: null }
const PHONE = { publicId: 'passkey-phone', name: 'ゆうきのスマホ', createdAt: '2026-10-02T09:00:00Z', lastUsedAt: null }

/** The account's passkeys, as the passkey list answers them. */
const passkeyList = vi.hoisted(() => ({
  data: [] as Array<{ publicId: string; name: string; createdAt: string; lastUsedAt: string | null }>,
}))

vi.mock('../../hooks/use-passkey-list', () => ({
  usePasskeyList: () => ({ isPending: false, data: passkeyList.data }),
  useDeletePasskey: () => ({ isPending: false, mutateAsync: deletePasskey }),
  useInvalidatePasskeys: () => vi.fn(),
}))

const PASSKEY_GUEST: User = {
  publicId: 'usr_guest',
  name: 'Cleo',
  email: 'cleo@baander.app',
  roles: ['ROLE_USER'],
  guest: true,
  hasPassword: false,
}

function lastSignInMethodRefusal() {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 409', 'ERR_BAD_REQUEST', config, undefined, {
    data: {
      error: {
        code: 409,
        message: 'This passkey is the only way to sign in to this account. Add another passkey or set a password first.',
        details: { reason: 'last_sign_in_method' },
      },
    },
    status: 409,
    statusText: 'Conflict',
    headers: {},
    config,
  })
}

/** The browser's passkey prompt answers with an assertion for the step-up options the server gave. */
function promptAnswersWithAPasskey() {
  // jsdom has no WebAuthn; a browser that can run the ceremony defines the constructor.
  vi.stubGlobal('PublicKeyCredential', class {})
  vi.mocked(customInstance).mockResolvedValue({
    data: {
      challengeKey: 'step-up-challenge',
      options: { challenge: 'BwgJ', rpId: 'baander.app', allowCredentials: [{ id: 'AQI', type: 'public-key' }], userVerification: 'required' },
    },
  })
  const bytes = (...values: number[]) => new Uint8Array(values).buffer
  Object.defineProperty(window.navigator, 'credentials', {
    configurable: true,
    value: {
      get: vi.fn().mockResolvedValue({
        id: 'AQI',
        rawId: bytes(1, 2),
        type: 'public-key',
        response: { clientDataJSON: bytes(3), authenticatorData: bytes(4), signature: bytes(5), userHandle: bytes(6) },
      }),
    },
  })
}

function challengeRefusal() {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 400', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 400, message: 'Invalid or expired challenge.' } },
    status: 400,
    statusText: 'Bad Request',
    headers: {},
    config,
  })
}

function stepUpRefusal() {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 422, message: 'The password or code is incorrect.', details: { reason: 'step_up_failed' } } },
    status: 422,
    statusText: 'Unprocessable Content',
    headers: {},
    config,
  })
}

function signIn(totpEnabled: boolean) {
  useAuthStore.setState({
    isAuthenticated: true,
    user: { publicId: 'usr_member', name: 'Member', email: 'member@baander.app', roles: ['ROLE_USER'], totpEnabled, hasPassword: true },
  })
}

describe('PasskeyManagement', () => {
  beforeEach(() => {
    passkeyList.data = [YUBIKEY, PHONE]
  })

  afterEach(() => {
    cleanup()
    register.mockReset()
    deletePasskey.mockReset()
    vi.mocked(customInstance).mockReset()
    vi.unstubAllGlobals()
    useAuthStore.setState({ user: null, isAuthenticated: false })
  })

  it('registers a passkey after a step-up with another passkey', async () => {
    signIn(false)
    promptAnswersWithAPasskey()
    register.mockResolvedValue(true)
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Add' }))
    await user.type(screen.getByLabelText('Passkey name'), 'Laptop')
    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    await user.click(screen.getByRole('button', { name: 'Register' }))

    await waitFor(() => expect(register).toHaveBeenCalledOnce())
    expect(register).toHaveBeenCalledWith('Laptop', { passkey: expect.objectContaining({ challengeKey: 'step-up-challenge' }) })
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Register new passkey' })).not.toBeInTheDocument())
  })

  it('keeps the only passkey of an account without a password', () => {
    useAuthStore.setState({ isAuthenticated: true, user: PASSKEY_GUEST })
    passkeyList.data = [YUBIKEY]
    render(<PasskeyManagement />)

    const remove = screen.getByRole('button', { name: 'Delete YubiKey' })
    expect(remove).toBeDisabled()
    expect(remove).toHaveAccessibleDescription('This passkey is the only way to sign in to your account. Add another passkey or set a password before you delete it.')
  })

  it('lets an account without a password delete one of two passkeys', () => {
    useAuthStore.setState({ isAuthenticated: true, user: PASSKEY_GUEST })
    render(<PasskeyManagement />)

    expect(screen.getByRole('button', { name: 'Delete YubiKey' })).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Delete ゆうきのスマホ' })).toBeEnabled()
  })

  it('lets an account with a password delete its only passkey', () => {
    signIn(false)
    passkeyList.data = [YUBIKEY]
    render(<PasskeyManagement />)

    expect(screen.getByRole('button', { name: 'Delete YubiKey' })).toBeEnabled()
  })

  it('shows why the server kept a passkey that the list showed as one of two', async () => {
    useAuthStore.setState({ isAuthenticated: true, user: PASSKEY_GUEST })
    promptAnswersWithAPasskey()
    deletePasskey.mockRejectedValue(lastSignInMethodRefusal())
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Delete YubiKey' }))
    await user.click(screen.getByRole('button', { name: 'Delete' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This passkey is the only way to sign in to this account. Add another passkey or set a password first.')
    expect(screen.getByRole('dialog', { name: 'Delete passkey' })).toBeInTheDocument()
    expect(deletePasskey).toHaveBeenCalledWith(expect.objectContaining({ publicId: 'passkey-yubikey', stepUp: { passkey: expect.objectContaining({ challengeKey: 'step-up-challenge' }) } }))
  })

  it('renders each passkey name as content text in its own language', () => {
    render(<PasskeyManagement />)

    expect(screen.getByText('YubiKey')).toHaveAttribute('lang', 'en')
    expect(screen.getByText('ゆうきのスマホ')).toHaveAttribute('lang', 'ja')
  })

  it('asks for the password and code before it registers a passkey', async () => {
    signIn(true)
    register.mockResolvedValue(true)
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Add' }))
    expect(screen.getByRole('dialog', { name: 'Register new passkey' })).toHaveTextContent('This signs you out on your other devices and apps.')
    await user.type(screen.getByLabelText('Passkey name'), 'Laptop')
    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.type(screen.getByLabelText('Authentication code'), '123456')
    await user.click(screen.getByRole('button', { name: 'Register' }))

    expect(register).toHaveBeenCalledWith('Laptop', { currentPassword: 'current-password', totpCode: '123456' })
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Register new passkey' })).not.toBeInTheDocument())
  })

  it('asks for the password and code before it deletes a passkey', async () => {
    signIn(true)
    deletePasskey.mockResolvedValue({ data: { message: 'Passkey deleted successfully.' } })
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Delete YubiKey' }))
    expect(screen.getByRole('dialog', { name: 'Delete passkey' })).toHaveTextContent('This signs you out on your other devices and apps.')
    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.type(screen.getByLabelText('Authentication code'), '123456')
    await user.click(screen.getByRole('button', { name: 'Delete' }))

    expect(deletePasskey).toHaveBeenCalledWith({
      publicId: 'passkey-yubikey',
      stepUp: { currentPassword: 'current-password', totpCode: '123456' },
    })
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Delete passkey' })).not.toBeInTheDocument())
  })

  it('keeps the passkey dialog open when the password is wrong', async () => {
    signIn(false)
    deletePasskey.mockRejectedValue(stepUpRefusal())
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Delete YubiKey' }))
    await user.type(screen.getByLabelText('Current password'), 'not-the-password')
    await user.click(screen.getByRole('button', { name: 'Delete' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The password or code was not accepted. Check what you entered and try again.')
    expect(screen.getByRole('dialog', { name: 'Delete passkey' })).toBeInTheDocument()
    expect(deletePasskey).toHaveBeenCalledWith({ publicId: 'passkey-yubikey', stepUp: { currentPassword: 'not-the-password' } })
  })

  it('starts the prompt over when the registration fails', async () => {
    signIn(false)
    register.mockRejectedValue(challengeRefusal())
    const user = userEvent.setup()
    render(<PasskeyManagement />)

    await user.click(screen.getByRole('button', { name: 'Add' }))
    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.click(screen.getByRole('button', { name: 'Register' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Invalid or expired challenge.')
    expect(screen.getByLabelText('Current password')).toHaveValue('')
    expect(screen.queryByLabelText('Authentication code')).not.toBeInTheDocument()
    expect(register).toHaveBeenCalledWith('Passkey', { currentPassword: 'current-password' })
  })
})
