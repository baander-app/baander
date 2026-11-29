import type { ParametricEqFilter } from '@/features/settings/settings-actions'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { createEqWorkingStorage } from '../eq-working-storage'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import { audioService } from '@/features/player/services/audio-service'

import type { VisualizerMode } from '@/features/visualizer/types'

export type { VisualizerMode }
export type EqPresetName = keyof typeof EQ_PRESETS

export interface BandConfig {
  gain: number
  q: number
}

export const EQ_BANDS = [
  { frequency: 31.5, label: '31.5' },
  { frequency: 63, label: '63' },
  { frequency: 125, label: '125' },
  { frequency: 250, label: '250' },
  { frequency: 500, label: '500' },
  { frequency: 1000, label: '1K' },
  { frequency: 2000, label: '2K' },
  { frequency: 4000, label: '4K' },
  { frequency: 8000, label: '8K' },
  { frequency: 16000, label: '16K' },
] as const

export const DEFAULT_Q = 0.7

export const EQ_PRESETS = {
  FLAT: new Array(10).fill(0) as number[],
  ROCK: [4, 3, 1, -1, -2, 0, 1, 3, 4, 4],
  POP: [-1, 1, 3, 4, 3, 0, -1, -1, 1, 2],
  JAZZ: [3, 2, 0, 2, -2, -2, 0, 1, 3, 3],
  CLASSICAL: [4, 3, 2, 1, -1, -1, 0, 2, 3, 4],
  BASS: [6, 5, 4, 2, 0, -1, -2, -2, -1, 0],
  TREBLE: [0, -1, -2, -1, 0, 1, 3, 4, 5, 6],
  VOCAL: [-2, -1, 0, 2, 4, 4, 2, 0, -1, -2],
  LOUDNESS: [6, 5, 4, 2, 0, -1, -2, -3, -4, -5],
} as const

export function flatBands(): BandConfig[] {
  return EQ_PRESETS.FLAT.map((gain) => ({ gain, q: DEFAULT_Q }))
}

export function presetToBands(preset: EqPresetName): BandConfig[] {
  return EQ_PRESETS[preset].map((gain) => ({ gain, q: DEFAULT_Q }))
}

export interface EqBandsState {
  enabled: boolean
  eqMode: 'graphic' | 'parametric'
  preampDb: number
  filters: ParametricEqFilter[]
  setEqMode: (mode: 'graphic' | 'parametric') => void
  setPreampDb: (gain: number) => void
  setFilters: (filters: ParametricEqFilter[]) => void
  setFilter: (index: number, filter: Partial<ParametricEqFilter>) => void
  addFilter: () => void
  removeFilter: (index: number) => void
  bands: BandConfig[]
  preset: EqPresetName
  visualizerMode: VisualizerMode
  showSystemPanel: boolean

  applySettings: (settings: Partial<Pick<EqBandsState, 'enabled' | 'bands' | 'preset' | 'visualizerMode' | 'eqMode' | 'preampDb' | 'filters'>>) => void
  // Actions
  setEnabled: (enabled: boolean) => void
  setBandGain: (index: number, gain: number) => void
  setBandQ: (index: number, q: number) => void
  setBand: (index: number, gain: number, q: number) => void
  setPreset: (preset: EqPresetName) => void
  cyclePreset: () => void
  setVisualizerMode: (mode: VisualizerMode) => void
  toggleSystemPanel: () => void
}

function sameBands(left: BandConfig[], right: BandConfig[]): boolean {
  return left.length === right.length && left.every((band, index) => band.gain === right[index].gain && band.q === right[index].q)
}

function isValidFilter(filter: ParametricEqFilter): boolean {
  return typeof filter.enabled === 'boolean'
    && ['peaking', 'lowshelf', 'highshelf'].includes(filter.type)
    && Number.isFinite(filter.frequency) && filter.frequency >= 20 && filter.frequency <= 20000
    && Number.isFinite(filter.gain) && filter.gain >= -24 && filter.gain <= 24
    && Number.isFinite(filter.q) && filter.q >= 0.1 && filter.q <= 20
}

function sameFilters(left: ParametricEqFilter[], right: ParametricEqFilter[]): boolean {
  return left.length === right.length && left.every((filter, index) => {
    const current = right[index]
    return filter.enabled === current.enabled
      && filter.type === current.type
      && filter.frequency === current.frequency
      && filter.gain === current.gain
      && filter.q === current.q
  })
}

function applyBandsToProcessor(bands: BandConfig[]) {
  const processor = audioService.getProcessor()
  processor?.updateEQBands(bands)
}

export const reapplyBandsState = () => {
  const { enabled, bands, filters, preampDb, eqMode } = useEqBandsStore.getState()
  const processor = audioService.getProcessor()
  if (!processor) return

  applyBandsToProcessor(enabled && eqMode === 'graphic' ? bands : flatBands())
  processor.updateParametricEQ(filters, preampDb, eqMode, enabled)
}

