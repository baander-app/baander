import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { UserResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { AccountManagement } from '../AccountManagement'

vi.mock('@/shared/api-client/axios-instance', () => ({
  customInstance: vi.fn(),
}))

const mockRequest = vi.mocked(customInstance)

const VERIFIED_AT = '2026-10-01T09:30:00+00:00'

function profile(overrides: Partial<UserResource> = {}): UserResource {
  return {
    publicId: 'usr_member',
    name: 'Member',
    email: 'member@baander.app',
    emailVerifiedAt: VERIFIED_AT,
    createdAt: '2026-10-01T09:00:00+00:00',
    roles: ['ROLE_USER'],
    totpEnabled: false,
    hasPassword: true,
    guest: false,
    guestExpiresAt: null,
    pendingEmail: null,
    ...overrides,
  }
}

/** Signs in a user in the store and makes /api/auth/me return the same profile. */
function signIn(user: UserResource) {
  useAuthStore.setState({
    accessToken: 'access',
    refreshToken: 'refresh',
    isAuthenticated: true,
    user: {
      publicId: user.publicId,
      name: user.name,
      email: user.email ?? '',
      roles: user.roles,
      emailVerifiedAt: user.emailVerifiedAt,
    },
  })
  mockRequest.mockImplementation(async (url: string) => {
    if (url === '/api/auth/me') return { data: user }

    throw new Error(`Unexpected request to ${url}`)
  })
}

function httpError(status: number, message: string, headers: Record<string, string> = {}, details?: Record<string, unknown>) {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: status, message, ...(details ? { details } : {}) } },
    status,
    statusText: 'Error',
    headers,
    config,
  })
}

function renderAccount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <AccountManagement />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

/** Waits until the profile read on mount has been applied. */
async function waitForProfileRefresh() {
  await waitFor(() => expect(mockRequest).toHaveBeenCalledWith('/api/auth/me', expect.anything()))
}

async function saveAccountChange(kind: 'email' | 'password') {
  const user = userEvent.setup()
  renderAccount()
  await user.click(screen.getAllByRole('button', { name: 'Change' })[kind === 'email' ? 0 : 1])

  if (kind === 'email') {
    await user.clear(screen.getByLabelText('New email'))
    await user.type(screen.getByLabelText('New email'), 'updated@baander.app')
    await user.type(screen.getByLabelText('Current password'), 'current-password')
    if (useAuthStore.getState().user?.totpEnabled) await user.type(screen.getByLabelText('Authentication code'), '123456')
  } else {
    await user.type(screen.getByLabelText('New password'), 'new-password')
    await user.type(screen.getByLabelText('Confirm new password'), 'new-password')
    await user.type(screen.getByLabelText('Current password'), 'current-password')
    if (useAuthStore.getState().user?.totpEnabled) await user.type(screen.getByLabelText('Authentication code'), '123456')
  }

  await user.click(screen.getByRole('button', { name: 'Save' }))
}

/** Routes a PUT of the account change at this path through the generated client and anything else to /me. */
function answerAccountChange(path: '/api/auth/me/email' | '/api/auth/me/password', answer: () => Promise<unknown>) {
  const me = mockRequest.getMockImplementation()
  mockRequest.mockImplementation(async (url: string, init: RequestInit) => {
    if (url === path) return answer()

    return me ? me(url, init) : undefined
  })
}

function answerEmailChange(answer: () => Promise<unknown>) {
  answerAccountChange('/api/auth/me/email', answer)
}

function answerPasswordChange(answer: () => Promise<unknown>) {
  answerAccountChange('/api/auth/me/password', answer)
}

