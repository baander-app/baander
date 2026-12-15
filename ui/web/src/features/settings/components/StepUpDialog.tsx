import { type ComponentProps, type FormEvent, type ReactNode, useEffect, useLayoutEffect, useRef, useState } from 'react'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'
import { postPasskeyStepUpOptions, type StepUpPasskeyRequest } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/shared/components/ui/dialog'
import { useInvalidatePasskeys, usePasskeyList } from '../hooks/use-passkey-list'
import {
  canOfferPasskey,
  getPasskeyAssertion,
  passkeyFailureOf,
  type PasskeyRequestOptionsResponse,
} from '../utils/webauthn-utils'
import { EmailVerificationNotice } from './EmailVerificationNotice'
import { ErrorBox, FieldLabel, Form, SpinningIconWithMargin } from './settings-form-styles'

/**
 * What a sensitive change sends to prove the signed-in user is present: the current password, with
 * a code when TOTP is on, or a passkey assertion in their place. Never both.
 */
export type StepUpCredentials =
  | { currentPassword: string; totpCode?: string }
  | { passkey: StepUpPasskeyRequest }

type Proof = 'password' | 'passkey'

const ProofHint = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const ProofSwitch = styled(Button)`
  align-self: flex-start;
  padding-inline: 0;
`

interface StepUpDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  title: string
  description: ReactNode
  submitLabel: string
  /** The submit button's look; `destructive` for a change that can lock the user out. */
  submitVariant?: ComponentProps<typeof Button>['variant']
  /** Shown while the error has no message of its own. */
  fallbackError: string
  /** Fields of the change itself, shown above the password. */
  children?: ReactNode
  trigger?: ReactNode
  /**
   * Makes the change. Resolves true to close the dialog, false to keep it open for another
   * try; a rejection is shown in the dialog.
   */
  onConfirm: (credentials: StepUpCredentials) => Promise<boolean>
}

type Refusal =
  | { kind: 'failed' }
  | { kind: 'passkeyFailed' }
  | { kind: 'limited' }
  | { kind: 'emailUnverified' }
  | { kind: 'noPasskey' }
  | { kind: 'passkeyUnavailable' }
  | { kind: 'wrongAddress' }
  | { kind: 'other', message: string }

function refusalOf(err: unknown, fallback: string, proof: Proof): Refusal {
  const failure = passkeyFailureOf(err)
  if (failure === 'wrongAddress' || failure === 'limited') return { kind: failure }
  // Under the password the server's own message says which service did not answer.
  if (failure === 'unavailable' && proof === 'passkey') return { kind: 'passkeyUnavailable' }

  switch (apiErrorReason(err)) {
    case 'step_up_failed':
      return { kind: proof === 'passkey' ? 'passkeyFailed' : 'failed' }
    case 'email_unverified':
      return { kind: 'emailUnverified' }
    case 'no_passkey':
      return { kind: 'noPasskey' }
    default:
      return { kind: 'other', message: parseApiError(err, fallback).message }
  }
}

/** Asks for the options and the browser's passkey; null when the prompt ended without one. */
async function passkeyCredentials(): Promise<StepUpCredentials | null> {
  const answer = await postPasskeyStepUpOptions()
  if (!answer.data) throw new Error('The step-up options answer carried no options')

  // The schema declares the options as an open object; they are the WebAuthn request options.
  const proof = await getPasskeyAssertion(answer.data as unknown as PasskeyRequestOptionsResponse)

  return proof && { passkey: proof }
}

/**
 * Asks for the current password, and a code from the authenticator app when TOTP is on,
 * before a sensitive change such as a new email address or password, or adding or removing a
 * passkey. An account with a passkey can confirm with it instead, where the browser can run one; a
 * passkey-only account sees only the passkey. A wrong password, code or passkey clears the fields
 * and keeps the dialog open, and so does a closed passkey prompt; after too many attempts the dialog
 * stays locked until it is closed.
 */
