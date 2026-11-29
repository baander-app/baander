import { audioService } from '@/features/player/services/audio-service'
import { bindOutputSink, outputKeyForSink, outputSinkId, rememberManualOutput, rememberedPhysicalOutput, rememberPhysicalOutput } from './output-bindings'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useEqOutputsStore, type SelectedOutput } from '../stores/eq-outputs-store'

interface OutputPickerDevices extends MediaDevices {
  selectAudioOutput?: (options?: { deviceId?: string }) => Promise<MediaDeviceInfo>
}

let routing: Promise<unknown> = Promise.resolve()
let routingCount = 0

export function isRoutingOutput(): boolean {
  return routingCount > 0
}

function currentOperation() {
  const principal = useAuthStore.getState().principalSessionId
  const { devicePublicId, generation } = useEqOutputsStore.getState()
  return () => {
    const state = useEqOutputsStore.getState()
    return principal === useAuthStore.getState().principalSessionId
      && devicePublicId === state.devicePublicId
      && generation === state.generation
  }
}

async function routeOutput(output: SelectedOutput | null, isCurrent: () => boolean, status?: string): Promise<void> {
  routingCount++
  const operation = routing.catch(() => undefined).then(async () => {
    if (!isCurrent()) return
    const processor = audioService.getProcessor()
    const sink = output?.kind === 'browser' ? output.sinkId ?? '' : ''
    try {
      const supported = await processor?.setAudioOutput(sink)
      if (!isCurrent()) return
      if (audioService.getProcessor() !== processor) {
        useEqOutputsStore.getState().setStatus('The audio connection changed. Choose the output again.')
        return
      }
      const actualSink = processor?.getAudioOutputSinkId()
      if ((output?.kind === 'browser' && (!supported || actualSink !== sink))
        || (output?.kind !== 'browser' && actualSink && actualSink !== 'default')) {
        useEqOutputsStore.getState().selectOutput(null, 'This browser cannot route to that output. Select a named output on the default route.')
        return
      }
      if (output?.kind === 'browser') {
        bindOutputSink(output.key, sink)
        rememberPhysicalOutput({ key: output.key, sinkId: sink, label: output.label })
        rememberManualOutput(null)
      } else if (output?.kind === 'manual') {
        rememberManualOutput(output)
        rememberPhysicalOutput(null)
      }
      useEqOutputsStore.getState().selectOutput(output,
        status ?? (output?.kind === 'manual' ? 'Named output selected on the browser default route.' : 'Audio output connected.'))
    } catch {
      if (isCurrent()) {
        useEqOutputsStore.getState().selectOutput(null, 'Audio routing failed. Select a named output on the default route.')
      }
    }
  }).finally(() => { routingCount-- })
  routing = operation
  await operation
}

export async function selectNamedOutput(key: string, label: string): Promise<void> {
  useEqOutputsStore.getState().invalidate()
  const isCurrent = currentOperation()
  useEqOutputsStore.getState().setStatus('Selecting output…', true)
  await routeOutput({ key, label, kind: 'manual' }, isCurrent)
}

async function finishUnroutedSelection(isCurrent: () => boolean, status: string): Promise<void> {
  await routing.catch(() => undefined)
  if (!isCurrent()) return
  recognizeCurrentOutput()
  useEqOutputsStore.getState().setStatus(status)
}

/** Invoke directly from a click; browsers require transient user activation. */
export async function chooseBrowserOutput(previousKey?: string): Promise<void> {
  const devices = navigator.mediaDevices as OutputPickerDevices | undefined
  useEqOutputsStore.getState().invalidate()
  const isCurrent = currentOperation()
  if (!devices?.selectAudioOutput) {
    await finishUnroutedSelection(isCurrent, useEqOutputsStore.getState().availableOutputs.length
      ? 'Choose from the available audio outputs, or use a named output.'
      : 'Output selection is unavailable. Use a named output on the default route.')
    return
  }
  useEqOutputsStore.getState().setStatus('Waiting for output permission…', true)
  try {
    const previousSink = previousKey ? outputSinkId(previousKey) : undefined
    const device = await devices.selectAudioOutput(previousSink ? { deviceId: previousSink } : undefined)
    if (!isCurrent()) return
    await routeOutput({
      key: previousKey ?? outputKeyForSink(device.deviceId) ?? `output:${crypto.randomUUID()}`,
      sinkId: device.deviceId,
      label: device.label || 'Audio output',
      kind: 'browser',
    }, isCurrent)
  } catch {
    await finishUnroutedSelection(isCurrent, 'Output permission was not granted. Use a named output on the default route.')
  }
}

