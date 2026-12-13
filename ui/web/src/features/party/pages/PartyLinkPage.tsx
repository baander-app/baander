import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import styled from 'styled-components'
import {
  deletePartyJoinRequestCancel,
  getGetPartySessionPreviewQueryKey,
  postPartyJoinRequestAsk,
  useGetPartySessionPreview,
  type GetPartySessionPreview200,
  type PartyLinkPreviewResource,
  type PartyLinkPreviewResourceBarSource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { PartyMemberHome } from '../components/PartyMemberHome'
import {
  partyFailureMessage,
  partyRefusalMessage,
  type PartyRefusalCode,
} from '../refusal-messages'
import { requestPartyEntry } from '../services/party-entry'
import { openPartyView } from '../services/party-view'
import { usePartyStore, type PartyNoticeKind } from '../stores/party-store'
import { usePartyViewStore } from '../stores/party-view-store'

const Page = styled.section`
  display: grid;
  align-content: start;
  gap: var(--space-lg);
  max-width: 36rem;
  padding: var(--space-lg);
`

const Header = styled.header`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  overflow-wrap: anywhere;
`

const Title = styled.h1`
  margin: 0;
  ${textRole('title-lg')}
  color: var(--color-foreground);
`

const Body = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

const Text = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-foreground);
`

const Muted = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-destructive);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

const TitleSkeleton = styled(Skeleton)`
  width: 10rem;
  height: 2.25rem;
`

const LineSkeleton = styled(Skeleton)`
  width: 14rem;
  height: 1.5rem;
`

const ButtonSkeleton = styled(Skeleton)`
  width: 7rem;
  height: 2.25rem;
  border-radius: var(--radius-md);
