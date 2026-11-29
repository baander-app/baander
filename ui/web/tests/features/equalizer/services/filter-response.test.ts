import { describe, expect, it } from 'vitest'
import { responseDb, type ResponseFilter } from '@/features/equalizer/services/filter-response'

const filter: ResponseFilter = { enabled: true, type: 'peaking', frequency: 1234, gain: 6, q: 0.3 }

describe('parametric response model', () => {
  it.each([44100, 48000])('keeps the center gain and legal low Q finite at %i Hz', sampleRate => {
    expect(responseDb([filter], 1234, sampleRate)).toBeCloseTo(6, 8)
    for (const type of ['peaking', 'lowshelf', 'highshelf'] as const) {
      for (const frequency of [20, 100, 1234, 10000, 20000]) {
        expect(Number.isFinite(responseDb([{ ...filter, type }], frequency, sampleRate))).toBe(true)
      }
    }
  })

  it('includes only enabled filters and the preamp', () => {
    expect(responseDb([{ ...filter, enabled: false }], 1234, 48000, -3)).toBe(-3)
    expect(responseDb([filter], 1234, 48000, -3)).toBeCloseTo(3, 8)
  })

  it('makes shelf Q alter the transition while retaining shelf endpoints', () => {
    const shelf = { ...filter, type: 'lowshelf' as const }
    expect(responseDb([shelf], 20, 48000)).toBeCloseTo(6, 1)
    expect(responseDb([shelf], 24000, 48000)).toBeCloseTo(0, 2)
    expect(responseDb([shelf], 600, 48000)).not.toBeCloseTo(responseDb([{ ...shelf, q: 1.4 }], 600, 48000), 1)
  })
})
