import { useState } from 'react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { StatusDot } from '@/shared/components/status-dot'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'
import { type AdminOAuthClientResource } from '@/shared/api-client/gen/endpoints'
import { useOAuthClients } from '../hooks/use-oauth-clients'
import { AUTH_METHOD_LABELS, CLIENT_TYPE_LABELS } from '../components/oauth-clients/client-type-labels'
import { CreateOAuthClientDialog } from '../components/oauth-clients/CreateOAuthClientDialog'
import { ReplaceKeysDialog } from '../components/oauth-clients/ReplaceKeysDialog'
import { RevokeOAuthClientDialog } from '../components/oauth-clients/RevokeOAuthClientDialog'
import { RotateSecretDialog } from '../components/oauth-clients/RotateSecretDialog'

type ActiveDialog =
  | { type: 'rotate'; client: AdminOAuthClientResource }
  | { type: 'keys'; client: AdminOAuthClientResource }
  | { type: 'revoke'; client: AdminOAuthClientResource }
  | null

const READ_ONLY_COLUMNS = 'minmax(0, 1fr) 110px 120px 100px'
const MANAGE_COLUMNS = `${READ_ONLY_COLUMNS} 200px`

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const HeaderRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
`

const Note = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const DividerStack = styled.div`
  & > div + div {
    border-top: 1px solid var(--color-border);
  }
`

const Row = styled.div<{ $columns: string }>`
  display: grid;
  grid-template-columns: ${({ $columns }) => $columns};
  align-items: center;
  gap: 0.75rem;
  padding: 0.5rem;
  ${textRole('body-sm')}
`

const ColLabel = styled.span`
  ${textRole('label', { dense: true })}
  color: var(--color-muted-foreground);
`

const NameCell = styled.div`
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 0.125rem;
`

const NameLine = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const ClientId = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('mono-sm', { dense: true })}
  color: var(--color-muted-foreground);
`

const TypeCell = styled.div`
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 0.125rem;
`

const AuthMethod = styled.span`
  ${textRole('caption', { dense: true })}
  color: var(--color-muted-foreground);
`

const DateCell = styled.span`
  ${textRole('mono-sm', { dense: true })}
  color: var(--color-muted-foreground);
`

const ActionsCell = styled.div`
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
`

const SkeletonStack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const SkeletonRow = styled(Skeleton)`
  height: 2.5rem;
  background: var(--color-muted);
`

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  padding: 3rem 0;
  text-align: center;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

/**
 * The first-party client and revoked clients have no actions. A client that authenticates with a
 * secret can rotate it; one that authenticates with signing keys can replace them.
 */
function canRotate(client: AdminOAuthClientResource): boolean {
  return client.authMethod === 'client_secret_post' && !client.revoked
}

function canReplaceKeys(client: AdminOAuthClientResource): boolean {
  return client.authMethod === 'private_key_jwt' && !client.revoked
}

function canRevoke(client: AdminOAuthClientResource): boolean {
  return client.type !== 'first_party' && !client.revoked
}

/**
 * OAuth clients registered with the authorization server. Admins can see the list; only super
 * admins create clients, rotate secrets, and revoke clients, as the API enforces.
 */
export function OAuthClientsPage() {
  const { isSuperAdmin } = useAdminCheck()
  const [showCreate, setShowCreate] = useState(false)
  const [activeDialog, setActiveDialog] = useState<ActiveDialog>(null)
  const { data, isPending: isLoading, isFetching, isError, refetch } = useOAuthClients()
  const clients = isError ? [] : data ?? []
  const columns = isSuperAdmin ? MANAGE_COLUMNS : READ_ONLY_COLUMNS
  const closeDialog = (open: boolean) => {
    if (!open) setActiveDialog(null)
  }

  return (
    <Container>
      <HeaderRow>
        <Note>
          {isSuperAdmin
            ? 'Apps that sign users in through OAuth. A client secret is shown once, when it is created or rotated.'
            : 'Apps that sign users in through OAuth. Only super admins can create, rotate, or revoke clients, or replace their keys.'}
        </Note>
        {isSuperAdmin && (
          <Button size="sm" onClick={() => setShowCreate(true)}>
            Create client
          </Button>
        )}
      </HeaderRow>

      {isError ? (
        <EmptyState role="alert">
          <p>Unable to load OAuth clients.</p>
          <Button size="sm" variant="ghost" onClick={() => refetch()} disabled={isFetching}>Retry</Button>
        </EmptyState>
      ) : isLoading ? (
        <SkeletonStack>
          {Array.from({ length: 3 }).map((_, i) => (
            <SkeletonRow key={i} />
          ))}
        </SkeletonStack>
      ) : clients.length === 0 ? (
        <EmptyState>No OAuth clients yet.</EmptyState>
      ) : (
        <DividerStack role="table" aria-label="OAuth clients">
          <Row $columns={columns} role="row">
            <ColLabel role="columnheader">Name</ColLabel>
            <ColLabel role="columnheader">Type</ColLabel>
            <ColLabel role="columnheader">Created</ColLabel>
            <ColLabel role="columnheader">Status</ColLabel>
            {isSuperAdmin && <span role="columnheader" aria-label="Actions" />}
          </Row>
          {clients.map((client) => (
            <Row key={client.clientId} $columns={columns} role="row" aria-label={client.name}>
              <NameCell role="cell">
                <NameLine textRole="body-sm" text={client.name} />
                <ClientId title="Client ID">{client.clientId}</ClientId>
              </NameCell>
              <TypeCell role="cell">
                <span>{CLIENT_TYPE_LABELS[client.type]}</span>
                {client.type === 'confidential' && <AuthMethod>{AUTH_METHOD_LABELS[client.authMethod]}</AuthMethod>}
              </TypeCell>
              <DateCell role="cell">{new Date(client.createdAt).toLocaleDateString()}</DateCell>
              <span role="cell">
                <StatusDot color={client.revoked ? 'red' : 'green'} label={client.revoked ? 'Revoked' : 'Active'} />
              </span>
              {isSuperAdmin && (
                <ActionsCell role="cell">
                  {canRotate(client) && (
                    <Button size="xs" variant="outline" onClick={() => setActiveDialog({ type: 'rotate', client })}>
                      Rotate secret
                    </Button>
                  )}
                  {canReplaceKeys(client) && (
                    <Button size="xs" variant="outline" onClick={() => setActiveDialog({ type: 'keys', client })}>
                      Replace keys
                    </Button>
                  )}
                  {canRevoke(client) && (
                    <Button size="xs" variant="destructive" onClick={() => setActiveDialog({ type: 'revoke', client })}>
                      Revoke
                    </Button>
                  )}
                </ActionsCell>
              )}
            </Row>
          ))}
        </DividerStack>
      )}

      {isSuperAdmin && (
        <>
          <CreateOAuthClientDialog open={showCreate} onOpenChange={setShowCreate} />
          <RotateSecretDialog
            client={activeDialog?.type === 'rotate' ? activeDialog.client : null}
            open={activeDialog?.type === 'rotate'}
            onOpenChange={closeDialog}
          />
          <ReplaceKeysDialog
            client={activeDialog?.type === 'keys' ? activeDialog.client : null}
            open={activeDialog?.type === 'keys'}
            onOpenChange={closeDialog}
          />
          <RevokeOAuthClientDialog
            client={activeDialog?.type === 'revoke' ? activeDialog.client : null}
            open={activeDialog?.type === 'revoke'}
            onOpenChange={closeDialog}
          />
        </>
      )}
    </Container>
  )
}
