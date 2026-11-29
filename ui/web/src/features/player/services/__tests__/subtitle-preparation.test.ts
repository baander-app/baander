import { afterEach, describe, expect, it, vi } from 'vitest'
import { retrySubtitlePreparation } from '../subtitle-preparation'

function pending(reason = 'subtitle_preparation_pending') {
  return Object.assign(new Error(reason), {
    isAxiosError: true,
    response: { status: 503, headers: { 'retry-after': '2' }, data: { error: { details: { reason } } } }
  })
}

afterEach(() => vi.useRealTimers())

describe('subtitle preparation retries', () => {
  it('retries the same cold selection after Retry-After and returns its ready response', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValueOnce(pending()).mockResolvedValue('ready')
    const result = retrySubtitlePreparation(operation, new AbortController().signal)
    await vi.advanceTimersByTimeAsync(1999)
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    await expect(result).resolves.toBe('ready')
    expect(operation).toHaveBeenCalledTimes(2)
  })

  it('abandons pending admission when Off or a new owner replaces the selection', async () => {
    vi.useFakeTimers()
    let current = true
    const operation = vi.fn().mockRejectedValue(pending())
    const result = retrySubtitlePreparation(operation, new AbortController().signal, () => current)
    const rejection = expect(result).rejects.toMatchObject({ name: 'AbortError' })
    await vi.advanceTimersByTimeAsync(50)
    current = false
    await vi.advanceTimersByTimeAsync(100)
    await rejection
    expect(operation).toHaveBeenCalledTimes(1)
  })

  it('does not retry capacity or unrelated service failures', async () => {
    const operation = vi.fn().mockRejectedValue(pending('transcode_session_limit'))
    await expect(retrySubtitlePreparation(operation, new AbortController().signal))
      .rejects.toThrow('transcode_session_limit')
    expect(operation).toHaveBeenCalledTimes(1)
  })

  it('bounds a preparation that never becomes ready', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValue(pending())
    const rejection = expect(retrySubtitlePreparation(operation, new AbortController().signal))
      .rejects.toThrow('subtitle_preparation_pending')
    await vi.advanceTimersByTimeAsync(30001)
    await rejection
    expect(operation.mock.calls.length).toBeLessThanOrEqual(16)
  })
  it('returns a successful stale admission so its caller can retire the session', async () => {
    let resolve!: (value: { sessionId: string }) => void
    let current = true
    const result = retrySubtitlePreparation(
      () => new Promise<{ sessionId: string }>((done) => { resolve = done }),
      new AbortController().signal,
      () => current
    )
    current = false
    resolve({ sessionId: 'retired-session' })
    await expect(result).resolves.toEqual({ sessionId: 'retired-session' })
  })

})
