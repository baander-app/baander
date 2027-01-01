import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { useTimeInSight } from '../use-time-in-sight'

const onStayed = vi.fn()
let visibility: DocumentVisibilityState

const pass = (ms: number) => act(() => { vi.advanceTimersByTime(ms) })

function showTab(state: DocumentVisibilityState) {
  visibility = state
  act(() => { document.dispatchEvent(new Event('visibilitychange')) })
}

beforeEach(() => {
  visibility = 'visible'
  onStayed.mockReset()
  vi.useFakeTimers()
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

it('tells once when the same pages were in sight for 20 seconds', () => {
  renderHook(() => useTimeInSight(64, onStayed))
  pass(19_900)
  expect(onStayed).not.toHaveBeenCalled()
  pass(100)
  expect(onStayed).toHaveBeenCalledOnce()
  showTab('hidden')
  showTab('visible')
  pass(60_000)
  expect(onStayed).toHaveBeenCalledOnce()
})

it('begins anew for other pages, and counts nothing for none', () => {
  const { rerender } = renderHook(({ sight }: { sight: number | null }) => useTimeInSight(sight, onStayed), {
    initialProps: { sight: 64 as number | null },
  })
  pass(15_000)
  rerender({ sight: 80 })
  pass(15_000)
  expect(onStayed).not.toHaveBeenCalled()
  rerender({ sight: null })
  pass(60_000)
  expect(onStayed).not.toHaveBeenCalled()
})

it('stands still while the tab is hidden', () => {
  renderHook(() => useTimeInSight(64, onStayed))
  pass(15_000)
  showTab('hidden')
  pass(60_000)
  showTab('visible')
  pass(4_900)
  expect(onStayed).not.toHaveBeenCalled()
  pass(100)
  expect(onStayed).toHaveBeenCalledOnce()
})
