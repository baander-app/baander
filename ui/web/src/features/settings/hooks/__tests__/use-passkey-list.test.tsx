import type { ReactNode } from 'react'
import { act, renderHook, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { useInvalidatePasskeys, usePasskeyList } from '../use-passkey-list'

const LAPTOP = { publicId: 'passkey-laptop', name: 'Laptop', createdAt: '2026-12-01T09:00:00Z', lastUsedAt: null }

function wrapperWith(client: QueryClient) {
  return function Wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={client}>{children}</QueryClientProvider>
  }
}

function queryClient() {
  return new QueryClient({ defaultOptions: { queries: { retry: false } } })
}

describe('usePasskeyList', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('reads the passkeys only while it is enabled', async () => {
    const get = vi.spyOn(AXIOS_INSTANCE, 'get').mockResolvedValue({ data: { data: [LAPTOP] } })
    const wrapper = wrapperWith(queryClient())
    const { result, rerender } = renderHook(({ enabled }) => usePasskeyList({ enabled }), { wrapper, initialProps: { enabled: false } })

    expect(result.current.fetchStatus).toBe('idle')
    expect(get).not.toHaveBeenCalled()

    rerender({ enabled: true })

    await waitFor(() => expect(result.current.data).toEqual([LAPTOP]))
    expect(get).toHaveBeenCalledExactlyOnceWith('/api/auth/passkey', expect.objectContaining({ signal: expect.any(AbortSignal) }))
  })

  it('reads the passkeys again once they are marked stale', async () => {
    const get = vi.spyOn(AXIOS_INSTANCE, 'get').mockResolvedValueOnce({ data: { data: [LAPTOP] } }).mockResolvedValueOnce({ data: { data: [] } })
    const wrapper = wrapperWith(queryClient())
    const { result } = renderHook(() => ({ list: usePasskeyList(), invalidate: useInvalidatePasskeys() }), { wrapper })
    await waitFor(() => expect(result.current.list.data).toEqual([LAPTOP]))

    await act(async () => {
      await result.current.invalidate()
    })

    await waitFor(() => expect(result.current.list.data).toEqual([]))
    expect(get).toHaveBeenCalledTimes(2)
  })
})
