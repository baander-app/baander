import { cleanup, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { GuestSetupPage } from '../GuestSetupPage'
import { httpError, renderAt } from './auth-page-test-utils'

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))

/** The slice of the auth store the page reads, as a real store so a sign-in or sign-out re-renders it. */
vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')

  return {
    useAuthStore: create(() => ({
      isAuthenticated: false,
      completeGuestSetup: vi.fn(),
      logout: vi.fn(),
    })),
  }
})

const TOKEN = 'kq2Vb0Rr4n1Yx8Tz6Wd3Lm5Pc7Hs9Jf0Ga2Ue4Io6Q'
const INSPECT = '/api/auth/guest-setup/inspect'
const PASSKEY_OPTIONS = '/api/auth/guest-setup/passkey/options'
const GUEST_PUBLIC_ID = 'V1StGXR8_Z5jdHi6B-myT'

const mockRequest = vi.mocked(customInstance)
const createCredential = vi.fn<(options?: CredentialCreationOptions) => Promise<Credential | null>>()
const completeGuestSetup = vi.fn()
const logout = vi.fn()

/** The server's answers by path; a path without one fails the test. */
let answers: Record<string, (body: unknown) => Promise<unknown>>

function signedIn(isAuthenticated: boolean) {
  useAuthStore.setState({ isAuthenticated })
}

function mount(entry = `/guest-setup#token=${TOKEN}`) {
  return renderAt(entry, {
    '/guest-setup': <GuestSetupPage />,
    '/party/invitations': <p>Party invitations</p>,
    '/login': <p>Log in page</p>,
    '/': <p>Home</p>,
  })
}

function requestsTo(path: string): unknown[] {
  return mockRequest.mock.calls
    .filter(([url]) => url === path)
    .map(([, options]) => JSON.parse(String(options.body)))
}

const VALID_LINK = async () => ({ data: { name: 'Cleo', expiresAt: '2026-12-14T09:00:00+00:00' } })

function refused(reason: string) {
  return async () => {
    throw httpError(410, `Refused: ${reason}`, {}, { reason })
  }
}

function passkeyOptions() {
  return {
    data: {
      challengeKey: 'challenge-key-1',
      options: {
        challenge: btoa('challenge-bytes'),
        rp: { name: 'Bånder', id: 'baander.app' },
        user: { id: btoa(GUEST_PUBLIC_ID), name: GUEST_PUBLIC_ID, displayName: 'Cleo' },
        pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
        excludeCredentials: [],
      },
    },
  }
}

function attestation(): PublicKeyCredential {
  const rawId = new Uint8Array([1, 2, 3, 4]).buffer

  return {
    id: 'credential-1',
    rawId,
    type: 'public-key',
    response: {
      attestationObject: new Uint8Array([5, 6]).buffer,
      clientDataJSON: new Uint8Array([7, 8]).buffer,
    },
  } as unknown as PublicKeyCredential
}

