import { type FormEvent, useEffect, useRef, useState } from 'react'
import styled from 'styled-components'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { postTotpEnable, type PostTotpSetup200Data } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { QrCode } from './QrCode'
import { ErrorBox, FieldLabel, Form, SpinningIconWithMargin } from './settings-form-styles'

const Scan = styled.div`
  display: flex;
  justify-content: center;
`

const SecretKey = styled.p`
  ${textRole('mono-sm')}
  overflow-wrap: anywhere;
  user-select: all;
`

/** Groups of four, which are easier to type into an app than one long word. */
const grouped = (secret: string) => secret.replace(/(.{4})(?=.)/g, '$1 ')

interface TwoFactorEnableDialogProps {
  /** What the authenticator app needs, or null while no setup waits for its first code. */
  setup: PostTotpSetup200Data | null
  onClose: () => void
  onEnabled: () => Promise<void>
}

/**
 * Shows the new secret and asks for a first code, which proves that the app holds it. The server
 * turns two-factor sign-in on only then, so closing the dialog leaves the account as it was.
 */
export function TwoFactorEnableDialog({ setup, onClose, onEnabled }: TwoFactorEnableDialogProps) {
  const { t } = useTranslation()
  const [code, setCode] = useState('')
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const codeInput = useRef<HTMLInputElement>(null)
  const mounted = useRef(false)

  useEffect(() => {
    mounted.current = true

    return () => {
      mounted.current = false
    }
  }, [])

  const close = () => {
    setCode('')
    setError(null)
    onClose()
  }

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault()
    setError(null)
    setLoading(true)
    try {
      await postTotpEnable({ code })
    } catch (err: unknown) {
      if (!mounted.current) return
      setCode('')
      setLoading(false)
      setError(parseApiError(err, t('auth.twoFactor.setUpFailed')).message)
      codeInput.current?.focus()
      return
    }
    await onEnabled()
    if (!mounted.current) return
    setLoading(false)
    close()
  }

  return (
    <Dialog open={setup !== null} onOpenChange={(open) => !open && !loading && close()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('auth.twoFactor.scanTitle')}</DialogTitle>
          <DialogDescription>
            {t('auth.twoFactor.scanDescription')} {t('auth.stepUp.signsOutOtherSessions')}
          </DialogDescription>
        </DialogHeader>
        <Form onSubmit={handleSubmit}>
          {error && <ErrorBox role="alert">{error}</ErrorBox>}
          {setup?.provisioningUri && (
            <Scan>
              <QrCode text={setup.provisioningUri} label={t('auth.twoFactor.qrCode')} />
            </Scan>
          )}
          {setup?.secret && (
            <div>
              <FieldLabel as="p">{t('auth.twoFactor.secretKey')}</FieldLabel>
              <SecretKey>{grouped(setup.secret)}</SecretKey>
            </div>
          )}
          <div>
            <FieldLabel htmlFor="two-factor-code">{t('auth.totpCode')}</FieldLabel>
            <Input
              ref={codeInput}
              id="two-factor-code"
              required
              autoFocus
              value={code}
              onChange={(event) => setCode(event.target.value.replace(/\D/g, '').slice(0, 6))}
              autoComplete="one-time-code"
              inputMode="numeric"
              pattern="[0-9]{6}"
            />
          </div>
          <DialogFooter>
            <Button variant="outline" type="button" disabled={loading} onClick={close}>
              {t('common.cancel')}
            </Button>
            <Button type="submit" disabled={loading}>
              {loading ? <SpinningIconWithMargin size={14} /> : null}
              {t('auth.twoFactor.turnOn')}
            </Button>
          </DialogFooter>
        </Form>
      </DialogContent>
    </Dialog>
  )
}
