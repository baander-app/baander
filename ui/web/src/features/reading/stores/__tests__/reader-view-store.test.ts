import { act, renderHook } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { DEFAULT_VIEW, useReaderView, useReaderViewStore } from '../reader-view-store'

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
    expect(kept()?.state).toEqual({ views: { ghita: { ...DEFAULT_VIEW, fit: 'width' } } })

    const stored = localStorage.getItem('baander-reader-view')!
    useReaderViewStore.setState({ views: {} })
    localStorage.setItem('baander-reader-view', stored)
    await useReaderViewStore.persist.rehydrate()
    expect(useReaderViewStore.getState().views.ghita.fit).toBe('width')
  })
})
