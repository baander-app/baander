import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { create } from 'zustand'
import { withStoreDebug } from '@/shared/stores/debug'
import {
  type GuestPasskeySetupRequest,
  type GuestPasswordSetupRequest,
  type LoginRequest,
  type PostAuthPasskeyLoginPasskeyBody,
  postAuthRegister,
} from '@/shared/api-client/gen/endpoints'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { AxiosRequestConfig } from 'axios'
import { postTokenToWorker } from '@/features/player/services/service-worker-bridge'
import { generateDpopKeyPair } from '@/shared/crypto/dpop-key-pair'
import { getDpopKeyPair, setDpopKeyPair, clearDpopKeyPair, getDpopNonce, setDpopNonce } from '@/shared/crypto/dpop-store'
import {
  clearStoredAuth,
  isClearedRecord,
  loadStoredAuth,
  saveStoredAuth,
  type LegacyStoredAuth,
  type LegacyStoredAuthData,
  type LegacyStoredRecord,
} from '@/shared/crypto/auth-db'
import { publishAuthEvent, subscribeAuthEvents, withAuthLock, type AuthEvent } from '@/features/auth/services/auth-coordination'
import { drainPendingLogouts, recordLogout, sendLogoutOnce } from '@/features/auth/services/pending-logout'
import { endPushOnSignOut } from '@/features/notification/push/push-subscription'
import { REFRESH_BUDGET_MS } from '@/shared/auth/refresh-budget'
import { createLogger } from '@/shared/lib/logger'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { setEqStorageAccount } from '@/features/equalizer/eq-working-storage'

export interface User {
  email: string
  publicId: string
  name: string | null
  roles: string[]
  /**
   * When the current address was verified; null while it is unverified. Absent when not yet
   * known, as for a mock login, until the profile is read from /api/auth/me.
   */
  emailVerifiedAt?: string | null
  /** Whether TOTP is on, so sensitive changes ask for a code. Absent until the profile is read. */
  totpEnabled?: boolean
  /**
   * Whether the account holds a password; false for a guest set up with only a passkey, whose
   * sensitive changes the passkey confirms. Absent until the profile is read.
   */
  hasPassword?: boolean
  /**
   * The address an email change waits to confirm; the account keeps `email` until the link sent
   * to it is opened. Null when no change is pending; absent until the profile is read.
   */
  pendingEmail?: string | null
  /** Whether this is a guest account, which never hosts parties. Absent until the profile is read. */
  guest?: boolean
}

/** A guest's setup through their one-time setup link, with the credential they chose. */
export type GuestSetupCompletion =
  | { credential: 'passkey'; request: GuestPasskeySetupRequest }
  | { credential: 'password'; request: GuestPasswordSetupRequest }

const GUEST_SETUP_PATHS = {
  passkey: '/api/auth/guest-setup/passkey',
  password: '/api/auth/guest-setup/password',
} as const satisfies Record<GuestSetupCompletion['credential'], string>

/** A passkey assertion for the challenge the authentication options issued. */
export type PasskeyLoginRequest = PostAuthPasskeyLoginPasskeyBody

interface AuthState {
  principalSessionId: string | null
  accessToken: string | null
  refreshToken: string | null
  user: User | null
  isAuthenticated: boolean
  isLoading: boolean
  login: (email: string, password: string, totpCode?: string, honeypot?: string) => Promise<void>
  /**
   * Signs in with a passkey assertion and keeps the session it starts, as a login does. Rejects with
   * the server's refusal, and the tab stays signed out.
   */
  loginWithPasskey: (request: PasskeyLoginRequest) => Promise<void>
  register: (email: string, password: string, name?: string) => Promise<void>
  /**
   * Sets up a guest account through its setup link and keeps the session the setup starts, as a
   * login does. Rejects with the server's refusal, and the tab stays as it was.
   */
  completeGuestSetup: (setup: GuestSetupCompletion) => Promise<void>
  /**
   * Ends the session in this tab at once: the logout is recorded beside the credential tombstone and
   * delivered to the server afterwards, so the returned promise settles after the local clear, whether
   * or not the server can be reached. Only an account with push messages in this browser waits up to a
   * second more, for the browser to drop its subscription; the other tabs and the server do not wait.
   */
  logout: () => Promise<void>
  /**
   * Adopts a rotation and persists it. The caller holds the auth lock (the refresh runs inside it);
   * the returned promise settles when the record's write has completed, so the lock is held until then.
   */
  setTokens: (accessToken: string, refreshToken: string) => Promise<void>
  updateUser: (updates: Partial<User>) => void
  clearAuth: () => void
  /**
   * Re-reads the stored record under the auth lock and adopts it when its epoch differs from the held
   * one. Resolves true when the tab now holds other tokens, or none; false when a refresh is still due.
   */
  adoptStoredAuth: () => Promise<boolean>
  initAuth: () => Promise<void>
}

