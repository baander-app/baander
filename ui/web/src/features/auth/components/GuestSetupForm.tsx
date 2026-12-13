import { type FormEvent, useState } from 'react'
import styled from 'styled-components'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useTranslation } from '@/shared/i18n'
import { createLogger } from '@/shared/lib/logger'
import { ContentText } from '@/shared/typography'
import { type GuestSetup, type GuestSetupRefusal, useGuestSetup } from '../hooks/use-guest-setup'
import { useAuthStore } from '../stores/auth-store'
import { PASSWORD_MAX_LENGTH, PASSWORD_MIN_LENGTH } from './ResetPasswordForm'
import {
  ErrorAlert,
  FieldWrapper,
  FooterText,
  Form,
  FullWidthButton,
  Hint,
  Intro,
  Label,
  Notice,
  TextLink,
} from './auth-form-styles'

const logger = createLogger('GuestSetupForm')

const GuestName = styled(ContentText)`
  text-align: center;
`

const NameSkeleton = styled(Skeleton)`
  height: 1.5rem;
  background: var(--color-muted);
`

const ButtonSkeleton = styled(Skeleton)`
  height: 2rem;
  background: var(--color-muted);
`

interface GuestSetupFormProps {
  /** The token from the setup link, or null when the link carried none. */
  token: string | null
}

/**
 * Checks a guest's setup link and lets the friend set the account up with a passkey, or with a
 * password and the address they will sign in with. A signed-in visitor signs out first, so the
 * setup never replaces another account's session in this browser.
 */
export function GuestSetupForm({ token }: GuestSetupFormProps) {
  const setup = useGuestSetup(token)
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated)
  const { link } = setup

  switch (link.status) {
    case 'checking':
      return <CheckingLink />

    case 'unusable':
      return <UnusableSetupLink refusal={link.refusal} />

    case 'unreadable':
      return <UnreadableSetupLink onRetry={setup.recheck} />

    case 'ready':
      return (
        <Form as="div">
          <GuestName textRole="subtitle" element="p" text={link.name} />
          {/* Setting up signs the guest in before the page moves on; that session is not another account's. */}
          {isAuthenticated && setup.settingUp === null ? <SignOutFirst /> : <SetupChoices setup={setup} />}
        </Form>
      )
  }
}

function CheckingLink() {
  const { t } = useTranslation()

  return (
    <Form as="div" role="status" aria-label={t('auth.guestSetup.checking')}>
      <NameSkeleton />
      <ButtonSkeleton />
      <ButtonSkeleton />
    </Form>
  )
}

/** Shown for a link that was used, expired, replaced or never valid. */
function UnusableSetupLink({ refusal }: { refusal: GuestSetupRefusal }) {
  const { t } = useTranslation()
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated)

  return (
    <Form as="div">
      <ErrorAlert role="alert">
        {t(`auth.guestSetup.${refusal}`)}
      </ErrorAlert>
      <FooterText>
        {isAuthenticated
          ? <TextLink to="/">{t('auth.guestSetup.continue')}</TextLink>
          : <TextLink to="/login">{t('auth.guestSetup.logIn')}</TextLink>}
      </FooterText>
    </Form>
  )
}

function UnreadableSetupLink({ onRetry }: { onRetry: () => void }) {
  const { t } = useTranslation()

  return (
    <Form as="div">
      <ErrorAlert role="alert">
        {t('auth.guestSetup.unreadable')}
      </ErrorAlert>
      <FullWidthButton variant="ghost" onClick={onRetry}>
        {t('auth.guestSetup.tryAgain')}
      </FullWidthButton>
    </Form>
  )
}

function SignOutFirst() {
  const { t } = useTranslation()
  const logout = useAuthStore((s) => s.logout)
  const [signingOut, setSigningOut] = useState(false)

  const signOut = async () => {
    setSigningOut(true)
    try {
      await logout()
    } catch (err: unknown) {
      logger.error('Signing out to set up a guest account failed:', err)
    } finally {
      setSigningOut(false)
    }
  }

  return (
    <>
      <Notice role="status">
        {t('auth.guestSetup.signedIn')}
      </Notice>
      <FullWidthButton onClick={signOut} disabled={signingOut}>
        {t('auth.guestSetup.signOutAndContinue')}
      </FullWidthButton>
    </>
  )
}

