import { useEffect, useState } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { useAuthStore, type User } from '@/features/auth/stores/auth-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { StepUpDialog, type StepUpCredentials } from '../StepUpDialog'

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))

/** The account's passkeys, as the passkey list answers them. */
const passkeyList = vi.hoisted(() => ({
  data: [] as Array<{ publicId: string; name: string; createdAt: string; lastUsedAt: string | null }>,
}))

const invalidatePasskeys = vi.fn()

vi.mock('../../hooks/use-passkey-list', () => ({
  usePasskeyList: () => ({ isPending: false, data: passkeyList.data }),
  useInvalidatePasskeys: () => invalidatePasskeys,
}))

const onConfirm = vi.fn<(credentials: StepUpCredentials) => Promise<boolean>>()

function Harness({ expose }: { expose: (setOpen: (open: boolean) => void) => void }) {
  const [open, setOpen] = useState(true)
  useEffect(() => expose(setOpen), [expose])

  return (
    <>
      <StepUpDialog
        open={open}
        onOpenChange={setOpen}
        title="Confirm change"
        description="Prove it is you."
        submitLabel="Confirm"
        fallbackError="Something went wrong"
        onConfirm={onConfirm}
      />
    </>
  )
}

function rateLimited() {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Too many requests', 'ERR_BAD_REQUEST', config, undefined, {
    data: {},
    status: 429,
    statusText: 'Too Many Requests',
    headers: {},
    config,
  })
}

