import { expect, it } from 'vitest'
import { edgeWidth } from '../../src/edge.ts'

it('is an eighth of one page, and never less than a finger needs', () => {
  expect(edgeWidth(360, 1)).toBe(48)
  expect(edgeWidth(800, 1)).toBe(100)
  expect(edgeWidth(1216, 2)).toBe(76)
  expect(edgeWidth(600, 2)).toBe(48)
})
