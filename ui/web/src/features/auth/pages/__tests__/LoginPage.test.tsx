import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { createMemoryRouter, Navigate, RouterProvider } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { useAuthStore } from '../../stores/auth-store'
import { LoginPage } from '../LoginPage'
import { VerifyEmailPage } from '../VerifyEmailPage'

vi.mock('../../stores/auth-store', async () => {
  const { create } = await import('zustand')
  return { useAuthStore: create(() => ({ isAuthenticated: false, isLoading: false, login: vi.fn(), loginWithPasskey: vi.fn() })) }
})

vi.mock('@/shared/api-client/axios-instance', () => ({ customInstance: vi.fn() }))

const login = vi.fn<ReturnType<typeof useAuthStore.getState>['login']>()
const loginWithPasskey = vi.fn<ReturnType<typeof useAuthStore.getState>['loginWithPasskey']>()
const routers: ReturnType<typeof createMemoryRouter>[] = []

beforeEach(() => {
  login.mockReset()
  loginWithPasskey.mockReset()
  useAuthStore.setState({ isAuthenticated: false, isLoading: false, login, loginWithPasskey })
})
afterEach(() => {
  cleanup()
  routers.splice(0).forEach(router => router.dispose())
})

function mount(state?: unknown) {
  const router = createMemoryRouter([
    { path: '/login', element: <LoginPage /> },
    { path: '/', element: <Navigate to="/music" replace /> },
    { path: '/music', element: <p>Home destination</p> },
    { path: '/music/albums', element: <p>Albums destination</p> },
    { path: '/device', element: <p>Device destination</p> },
  ], { initialEntries: [{ pathname: '/login', state }] })
  routers.push(router)
  render(<ThemeProvider theme={resolveTheme('dark', 'violet')}><RouterProvider router={router} /></ThemeProvider>)
  return router
}

async function submit() {
  const user = userEvent.setup()
  await user.type(screen.getByLabelText('Email'), 'login@baander.app')
  await user.type(screen.getByLabelText('Password'), 'test-password')
  await user.click(screen.getByRole('button', { name: 'Log in' }))
}

function pendingPersistence() {
  let resolve!: () => void
  const promise = new Promise<void>(done => { resolve = done })
  login.mockReturnValue(promise)
  return resolve
}

function refusal(code: string, message: string, status = 400) {
  return new AxiosError('Refused', undefined, undefined, undefined, {
    data: { error: { code, message } }, status, statusText: 'Refused', headers: {},
    config: { headers: new AxiosHeaders() },
  })
}

