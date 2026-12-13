import { useEffect, useState } from 'react'
import { AxiosError } from 'axios'
import { useNavigate } from 'react-router-dom'
import {
  postAuthGuestSetupInspect,
  postAuthGuestSetupPasskeyOptions,
} from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import {
  base64ToArrayBuffer,
  publicKeyCredentialToJSON,
  type PasskeyOptionsResponse,
} from '@/features/settings/utils/webauthn-utils'
import { apiErrorReason, parseApiError, parseFieldViolations } from '../lib/parse-api-error'
import { retryAfterSeconds } from '../lib/retry-after'
import { useAuthStore } from '../stores/auth-store'

/** Where a guest lands once the account is set up. */
export const PARTY_INVITATIONS_PATH = '/party/invitations'

const REFUSALS = ['used', 'expired', 'invalid'] as const

/** Why the server no longer accepts a setup link. */
export type GuestSetupRefusal = typeof REFUSALS[number]

export type GuestSetupLink =
  | { status: 'checking' }
  | { status: 'ready'; name: string }
  | { status: 'unusable'; refusal: GuestSetupRefusal }
  | { status: 'unreadable' }

export type GuestSetupCredential = 'passkey' | 'password'

/** Why setting up with a credential failed. */
export interface GuestSetupFailure {
  credential: GuestSetupCredential
  message: string
}

export interface GuestSetup {
  link: GuestSetupLink
  /** Checks the link again after it could not be read. */
  recheck: () => void
  /** The credential being set up, or null while nothing is. */
  settingUp: GuestSetupCredential | null
  /** Why the last setup attempt failed, or null. */
  failure: GuestSetupFailure | null
  setUpPasskey: () => Promise<void>
  setUpPassword: (email: string, password: string) => Promise<void>
}

type CreationOptionsJSON = PasskeyOptionsResponse['options']

function statusOf(err: unknown): number | undefined {
  return err instanceof AxiosError ? err.response?.status : undefined
}

/** The refusal a 410 names in `details.reason`, or null for any other answer. */
function refusalOf(err: unknown): GuestSetupRefusal | null {
  if (statusOf(err) !== 410) return null

  const reason = apiErrorReason(err)

  return REFUSALS.find((refusal) => refusal === reason) ?? 'invalid'
}

/** Decodes the base64 fields of the server's registration options for the browser. */
function creationOptions(options: CreationOptionsJSON): PublicKeyCredentialCreationOptions {
  return {
    ...options,
    challenge: base64ToArrayBuffer(options.challenge),
    user: {
      ...options.user,
      id: base64ToArrayBuffer(options.user.id),
    },
    excludeCredentials: options.excludeCredentials?.map((credential) => ({
      ...credential,
      id: base64ToArrayBuffer(credential.id),
      transports: credential.transports as AuthenticatorTransport[] | undefined,
    })),
  } as PublicKeyCredentialCreationOptions
}

/** The browser's passkey prompt ended without a passkey, as when the guest closes it. */
function isCancelledPrompt(err: unknown): boolean {
  return err instanceof DOMException && err.name === 'NotAllowedError'
}

/**
 * Checks a guest's setup link when the page opens and sets the account up with a passkey or a
 * password. Checking spends nothing, so the check runs on every mount; setting up spends the link,
 * signs the guest in and opens the party invitations.
 */
export function useGuestSetup(token: string | null): GuestSetup {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const completeGuestSetup = useAuthStore((s) => s.completeGuestSetup)

  const [link, setLink] = useState<GuestSetupLink>(() => (
    token === null ? { status: 'unusable', refusal: 'invalid' } : { status: 'checking' }
  ))
  const [checks, setChecks] = useState(0)
  const [settingUp, setSettingUp] = useState<GuestSetupCredential | null>(null)
  const [failure, setFailure] = useState<GuestSetupFailure | null>(null)

  useEffect(() => {
    if (token === null) return

    const controller = new AbortController()
    postAuthGuestSetupInspect({ token }, { signal: controller.signal })
      .then((answer) => {
        if (controller.signal.aborted) return

        setLink(answer.data ? { status: 'ready', name: answer.data.name } : { status: 'unreadable' })
      })
      .catch((err: unknown) => {
        if (controller.signal.aborted) return

        // A token the server cannot read (422) is as unusable as an unknown one.
        const refusal = refusalOf(err) ?? (statusOf(err) === 422 ? 'invalid' : null)
        setLink(refusal ? { status: 'unusable', refusal } : { status: 'unreadable' })
      })

    return () => controller.abort()
  }, [token, checks])

  const recheck = () => {
    setLink({ status: 'checking' })
    setChecks((count) => count + 1)
  }

  /** Shows why a setup failed; a refused link replaces the choices with its explanation. */
  const fail = (err: unknown, failed: GuestSetupFailure) => {
    setSettingUp(null)
    const refusal = refusalOf(err)
    if (refusal) {
      setLink({ status: 'unusable', refusal })
      return
    }

    setFailure(failed)
  }

  const setUpPasskey = async () => {
    if (token === null) return

    setSettingUp('passkey')
    setFailure(null)
    try {
      const answer = await postAuthGuestSetupPasskeyOptions({ token })
      if (!answer.data) throw new Error('The passkey options answer carried no options')

      // The schema declares the options as an open object; they are the WebAuthn creation options.
      const options = answer.data.options as unknown as CreationOptionsJSON
      const credential = await navigator.credentials.create({ publicKey: creationOptions(options) })
      if (!credential) {
        setSettingUp(null)
        return
      }

      const response = { ...publicKeyCredentialToJSON(credential as PublicKeyCredential) }
      await completeGuestSetup({
        credential: 'passkey',
        request: { token, challengeKey: answer.data.challengeKey, response },
      })
      navigate(PARTY_INVITATIONS_PATH, { replace: true })
    } catch (err: unknown) {
      if (isCancelledPrompt(err)) {
        setSettingUp(null)
        return
      }

      const unavailable = retryAfterSeconds(err, { status: 503 }) !== null
      fail(err, {
        credential: 'passkey',
        message: t(unavailable ? 'auth.guestSetup.passkeyUnavailable' : 'auth.guestSetup.passkeyFailed'),
      })
    }
  }

  const setUpPassword = async (email: string, password: string) => {
    if (token === null) return

    setSettingUp('password')
    setFailure(null)
    try {
      await completeGuestSetup({
        credential: 'password',
        request: { token, email, password },
      })
      navigate(PARTY_INVITATIONS_PATH, { replace: true })
    } catch (err: unknown) {
      const violations = [...parseFieldViolations(err, 'email'), ...parseFieldViolations(err, 'password')]
      const message = violations.length > 0
        ? violations.join(' ')
        : parseApiError(err, t('auth.guestSetup.failed')).message
      fail(err, { credential: 'password', message })
    }
  }

  return { link, recheck, settingUp, failure, setUpPasskey, setUpPassword }
}
