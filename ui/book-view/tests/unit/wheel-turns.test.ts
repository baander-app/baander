import { describe, expect, it } from 'vitest'
import { WheelTurns } from '../../src/wheel-turns.ts'

/** The steps for some events, each of which comes `gap` ms after the one before. */
function stepsOf(deltas: readonly (number | readonly [number, number])[], gap: number, rightToLeft = false) {
  const turns = new WheelTurns()

  return deltas.flatMap((delta, index) => {
    const [deltaX, deltaY] = typeof delta === 'number' ? [0, delta] : delta

    return turns.stepOf({ deltaX, deltaY, deltaMode: 0, timeStamp: 1000 + index * gap }, rightToLeft) ?? []
  })
}

/** A swipe on a touchpad, which goes on for a while after the fingers have left it. */
const SWIPE = [4, 12, 30, 40, 40, 34, 28, 20, 14, 9, 5, 2, 1]

describe('the turns of a wheel', () => {
  it('are one for each notch, also for two that follow closely', () => {
    expect(stepsOf([100], 0)).toEqual([1])
    expect(stepsOf([100, 100], 31)).toEqual([1, 1])
    expect(stepsOf([100, -100, -100], 31)).toEqual([1, -1, -1])
  })

  it('are one for a swipe on a touchpad, however often it reports', () => {
    expect(stepsOf(SWIPE, 12)).toEqual([1])
    expect(stepsOf(SWIPE.map(delta => -delta), 12)).toEqual([-1])
  })

  it('begin anew when the touchpad has rested', () => {
    const turns = new WheelTurns()
    const swipe = (from: number) => SWIPE.map((deltaY, index) => (
      turns.stepOf({ deltaX: 0, deltaY, deltaMode: 0, timeStamp: from + index * 12 }, false)
    )).filter(step => step !== null)

    expect(swipe(1000)).toEqual([1])
    expect(swipe(1000 + SWIPE.length * 12 + 141)).toEqual([1])
  })

  it('need more than a touch of the wheel', () => {
    expect(stepsOf([10, 10, 10], 20)).toEqual([])
  })

  it('count lines as 16 px each', () => {
    const line = (deltaY: number) => new WheelTurns().stepOf({ deltaX: 0, deltaY, deltaMode: 1, timeStamp: 1000 }, false)

    expect(line(3)).toBe(1)
    expect(line(2)).toBeNull()
  })

  it('follow the way of the pages sideways, and not up and down', () => {
    expect(stepsOf([[100, 0]], 0)).toEqual([1])
    expect(stepsOf([[100, 0]], 0, true)).toEqual([-1])
    expect(stepsOf([[0, 100]], 0, true)).toEqual([1])
  })
})