/** The passkey first, and a password with a sign-in address as the second choice. */
function SetupChoices({ setup }: { setup: GuestSetup }) {
  const { t } = useTranslation()
  const [usePassword, setUsePassword] = useState(false)

  if (usePassword) {
    return <PasswordSetup setup={setup} onUsePasskey={() => setUsePassword(false)} />
  }

  const busy = setup.settingUp !== null
  const failure = setup.failure?.credential === 'passkey' ? setup.failure.message : null

  return (
    <>
      <Intro>{t('auth.guestSetup.intro')}</Intro>
      {failure && (
        <ErrorAlert role="alert">
          {failure}
        </ErrorAlert>
      )}
      <div>
        <FullWidthButton onClick={setup.setUpPasskey} disabled={busy} aria-describedby="guest-setup-passkey-hint">
          {setup.settingUp === 'passkey' ? t('auth.guestSetup.settingUp') : t('auth.guestSetup.passkey')}
        </FullWidthButton>
        <Hint id="guest-setup-passkey-hint">
          {t('auth.guestSetup.passkeyHint')}
        </Hint>
      </div>
      <FullWidthButton variant="outline" onClick={() => setUsePassword(true)} disabled={busy}>
        {t('auth.guestSetup.usePassword')}
      </FullWidthButton>
    </>
  )
}

interface PasswordSetupProps {
  setup: GuestSetup
  onUsePasskey: () => void
}

function PasswordSetup({ setup, onUsePasskey }: PasswordSetupProps) {
  const { t } = useTranslation()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [invalid, setInvalid] = useState<string | null>(null)

  const busy = setup.settingUp !== null
  const failure = invalid ?? (setup.failure?.credential === 'password' ? setup.failure.message : null)

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault()
    setInvalid(null)

    if (password.length < PASSWORD_MIN_LENGTH || password.length > PASSWORD_MAX_LENGTH) {
      setInvalid(t('auth.guestSetup.passwordLength'))
      return
    }

    if (password !== confirmPassword) {
      setInvalid(t('auth.passwordMismatch'))
      return
    }

    await setup.setUpPassword(email.trim(), password)
  }

  return (
    <Form onSubmit={handleSubmit}>
      <Intro>{t('auth.guestSetup.passwordIntro')}</Intro>
      {failure && (
        <ErrorAlert role="alert" id="guest-setup-error">
          {failure}
        </ErrorAlert>
      )}

      <FieldWrapper>
        <Label htmlFor="guest-setup-email">
          {t('auth.email')}
        </Label>
        <Input
          id="guest-setup-email"
          type="email"
          required
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          autoComplete="email"
          aria-describedby="guest-setup-email-hint"
          autoFocus
        />
        <Hint id="guest-setup-email-hint">
          {t('auth.guestSetup.emailHint')}
        </Hint>
      </FieldWrapper>

      <FieldWrapper>
        <Label htmlFor="guest-setup-password">
          {t('auth.password')}
        </Label>
        <Input
          id="guest-setup-password"
          type="password"
          required
          minLength={PASSWORD_MIN_LENGTH}
          maxLength={PASSWORD_MAX_LENGTH}
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          autoComplete="new-password"
          aria-describedby="guest-setup-password-hint"
        />
        <Hint id="guest-setup-password-hint">
          {t('auth.guestSetup.passwordLength')}
        </Hint>
      </FieldWrapper>

      <FieldWrapper>
        <Label htmlFor="guest-setup-confirm-password">
          {t('auth.confirmPassword')}
        </Label>
        <Input
          id="guest-setup-confirm-password"
          type="password"
          required
          maxLength={PASSWORD_MAX_LENGTH}
          value={confirmPassword}
          onChange={(e) => setConfirmPassword(e.target.value)}
          autoComplete="new-password"
          aria-invalid={invalid !== null && password !== confirmPassword}
          aria-describedby={failure ? 'guest-setup-error' : undefined}
        />
      </FieldWrapper>

      <FullWidthButton type="submit" disabled={busy}>
        {setup.settingUp === 'password' ? t('auth.guestSetup.settingUp') : t('auth.guestSetup.submitPassword')}
      </FullWidthButton>
      <FullWidthButton type="button" variant="ghost" onClick={onUsePasskey} disabled={busy}>
        {t('auth.guestSetup.usePasskey')}
      </FullWidthButton>
    </Form>
  )
}
