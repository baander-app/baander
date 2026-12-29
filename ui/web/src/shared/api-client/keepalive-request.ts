import { useAuthStore } from '@/features/auth/stores/auth-store'
import { createDpopProof } from '@/shared/crypto/dpop-proof'
import { getDpopKeyPair, getDpopNonce } from '@/shared/crypto/dpop-store'
import { API_DEFAULT_HEADERS, AXIOS_INSTANCE, buildHtu } from './axios-instance'

/**
 * An authenticated request whose URL and headers were built ahead of time, so that it can be sent
 * from a handler that cannot wait: signing a DPoP proof is asynchronous, and a page that is going
 * away has no time left for it. The proof inside is valid for one request with this method and
 * URL, for as long as the server accepts its age.
 */
export interface PreparedKeepaliveRequest {
  readonly method: 'POST' | 'PUT' | 'DELETE'
  readonly url: string
  readonly headers: Readonly<Record<string, string>>
}

/**
 * Builds the headers the API client's request interceptor would add for one request to `path`,
 * from the access token, key pair and nonce as they stand now. A `POST` and a `PUT` carry a JSON body.
 * Returns null when there are no credentials to sign with, or when they changed while the proof
 * was being signed.
 */
export async function prepareKeepaliveRequest(
  method: PreparedKeepaliveRequest['method'],
  path: string,
  headers: Record<string, string> = {},
): Promise<PreparedKeepaliveRequest | null> {
  const { accessToken } = useAuthStore.getState()
  const keyPair = getDpopKeyPair()
  if (!accessToken || !keyPair) return null
  const url = new URL(AXIOS_INSTANCE.getUri({ url: path }), window.location.href).href
  const proof = await createDpopProof(keyPair, method, buildHtu(url), { accessToken, nonce: getDpopNonce() ?? undefined })
  if (useAuthStore.getState().accessToken !== accessToken || getDpopKeyPair() !== keyPair) return null
  return {
    method,
    url,
    headers: {
      ...API_DEFAULT_HEADERS,
      ...(method === 'DELETE' ? {} : { 'Content-Type': 'application/json' }),
      ...headers,
      Authorization: `DPoP ${accessToken}`,
      DPoP: proof,
    },
  }
}

/** A JSON `POST` prepared as `prepareKeepaliveRequest()` prepares any request. */
export function prepareKeepalivePost(path: string, headers: Record<string, string> = {}): Promise<PreparedKeepaliveRequest | null> {
  return prepareKeepaliveRequest('POST', path, headers)
}

/**
 * Sends a prepared request so that it outlives the page. This is the one API request that does
 * not go through the API client: an unloading page cannot wait for the client's interceptors,
 * and only `fetch` with `keepalive` both carries the headers and survives the unload. Nothing
 * reads the answer, and no nonce challenge or token refresh is retried.
 */
export function sendKeepaliveRequest(request: PreparedKeepaliveRequest, body?: unknown): void {
  fetch(request.url, {
    method: request.method,
    keepalive: true,
    headers: request.headers,
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  }).catch(() => { /* The page is going away: nothing is left to act on a failure. */ })
}

/** Sends a prepared `POST` with its JSON body, as `sendKeepaliveRequest()` sends any request. */
export function sendKeepalivePost(request: PreparedKeepaliveRequest, body: unknown): void {
  sendKeepaliveRequest(request, body)
}

const departures = new Set<() => void>()

// Added while this module is evaluated, so before the pagehide listener of any module that imports
// it, the playback session's among them. Chromium runs a window's listeners in the order they were
// added, whatever their phase, and the playback session's can unmount a player in the microtask
// checkpoint that follows it.
window.addEventListener('pagehide', () => {
  for (const depart of departures) depart()
}, { capture: true })

/**
 * Calls `depart` when the page goes away, before any pagehide listener added after this module was
 * evaluated can tear its caller down. Returns the unregistration.
 */
export function onPageDeparture(depart: () => void): () => void {
  departures.add(depart)
  return () => { departures.delete(depart) }
}

/** Calls `listener` whenever the access token is replaced, which makes every prepared request stale. */
export function onAccessTokenChange(listener: () => void): () => void {
  return useAuthStore.subscribe((state, previous) => {
    if (state.accessToken !== previous.accessToken) listener()
  })
}
