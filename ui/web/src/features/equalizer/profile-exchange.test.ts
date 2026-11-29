import { describe, expect, it } from 'vitest'
import autoEqCorrection from './__fixtures__/focal-clear-autoeq.txt?raw'
import { defaultEqSettings } from '@/features/settings/audio-preference-payload'
import { exportApoCorrection, exportBaanderProfile, importEqProfile, PROFILE_FILE_MAX_BYTES } from './profile-exchange'

const correction = '# Focal Clear — correction\r\nPreamp: -6.5 dB\r\nFilter 1: ON PK Fc 105 Hz Gain +3.2 dB Q 0.7\r\nFilter 2: OFF LSC Fc 42 Hz Gain -2.25 dB Q 0.64\r\nFilter 3: ON HSC Fc 10000 Hz Gain +1.5 dB Q 0.71\r\n'

function document(settings: Record<string, unknown>, schemaVersion = 1): string {
  return JSON.stringify({ format: 'baander-eq-profile', schemaVersion, name: 'Høretelefoner 日本', icon: 'headphones', settings })
}

describe('profile exchange', () => {
  it('round-trips the entire chain and presentation without account or binding fields', () => {
    const profile = {
      name: 'Høretelefoner 日本',
      icon: 'headphones' as const,
      payload: { ...defaultEqSettings(), compressionEnabled: true, compressorRatio: 6, stereoWidth: 0.8 },
      publicId: 'private-id',
      deviceId: 'private-output',
      version: 42,
    }
    const exported = exportBaanderProfile(profile)
    expect(importEqProfile(exported, 'ignored')).toEqual({ name: profile.name, icon: profile.icon, payload: profile.payload })
    expect(exported).not.toContain('private')
    expect(JSON.parse(exported)).not.toHaveProperty('version')
  })

  it('keeps deeply nested legacy exports within the import file limit', () => {
    let payload: Record<string, unknown> = { oldGain: 7 }
    for (let depth = 0; depth < 200; depth++) payload = { nested: payload }
    const profile = { name: 'Legacy', icon: 'custom' as const, payload }
    const exported = exportBaanderProfile(profile)
    expect(new TextEncoder().encode(exported).length).toBeLessThan(PROFILE_FILE_MAX_BYTES)
    expect(importEqProfile(exported, 'ignored')).toEqual(profile)
  })

  it('preserves empty PHP array payloads through a Bånder file', () => {
    const profile = { name: 'Empty historical profile', icon: 'custom' as const, payload: [] as [] }
    expect(importEqProfile(exportBaanderProfile(profile), 'ignored')).toEqual(profile)
  })

  it('preserves unsupported legacy content for lossless export and import', () => {
    const profile = { name: 'Legacy', icon: 'custom' as const, payload: { unknown: { values: [1, 'old'] } } }
    expect(importEqProfile(exportBaanderProfile(profile), 'ignored')).toEqual(profile)
    expect(() => exportApoCorrection(profile)).toThrow('saved parametric')
  })

  it('parses and round-trips CRLF, disabled filters, signed decimals and center shelves', () => {
    const profile = importEqProfile(correction, 'Focal Clear')
    expect(profile.payload).toMatchObject({
      preampDb: -6.5,
      compressionEnabled: false,
      normalizationEnabled: false,
      masterGain: 0,
      filters: [
        { enabled: true, type: 'peaking', frequency: 105, gain: 3.2, q: 0.7 },
        { enabled: false, type: 'lowshelf', frequency: 42, gain: -2.25, q: 0.64 },
        { enabled: true, type: 'highshelf', frequency: 10000, gain: 1.5, q: 0.71 },
      ],
    })
    expect(importEqProfile(exportApoCorrection(profile), profile.name)).toEqual(profile)
  })

  it.each(['Include: other.txt', 'Filter 1: ON LS 12dB Fc 80 Hz Gain 3 dB', 'Filter 1: ON PK Fc NaN Hz Gain 3 dB Q 1', 'Filter 1: ON PK Fc 10 Hz Gain 3 dB Q 1', 'Preamp: 25 dB'])('rejects unsupported or invalid lines: %s', (line) => {
    expect(() => importEqProfile(`Preamp: 0 dB\n${line}`, 'Headphones')).toThrow('Line 2:')
  })

  it('round-trips the AutoEq Focal Clear correction with both shelf types', () => {
    const profile = importEqProfile(autoEqCorrection, 'Focal Clear')
    if (Array.isArray(profile.payload)) throw new Error('The correction must contain settings.')
    expect(profile.payload.preampDb).toBe(-5.8)
    expect(profile.payload.filters).toHaveLength(10)
    expect(importEqProfile(exportApoCorrection(profile), profile.name)).toEqual(profile)
  })

  it('reports physical line numbers including leading blank lines', () => {
    expect(() => importEqProfile('\n# comment\n\nInclude: other.txt', 'Headphones')).toThrow('Line 4:')
  })

  it('rejects duplicate preamps and excessive filters before returning a profile', () => {
    expect(() => importEqProfile('Preamp: 0 dB\nPreamp: 1 dB', 'Headphones')).toThrow('Line 2:')
    expect(() => importEqProfile(Array(16).fill('Filter: ON PK Fc 100 Hz Gain 1 dB Q 1').join('\n'), 'Headphones')).toThrow('Line 16:')
  })

  it('rejects unknown versions, malformed current settings, oversized files and settings', () => {
    expect(() => importEqProfile(document({}, 2), 'Headphones')).toThrow('version')
    expect(() => importEqProfile(document({ ...defaultEqSettings(), preampDb: 25 }), 'Headphones')).toThrow()
    expect(() => importEqProfile(' '.repeat(PROFILE_FILE_MAX_BYTES + 1), 'Headphones')).toThrow('64 KiB')
    expect(() => importEqProfile(document({ opaque: 'a'.repeat(16384) }), 'Headphones')).toThrow('16 KiB')
  })

  it('does not export a graphic profile as a different parametric correction', () => {
    expect(() => exportApoCorrection({ name: 'Graphic', payload: { ...defaultEqSettings() } })).toThrow('saved parametric')
  })
})
