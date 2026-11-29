import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useEqOutputsStore } from '../../stores/eq-outputs-store'
import { bindOutputSink, outputSinkId, rememberPhysicalOutput, rememberedPhysicalOutput } from '../output-bindings'
import { chooseAvailableOutput, chooseBrowserOutput, checkOutputConnection, disposeOutputSession, refreshAvailableOutputs, restorePhysicalOutput, recognizeCurrentOutput, selectNamedOutput } from '../output-selection'

const mock = vi.hoisted(() => ({
  principal: 'account-one',
  sink: '',
  route: vi.fn<(sink: string) => Promise<boolean>>(),
  pick: vi.fn(),
  enumerate: vi.fn(),
}))

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ principalSessionId: mock.principal, user: { publicId: mock.principal } }) },
}))
vi.mock('@/features/player/services/audio-service', () => {
  const processor = { setAudioOutput: mock.route, getAudioOutputSinkId: () => mock.sink }
  return { audioService: { getProcessor: () => processor } }
})

const assignment = {
  publicId: 'assignment',
  devicePublicId: 'registered-device',
  profilePublicId: 'profile',
  outputKey: 'output:headphones',
  label: 'Headphones',
}

beforeEach(() => {
  mock.principal = crypto.randomUUID()
  mock.sink = ''
  mock.route.mockReset().mockImplementation(async sink => {
    mock.sink = sink
    return true
  })
  mock.pick.mockReset()
  mock.enumerate.mockReset()
  Object.defineProperty(navigator, 'mediaDevices', {
    configurable: true,
    value: { selectAudioOutput: mock.pick, enumerateDevices: mock.enumerate },
  })
  useEqOutputsStore.getState().reset()
  useEqOutputsStore.getState().setAccountData([], 'registered-device', [assignment])
})

