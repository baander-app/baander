import { type FormEvent, useState } from 'react';
import { AxiosError } from 'axios';
import { Link } from 'react-router-dom';
import { useAuthStore } from '../stores/auth-store';
import { usePasskeyLogin } from '../hooks/use-passkey-login';
import { useTranslation } from '@/shared/i18n';
import { Input } from '@/shared/components/ui/input';
import { Button } from '@/shared/components/ui/button';
import { parseApiError } from '../lib/parse-api-error';
import styled from 'styled-components';
import { textRole } from '@/shared/theme';

const Form = styled.form`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`;

const ErrorAlert = styled.div`
  border-radius: var(--radius-md);
  background-color: var(--color-muted);
  padding: 0.75rem;
  ${textRole('body')}
  color: var(--color-destructive);
`;

const FieldWrapper = styled.div``;

const Label = styled.label`
  display: block;
  margin-bottom: 0.375rem;
  ${textRole('caption')}
  font-weight: 500;
  color: var(--color-muted-foreground);
`;

const Honeypot = styled.div`
  position: absolute;
  left: -9999px;
  opacity: 0;
  height: 0;
  width: 0;
  overflow: hidden;
`;

const StyledButton = styled(Button)`
  width: 100%;
`;

const ForgotLink = styled(Link)`
  display: inline-block;
  margin-top: 0.375rem;
  ${textRole('caption')}
  color: var(--color-accent-text);
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
`;

export function LoginForm() {
  const {t} = useTranslation();
  const login = useAuthStore((s) => s.login);
  const isLoading = useAuthStore((s) => s.isLoading);

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [totpCode, setTotpCode] = useState('');
  const [showTotp, setShowTotp] = useState(false);
  const [honeypot, setHoneypot] = useState('');
  const [error, setError] = useState<string | null>(null);
  const passkey = usePasskeyLogin();
  const signingIn = isLoading || passkey.pending;

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);

    if (honeypot) return;

    const sentCode = showTotp && totpCode !== '';
    try {
      await login(email, password, showTotp ? totpCode : undefined, honeypot);
    } catch (err: unknown) {
      const parsed = parseApiError(err, t('common.error'));
      if (err instanceof AxiosError && err.response?.status === 429) {
        setError(t('auth.loginThrottled'));
      } else if (parsed.code === 'AUTH_TOTP_REQUIRED') {
        setShowTotp(true);
      } else if (sentCode && parsed.code === 'AUTH_INVALID_CREDENTIALS') {
        // The password was accepted before the code was asked for; a code counts once.
        setTotpCode('');
        setError(t('auth.totpRejected'));
      } else {
        setError(parsed.message);
      }
    }
  };

  const handlePasskey = async () => {
    setError(null);
    const failure = await passkey.signIn();
    if (failure !== null) setError(failure);
  };

  return (
    <Form onSubmit={handleSubmit}>
      {error && (
        <ErrorAlert role="alert">
          {error}
        </ErrorAlert>
      )}

      <FieldWrapper>
        <Label htmlFor="email">
          {t('auth.email')}
        </Label>
        <Input
          id="email"
          type="email"
          required
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          autoComplete="email"
        />
      </FieldWrapper>

      <FieldWrapper>
        <Label htmlFor="password">
          {t('auth.password')}
        </Label>
        <Input
          id="password"
          type="password"
          required
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          autoComplete="current-password"
        />
        <ForgotLink to="/forgot-password">
          {t('auth.forgotPassword')}
        </ForgotLink>
      </FieldWrapper>

      {showTotp && (
        <FieldWrapper>
          <Label htmlFor="totp">
            {t('auth.totpCode')}
          </Label>
          <Input
            id="totp"
            type="text"
            inputMode="numeric"
            required
            value={totpCode}
            onChange={(e) => setTotpCode(e.target.value)}
            autoFocus
          />
        </FieldWrapper>
      )}

      {/* Honeypot — hidden from humans, bots auto-fill it */}
      <Honeypot aria-hidden="true">
        <label htmlFor="username">Username</label>
        <input
          id="username"
          name="username"
          type="text"
          tabIndex={-1}
          autoComplete="off"
          onChange={(e) => setHoneypot(e.target.value)}
        />
      </Honeypot>

      <StyledButton type="submit" disabled={signingIn}>
        {isLoading && !passkey.pending ? t('common.loading') : t('auth.login')}
      </StyledButton>

      {passkey.offered && (
        <StyledButton type="button" variant="outline" onClick={handlePasskey} disabled={signingIn}>
          {passkey.pending ? t('auth.passkeyLogin.signingIn') : t('auth.passkeyLogin.signIn')}
        </StyledButton>
      )}
    </Form>
  );
}
