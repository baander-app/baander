/**
 * Crypto platform resolver.
 *
 * Defaults to the Web Crypto backend. A platform without Web Crypto sets its own through
 * setCryptoBackend() before any DPoP operation: detection via `typeof window` breaks in
 * SSR and test environments.
 */

import type { CryptoBackend } from './platform';
import webCrypto from './platform-web';

let backend: CryptoBackend | null = null;

/**
 * Get the current crypto backend. Defaults to Web Crypto if not explicitly set.
 */
export function getCryptoBackend(): CryptoBackend {
  if (!backend) {
    backend = webCrypto;
  }
  return backend;
}

/**
 * Replace the default Web Crypto backend.
 */
export function setCryptoBackend(b: CryptoBackend): void {
  backend = b;
}
