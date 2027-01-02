import { act, renderHook } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { DEFAULT_LOOK, nextSize, useBookLook, useBookLookStore } from '../book-look-store'

function signIn(publicId: string) {
  act(() => useAuthStore.setState({ user: { publicId } as never }))
}

afterEach(() => {
  useAuthStore.setState(useAuthStore.getInitialState())
  useBookLookStore.setState(useBookLookStore.getInitialState())
})

describe('the look of books', () => {
  it('is kept for each account that reads on the device', () => {
    const { result } = renderHook(() => useBookLook())
    signIn('ghita')
    act(() => result.current.chooseLook({ size: 150, pages: 'scroll' }))
    expect(result.current.look).toEqual({ ...DEFAULT_LOOK, size: 150, pages: 'scroll' })

    signIn('ove')
    expect(result.current.look).toEqual(DEFAULT_LOOK)
    signIn('ghita')
    expect(result.current.look.size).toBe(150)
  })

  it('takes the defaults for what an earlier version did not store', () => {
    signIn('ghita')
    act(() => useBookLookStore.setState({ looks: { ghita: { simple: true, size: 125, paper: 'warm' } } }))
    const { result } = renderHook(() => useBookLook())

    expect(result.current.look).toEqual({ ...DEFAULT_LOOK, simple: true, size: 125, paper: 'warm' })
  })

  it('goes through the sizes and stays at the ends of the row', () => {
    expect(nextSize(100, 1)).toBe(110)
    expect(nextSize(125, -1)).toBe(110)
    expect(nextSize(300, 1)).toBe(300)
    expect(nextSize(70, -1)).toBe(70)
  })
})
