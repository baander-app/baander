import { create } from 'zustand'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import type { OutputAssignment } from '../api/output-assignments-api'

export interface RegisteredOutputDevice {
  publicId: string
  deviceId: string
  name: string
}

export interface SelectedOutput {
  key: string
  label: string
  kind: 'manual' | 'browser'
  sinkId?: string
}

export interface AvailableAudioOutput {
  sinkId: string
  label: string
}

interface EqOutputsState {
  availableOutputs: AvailableAudioOutput[]
  setAvailableOutputs: (outputs: AvailableAudioOutput[]) => void
  devices: RegisteredOutputDevice[]
  devicePublicId: string | null
  assignments: OutputAssignment[]
  selectedOutput: SelectedOutput | null
  status: string
  pending: boolean
  generation: number
  setAccountData: (devices: RegisteredOutputDevice[], devicePublicId: string | null, assignments: OutputAssignment[]) => void
  selectOutput: (output: SelectedOutput | null, status?: string) => void
  setStatus: (status: string, pending?: boolean) => void
  invalidate: () => void
  reset: () => void
}

export const useEqOutputsStore = create<EqOutputsState>()(withStoreDebug('equalizer.outputs', withNoopGuard((set) => ({
  availableOutputs: [],
  devices: [],
  devicePublicId: null,
  assignments: [],
  selectedOutput: null,
  status: '',
  pending: false,
  generation: 0,
  setAvailableOutputs: (availableOutputs) => set({ availableOutputs }),
  setAccountData: (devices, devicePublicId, assignments) => set((state) => ({
    devices,
    devicePublicId,
    assignments,
    ...(state.devicePublicId !== devicePublicId ? {
      selectedOutput: null,
      generation: state.generation + 1,
    } : {}),
  })),
  selectOutput: (selectedOutput, status = '') => set((state) => ({
    selectedOutput,
    status,
    pending: false,
    generation: state.generation + 1,
  })),
  setStatus: (status, pending = false) => set({ status, pending }),
  invalidate: () => set((state) => ({ generation: state.generation + 1, pending: false })),
  reset: () => set((state) => ({
    availableOutputs: [],
    devices: [],
    devicePublicId: null,
    assignments: [],
    selectedOutput: null,
    status: '',
    pending: false,
    generation: state.generation + 1,
  })),
}))))