`

/** The notices that change where the user stands with a party: the page reads its preview again. */
const STANDING_NOTICES: ReadonlySet<PartyNoticeKind> = new Set([
  'joined',
  'left',
  'admitted',
  'declined',
  'removed',
  'removed_by_administrator',
  'access_ended',
  'party_ended',
  'party_ended_by_administrator',
])

const BAR_REFUSALS: Record<NonNullable<PartyLinkPreviewResourceBarSource>, PartyRefusalCode> = {
  declined_by_host: 'party_join_declined',
  removed_by_host: 'party_removed_by_host',
  removed_by_administrator: 'party_removed_by_administrator',
}

/** A line of interface text that carries a person's name, with the script rules the name needs. */
function NamedLine({ text, muted = false }: { text: string; muted?: boolean }) {
  const interfaceLanguage = useInterfaceLanguage()
  const Line = muted ? Muted : Text
  return <Line><ContentText element="span" textRole="body" language={interfaceLanguage} text={text} /></Line>
}

/** Runs one request of the page at a time, and keeps the message of its failure. */
function useAction() {
  const { t } = useTranslation()
  const [pending, setPending] = useState(false)
  const [failure, setFailure] = useState<string | null>(null)

  const run = useCallback((action: () => Promise<void>) => {
    setPending(true)
    setFailure(null)
    action()
      .catch((error: unknown) => {
        setFailure(partyFailureMessage(error, t))
      })
      .finally(() => {
        setPending(false)
      })
  }, [t])

  const fail = useCallback((error: unknown) => {
    setFailure(partyFailureMessage(error, t))
  }, [t])

  return {
    pending,
    failure,
    run,
    fail,
  }
}

interface StandingProps {
  preview: PartyLinkPreviewResource
  /** Reads where the user stands again, after a request changed it. */
  reread: () => Promise<unknown>
  show: (preview: PartyLinkPreviewResource) => void
}

function InvitedStanding({ preview, show }: StandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run, fail } = useAction()

  // The tap on Join is the gesture the browser needs to start the party's playback here.
  const join = () => {
    run(() => requestPartyEntry({
      entry: {
        action: 'join',
        partyId: preview.publicId,
      },
      onEntered: () => show({
        ...preview,
        status: 'member',
      }),
      onFailed: fail,
    }))
  }

  return (
    <Body>
      <Text>{t('party.entry.invited')}</Text>
      <Actions>
        <Button disabled={pending} onClick={join}>{pending ? t('party.entry.joining') : t('party.entry.join')}</Button>
      </Actions>
      {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}
    </Body>
  )
}

function CanAskStanding({ preview, show }: StandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run } = useAction()

  const ask = () => {
    run(async () => {
      const asked = (await postPartyJoinRequestAsk(preview.publicId)).data
      if (asked !== undefined) {
        show(asked)
      }
    })
  }

  return (
    <Body>
      <Text>{t('party.entry.canAsk')}</Text>
      <Actions>
        <Button disabled={pending} onClick={ask}>{pending ? t('party.entry.asking') : t('party.entry.ask')}</Button>
      </Actions>
      {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}
    </Body>
  )
}

function RequestedStanding({ preview, reread }: StandingProps) {
  const { t } = useTranslation()
  const { pending, failure, run } = useAction()

  const cancel = () => {
    run(async () => {
      await deletePartyJoinRequestCancel(preview.publicId)
      await reread()
    })
  }

  return (
    <Body role="status">
      {preview.hostDisplayName === null
        ? <Text>{t('party.entry.waitingForHost')}</Text>
        : <NamedLine text={t('party.entry.waitingFor', { name: preview.hostDisplayName })} />}
      <Muted>{t('party.entry.waitingHint')}</Muted>
      <Actions>
        <Button variant="ghost" disabled={pending} onClick={cancel}>
          {pending ? t('party.entry.cancelling') : t('party.entry.cancelRequest')}
        </Button>
      </Actions>
      {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}
    </Body>
  )
}

function EndedStanding({ preview }: StandingProps) {
  const { t } = useTranslation()

  const showRecap = () => {
    usePartyViewStore.getState().showRecap({
      sessionId: preview.publicId,
      endedByAdministrator: preview.endedByAdministrator,
    })
    openPartyView()
  }

  return (
    <Body>
      <Text>{t(preview.endedByAdministrator ? 'party.entry.endedByAdministrator' : 'party.entry.ended')}</Text>
      {preview.recap && (
        <Actions>
          <Button variant="secondary" onClick={showRecap}>{t('party.entry.showRecap')}</Button>
        </Actions>
      )}
    </Body>
  )
}

function BarredStanding({ preview }: StandingProps) {
  const { t } = useTranslation()
  const refusal = BAR_REFUSALS[preview.barSource ?? 'declined_by_host']
  return (
    <Body>
      <Text role="status">{partyRefusalMessage(refusal, t)}</Text>
    </Body>
  )
}

function Standing(props: StandingProps) {
  switch (props.preview.status) {
    case 'invited':
      return <InvitedStanding {...props} />
    case 'can_ask':
      return <CanAskStanding {...props} />
    case 'requested':
      return <RequestedStanding {...props} />
    case 'barred':
      return <BarredStanding {...props} />
    case 'ended':
      return <EndedStanding {...props} />
    case 'member':
      return null
  }
}

function LinkLoading() {
  const { t } = useTranslation()
  return (
    <Page role="status" aria-busy="true" aria-label={t('party.entry.loading')}>
      <Header>
        <TitleSkeleton />
        <LineSkeleton />
      </Header>
      <ButtonSkeleton />
    </Page>
  )
}

function LinkFailed({ error, retry }: { error: unknown; retry: () => void }) {
  const { t } = useTranslation()
  const missing = isAxiosError(error) && error.response?.status === 404
  return (
    <Page>
      <Body role="alert">
        <ErrorText>{missing ? t('party.entry.notFound') : t('party.entry.loadFailed')}</ErrorText>
        {!missing && (
          <Actions>
            <Button variant="ghost" onClick={retry}>{t('party.entry.retry')}</Button>
          </Actions>
        )}
      </Body>
    </Page>
  )
}

/** Reads where the user stands again when their socket hears that it changed. */
function useStandingNotices(publicId: string, reread: () => Promise<unknown>): void {
  useEffect(() => usePartyStore.subscribe((state, previous) => {
    const notice = state.notice
    if (notice !== null && notice !== previous.notice && notice.sessionId === publicId && STANDING_NOTICES.has(notice.notice)) {
      reread().catch(() => undefined)
    }
  }), [publicId, reread])
}

/** Reads where the user stands again once their request to join lapses. */
function useRequestLapse(expiresAt: string | null | undefined, reread: () => Promise<unknown>): void {
  useEffect(() => {
    const lapse = expiresAt ? Date.parse(expiresAt) : Number.NaN
    if (!Number.isFinite(lapse)) {
      return undefined
    }
    const timer = setTimeout(() => {
      reread().catch(() => undefined)
    }, Math.max(0, lapse - Date.now()))
    return () => clearTimeout(timer)
  }, [expiresAt, reread])
}

function PartyLink({ publicId }: { publicId: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const preview = useGetPartySessionPreview(publicId, {
    query: {
      retry: false,
    },
  })
  const data = preview.data?.data

  const reread = useCallback(() => queryClient.invalidateQueries({
    queryKey: getGetPartySessionPreviewQueryKey(publicId),
  }), [queryClient, publicId])

  const show = useCallback((next: PartyLinkPreviewResource) => {
    queryClient.setQueryData<GetPartySessionPreview200>(getGetPartySessionPreviewQueryKey(publicId), { data: next })
  }, [queryClient, publicId])

  useStandingNotices(publicId, reread)
  useRequestLapse(data?.status === 'requested' ? data.requestExpiresAt : null, reread)

  if (preview.isPending) {
    return <LinkLoading />
  }
  if (preview.isError || data === undefined) {
    return <LinkFailed error={preview.error} retry={() => { preview.refetch().catch(() => undefined) }} />
  }
  if (data.status === 'member') {
    return <PartyMemberHome publicId={data.publicId} kind={data.kind} />
  }

  return (
    <Page>
      <Header>
        <Title>{t(`party.kind.${data.kind}`)}</Title>
        {data.hostDisplayName === null
          ? <Muted>{t('party.entry.noHost')}</Muted>
          : <NamedLine muted text={t('party.entry.hostedBy', { name: data.hostDisplayName })} />}
      </Header>
      <Standing preview={data} reread={reread} show={show} />
    </Page>
  )
}

/**
 * The party's link. It shows anyone signed in the host's name and the party's kind, and what they
 * can do from where they stand: join with an invitation, ask to join and wait for the host's
 * answer, read why they are kept out, or see that the party ended. A member gets the party itself.
 */
export function PartyLinkPage() {
  const { publicId = '' } = useParams<{ publicId: string }>()
  return <PartyLink key={publicId} publicId={publicId} />
}
