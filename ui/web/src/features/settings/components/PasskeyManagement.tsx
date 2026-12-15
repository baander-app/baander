import { useId, useState } from 'react';
import styled from 'styled-components';
import { Button } from '@/shared/components/ui/button';
import { Input } from '@/shared/components/ui/input';
import { Trash2, Loader2 } from 'lucide-react';
import { useAuthStore } from '@/features/auth/stores/auth-store';
import { useTranslation } from '@/shared/i18n';
import { textRole } from '@/shared/theme';
import { ContentText } from '@/shared/typography';
import { usePasskeyRegistration } from '../hooks/use-passkey-registration';
import { StepUpDialog, type StepUpCredentials } from './StepUpDialog';
import { usePasskeyList, useDeletePasskey } from '../hooks/use-passkey-list';

const Container = styled.div`
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 1rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const HeaderRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
`

const Heading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Subheading = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const SuccessText = styled.p`
  ${textRole('caption')}
  color: var(--color-success);
`

const SpinningIcon = styled(Loader2)`
  animation: spin 1s linear infinite;

  @keyframes spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
  }
`

const SpinningMuted = styled(SpinningIcon)`
  color: var(--color-muted-foreground);
`

const CenterSpinner = styled.div`
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem 0;
`

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 1.5rem 0;
  text-align: center;
`

const EmptyText = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const PasskeyList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const PasskeyItem = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.5rem 0.75rem;
`

const PasskeyInfo = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-width: 0;
`

const PasskeyText = styled.div`
  min-width: 0;
`

const PasskeyName = styled(ContentText)`
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const PasskeyMeta = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

export function PasskeyManagement() {
  const { t } = useTranslation();
  const { register, loading: registering, success } = usePasskeyRegistration();
  const { data: passkeys, isPending: loadingList } = usePasskeyList();
  const deletePasskey = useDeletePasskey();
  const [deleteTarget, setDeleteTarget] = useState<{ publicId: string; name: string } | null>(null);
  const [showRegister, setShowRegister] = useState(false);
  const [passkeyName, setPasskeyName] = useState('');
  const keptNoteId = useId();
  const passwordless = useAuthStore((s) => s.user?.hasPassword === false);

  const items = passkeys ?? [];
  const isLastPasskey = items.length === 1;
  // The server refuses it too: an account without a password signs in only with its passkeys.
  const keepsLastPasskey = passwordless && isLastPasskey;

  async function handleRegister(stepUp: StepUpCredentials) {
    const registered = await register(passkeyName.trim() || 'Passkey', stepUp);
    if (registered) setPasskeyName('');

    return registered;
  }

  async function handleDelete(stepUp: StepUpCredentials) {
    if (!deleteTarget) return true;
    await deletePasskey.mutateAsync({ publicId: deleteTarget.publicId, stepUp });

    return true;
  }

  return (
    <Container>
      <HeaderRow>
        <div>
          <Heading>Passkeys</Heading>
          <Subheading>
            Passwordless authentication for your account
          </Subheading>
        </div>
        <Button size="sm" variant="outline" onClick={() => setShowRegister(true)} disabled={registering}>
          Add
        </Button>
      </HeaderRow>

      {success && (
        <SuccessText>Passkey registered successfully.</SuccessText>
      )}

      {loadingList ? (
        <CenterSpinner>
          <SpinningMuted size={16} />
        </CenterSpinner>
      ) : items.length === 0 ? (
        <EmptyState>
          <EmptyText>No passkeys registered yet</EmptyText>
          <Button size="sm" onClick={() => setShowRegister(true)} disabled={registering}>
            Register your first passkey
          </Button>
        </EmptyState>
      ) : (
        <PasskeyList>
          {items.map((passkey) => (
            <PasskeyItem key={passkey.publicId}>
              <PasskeyInfo>
                <PasskeyText>
                  <PasskeyName textRole="body" text={passkey.name} element="p" />
                  <PasskeyMeta>
                    Created {formatDate(passkey.createdAt)}
                    {passkey.lastUsedAt && ` · Last used ${formatRelative(passkey.lastUsedAt)}`}
                  </PasskeyMeta>
                </PasskeyText>
              </PasskeyInfo>
              <Button
                size="icon"
                variant="ghost"
                style={{ flexShrink: 0, height: 28, width: 28 }}
                aria-label={`Delete ${passkey.name}`}
                aria-describedby={keepsLastPasskey ? keptNoteId : undefined}
                onClick={() => setDeleteTarget(passkey)}
                disabled={deletePasskey.isPending || keepsLastPasskey}
              >
                <Trash2 size={14} style={{ color: 'var(--color-muted-foreground)' }} />
              </Button>
            </PasskeyItem>
          ))}
          {keepsLastPasskey && <Subheading id={keptNoteId}>{t('auth.lastPasskey')}</Subheading>}
        </PasskeyList>
      )}

      {/* Register dialog: step-up first, then the browser's passkey prompt */}
      <StepUpDialog
        open={showRegister}
        onOpenChange={setShowRegister}
        title="Register new passkey"
        description={<>Name this passkey so you can identify it later, and confirm it&rsquo;s you. {t('auth.stepUp.signsOutOtherSessions')}</>}
        submitLabel={registering ? 'Registering...' : 'Register'}
        fallbackError="Failed to register passkey."
        onConfirm={handleRegister}
      >
        <Input
          aria-label="Passkey name"
          placeholder="e.g. YubiKey, iPhone"
          value={passkeyName}
          onChange={(e) => setPasskeyName(e.target.value)}
          autoFocus
        />
      </StepUpDialog>

      <StepUpDialog
        open={!!deleteTarget}
        onOpenChange={(open) => !open && setDeleteTarget(null)}
        title="Delete passkey"
        description={
          <>
            {isLastPasskey
              ? 'This is your only passkey. Deleting it means you could lose access to your account. Make sure you have another way to sign in.'
              : <>Are you sure you want to delete &ldquo;<ContentText textRole="body" text={deleteTarget?.name ?? ''} />&rdquo;?</>}
            {' '}
            {t('auth.stepUp.signsOutOtherSessions')}
          </>
        }
        submitLabel="Delete"
        submitVariant={isLastPasskey ? 'destructive' : 'default'}
        fallbackError="Failed to delete passkey."
        onConfirm={handleDelete}
      />
    </Container>
  );
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleDateString(undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  });
}

function formatRelative(iso: string): string {
  const now = Date.now();
  const then = new Date(iso).getTime();
  const diffMs = now - then;
  const diffDays = Math.floor(diffMs / (1000 * 60 * 60 * 24));

  if (diffDays < 1) return 'today';
  if (diffDays === 1) return 'yesterday';
  if (diffDays < 30) return `${diffDays}d ago`;
  return formatDate(iso);
}
