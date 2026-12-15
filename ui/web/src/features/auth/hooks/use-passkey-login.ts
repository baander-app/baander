import { useRef, useState } from 'react'
import { isAxiosError } from 'axios'
import type { TFunction } from 'i18next'
import { postPasskeyAuthenticateOptions } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import {
  assertionToJSON,
  type PasskeyRequestOptionsResponse,
  requestOptionsFromJSON,
} from '@/features/settings/utils/webauthn-utils'
import { parseApiError } from '../lib/parse-api-error'
import { retryAfterSeconds } from '../lib/retry-after'
import { useAuthStore } from '../stores/auth-store'

export interface PasskeyLogin {
  /** Whether the login page offers a passkey here. */
  offered: boolean
  /** True from the options request until the session has started or the attempt ended. */
  pending: boolean
  /**
   * Asks the browser for a passkey and signs in with it. Resolves to the message to show when the
   * sign-in failed, or null when it signed in or the prompt was closed without a passkey.
   */
  signIn: () => Promise<string | null>
}

/**
 * The desktop app loads the web app from a `file://` origin, where no relying party ID can match,
 * and mock auth has no server to check an assertion.
 */
function canOfferPasskey(): boolean {
  return typeof window.PublicKeyCredential !== 'undefined'
    && window.BaanderElectron === undefined
    && import.meta.env.VITE_MOCK_AUTH !== 'true'
}

function failureOf(err: unknown, t: TFunction): string | null {
  if (err instanceof DOMException) {
    // NotAllowedError: the prompt closed without a passkey, or timed out.
    if (err.name === 'NotAllowedError') return null
    // SecurityError: this origin's host is not the relying party ID or a subdomain of it.
    if (err.name === 'SecurityError') return t('auth.passkeyLogin.wrongAddress')
  }
  if (retryAfterSeconds(err) !== null) return t('auth.loginThrottled')
  if (retryAfterSeconds(err, { status: 503 }) !== null) return t('auth.passkeyLogin.unavailable')
  if (isAxiosError(err) && err.response?.status === 401) {
    return parseApiError(err, t('auth.passkeyLogin.failed')).message
  }

  return t('auth.passkeyLogin.failed')
}

/**
 * Passkey sign-in from the login page: the authentication options, the browser's prompt, then the
 * session the store starts with the assertion. The options name no account, so the authenticator
 * offers the passkeys it holds for this installation.
 */
export function usePasskeyLogin(): PasskeyLogin {
  const { t } = useTranslation()
  const loginWithPasskey = useAuthStore((s) => s.loginWithPasskey)
  const [pending, setPending] = useState(false)
  // A second click can arrive before the render that disables the button.
  const running = useRef(false)

  const signIn = async (): Promise<string | null> => {
    if (running.current) return null

    running.current = true
    setPending(true)
    try {
      const answer = await postPasskeyAuthenticateOptions()
      // The schema declares the answer as an open object; it holds the challenge key and the options.
      const { challengeKey, options } = answer.data as unknown as PasskeyRequestOptionsResponse
      const credential = await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options) })
      if (!credential) return null

      await loginWithPasskey({
        challengeKey,
        response: { ...assertionToJSON(credential as PublicKeyCredential) },
      })

      return null
    } catch (err: unknown) {
      return failureOf(err, t)
    } finally {
      running.current = false
      setPending(false)
    }
  }

  return { offered: canOfferPasskey(), pending, signIn }
}
