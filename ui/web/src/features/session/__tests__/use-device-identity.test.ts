import { describe, it, expect, vi, beforeEach } from 'vitest'
import { renderHook } from '@testing-library/react'

vi.stubGlobal('crypto', {
  randomUUID: vi.fn(() => 'test-uuid-1234'),
})

import { useDeviceIdentity } from '../hooks/use-device-identity'
import { getDeviceId } from '../utils/device-id'

describe('useDeviceIdentity', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    delete window.BaanderElectron
  })

  it('returns existing device ID from localStorage', () => {
    localStorage.setItem('baander-device-id', 'existing-id')

    const { result } = renderHook(() => useDeviceIdentity())

    expect(result.current.deviceId).toBe('existing-id')
    expect(crypto.randomUUID).not.toHaveBeenCalled()
  })

  it('generates and stores new device ID when none exists', () => {
    const { result } = renderHook(() => useDeviceIdentity())

    expect(result.current.deviceId).toBe('test-uuid-1234')
    expect(localStorage.getItem('baander-device-id')).toBe('test-uuid-1234')
  })

  it('returns stable device ID across re-renders', () => {
    localStorage.setItem('baander-device-id', 'stable-id')

    const { result, rerender } = renderHook(() => useDeviceIdentity())
    const first = result.current.deviceId
    rerender()
    const second = result.current.deviceId

    expect(first).toBe(second)
  })

  it('uses the desktop main-process device id and adopts the renderer legacy id on first start', () => {
    localStorage.setItem('baander-device-id', 'legacy-renderer-id')
    const claimDeviceId = vi.fn(() => 'main-process-device-id')
    window.BaanderElectron = { downloads: { claimDeviceId } } as never

    expect(getDeviceId()).toBe('main-process-device-id')
    expect(claimDeviceId).toHaveBeenCalledWith('legacy-renderer-id')
    expect(localStorage.getItem('baander-device-id')).toBe('main-process-device-id')
  })

  it('keeps the main-process device id after renderer storage is cleared', () => {
    const claimDeviceId = vi.fn(() => 'main-process-device-id')
    window.BaanderElectron = { downloads: { claimDeviceId } } as never
    localStorage.clear()

    expect(getDeviceId()).toBe('main-process-device-id')
    expect(claimDeviceId).toHaveBeenCalledWith(undefined)
    expect(crypto.randomUUID).not.toHaveBeenCalled()
  })

  it('falls back to browser storage when the desktop bridge fails', () => {
    localStorage.setItem('baander-device-id', 'browser-id')
    window.BaanderElectron = {
      downloads: { claimDeviceId: vi.fn(() => { throw new Error('bridge unavailable') }) },
    } as never

    expect(getDeviceId()).toBe('browser-id')
  })
})
