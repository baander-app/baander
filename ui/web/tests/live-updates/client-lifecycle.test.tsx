import { StrictMode, useEffect } from 'react'
import { act, cleanup, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClientProvider, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import MockAdapter from 'axios-mock-adapter'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { ThemeProvider } from 'styled-components'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { advanceAuthorization, captureOwnership, guardMutationCallbacks, setAuthorityPending, synchronizeOwnership } from '@/shared/live/ownership'
import { LiveRecovery } from '@/shared/live/recovery'
import { authenticatedTransport, type SharedLiveTransport, type LiveTransportListener } from '@/shared/live/transport'
import { AuthenticatedClientProvider } from '@/shared/live/provider'
import { usePaletteStore } from '@/features/visualizer/stores/palette-store'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { ProtectedRoute } from '@/features/auth/components/ProtectedRoute'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import { toast } from 'sonner'
import { LIVE_OUTAGE_TOAST_ID } from '@/shared/live/outage-watcher'
import { useLiveOutageStore } from '@/shared/live/outage-store'

vi.mock('sonner', () => ({ toast: { warning: vi.fn(), dismiss: vi.fn() } }))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>(),
  getLiveRecovery: vi.fn(async () => authority()),
}))

const transportState = vi.hoisted(() => ({ leases: 0, listeners: new Set<LiveTransportListener>() }))
vi.mock('@/shared/live/transport', () => ({
  authenticatedTransport: {
    retain: () => {
      transportState.leases++
      return () => { transportState.leases-- }
    },
    subscribe: (listener: LiveTransportListener) => {
      transportState.listeners.add(listener)
      return () => { transportState.listeners.delete(listener) }
    },
    isConnected: () => false,
  },
}))

const VERIFIED_AT = '2026-11-22T10:00:00+00:00'
const REGISTRANT = {
  email: 'registrant@baander.app',
  publicId: 'usr_registrant',
  name: 'Registrant',
  roles: ['ROLE_USER'],
  emailVerifiedAt: null,
}
const REGISTRANT_PROFILE = {
  ...REGISTRANT,
  createdAt: '2026-11-22T09:00:00+00:00',
  totpEnabled: false,
  pendingEmail: null,
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>(done => { resolve = done })
  return { promise, resolve }
}

afterEach(() => {
  cleanup()
  setAuthorityPending(false)
  useAuthStore.setState({ isAuthenticated: false, principalSessionId: null, user: null })
  synchronizeOwnership(null)
})

