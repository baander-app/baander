import { expect, it } from 'vitest'
import { frameLabel } from '../frame-label'

it.each([
  [{ width: 1920, height: 1080 }, '1080p'],
  [{ width: 1080, height: 1920 }, '1080p'],
  [{ width: 720, height: 480 }, '480p'],
  [{ height: 720 }, '720p'],
  [{ width: 0, height: 0 }, null],
  [{}, null]
])('names %o %s', (frame, label) => {
  expect(frameLabel(frame)).toBe(label)
})
