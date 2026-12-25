import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { Copy, Trash2 } from 'lucide-react'
import styled from 'styled-components'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { AppKeyResource, CreatedAppKeyResource } from '@/shared/api-client/gen/endpoints'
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
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { useClipboardCopy } from '@/shared/hooks/use-clipboard-copy'
import { useTranslation } from '@/shared/i18n'
import { capturePrincipal, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { formatDay, formatRelativeDay } from '@/shared/utils/format-relative-time'
import { useAppKeys, useCreateAppKey, useRevokeAppKey } from '../hooks/use-app-keys'
import { ErrorBox, FieldLabel, SpinningIconWithMargin } from './settings-form-styles'
import { StepUpDialog, type StepUpCredentials } from './StepUpDialog'

const NAME_LENGTH = 255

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
  gap: 1rem;
`

const Heading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Caption = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Empty = styled(Caption)`
  padding: 1.5rem 0;
  text-align: center;
`

const LoadError = styled.div`
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.5rem;
`

const LoadErrorText = styled(Caption)`
  color: var(--color-destructive);
`

const KeySkeleton = styled(Skeleton)`
  height: 6rem;
  background: var(--color-muted);
`

const KeyList = styled.ul`
  margin: 0;
  padding: 0;
  list-style: none;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const KeyRow = styled.li`
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.5rem 0.75rem;
`

const KeyText = styled.div`
  min-width: 0;
`

const KeyName = styled(ContentText)`
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Entries = styled.dl`
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const EntryName = styled.dt`
  margin-bottom: 0.375rem;
  ${textRole('caption')}
  font-weight: 500;
  color: var(--color-muted-foreground);
`

const EntryRow = styled.dd`
  margin: 0;
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const EntryValue = styled.code`
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.5rem 0.75rem;
  ${textRole('mono-sm')}
  user-select: all;
`

const CopyResult = styled(Caption)`
  margin: 0;
`

/**
 * The keys that sign a member's music apps in to the Subsonic-compatible API, one per app. A new
 * key is shown once, with what else the app asks for.
 */
export function AppKeyManagement() {
  const { t } = useTranslation()
  const { data: keys = [], isPending, isError, refetch } = useAppKeys()
  const createKey = useCreateAppKey()
  const { reset: forgetKey } = createKey
  const [naming, setNaming] = useState(false)
  const [name, setName] = useState('')
  const [revoking, setRevoking] = useState<AppKeyResource | null>(null)
  const closeRevoke = useCallback(() => setRevoking(null), [])
  // Another account in this tab must not see the key made for the one before it. A change of the
  // member's own access leaves it up: the server does not show it again.
  useEffect(() => {
    const member = capturePrincipal()

    return subscribeOwnership(() => {
      if (isCurrentOwnership(member)) return
      forgetKey()
      setNaming(false)
      setName('')
      setRevoking(null)
    })
  }, [forgetKey])

  const make = async (stepUp: StepUpCredentials) => {
    const member = capturePrincipal()
    await createKey.mutateAsync({ name: name.trim(), ...stepUp })
    if (!isCurrentOwnership(member)) forgetKey()
    setName('')

    return true
  }

  return (
    <Container>
      <HeaderRow>
        <div>
          <Heading>{t('settings.appKeys.title')}</Heading>
          <Caption>{t('settings.appKeys.description')}</Caption>
        </div>
        <Button size="sm" variant="outline" onClick={() => setNaming(true)}>
          {t('settings.appKeys.make')}
        </Button>
      </HeaderRow>

      {isPending ? (
        <KeySkeleton role="status" aria-label={t('settings.appKeys.loading')} />
      ) : isError ? (
        <LoadError>
          <LoadErrorText role="alert">{t('settings.appKeys.loadFailed')}</LoadErrorText>
          <Button size="sm" variant="ghost" onClick={() => refetch()}>{t('common.retry')}</Button>
        </LoadError>
      ) : keys.length === 0 ? (
        <Empty>{t('settings.appKeys.empty')}</Empty>
      ) : (
        <>
          <KeyList aria-label={t('settings.appKeys.title')}>
            {keys.map(key => (
              <KeyRow key={key.publicId}>
                <KeyText>
                  <KeyName textRole="body" text={key.name} element="p" />
                  <Caption>
                    {t('settings.appKeys.made', { day: formatDay(key.createdAt) })}
                    {' · '}
                    {key.lastUsedAt === null
                      ? t('settings.appKeys.unused')
                      : t('settings.appKeys.lastUsed', { day: formatRelativeDay(key.lastUsedAt) })}
                  </Caption>
                </KeyText>
                <Hint text={t('settings.appKeys.revoke')}>
                  <Button
                    size="icon"
                    variant="ghost"
                    style={{ flexShrink: 0, height: 28, width: 28 }}
                    aria-label={t('settings.appKeys.revokeLabel', { name: key.name })}
                    onClick={() => setRevoking(key)}
                  >
                    <Trash2 size={14} style={{ color: 'var(--color-muted-foreground)' }} />
                  </Button>
                </Hint>
              </KeyRow>
            ))}
          </KeyList>
          <Caption>{t('settings.appKeys.ends')}</Caption>
        </>
      )}

      <StepUpDialog
        open={naming}
        onOpenChange={setNaming}
        title={t('settings.appKeys.makeTitle')}
        description={t('settings.appKeys.makeDescription')}
        submitLabel={t('settings.appKeys.make')}
        fallbackError={t('settings.appKeys.makeFailed')}
        onConfirm={make}
      >
        <div>
          <FieldLabel htmlFor="app-key-name">{t('settings.appKeys.name')}</FieldLabel>
          <Input
            id="app-key-name"
            required
            // A name of blanks alone, which `required` lets through.
            pattern=".*\S.*"
            maxLength={NAME_LENGTH}
            placeholder={t('settings.appKeys.nameExample')}
            value={name}
            onChange={event => setName(event.target.value)}
            autoFocus
          />
        </div>
      </StepUpDialog>

      <Dialog open={createKey.data !== undefined} onOpenChange={open => { if (!open) forgetKey() }}>
        {createKey.data && <NewKey created={createKey.data} onDone={forgetKey} />}
      </Dialog>

      <Dialog open={revoking !== null} onOpenChange={open => { if (!open) closeRevoke() }}>
        {revoking && <RevokeKey target={revoking} onDone={closeRevoke} />}
      </Dialog>
    </Container>
  )
}

function Hint({ text, children }: { text: string, children: ReactNode }) {
  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>{children}</TooltipTrigger>
        <TooltipContent>{text}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}

function NewKey({ created, onDone }: { created: CreatedAppKeyResource, onDone: () => void }) {
  const { t } = useTranslation()
  const email = useAuthStore(state => state.user?.email ?? '')
  const { state, copy } = useClipboardCopy()
  const entries = [
    { name: t('settings.appKeys.server'), value: window.location.origin },
    { name: t('settings.appKeys.user'), value: email },
    { name: t('settings.appKeys.key'), value: created.key },
  ]

  return (
    <DialogContent
      onInteractOutside={event => event.preventDefault()}
      // The first button would show its tooltip with the focus.
      onOpenAutoFocus={(event) => {
        event.preventDefault()
        if (event.currentTarget instanceof HTMLElement) event.currentTarget.focus()
      }}
    >
      <DialogHeader>
        <DialogTitle>{t('settings.appKeys.newTitle', { name: created.name })}</DialogTitle>
        <DialogDescription>{t('settings.appKeys.newDescription')}</DialogDescription>
      </DialogHeader>
      <Entries>
        {entries.map(entry => (
          <div key={entry.name}>
            <EntryName>{entry.name}</EntryName>
            <EntryRow>
              <EntryValue translate="no">{entry.value}</EntryValue>
              <Hint text={t('settings.appKeys.copy')}>
                <Button
                  size="icon"
                  variant="outline"
                  aria-label={t('settings.appKeys.copyLabel', { entry: entry.name })}
                  onClick={() => copy(entry.value)}
                >
                  <Copy size={14} />
                </Button>
              </Hint>
            </EntryRow>
          </div>
        ))}
      </Entries>
      <CopyResult aria-live="polite">
        {state === 'copied' && t('settings.appKeys.copied')}
        {state === 'failed' && t('settings.appKeys.copyFailed')}
      </CopyResult>
      <DialogFooter>
        <Button onClick={onDone}>{t('settings.appKeys.done')}</Button>
      </DialogFooter>
    </DialogContent>
  )
}

function RevokeKey({ target, onDone }: { target: AppKeyResource, onDone: () => void }) {
  const { t } = useTranslation()
  const revokeKey = useRevokeAppKey()

  return (
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{t('settings.appKeys.revokeTitle', { name: target.name })}</DialogTitle>
        <DialogDescription>{t('settings.appKeys.revokeDescription')}</DialogDescription>
      </DialogHeader>
      {revokeKey.isError && (
        <ErrorBox role="alert">{parseApiError(revokeKey.error, t('settings.appKeys.revokeFailed')).message}</ErrorBox>
      )}
      <DialogFooter>
        <Button variant="outline" onClick={onDone}>{t('common.cancel')}</Button>
        <Button
          variant="destructive"
          disabled={revokeKey.isPending}
          onClick={() => revokeKey.mutate(target.publicId, { onSuccess: onDone })}
        >
          {revokeKey.isPending ? <SpinningIconWithMargin size={14} /> : null}
          {t('settings.appKeys.revoke')}
        </Button>
      </DialogFooter>
    </DialogContent>
  )
}