describe('GuestSetupPage', () => {
  beforeEach(() => {
    mockRequest.mockReset()
    mockRequest.mockImplementation(async (url: string, options: RequestInit) => {
      const answer = answers[url]
      if (!answer) throw new Error(`Unexpected request to ${url}`)

      return answer(JSON.parse(String(options.body)))
    })
    answers = { [INSPECT]: VALID_LINK }

    completeGuestSetup.mockReset()
    // The real store holds the new session once the setup request answers.
    completeGuestSetup.mockImplementation(async () => signedIn(true))
    logout.mockReset()
    logout.mockImplementation(async () => signedIn(false))
    useAuthStore.setState({ isAuthenticated: false, completeGuestSetup, logout })

    createCredential.mockReset()
    Object.defineProperty(window.navigator, 'credentials', {
      configurable: true,
      value: { create: createCredential },
    })
  })

  afterEach(() => {
    cleanup()
  })

  it('takes the token from the link and removes it from the address', async () => {
    mount()

    expect(screen.getByTestId('location')).toHaveTextContent(/^\/guest-setup$/)
    expect(await screen.findByText('Cleo')).toBeInTheDocument()
    expect(requestsTo(INSPECT)).toContainEqual({ token: TOKEN })
  })

  it('shows the guest account name and both ways to set it up', async () => {
    mount()

    expect(screen.getByRole('status', { name: 'Checking your setup link…' })).toBeInTheDocument()
    expect(await screen.findByText('Cleo')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Set up a passkey' })).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Use a password' })).toBeEnabled()
    expect(screen.queryByRole('status', { name: 'Checking your setup link…' })).not.toBeInTheDocument()
  })

  it.each([
    ['used', 'This setup link has already been used. If you cannot sign in, ask the person who sent it for a new link.'],
    ['expired', 'This setup link has expired. Ask the person who sent it for a new link.'],
    ['invalid', 'This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.'],
  ])('explains a %s link and links to the login page', async (reason, message) => {
    answers[INSPECT] = refused(reason)
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(screen.getByRole('link', { name: 'Log in' })).toHaveAttribute('href', '/login')
    expect(screen.queryByRole('button', { name: 'Set up a passkey' })).not.toBeInTheDocument()
  })

  it('explains a link without a token and asks the server nothing', () => {
    mount('/guest-setup')

    expect(screen.getByRole('alert')).toHaveTextContent('This setup link is not valid.')
    expect(screen.getByRole('link', { name: 'Log in' })).toHaveAttribute('href', '/login')
    expect(mockRequest).not.toHaveBeenCalled()
  })

  it('offers the app instead of the login page when a used link is opened signed in', async () => {
    signedIn(true)
    answers[INSPECT] = refused('used')
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('This setup link has already been used.')
    expect(screen.getByRole('link', { name: 'Continue to Bånder' })).toHaveAttribute('href', '/')
  })

  it('sets up a passkey from the link and lands on the party invitations', async () => {
    answers[PASSKEY_OPTIONS] = async () => passkeyOptions()
    createCredential.mockResolvedValue(attestation())
    mount()

    await userEvent.setup().click(await screen.findByRole('button', { name: 'Set up a passkey' }))

    expect(await screen.findByText('Party invitations')).toBeInTheDocument()
    expect(screen.getByTestId('location')).toHaveTextContent(/^\/party\/invitations$/)
    expect(requestsTo(PASSKEY_OPTIONS)).toEqual([{ token: TOKEN }])

    const publicKey = createCredential.mock.calls[0][0]?.publicKey
    expect(new Uint8Array(publicKey?.challenge as ArrayBuffer)).toEqual(
      Uint8Array.from('challenge-bytes', (character) => character.charCodeAt(0)),
    )
    expect(new Uint8Array(publicKey?.user.id as ArrayBuffer)).toEqual(
      Uint8Array.from(GUEST_PUBLIC_ID, (character) => character.charCodeAt(0)),
    )

    expect(completeGuestSetup).toHaveBeenCalledExactlyOnceWith({
      credential: 'passkey',
      request: {
        token: TOKEN,
        challengeKey: 'challenge-key-1',
        response: {
          id: 'credential-1',
          rawId: 'AQIDBA',
          type: 'public-key',
          response: {
            attestationObject: 'BQY',
            clientDataJSON: 'Bwg',
          },
        },
      },
    })
  })

  it('returns to the choices without an error when the passkey prompt is cancelled', async () => {
    answers[PASSKEY_OPTIONS] = async () => passkeyOptions()
    createCredential.mockRejectedValue(new DOMException('The operation was cancelled.', 'NotAllowedError'))
    mount()

    await userEvent.setup().click(await screen.findByRole('button', { name: 'Set up a passkey' }))

    expect(await screen.findByRole('button', { name: 'Set up a passkey' })).toBeEnabled()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(completeGuestSetup).not.toHaveBeenCalled()
    expect(screen.getByTestId('location')).toHaveTextContent(/^\/guest-setup$/)
  })

  it('suggests a password when the passkey is not set up', async () => {
    answers[PASSKEY_OPTIONS] = async () => passkeyOptions()
    createCredential.mockResolvedValue(attestation())
    completeGuestSetup.mockRejectedValue(httpError(400, 'Refused.', {}, { reason: 'passkey_registration_failed' }))
    mount()

    await userEvent.setup().click(await screen.findByRole('button', { name: 'Set up a passkey' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The passkey was not set up. Try again, or use a password instead.')
    expect(screen.getByRole('button', { name: 'Use a password' })).toBeEnabled()
  })

  it('shows that the link was used when another setup spent it first', async () => {
    answers[PASSKEY_OPTIONS] = async () => passkeyOptions()
    createCredential.mockResolvedValue(attestation())
    completeGuestSetup.mockRejectedValue(httpError(410, 'Used.', {}, { reason: 'used' }))
    mount()

    await userEvent.setup().click(await screen.findByRole('button', { name: 'Set up a passkey' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This setup link has already been used.')
    expect(screen.queryByRole('button', { name: 'Set up a passkey' })).not.toBeInTheDocument()
  })

  it('sets up a password with the sign-in address and lands on the party invitations', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(await screen.findByRole('button', { name: 'Use a password' }))
    expect(screen.getByText(/We will send a link to this address/)).toBeInTheDocument()
    await user.type(screen.getByLabelText('Email'), 'cleo@baander.app')
    await user.type(screen.getByLabelText('Password'), 'a-new-password')
    await user.type(screen.getByLabelText('Confirm password'), 'a-new-password')
    await user.click(screen.getByRole('button', { name: 'Set up with a password' }))

    expect(await screen.findByText('Party invitations')).toBeInTheDocument()
    expect(completeGuestSetup).toHaveBeenCalledExactlyOnceWith({
      credential: 'password',
      request: { token: TOKEN, email: 'cleo@baander.app', password: 'a-new-password' },
    })
  })

  it('checks the password length and confirmation before setting up', async () => {
    const user = userEvent.setup()
    mount()

    await user.click(await screen.findByRole('button', { name: 'Use a password' }))
    await user.type(screen.getByLabelText('Email'), 'cleo@baander.app')
    await user.type(screen.getByLabelText('Password'), 'short')
    await user.type(screen.getByLabelText('Confirm password'), 'short')
    await user.click(screen.getByRole('button', { name: 'Set up with a password' }))
    expect(screen.getByRole('alert')).toHaveTextContent('Use 8 to 255 characters.')

    await user.clear(screen.getByLabelText('Password'))
    await user.type(screen.getByLabelText('Password'), 'a-new-password')
    await user.click(screen.getByRole('button', { name: 'Set up with a password' }))
    expect(screen.getByRole('alert')).toHaveTextContent('The passwords do not match. Enter the same password in both fields.')

    expect(completeGuestSetup).not.toHaveBeenCalled()
  })

  it('shows what the server refused in the address or password', async () => {
    completeGuestSetup.mockRejectedValue(httpError(422, 'Validation failed.', {}, { email: ['This value is not a valid email address.'] }))
    const user = userEvent.setup()
    mount()

    await user.click(await screen.findByRole('button', { name: 'Use a password' }))
    await user.type(screen.getByLabelText('Email'), 'cleo@baander.app')
    await user.type(screen.getByLabelText('Password'), 'a-new-password')
    await user.type(screen.getByLabelText('Confirm password'), 'a-new-password')
    await user.click(screen.getByRole('button', { name: 'Set up with a password' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This value is not a valid email address.')
    expect(screen.getByTestId('location')).toHaveTextContent(/^\/guest-setup$/)
  })

  it('asks a signed-in visitor to sign out before setting up the guest account', async () => {
    signedIn(true)
    mount()

    expect(await screen.findByText('Cleo')).toBeInTheDocument()
    expect(screen.getByText('You are signed in. Sign out to set up this guest account in this browser.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Set up a passkey' })).not.toBeInTheDocument()

    await userEvent.setup().click(screen.getByRole('button', { name: 'Sign out and continue' }))

    expect(logout).toHaveBeenCalledOnce()
    expect(await screen.findByRole('button', { name: 'Set up a passkey' })).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Use a password' })).toBeEnabled()
  })

  it('checks the link again after it could not be read', async () => {
    answers[INSPECT] = async () => {
      throw httpError(503, 'Unavailable.')
    }
    mount()

    expect(await screen.findByRole('alert')).toHaveTextContent('The setup link could not be checked. Check your connection and try again.')

    answers[INSPECT] = VALID_LINK
    await userEvent.setup().click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByText('Cleo')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Set up a passkey' })).toBeEnabled()
  })
})
