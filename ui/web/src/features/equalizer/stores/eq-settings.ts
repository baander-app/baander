import { decodeEqSettings, validateAudioPreferencePayload } from '@/features/settings/audio-preference-payload'
import type { VersionedEqSettings } from '@/features/settings/settings-actions'
import { useEqBandsStore } from './eq-bands-store'
import { useEqProcessingStore } from './eq-processing-store'

/** One typed snapshot shared by profiles, comparison and preference restoration. */
export function captureEqSettings(): VersionedEqSettings {
  const bands = useEqBandsStore.getState()
  const processing = useEqProcessingStore.getState()
  return {
    schemaVersion: 1,
    eqMode: bands.eqMode,
    preampDb: bands.preampDb,
    filters: bands.filters.map((filter) => ({ ...filter })),
    enabled: bands.enabled,
    bands: bands.bands.map((band) => ({ ...band })),
    preset: bands.preset,
    visualizerMode: bands.visualizerMode,
    compressionEnabled: processing.compressionEnabled,
    compressorThreshold: processing.compressorThreshold,
    compressorRatio: processing.compressorRatio,
    compressorKnee: processing.compressorKnee,
    compressorAttack: processing.compressorAttack,
    compressorRelease: processing.compressorRelease,
    masterGain: processing.masterGain,
    normalizationEnabled: processing.normalizationEnabled,
    targetLufs: processing.targetLufs,
    stereoEnabled: processing.stereoEnabled,
    stereoWidth: processing.stereoWidth,
    stereoMode: processing.stereoMode,
    crossfeedEnabled: processing.crossfeedEnabled,
    crossfeedPreset: processing.crossfeedPreset,
    loudnessContourEnabled: processing.loudnessContourEnabled,
    chainOrder: [...processing.chainOrder],
  }
}

/** Validate a partial local snapshot before either store or the audio graph changes. */
export function applyEqSettings(patch: Record<string, unknown>): void {
  const decoded = ['eqMode', 'filters', 'preampDb'].some((key) => Object.hasOwn(patch, key)) && !Object.hasOwn(patch, 'schemaVersion')
    ? { kind: 'supported' as const, patch }
    : decodeEqSettings(patch)
  if (decoded.kind === 'empty') return
  if (decoded.kind === 'unsupported') throw new Error('Unsupported equalizer settings')
  const validated = validateAudioPreferencePayload({ ...captureEqSettings(), ...decoded.patch })
  const { enabled, bands, preset, visualizerMode, eqMode, preampDb, filters, ...processing } = validated
  useEqBandsStore.getState().applySettings({ enabled, bands, preset, visualizerMode, eqMode, preampDb, filters })
  Reflect.deleteProperty(processing, 'schemaVersion')
  useEqProcessingStore.getState().applySettings(processing)
}