describe('authenticated query ownership', () => {
  it('fences pending query and mutation callbacks after account replacement', async () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    const query = deferred<string>()
    const mutation = deferred<string>()
    const success = vi.fn()
    const error = vi.fn()
    const settled = vi.fn()
    function Consumer() {
      useQuery({ queryKey: ['protected'], queryFn: () => query.promise })
      const { mutate } = useMutation({ mutationFn: () => mutation.promise, onSuccess: success, onError: error, onSettled: settled })
      useEffect(() => { mutate() }, [mutate])
      return null
    }
    render(<QueryClientProvider client={client}><Consumer /></QueryClientProvider>)
    await waitFor(() => expect(client.isMutating()).toBe(1))
    synchronizeOwnership('account-b')
    query.resolve('old-account')
    mutation.resolve('old-account')
    await act(async () => { await mutation.promise })
    expect(success).not.toHaveBeenCalled()
    expect(error).not.toHaveBeenCalled()
    expect(settled).not.toHaveBeenCalled()
    expect(client.getQueryData(['protected'])).toBeUndefined()
    client.dispose()
  })

  it('removes already rendered protected data from mounted observers on access reset', async () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    function Reader() {
      const query = useQuery({ queryKey: ['visible-protected'], queryFn: async () => 'protected data' })
      return <span>{query.data ?? 'unavailable'}</span>
    }
    render(<QueryClientProvider client={client}><Reader /></QueryClientProvider>)
    await screen.findByText('protected data')
    act(() => {
      setAuthorityPending(true)
      advanceAuthorization()
    })
    await waitFor(() => expect(screen.queryByText('protected data')).not.toBeInTheDocument())
    expect(client.getQueryData(['visible-protected'])).toBeUndefined()
    client.dispose()
  })

  it('reads again for a view that was still loading at an access reset', async () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    const interrupted = deferred<string>()
    const read = vi.fn().mockImplementationOnce(() => interrupted.promise).mockResolvedValue('current data')
    function Reader() {
      const { data, isPending } = useQuery({ queryKey: ['loading-protected'], queryFn: read })
      return <span>{isPending ? 'loading' : data}</span>
    }
    render(<QueryClientProvider client={client}><Reader /></QueryClientProvider>)
    await waitFor(() => expect(read).toHaveBeenCalledOnce())
    act(() => {
      setAuthorityPending(true)
      advanceAuthorization()
    })
    interrupted.resolve('data of the former access')
    await act(async () => { await interrupted.promise })
    expect(screen.getByText('loading')).toBeInTheDocument()
    expect(read).toHaveBeenCalledOnce()
    act(() => setAuthorityPending(false))
    expect(await screen.findByText('current data')).toBeInTheDocument()
    expect(read).toHaveBeenCalledTimes(2)
    client.dispose()
  })

  it('rejects a mutation launched by an old observer before optimistic callbacks run', async () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    const optimistic = vi.fn()
    const error = vi.fn()
    const write = vi.fn(async () => 'saved')
    let execute: (() => void) | undefined
    function Writer() {
      const { mutate } = useMutation({ mutationFn: write, onMutate: optimistic, onError: error })
      execute = () => mutate()
      return null
    }
    render(<QueryClientProvider client={client}><Writer /></QueryClientProvider>)
    synchronizeOwnership('account-b')
    await act(async () => { execute?.() })
    expect(optimistic).not.toHaveBeenCalled()
    expect(write).not.toHaveBeenCalled()
    expect(error).not.toHaveBeenCalled()
    client.dispose()
  })

  it('purges inactive caches on access loss and guards per-call continuations', () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    client.setQueryData(['inactive', 'protected'], 'secret')
    const callback = vi.fn()
    const callbacks = guardMutationCallbacks({ onSuccess: callback }, captureOwnership())
    advanceAuthorization()
    callbacks.onSuccess()
    expect(callback).not.toHaveBeenCalled()
    expect(client.getQueryData(['inactive', 'protected'])).toBeUndefined()
    client.dispose()
  })
})