describe('output selection', () => {
  it('offers already-permitted concrete outputs without requesting access', async () => {
    mock.enumerate.mockResolvedValue([
      { kind: 'audiooutput', deviceId: 'default', label: 'Default headphones' },
      { kind: 'audiooutput', deviceId: 'headphones', label: 'Headphones' },
      { kind: 'audiooutput', deviceId: 'hidden', label: '' },
      { kind: 'audioinput', deviceId: 'microphone', label: 'Microphone' },
    ])
    await refreshAvailableOutputs()
    expect(useEqOutputsStore.getState().availableOutputs).toEqual([{ sinkId: 'headphones', label: 'Headphones' }])
    await chooseAvailableOutput('headphones')
    expect(mock.pick).not.toHaveBeenCalled()
    expect(mock.route).toHaveBeenCalledWith('headphones')
    expect(useEqOutputsStore.getState().selectedOutput?.sinkId).toBe('headphones')
  })

  it('ignores an output choice absent from the permitted list', async () => {
    await chooseAvailableOutput('unpermitted')
    expect(mock.route).not.toHaveBeenCalled()
  })

  it('restores the last explicit physical choice on a new default-route context without prompting', async () => {
    rememberPhysicalOutput({ key: assignment.outputKey, sinkId: 'headphones', label: 'Headphones' })
    mock.enumerate.mockResolvedValue([{ kind: 'audiooutput', deviceId: 'headphones', label: 'Headphones' }])
    await restorePhysicalOutput()
    expect(mock.pick).not.toHaveBeenCalled()
    expect(mock.route).toHaveBeenCalledWith('headphones')
    expect(useEqOutputsStore.getState().selectedOutput?.key).toBe(assignment.outputKey)
    expect(mock.sink).toBe('headphones')
  })

  it('does not prompt or restore a physical choice absent from the permitted output list', async () => {
    rememberPhysicalOutput({ key: assignment.outputKey, sinkId: 'headphones', label: 'Headphones' })
    mock.enumerate.mockResolvedValue([{ kind: 'audiooutput', deviceId: 'headphones', label: '' }])
    await restorePhysicalOutput()
    expect(mock.pick).not.toHaveBeenCalled()
    expect(mock.route).not.toHaveBeenCalled()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(useEqOutputsStore.getState().status).toContain('unavailable')
  })

  it('verifies routing during automatic physical restoration', async () => {
    rememberPhysicalOutput({ key: assignment.outputKey, sinkId: 'headphones', label: 'Headphones' })
    mock.enumerate.mockResolvedValue([{ kind: 'audiooutput', deviceId: 'headphones', label: 'Headphones' }])
    mock.route.mockResolvedValue(true)
    await restorePhysicalOutput()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(mock.sink).toBe('')
  })

  it('clears a remembered physical choice after an external switch to default', () => {
    mock.sink = 'headphones'
    bindOutputSink(assignment.outputKey, 'headphones')
    rememberPhysicalOutput({ key: assignment.outputKey, sinkId: 'headphones', label: 'Headphones' })
    recognizeCurrentOutput()
    mock.sink = ''
    recognizeCurrentOutput()
    expect(rememberedPhysicalOutput()).toBeNull()
  })

  it('disposes the route and selected account output without clearing its saved choice', async () => {
    mock.sink = 'headphones'
    rememberPhysicalOutput({ key: assignment.outputKey, sinkId: 'headphones', label: 'Headphones' })
    recognizeCurrentOutput()
    disposeOutputSession()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(useEqOutputsStore.getState().devicePublicId).toBeNull()
    await restorePhysicalOutput()
    expect(mock.route).toHaveBeenCalledWith('')
    expect(mock.sink).toBe('')
  })

  it('only requests permission on selection and verifies the actual route', async () => {
    expect(mock.pick).not.toHaveBeenCalled()
    mock.pick.mockResolvedValue({ deviceId: 'headphones', label: 'Headphones' })
    await chooseBrowserOutput()
    expect(mock.route).toHaveBeenCalledWith('headphones')
    expect(useEqOutputsStore.getState().selectedOutput?.key).toMatch(/^output:/)
    expect(outputSinkId(useEqOutputsStore.getState().selectedOutput!.key)).toBe('headphones')
  })

  it('does not treat an accepted picker result as proof of routing', async () => {
    mock.pick.mockResolvedValue({ deviceId: 'headphones', label: 'Headphones' })
    mock.route.mockResolvedValue(true)
    await chooseBrowserOutput()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(useEqOutputsStore.getState().status).toContain('cannot route')
  })

  it('supports a named output on the default route without permission', async () => {
    mock.sink = 'headphones'
    await selectNamedOutput('manual:desk', 'Desk speakers')
    expect(mock.route).toHaveBeenCalledWith('')
    expect(mock.pick).not.toHaveBeenCalled()
    expect(useEqOutputsStore.getState().selectedOutput).toEqual({ key: 'manual:desk', label: 'Desk speakers', kind: 'manual' })
  })

  it('offers manual selection for unavailable and denied permission', async () => {
    mock.pick.mockRejectedValue(new DOMException('Denied', 'NotAllowedError'))
    await chooseBrowserOutput()
    expect(useEqOutputsStore.getState().status).toContain('not granted')
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: {} })
    await chooseBrowserOutput()
    expect(useEqOutputsStore.getState().status).toContain('unavailable')
    expect(mock.route).not.toHaveBeenCalled()
  })

  it.each(['denied', 'unavailable'])('reconciles an in-flight route when a newer picker is %s', async outcome => {
    let completeRoute!: () => void
    mock.route.mockImplementationOnce(sink => new Promise(resolve => {
      completeRoute = () => {
        mock.sink = sink
        resolve(true)
      }
    }))
    mock.pick.mockResolvedValueOnce({ deviceId: 'headphones', label: 'Headphones' })
    const firstSelection = chooseBrowserOutput()
    await vi.waitFor(() => expect(mock.route).toHaveBeenCalledWith('headphones'))
    if (outcome === 'denied') {
      mock.pick.mockRejectedValueOnce(new DOMException('Denied', 'NotAllowedError'))
    } else {
      Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: {} })
    }
    const deniedSelection = chooseBrowserOutput()
    completeRoute()
    await Promise.all([firstSelection, deniedSelection])

    expect(mock.sink).toBe('headphones')
    expect(useEqOutputsStore.getState().selectedOutput).toMatchObject({
      kind: 'browser',
      sinkId: 'headphones',
    })
    expect(useEqOutputsStore.getState().status).toContain(outcome === 'denied' ? 'not granted' : 'unavailable')
  })

  it.each(['principal', 'selection'])('does not reconcile a denied picker after a newer %s wins', async change => {
    let completeRoute!: () => void
    mock.route.mockImplementationOnce(sink => new Promise(resolve => {
      completeRoute = () => {
        mock.sink = sink
        resolve(true)
      }
    }))
    mock.pick.mockResolvedValueOnce({ deviceId: 'headphones', label: 'Headphones' })
    const firstSelection = chooseBrowserOutput()
    await vi.waitFor(() => expect(mock.route).toHaveBeenCalledWith('headphones'))
    mock.pick.mockRejectedValueOnce(new DOMException('Denied', 'NotAllowedError'))
    const deniedSelection = chooseBrowserOutput()
    await Promise.resolve()

    let latestSelection: Promise<void> | undefined
    if (change === 'principal') {
      mock.principal = 'account-two'
      useEqOutputsStore.getState().reset()
    } else {
      latestSelection = selectNamedOutput('manual:desk', 'Desk speakers')
    }
    completeRoute()
    await Promise.all([firstSelection, deniedSelection, latestSelection])

    expect(useEqOutputsStore.getState().selectedOutput).toEqual(change === 'principal'
      ? null
      : { key: 'manual:desk', label: 'Desk speakers', kind: 'manual' })
    expect(useEqOutputsStore.getState().status).not.toContain('not granted')
  })

  it('ignores a permission result after the principal changes', async () => {
    let complete!: (value: unknown) => void
    mock.pick.mockImplementation(() => new Promise(resolve => { complete = resolve }))
    const selection = chooseBrowserOutput()
    mock.principal = 'account-two'
    complete({ deviceId: 'headphones', label: 'Headphones' })
    await selection
    expect(mock.route).not.toHaveBeenCalled()
  })

  it('ignores a permission result after another output wins', async () => {
    let complete!: (value: unknown) => void
    mock.pick.mockImplementation(() => new Promise(resolve => { complete = resolve }))
    const selection = chooseBrowserOutput()
    await selectNamedOutput('manual:desk', 'Desk speakers')
    complete({ deviceId: 'headphones', label: 'Headphones' })
    await selection
    expect(mock.route).toHaveBeenCalledTimes(1)
    expect(useEqOutputsStore.getState().selectedOutput?.key).toBe('manual:desk')
  })

  it('ignores permission after the registered device is forgotten', async () => {
    let complete!: (value: unknown) => void
    mock.pick.mockImplementation(() => new Promise(resolve => { complete = resolve }))
    const selection = chooseBrowserOutput()
    useEqOutputsStore.getState().setAccountData([], null, [])
    complete({ deviceId: 'headphones', label: 'Headphones' })
    await selection
    expect(mock.route).not.toHaveBeenCalled()
  })

  it('keeps browser sink bindings inside their account', () => {
    bindOutputSink('stable-output', 'headphones')
    expect(outputSinkId('stable-output')).toBe('headphones')
    mock.principal = 'another-account'
    expect(outputSinkId('stable-output')).toBeUndefined()
  })

  it('does not use matching labels to bind an unknown physical output', async () => {
    bindOutputSink('output:headphones', 'headphones')
    mock.pick.mockResolvedValue({ deviceId: 'other-headphones', label: 'Headphones' })
    await chooseBrowserOutput()
    expect(useEqOutputsStore.getState().selectedOutput?.key).not.toBe('output:headphones')
    expect(outputSinkId('output:headphones')).toBe('headphones')
  })

  it('recognizes identifiers only within the current registered device', () => {
    bindOutputSink('output:headphones', 'headphones')
    mock.sink = 'headphones'
    useEqOutputsStore.getState().setAccountData([], 'another-device', [assignment])
    recognizeCurrentOutput()
    expect(useEqOutputsStore.getState().selectedOutput?.label).toBe('Audio output')
    useEqOutputsStore.getState().setAccountData([], 'registered-device', [assignment])
    recognizeCurrentOutput()
    expect(useEqOutputsStore.getState().selectedOutput?.label).toBe('Headphones')
  })

  it('retains the stable key after an explicit reconnect to a rotated identifier', async () => {
    mock.pick.mockResolvedValue({ deviceId: 'rotated', label: 'Headphones' })
    bindOutputSink('output:headphones', 'headphones')
    await chooseBrowserOutput('output:headphones')
    expect(mock.pick).toHaveBeenCalledWith({ deviceId: 'headphones' })
    expect(useEqOutputsStore.getState().selectedOutput?.key).toBe('output:headphones')
    expect(outputSinkId('output:headphones')).toBe('rotated')
    expect(useEqOutputsStore.getState().assignments[0].outputKey).toBe('output:headphones')
  })

  it('clears recognition and returns to the default route after unplugging', async () => {
    mock.sink = 'headphones'
    recognizeCurrentOutput()
    mock.enumerate.mockResolvedValue([{ kind: 'audiooutput', deviceId: 'default', label: 'Default' }])
    await checkOutputConnection()
    expect(mock.route).toHaveBeenCalledWith('')
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(useEqOutputsStore.getState().status).toContain('disconnected')
  })

  it('reports routing failures without applying the chosen correction', async () => {
    mock.pick.mockResolvedValue({ deviceId: 'headphones', label: 'Headphones' })
    mock.route.mockRejectedValue(new Error('Unavailable'))
    await chooseBrowserOutput()
    expect(useEqOutputsStore.getState().selectedOutput).toBeNull()
    expect(useEqOutputsStore.getState().status).toContain('routing failed')
  })
})
