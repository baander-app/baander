import { detectDestinationCapabilities, MediaCompatibilityError, negotiateMediaDelivery } from './media-delivery'
import { sourceIdentity } from './music-delivery'

/**
 * `original` and `cached` play from any place at once. A `copy` does so too, after the server has
 * made it for the first request. `encoded` is still being converted and plays from its beginning
 * only; it has no address while the member's other conversions have to finish first.
 */
export type SpokenSource =
  | { kind: 'original' | 'cached' | 'copy'; url: string }
  | { kind: 'encoded'; url: string | null }

/** Where the element gets a file of a book or an episode. Asking for one that needs a conversion begins it. */
export async function resolveSpokenSource(
  element: HTMLAudioElement,
  fileId: string,
  signal: AbortSignal,
  failedSource?: string,
): Promise<SpokenSource> {
  const capabilities = await detectDestinationCapabilities(element, 'track')
  signal.throwIfAborted()
  if (failedSource) capabilities.sourcePlaybackFailed = true
  const decision = await negotiateMediaDelivery({ kind: 'spoken', id: fileId, capabilities }, signal)
  signal.throwIfAborted()
  if (decision.kind === 'incompatible') throw new MediaCompatibilityError(decision.reason)
  if (decision.kind === 'encoded') return { kind: decision.kind, url: decision.url }
  if (failedSource && sourceIdentity(decision.url) === sourceIdentity(failedSource)) {
    throw new MediaCompatibilityError('browser_rejected_source')
  }

  return { url: decision.url, kind: decision.kind }
}
