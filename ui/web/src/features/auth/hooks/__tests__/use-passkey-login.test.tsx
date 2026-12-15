import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import { httpError } from '../../pages/__tests__/auth-page-test-utils'
import { useAuthStore } from '../../stores/auth-store'
import { usePasskeyLogin } from '../use-passkey-login'

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))

vi.mock('../../stores/auth-store', async () => {
  const { create } = await import('zustand')

  return {
    useAuthStore: create(() => ({
      loginWithPasskey: vi.fn(),
    })),
  }
})

const AUTHENTICATE_OPTIONS = '/api/auth/passkey/authenticate/options'

const mockRequest = vi.mocked(customInstance)
const getCredential = vi.fn<(options?: CredentialRequestOptions) => Promise<Credential | null>>()
const loginWithPasskey = vi.fn<ReturnType<typeof useAuthStore.getState>['loginWithPasskey']>()

function bytes(...values: number[]): ArrayBuffer {
  return new Uint8Array(values).buffer
}

/** The options answer: the challenge key beside the request options, as the server sends them. */
function authenticationOptions() {
  return {
    data: {
      challengeKey: 'challenge-key-1',
      options: {
        challenge: 'AQID',
        rpId: 'baander.app',
        allowCredentials: [],
        userVerification: 'preferred',
        timeout: 300000,
      },
    },
  }
}

function assertion(): PublicKeyCredential {
  return {
    id: 'BAUG',
    rawId: bytes(4, 5, 6),
    type: 'public-key',
    response: {
      clientDataJSON: bytes(7),
      authenticatorData: bytes(8),
      signature: bytes(9),
      userHandle: bytes(10),
    },
  } as unknown as PublicKeyCredential
}

function pending<T>() {
  let settle!: (value: T) => void
  const promise = new Promise<T>((resolve) => {
    settle = resolve
  })

  return { promise, settle }
}

