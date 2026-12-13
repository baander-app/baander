import { act, renderHook } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { useClipboardCopy } from '../use-clipboard-copy'

function setClipboard(clipboard: Pick<Clipboard, 'writeText'> | undefined) {
  Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true })
}

describe('useClipboardCopy', () => {
  beforeEach(() => {
    synchronizeOwnership('clipboard-account')
  })

  afterEach(() => {
    synchronizeOwnership(null)
    setClipboard(undefined)
  })

  it('copies the text and reports it copied', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    setClipboard({ writeText })
    const { result } = renderHook(() => useClipboardCopy())
    expect(result.current.state).toBe('idle')

    await act(() => result.current.copy('https://baander.app/party/join/abc'))

    expect(writeText).toHaveBeenCalledWith('https://baander.app/party/join/abc')
    expect(result.current.state).toBe('copied')
  })

  it('reports a refused write as failed', async () => {
    setClipboard({ writeText: vi.fn().mockRejectedValue(new DOMException('Denied', 'NotAllowedError')) })
    const { result } = renderHook(() => useClipboardCopy())

    await act(() => result.current.copy('secret'))

    expect(result.current.state).toBe('failed')
  })

  it('reports a browser without the Clipboard API as failed', async () => {
    setClipboard(undefined)
    const { result } = renderHook(() => useClipboardCopy())

    await act(() => result.current.copy('secret'))

    expect(result.current.state).toBe('failed')
  })

  it('drops an outcome that settles after the account changed', async () => {
    let finish!: () => void
    setClipboard({ writeText: vi.fn(() => new Promise<void>(resolve => { finish = resolve })) })
    const { result } = renderHook(() => useClipboardCopy())

    let copying!: Promise<void>
    act(() => { copying = result.current.copy('secret') })
    synchronizeOwnership('another-account')
    await act(async () => {
      finish()
      await copying
    })

    expect(result.current.state).toBe('idle')
  })
})