export const useEqBandsStore = create<EqBandsState>()(
  withStoreDebug('equalizer.eq-bands', persist(
    withNoopGuard((set, get) => ({
      enabled: true,
      eqMode: 'graphic',
      preampDb: 0,
      filters: [],
      setEqMode: (eqMode) => get().applySettings({ eqMode }),
      setPreampDb: (preampDb) => {
        if (Number.isFinite(preampDb) && preampDb >= -24 && preampDb <= 24) get().applySettings({ preampDb })
      },
      setFilters: (filters) => {
        if (filters.length > 15 || !filters.every(isValidFilter)) return
        get().applySettings({ filters: filters.map((filter) => ({ ...filter })) })
      },
      setFilter: (index, filter) => {
        if (!get().filters[index]) return
        get().setFilters(get().filters.map((current, i) => i === index ? { ...current, ...filter } : current))
      },
      addFilter: () => get().setFilters([...get().filters, { enabled: true, type: 'peaking', frequency: 1000, gain: 0, q: 0.7 }]),
      removeFilter: (index) => get().setFilters(get().filters.filter((_, i) => i !== index)),
      bands: flatBands(),
      preset: 'FLAT',
      visualizerMode: 'spectrum',
      showSystemPanel: false,

      applySettings: (settings) => {
        const state = get()
        const next = { ...settings }
        if (next.bands && sameBands(state.bands, next.bands)) next.bands = state.bands
        if (next.filters && sameFilters(next.filters, state.filters)) next.filters = state.filters
        if (Object.entries(next).every(([key, value]) => state[key as keyof EqBandsState] === value)) return
        set(next)
        if (next.bands !== undefined || next.enabled !== undefined || next.filters !== undefined || next.eqMode !== undefined || next.preampDb !== undefined) reapplyBandsState()
      },

      setEnabled: (enabled) => {
        if (get().enabled === enabled) return
        set({ enabled })
        reapplyBandsState()
      },

      setBandGain: (index, gain) => {
        const current = get().bands[index]
        if (!current || current.gain === gain) return
        const newBands = get().bands.map((b, i) => (i === index ? { ...b, gain } : b))
        set({ bands: newBands, preset: 'FLAT' })
        if (get().enabled && get().eqMode === 'graphic') applyBandsToProcessor(newBands)
      },

      setBandQ: (index, q) => {
        const current = get().bands[index]
        if (!current || current.q === q) return
        const newBands = get().bands.map((b, i) => (i === index ? { ...b, q } : b))
        set({ bands: newBands, preset: 'FLAT' })
        if (get().enabled && get().eqMode === 'graphic') applyBandsToProcessor(newBands)
      },

      setBand: (index, gain, q) => {
        const current = get().bands[index]
        if (!current || (current.gain === gain && current.q === q)) return
        const newBands = get().bands.map((b, i) => (i === index ? { gain, q } : b))
        set({ bands: newBands, preset: 'FLAT' })
        if (get().enabled && get().eqMode === 'graphic') applyBandsToProcessor(newBands)
      },

      setPreset: (preset) => {
        const bands = presetToBands(preset)
        if (get().preset === preset && sameBands(get().bands, bands)) return
        set({ bands, preset })
        if (get().enabled && get().eqMode === 'graphic') applyBandsToProcessor(bands)
      },

      cyclePreset: () => {
        const presetOrder: EqPresetName[] = [
          'FLAT', 'ROCK', 'POP', 'JAZZ', 'CLASSICAL',
          'BASS', 'TREBLE', 'VOCAL', 'LOUDNESS',
        ]
        const { preset } = get()
        const currentIndex = presetOrder.indexOf(preset)
        const nextPreset = presetOrder[(currentIndex + 1) % presetOrder.length]
        get().setPreset(nextPreset)
      },

      setVisualizerMode: (mode) => {
        if (get().visualizerMode !== mode) set({ visualizerMode: mode })
      },

      toggleSystemPanel: () => {
        set((s) => ({ showSystemPanel: !s.showSystemPanel }))
      },
    })),
    {
      name: 'baander-eq-bands',
      storage: createEqWorkingStorage(),
      version: 4,
      partialize: (state) => ({
        enabled: state.enabled,
        eqMode: state.eqMode,
        preampDb: state.preampDb,
        filters: state.filters,
        bands: state.bands,
        preset: state.preset,
        visualizerMode: state.visualizerMode,
        showSystemPanel: state.showSystemPanel,
      }),
      migrate: (persisted, version) => {
        if (version < 2) {
          // v1: { enabled, bands: number[], preset, compressionEnabled, masterGain, ... }
          const old = persisted as Record<string, unknown>
          const oldBands = old.bands as number[] | undefined
          const migratedBands = oldBands
            ? oldBands.map((gain) => ({ gain, q: DEFAULT_Q }))
            : flatBands()

          persisted = { ...old, bands: migratedBands }
        }
        if (version < 3) {
          // v3: added new visualizer modes — reset unknown modes to 'spectrum'
          const VALID_MODES = ['spectrum', 'meters', 'phase', 'enhanced-spectrum', 'circular', 'spectrogram', 'particles']
          const old = persisted as Record<string, unknown>
          const mode = old.visualizerMode as string | undefined
          if (!mode || !VALID_MODES.includes(mode)) {
            persisted = { ...old, visualizerMode: 'spectrum' }
          }
        }
        if (version < 4) persisted = { ...(persisted as Record<string, unknown>), eqMode: 'graphic', preampDb: 0, filters: [] }
        return persisted
      },
    },
  )),
)