describe('usePasskeyLogin', () => {
  beforeEach(() => {
    mockRequest.mockReset()
    mockRequest.mockImplementation(async (url: string) => {
      if (url !== AUTHENTICATE_OPTIONS) throw new Error(`Unexpected request to ${url}`)

      return authenticationOptions()
    })

    getCredential.mockReset()
    getCredential.mockResolvedValue(assertion())
    Object.defineProperty(window.navigator, 'credentials', {
      configurable: true,
      value: { get: getCredential },
    })

    loginWithPasskey.mockReset()
    loginWithPasskey.mockResolvedValue(undefined)
    useAuthStore.setState({ loginWithPasskey })
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('asks for a passkey with the server\'s options and signs in with the assertion', async () => {
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBeNull()
    expect(mockRequest).toHaveBeenCalledExactlyOnceWith(AUTHENTICATE_OPTIONS, expect.objectContaining({ method: 'POST' }))
    const publicKey = getCredential.mock.calls[0][0]?.publicKey
    expect(new Uint8Array(publicKey?.challenge as ArrayBuffer)).toEqual(new Uint8Array([1, 2, 3]))
    expect(publicKey?.rpId).toBe('baander.app')
    expect(publicKey?.allowCredentials).toEqual([])
    expect(loginWithPasskey).toHaveBeenCalledExactlyOnceWith({
      challengeKey: 'challenge-key-1',
      response: {
        id: 'BAUG',
        rawId: 'BAUG',
        type: 'public-key',
        response: {
          clientDataJSON: 'Bw',
          authenticatorData: 'CA',
          signature: 'CQ',
          userHandle: 'Cg',
        },
      },
    })
  })

  it('is pending from the options request until the session has started', async () => {
    const prompt = pending<Credential | null>()
    const session = pending<void>()
    getCredential.mockReturnValue(prompt.promise)
    loginWithPasskey.mockReturnValue(session.promise)
    const { result } = renderHook(() => usePasskeyLogin())
    expect(result.current.pending).toBe(false)

    let signIn!: Promise<string | null>
    act(() => {
      signIn = result.current.signIn()
    })
    expect(result.current.pending).toBe(true)

    await act(async () => {
      prompt.settle(assertion())
    })
    expect(loginWithPasskey).toHaveBeenCalledOnce()
    expect(result.current.pending).toBe(true)

    await act(async () => {
      session.settle()
      await signIn
    })
    expect(result.current.pending).toBe(false)
  })

  it('does not sign in when the login page goes away during the prompt', async () => {
    const prompt = pending<Credential | null>()
    getCredential.mockReturnValue(prompt.promise)
    const { result, unmount } = renderHook(() => usePasskeyLogin())

    let signIn!: Promise<string | null>
    act(() => {
      signIn = result.current.signIn()
    })
    await act(async () => {
      await vi.waitFor(() => expect(getCredential).toHaveBeenCalledOnce())
    })
    unmount()
    await act(async () => {
      prompt.settle(assertion())
      await signIn
    })

    expect(loginWithPasskey).not.toHaveBeenCalled()
  })

  it('ignores a second click while a sign-in runs', async () => {
    const prompt = pending<Credential | null>()
    getCredential.mockReturnValue(prompt.promise)
    const { result } = renderHook(() => usePasskeyLogin())

    let first!: Promise<string | null>
    let second!: Promise<string | null>
    act(() => {
      first = result.current.signIn()
      second = result.current.signIn()
    })

    await expect(second).resolves.toBeNull()
    await act(async () => {
      prompt.settle(assertion())
      await first
    })
    expect(mockRequest).toHaveBeenCalledOnce()
    expect(loginWithPasskey).toHaveBeenCalledOnce()
  })

  it('treats a closed prompt as a cancel: nothing to show and no sign-in', async () => {
    getCredential.mockRejectedValue(new DOMException('The operation was cancelled.', 'NotAllowedError'))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBeNull()
    expect(loginWithPasskey).not.toHaveBeenCalled()
    expect(result.current.pending).toBe(false)
  })

  it('treats a prompt that ended without a passkey as a cancel', async () => {
    getCredential.mockResolvedValue(null)
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBeNull()
    expect(loginWithPasskey).not.toHaveBeenCalled()
  })

  it('says passkeys cannot be used at an address the browser refuses the ceremony on', async () => {
    getCredential.mockRejectedValue(new DOMException('The relying party ID is not a registrable domain suffix.', 'SecurityError'))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBe('Passkeys cannot be used at this address. Open Bånder at its usual address, or log in with your password.')
    expect(loginWithPasskey).not.toHaveBeenCalled()
  })

  it('shows the server\'s refusal of the passkey', async () => {
    loginWithPasskey.mockRejectedValue(httpError(401, 'This account has been disabled.'))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBe('This account has been disabled.')
    expect(result.current.pending).toBe(false)
  })

  it('answers a throttled request with the sign-in limit message', async () => {
    mockRequest.mockRejectedValue(httpError(429, 'Too many requests.', { 'retry-after': '120' }))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBe('Too many sign-in attempts. Wait a minute and try again.')
    expect(getCredential).not.toHaveBeenCalled()
  })

  it('says passkey sign-in is unavailable while the challenge store is down', async () => {
    mockRequest.mockRejectedValue(httpError(503, 'The passkey challenge store is unavailable.', { 'retry-after': '1' }))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBe('Passkey sign-in is unavailable right now. Try again in a moment, or log in with your password.')
  })

  it('falls back to a general failure for anything else', async () => {
    getCredential.mockRejectedValue(new DOMException('The authenticator failed.', 'UnknownError'))
    const { result } = renderHook(() => usePasskeyLogin())

    let failure: string | null | undefined
    await act(async () => {
      failure = await result.current.signIn()
    })

    expect(failure).toBe('You were not signed in with a passkey. Try again, or log in with your password.')
  })
})
