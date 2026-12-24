import { QueryClient, QueryObserver, InfiniteQueryObserver } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import type { LiveQueryDescriptor } from '@/shared/live/descriptor-types'
import type { LiveFamily } from '@/shared/live/protocol'
import type { LiveRecoveryEvent, LiveSnapshot } from '@/shared/live/recovery'

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>(done => {
    resolve = done
  })
  return { resolve, promise }
}

function setup(descriptors: readonly LiveQueryDescriptor[] = [
  { family: 'catalog', matches: key => key[0] === 'catalog' },
], { families = ['catalog'], now }: { families?: LiveFamily[]; now?: () => number } = {}) {
  vi.useFakeTimers()
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false, staleTime: Infinity } },
  })
  let snapshot: LiveSnapshot = {
    status: 'recovering',
    authorityReady: false,
    families,
    authorizationFingerprint: 'a'.repeat(16),
    health: { state: 'current', oldestPendingAgeMs: null },
  }
  let emit: (event: LiveRecoveryEvent) => void = () => undefined
  const recovery = {
    getSnapshot: () => snapshot,
    subscribe: () => () => undefined,
    subscribeEvents: (listener: typeof emit) => {
      emit = listener
      return () => undefined
    },
    completeRecovery: vi.fn(() => {
      snapshot = { ...snapshot, status: 'current' }
    }),
    resourceReadFailed: vi.fn(),
  }
  const coordinator = new LiveQueryCoordinator(client, recovery, descriptors, { now })
  const stop = coordinator.start()
  const baseline = () => {
    snapshot = { ...snapshot, authorityReady: true }
    emit({
      type: 'baseline',
      authority: {
        version: 1,
        families,
        authorizationFingerprint: 'a'.repeat(16),
        health: snapshot.health,
      },
    })
  }
  const reset = () => {
    snapshot = { ...snapshot, status: 'recovering', authorityReady: false }
    emit({ type: 'reset', families })
  }
  return { client, coordinator, recovery, baseline, reset, stop }
}

afterEach(() => {
  vi.useRealTimers()
})