describe('live recovery authority', () => {
  it('preserves ten loaded pages and mirrors through outage and unchanged-authority recovery', async () => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    const pages = { pages: Array.from({ length: 10 }, (_, index) => [`song-${index}`]), pageParams: Array.from({ length: 10 }, (_, index) => index) }
    client.setQueryData(['catalog', 'infinite'], pages)
    let listener: LiveTransportListener | undefined
    const transport = {
      subscribe: (next: LiveTransportListener) => {
        listener = next
        return () => { listener = undefined }
      },
      retain: () => () => undefined,
      isConnected: () => false,
    } as unknown as SharedLiveTransport
    const sameAuthority = { ...authority(), authorizationFingerprint: 'a'.repeat(16) }
    const load = vi.fn().mockRejectedValueOnce({ response: { status: 503 } }).mockResolvedValueOnce(sameAuthority)
    const purge = vi.fn()
    const recovery = new LiveRecovery(transport, purge, load)
    const stop = recovery.start()
    listener?.onMessage?.(wire('live.ready', ['catalog']))
    listener?.onClose?.()
    await waitFor(() => expect(recovery.getSnapshot().status).toBe('degraded'))
    expect(client.getQueryData(['catalog', 'infinite'])).toBe(pages)
    expect(purge).not.toHaveBeenCalled()
    expect(recovery.getSnapshot().authorityReady).toBe(false)
    listener?.onOpen?.()
    await waitFor(() => expect(recovery.getSnapshot().authorityReady).toBe(true))
    expect(client.getQueryData(['catalog', 'infinite'])).toBe(pages)
    expect(purge).not.toHaveBeenCalled()
    expect(recovery.getSnapshot().status).toBe('recovering')
    stop()
    client.dispose()
  })

  it.each(['denied', 'changed fingerprint'] as const)('purges on %s and rejects a late protected read', async mode => {
    synchronizeOwnership('account-a')
    const client = new OwnedQueryClient()
    client.attach()
    const pendingRead = deferred<string>()
    const read = client.fetchQuery({ queryKey: ['pending-protected'], queryFn: () => pendingRead.promise })
    const readResult = read.catch(() => undefined)
    await act(async () => { await Promise.resolve() })
    client.setQueryData(['retained-protected'], 'protected snapshot')
    let listener: LiveTransportListener | undefined
    const transport = {
      subscribe: (next: LiveTransportListener) => {
        listener = next
        return () => { listener = undefined }
      },
      retain: () => () => undefined,
      isConnected: () => false,
    } as unknown as SharedLiveTransport
    const load = vi.fn()
    if (mode === 'denied') load.mockRejectedValue({ response: { status: 403 } })
    else load.mockResolvedValue(authority())
    const purge = vi.fn()
    const recovery = new LiveRecovery(transport, purge, load)
    const stop = recovery.start()
    listener?.onMessage?.(wire('live.ready', ['catalog']))
    listener?.onClose?.()
    await waitFor(() => expect(purge).toHaveBeenCalledOnce())
    pendingRead.resolve('late protected response')
    await readResult
    expect(client.getQueryData(['retained-protected'])).toBeUndefined()
    expect(client.getQueryData(['pending-protected'])).toBeUndefined()
    expect(recovery.getSnapshot().authorityReady).toBe(mode !== 'denied')
    stop()
    client.dispose()
  })

  it('retains dirty hints during permission recovery and rejects replaced-principal messages', async () => {
    synchronizeOwnership('account-a')
    const pending = deferred<ReturnType<typeof authority>>()
    const listeners = new Set<LiveTransportListener>()
    const transport = {
      subscribe: (listener: LiveTransportListener) => {
        listeners.add(listener)
        return () => { listeners.delete(listener) }
      },
      retain: () => () => undefined,
      isConnected: () => false,
    } as unknown as SharedLiveTransport
    const recovery = new LiveRecovery(transport, vi.fn(), () => pending.promise)
    const events = vi.fn()
    recovery.subscribeEvents(events)
    const stop = recovery.start()
    const send = (message: unknown) => listeners.forEach(listener => listener.onMessage?.(message))
    send(wire('live.ready', ['catalog']))
    send({ ...wire('live.reset', ['catalog'], '2'), authorizationFingerprint: 'b'.repeat(16) })
    send({ ...wire('live.changed', ['catalog'], '2'), authorizationFingerprint: 'b'.repeat(16) })
    expect(events).toHaveBeenCalledWith({ type: 'dirty', families: ['catalog'] })
    const before = recovery.getSnapshot()
    synchronizeOwnership('account-b')
    send({ ...wire('live.reset', ['admin-users'], '3'), authorizationFingerprint: 'c'.repeat(16) })
    expect(recovery.getSnapshot()).toBe(before)
    pending.resolve(authority())
    await act(async () => { await pending.promise })
    expect(recovery.getSnapshot()).toBe(before)
    stop()
  })

  it('treats reset families as purge hints and waits for current recovery authority', async () => {
    synchronizeOwnership('account-a')
    const pending = deferred<ReturnType<typeof authority>>()
    const listeners = new Set<{ onMessage?: (message: unknown) => void }>()
    const transport = {
      subscribe: (listener: { onMessage?: (message: unknown) => void }) => {
        listeners.add(listener)
        return () => { listeners.delete(listener) }
      },
      retain: () => () => undefined,
      isConnected: () => false,
    } as unknown as SharedLiveTransport
    const purge = vi.fn()
    const recovery = new LiveRecovery(transport, purge, () => pending.promise)
    const stop = recovery.start()
    const send = (message: unknown) => listeners.forEach(listener => listener.onMessage?.(message))
    send(wire('live.ready', ['catalog', 'admin-users']))
    expect(recovery.getSnapshot().families).toEqual(['catalog', 'admin-users'])
    send(wire('live.reset', ['catalog', 'admin-users'], '2'))
    expect(purge).toHaveBeenCalled()
    expect(recovery.getSnapshot().families).toEqual([])
    expect(recovery.getSnapshot().status).toBe('recovering')
    pending.resolve(authority())
    await waitFor(() => expect(recovery.getSnapshot().families).toEqual(['catalog']))
    expect(recovery.getSnapshot().authorizationFingerprint).toBe('b'.repeat(16))
    stop()
  })
})