export function StepUpDialog({
  open,
  onOpenChange,
  title,
  description,
  submitLabel,
  submitVariant = 'default',
  fallbackError,
  children,
  trigger,
  onConfirm,
}: StepUpDialogProps) {
  const { t } = useTranslation()
  const totpEnabled = useAuthStore((s) => s.user?.totpEnabled === true)
  // Unknown until the profile is read, which leaves the password form first.
  const passwordless = useAuthStore((s) => s.user?.hasPassword === false)
  const passkeyUsable = canOfferPasskey()
  const passkeys = usePasskeyList({ enabled: open && !passwordless && passkeyUsable })
  const invalidatePasskeys = useInvalidatePasskeys()
  const hasPasskey = passkeyUsable && (passkeys.data?.length ?? 0) > 0
  // A passkey-only account has no proof to give where the browser cannot run a passkey.
  const noProofHere = passwordless && !passkeyUsable
  const [chosenProof, setChosenProof] = useState<Proof>('password')
  const proof: Proof = passwordless ? 'passkey' : chosenProof
  const [currentPassword, setCurrentPassword] = useState('')
  const [totpCode, setTotpCode] = useState('')
  const [loading, setLoading] = useState(false)
  const [refusal, setRefusal] = useState<Refusal | null>(null)

  // Bumped whenever a submit starts or the dialog closes or unmounts; a result from an older submit
  // is dropped.
  const submitToken = useRef(0)
  const passwordInput = useRef<HTMLInputElement>(null)
  const submitButton = useRef<HTMLButtonElement>(null)
  // Set by a switch of proof: the switch that held the focus is gone, so the new proof takes it.
  const focusSwitchedProof = useRef(false)

  const clearCredentials = () => {
    setCurrentPassword('')
    setTotpCode('')
  }

  useEffect(() => {
    if (!open) submitToken.current += 1
  }, [open])

  useEffect(() => {
    const tokens = submitToken
    return () => {
      tokens.current += 1
    }
  }, [])

  // Before the focus scope finds the focused switch removed and moves the focus to the dialog.
  useLayoutEffect(() => {
    if (!focusSwitchedProof.current) return
    focusSwitchedProof.current = false
    if (chosenProof === 'password') passwordInput.current?.focus()
    else submitButton.current?.focus()
  }, [chosenProof])

  // Closing, by the user or by the parent, drops whatever the dialog was holding.
  const [wasOpen, setWasOpen] = useState(open)
  if (wasOpen !== open) {
    setWasOpen(open)
    if (!open) {
      clearCredentials()
      setRefusal(null)
      setLoading(false)
      setChosenProof('password')
    }
  }

  const switchProof = (next: Proof) => {
    clearCredentials()
    // The step-up throttle counts both proofs, so the lock outlives the switch.
    setRefusal((current) => (current?.kind === 'limited' ? current : null))
    focusSwitchedProof.current = true
    setChosenProof(next)
  }

  const handleOpenChange = (next: boolean) => {
    if (!next && loading) return
    onOpenChange(next)
  }

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault()
    if (noProofHere) return
    const token = ++submitToken.current
    setRefusal(null)
    setLoading(true)

    try {
      const credentials = proof === 'passkey'
        ? await passkeyCredentials()
        : { currentPassword, ...(totpEnabled ? { totpCode } : {}) }
      if (token !== submitToken.current) return
      if (credentials === null) {
        // The prompt ended without a passkey; the dialog stays as it was.
        setLoading(false)
        return
      }

      const done = await onConfirm(credentials)
      if (token !== submitToken.current) return
      // A confirmed or abandoned attempt has used the code; the next one starts over.
      clearCredentials()
      setLoading(false)
      if (done) onOpenChange(false)
    } catch (err: unknown) {
      if (token !== submitToken.current) return
      clearCredentials()
      setLoading(false)
      const next = refusalOf(err, fallbackError, proof)
      if (next.kind === 'noPasskey') {
        // The list offered a passkey the account no longer has.
        invalidatePasskeys()
        if (!passwordless) setChosenProof('password')
      }
      setRefusal(next)
    }
  }

  const errorMessage = (() => {
    switch (refusal?.kind) {
      case 'failed':
        return t('auth.stepUp.failed')
      case 'passkeyFailed':
        return t('auth.stepUp.passkeyFailed')
      case 'limited':
        return t('auth.stepUp.limited')
      case 'noPasskey':
        return passwordless ? t('auth.stepUp.noPasskeyLeft') : t('auth.stepUp.noPasskey')
      case 'passkeyUnavailable':
        return t('auth.stepUp.passkeyUnavailable')
      case 'wrongAddress':
        return t('auth.stepUp.passkeyWrongAddress')
      case 'other':
        return refusal.message
      default:
        return null
    }
  })()

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      {trigger && <DialogTrigger asChild>{trigger}</DialogTrigger>}
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        {refusal?.kind === 'emailUnverified' ? (
          <EmailVerificationNotice />
        ) : (
          <Form onSubmit={handleSubmit}>
            {errorMessage && (
              <ErrorBox role="alert">{errorMessage}</ErrorBox>
            )}
            {children}
            {proof === 'passkey' ? (
              <>
                <ProofHint>{noProofHere ? t('auth.stepUp.passkeyNotHere') : t('auth.stepUp.passkeyHint')}</ProofHint>
                {!passwordless && (
                  <ProofSwitch type="button" variant="link" disabled={loading} onClick={() => switchProof('password')}>
                    {t('auth.stepUp.usePassword')}
                  </ProofSwitch>
                )}
              </>
            ) : (
              <>
                <div>
                  <FieldLabel htmlFor="step-up-password">
                    {t('auth.stepUp.currentPassword')}
                  </FieldLabel>
                  <Input
                    ref={passwordInput}
                    id="step-up-password"
                    type="password"
                    required
                    value={currentPassword}
                    onChange={(e) => setCurrentPassword(e.target.value)}
                    autoComplete="current-password"
                  />
                </div>
                {totpEnabled && (
                  <div>
                    <FieldLabel htmlFor="step-up-code">
                      {t('auth.totpCode')}
                    </FieldLabel>
                    <Input
                      id="step-up-code"
                      required
                      value={totpCode}
                      onChange={(e) => setTotpCode(e.target.value)}
                      autoComplete="one-time-code"
                      inputMode="numeric"
                      maxLength={6}
                    />
                  </div>
                )}
                {hasPasskey && (
                  <ProofSwitch type="button" variant="link" disabled={loading} onClick={() => switchProof('passkey')}>
                    {t('auth.stepUp.usePasskey')}
                  </ProofSwitch>
                )}
              </>
            )}
            <DialogFooter>
              <Button variant="outline" type="button" disabled={loading} onClick={() => handleOpenChange(false)}>
                {t('common.cancel')}
              </Button>
              <Button ref={submitButton} type="submit" variant={submitVariant} disabled={loading || refusal?.kind === 'limited' || noProofHere}>
                {loading ? <SpinningIconWithMargin size={14} /> : null}
                {submitLabel}
              </Button>
            </DialogFooter>
          </Form>
        )}
      </DialogContent>
    </Dialog>
  )
}
