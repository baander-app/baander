import { isAxiosError } from 'axios'
import { retryAfterSeconds } from '@/features/auth/lib/retry-after'
import { preparationStageOf, type PreparationStageObserver } from './playback-start'

/**
 * Only the preparation response is retryable; admission and capacity errors stay terminal. Each
 * attempt it repeats reports its stage to onStage first.
 */
export async function retrySubtitlePreparation<T>(
  operation: () => Promise<T>,
  signal: AbortSignal,
  isCurrent: () => boolean = () => true,
  onStage?: PreparationStageObserver
): Promise<T> {
  const deadline = Date.now() + 30000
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
      const retryMs = (retryAfterSeconds(error, { status: 503 }) ?? 1) * 1000
      if (Date.now() + retryMs > deadline) throw error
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
