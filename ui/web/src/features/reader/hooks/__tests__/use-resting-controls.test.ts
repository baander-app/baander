import { act, renderHook } from '@testing-library/react'
import type { PointerEvent } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { CONTROLS, useRestingControls } from '../use-resting-controls'

const pages = document.createElement('div')
const controls = document.createElement('div')
const button = document.createElement('button')
let now: number

beforeEach(() => {
  now = 1000
  vi.useFakeTimers()
  controls.setAttribute(Object.keys(CONTROLS)[0], '')
  document.body.append(pages)
  pages.append(controls)
  controls.append(button)
  pages.getBoundingClientRect = () => ({ left: 224, top: 0, width: 1200, height: 900 }) as DOMRect
})

afterEach(() => {
  vi.useRealTimers()
  pages.remove()
})

const pass = (ms: number) => act(() => {
  now += ms
  vi.advanceTimersByTime(ms)
})

function start() {
  const { result } = renderHook(() => useRestingControls())
  /** Within the pages, which begin at 224 px. */
  const move = (x: number, y: number, target: Element = pages, pointerType = 'mouse') => act(() => {
    result.current.pointer.onPointerMove(
      { pointerType, target, currentTarget: pages, clientX: 224 + x, clientY: y, timeStamp: now } as unknown as PointerEvent,
    )
  })

  return { result, move }
}

describe('controls that rest', () => {
  it('stay away for a hand that trembles, and come back for a movement of 40 px within a second', () => {
    const { result, move } = start()
    pass(3000)
    expect(result.current.hidden).toBe(true)
    move(600, 400)
    move(606, 400)
    move(610, 400)
    expect(result.current.hidden).toBe(true)

    // Slowly, and never far enough within one second.
    for (let x = 620; x < 700; x += 10) {
      pass(400)
      move(x, 400)
    }
    expect(result.current.hidden).toBe(true)

    pass(1000)
    move(700, 400)
    move(716, 412)
    expect(result.current.hidden).toBe(true)
    move(736, 427)
    expect(result.current.hidden).toBe(false)
  })

  it('come back for the smallest movement near the upper or the lower edge', () => {
    const { result, move } = start()
    for (const y of [90, 810]) {
      act(() => result.current.pointer.onPointerLeave())
      pass(3000)
      move(600, y)
      expect(result.current.hidden).toBe(true)
      move(603, y)
      expect(result.current.hidden).toBe(false)
    }
  })

  it('stay while the mouse is on one of them, and rest after it has left or the control has gone', () => {
    const { result, move } = start()
    move(600, 20, button)
    pass(10_000)
    expect(result.current.hidden).toBe(false)
    move(600, 120)
    pass(2900)
    expect(result.current.hidden).toBe(false)
    pass(100)
    expect(result.current.hidden).toBe(true)

    move(600, 30)
    move(600, 20, button)
    pass(6000)
    expect(result.current.hidden).toBe(false)
    button.remove()
    pass(3000)
    expect(result.current.hidden).toBe(true)
  })

  it('do not listen to a finger that moves over the pages', () => {
    const { result, move } = start()
    pass(3000)
    move(100, 20, pages, 'touch')
    move(100, 90, pages, 'touch')
    expect(result.current).toMatchObject({ hidden: true, near: null })
  })
})

describe('the button that turns the page', () => {
  it('is near for a mouse in the outer eighth of its side, as long as the controls are there', () => {
    const { result, move } = start()
    move(149, 400)
    expect(result.current.near).toBe('left')
    move(151, 400)
    expect(result.current.near).toBeNull()
    move(1051, 400)
    expect(result.current.near).toBe('right')
    pass(3000)
    expect(result.current.near).toBeNull()
    move(1100, 400)
    expect(result.current.near).toBe('right')
    act(() => result.current.pointer.onPointerLeave())
    expect(result.current.near).toBeNull()
  })
})
