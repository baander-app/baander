import { act, renderHook, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PropsWithChildren } from 'react'
import { useOutputAssignments, outputAssignmentsQueryKey } from '../use-output-assignments'
import { useEqOutputsStore } from '../../stores/eq-outputs-store'
import { bindOutputSink, rememberManualOutput, rememberPhysicalOutput } from '../../services/output-bindings'

const mocks = vi.hoisted(() => ({
  principal: 'account',
  token: 'browser-token',
  sink: '',
  selectProfile: vi.fn(),
  list: vi.fn(),
  devices: vi.fn(),
  stopSink: vi.fn(),
  stopProcessor: vi.fn(),
  subscribeProcessor: vi.fn(),
  subscribeSink: vi.fn(),
  route: vi.fn(),
  enumerate: vi.fn(),
}))
vi.mock('@/features/auth/stores/auth-store', () => {
  const state = () => ({ principalSessionId: mocks.principal, user: { publicId: mocks.principal }, isAuthenticated: true })
  return { useAuthStore: Object.assign((selector: (value: ReturnType<typeof state>) => unknown) => selector(state()), { getState: state }) }
})
vi.mock('@/features/session/utils/device-id', () => ({ getDeviceId: () => mocks.token }))
vi.mock('@/shared/api-client/gen/endpoints', () => ({ getDeviceList: mocks.devices }))
vi.mock('../../api/output-assignments-api', () => ({ listOutputAssignments: mocks.list }))
vi.mock('../../stores/eq-profiles-store', () => {
  const state = { profiles: [{ publicId: 'profile-one' }, { publicId: 'profile-two' }], loaded: true, selectProfile: mocks.selectProfile }
  return { useEqProfilesStore: Object.assign((selector: (value: typeof state) => unknown) => selector(state), { getState: () => state }) }
})
vi.mock('@/features/player/services/audio-service', () => {
  const processor = {
    getAudioOutputSinkId: () => mocks.sink,
    subscribeAudioOutput: mocks.subscribeSink,
    setAudioOutput: mocks.route,
  }
  return { audioService: { getProcessor: () => processor, subscribeProcessor: mocks.subscribeProcessor } }
})

const ownDevice = { publicId: 'device-one', deviceId: 'browser-token', name: 'Office' }
const assignment = { publicId: 'assignment', devicePublicId: 'device-one', outputKey: 'output-one', label: 'Headphones', profilePublicId: 'profile-one' }

beforeEach(() => {
  vi.clearAllMocks()
  mocks.principal = crypto.randomUUID()
  mocks.sink = ''
  mocks.route.mockImplementation(async (sink: string) => {
    mocks.sink = sink
    return true
  })
  mocks.enumerate.mockResolvedValue([])
  Object.defineProperty(navigator, 'mediaDevices', {
    configurable: true,
    value: {
      enumerateDevices: mocks.enumerate,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    },
  })
  mocks.list.mockResolvedValue([assignment])
  mocks.devices.mockResolvedValue({ data: [ownDevice] })
  mocks.subscribeSink.mockReturnValue(mocks.stopSink)
  mocks.subscribeProcessor.mockReturnValue(mocks.stopProcessor)
  useEqOutputsStore.getState().reset()
})

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  const wrapper = ({ children }: PropsWithChildren) => <QueryClientProvider client={client}>{children}</QueryClientProvider>
  const hook = renderHook(useOutputAssignments, { wrapper })
  return { ...hook, client }
}