function authority() {
  return {
    version: 1 as const,
    families: ['catalog' as const],
    authorizationFingerprint: 'b'.repeat(16),
    health: { state: 'current' as const, oldestPendingAgeMs: null },
  }
}

function wire(type: string, families: string[], authorizationGeneration = '1') {
  return {
    version: 1,
    type,
    subscriptionId: 'a'.repeat(32),
    authorizationGeneration,
    authorizationFingerprint: 'a'.repeat(16),
    families,
    health: { state: 'current', oldestPendingAgeMs: null },
  }
}

describe('authenticated provider lifecycle', () => {
  it('loads mounted queries and refreshes hints after StrictMode effect replay', async () => {
    useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'strict-query-account' })
    const read = vi.fn().mockResolvedValueOnce(0).mockResolvedValueOnce(1)
    function Notifications() {
      const query = useQuery({ queryKey: ['notification-unread-count'], queryFn: read })
      return <span>{query.data === undefined ? 'Loading notifications' : `${query.data} unread`}</span>
    }
    const view = render(<StrictMode><AuthenticatedClientProvider freshnessEnabled><Notifications /></AuthenticatedClientProvider></StrictMode>)
    act(() => transportState.listeners.forEach(listener => listener.onMessage?.(wire('live.ready', ['notifications']))))
    await screen.findByText('0 unread')
    act(() => transportState.listeners.forEach(listener => listener.onMessage?.(wire('live.changed', ['notifications']))))
    await screen.findByText('1 unread')
    expect(read).toHaveBeenCalledTimes(2)
    view.unmount()
    expect(transportState.leases).toBe(0)
    expect(transportState.listeners.size).toBe(0)
  })

  it('retains one shared connection without a listening session under StrictMode', () => {
    useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'strict-account' })
    const view = render(<StrictMode><AuthenticatedClientProvider><span>signed in</span></AuthenticatedClientProvider></StrictMode>)
    expect(transportState.leases).toBe(1)
    expect(transportState.listeners.size).toBe(1)
    view.unmount()
    expect(transportState.leases).toBe(0)
    expect(transportState.listeners.size).toBe(0)
  })

  it('starts live updates once the address is verified, without remounting the page', () => {
    useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'unverified-account', user: REGISTRANT })
    const mounts = vi.fn()
    function Page() {
      useEffect(() => {
        mounts()
      }, [])
      return <span>page</span>
    }
    const view = render(<StrictMode><AuthenticatedClientProvider freshnessEnabled><Page /></AuthenticatedClientProvider></StrictMode>)
    expect(transportState.leases).toBe(0)
    expect(transportState.listeners.size).toBe(0)
    const mountsBeforeVerification = mounts.mock.calls.length

    act(() => useAuthStore.setState({ user: { ...REGISTRANT, emailVerifiedAt: VERIFIED_AT } }))

    expect(transportState.leases).toBe(1)
    expect(transportState.listeners.size).toBe(1)
    expect(mounts).toHaveBeenCalledTimes(mountsBeforeVerification)
    view.unmount()
    expect(transportState.leases).toBe(0)
  })

  it('lets an account at the verification gate resend its link, and opens the app with live updates once it is verified elsewhere', async () => {
    const user = userEvent.setup()
    useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'gate-account', accessToken: null, refreshToken: null, user: REGISTRANT })
    let verifiedAt: string | null = null
    const http = new MockAdapter(AXIOS_INSTANCE, { onNoMatch: 'throwException' })
    http.onGet('/api/auth/me').reply(() => [200, { data: { ...REGISTRANT_PROFILE, emailVerifiedAt: verifiedAt } }])
    http.onPost('/api/auth/me/email/verification').reply(200, {
      data: { message: 'If your email address still needs verification, a new link has been sent.' },
    })
    try {
      render(
        <AuthenticatedClientProvider freshnessEnabled>
          <ThemeProvider theme={resolveTheme('dark', 'violet')}>
            <MemoryRouter>
              <Routes>
                <Route element={<ProtectedRoute />}>
                  <Route path="/" element={<p>Home</p>} />
                </Route>
              </Routes>
            </MemoryRouter>
          </ThemeProvider>
        </AuthenticatedClientProvider>,
      )

      await user.click(await screen.findByRole('button', { name: 'Resend verification email' }))
      expect(await screen.findByRole('status')).toHaveTextContent('a new link is on its way')
      expect(transportState.leases).toBe(0)

      verifiedAt = VERIFIED_AT
      act(() => {
        window.dispatchEvent(new Event('focus'))
      })

      expect(await screen.findByText('Home')).toBeInTheDocument()
      expect(transportState.leases).toBe(1)
    } finally {
      http.restore()
    }
  })

  it('preserves player lifetime on rotation and access reset, replaces observers on principal switch', async () => {
    useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'principal-a' })
    const mounts = vi.fn()
    const clients: OwnedQueryClient[] = []
    function Player() {
      const client = useQueryClient()
      useEffect(() => {
        mounts()
        clients.push(client as OwnedQueryClient)
      }, [client])
      return <span>player</span>
    }
    const view = render(<AuthenticatedClientProvider><Player /></AuthenticatedClientProvider>)
    const client = clients[0]
    client.setQueryData(['inactive', 'protected'], 'secret')
    const palette = { primary: '#111111', secondary: '#222222', accent: '#333333', background: '#000000', isDark: true }
    const token = usePaletteStore.getState().beginExtraction('album')
    usePaletteStore.getState().finishExtraction('album', token, palette)
    act(() => useAuthStore.setState({ accessToken: 'rotated-token' }))
    expect(usePaletteStore.getState().getPalette('album')).toEqual(palette)
    expect(mounts).toHaveBeenCalledTimes(1)
    expect(client.getQueryData(['inactive', 'protected'])).toBe('secret')
    act(() => {
      transportState.listeners.forEach(listener => listener.onMessage?.(wire('live.ready', ['catalog', 'admin-users'])))
      transportState.listeners.forEach(listener => listener.onMessage?.(wire('live.reset', ['catalog', 'admin-users'], '2')))
    })
    expect(client.getQueryData(['inactive', 'protected'])).toBeUndefined()
    expect(usePaletteStore.getState().getPalette('album')).toBeNull()
    const replacementToken = usePaletteStore.getState().beginExtraction('album')
    usePaletteStore.getState().finishExtraction('album', replacementToken, palette)
    expect(mounts).toHaveBeenCalledTimes(1)
    act(() => useAuthStore.setState({ principalSessionId: 'principal-b' }))
    expect(mounts).toHaveBeenCalledTimes(2)
    expect(usePaletteStore.getState().getPalette('album')).toBeNull()
    expect(clients[1]).not.toBe(client)
    expect(clients[1].getQueryData(['inactive', 'protected'])).toBeUndefined()
    view.unmount()
    expect(transportState.leases).toBe(0)
    expect(authenticatedTransport.isConnected()).toBe(false)
  })

  it('raises one outage toast under StrictMode and leaves no notices running after sign-out', async () => {
    vi.useFakeTimers()
    try {
      useAuthStore.setState({ isAuthenticated: true, principalSessionId: 'strict-outage-account' })
      const view = render(<StrictMode><AuthenticatedClientProvider freshnessEnabled><span>signed in</span></AuthenticatedClientProvider></StrictMode>)
      const degraded = { ...wire('live.health', ['catalog']), health: { state: 'degraded', oldestPendingAgeMs: 6_000 } }
      await act(async () => {
        transportState.listeners.forEach(listener => listener.onMessage?.(wire('live.ready', ['catalog'])))
        await vi.advanceTimersByTimeAsync(100)
        transportState.listeners.forEach(listener => listener.onMessage?.(degraded))
        await vi.advanceTimersByTimeAsync(15_000)
      })
      expect(toast.warning).toHaveBeenCalledOnce()
      expect(useLiveOutageStore.getState().since).not.toBeNull()
      view.unmount()
      expect(toast.dismiss).toHaveBeenCalledExactlyOnceWith(LIVE_OUTAGE_TOAST_ID)
      expect(useLiveOutageStore.getState().since).toBeNull()
      await act(async () => { await vi.advanceTimersByTimeAsync(3 * 60_000) })
      expect(toast.warning).toHaveBeenCalledOnce()
      expect(useLiveOutageStore.getState().since).toBeNull()
    } finally {
      vi.useRealTimers()
    }
  })
})