describe('StepUpDialog', () => {
  afterEach(() => {
    cleanup()
    onConfirm.mockReset()
  })

  it('stays open and disables Cancel while a submit is in flight', async () => {
    onConfirm.mockReturnValue(new Promise<boolean>(() => {}))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(screen.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    await user.keyboard('{Escape}')

    expect(screen.getByRole('dialog', { name: 'Confirm change' })).toBeInTheDocument()
  })

  it('ignores a late refusal from a submit the dialog was closed under', async () => {
    let reject: (reason: unknown) => void = () => {}
    onConfirm.mockReturnValue(new Promise<boolean>((_, r) => { reject = r }))
    const user = userEvent.setup()
    let setOpenFromParent: (open: boolean) => void = () => {}
    render(<Harness expose={(setOpen) => { setOpenFromParent = setOpen }} />)

    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    act(() => setOpenFromParent(false))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    act(() => setOpenFromParent(true))

    await act(async () => { reject(rateLimited()) })

    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeEnabled()
  })
})

describe('StepUpDialog with a passkey', () => {
  const STEP_UP_OPTIONS = '/api/auth/passkey/step-up/options'
  const PASSKEY = { publicId: 'passkey-laptop', name: 'Laptop', createdAt: '2026-12-01T09:00:00Z', lastUsedAt: null }
  const MEMBER: User = { publicId: 'usr_member', name: 'Member', email: 'member@baander.app', roles: ['ROLE_USER'], guest: false, hasPassword: true }
  // A new setup link removed the password this guest chose and kept the address it waits to confirm.
  const PASSKEY_GUEST: User = {
    publicId: 'usr_guest',
    name: 'Cleo',
    email: '',
    pendingEmail: 'cleo@baander.app',
    roles: ['ROLE_USER'],
    guest: true,
    hasPassword: false,
  }

  const mockRequest = vi.mocked(customInstance)
  const getCredential = vi.fn<(options?: CredentialRequestOptions) => Promise<Credential | null>>()

  function bytes(...values: number[]): ArrayBuffer {
    return new Uint8Array(values).buffer
  }

  function assertion(): PublicKeyCredential {
    return {
      id: 'AQI',
      rawId: bytes(1, 2),
      type: 'public-key',
      response: {
        clientDataJSON: bytes(3),
        authenticatorData: bytes(4),
        signature: bytes(5),
        userHandle: bytes(6),
      },
    } as unknown as PublicKeyCredential
  }

  function signedInAs(user: User) {
    useAuthStore.setState({ isAuthenticated: true, user })
  }

  function stepUpRefusal() {
    const config = { headers: new AxiosHeaders() }

    return new AxiosError('Request failed with status code 422', 'ERR_BAD_REQUEST', config, undefined, {
      data: { error: { code: 422, message: 'The step-up proof was not accepted.', details: { reason: 'step_up_failed' } } },
      status: 422,
      statusText: 'Unprocessable Content',
      headers: {},
      config,
    })
  }

  function pending<T>() {
    let settle!: (value: T) => void
    const promise = new Promise<T>((resolve) => {
      settle = resolve
    })

    return { promise, settle }
  }

  function httpError(status: number, message: string, reason?: string) {
    const config = { headers: new AxiosHeaders() }

    return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, undefined, {
      data: { error: { code: status, message, ...(reason ? { details: { reason } } : {}) } },
      status,
      statusText: '',
      headers: status === 503 ? { 'retry-after': '1' } : {},
      config,
    })
  }

  beforeEach(() => {
    passkeyList.data = [PASSKEY]
    signedInAs(MEMBER)
    // jsdom has no WebAuthn; a browser that can run the ceremony defines the constructor.
    vi.stubGlobal('PublicKeyCredential', class {})
    invalidatePasskeys.mockReset()

    mockRequest.mockReset()
    mockRequest.mockImplementation(async (url: string) => {
      if (url !== STEP_UP_OPTIONS) throw new Error(`Unexpected request to ${url}`)

      return {
        data: {
          challengeKey: 'step-up-challenge',
          options: {
            challenge: 'BwgJ',
            rpId: 'baander.app',
            allowCredentials: [{ id: 'AQI', type: 'public-key' }],
            userVerification: 'required',
          },
        },
      }
    })

    getCredential.mockReset()
    getCredential.mockResolvedValue(assertion())
    Object.defineProperty(window.navigator, 'credentials', {
      configurable: true,
      value: { get: getCredential },
    })
  })

  afterEach(() => {
    cleanup()
    onConfirm.mockReset()
    useAuthStore.setState({ isAuthenticated: false, user: null })
    vi.unstubAllGlobals()
    vi.unstubAllEnvs()
  })

  it.each([
    ['without WebAuthn in the browser', () => vi.stubGlobal('PublicKeyCredential', undefined)],
    ['in the desktop app', () => vi.stubGlobal('BaanderElectron', { config: {} })],
    ['under mock auth', () => vi.stubEnv('VITE_MOCK_AUTH', 'true')],
  ])('offers no passkey %s', (_name, arrange) => {
    arrange()
    render(<Harness expose={() => {}} />)

    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Use a passkey instead' })).not.toBeInTheDocument()
  })

  it('tells a passkey-only account it cannot confirm where the browser cannot run a passkey', () => {
    vi.stubGlobal('PublicKeyCredential', undefined)
    signedInAs(PASSKEY_GUEST)
    render(<Harness expose={() => {}} />)

    expect(screen.getByText(
      'Passkeys cannot be used here, and this account has no password to confirm with instead. Open Bånder in a browser at its usual address.',
    )).toBeInTheDocument()
    expect(screen.queryByText('When you confirm, your device asks for your passkey.')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()
  })

  it('makes no change when the dialog goes away during the passkey prompt', async () => {
    signedInAs(PASSKEY_GUEST)
    const prompt = pending<Credential | null>()
    getCredential.mockReturnValue(prompt.promise)
    const user = userEvent.setup()
    const { unmount } = render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    await waitFor(() => expect(getCredential).toHaveBeenCalledOnce())
    unmount()
    await act(async () => { prompt.settle(assertion()) })

    expect(onConfirm).not.toHaveBeenCalled()
  })

  it('makes no change when the parent closes the dialog during the passkey prompt', async () => {
    signedInAs(PASSKEY_GUEST)
    const prompt = pending<Credential | null>()
    getCredential.mockReturnValue(prompt.promise)
    const user = userEvent.setup()
    let setOpenFromParent: (open: boolean) => void = () => {}
    render(<Harness expose={(setOpen) => { setOpenFromParent = setOpen }} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    await waitFor(() => expect(getCredential).toHaveBeenCalledOnce())
    act(() => setOpenFromParent(false))
    await act(async () => { prompt.settle(assertion()) })

    expect(onConfirm).not.toHaveBeenCalled()
  })

  it('keeps the keyboard focus on the proof the user switched to', async () => {
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    expect(screen.getByRole('button', { name: 'Confirm' })).toHaveFocus()

    await user.click(screen.getByRole('button', { name: 'Use your password instead' }))
    expect(screen.getByLabelText('Current password')).toHaveFocus()
  })

  it('says passkeys cannot be checked while the challenge store is down', async () => {
    mockRequest.mockRejectedValue(httpError(503, 'The passkey challenge store is unavailable.'))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Passkeys cannot be checked right now. Try again in a moment.')
    expect(getCredential).not.toHaveBeenCalled()
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeEnabled()
  })

  it('stays locked after too many passkey attempts when the user switches to the password', async () => {
    onConfirm.mockRejectedValue(rateLimited())
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Too many attempts. Try again later.')
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()

    await user.click(screen.getByRole('button', { name: 'Use your password instead' }))
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()
    expect(screen.getByRole('alert')).toHaveTextContent('Too many attempts. Try again later.')
  })

  it('offers no passkey to an account without one', () => {
    passkeyList.data = []
    render(<Harness expose={() => {}} />)

    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Use a passkey instead' })).not.toBeInTheDocument()
  })

  it('starts with the password and confirms with the passkey once the user switches to it', async () => {
    signedInAs({ ...MEMBER, totpEnabled: true })
    onConfirm.mockResolvedValue(true)
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)
    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(screen.getByLabelText('Authentication code')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))

    expect(screen.queryByLabelText('Current password')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Authentication code')).not.toBeInTheDocument()
    expect(screen.getByText('When you confirm, your device asks for your passkey.')).toBeInTheDocument()
    expect(mockRequest).not.toHaveBeenCalled()

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(mockRequest).toHaveBeenCalledExactlyOnceWith(STEP_UP_OPTIONS, expect.objectContaining({ method: 'POST' }))
    const publicKey = getCredential.mock.calls[0][0]?.publicKey
    expect(new Uint8Array(publicKey?.challenge as ArrayBuffer)).toEqual(new Uint8Array([7, 8, 9]))
    expect(new Uint8Array(publicKey?.allowCredentials?.[0].id as ArrayBuffer)).toEqual(new Uint8Array([1, 2]))
    expect(onConfirm).toHaveBeenCalledExactlyOnceWith({
      passkey: {
        challengeKey: 'step-up-challenge',
        response: {
          id: 'AQI',
          rawId: 'AQI',
          type: 'public-key',
          response: { clientDataJSON: 'Aw', authenticatorData: 'BA', signature: 'BQ', userHandle: 'Bg' },
        },
      },
    })
  })

  it('goes back to the password from the passkey', async () => {
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    await user.click(screen.getByRole('button', { name: 'Use your password instead' }))

    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Use a passkey instead' })).toBeInTheDocument()
  })

  it('shows a passkey-only account the passkey proof and no password field', async () => {
    signedInAs(PASSKEY_GUEST)
    onConfirm.mockResolvedValue(true)
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    expect(screen.queryByLabelText('Current password')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Use your password instead' })).not.toBeInTheDocument()
    expect(screen.getByText('When you confirm, your device asks for your passkey.')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    await waitFor(() => expect(onConfirm).toHaveBeenCalledOnce())
    expect(onConfirm.mock.calls[0][0]).toMatchObject({ passkey: { challengeKey: 'step-up-challenge' } })
  })

  it('shows the password form until the profile says whether the account holds a password', () => {
    passkeyList.data = []
    signedInAs({ publicId: 'usr_guest', name: 'Cleo', email: '', roles: ['ROLE_USER'], guest: true })
    render(<Harness expose={() => {}} />)

    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(screen.queryByText('When you confirm, your device asks for your passkey.')).not.toBeInTheDocument()
  })

  it('keeps the dialog open and quiet when the prompt is closed', async () => {
    signedInAs(PASSKEY_GUEST)
    getCredential.mockRejectedValue(new DOMException('The operation was cancelled.', 'NotAllowedError'))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    await waitFor(() => expect(screen.getByRole('button', { name: 'Confirm' })).toBeEnabled())
    expect(screen.getByRole('dialog', { name: 'Confirm change' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled()
    expect(onConfirm).not.toHaveBeenCalled()
  })

  it('shows the step-up failure when the server refuses the passkey', async () => {
    signedInAs(PASSKEY_GUEST)
    onConfirm.mockRejectedValue(stepUpRefusal())
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The passkey was not accepted. Try again with a passkey saved for this account.')
    expect(screen.getByRole('dialog', { name: 'Confirm change' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeEnabled()
  })

  it('says passkeys cannot be used at an address the browser refuses', async () => {
    signedInAs(PASSKEY_GUEST)
    getCredential.mockRejectedValue(new DOMException('The relying party ID is not a registrable domain suffix.', 'SecurityError'))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Passkeys cannot be used at this address. Open Bånder at its usual address and try again.',
    )
    expect(onConfirm).not.toHaveBeenCalled()
  })

  it('goes back to the password when the account has no passkey after all, and reads the passkeys again', async () => {
    mockRequest.mockRejectedValue(httpError(409, 'No passkey.', 'no_passkey'))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This account has no passkey. Confirm with your password instead.')
    expect(screen.getByLabelText('Current password')).toBeInTheDocument()
    expect(invalidatePasskeys).toHaveBeenCalledOnce()
    expect(getCredential).not.toHaveBeenCalled()
  })

  it('tells a passkey-only account without a passkey left that it cannot confirm', async () => {
    signedInAs(PASSKEY_GUEST)
    mockRequest.mockRejectedValue(httpError(409, 'No passkey.', 'no_passkey'))
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'This account has no passkey and no password left to confirm with. Ask the server’s administrator for a new setup link.',
    )
    expect(screen.queryByLabelText('Current password')).not.toBeInTheDocument()
  })

  it('stays locked after too many attempts when the user switches to the other proof', async () => {
    onConfirm.mockRejectedValue(rateLimited())
    const user = userEvent.setup()
    render(<Harness expose={() => {}} />)

    await user.type(screen.getByLabelText('Current password'), 'current-password')
    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    await waitFor(() => expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled())

    await user.click(screen.getByRole('button', { name: 'Use a passkey instead' }))
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()
    expect(screen.getByRole('alert')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Use your password instead' }))
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()
  })
})
