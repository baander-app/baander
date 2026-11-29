import { beforeEach, describe, expect, it, vi } from 'vitest'
import { projectLegacyEq, readLegacyEqSource } from './eq-recovery'
import { createEqWorkingStorage, setEqStorageAccount } from './eq-working-storage'

vi.mock('@/features/player/services/audio-service', () => ({ audioService: { getProcessor: () => null } }))

const envelope = (state: Record<string, unknown>, version: number) => JSON.stringify({ state, version })

beforeEach(() => {
  localStorage.clear()
  setEqStorageAccount(null)
})

describe('legacy recovery projection', () => {
  it('preserves numeric band gains and applies the historical Q without consulting current stores', () => {
    const gains = [-12, -6, 0, 1, 2, 3, 4, 5, 6, 12]
    const source = { bands: envelope({ bands: gains, enabled: false, showSystemPanel: true }, 1), processing: null }
    const snapshot = projectLegacyEq(source)
    expect(snapshot).toMatchObject({ schemaVersion: 1, eqMode: 'graphic', preampDb: 0, filters: [], enabled: false })
    expect(snapshot.bands).toEqual(gains.map(gain => ({ gain, q: 0.7 })))
    expect(source.bands).toBe(envelope({ bands: gains, enabled: false, showSystemPanel: true }, 1))
  })

  it('retains custom processing and gain/Q values across both original keys', () => {
    const bands = Array.from({ length: 10 }, () => ({ gain: -4, q: 2 }))
    expect(projectLegacyEq({ bands: envelope({ bands }, 3), processing: envelope({ masterGain: -5, stereoEnabled: true, stereoWidth: 1.5 }, 1) }))
      .toMatchObject({ bands, masterGain: -5, stereoEnabled: true, stereoWidth: 1.5 })
  })

  it.each([
    '{',
    'null',
    envelope({}, 4),
    envelope({}, -1),
    envelope({}, 1.5),
    JSON.stringify({ state: [] }),
    envelope({ bands: [1, 2] }, 1),
    envelope({ unknownSetting: 'retained' }, 3),
    envelope({ masterGain: 100 }, 3),
  ])('refuses unsupported data without rewriting its source: %s', raw => {
    localStorage.setItem('baander-eq-bands', raw)
    const source = readLegacyEqSource()
    expect(() => projectLegacyEq(source!)).toThrow()
    expect(readLegacyEqSource()).toEqual(source)
  })

  it('distinguishes absent original keys from an existing empty state', () => {
    expect(readLegacyEqSource()).toBeNull()
    localStorage.setItem('baander-eq-processing', envelope({}, 1))
    expect(readLegacyEqSource()).toEqual({ bands: null, processing: envelope({}, 1) })
  })
})

describe('account-scoped working storage', () => {
  it('freezes both original keys while anonymous and different accounts write or clear working data', () => {
    const originalBands = envelope({ enabled: false }, 3)
    const originalProcessing = envelope({ masterGain: -3 }, 1)
    localStorage.setItem('baander-eq-bands', originalBands)
    localStorage.setItem('baander-eq-processing', originalProcessing)
    const storage = createEqWorkingStorage<{ enabled?: boolean; masterGain?: number }>()!
    expect(storage.getItem('baander-eq-bands')).toEqual(JSON.parse(originalBands))
    storage.setItem('baander-eq-bands', { state: { enabled: true }, version: 4 })
    storage.setItem('baander-eq-processing', { state: { masterGain: 1 }, version: 1 })
    for (const account of ['listener-one', 'listener-two']) {
      setEqStorageAccount(account)
      expect(storage.getItem('baander-eq-bands')).toBeNull()
      storage.setItem('baander-eq-bands', { state: { enabled: false }, version: 4 })
      storage.removeItem('baander-eq-processing')
    }
    expect(readLegacyEqSource()).toEqual({ bands: originalBands, processing: originalProcessing })
    setEqStorageAccount(null)
    expect(storage.getItem('baander-eq-bands')).toEqual({ state: { enabled: true }, version: 4 })
  })

  it('reads each account’s stored state only under its own identity', () => {
    const storage = createEqWorkingStorage<{ masterGain: number }>()!
    setEqStorageAccount('listener-one')
    storage.setItem('baander-eq-processing', { state: { masterGain: -2 }, version: 1 })
    setEqStorageAccount('listener-two')
    expect(storage.getItem('baander-eq-processing')).toBeNull()
    storage.setItem('baander-eq-processing', { state: { masterGain: 2 }, version: 1 })
    setEqStorageAccount('listener-one')
    expect(storage.getItem('baander-eq-processing')).toEqual({ state: { masterGain: -2 }, version: 1 })
  })
})
