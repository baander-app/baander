import { describe, expect, it, vi } from 'vitest'
import snapshots from '../../../../../../tests/Fixtures/Equalizer/snapshots.json'
import { decodeEqSettings, defaultEqSettings, validateAudioPreferencePayload } from '../audio-preference-payload'
import { applyEqSettings, captureEqSettings } from '@/features/equalizer/stores/eq-settings'
import { useEqBandsStore } from '@/features/equalizer/stores/eq-bands-store'

vi.mock('@/features/player/services/audio-service', () => ({ audioService: { getProcessor: () => null } }))

describe('shared equalizer snapshot contract', () => {
  for (const fixture of snapshots) {
    it(fixture.name, () => {
      expect(decodeEqSettings(fixture.value).kind).toBe(fixture.kind)
      if (fixture.complete) expect(validateAudioPreferencePayload(fixture.value).schemaVersion).toBe(1)
      else expect(() => validateAudioPreferencePayload(fixture.value)).toThrow()
    })
  }

  it('keeps unsupported and empty historical payloads intact', () => {
    const opaque = { futureValue: 'unchanged' }
    expect(decodeEqSettings(opaque).original).toBe(opaque)
    const before = captureEqSettings()
    applyEqSettings({})
    expect(captureEqSettings()).toEqual(before)
  })

  it('recognizes empty historical arrays without accepting nonempty arrays', () => {
    const empty: unknown[] = []
    const decoded = decodeEqSettings(empty)
    expect(decoded.kind).toBe('empty')
    expect(decoded.original).toBe(empty)
    expect(decodeEqSettings([1]).kind).toBe('unsupported')
    expect(() => validateAudioPreferencePayload(empty)).toThrow()
  })

  it('merges only saved partial fields and rejects invalid chains before mutation', () => {
    applyEqSettings({ ...defaultEqSettings(), masterGain: 4, compressorRatio: 5 })
    applyEqSettings({ enabled: false })
    expect(captureEqSettings()).toMatchObject({ masterGain: 4, compressorRatio: 5, enabled: false })
    const before = captureEqSettings()
    expect(() => applyEqSettings({ ...before, preampDb: Number.NaN })).toThrow()
    expect(captureEqSettings()).toEqual(before)
  })

  it('preserves absent parametric fields when applying historical partial settings', () => {
    const settings = defaultEqSettings()
    settings.eqMode = 'parametric'
    settings.preampDb = -6
    settings.filters = [{ enabled: true, type: 'peaking', frequency: 800, gain: 2, q: 4 }]
    applyEqSettings(settings as unknown as Record<string, unknown>)
    applyEqSettings({ masterGain: -3 })
    expect(captureEqSettings()).toMatchObject({ eqMode: 'parametric', preampDb: -6, filters: settings.filters, masterGain: -3 })
    expect(decodeEqSettings({ masterGain: -3 })).toMatchObject({ patch: { masterGain: -3 } })
  })

  it('round trips detached versioned parametric settings', () => {
    const settings = defaultEqSettings()
    settings.eqMode = 'parametric'
    settings.filters = [{ enabled: false, type: 'highshelf', frequency: 20000, gain: 24, q: 20 }]
    settings.preampDb = -24
    applyEqSettings(settings as unknown as Record<string, unknown>)
    const captured = captureEqSettings()
    expect(captured).toEqual(settings)
    captured.filters[0].gain = 1
    expect(captureEqSettings().filters[0].gain).toBe(24)
  })

  it('migrates numeric local bands without changing saved gains', () => {
    const migrated = useEqBandsStore.persist.getOptions().migrate?.({ bands: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10] }, 1)
    expect(migrated).toMatchObject({ eqMode: 'graphic', preampDb: 0, filters: [], bands: [{ gain: 1, q: 0.7 }, ...Array.from({ length: 9 }, (_, i) => ({ gain: i + 2, q: 0.7 }))] })
  })
})