describe('AccountManagement', () => {
  beforeEach(() => {
    mockRequest.mockReset()
    signIn(profile())
  })

  afterEach(() => {
    cleanup()
    useAuthStore.setState({ accessToken: null, refreshToken: null, user: null, isAuthenticated: false })
  })

  describe('account change failures', () => {
    it('shows the nested backend message after a failed email save', async () => {
      answerEmailChange(() => Promise.reject(httpError(422, 'The request is invalid.')))

      await saveAccountChange('email')

      expect(await screen.findByText('The request is invalid.')).toBeInTheDocument()
      expect(screen.getByRole('dialog', { name: 'Change email' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/email', expect.objectContaining({
        method: 'PUT',
        body: JSON.stringify({ email: 'updated@baander.app', currentPassword: 'current-password' }),
      }))
      expect(screen.queryByText('Failed to change email.')).not.toBeInTheDocument()
    })

    it('shows the nested backend message after a failed password save', async () => {
      answerPasswordChange(() => Promise.reject(httpError(422, 'Password must be at least 8 characters.')))

      await saveAccountChange('password')

      expect(await screen.findByText('Password must be at least 8 characters.')).toBeInTheDocument()
      expect(screen.getByRole('dialog', { name: 'Change password' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/password', expect.objectContaining({
        method: 'PUT',
        body: JSON.stringify({ newPassword: 'new-password', currentPassword: 'current-password' }),
      }))
      expect(screen.queryByText('Failed to change password.')).not.toBeInTheDocument()
    })

    it('keeps the email fallback for an unstructured failure', async () => {
      answerEmailChange(() => Promise.reject(new Error('Network unavailable')))

      await saveAccountChange('email')

      expect(await screen.findByText('Failed to change email.')).toBeInTheDocument()
      expect(screen.getByRole('dialog', { name: 'Change email' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
    })

    it('keeps the password fallback for an unstructured failure', async () => {
      answerPasswordChange(() => Promise.reject(new Error('Network unavailable')))

      await saveAccountChange('password')

      expect(await screen.findByText('Failed to change password.')).toBeInTheDocument()
      expect(screen.getByRole('dialog', { name: 'Change password' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
    })
  })

  describe('step-up for a password change', () => {
    it('asks for a code only when TOTP is on, and says other devices and apps sign out', async () => {
      const user = userEvent.setup()
      renderAccount()
      await waitForProfileRefresh()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[1])

      const dialog = screen.getByRole('dialog', { name: 'Change password' })
      expect(dialog).toHaveTextContent('This signs you out on your other devices and apps.')
      expect(within(dialog).getByLabelText('Current password')).toHaveAttribute('autocomplete', 'current-password')
      expect(within(dialog).queryByLabelText('Authentication code')).not.toBeInTheDocument()
      await user.click(screen.getByRole('button', { name: 'Cancel' }))

      signIn(profile({ totpEnabled: true }))
      renderAccount()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[1])

      expect(screen.getByLabelText('Authentication code')).toHaveAttribute('autocomplete', 'one-time-code')
    })

    it('submits the password and the code with the new password', async () => {
      signIn(profile({ totpEnabled: true }))
      answerPasswordChange(async () => ({ data: { message: 'Password changed.' } }))

      await saveAccountChange('password')

      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Change password' })).not.toBeInTheDocument())
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/password', expect.objectContaining({
        method: 'PUT',
        body: JSON.stringify({ newPassword: 'new-password', currentPassword: 'current-password', totpCode: '123456' }),
      }))
    })

    it('keeps the new password and clears the password and code when they are wrong', async () => {
      signIn(profile({ totpEnabled: true }))
      answerPasswordChange(() => Promise.reject(httpError(422, 'The password or code is incorrect.', {}, { reason: 'step_up_failed' })))

      await saveAccountChange('password')

      expect(await screen.findByRole('alert')).toHaveTextContent('The password or code was not accepted. Check what you entered and try again.')
      expect(screen.getByLabelText('Current password')).toHaveValue('')
      expect(screen.getByLabelText('Authentication code')).toHaveValue('')
      expect(screen.getByLabelText('New password')).toHaveValue('new-password')
    })

    it('sends nothing while the confirmation differs from the new password', async () => {
      const user = userEvent.setup()
      renderAccount()
      await waitForProfileRefresh()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[1])

      await user.type(screen.getByLabelText('New password'), 'new-password')
      await user.type(screen.getByLabelText('Confirm new password'), 'other-password')
      await user.type(screen.getByLabelText('Current password'), 'current-password')
      await user.click(screen.getByRole('button', { name: 'Save' }))

      expect(screen.getByLabelText('Confirm new password')).toBeInvalid()
      expect(screen.getByLabelText('Current password')).toHaveValue('current-password')
      expect(mockRequest).not.toHaveBeenCalledWith('/api/auth/me/password', expect.anything())
    })
  })

  describe('a password for an account that has none', () => {
    afterEach(() => {
      vi.unstubAllGlobals()
    })

    it('reads the profile again once the account has set one', async () => {
      let current = profile({ guest: true, hasPassword: false })
      signIn(current)
      // jsdom has no WebAuthn; a browser that can run the ceremony defines the constructor.
      vi.stubGlobal('PublicKeyCredential', class {})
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
      mockRequest.mockImplementation(async (url: string) => {
        switch (url) {
          case '/api/auth/me':
            return { data: current }
          case '/api/auth/passkey/step-up/options':
            return { data: { challengeKey: 'step-up-challenge', options: { challenge: 'BwgJ', rpId: 'baander.app', allowCredentials: [], userVerification: 'required' } } }
          case '/api/auth/me/password':
            current = { ...current, hasPassword: true }
            return { data: { message: 'Password changed.' } }
          default:
            throw new Error(`Unexpected request to ${url}`)
        }
      })
      const user = userEvent.setup()
      renderAccount()
      await waitFor(() => expect(useAuthStore.getState().user?.hasPassword).toBe(false))

      await user.click(screen.getAllByRole('button', { name: 'Change' })[1])
      await user.type(screen.getByLabelText('New password'), 'new-password')
      await user.type(screen.getByLabelText('Confirm new password'), 'new-password')
      await user.click(screen.getByRole('button', { name: 'Save' }))

      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Change password' })).not.toBeInTheDocument())
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/password', expect.objectContaining({ method: 'PUT' }))
      expect(useAuthStore.getState().user?.hasPassword).toBe(true)
    })
  })

  describe('step-up for an email change', () => {
    it('asks for a code only when TOTP is on', async () => {
      const user = userEvent.setup()
      renderAccount()
      await waitForProfileRefresh()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[0])

      expect(screen.getByLabelText('Current password')).toHaveAttribute('autocomplete', 'current-password')
      expect(screen.queryByLabelText('Authentication code')).not.toBeInTheDocument()
      await user.click(screen.getByRole('button', { name: 'Cancel' }))

      signIn(profile({ totpEnabled: true }))
      renderAccount()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[0])

      expect(screen.getByLabelText('Authentication code')).toHaveAttribute('autocomplete', 'one-time-code')
    })

    it('submits the password and the code with the new address', async () => {
      signIn(profile({ totpEnabled: true }))
      answerEmailChange(async () => ({ data: { message: 'Check the new address for a link to confirm the change.' } }))

      await saveAccountChange('email')

      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Change email' })).not.toBeInTheDocument())
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/email', expect.objectContaining({
        method: 'PUT',
        body: JSON.stringify({ email: 'updated@baander.app', currentPassword: 'current-password', totpCode: '123456' }),
      }))
    })

    it('keeps the dialog open and clears the fields when the password or code is wrong', async () => {
      signIn(profile({ totpEnabled: true }))
      answerEmailChange(() => Promise.reject(httpError(422, 'The password or code is incorrect.', {}, { reason: 'step_up_failed' })))

      await saveAccountChange('email')

      expect(await screen.findByRole('alert')).toHaveTextContent('The password or code was not accepted. Check what you entered and try again.')
      expect(screen.getByRole('dialog', { name: 'Change email' })).toBeInTheDocument()
      expect(screen.getByLabelText('Current password')).toHaveValue('')
      expect(screen.getByLabelText('Authentication code')).toHaveValue('')
      expect(screen.getByLabelText('New email')).toHaveValue('updated@baander.app')
      expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
    })

    it('stops further attempts after too many', async () => {
      answerEmailChange(() => Promise.reject(httpError(429, 'Too many attempts. Try again later.', { 'retry-after': '600' })))

      await saveAccountChange('email')

      expect(await screen.findByRole('alert')).toHaveTextContent('Too many attempts. Try again later.')
      expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled()
    })

    it('offers the verification email in place of the prompt for an unverified address', async () => {
      answerEmailChange(() => Promise.reject(httpError(422, 'Verify your email address first.', {}, { reason: 'email_unverified' })))

      await saveAccountChange('email')

      const dialog = await screen.findByRole('dialog', { name: 'Change email' })
      expect(within(dialog).getByRole('button', { name: 'Resend verification email' })).toBeInTheDocument()
      expect(within(dialog).queryByLabelText('Current password')).not.toBeInTheDocument()
    })
  })

  describe('email verification', () => {
    it('shows no verification notice for a verified address', async () => {
      renderAccount()
      await waitForProfileRefresh()

      expect(screen.getByText('member@baander.app')).toBeInTheDocument()
      expect(screen.queryByText('Not verified')).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Resend verification email' })).not.toBeInTheDocument()
    })

    it('resends the verification email for an unverified address', async () => {
      signIn(profile({ emailVerifiedAt: null }))
      const me = mockRequest.getMockImplementation()
      mockRequest.mockImplementation(async (url: string, init: RequestInit) => {
        if (url === '/api/auth/me/email/verification') {
          return { data: { message: 'If your email address still needs verification, a new link has been sent.' } }
        }

        return me ? me(url, init) : undefined
      })
      renderAccount()

      expect(screen.getByText('Not verified')).toBeInTheDocument()
      const user = userEvent.setup()
      await user.click(screen.getByRole('button', { name: 'Resend verification email' }))

      expect(await screen.findByRole('status')).toHaveTextContent('If your email address still needs verification, a new link is on its way.')
      expect(mockRequest).toHaveBeenCalledWith('/api/auth/me/email/verification', expect.objectContaining({ method: 'POST' }))
    })

    it('waits for the Retry-After delay when resending is rate limited', async () => {
      signIn(profile({ emailVerifiedAt: null }))
      const me = mockRequest.getMockImplementation()
      mockRequest.mockImplementation(async (url: string, init: RequestInit) => {
        if (url === '/api/auth/me/email/verification') throw httpError(429, 'Too many requests.', { 'retry-after': '30' })

        return me ? me(url, init) : undefined
      })
      renderAccount()

      const user = userEvent.setup()
      await user.click(screen.getByRole('button', { name: 'Resend verification email' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('Too many attempts. Try again in 30 seconds.')
      expect(screen.getByRole('button', { name: 'Resend verification email' })).toBeDisabled()
      expect(screen.queryByRole('status')).not.toBeInTheDocument()
    })

    it('shows the new address as pending once the change is received, and keeps the current one', async () => {
      answerEmailChange(async () => {
        signIn(profile({ pendingEmail: 'updated@baander.app' }))
        answerEmailChange(async () => ({ data: { message: 'Check the new address for a link to confirm the change.' } }))

        return { data: { message: 'Check the new address for a link to confirm the change.' } }
      })

      await saveAccountChange('email')

      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Change email' })).not.toBeInTheDocument())
      expect(await screen.findByText('Waiting for confirmation')).toBeInTheDocument()
      expect(screen.getByText('Open the link we sent to updated@baander.app to switch your account to that address.')).toBeInTheDocument()
      expect(screen.getByText('member@baander.app')).toBeInTheDocument()
      expect(useAuthStore.getState().user?.email).toBe('member@baander.app')
      expect(useAuthStore.getState().user?.pendingEmail).toBe('updated@baander.app')
    })

    it('offers one resend action while a change is pending on an unverified address', async () => {
      signIn(profile({ emailVerifiedAt: null, pendingEmail: 'updated@baander.app' }))
      renderAccount()
      await waitForProfileRefresh()

      expect(await screen.findByText('Waiting for confirmation')).toBeInTheDocument()
      expect(screen.queryByText('Not verified')).not.toBeInTheDocument()
      expect(screen.getAllByRole('button', { name: 'Resend verification email' })).toHaveLength(1)
    })

    it('tells the user a verification link goes to the new address', async () => {
      renderAccount()
      const user = userEvent.setup()
      await user.click(screen.getAllByRole('button', { name: 'Change' })[0])

      expect(screen.getByRole('dialog', { name: 'Change email' })).toHaveTextContent('your account keeps its current address until you open that link')
    })

    it('picks up an address verified elsewhere from the profile', async () => {
      useAuthStore.setState((state) => ({ user: state.user && { ...state.user, emailVerifiedAt: null } }))
      renderAccount()

      expect(screen.getByText('Not verified')).toBeInTheDocument()
      await waitFor(() => expect(screen.queryByText('Not verified')).not.toBeInTheDocument())
      expect(useAuthStore.getState().user?.emailVerifiedAt).toBe(VERIFIED_AT)
    })
  })
})
