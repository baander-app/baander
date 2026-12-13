import { isAxiosError, isCancel } from 'axios'
import i18n from 'i18next'
import { retryAfterSeconds } from '@/features/auth/lib/retry-after'
import type { PostStreamSigningSign200PreparationStage } from '@/shared/api-client/gen/endpoints'
import translations from '@/shared/i18n/locales/en/translation.json'

export type PreparationStageName = NonNullable<PostStreamSigningSign200PreparationStage>

/** What the viewer reads when a start's retries ran out. */
export function playbackStartUnavailableMessage(): string {
  return i18n.t('player.startUnavailable', { defaultValue: translations.player.startUnavailable })
}

/** What the viewer reads when playback failed and no answer named the cause. */
export function playbackFailedMessage(): string {
  return i18n.t('player.playbackFailed', { defaultValue: translations.player.playbackFailed })
}

/** What the viewer reads when the quality they chose plays in Auto instead. */
export function qualityUnavailableMessage(): string {
  return i18n.t('player.qualityUnavailable', { defaultValue: translations.player.qualityUnavailable })
}

/**
 * A start the server refused because the quality it names is not available for the video: the
 * source does not fit it, the quality policy does not qualify it, or the worker's encoder does not
 * take its frame. The refusal holds until one of those changes, so a repeat gets the same answer.
 */
export function isRequestedQualityUnavailable(error: unknown): boolean {
  if (!isAxiosError(error) || error.response?.status !== 422) return false
  const reason: unknown = (error.response.data as { error?: { details?: { reason?: unknown } } } | undefined)
    ?.error?.details?.reason
  return reason === 'requested_quality_unavailable'
}

/**
 * How long one signing that starts playback may take. The server waits up to its five-second
 * admission deadline for media workers to accept every tier before it answers, and answers 503
 * with Retry-After when none did; this bound lets that answer arrive.
 */
export const PLAYBACK_START_TIMEOUT_MS = 15_000

/** How long a start keeps retrying, well inside the 120-second preparation a transfer allows. */
const PLAYBACK_START_RETRY_MS = 90_000

/** The longest pause between attempts, whatever a Retry-After asks for. */
const MAX_RETRY_DELAY_MS = 5_000

/**
 * A start the server could not answer yet: no answer in time, a lost connection, a 502 or 504
 * while the web server restarts, or a 503, as the server answers when no media worker accepted
 * the start. A 503 for subtitle preparation has its own retry and budget, and every other answer
 * is the server's decision.
 */
export function isTransientPlaybackStartFailure(error: unknown): boolean {
  if (!isAxiosError(error) || isCancel(error)) return false
  const status = error.response?.status
  if (status === undefined) return true
  if (status === 503) {
    const reason: unknown = (error.response?.data as { error?: { details?: { reason?: unknown } } } | undefined)
      ?.error?.details?.reason
    return reason !== 'subtitle_preparation_pending'
  }
  return status === 502 || status === 504
}

const PREPARATION_STAGES: ReadonlySet<unknown> = new Set<PreparationStageName>([
  'awaiting_video_slot',
  'starting',
  'producing',
  'preparing_subtitles'
])

/** Receives the preparation stage a busy answer names, or null for one that names none. */
export type PreparationStageObserver = (stage: PreparationStageName | null) => void

/** The preparation stage a busy answer names in its error details, as a slot wait or a subtitle preparation. */
export function preparationStageOf(error: unknown): PreparationStageName | null {
  if (!isAxiosError(error)) return null
  const stage: unknown = (error.response?.data as { error?: { details?: { preparationStage?: unknown } } } | undefined)
    ?.error?.details?.preparationStage
  return PREPARATION_STAGES.has(stage) ? stage as PreparationStageName : null
}

/**
 * The pause before the next attempt: the Retry-After of a 503 when the page can read it, which
 * a separate API origin hides because CORS does not expose the header, and one second otherwise.
 */
function retryDelayMs(error: unknown): number {
  const headers = isAxiosError(error) ? error.response?.headers as Record<string, unknown> | undefined : undefined
  const named = typeof headers?.['retry-after'] === 'string' ? retryAfterSeconds(error, { status: 503 }) : null
  return Math.min(MAX_RETRY_DELAY_MS, (named ?? 1) * 1000)
}

/**
 * Repeats a start whose answer did not arrive or was a temporary refusal. A start names the
 * playback's stable client request, so a repeat hands back the sessions an earlier attempt
 * admitted instead of admitting more. Each attempt it repeats reports its stage to onStage first.
 */
export async function retryPlaybackStart<T>(
  operation: () => Promise<T>,
  signal: AbortSignal,
  isCurrent: () => boolean = () => true,
  onStage?: PreparationStageObserver
): Promise<T> {
  const deadline = Date.now() + PLAYBACK_START_RETRY_MS
  const assertCurrent = () => {
    signal.throwIfAborted()
    if (!isCurrent()) throw new DOMException('The playback start was replaced.', 'AbortError')
  }
  for (;;) {
    assertCurrent()
    try {
      return await operation()
    } catch (error) {
      assertCurrent()
      if (!isTransientPlaybackStartFailure(error)) throw error
      const delayMs = retryDelayMs(error)
      if (Date.now() + delayMs > deadline) throw error
      onStage?.(preparationStageOf(error))
      await pause(delayMs, signal, assertCurrent)
    }
  }
}

async function pause(delayMs: number, signal: AbortSignal, assertCurrent: () => void): Promise<void> {
  const resumeAt = Date.now() + delayMs
  while (Date.now() < resumeAt) {
    assertCurrent()
    await new Promise<void>((resolve, reject) => {
      const timer = window.setTimeout(done, Math.min(100, resumeAt - Date.now()))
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
  assertCurrent()
}
