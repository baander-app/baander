import { isLoudnessTarget } from '@/features/equalizer/loudness-targets'
import { EQ_PRESETS, flatBands, type EqPresetName } from '@/features/equalizer/stores/eq-bands-store'
import { DEFAULT_CHAIN_ORDER, type ProcessingModule } from '@/features/equalizer/stores/eq-processing-store'
import { ENGINE_MODES, LEGACY_MODES } from '@/features/visualizer/types'
import type { ParametricEqFilter, VersionedEqSettings } from './settings-actions'

export const LEGACY_EQ_FIELDS = [
  'enabled', 'bands', 'preset', 'visualizerMode', 'compressionEnabled',
  'compressorThreshold', 'compressorRatio', 'compressorKnee', 'compressorAttack',
  'compressorRelease', 'masterGain', 'normalizationEnabled', 'targetLufs',
  'stereoEnabled', 'stereoWidth', 'stereoMode', 'crossfeedEnabled',
  'crossfeedPreset', 'loudnessContourEnabled', 'chainOrder',
]
const VISUALIZER_MODES = [...ENGINE_MODES, ...LEGACY_MODES]

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function record(value: unknown): Record<string, unknown> {
  if (!isRecord(value)) throw new Error('Invalid audio preferences object')
  return value
}

function exactFields(value: Record<string, unknown>, fields: readonly string[]) {
  const keys = Object.keys(value)
  if (keys.length !== fields.length || fields.some((key) => !Object.hasOwn(value, key))) {
    throw new Error('Invalid audio preference fields')
  }
}

function boolean(value: unknown): boolean {
  if (typeof value !== 'boolean') throw new Error('Invalid audio preference boolean')
  return value
}

function number(value: unknown, min: number, max: number): number {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < min || value > max) throw new Error('Invalid audio preference number')
  return value
}

function choice<T extends string | number>(value: unknown, choices: readonly T[]): T {
  const result = choices.find((item) => item === value)
  if (result === undefined) throw new Error('Invalid audio preference choice')
  return result
}

function isPreset(value: string): value is EqPresetName {
  return Object.hasOwn(EQ_PRESETS, value)
}

function bands(value: unknown): Array<{ gain: number; q: number }> {
  if (!Array.isArray(value) || value.length !== 10) throw new Error('Invalid audio preference bands')
  return Array.from(value, (item: unknown) => {
    const band = record(item)
    exactFields(band, ['gain', 'q'])
    return { gain: number(band.gain, -12, 12), q: number(band.q, 0.1, 10) }
  })
}

function chain(value: unknown): ProcessingModule[] {
  if (!Array.isArray(value) || value.length !== DEFAULT_CHAIN_ORDER.length) throw new Error('Invalid audio preference chain')
  const modules = Array.from(value, (item: unknown) => choice(item, DEFAULT_CHAIN_ORDER))
  if (new Set(modules).size !== DEFAULT_CHAIN_ORDER.length) throw new Error('Invalid audio preference chain permutation')
  return modules
}

/** Validate the complete remote snapshot before any store is changed. */
export function validateAudioPreferencePayload(value: unknown): VersionedEqSettings {
  const p = record(value)
  const versioned = Object.hasOwn(p, 'schemaVersion')
  exactFields(p, versioned ? [...LEGACY_EQ_FIELDS, 'schemaVersion', 'eqMode', 'preampDb', 'filters'] : LEGACY_EQ_FIELDS)
  if (versioned && p.schemaVersion !== 1) throw new Error('Unsupported audio preference version')
  if (!isLoudnessTarget(p.targetLufs)) throw new Error('Invalid loudness target')
  return {
    schemaVersion: 1,
    eqMode: versioned ? choice(p.eqMode, ['graphic', 'parametric']) : 'graphic',
    preampDb: versioned ? number(p.preampDb, -24, 24) : 0,
    filters: versioned ? filters(p.filters) : [],
    enabled: boolean(p.enabled),
    bands: bands(p.bands),
    preset: choice(p.preset, Object.keys(EQ_PRESETS).filter(isPreset)),
    visualizerMode: choice(p.visualizerMode, VISUALIZER_MODES),
    compressionEnabled: boolean(p.compressionEnabled),
    compressorThreshold: number(p.compressorThreshold, -50, 0),
    compressorRatio: number(p.compressorRatio, 1, 20),
    compressorKnee: number(p.compressorKnee, 0, 40),
    compressorAttack: number(p.compressorAttack, 0.1, 100),
    compressorRelease: number(p.compressorRelease, 10, 1000),
    masterGain: number(p.masterGain, -12, 12),
    normalizationEnabled: boolean(p.normalizationEnabled),
    targetLufs: p.targetLufs,
    stereoEnabled: boolean(p.stereoEnabled),
    stereoWidth: number(p.stereoWidth, 0, 2),
    stereoMode: choice(p.stereoMode, ['normal', 'mid', 'side']),
    crossfeedEnabled: boolean(p.crossfeedEnabled),
    crossfeedPreset: choice(p.crossfeedPreset, ['light', 'normal', 'heavy']),
    loudnessContourEnabled: boolean(p.loudnessContourEnabled),
    chainOrder: chain(p.chainOrder),
  }
}

