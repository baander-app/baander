import { getAuthSnapshot } from '@/features/auth/stores/auth-store';
import { getDpopKeyPair, getDpopNonce, setDpopNonce } from '@/shared/crypto/dpop-store';
import { createDpopProof } from '@/shared/crypto/dpop-proof';
import { ensureFreshAccessToken, getAuthSession } from '@/shared/api-client/axios-instance';
import { messagePath } from '@/features/notification/push/message-address';
import type { OpenMessageReply, OpenMessageRequest } from '@/features/notification/push/worker-messages';
import { noteStreamRetryAfter } from './stream-retry-after';

/** Push credentials only while they still belong to this window's current session. */
export async function postTokenToWorker(token: string | null): Promise<void> {
  const registration = await navigator.serviceWorker?.getRegistration();
  if (!registration?.active || getAuthSnapshot().accessToken !== token) return;
  sendAuthState(registration.active);
}

interface WorkerAuthState {
  apiUrl: string;
  token: string | null;
  session: number;
  revision: number;
}

let authRevision = 0;

function authState(revision: number): WorkerAuthState {
  return {
    apiUrl: window.__BAANDER_API_URL__ || window.location.origin,
    token: getAuthSnapshot().accessToken,
    session: getAuthSession(),
    revision,
  };
}

function sendAuthState(worker: ServiceWorker): WorkerAuthState {
  const state = authState(++authRevision);
  worker.postMessage({ type: 'SW_SET_AUTH', ...state });
  return state;
}

/** Initialize both pieces of state, including after a worker restart. */
export async function initWorkerApiUrl(): Promise<void> {
  const registration = await navigator.serviceWorker?.getRegistration();
  if (registration?.active) sendAuthState(registration.active);
}

const ALLOWED_SW_PATHS = ['/api/stream/', '/api/images/'];

function isAllowedSignUrl(url: string): boolean {
  try {
    const parsed = new URL(url);
    const api = new URL(window.__BAANDER_API_URL__ || window.location.origin);
    return parsed.origin === api.origin && !parsed.username && !parsed.password &&
      ALLOWED_SW_PATHS.some(prefix => parsed.pathname.startsWith(prefix));
  } catch { return false; }
}

let openPage: ((path: string) => void) | null = null;

/** Registers how this window goes to the page of a pressed message. Until then the worker opens another window. */
export function onPressedMessage(open: (path: string) => void): void {
  openPage = open;
}

function openPressedMessage({ path, until }: OpenMessageRequest, replyPort: MessagePort | undefined): void {
  const page = messagePath(path, window.location.origin);
  if (!page || !openPage || !replyPort || !(until >= Date.now())) return;
  openPage(page);
  replyPort.postMessage({ type: 'SW_MESSAGE_OPENED' } satisfies OpenMessageReply);
}

let listenerRegistered = false;

export function initServiceWorkerListener(): void {
  if (!('serviceWorker' in navigator) || listenerRegistered) return;
  listenerRegistered = true;
  navigator.serviceWorker.addEventListener('message', async event => {
    const replyPort = event.ports[0];
    const refreshing = event.data?.type === 'SW_REFRESH_AUTH';
    const pulling = event.data?.type === 'SW_PULL_AUTH';
    const failure = refreshing || pulling
      ? { type: refreshing ? 'SW_AUTH_REFRESHED' : 'SW_AUTH_PULLED', auth: null }
      : { type: 'SW_DPOP_PROOF', proof: null };
    try {
      const registration = await navigator.serviceWorker.getRegistration();
      if (!registration?.active || event.source !== registration.active) return;
      if (event.data?.type === 'SW_REQUEST_TOKEN') {
        sendAuthState(registration.active);
        return;
      }
      if (event.data?.type === 'SW_OPEN_MESSAGE') {
        openPressedMessage(event.data, replyPort);
        return;
      }
      if (pulling) {
        // A restarted worker asks this window for what it published before. Answer at the last
        // published revision, never a new one, so a publication still in flight wins in the worker.
        replyPort?.postMessage({ type: 'SW_AUTH_PULLED', auth: authState(authRevision) });
        return;
      }
      if (event.data?.type === 'SW_STREAM_RETRY_AFTER') {
        const { url, seconds } = event.data;
        if (typeof url === 'string' && isAllowedSignUrl(url) && Number.isInteger(seconds) && seconds >= 0 && seconds <= 3600) {
          noteStreamRetryAfter(url, seconds);
        }
        return;
      }
      if ((!refreshing && event.data?.type !== 'SW_SIGN_DPOP') || !replyPort) return;

      const { method, url, nonce, token, session } = event.data;
      const keyPair = getDpopKeyPair();
      const { accessToken } = getAuthSnapshot();
      if (!keyPair || !accessToken || typeof token !== 'string' || !token ||
          session !== getAuthSession() || (!refreshing && token !== accessToken) ||
          !['GET', 'HEAD'].includes(method) || typeof url !== 'string' || !isAllowedSignUrl(url)) {
        replyPort.postMessage(failure);
        return;
      }
      if (refreshing) {
        await ensureFreshAccessToken(session, token);
        if (getAuthSession() !== session || getDpopKeyPair() !== keyPair || !getAuthSnapshot().accessToken) {
          replyPort.postMessage(failure);
          return;
        }
        // Global worker messages and port replies may arrive in either order.
        // Send the same revision through both; the worker keeps the newest state.
        const state = sendAuthState(registration.active);
        replyPort.postMessage({ type: 'SW_AUTH_REFRESHED', auth: state });
        return;
      }
      if (typeof nonce === 'string' && nonce) setDpopNonce(nonce);
      // The backend binds proofs to the actual request scheme, so sign the validated URL unchanged.
      const proof = await createDpopProof(keyPair, method, url, {
        accessToken, nonce: getDpopNonce() ?? undefined,
      });
      // Signing may finish after logout, login, or token rotation.
      if (getAuthSnapshot().accessToken !== accessToken || getDpopKeyPair() !== keyPair || getAuthSession() !== session) {
        replyPort.postMessage({ type: 'SW_DPOP_PROOF', proof: null });
        return;
      }
      replyPort.postMessage({ type: 'SW_DPOP_PROOF', proof, nonce: getDpopNonce() });
    } catch {
      replyPort?.postMessage(failure);
    } finally {
      replyPort?.close();
    }
  });
}
