import { act, renderHook } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { DEFAULT_VIEW, useReaderView, useReaderViewStore, useReadingDirection } from '../reader-view-store'

function signIn(name: string) {
  const publicId = name.toLowerCase()
  act(() => useAuthStore.setState({ user: { publicId, email: `${publicId}@baander.app`, name, roles: [] } }))
}

const kept = () => JSON.parse(localStorage.getItem('baander-reader-view') ?? 'null') as { state: unknown } | null

afterEach(() => {
  act(() => {
    useAuthStore.setState(useAuthStore.getInitialState())
    useReaderViewStore.setState(useReaderViewStore.getInitialState())
  })
  localStorage.removeItem('baander-reader-view')
})

describe('the view of the reader', () => {
  it('belongs to the account that chose it, on this device', () => {
    signIn('Ghita')
    const { result } = renderHook(() => useReaderView())
    expect(result.current.view).toEqual(DEFAULT_VIEW)
    act(() => result.current.chooseView({ paper: 'inverted' }))
    act(() => result.current.chooseView({ layout: 'one' }))

    signIn('Ove')
    expect(result.current.view).toEqual(DEFAULT_VIEW)
    signIn('Ghita')
    expect(result.current.view).toEqual({ ...DEFAULT_VIEW, paper: 'inverted', layout: 'one' })
  })

  it('stays after a new start', async () => {
    useReaderViewStore.getState().choose('ghita', { fit: 'width' })
    expect(kept()?.state).toEqual({ views: { ghita: { ...DEFAULT_VIEW, fit: 'width' } }, directions: {} })

    const stored = localStorage.getItem('baander-reader-view')!
    useReaderViewStore.setState({ views: {} })
    localStorage.setItem('baander-reader-view', stored)
    await useReaderViewStore.persist.rehydrate()
    expect(useReaderViewStore.getState().views.ghita.fit).toBe('width')
  })
})

describe('the reading direction of a title', () => {
  const TALES = { publicId: 'tales', rightToLeft: true }
  const HARBOUR = { publicId: 'harbour', rightToLeft: false }

  it('is its own, until a member chooses another one for this title alone', () => {
    signIn('Ghita')
    const { result: tales, rerender } = renderHook(title => useReadingDirection(title), { initialProps: TALES })
    const { result: harbour } = renderHook(() => useReadingDirection(HARBOUR))
    expect([tales.current.rightToLeft, harbour.current.rightToLeft]).toEqual([true, false])

    act(() => tales.current.chooseDirection(false))
    expect([tales.current.rightToLeft, harbour.current.rightToLeft]).toEqual([false, false])
    // The choice is the direction itself: a title that is corrected later is still read that way.
    rerender({ ...TALES, rightToLeft: false })
    expect(tales.current.rightToLeft).toBe(false)

    signIn('Ove')
    rerender(TALES)
    expect(tales.current.rightToLeft).toBe(true)
  })

  it('leaves nothing behind when the own direction of the title is chosen again', () => {
    signIn('Ghita')
    const { result } = renderHook(() => useReadingDirection(TALES))
    act(() => result.current.chooseDirection(false))
    expect(kept()?.state).toMatchObject({ directions: { ghita: { tales: 'leftToRight' } } })
    act(() => result.current.chooseDirection(true))
    expect(kept()?.state).toMatchObject({ directions: { ghita: {} } })
  })

  it('is no choice in what was stored before there was one, which stays as it was', async () => {
    const former = { ...DEFAULT_VIEW, paper: 'warm' }
    localStorage.setItem('baander-reader-view', JSON.stringify({ state: { views: { ghita: former } }, version: 1 }))
    await act(async () => { await useReaderViewStore.persist.rehydrate() })
    signIn('Ghita')
    const { result: direction } = renderHook(() => useReadingDirection(TALES))
    const { result: reader } = renderHook(() => useReaderView())
    expect(reader.current.view).toEqual(former)
    expect(direction.current.rightToLeft).toBe(true)

    act(() => direction.current.chooseDirection(false))
    expect(kept()?.state).toEqual({ views: { ghita: former }, directions: { ghita: { tales: 'leftToRight' } } })
  })
})