describe('live query coordination', () => {
  it('retains a hint during the initial read and waits for baseline before follow-up', async () => {
    const { client, coordinator, baseline, stop } = setup()
    const initial = deferred<string>()
    const read = vi.fn().mockImplementationOnce(() => initial.promise).mockResolvedValue('fresh')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    coordinator.hint(['catalog'])
    initial.resolve('old')
    await vi.advanceTimersByTimeAsync(1000)
    expect(read).toHaveBeenCalledTimes(1)
    baseline()
    await vi.advanceTimersByTimeAsync(100)
    expect(read).toHaveBeenCalledTimes(2)
    expect(client.getQueryData(['catalog'])).toBe('fresh')
    unsubscribe()
    stop()
    client.clear()
  })

  it('invalidates each query once per hint across expanded families and pending refresh', async () => {
    const { client, coordinator, baseline, stop } = setup([
      { family: 'catalog', matches: key => key[0] === 'catalog' },
      { family: 'activity', matches: key => key[0] === 'catalog' },
    ])
    const read = vi.fn(async () => 'fresh')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    await vi.advanceTimersByTimeAsync(1)
    baseline()
    await vi.advanceTimersByTimeAsync(100)
    const query = client.getQueryCache().find({ queryKey: ['catalog'] })
    if (!query) throw new Error('catalog query missing')
    const invalidate = vi.spyOn(query, 'invalidate')
    coordinator.hint(['catalog'])
    coordinator.hint(['catalog'])
    expect(invalidate).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(100)
    expect(client.getQueryData(['catalog'])).toBe('fresh')
    unsubscribe()
    stop()
    client.clear()
  })

  it.each([
    ['still loading', false],
    ['showing data', true],
  ])('reads a view that was %s at an access reset again, without waiting for it to render', async (_, loaded) => {
    const { client, baseline, reset, stop } = setup()
    baseline()
    const former = deferred<string>()
    const read = vi.fn().mockImplementationOnce(() => former.promise).mockResolvedValue('current access')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    if (loaded) former.resolve('former access')
    await vi.advanceTimersByTimeAsync(0)
    expect(observer.getCurrentResult().data).toBe(loaded ? 'former access' : undefined)

    reset()
    expect(observer.getCurrentResult()).toMatchObject({ status: 'pending', data: undefined })
    former.resolve('former access')
    baseline()
    await vi.advanceTimersByTimeAsync(1000)
    expect(observer.getCurrentResult()).toMatchObject({ status: 'success', data: 'current access' })
    unsubscribe()
    stop()
    client.clear()
  })

  it('retries a failed read without another hint and keeps inactive variants stale', async () => {
    const { client, coordinator, recovery, baseline, stop } = setup()
    client.setQueryData(['catalog', 'inactive'], 'old')
    const read = vi.fn().mockRejectedValueOnce(new Error('503')).mockResolvedValue('fresh')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    baseline()
    await vi.advanceTimersByTimeAsync(200)
    expect(recovery.resourceReadFailed).toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1500)
    expect(client.getQueryData(['catalog'])).toBe('fresh')
    expect(client.getQueryState(['catalog', 'inactive'])?.isInvalidated).toBe(true)
    coordinator.hint(['catalog'])
    unsubscribe()
    stop()
    client.clear()
  })

  it('retains disabled and hidden work, then reconciles on re-enable and visibility', async () => {
    const { client, coordinator, baseline, stop } = setup()
    const read = vi.fn(async () => 'fresh')
    const options = { queryKey: ['catalog'], queryFn: read, enabled: false }
    const observer = new QueryObserver(client, options)
    const unsubscribe = observer.subscribe(() => undefined)
    coordinator.setVisible(false)
    baseline()
    await vi.advanceTimersByTimeAsync(1000)
    expect(read).not.toHaveBeenCalled()
    coordinator.setVisible(true)
    observer.setOptions({ ...options, enabled: true })
    await vi.advanceTimersByTimeAsync(1000)
    expect(client.getQueryData(['catalog'])).toBe('fresh')
    unsubscribe()
    stop()
    client.clear()
  })

  it('holds background reads through optimistic writes and coalesces family hints', async () => {
    const { client, coordinator, baseline, stop } = setup()
    const read = vi.fn(async () => 'fresh')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    await vi.advanceTimersByTimeAsync(1)
    const release = coordinator.beginMutation(['catalog'])
    baseline()
    for (let identity = 0; identity < 1000; identity++) {
      coordinator.hint(['catalog'])
    }
    client.setQueryData(['catalog'], 'confirmed')
    await vi.advanceTimersByTimeAsync(1000)
    expect(client.getQueryData(['catalog'])).toBe('confirmed')
    expect(read).toHaveBeenCalledTimes(1)
    release()
    await vi.advanceTimersByTimeAsync(100)
    expect(read).toHaveBeenCalledTimes(2)
    unsubscribe()
    stop()
    client.clear()
  })

  it('serializes non-query readers and retains hints during a complete walk', async () => {
    const { client, coordinator, baseline, stop } = setup()
    const pending = deferred<void>()
    const read = vi.fn().mockImplementationOnce(() => pending.promise).mockResolvedValue(undefined)
    coordinator.registerAdapter({
      id: 'timeline',
      family: 'catalog',
      isActive: () => true,
      read,
    })
    baseline()
    await vi.advanceTimersByTimeAsync(100)
    coordinator.hint(['catalog'])
    await vi.advanceTimersByTimeAsync(600)
    expect(read).toHaveBeenCalledTimes(1)
    pending.resolve()
    await vi.advanceTimersByTimeAsync(100)
    expect(read).toHaveBeenCalledTimes(2)
    stop()
    client.clear()
  })

  it('does not schedule sampling work for an unauthorized family', async () => {
    const { client, coordinator, baseline, stop } = setup([{
      family: 'admin-runtime',
      matches: key => key[0] === 'catalog',
      sampleIntervalMs: 5000,
    }])
    const read = vi.fn(async () => 'authorized snapshot')
    const observer = new QueryObserver(client, {
      queryKey: ['catalog'],
      queryFn: read,
      gcTime: Infinity,
    })
    const unsubscribe = observer.subscribe(() => undefined)
    baseline()
    await vi.advanceTimersByTimeAsync(6000)
    expect(read).toHaveBeenCalledOnce()
    expect(coordinator.getWorkSnapshot().wakeScheduled).toBe(false)
    expect(vi.getTimerCount()).toBe(0)
    unsubscribe()
    stop()
    client.clear()
  })

  it('samples matching active variants together and pauses shared sampling when hidden', async () => {
    const { client, coordinator, baseline, stop } = setup([{
      family: 'catalog',
      matches: key => key[0] === 'catalog',
      sampleIntervalMs: 5000,
    }])
    const read = vi.fn(async () => 'fresh')
    const first = new QueryObserver(client, { queryKey: ['catalog', 'first'], queryFn: read })
    const second = new QueryObserver(client, { queryKey: ['catalog', 'second'], queryFn: read })
    const unsubscribers = [first.subscribe(() => undefined), second.subscribe(() => undefined)]
    baseline()
    await vi.advanceTimersByTimeAsync(1000)
    const beforeSample = read.mock.calls.length
    await vi.advanceTimersByTimeAsync(5000)
    expect(read.mock.calls.length - beforeSample).toBe(2)
    coordinator.setVisible(false)
    await vi.advanceTimersByTimeAsync(10000)
    expect(read.mock.calls.length - beforeSample).toBe(2)
    coordinator.setVisible(true)
    await vi.advanceTimersByTimeAsync(100)
    expect(read.mock.calls.length - beforeSample).toBe(4)
    unsubscribers.forEach(unsubscribe => unsubscribe())
    stop()
    client.clear()
  })

  it('does not acknowledge a newer hint arriving during a background read', async () => {
    const { client, coordinator, recovery, baseline, stop } = setup()
    const pending = deferred<string>()
    const read = vi.fn()
      .mockResolvedValueOnce('initial')
      .mockImplementationOnce(() => pending.promise)
      .mockResolvedValue('latest')
    const observer = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read })
    const unsubscribe = observer.subscribe(() => undefined)
    await vi.advanceTimersByTimeAsync(1)
    baseline()
    await vi.advanceTimersByTimeAsync(100)
    coordinator.hint(['catalog'])
    pending.resolve('earlier')
    await vi.advanceTimersByTimeAsync(100)
    expect(recovery.completeRecovery).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(500)
    expect(read).toHaveBeenCalledTimes(3)
    expect(client.getQueryData(['catalog'])).toBe('latest')
    unsubscribe()
    stop()
    client.clear()
  })

  it('wakes inactive adapters explicitly and shares capacity fairly with continuously dirty queries', async () => {
    const { client, coordinator, baseline, stop } = setup()
    let enabled = false
    const adapterReads = Array.from({ length: 8 }, () => vi.fn(async () => {
      coordinator.hint(['catalog'])
    }))
    const queryReads = Array.from({ length: 8 }, () => vi.fn(async () => {
      coordinator.hint(['catalog'])
      return 'fresh'
    }))
    adapterReads.forEach((read, index) => coordinator.registerAdapter({
      id: String(index),
      family: 'catalog',
      isActive: () => enabled,
      read,
    }))
    const unsubscribers = queryReads.map((queryFn, index) => {
      client.setQueryData(['catalog', index], 'initial')
      return new QueryObserver(client, {
        queryKey: ['catalog', index],
        queryFn,
      }).subscribe(() => undefined)
    })
    baseline()
    await vi.advanceTimersByTimeAsync(100)
    expect(adapterReads.every(read => read.mock.calls.length === 0)).toBe(true)
    enabled = true
    coordinator.notifyAdapterActivityChanged()
    await vi.advanceTimersByTimeAsync(3000)
    expect(adapterReads.every(read => read.mock.calls.length > 0)).toBe(true)
    expect(queryReads.every(read => read.mock.calls.length > 0)).toBe(true)
    unsubscribers.forEach(unsubscribe => unsubscribe())
    stop()
    client.clear()
  })

  it('refreshes retained pages sequentially after a hint races with loading the next page', async () => {
    const { client, coordinator, baseline, stop } = setup()
    const next = deferred<{ value: number; cursor: number }>()
    let racing = false
    const read = vi.fn(async ({ pageParam }: { pageParam: number }) => {
      if (racing && pageParam === 10) return next.promise
      return { value: pageParam, cursor: pageParam + 1 }
    })
    const observer = new InfiniteQueryObserver(client, {
      queryKey: ['catalog'],
      queryFn: read,
      initialPageParam: 0,
      getNextPageParam: page => page.cursor,
    })
    const unsubscribe = observer.subscribe(() => undefined)
    await vi.advanceTimersByTimeAsync(1)
    for (let page = 1; page < 10; page++) {
      await observer.fetchNextPage()
    }
    racing = true
    const append = observer.fetchNextPage()
    baseline()
    coordinator.hint(['catalog'])
    await vi.advanceTimersByTimeAsync(100)
    next.resolve({ value: 10, cursor: 11 })
    await append
    racing = false
    await vi.advanceTimersByTimeAsync(700)
    expect(observer.getCurrentResult().data?.pages.map(page => page.value)).toEqual(
      Array.from({ length: 11 }, (_, index) => index),
    )
    expect(read).toHaveBeenCalledTimes(22)
    unsubscribe()
    stop()
    client.clear()
  })

  describe('when the wall clock steps', () => {
    it('refreshes a hinted family on time after a backward step', async () => {
      const { client, coordinator, baseline, stop } = setup()
      const read = vi.fn(async () => 'fresh')
      const unsubscribe = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read }).subscribe(() => undefined)
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(200)
      expect(read).toHaveBeenCalledTimes(2)
      vi.setSystemTime(Date.now() - 60_000)
      coordinator.hint(['catalog'])
      await vi.advanceTimersByTimeAsync(600)
      expect(read).toHaveBeenCalledTimes(3)
      unsubscribe()
      stop()
      client.clear()
    })

    it.each([
      ['without a step', 0],
      ['across a backward step', -60_000],
    ])('retries a failed read after its one-second backoff %s', async (_, step) => {
      const { client, recovery, baseline, stop } = setup()
      const read = vi.fn().mockResolvedValueOnce('initial').mockRejectedValueOnce(new Error('503')).mockResolvedValue('fresh')
      const unsubscribe = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read }).subscribe(() => undefined)
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(200)
      expect(recovery.resourceReadFailed).toHaveBeenCalledOnce()
      vi.setSystemTime(Date.now() + step)
      await vi.advanceTimersByTimeAsync(800)
      expect(read).toHaveBeenCalledTimes(2)
      await vi.advanceTimersByTimeAsync(300)
      expect(read).toHaveBeenCalledTimes(3)
      expect(client.getQueryData(['catalog'])).toBe('fresh')
      unsubscribe()
      stop()
      client.clear()
    })

    it('refreshes another family on time while a long backoff waits across a forward step', async () => {
      const { client, coordinator, recovery, baseline, stop } = setup([
        { family: 'catalog', matches: key => key[0] === 'catalog' },
        { family: 'playlists', matches: key => key[0] === 'playlists' },
      ], { families: ['catalog', 'playlists'] })
      const failing = vi.fn().mockRejectedValue(new Error('503'))
      const read = vi.fn(async () => 'fresh')
      const unsubscribers = [
        new QueryObserver(client, { queryKey: ['catalog'], queryFn: failing }).subscribe(() => undefined),
        new QueryObserver(client, { queryKey: ['playlists'], queryFn: read }).subscribe(() => undefined),
      ]
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(15_500)
      expect(recovery.resourceReadFailed).toHaveBeenCalledTimes(5)
      const beforeHint = read.mock.calls.length
      vi.setSystemTime(Date.now() + 60_000)
      coordinator.hint(['playlists'])
      await vi.advanceTimersByTimeAsync(200)
      expect(read.mock.calls.length - beforeHint).toBe(1)
      expect(failing).toHaveBeenCalledTimes(5)
      unsubscribers.forEach(unsubscribe => unsubscribe())
      stop()
      client.clear()
    })

    it('keeps sampling on schedule across a backward step', async () => {
      const { client, baseline, stop } = setup([{
        family: 'catalog',
        matches: key => key[0] === 'catalog',
        sampleIntervalMs: 5000,
      }])
      const read = vi.fn(async () => 'fresh')
      const unsubscribe = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read }).subscribe(() => undefined)
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(1000)
      const beforeStep = read.mock.calls.length
      vi.setSystemTime(Date.now() - 60_000)
      // The first pass samples, so the next sample falls a full interval after it, not at 5 s on a clock that started at 0.
      await vi.advanceTimersByTimeAsync(4050)
      expect(read.mock.calls.length - beforeStep).toBe(0)
      await vi.advanceTimersByTimeAsync(100)
      expect(read.mock.calls.length - beforeStep).toBe(1)
      await vi.advanceTimersByTimeAsync(5000)
      expect(read.mock.calls.length - beforeStep).toBe(2)
      unsubscribe()
      stop()
      client.clear()
    })
  })

  describe('when the injected monotonic clock steps backward', () => {
    let offset = 0
    const now = () => offset + performance.now()

    it('holds back neither the next pass nor the next sample', async () => {
      offset = 100_000
      const { client, coordinator, baseline, stop } = setup([{
        family: 'catalog',
        matches: key => key[0] === 'catalog',
        sampleIntervalMs: 5000,
      }], { now })
      const read = vi.fn(async () => 'fresh')
      const unsubscribe = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read }).subscribe(() => undefined)
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(200)
      expect(read).toHaveBeenCalledTimes(2)
      offset -= 60_000
      coordinator.hint(['catalog'])
      await vi.advanceTimersByTimeAsync(200)
      expect(read).toHaveBeenCalledTimes(3)
      await vi.advanceTimersByTimeAsync(5000)
      expect(read).toHaveBeenCalledTimes(4)
      unsubscribe()
      stop()
      client.clear()
    })

    it('holds back no retry', async () => {
      offset = 100_000
      const { client, recovery, baseline, stop } = setup(undefined, { now })
      const read = vi.fn().mockResolvedValueOnce('initial').mockRejectedValueOnce(new Error('503')).mockResolvedValue('fresh')
      const unsubscribe = new QueryObserver(client, { queryKey: ['catalog'], queryFn: read }).subscribe(() => undefined)
      await vi.advanceTimersByTimeAsync(1)
      baseline()
      await vi.advanceTimersByTimeAsync(200)
      expect(recovery.resourceReadFailed).toHaveBeenCalledOnce()
      offset -= 60_000
      await vi.advanceTimersByTimeAsync(1100)
      expect(read).toHaveBeenCalledTimes(3)
      expect(client.getQueryData(['catalog'])).toBe('fresh')
      unsubscribe()
      stop()
      client.clear()
    })
  })
})
