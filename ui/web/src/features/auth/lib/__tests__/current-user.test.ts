import { afterEach, describe, expect, it } from 'vitest'
import { useAuthStore } from '../../stores/auth-store'
import { applyCurrentUser } from '../current-user'

describe('applyCurrentUser', () => {
  afterEach(() => {
    useAuthStore.setState({ isAuthenticated: false, user: null })
  })

  it('copies whether the account holds a password into the store', () => {
    useAuthStore.setState({
      isAuthenticated: true,
      user: { publicId: 'usr_guest', name: 'Cleo', email: '', roles: ['ROLE_USER'] },
    })

    applyCurrentUser({
      publicId: 'usr_guest',
      name: 'Cleo',
      email: null,
      emailVerifiedAt: null,
      createdAt: '2026-12-01T09:00:00+00:00',
      roles: ['ROLE_USER'],
      totpEnabled: false,
      hasPassword: false,
      guest: true,
      guestExpiresAt: null,
      pendingEmail: 'cleo@baander.app',
    })

    expect(useAuthStore.getState().user).toMatchObject({ hasPassword: false, guest: true, pendingEmail: 'cleo@baander.app' })
  })
})
