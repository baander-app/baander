import { act, cleanup, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { LiveTransportListener } from '@/shared/live/transport'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useParty, usePartyRuntime } from '../hooks/use-party'
import { PARTY_ID, partyState } from './party-fixtures'

const transport = vi.hoisted(() => ({
  listener: {} as LiveTransportListener,
  connected: false,
  release: vi.fn(),
  send: vi.fn(),
}))

vi.mock('@/shared/live/transport', () => ({
  authenticatedTransport: {
    subscribe: (listener: LiveTransportListener) => {
      transport.listener = listener
      return () => {
        transport.listener = {}
      }
    },
    retain: () => transport.release,
    isConnected: () => transport.connected,
    send: transport.send,
  },
}))

vi.mock('@/shared/api-client/gen/endpoints', () => ({
  getPartySessionIndex: async () => ({ data: [partyState({ revision: 4 })] }),
  getPartySessionShow: async () => ({ data: partyState({ revision: 4 }) }),
}))

vi.mock('@/features/auth/stores/auth-store', async () => {
  const { create } = await import('zustand')
  const ownership = await import('@/shared/live/ownership')
  const useAuthStore = create<{ principalSessionId: string | null }>()(() => ({ principalSessionId: null }))
  // The real store hands every principal change to the ownership registry the same way.
  useAuthStore.subscribe(state => ownership.synchronizeOwnership(state.principalSessionId))
  return { useAuthStore }
})

function PartyProbe() {
  usePartyRuntime()
  const { party, connected } = useParty()
  return (
    <p>
      {party === null ? 'No party' : `${party.publicId} at revision ${party.revision}`}
      {connected ? ', live' : ''}
    </p>
  )
}

afterEach(() => {
  cleanup()
  transport.connected = false
  vi.clearAllMocks()
  synchronizeOwnership(null)
})

describe('use party', () => {
  it('follows the account\'s party while it is signed in and shows none once it signs out', async () => {
    act(() => {
      useAuthStore.setState({ principalSessionId: 'principal-anna' })
    })
    render(<PartyProbe />)

    transport.connected = true
    act(() => {
      transport.listener.onOpen?.()
    })
    expect(await screen.findByText(`${PARTY_ID} at revision 4, live`)).toBeInTheDocument()

    act(() => {
      useAuthStore.setState({ principalSessionId: null })
    })

    expect(screen.getByText('No party')).toBeInTheDocument()
    expect(transport.release).toHaveBeenCalledTimes(1)
  })
})
