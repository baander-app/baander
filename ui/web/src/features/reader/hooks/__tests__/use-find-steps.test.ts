import { act, renderHook } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { useFindSteps } from '../use-find-steps'

const onGo = vi.fn()
const begin = { query: 'harbour', count: 4, isStepping: false, nextInSight: 2, onGo }

function start(options = begin) {
  onGo.mockReset()

  return renderHook((props: typeof begin) => useFindSteps(props), { initialProps: options })
}

describe('the steps through the finds', () => {
  it('begin at the first find in sight or behind it, and before it on the way back', () => {
    const { result } = start()
    act(() => result.current.step(1))
    expect(onGo).toHaveBeenLastCalledWith(2)
    act(() => result.current.step(-1))
    expect(onGo).toHaveBeenLastCalledWith(1)
  })

  it('go on from the chosen find until somebody has read on, and go round at both ends', () => {
    const { result, rerender } = start()
    act(() => result.current.step(1))
    rerender({ ...begin, isStepping: true })
    expect(result.current.chosen).toBe(2)
    act(() => result.current.step(1))
    expect(result.current.chosen).toBe(3)
    act(() => result.current.step(1))
    expect(result.current.chosen).toBe(0)
    act(() => result.current.step(-1))
    expect(result.current.chosen).toBe(3)
  })

  it('lead to the first find where all of them lie before what is in sight, and to the last one where none does', () => {
    const { result, rerender } = start({ ...begin, nextInSight: -1 })
    act(() => result.current.step(1))
    expect(onGo).toHaveBeenLastCalledWith(0)
    rerender({ ...begin, nextInSight: 0 })
    act(() => result.current.step(-1))
    expect(onGo).toHaveBeenLastCalledWith(3)
  })

  it('stay at the only find, and lead nowhere without one', () => {
    const { result, rerender } = start({ ...begin, count: 1, nextInSight: -1 })
    act(() => result.current.step(1))
    rerender({ ...begin, count: 1, isStepping: true })
    act(() => result.current.step(1))
    expect(onGo.mock.calls).toEqual([[0], [0]])
    rerender({ ...begin, count: 0, nextInSight: -1 })
    act(() => result.current.step(1))
    expect(onGo).toHaveBeenCalledTimes(2)
  })

  it('know no chosen find of other words, nor one that is no longer there', () => {
    const { result, rerender } = start({ ...begin, isStepping: true })
    act(() => result.current.choose(3))
    expect(result.current.chosen).toBe(3)
    rerender({ ...begin, isStepping: true, count: 2 })
    expect(result.current.chosen).toBeNull()
    rerender({ ...begin, isStepping: true, query: 'ferry' })
    expect(result.current.chosen).toBeNull()
  })
})
