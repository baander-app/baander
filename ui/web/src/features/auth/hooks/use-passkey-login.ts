import { useEffect, useRef, useState } from 'react'
import { isAxiosError } from 'axios'
import type { TFunction } from 'i18next'
import { postPasskeyAuthenticateOptions } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import {
  canOfferPasskey,
  getPasskeyAssertion,
  passkeyFailureOf,
  type PasskeyRequestOptionsResponse,
} from '@/features/settings/utils/webauthn-utils'
import { parseApiError } from '../lib/parse-api-error'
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

function failureOf(err: unknown, t: TFunction): string {
  switch (passkeyFailureOf(err)) {
    case 'wrongAddress':
      return t('auth.passkeyLogin.wrongAddress')
    case 'limited':
      return t('auth.loginThrottled')
    case 'unavailable':
      return t('auth.passkeyLogin.unavailable')
    default:
      return isAxiosError(err) && err.response?.status === 401
        ? parseApiError(err, t('auth.passkeyLogin.failed')).message
        : t('auth.passkeyLogin.failed')
  }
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
  // A passkey that arrives after the login page went away starts no session: whatever replaced the
  // page did not ask for one.
  const mounted = useRef(true)

  useEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])

  const signIn = async (): Promise<string | null> => {
    if (running.current) return null

    running.current = true
    setPending(true)
    try {
      const answer = await postPasskeyAuthenticateOptions()
      // The schema declares the answer as an open object; it holds the challenge key and the options.
      const proof = await getPasskeyAssertion(answer.data as unknown as PasskeyRequestOptionsResponse)
      if (proof && mounted.current) await loginWithPasskey(proof)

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