function filters(value: unknown): ParametricEqFilter[] {
  if (!Array.isArray(value) || value.length > 15) throw new Error('Invalid parametric filters')
  return Array.from(value, (item: unknown) => {
    const filter = record(item)
    exactFields(filter, ['enabled', 'type', 'frequency', 'gain', 'q'])
    return {
      enabled: boolean(filter.enabled),
      type: choice(filter.type, ['peaking', 'lowshelf', 'highshelf']),
      frequency: number(filter.frequency, 20, 20000),
      gain: number(filter.gain, -24, 24),
      q: number(filter.q, 0.1, 20),
    }
  })
}

export type DecodedEqSettings =
  | { kind: 'empty'; original: Record<string, unknown> | unknown[] }
  | { kind: 'supported'; original: Record<string, unknown>; patch: Partial<VersionedEqSettings> }
  | { kind: 'unsupported'; original: unknown }

/** Preserve historical data; validate only fields actually present, without filling absent fields. */
export function decodeEqSettings(value: unknown): DecodedEqSettings {
  if (Array.isArray(value) && value.length === 0) return { kind: 'empty', original: value }
  if (!isRecord(value)) return { kind: 'unsupported', original: value }
  const fields = Object.keys(value)
  if (fields.length === 0) return { kind: 'empty', original: value }

  try {
    if (Object.hasOwn(value, 'schemaVersion')) {
      return {
        kind: 'supported',
        original: value,
        patch: validateAudioPreferencePayload(value),
      }
    }
    if (fields.some(field => !LEGACY_EQ_FIELDS.includes(field))) {
      return { kind: 'unsupported', original: value }
    }
    const validated = validateAudioPreferencePayload({ ...defaultEqSettingsLegacy(), ...value })
    const patch: Partial<VersionedEqSettings> = fields.length === LEGACY_EQ_FIELDS.length
      ? { eqMode: 'graphic', preampDb: 0, filters: [] }
      : {}
    for (const key of fields) {
      Object.assign(patch, { [key]: validated[key as keyof VersionedEqSettings] })
    }
    return { kind: 'supported', original: value, patch }
  } catch {
    return { kind: 'unsupported', original: value }
  }
}

function defaultEqSettingsLegacy() {
  return {
    enabled: true,
    bands: flatBands(),
    preset: 'FLAT',
    visualizerMode: 'spectrum',
    compressionEnabled: false,
    compressorThreshold: -24,
    compressorRatio: 3,
    compressorKnee: 30,
    compressorAttack: 3,
    compressorRelease: 250,
    masterGain: 0,
    normalizationEnabled: false,
    targetLufs: -14,
    stereoEnabled: false,
    stereoWidth: 1,
    stereoMode: 'normal',
    crossfeedEnabled: false,
    crossfeedPreset: 'normal',
    loudnessContourEnabled: false,
    chainOrder: [...DEFAULT_CHAIN_ORDER],
  }
}

export function defaultEqSettings(): VersionedEqSettings {
  return validateAudioPreferencePayload(defaultEqSettingsLegacy())
}
