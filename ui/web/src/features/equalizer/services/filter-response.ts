import type { ParametricEqFilter } from '@/features/settings/settings-actions'

export type ResponseFilter = ParametricEqFilter

export interface FilterCoefficients {
  feedforward: number[]
  feedback: number[]
}

// RBJ coefficients with Q-defined shelves (as used by Equalizer APO).
export function filterCoefficients(filter: ResponseFilter, sampleRate: number): FilterCoefficients {
  const frequency = Math.min(filter.frequency, sampleRate / 2 * 0.999)
  const omega = 2 * Math.PI * frequency / sampleRate
  const cosine = Math.cos(omega)
  const a = 10 ** (filter.gain / 40)
  const alpha = Math.sin(omega) / (2 * filter.q)
  const beta = 2 * Math.sqrt(a) * alpha
  let feedforward: number[]
  let feedback: number[]
  if (filter.type === 'peaking') {
    feedforward = [1 + alpha * a, -2 * cosine, 1 - alpha * a]
    feedback = [1 + alpha / a, -2 * cosine, 1 - alpha / a]
  } else if (filter.type === 'lowshelf') {
    feedforward = [
      a * (a + 1 - (a - 1) * cosine + beta),
      2 * a * (a - 1 - (a + 1) * cosine),
      a * (a + 1 - (a - 1) * cosine - beta),
    ]
    feedback = [
      a + 1 + (a - 1) * cosine + beta,
      -2 * (a - 1 + (a + 1) * cosine),
      a + 1 + (a - 1) * cosine - beta,
    ]
  } else {
    feedforward = [
      a * (a + 1 + (a - 1) * cosine + beta),
      -2 * a * (a - 1 + (a + 1) * cosine),
      a * (a + 1 + (a - 1) * cosine - beta),
    ]
    feedback = [
      a + 1 - (a - 1) * cosine + beta,
      2 * (a - 1 - (a + 1) * cosine),
      a + 1 - (a - 1) * cosine - beta,
    ]
  }
  return { feedforward, feedback }
}

function coefficientPower(coefficients: number[], omega: number): number {
  const real = coefficients.reduce((sum, value, index) => sum + value * Math.cos(omega * index), 0)
  const imaginary = coefficients.reduce((sum, value, index) => sum - value * Math.sin(omega * index), 0)
  return real * real + imaginary * imaginary
}

export function createResponseEvaluator(filters: ResponseFilter[], sampleRate: number, preampDb = 0): (frequency: number) => number {
  const coefficients = filters
    .filter(filter => filter.enabled)
    .map(filter => filterCoefficients(filter, sampleRate))

  return frequency => {
    const omega = 2 * Math.PI * frequency / sampleRate
    return coefficients.reduce((gain, { feedforward, feedback }) => {
      return gain + 10 * Math.log10(coefficientPower(feedforward, omega) / coefficientPower(feedback, omega))
    }, preampDb)
  }
}

export function responseDb(filters: ResponseFilter[], frequency: number, sampleRate: number, preampDb = 0): number {
  return createResponseEvaluator(filters, sampleRate, preampDb)(frequency)
}