describe('login navigation ownership', () => {
  it('keeps the home destination when persistence finishes after authentication exposed it', async () => {
    const finishPersistence = pendingPersistence()
    const router = mount()
    await submit()
    act(() => { useAuthStore.setState({ isAuthenticated: true }) })
    await screen.findByText('Home destination')
    await act(async () => { finishPersistence() })
    await waitFor(() => expect(router.state.location.pathname).toBe('/music'))
    expect(screen.getByText('Home destination')).toBeInTheDocument()
  })

  it.each([
    ['default destination', undefined, 'Home destination'],
    ['guarded destination', { from: { pathname: '/device', search: '?user_code=BCDF-GHJK', hash: '#top' } }, 'Device destination'],
  ])('does not overwrite later navigation from the %s when persistence settles', async (_name, state, destination) => {
    const finishPersistence = pendingPersistence()
    const router = mount(state)
    await submit()
    act(() => { useAuthStore.setState({ isAuthenticated: true }) })
    await screen.findByText(String(destination))
    if (state) {
      expect(router.state.location.search).toBe('?user_code=BCDF-GHJK')
      expect(router.state.location.hash).toBe('#top')
    }
    await act(() => router.navigate('/music/albums'))
    await screen.findByText('Albums destination')
    await act(async () => { finishPersistence() })
    expect(router.state.location.pathname).toBe('/music/albums')
    expect(screen.getByText('Albums destination')).toBeInTheDocument()
  })

  it('keeps the form available for a required second factor and redirects only after authentication', async () => {
    login.mockRejectedValueOnce(refusal('AUTH_TOTP_REQUIRED', 'Enter your code.'))
    const router = mount({ from: { pathname: '/device', search: '?user_code=BCDF-GHJK', hash: '' } })
    await submit()
    const code = await screen.findByLabelText('Authentication code')
    expect(router.state.location.pathname).toBe('/login')
    login.mockImplementationOnce(async () => { useAuthStore.setState({ isAuthenticated: true }) })
    await userEvent.type(code, '123456')
    await userEvent.click(screen.getByRole('button', { name: 'Log in' }))
    await screen.findByText('Device destination')
    expect(login).toHaveBeenLastCalledWith('login@baander.app', 'test-password', '123456', '')
    expect(router.state.location.search).toBe('?user_code=BCDF-GHJK')
  })

  it('focuses the code field when the account asks for a second factor', async () => {
    login.mockRejectedValueOnce(refusal('AUTH_TOTP_REQUIRED', 'Enter your code.', 401))
    mount()
    await submit()
    const code = await screen.findByLabelText('Authentication code')
    expect(code).toHaveFocus()
    expect(screen.queryByText('Enter your code.')).not.toBeInTheDocument()
  })

  it('clears a rejected or already used code and says to wait for the next one', async () => {
    login.mockRejectedValueOnce(refusal('AUTH_TOTP_REQUIRED', 'Enter your code.', 401))
    mount()
    await submit()
    const code = await screen.findByLabelText('Authentication code')
    login.mockRejectedValueOnce(refusal('AUTH_INVALID_CREDENTIALS', 'Invalid credentials.', 401))
    await userEvent.type(code, '123456')
    await userEvent.click(screen.getByRole('button', { name: 'Log in' }))
    await screen.findByText('That code was not accepted. Wait for the next code and try again.')
    expect(screen.getByLabelText('Authentication code')).toHaveValue('')
    expect(screen.queryByText('Invalid credentials.')).not.toBeInTheDocument()
  })

  it('answers a throttled login with one message and no account detail', async () => {
    login.mockRejectedValueOnce(refusal('429', 'Too many requests for login@baander.app.', 429))
    mount()
    await submit()
    await screen.findByText('Too many sign-in attempts. Wait a minute and try again.')
    expect(screen.queryByText(/login@baander\.app/)).not.toBeInTheDocument()
  })

  it('preserves credentials and remains on login after a rejected password', async () => {
    login.mockRejectedValueOnce(refusal('AUTH_INVALID_CREDENTIALS', 'Wrong credentials.'))
    const router = mount()
    await submit()
    await screen.findByText('Wrong credentials.')
    expect(router.state.location.pathname).toBe('/login')
    expect(screen.getByLabelText('Email')).toHaveValue('login@baander.app')
    expect(screen.getByLabelText('Password')).toHaveValue('test-password')
  })

  it('does not authenticate a honeypot submission', async () => {
    mount()
    fireEvent.change(document.getElementById('username')!, { target: { value: 'bot' } })
    await submit()
    expect(login).not.toHaveBeenCalled()
  })

  it('links the desktop sign-in screen to its offline downloads', () => {
    vi.stubGlobal('BaanderElectron', { downloads: {} })
    try {
      mount()
      expect(screen.getByRole('link', { name: 'Open downloads' })).toHaveAttribute('href', '/downloads')
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('shows no downloads link in a browser without the desktop bridge', () => {
    mount()
    expect(screen.queryByRole('link', { name: 'Open downloads' })).not.toBeInTheDocument()
  })
})

describe('returning to a verification link', () => {
  const token = '7d1e4b9a2c6f0e3d8b5a1c9e4f7a2d6b7d1e4b9a2c6f0e3d8b5a1c9e4f7a2d6b'

  afterEach(() => {
    vi.mocked(customInstance).mockReset()
  })

  it('redeems the link once a signed-out visitor has signed in', async () => {
    useAuthStore.setState({ user: null })
    vi.mocked(customInstance).mockImplementation(async (url: string) => url === '/api/auth/email/verify'
      ? { data: { message: 'Email verified.', emailChanged: false } }
      : { data: {} })
    login.mockImplementationOnce(async () => {
      useAuthStore.setState({ isAuthenticated: true })
    })
    const router = createMemoryRouter([
      { path: '/login', element: <LoginPage /> },
      { path: '/verify-email', element: <VerifyEmailPage /> },
    ], { initialEntries: [`/verify-email#token=${token}`] })
    routers.push(router)
    render(<ThemeProvider theme={resolveTheme('dark', 'violet')}><RouterProvider router={router} /></ThemeProvider>)

    expect(customInstance).not.toHaveBeenCalled()
    await userEvent.click(await screen.findByRole('link', { name: 'Log in' }))
    await submit()

    expect(await screen.findByText('Your email address is verified.')).toBeInTheDocument()
    expect(vi.mocked(customInstance).mock.calls.filter(([url]) => url === '/api/auth/email/verify')).toEqual([
      ['/api/auth/email/verify', expect.objectContaining({ body: JSON.stringify({ token }) })],
    ])
    expect(router.state.location.pathname).toBe('/verify-email')
    expect(router.state.location.hash).toBe('')
  })
})

describe('passkey sign-in', () => {
  const AUTHENTICATE_OPTIONS = '/api/auth/passkey/authenticate/options'
  const PASSKEY_BUTTON = 'Sign in with a passkey'
  const getCredential = vi.fn<(options?: CredentialRequestOptions) => Promise<Credential | null>>()

  function assertion(): PublicKeyCredential {
    const bytes = (value: number) => new Uint8Array([value]).buffer

    return {
      id: 'AQ',
      rawId: bytes(1),
      type: 'public-key',
      response: {
        clientDataJSON: bytes(2),
        authenticatorData: bytes(3),
        signature: bytes(4),
        userHandle: bytes(5),
      },
    } as unknown as PublicKeyCredential
  }

  function promptWaiting() {
    let finish!: (credential: Credential | null) => void
    getCredential.mockReturnValue(new Promise((resolve) => {
      finish = resolve
    }))

    return finish
  }

  beforeEach(() => {
    // jsdom has no WebAuthn; a browser that can run the ceremony defines the constructor.
    vi.stubGlobal('PublicKeyCredential', class {})
    vi.mocked(customInstance).mockImplementation(async (url: string) => {
      if (url !== AUTHENTICATE_OPTIONS) throw new Error(`Unexpected request to ${url}`)

      return {
        data: {
          challengeKey: 'challenge-key-1',
          options: { challenge: 'AQID', rpId: 'baander.app', allowCredentials: [] },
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
    vi.mocked(customInstance).mockReset()
    vi.unstubAllGlobals()
    vi.unstubAllEnvs()
  })

  it('offers the passkey beside the password form, which keeps the only button named Log in', () => {
    mount()

    expect(screen.getByRole('button', { name: PASSKEY_BUTTON })).toBeEnabled()
    expect(screen.getByRole('button', { name: PASSKEY_BUTTON })).toHaveAttribute('type', 'button')
    expect(screen.getAllByRole('button', { name: /log in/i })).toHaveLength(1)
    expect(screen.getByRole('button', { name: 'Log in' })).toHaveAttribute('type', 'submit')
  })

  it.each([
    ['without WebAuthn in the browser', () => vi.stubGlobal('PublicKeyCredential', undefined)],
    ['in the desktop app', () => vi.stubGlobal('BaanderElectron', { config: {} })],
    ['under mock auth', () => vi.stubEnv('VITE_MOCK_AUTH', 'true')],
  ])('offers no passkey %s', (_name, arrange) => {
    arrange()
    mount()

    expect(screen.getByRole('button', { name: 'Log in' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: PASSKEY_BUTTON })).not.toBeInTheDocument()
  })

  it('signs in with the passkey and lands on the return path', async () => {
    loginWithPasskey.mockImplementationOnce(async () => {
      useAuthStore.setState({ isAuthenticated: true })
    })
    const router = mount({ from: { pathname: '/device', search: '?user_code=BCDF-GHJK', hash: '' } })

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    await screen.findByText('Device destination')
    expect(router.state.location.search).toBe('?user_code=BCDF-GHJK')
    expect(loginWithPasskey).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ challengeKey: 'challenge-key-1' }))
    expect(login).not.toHaveBeenCalled()
  })

  it('shows nothing when the prompt is closed and leaves the form usable', async () => {
    getCredential.mockRejectedValue(new DOMException('The operation was cancelled.', 'NotAllowedError'))
    mount()

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    await waitFor(() => expect(screen.getByRole('button', { name: PASSKEY_BUTTON })).toBeEnabled())
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Log in' })).toBeEnabled()
    expect(loginWithPasskey).not.toHaveBeenCalled()
  })

  it('says passkeys cannot be used at an address the browser refuses', async () => {
    getCredential.mockRejectedValue(new DOMException('The relying party ID is not a registrable domain suffix.', 'SecurityError'))
    mount()

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Passkeys cannot be used at this address. Open Bånder at its usual address, or log in with your password.',
    )
  })

  it('shows a refused passkey as a failed sign-in and stays on the login page', async () => {
    loginWithPasskey.mockRejectedValueOnce(refusal('AUTH_INVALID_CREDENTIALS', 'Invalid credentials.', 401))
    const router = mount()

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Invalid credentials.')
    expect(router.state.location.pathname).toBe('/login')
  })

  it('disables the password sign-in while the passkey prompt is open', async () => {
    const finishPrompt = promptWaiting()
    mount()

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    expect(screen.getByRole('button', { name: 'Signing in…' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Log in' })).toBeDisabled()
    await act(async () => {
      finishPrompt(null)
    })
    expect(screen.getByRole('button', { name: PASSKEY_BUTTON })).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Log in' })).toBeEnabled()
  })

  it('disables the passkey while the password sign-in runs', async () => {
    login.mockImplementationOnce(() => {
      useAuthStore.setState({ isLoading: true })
      return new Promise(() => {})
    })
    mount()

    await submit()

    expect(screen.getByRole('button', { name: PASSKEY_BUTTON })).toBeDisabled()
  })

  it('replaces a password error with a passkey error, and the reverse', async () => {
    login.mockRejectedValue(refusal('AUTH_INVALID_CREDENTIALS', 'Wrong credentials.'))
    loginWithPasskey.mockRejectedValue(refusal('AUTH_INVALID_CREDENTIALS', 'Invalid credentials.', 401))
    mount()

    await submit()
    expect(await screen.findByRole('alert')).toHaveTextContent('Wrong credentials.')

    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Invalid credentials.'))
    expect(screen.queryByText('Wrong credentials.')).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Log in' }))
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Wrong credentials.'))
    expect(screen.queryByText('Invalid credentials.')).not.toBeInTheDocument()
  })

  it('clears an earlier error when a passkey prompt is then cancelled', async () => {
    login.mockRejectedValueOnce(refusal('AUTH_INVALID_CREDENTIALS', 'Wrong credentials.'))
    getCredential.mockRejectedValue(new DOMException('The operation was cancelled.', 'NotAllowedError'))
    mount()

    await submit()
    await screen.findByRole('alert')
    await userEvent.click(screen.getByRole('button', { name: PASSKEY_BUTTON }))

    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
  })
})
