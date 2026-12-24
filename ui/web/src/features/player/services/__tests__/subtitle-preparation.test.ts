import { afterEach, describe, expect, it, vi } from 'vitest'
import { retrySubtitlePreparation } from '../subtitle-preparation'

function pending(reason = 'subtitle_preparation_pending', preparationStage?: string) {
  const details = { reason, ...(preparationStage ? { preparationStage } : {}) }
  return Object.assign(new Error(reason), {
    isAxiosError: true,
    response: { status: 503, headers: { 'retry-after': '2' }, data: { error: { details } } }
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

  it('reports the subtitle stage of a selection still being prepared before it asks again', async () => {
    vi.useFakeTimers()
    const stages: Array<string | null> = []
    const operation = vi.fn()
      .mockRejectedValueOnce(pending('subtitle_preparation_pending', 'preparing_subtitles'))
      .mockResolvedValue('ready')
    const result = retrySubtitlePreparation(operation, new AbortController().signal, () => true, (stage) => {
      stages.push(stage)
    })
    await vi.advanceTimersByTimeAsync(0)
    expect(stages).toEqual(['preparing_subtitles'])
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(2000)
    await expect(result).resolves.toBe('ready')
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
    const observer = vi.fn()
    const operation = vi.fn().mockRejectedValue(pending('transcode_session_limit', 'awaiting_video_slot'))
    await expect(retrySubtitlePreparation(operation, new AbortController().signal, () => true, observer))
      .rejects.toThrow('transcode_session_limit')
    expect(operation).toHaveBeenCalledTimes(1)
    expect(observer).not.toHaveBeenCalled()
  })

  it('waits for a long preparation, asking less often after half a minute', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValue(pending())
    const result = retrySubtitlePreparation(operation, new AbortController().signal)
    await vi.advanceTimersByTimeAsync(30_000)
    expect(operation).toHaveBeenCalledTimes(16)
    await vi.advanceTimersByTimeAsync(10 * 60 * 1000)
    expect(operation).toHaveBeenCalledTimes(136)
    operation.mockResolvedValue('ready')
    await vi.advanceTimersByTimeAsync(5000)
    await expect(result).resolves.toBe('ready')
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
