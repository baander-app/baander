import { afterEach, describe, expect, it, vi } from 'vitest'
import { isRequestedQualityUnavailable, isTransientPlaybackStartFailure, retryPlaybackStart } from '../playback-start'

function timedOut() {
  return Object.assign(new Error('timeout of 15000ms exceeded'), { isAxiosError: true, code: 'ECONNABORTED' })
}

function answered(
  status: number,
  { retryAfter, reason, stage }: { retryAfter?: string, reason?: string, stage?: string } = {}
) {
  const details = {
    ...(reason ? { reason } : {}),
    ...(stage ? { preparationStage: stage } : {})
  }
  return Object.assign(new Error(`Request failed with status code ${status}`), {
    isAxiosError: true,
    response: {
      status,
      headers: retryAfter === undefined ? {} : { 'retry-after': retryAfter },
      data: { error: { message: 'refused', code: status, ...(reason || stage ? { details } : {}) } }
    }
  })
}

afterEach(() => vi.useRealTimers())

describe('playback start retries', () => {
  it('signs the same start again after a timeout and returns its answer', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValueOnce(timedOut()).mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal)
    await vi.advanceTimersByTimeAsync(999)
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    await expect(result).resolves.toBe('started')
    expect(operation).toHaveBeenCalledTimes(2)
  })

  it('waits the Retry-After of a start the server could not get accepted', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValueOnce(answered(503, { retryAfter: '2' })).mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal)
    await vi.advanceTimersByTimeAsync(1999)
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    await expect(result).resolves.toBe('started')
  })

  it.each([
    ['a session limit', answered(409, { reason: 'transcode_session_limit' })],
    ['an unavailable quality', answered(422, { reason: 'requested_quality_unavailable' })],
    ['a server error', answered(500)],
    ['a subtitle still being prepared', answered(503, { retryAfter: '2', reason: 'subtitle_preparation_pending' })],
    ['a cancelled request', Object.assign(new Error('canceled'), { isAxiosError: true, code: 'ERR_CANCELED', __CANCEL__: true })]
  ])('does not repeat %s', async (_name, error) => {
    expect(isTransientPlaybackStartFailure(error)).toBe(false)
    const operation = vi.fn().mockRejectedValue(error)
    await expect(retryPlaybackStart(operation, new AbortController().signal)).rejects.toBe(error)
    expect(operation).toHaveBeenCalledTimes(1)
  })

  it.each([502, 503, 504])('repeats a start answered %i by a restarting server', (status) => {
    expect(isTransientPlaybackStartFailure(answered(status))).toBe(true)
  })

  it('waits a second when the Retry-After of a 503 cannot be read, as from a separate API origin', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValueOnce(answered(503)).mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal)
    await vi.advanceTimersByTimeAsync(999)
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    await expect(result).resolves.toBe('started')
  })

  it('knows the refusal of a quality the video does not offer', () => {
    expect(isRequestedQualityUnavailable(answered(422, { reason: 'requested_quality_unavailable' }))).toBe(true)
    expect(isRequestedQualityUnavailable(answered(409, { reason: 'requested_quality_unavailable' }))).toBe(false)
    expect(isRequestedQualityUnavailable(answered(422, { reason: 'media_unavailable' }))).toBe(false)
  })

  it('gives up within the preparation a transfer allows', async () => {
    vi.useFakeTimers()
    const operation = vi.fn().mockRejectedValue(answered(503, { retryAfter: '2' }))
    const rejection = expect(retryPlaybackStart(operation, new AbortController().signal)).rejects.toThrow('503')
    await vi.advanceTimersByTimeAsync(90_001)
    await rejection
    expect(operation.mock.calls.length).toBeLessThanOrEqual(46)
  })

  it('reports the stage of a start that waits for a free video slot before it signs again', async () => {
    vi.useFakeTimers()
    const stages: Array<string | null> = []
    const operation = vi.fn()
      .mockRejectedValueOnce(answered(503, { retryAfter: '2', stage: 'awaiting_video_slot' }))
      .mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal, () => true, (stage) => {
      stages.push(stage)
    })
    await vi.advanceTimersByTimeAsync(0)
    expect(stages).toEqual(['awaiting_video_slot'])
    expect(operation).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(2000)
    await expect(result).resolves.toBe('started')
    expect(operation).toHaveBeenCalledTimes(2)
  })

  it('reports no stage for a busy answer that names none, as when a slot was free', async () => {
    vi.useFakeTimers()
    const stages: Array<string | null> = []
    const operation = vi.fn().mockRejectedValueOnce(answered(503)).mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal, () => true, (stage) => {
      stages.push(stage)
    })
    await vi.advanceTimersByTimeAsync(1000)
    await expect(result).resolves.toBe('started')
    expect(stages).toEqual([null])
  })

  it('reports no stage for a busy answer that names a stage it does not know', async () => {
    vi.useFakeTimers()
    const stages: Array<string | null> = []
    const operation = vi.fn()
      .mockRejectedValueOnce(answered(503, { retryAfter: '1', stage: 'queued_for_transcoding' }))
      .mockResolvedValue('started')
    const result = retryPlaybackStart(operation, new AbortController().signal, () => true, (stage) => {
      stages.push(stage)
    })
    await vi.advanceTimersByTimeAsync(1000)
    await expect(result).resolves.toBe('started')
    expect(stages).toEqual([null])
  })

  it('reports no stage for a refusal it does not repeat', async () => {
    const observer = vi.fn()
    const refusal = answered(409, { reason: 'transcode_session_limit', stage: 'awaiting_video_slot' })
    const operation = vi.fn().mockRejectedValue(refusal)
    await expect(retryPlaybackStart(operation, new AbortController().signal, () => true, observer))
      .rejects.toBe(refusal)
    expect(observer).not.toHaveBeenCalled()
  })

  it('stops retrying once the start is replaced', async () => {
    vi.useFakeTimers()
    let current = true
    const operation = vi.fn().mockRejectedValue(timedOut())
    const rejection = expect(retryPlaybackStart(operation, new AbortController().signal, () => current))
      .rejects.toMatchObject({ name: 'AbortError' })
    await vi.advanceTimersByTimeAsync(50)
    current = false
    await vi.advanceTimersByTimeAsync(100)
    await rejection
    expect(operation).toHaveBeenCalledTimes(1)
  })
})