const logger = createLogger('AuthStore')
function isMockAuth() { return import.meta.env.VITE_MOCK_AUTH === 'true' }

let nextPrincipalSession = 0
const newPrincipalSession = () => `principal:${++nextPrincipalSession}`

const CLEARED_STATE = { principalSessionId: null, accessToken: null, refreshToken: null, user: null, isAuthenticated: false, isLoading: false }

/** Where a tab goes once another tab ended the session; the server was already told by that tab. */
function landOnLoginPage() {
  window.location.href = '/login'
}

export const useAuthStore = create<AuthState>()(withStoreDebug('auth.auth', withNoopGuard((set, get) => {
  let generation = 0
  // The epoch of the record this tab's credentials came from; null while it holds none.
  let heldEpoch: number | null = null
  // While this tab waits for its browser to drop the push subscription, with the sign-out already announced.
  let isSigningOut = false

  const pushToken = (token: string | null) => postTokenToWorker(token).catch((error) => {
    logger.warn('Failed to push token to service worker:', error)
  })
  const holdsSession = () => heldEpoch !== null || get().isAuthenticated

  /** Drops the credentials this tab holds, in memory and in the worker; nothing is written. */
  const dropCredentials = () => {
    generation++
    heldEpoch = null
    clearDpopKeyPair()
    set((state) => !state.isAuthenticated && !state.isLoading && state.accessToken === null && state.refreshToken === null && state.user === null
      ? state : CLEARED_STATE)
    pushToken(null)
  }

  /** Leaves the tombstone and tells the other tabs; the tombstone does not wait for the lock. */
  const tombstoneAndBroadcast = () => {
    clearStoredAuth()
      .then((epoch) => {
        publishAuthEvent({ type: 'cleared', epoch })
      })
      .catch((error) => {
        logger.warn('Failed to clear stored auth:', error)
      })
  }

  /** Takes the stored record as this tab's credentials; the shared key is kept when it is the same key. */
  const applyRecord = (record: LegacyStoredAuth) => {
    generation++
    const held = getDpopKeyPair()
    if (!held || held.jkt !== record.jkt) {
      setDpopKeyPair({
        publicKey: record.cryptoKeyPair.publicKey,
        privateKey: record.cryptoKeyPair.privateKey,
        jwk: record.publicJwk,
        jkt: record.jkt,
      })
    }
    if (record.nonce) setDpopNonce(record.nonce)
    heldEpoch = record.epoch
    const current = get()
    const principalSessionId = current.isAuthenticated && current.user?.publicId === record.user.publicId
      ? current.principalSessionId ?? newPrincipalSession()
      : newPrincipalSession()
    set({
      principalSessionId,
      accessToken: record.accessToken,
      refreshToken: record.refreshToken,
      user: record.user as User,
      isAuthenticated: true,
      isLoading: false,
    })
    pushToken(record.accessToken)
  }

  /** Another tab ended the session: drop the credentials without writing and leave the app. */
  const applyCleared = () => {
    // The announcement comes back to its own tab, which goes on to the login page without loading it.
    if (isSigningOut) return
    dropCredentials()
    landOnLoginPage()
  }

  /**
   * Adopts the stored record when its epoch differs from the held one, in either direction; a missing
   * record is newer than anything held. A tombstone from a `cleared` event only counts at that event's
   * epoch or later. Resolves true when this tab's access token changed or its session ended.
   */
  const adoptRecord = (record: LegacyStoredRecord | null, clearedAtOrAfter?: number): boolean => {
    if (record === null || isClearedRecord(record)) {
      if (!holdsSession()) return false
      if (record !== null && clearedAtOrAfter !== undefined && record.epoch < clearedAtOrAfter) return false
      applyCleared()
      return true
    }
    if (record.epoch === heldEpoch) return false
    const rotated = record.accessToken !== get().accessToken
    applyRecord(record)
    return rotated
  }

  /** Compare-and-put at `expectedEpoch`; on a mismatch the stored record wins and is adopted. */
  const writeRecord = async (expectedEpoch: number | null, data: LegacyStoredAuthData): Promise<boolean> => {
    const result = await saveStoredAuth(data, expectedEpoch)
    if (result.ok) {
      heldEpoch = result.epoch
      publishAuthEvent({ type: 'rotated', epoch: result.epoch })
      return true
    }
    adoptRecord(result.current)
    return false
  }

  /** Writes this tab's current credentials at the held epoch; the caller holds the auth lock. */
  const persistCurrent = async (owner: number) => {
    if (owner !== generation) return
    const keyPair = getDpopKeyPair(), state = get()
    if (!keyPair || !state.user || !state.accessToken || !state.refreshToken) return
    await writeRecord(heldEpoch, {
      cryptoKeyPair: { publicKey: keyPair.publicKey, privateKey: keyPair.privateKey },
      publicJwk: keyPair.jwk, jkt: keyPair.jkt, accessToken: state.accessToken,
      refreshToken: state.refreshToken, user: state.user, nonce: getDpopNonce(),
    })
  }

  /**
   * Stores a sign-in over whatever the origin holds, a tombstone included, at its epoch plus one. It takes no lock,
   * because a refresh, a suspended tab or the delivery of a logout can hold that for long. The epoch decides instead:
   * a rotation of the earlier session that comes in between is written over, and one that comes later fails. Only a
   * sign-out in between wins; the promise then resolves false.
   */
  const storeSignIn = async (owner: number, data: LegacyStoredAuthData): Promise<boolean> => {
    let current = await loadStoredAuth()
    while (owner === generation) {
      const result = await saveStoredAuth(data, current?.epoch ?? null)
      if (result.ok) {
        if (owner !== generation) return true
        heldEpoch = result.epoch
        publishAuthEvent({ type: 'rotated', epoch: result.epoch })
        return true
      }
      current = result.current
      if (current !== null && isClearedRecord(current)) {
        adoptRecord(current)
        return false
      }
    }
    return true
  }

  const onAuthEvent = async (event: AuthEvent) => {
    if (event.type === 'cleared' && !holdsSession()) return
    const owner = generation
    const record = await loadStoredAuth()
    if (owner !== generation) return
    adoptRecord(record, event.type === 'cleared' ? event.epoch : undefined)
  }
  subscribeAuthEvents((event) => {
    onAuthEvent(event).catch((error) => {
      logger.warn('Failed to re-read stored auth after a tab event:', error)
    })
  })

  /**
   * Posts a request that signs in, signed with a new DPoP key that the issued tokens are bound to,
   * and takes the session it answers with as this tab's own. `owner` is the generation the caller
   * claimed; a later sign-in or sign-out drops this one. The tab is signed in only once the session
   * is stored, so that the page which then opens can be loaded again. A browser that cannot store it
   * has it until then.
   */
  const startSession = async (owner: number, path: string, request: object) => {
    const keyPair = await generateDpopKeyPair()
    if (owner !== generation) return
    setDpopKeyPair(keyPair)
    const response = await AXIOS_INSTANCE.post(path, request, {
      headers: { 'Content-Type': 'application/json' }, _skipAuth: true,
    } as AxiosRequestConfig)
    if (owner !== generation) return
    const tokens = response.data?.data
    if (!tokens?.accessToken || !tokens?.refreshToken) throw new Error('Login response missing required token fields')
    // A guest account set up without an address has none; the store holds an empty one.
    const user: User = { ...tokens.user, email: tokens.user.email ?? '' }
    // Use this request's key rather than relying on a later global key read.
    const accepted = await storeSignIn(owner, {
      cryptoKeyPair: { publicKey: keyPair.publicKey, privateKey: keyPair.privateKey },
      publicJwk: keyPair.jwk, jkt: keyPair.jkt, accessToken: tokens.accessToken,
      refreshToken: tokens.refreshToken, user, nonce: getDpopNonce(),
    }).catch((error) => {
      logger.warn('Failed to store the sign-in; it lasts until the page is loaded again:', error)
      return true
    })
    if (!accepted) throw new Error('Signed out in another tab while logging in')
    if (owner !== generation) return
    set({ principalSessionId: newPrincipalSession(), accessToken: tokens.accessToken, refreshToken: tokens.refreshToken, user, isAuthenticated: true })
    pushToken(tokens.accessToken)
  }

  /** Claims the generation for one sign-in request and starts the session it answers with. */
  const signInThrough = async (path: string, request: object) => {
    if (get().isLoading) throw new Error('Authentication already in progress')
    const owner = ++generation
    set({ isLoading: true })
    try {
      await startSession(owner, path, request)
    } finally {
      if (owner === generation) set({ isLoading: false })
    }
  }

  return {
    ...CLEARED_STATE,

    login: async (email, password, totpCode, honeypot) => {
      if (get().isLoading) throw new Error('Login already in progress')
      const owner = ++generation
      set({ isLoading: true })
      try {
        if (isMockAuth()) {
          await new Promise((resolve) => setTimeout(resolve, 300))
          if (owner !== generation) return
          set({ principalSessionId: newPrincipalSession(), accessToken: 'mock-access-token', refreshToken: 'mock-refresh-token',
            user: { email, publicId: 'usr_abc123', name: null, roles: ['ROLE_USER'] }, isAuthenticated: true })
          return
        }
        // No code is sent until the server asks for one; an empty code would read as a wrong code.
        const request = { email, password, ...(totpCode ? { totpCode } : {}), ...(honeypot ? { username: honeypot } : {}) } satisfies LoginRequest
        await startSession(owner, '/api/auth/login', request)
      } finally {
        if (owner === generation) set({ isLoading: false })
      }
    },

    loginWithPasskey: (request) => signInThrough('/api/auth/login/passkey', request),

    completeGuestSetup: (setup) => signInThrough(GUEST_SETUP_PATHS[setup.credential], setup.request),

    register: async (email, password, name) => {
      if (get().isLoading) throw new Error('Authentication already in progress')
      const owner = ++generation
      set({ isLoading: true })
      try {
        if (isMockAuth()) await new Promise((resolve) => setTimeout(resolve, 300))
        else await postAuthRegister({ email, password, name: name ?? '' })
      } finally {
        if (owner === generation) set({ isLoading: false })
      }
    },

    logout: async () => {
      const keyPair = getDpopKeyPair()
      const { accessToken, refreshToken, user } = get()
      set({ isLoading: true })
      if (isMockAuth() || !keyPair || !accessToken || !refreshToken) {
        if (isMockAuth()) await new Promise((resolve) => setTimeout(resolve, 100))
        get().clearAuth()
        return
      }
      // The entry and the tombstone are written together; a rotation adopted meanwhile belongs to the
      // session being ended and does not keep the tab signed in.
      const epoch = await recordLogout({ keyPair, accessToken, refreshToken })
      // Without an entry nothing would send the logout later, so it is sent now, once, before the
      // tab clears: the same bounded wait a logout had before entries existed.
      if (epoch === null) await sendLogoutOnce({ keyPair, accessToken })
      isSigningOut = true
      if (epoch !== null) publishAuthEvent({ type: 'cleared', epoch })
      else tombstoneAndBroadcast()
      drainPendingLogouts()
      // The service worker already finds the tombstone. This waits a second at most, and never rejects.
      await endPushOnSignOut(user?.publicId ?? null)
      isSigningOut = false
      dropCredentials()
    },

    setTokens: (accessToken, refreshToken) => {
      const state = get()
      if (state.accessToken === accessToken && state.refreshToken === refreshToken && state.isAuthenticated) return Promise.resolve()
      // A rotation within the same session keeps its owners; credentials on a signed-out tab start a new one.
      if (!state.isAuthenticated) generation++
      set({
        principalSessionId: state.isAuthenticated ? state.principalSessionId ?? newPrincipalSession() : newPrincipalSession(),
        accessToken, refreshToken, isAuthenticated: true,
      })
      pushToken(accessToken)
      return persistCurrent(generation)
    },

    updateUser: (updates) => {
      const user = get().user
      if (!user || Object.entries(updates).every(([key, value]) => user[key as keyof User] === value)) return
      set({
        user: { ...user, ...updates },
        ...(updates.publicId && updates.publicId !== user.publicId ? { principalSessionId: newPrincipalSession() } : {}),
      })
      const owner = generation
      withAuthLock(REFRESH_BUDGET_MS, () => persistCurrent(owner))
        .catch((error) => {
          logger.warn('Failed to persist updated user:', error)
        })
    },

    clearAuth: () => {
      dropCredentials()
      // A refresh holding the lock fails its write against the tombstone.
      tombstoneAndBroadcast()
      endPushOnSignOut(null)
    },

    adoptStoredAuth: async () => {
      const owner = generation
      const record = await loadStoredAuth()
      return owner === generation ? adoptRecord(record) : false
    },

    initAuth: async () => {
      if (get().isLoading || get().isAuthenticated) return
      const owner = generation
      try {
        const stored = await loadStoredAuth()
        if (!stored || isClearedRecord(stored) || owner !== generation || get().isAuthenticated) return
        applyRecord(stored)
      } catch (error) {
        if (owner === generation) logger.warn('Failed to load stored auth, starting unauthenticated:', error)
      }
    },
  }
})))

useAuthStore.subscribe((state) => {
  setEqStorageAccount(state.isAuthenticated ? state.user?.publicId ?? null : null)
  synchronizeOwnership(state.isAuthenticated ? state.principalSessionId : null)
})

/** Read tokens outside React for interceptors and service worker messaging. */
export function getAuthSnapshot() { return useAuthStore.getState() }