export function recognizeCurrentOutput(preserveRestoration = false): void {
  if (isRoutingOutput()) return
  const processor = audioService.getProcessor()
  const sink = processor?.getAudioOutputSinkId()
  const state = useEqOutputsStore.getState()
  if (!preserveRestoration && state.selectedOutput?.kind === 'browser' && state.selectedOutput.sinkId !== sink) {
    rememberPhysicalOutput(null)
  }
  if (state.selectedOutput?.kind === 'manual' && !sink) return
  if (!sink || sink === 'default') {
    if (state.selectedOutput) state.selectOutput(null, 'The browser default output is active. Select a named output to restore its profile.')
    return
  }
  const key = outputKeyForSink(sink) ?? `output:${crypto.randomUUID()}`
  bindOutputSink(key, sink)
  if (state.selectedOutput?.key === key) return
  const assignment = state.assignments.find(item => item.devicePublicId === state.devicePublicId && item.outputKey === key)
  state.selectOutput({ key, sinkId: sink, label: assignment?.label ?? 'Audio output', kind: 'browser' })
}

export async function checkOutputConnection(): Promise<void> {
  const selected = useEqOutputsStore.getState().selectedOutput
  if (selected?.kind !== 'browser' || !navigator.mediaDevices?.enumerateDevices) return
  const isCurrent = currentOperation()
  try {
    const devices = await navigator.mediaDevices.enumerateDevices()
    if (!isCurrent()) return
    const sink = selected.sinkId
    if (!devices.some(device => device.kind === 'audiooutput' && device.deviceId === sink)) {
      rememberPhysicalOutput(null)
      useEqOutputsStore.getState().selectOutput(null, 'Audio output disconnected. Select a named output on the default route.')
      await routeOutput(null, currentOperation(), 'Audio output disconnected. Select a named output on the default route.')
    }
  } catch {
    if (isCurrent()) useEqOutputsStore.getState().setStatus('Could not check connected outputs. Select a named output if recognition is unavailable.')
  }
}

export function rebindSelectedOutput(outputKey: string): void {
  const state = useEqOutputsStore.getState()
  const output = state.selectedOutput
  if (output?.kind !== 'browser' || !output.sinkId) return
  bindOutputSink(outputKey, output.sinkId)
  rememberPhysicalOutput({ key: outputKey, sinkId: output.sinkId, label: output.label })
  state.selectOutput({ ...output, key: outputKey })
}

export async function refreshAvailableOutputs(): Promise<void> {
  if (!navigator.mediaDevices?.enumerateDevices) return
  const isCurrent = currentOperation()
  try {
    const devices = await navigator.mediaDevices.enumerateDevices()
    if (!isCurrent()) return
    const outputs = devices.filter(device => device.kind === 'audiooutput' && device.label
      && device.deviceId && device.deviceId !== 'default' && device.deviceId !== 'communications')
      .map(device => ({ sinkId: device.deviceId, label: device.label }))
    useEqOutputsStore.getState().setAvailableOutputs(outputs)
  } catch {
    if (isCurrent()) useEqOutputsStore.getState().setAvailableOutputs([])
  }
}

export async function chooseAvailableOutput(sinkId: string): Promise<void> {
  const output = useEqOutputsStore.getState().availableOutputs.find(item => item.sinkId === sinkId)
  if (!output) return
  useEqOutputsStore.getState().invalidate()
  const isCurrent = currentOperation()
  useEqOutputsStore.getState().setStatus('Selecting output…', true)
  await routeOutput({
    key: outputKeyForSink(sinkId) ?? `output:${crypto.randomUUID()}`,
    sinkId,
    label: output.label,
    kind: 'browser',
  }, isCurrent)
}

export async function restorePhysicalOutput(): Promise<void> {
  const isCurrent = currentOperation()
  await routing.catch(() => undefined)
  if (!isCurrent()) return
  const output = rememberedPhysicalOutput()
  const processor = audioService.getProcessor()
  if (!output || !processor || !navigator.mediaDevices?.enumerateDevices) return
  const state = useEqOutputsStore.getState()
  if (!state.assignments.some(item => item.devicePublicId === state.devicePublicId && item.outputKey === output.key)) return
  const sink = processor.getAudioOutputSinkId()
  if (sink && sink !== 'default') {
    recognizeCurrentOutput(true)
    return
  }
  try {
    const devices = await navigator.mediaDevices.enumerateDevices()
    if (!isCurrent() || audioService.getProcessor() !== processor) return
    if (!devices.some(device => device.kind === 'audiooutput' && device.deviceId === output.sinkId && device.label)) {
      useEqOutputsStore.getState().selectOutput(null, 'The saved audio output is unavailable. Select an output to restore its profile.')
      return
    }
    await routeOutput({ ...output, kind: 'browser' }, isCurrent)
  } catch {
    if (isCurrent()) useEqOutputsStore.getState().setStatus('The saved audio output could not be restored. Select an output to continue.')
  }
}

export function disposeOutputSession(): void {
  const processor = audioService.getProcessor()
  useEqOutputsStore.getState().reset()
  routingCount++
  routing = routing.catch(() => undefined).then(async () => {
    if (processor && audioService.getProcessor() === processor) await processor.setAudioOutput('')
  }).catch(() => undefined).finally(() => { routingCount-- })
}
