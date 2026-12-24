import { isAxiosError } from 'axios'
import { retryAfterSeconds } from '@/features/auth/lib/retry-after'
import { preparationStageOf, type PreparationStageObserver } from './playback-start'

/** After this long the server is asked less often: a worker that reads a whole film can take many minutes. */
const FREQUENT_MS = 30000
const PATIENT_MS = 5000

/**
 * Only the preparation response is retryable; admission and capacity errors stay terminal. There is
 * no limit while the server says that it prepares the subtitles. Each attempt it repeats reports its
 * stage to onStage first.
 */
export async function retrySubtitlePreparation<T>(
  operation: () => Promise<T>,
  signal: AbortSignal,
  isCurrent: () => boolean = () => true,
  onStage?: PreparationStageObserver
): Promise<T> {
  const startedAt = Date.now()
  const assertCurrent = () => {
    signal.throwIfAborted()
    if (!isCurrent()) throw new DOMException('Subtitle selection was replaced.', 'AbortError')
  }
  for (;;) {
    assertCurrent()
    try {
      // A successful stale admission still names a session the caller must retire.
      return await operation()
    } catch (error) {
      assertCurrent()
      if (!isAxiosError(error) || error.response?.status !== 503
        || error.response.data?.error?.details?.reason !== 'subtitle_preparation_pending') throw error
      const askedMs = (retryAfterSeconds(error, { status: 503 }) ?? 1) * 1000
      const retryMs = Date.now() - startedAt < FREQUENT_MS ? askedMs : Math.max(askedMs, PATIENT_MS)
      onStage?.(preparationStageOf(error))
      const nextAttempt = Date.now() + retryMs
      while (Date.now() < nextAttempt) {
        assertCurrent()
        await new Promise<void>((resolve, reject) => {
          const timer = window.setTimeout(done, Math.min(100, nextAttempt - Date.now()))
          function done() {
            signal.removeEventListener('abort', cancel)
            resolve()
          }
          function cancel() {
            window.clearTimeout(timer)
            reject(signal.reason)
          }
          signal.addEventListener('abort', cancel, { once: true })
        })
      }
    }
  }
}
