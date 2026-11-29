import { test, expect } from './audio-graph-harness'

type FilterType = 'peaking' | 'lowshelf' | 'highshelf'

// Analog prototype evaluated after the bilinear transform, independent of the
// production coefficient implementation and the browser's IIR filter response.
function referenceDb(type: FilterType, frequency: number, center: number, gain: number, q: number, sampleRate: number) {
  const r = Math.tan(Math.PI * frequency / sampleRate) / Math.tan(Math.PI * center / sampleRate)
  const a = 10 ** (gain / 40)
  const magnitude = (real: number, imaginary: number) => real * real + imaginary * imaginary
  if (type === 'peaking') {
    return 10 * Math.log10(magnitude(1 - r * r, a * r / q) / magnitude(1 - r * r, r / (a * q)))
  }
  const lowNumerator = magnitude(a * (a - r * r), a * Math.sqrt(a) * r / q)
  const lowDenominator = magnitude(1 - a * r * r, Math.sqrt(a) * r / q)
  return 10 * Math.log10(type === 'lowshelf' ? lowNumerator / lowDenominator : a ** 4 * lowDenominator / lowNumerator)
}

for (const sampleRate of [44100, 48000]) {
  for (const type of ['peaking', 'lowshelf', 'highshelf'] as const) {
    for (const q of [0.3, 1.4]) {
      test(`${type} Q ${q} renders at ${sampleRate} Hz with input preamp`, async ({ page, origin }) => {
        await page.goto(origin)
        const samples = await page.evaluate(async options => {
          return (window as unknown as {
            audioGraphFixture: { parametricImpulse(options: unknown): Promise<number[]> }
          }).audioGraphFixture.parametricImpulse(options)
        }, { sampleRate, filter: { type, frequency: 1234, gain: 6, q, enabled: true }, preampDb: -3 })
        for (const frequency of [100, 600, 1234, 3000, 10000]) {
          let real = 0
          let imaginary = 0
          samples.forEach((sample, index) => {
            const angle = 2 * Math.PI * frequency * index / sampleRate
            real += sample * Math.cos(angle)
            imaginary -= sample * Math.sin(angle)
          })
          const actualDb = 20 * Math.log10(Math.hypot(real, imaginary) / 0.1)
          expect(actualDb).toBeCloseTo(referenceDb(type, frequency, 1234, 6, q, sampleRate) - 3, 3)
        }
      })
    }
  }
}

test('EQ bypass removes preamp and the filter response', async ({ page, origin }) => {
  await page.goto(origin)
  const samples = await page.evaluate(async () => {
    return (window as unknown as {
      audioGraphFixture: { parametricImpulse(options: unknown): Promise<number[]> }
    }).audioGraphFixture.parametricImpulse({
      sampleRate: 48000,
      filter: { type: 'lowshelf', frequency: 1234, gain: 12, q: 0.3, enabled: true },
      preampDb: -12,
      enabled: false,
    })
  })
  expect(samples[0]).toBeCloseTo(0.1, 6)
  expect(samples.slice(1).every(sample => sample === 0)).toBe(true)
})