describe('output assignment lifetime', () => {
  it('resolves the installation token to its owned public device ID', async () => {
    const hook = setup()
    await waitFor(() => expect(useEqOutputsStore.getState().devicePublicId).toBe('device-one'))
    expect(mocks.selectProfile).not.toHaveBeenCalled()
    hook.unmount()
    expect(mocks.stopSink).toHaveBeenCalled()
    expect(mocks.stopProcessor).toHaveBeenCalled()
  })

  it('applies only the selected local output and restores working settings when its assignment disappears', async () => {
    const hook = setup()
    await waitFor(() => expect(useEqOutputsStore.getState().devicePublicId).toBe('device-one'))
    act(() => useEqOutputsStore.getState().selectOutput({ key: 'output-one', label: 'Headphones', kind: 'manual' }))
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    mocks.list.mockResolvedValue([])
    await act(async () => { await hook.client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(mocks.principal) }) })
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith(null))
    hook.unmount()
  })

  it('preserves a session profile override across unrelated assignment refreshes', async () => {
    const hook = setup()
    await waitFor(() => expect(useEqOutputsStore.getState().devicePublicId).toBe('device-one'))
    act(() => useEqOutputsStore.getState().selectOutput({ key: 'output-one', label: 'Headphones', kind: 'manual' }))
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenCalledTimes(1))
    mocks.list.mockResolvedValue([assignment, { ...assignment, publicId: 'remote', devicePublicId: 'remote-device', profilePublicId: 'profile-two' }])
    await act(async () => { await hook.client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(mocks.principal) }) })
    expect(mocks.selectProfile).toHaveBeenCalledTimes(1)
    hook.unmount()
  })

  it('does not infer ownership from a legacy token or a single remote installation', async () => {
    mocks.devices.mockResolvedValue({ data: [{ ...ownDevice, deviceId: 'another-token' }] })
    const hook = setup()
    await waitFor(() => expect(mocks.list).toHaveBeenCalled())
    expect(useEqOutputsStore.getState().devicePublicId).toBeNull()
    expect(mocks.selectProfile).not.toHaveBeenCalled()
    hook.unmount()
  })

  it('keeps the selected binding after an unsuccessful authoritative read', async () => {
    const hook = setup()
    await waitFor(() => expect(useEqOutputsStore.getState().devicePublicId).toBe('device-one'))
    act(() => useEqOutputsStore.getState().selectOutput({ key: 'output-one', label: 'Headphones', kind: 'manual' }))
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    mocks.list.mockRejectedValue(new Error('Offline'))
    await act(async () => { await hook.client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(mocks.principal) }) })
    expect(mocks.selectProfile).toHaveBeenCalledTimes(1)
    expect(useEqOutputsStore.getState().assignments).toEqual([assignment])
    hook.unmount()
  })

  it('forgets selection when the registered device disappears', async () => {
    const hook = setup()
    await waitFor(() => expect(useEqOutputsStore.getState().devicePublicId).toBe('device-one'))
    act(() => useEqOutputsStore.getState().selectOutput({ key: 'output-one', label: 'Headphones', kind: 'manual' }))
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    mocks.devices.mockResolvedValue({ data: [] })
    mocks.list.mockResolvedValue([])
    await act(async () => { await hook.client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(mocks.principal) }) })
    await waitFor(() => expect(useEqOutputsStore.getState().selectedOutput).toBeNull())
    expect(mocks.selectProfile).toHaveBeenLastCalledWith(null)
    hook.unmount()
  })

  it('restores a remembered manual output only after confirming its assignment', async () => {
    useEqOutputsStore.getState().setAccountData([ownDevice], 'device-one', [])
    rememberManualOutput({ key: 'output-one', label: 'Headphones' })
    const hook = setup()
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    expect(useEqOutputsStore.getState().selectedOutput?.kind).toBe('manual')
    hook.unmount()
  })

  it('restores a permitted physical output on startup and context replacement, then disposes its route', async () => {
    useEqOutputsStore.getState().setAccountData([ownDevice], 'device-one', [])
    rememberPhysicalOutput({ key: 'output-one', sinkId: 'physical-headphones', label: 'Headphones' })
    mocks.enumerate.mockResolvedValue([{ kind: 'audiooutput', deviceId: 'physical-headphones', label: 'Headphones' }])
    const hook = setup()
    await waitFor(() => expect(mocks.sink).toBe('physical-headphones'))
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    mocks.route.mockClear()
    act(() => {
      mocks.sink = ''
      mocks.subscribeProcessor.mock.calls[0][0]()
    })
    await waitFor(() => expect(mocks.route).toHaveBeenCalledWith('physical-headphones'))
    hook.unmount()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    await waitFor(() => expect(mocks.route).toHaveBeenLastCalledWith(''))
    expect(mocks.sink).toBe('')
  })

  it('restores a recognized sink without opening the equalizer panel', async () => {
    mocks.sink = 'physical-headphones'
    useEqOutputsStore.getState().setAccountData([ownDevice], 'device-one', [])
    bindOutputSink('output-one', mocks.sink)
    const hook = setup()
    await waitFor(() => expect(mocks.selectProfile).toHaveBeenLastCalledWith('profile-one'))
    expect(useEqOutputsStore.getState().selectedOutput?.key).toBe('output-one')
    hook.unmount()
  })
})
